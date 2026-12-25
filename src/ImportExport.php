<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * Handles portable JSON export and idempotent import for CoMyLi table
 * definitions (`comyli`) and SQL queries (`comyli_query`).
 */
class ImportExport {
    public const SCHEMA_VERSION = 1;
    public const PAGE_SLUG = 'comyli-import-export';
    public const ACTION_EXPORT = 'comyli_export_json';
    public const ACTION_IMPORT = 'comyli_import_json';

    private const MAX_IMPORT_BYTES = 5242880; // 5 MB.
    private const VALID_INTERVALS = ['none', 'daily', 'weekly', 'monthly'];
    private const TABLE_BOOL_KEYS = ['use_wp_db', 'edit', 'primaryEdit', 'listQueries', 'listTables', 'csvExport', 'showTypes'];
    private const TABLE_EXPORT_KEYS = [
        'use_wp_db',
        'db',
        'dbuser',
        'dbserver',
        'tables',
        'limit',
        'edit',
        'primaryEdit',
        'listQueries',
        'listTables',
        'csvExport',
        'showTypes',
        'capability_view',
        'capability_edit',
        'custom_css',
        'custom_js',
        'advanced_config',
    ];

    private Config $config;

    public function __construct(Config $config) {
        $this->config = $config;
    }

    public function register(): void {
        add_action('admin_menu', [$this, 'registerAdminPage']);
        add_action('admin_post_' . self::ACTION_EXPORT, [$this, 'handleExportDownload']);
        add_action('admin_post_' . self::ACTION_IMPORT, [$this, 'handleImportSubmit']);
    }

    public function registerAdminPage(): void {
        add_submenu_page(
            'edit.php?post_type=' . $this->config->plugin['type'],
            __('Import / Export', 'ha-comyli'),
            __('Import / Export', 'ha-comyli'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'renderAdminPage']
        );
    }

    /**
     * Builds a deterministic, password-free export payload for tables and queries.
     *
     * @param array<string, mixed> $options Export filter options.
     * @return array<string, mixed>
     */
    public function buildExportPayload(array $options = []): array {
        $includeTables    = array_key_exists('include_tables', $options) ? (bool)$options['include_tables'] : true;
        $includeQueries   = array_key_exists('include_queries', $options) ? (bool)$options['include_queries'] : true;
        $includeDrafts    = !empty($options['include_drafts']);
        $includeTimestamp = array_key_exists('include_timestamp', $options) ? (bool)$options['include_timestamp'] : true;
        $slugPrefix       = trim((string)($options['slug_prefix'] ?? ''));
        $tableSlugs       = $this->normalizeSlugList($options['table_slugs'] ?? []);
        $querySlugs       = $this->normalizeSlugList($options['query_slugs'] ?? []);
        $statuses         = $includeDrafts ? ['publish', 'draft'] : ['publish'];

        $tableIdToSlug = $this->mapTableIdsToSlugs();

        $tables = [];
        if ($includeTables) {
            $tablePosts = get_posts([
                'post_type'      => $this->config->plugin['type'],
                'post_status'    => $statuses,
                'posts_per_page' => -1,
                'orderby'        => 'name',
                'order'          => 'ASC',
            ]);
            foreach ($tablePosts as $post) {
                if (!($post instanceof \WP_Post)) {
                    continue;
                }
                if (!$this->matchesSlugFilters($post->post_name, $slugPrefix, $tableSlugs)) {
                    continue;
                }
                $tables[] = $this->exportTablePost($post);
            }
        }

        $queries = [];
        if ($includeQueries) {
            $queryPosts = get_posts([
                'post_type'      => QueryManager::POST_TYPE,
                'post_status'    => $statuses,
                'posts_per_page' => -1,
                'orderby'        => 'name',
                'order'          => 'ASC',
            ]);
            foreach ($queryPosts as $post) {
                if (!($post instanceof \WP_Post)) {
                    continue;
                }
                if (!$this->matchesSlugFilters($post->post_name, $slugPrefix, $querySlugs)) {
                    continue;
                }
                $queries[] = $this->exportQueryPost($post, $tableIdToSlug);
            }
        }

        $payload = [
            'schema_version' => self::SCHEMA_VERSION,
            'plugin'         => 'ha-comyli',
            'plugin_version' => defined('HA_COMYLI_VERSION') ? (string)HA_COMYLI_VERSION : '',
        ];
        if ($includeTimestamp) {
            $payload['exported_at'] = wp_date('c');
        }
        $payload['tables']  = $tables;
        $payload['queries'] = $queries;

        return $payload;
    }

    /**
     * Encodes an export payload as pretty-printed UTF-8 JSON suitable for Git diffs.
     *
     * @param array<string, mixed> $payload
     */
    public function encodePayload(array $payload): string {
        $json = wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return ($json !== false ? $json : '{}') . "\n";
    }

    /**
     * Imports a decoded JSON payload idempotently by post slug (`post_name`).
     * Tables run before queries so `table_slug` references link cleanly.
     *
     * @param array<string, mixed> $payload Decoded JSON payload.
     * @param array<string, mixed> $options Import options (`mode`, `dry_run`, `include_tables`, `include_queries`).
     * @return array<string, mixed>
     */
    public function importPayload(array $payload, array $options = []): array {
        $mode           = (($options['mode'] ?? 'upsert') === 'create_only') ? 'create_only' : 'upsert';
        $dryRun         = !empty($options['dry_run']);
        $includeTables  = array_key_exists('include_tables', $options) ? (bool)$options['include_tables'] : true;
        $includeQueries = array_key_exists('include_queries', $options) ? (bool)$options['include_queries'] : true;
        $allowJs        = (defined('WP_CLI') && \WP_CLI) || current_user_can('unfiltered_html');

        $report = [
            'ok'       => true,
            'dry_run'  => $dryRun,
            'mode'     => $mode,
            'tables'   => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'items' => []],
            'queries'  => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'items' => []],
            'warnings' => [],
            'errors'   => [],
        ];

        $schemaVer = $payload['schema_version'] ?? null;
        if (!is_int($schemaVer) || $schemaVer !== self::SCHEMA_VERSION) {
            $report['ok']       = false;
            $report['errors'][] = sprintf(
                /* translators: %d: supported schema version number */
                __('Unsupported or missing schema_version (expected %d).', 'ha-comyli'),
                self::SCHEMA_VERSION
            );
            return $report;
        }

        if (isset($payload['tables']) && !is_array($payload['tables'])) {
            $report['ok']       = false;
            $report['errors'][] = __('Invalid payload: "tables" must be an array.', 'ha-comyli');
            return $report;
        }
        if (isset($payload['queries']) && !is_array($payload['queries'])) {
            $report['ok']       = false;
            $report['errors'][] = __('Invalid payload: "queries" must be an array.', 'ha-comyli');
            return $report;
        }

        $tableSlugMap = $this->mapTableSlugsToIds();

        // Pass 1: import table definitions so query table_slug links resolve immediately.
        if ($includeTables && !empty($payload['tables'])) {
            foreach ($payload['tables'] as $idx => $entry) {
                if (!is_array($entry)) {
                    $report['errors'][] = sprintf(
                        /* translators: %d: item index */
                        __('Table entry #%d is not an object.', 'ha-comyli'),
                        (int)$idx
                    );
                    continue;
                }
                $this->importTableEntry($entry, $mode, $dryRun, $allowJs, $tableSlugMap, $report);
            }
        }

        // Pass 2: import SQL queries.
        if ($includeQueries && !empty($payload['queries'])) {
            foreach ($payload['queries'] as $idx => $entry) {
                if (!is_array($entry)) {
                    $report['errors'][] = sprintf(
                        /* translators: %d: item index */
                        __('Query entry #%d is not an object.', 'ha-comyli'),
                        (int)$idx
                    );
                    continue;
                }
                $this->importQueryEntry($entry, $mode, $dryRun, $allowJs, $tableSlugMap, $report);
            }
        }

        if (!$dryRun) {
            ConnectionManager::clear_cache();
        }

        $report['ok'] = empty($report['errors']);
        return $report;
    }

    public function handleExportDownload(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'ha-comyli'), 403);
        }
        check_admin_referer('comyli_export_json_action', 'comyli_export_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer above
        $includeTables  = !empty($_POST['include_tables']);
        $includeQueries = !empty($_POST['include_queries']);
        $includeDrafts  = !empty($_POST['include_drafts']);
        $slugPrefix     = isset($_POST['slug_prefix']) ? sanitize_text_field(wp_unslash((string)$_POST['slug_prefix'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $payload = $this->buildExportPayload([
            'include_tables'  => $includeTables,
            'include_queries' => $includeQueries,
            'include_drafts'  => $includeDrafts,
            'slug_prefix'     => $slugPrefix,
        ]);
        $json = $this->encodePayload($payload);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="comyli-export-' . wp_date('Y-m-d') . '.json"');
        header('X-Content-Type-Options: nosniff');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- intentional raw JSON file download
        echo $json;
        exit;
    }

    public function handleImportSubmit(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'ha-comyli'), 403);
        }
        check_admin_referer('comyli_import_json_action', 'comyli_import_nonce');

        $rawJson = '';
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer above
        if (isset($_FILES['comyli_import_file']) && is_array($_FILES['comyli_import_file'])) {
            $fileErr = (int)($_FILES['comyli_import_file']['error'] ?? UPLOAD_ERR_NO_FILE);
            $tmpName = (string)($_FILES['comyli_import_file']['tmp_name'] ?? '');
            $size    = (int)($_FILES['comyli_import_file']['size'] ?? 0);
            if ($fileErr === UPLOAD_ERR_OK && $tmpName !== '' && is_uploaded_file($tmpName)) {
                if ($size > self::MAX_IMPORT_BYTES) {
                    $this->storeNoticeAndRedirect([
                        'ok'     => false,
                        'errors' => [__('Import file exceeds the maximum allowed size (5 MB).', 'ha-comyli')],
                    ]);
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading validated local PHP temp upload
                $rawJson = (string)file_get_contents($tmpName);
            } elseif ($fileErr !== UPLOAD_ERR_NO_FILE) {
                $this->storeNoticeAndRedirect([
                    'ok'     => false,
                    'errors' => [__('File upload failed. Please try again.', 'ha-comyli')],
                ]);
            }
        }

        if (trim($rawJson) === '' && isset($_POST['comyli_import_json'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw JSON validated via json_decode below
            $rawJson = (string)wp_unslash($_POST['comyli_import_json']);
            if (strlen($rawJson) > self::MAX_IMPORT_BYTES) {
                $this->storeNoticeAndRedirect([
                    'ok'     => false,
                    'errors' => [__('Pasted JSON exceeds the maximum allowed size (5 MB).', 'ha-comyli')],
                ]);
            }
        }

        $mode   = (isset($_POST['import_mode']) && sanitize_key((string)wp_unslash($_POST['import_mode'])) === 'create_only') ? 'create_only' : 'upsert';
        $dryRun = !empty($_POST['dry_run']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if (trim($rawJson) === '') {
            $this->storeNoticeAndRedirect([
                'ok'     => false,
                'errors' => [__('Please upload a JSON file or paste JSON content.', 'ha-comyli')],
            ]);
        }

        $decoded = json_decode($rawJson, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $this->storeNoticeAndRedirect([
                'ok'     => false,
                'errors' => [
                    sprintf(
                        /* translators: %s: JSON parser error message */
                        __('Invalid JSON: %s', 'ha-comyli'),
                        json_last_error_msg()
                    ),
                ],
            ]);
        }

        $report = $this->importPayload($decoded, [
            'mode'    => $mode,
            'dry_run' => $dryRun,
        ]);
        $this->storeNoticeAndRedirect($report);
    }

    public function renderAdminPage(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'ha-comyli'), 403);
        }

        $tableCounts = wp_count_posts($this->config->plugin['type']);
        $queryCounts = wp_count_posts(QueryManager::POST_TYPE);
        $noticeKey   = $this->noticeTransientKey();
        $report      = get_transient($noticeKey);
        if (is_array($report)) {
            delete_transient($noticeKey);
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('CoMyLi — Import / Export (JSON)', 'ha-comyli'); ?></h1>
            <p class="description">
                <?php esc_html_e('Export and import CoMyLi table definitions and SQL queries as portable, Git-friendly JSON. Database passwords and runtime archive logs are never exported.', 'ha-comyli'); ?>
            </p>

            <?php if (is_array($report)) : ?>
                <?php $this->renderImportReportNotice($report); ?>
            <?php endif; ?>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(360px, 1fr)); gap:20px; margin-top:16px;">
                <div class="card" style="max-width:none; margin:0; padding:16px 20px;">
                    <h2><?php esc_html_e('Export Configuration', 'ha-comyli'); ?></h2>
                    <p>
                        <?php
                        printf(
                            /* translators: 1: published tables, 2: draft tables, 3: published queries, 4: draft queries */
                            esc_html__('Available: %1$d published (%2$d draft) tables and %3$d published (%4$d draft) queries.', 'ha-comyli'),
                            (int)($tableCounts->publish ?? 0),
                            (int)($tableCounts->draft ?? 0),
                            (int)($queryCounts->publish ?? 0),
                            (int)($queryCounts->draft ?? 0)
                        );
                        ?>
                    </p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('comyli_export_json_action', 'comyli_export_nonce'); ?>
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_EXPORT); ?>">
                        <p>
                            <label><input type="checkbox" name="include_tables" value="1" checked> <?php esc_html_e('Include tables (comyli)', 'ha-comyli'); ?></label><br>
                            <label><input type="checkbox" name="include_queries" value="1" checked> <?php esc_html_e('Include queries (comyli_query)', 'ha-comyli'); ?></label><br>
                            <label><input type="checkbox" name="include_drafts" value="1"> <?php esc_html_e('Include drafts', 'ha-comyli'); ?></label>
                        </p>
                        <p>
                            <label for="comyli_slug_prefix"><strong><?php esc_html_e('Slug prefix filter (optional):', 'ha-comyli'); ?></strong></label><br>
                            <input type="text" id="comyli_slug_prefix" name="slug_prefix" value="" class="regular-text" placeholder="mig_">
                        </p>
                        <p>
                            <button type="submit" class="button button-primary"><?php esc_html_e('Download JSON Export', 'ha-comyli'); ?></button>
                        </p>
                        <p class="description">
                            <?php esc_html_e('Security note: _comyli_dbpass credentials are always omitted. Existing passwords on the target site are preserved on import.', 'ha-comyli'); ?>
                        </p>
                    </form>
                </div>

                <div class="card" style="max-width:none; margin:0; padding:16px 20px;">
                    <h2><?php esc_html_e('Import Configuration', 'ha-comyli'); ?></h2>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
                        <?php wp_nonce_field('comyli_import_json_action', 'comyli_import_nonce'); ?>
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_IMPORT); ?>">
                        <p>
                            <label for="comyli_import_file"><strong><?php esc_html_e('Upload JSON file (max. 5 MB):', 'ha-comyli'); ?></strong></label><br>
                            <input type="file" id="comyli_import_file" name="comyli_import_file" accept=".json,application/json">
                        </p>
                        <p>
                            <label for="comyli_import_json"><strong><?php esc_html_e('Or paste JSON directly:', 'ha-comyli'); ?></strong></label><br>
                            <textarea id="comyli_import_json" name="comyli_import_json" rows="6" class="large-text code" placeholder="{&quot;schema_version&quot;: 1, &quot;tables&quot;: [], &quot;queries&quot;: []}"></textarea>
                        </p>
                        <p>
                            <label for="comyli_import_mode"><strong><?php esc_html_e('Conflict mode:', 'ha-comyli'); ?></strong></label>
                            <select id="comyli_import_mode" name="import_mode">
                                <option value="upsert"><?php esc_html_e('Upsert (create new & update matching slugs)', 'ha-comyli'); ?></option>
                                <option value="create_only"><?php esc_html_e('Create only (skip existing slugs)', 'ha-comyli'); ?></option>
                            </select>
                        </p>
                        <p>
                            <label><input type="checkbox" name="dry_run" value="1"> <?php esc_html_e('Dry run (preview changes without writing to the database)', 'ha-comyli'); ?></label>
                        </p>
                        <p>
                            <button type="submit" class="button button-primary"><?php esc_html_e('Run Import', 'ha-comyli'); ?></button>
                        </p>
                    </form>
                </div>
            </div>

            <div class="card" style="max-width:none; margin-top:20px; padding:16px 20px;">
                <h2><?php esc_html_e('WP-CLI Automation', 'ha-comyli'); ?></h2>
                <pre style="background:#f6f7f7; padding:12px; overflow:auto; border:1px solid #dcdcde;">wp comyli export comyli-seed.json --no-timestamp
wp comyli export --type=queries --slug-prefix=mig_ --no-timestamp
wp comyli import comyli-seed.json --dry-run
wp comyli import comyli-seed.json --mode=upsert</pre>
            </div>
        </div>
        <?php
    }

    /**
     * @return array<string, mixed>
     */
    private function exportTablePost(\WP_Post $post): array {
        $data = [];
        $unserialized = maybe_unserialize($post->post_content);
        if (is_array($unserialized)) {
            $data = $unserialized;
        }
        $meta = get_post_meta($post->ID);
        foreach ($meta as $key => $values) {
            if (str_starts_with($key, '_comyli_')) {
                $data[substr($key, 8)] = maybe_unserialize($values[0]);
            }
        }

        $config = [];
        foreach (self::TABLE_EXPORT_KEYS as $key) {
            if (in_array($key, self::TABLE_BOOL_KEYS, true)) {
                $config[$key] = (!empty($data[$key]) && $data[$key] !== '0') ? 1 : 0;
            } elseif ($key === 'limit') {
                $config[$key] = max(1, (int)($data[$key] ?? 100));
            } elseif ($key === 'advanced_config') {
                $rawAdv = trim((string)($data[$key] ?? ''));
                if ($rawAdv === '') {
                    $config[$key] = null;
                } else {
                    $decoded = json_decode($rawAdv, true);
                    $config[$key] = (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : $rawAdv;
                }
            } else {
                $config[$key] = (string)($data[$key] ?? '');
            }
        }

        return [
            'slug'   => (string)$post->post_name,
            'title'  => (string)$post->post_title,
            'status' => (string)$post->post_status,
            'config' => $config,
        ];
    }

    /**
     * @param array<int, string> $tableIdToSlug
     * @return array<string, mixed>
     */
    private function exportQueryPost(\WP_Post $post, array $tableIdToSlug): array {
        $tableId  = (int)get_post_meta($post->ID, QueryManager::META_TABLE_ID, true);
        $interval = (string)(get_post_meta($post->ID, QueryScheduler::META_INTERVAL, true) ?: 'none');
        if (!in_array($interval, self::VALID_INTERVALS, true)) {
            $interval = 'none';
        }

        $categories = [];
        $terms      = wp_get_post_terms($post->ID, 'category');
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $categories[] = [
                    'slug' => (string)$term->slug,
                    'name' => (string)$term->name,
                ];
            }
            usort($categories, static fn(array $a, array $b): int => strcmp($a['slug'], $b['slug']));
        }

        return [
            'slug'              => (string)$post->post_name,
            'title'             => (string)$post->post_title,
            'status'            => (string)$post->post_status,
            'sql'               => (string)$post->post_content,
            'capability'        => (string)get_post_meta($post->ID, QueryManager::META_CAPABILITY, true),
            'description'       => (string)get_post_meta($post->ID, QueryManager::META_DESCRIPTION, true),
            'legacy_category'   => (string)get_post_meta($post->ID, QueryManager::META_CATEGORY, true),
            'categories'        => $categories,
            'table_slug'        => ($tableId > 0 && isset($tableIdToSlug[$tableId])) ? $tableIdToSlug[$tableId] : null,
            'schedule_interval' => $interval,
            'custom_css'        => (string)get_post_meta($post->ID, QueryManager::META_CUSTOM_CSS, true),
            'custom_js'         => (string)get_post_meta($post->ID, QueryManager::META_CUSTOM_JS, true),
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, int>   $tableSlugMap
     * @param array<string, mixed> $report
     */
    private function importTableEntry(array $entry, string $mode, bool $dryRun, bool $allowJs, array &$tableSlugMap, array &$report): void {
        $slug  = sanitize_title((string)($entry['slug'] ?? ''));
        $title = sanitize_text_field((string)($entry['title'] ?? ''));
        if ($slug === '' || $title === '') {
            $report['errors'][] = __('Table entry is missing required "slug" or "title".', 'ha-comyli');
            return;
        }

        $status = (isset($entry['status']) && in_array($entry['status'], ['publish', 'draft'], true)) ? (string)$entry['status'] : 'publish';
        $cfgIn  = (isset($entry['config']) && is_array($entry['config'])) ? $entry['config'] : [];

        $advString = '';
        if (array_key_exists('advanced_config', $cfgIn) && $cfgIn['advanced_config'] !== null) {
            if (is_array($cfgIn['advanced_config'])) {
                $encoded = wp_json_encode($cfgIn['advanced_config'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                if ($encoded === false) {
                    $report['errors'][] = sprintf(
                        /* translators: %s: table slug */
                        __('Table "%s": failed to encode advanced_config JSON.', 'ha-comyli'),
                        $slug
                    );
                    return;
                }
                $advString = $encoded;
            } elseif (is_string($cfgIn['advanced_config'])) {
                $trimmed = trim($cfgIn['advanced_config']);
                if ($trimmed !== '') {
                    json_decode($trimmed, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $report['errors'][] = sprintf(
                            /* translators: 1: table slug, 2: JSON error message */
                            __('Table "%1$s": invalid advanced_config JSON (%2$s).', 'ha-comyli'),
                            $slug,
                            json_last_error_msg()
                        );
                        return;
                    }
                    $advString = $trimmed;
                }
            }
        }

        $existing = $this->findPostBySlug($this->config->plugin['type'], $slug);
        if ($existing !== null) {
            $tableSlugMap[$slug] = (int)$existing->ID;
            if ($mode === 'create_only') {
                $report['tables']['skipped']++;
                $report['tables']['items'][] = ['slug' => $slug, 'action' => 'skipped'];
                return;
            }
        }

        $action = $existing !== null ? 'updated' : 'created';
        if ($dryRun) {
            $report['tables'][$action]++;
            $report['tables']['items'][] = ['slug' => $slug, 'action' => 'would_' . $action];
            return;
        }

        $postData = [
            'post_type'   => $this->config->plugin['type'],
            'post_name'   => $slug,
            'post_title'  => $title,
            'post_status' => $status,
        ];
        if ($existing !== null) {
            $postData['ID'] = $existing->ID;
            $postId         = wp_update_post(wp_slash($postData), true);
        } else {
            $postData['post_content'] = '';
            $postId                   = wp_insert_post(wp_slash($postData), true);
        }

        if (is_wp_error($postId)) {
            $report['errors'][] = sprintf(
                /* translators: 1: table slug, 2: error message */
                __('Table "%1$s": %2$s', 'ha-comyli'),
                $slug,
                $postId->get_error_message()
            );
            return;
        }

        $postId = (int)$postId;
        $data   = [];
        foreach (self::TABLE_BOOL_KEYS as $key) {
            $data[$key] = (!empty($cfgIn[$key]) && $cfgIn[$key] !== '0' && $cfgIn[$key] !== false) ? 1 : 0;
        }
        $data['db']              = sanitize_text_field((string)($cfgIn['db'] ?? ''));
        $data['dbuser']          = sanitize_text_field((string)($cfgIn['dbuser'] ?? ''));
        $data['dbserver']        = sanitize_text_field((string)($cfgIn['dbserver'] ?? ''));
        $data['tables']          = sanitize_text_field((string)($cfgIn['tables'] ?? ''));
        $data['limit']           = max(1, absint($cfgIn['limit'] ?? 100));
        $data['capability_view'] = trim(sanitize_text_field((string)($cfgIn['capability_view'] ?? '')));
        $data['capability_edit'] = trim(sanitize_text_field((string)($cfgIn['capability_edit'] ?? '')));
        $data['custom_css']      = $this->stripTagWrapper((string)($cfgIn['custom_css'] ?? ''), 'style');
        $data['custom_js']       = $allowJs
            ? $this->stripTagWrapper((string)($cfgIn['custom_js'] ?? ''), 'script')
            : ($existing !== null ? (string)get_post_meta($postId, '_comyli_custom_js', true) : '');
        $data['advanced_config'] = $advString;

        // Never overwrite or erase existing _comyli_dbpass during import.
        foreach ($data as $key => $val) {
            update_post_meta($postId, '_comyli_' . $key, wp_slash($val));
        }

        $postContentData           = $data;
        $postContentData['dbpass'] = '';
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bypasses save_post recursion and preserves serialized slashes
        $wpdb->update(
            $wpdb->posts,
            ['post_content' => serialize($postContentData)],
            ['ID' => $postId]
        );
        clean_post_cache($postId);

        $tableSlugMap[$slug] = $postId;
        $report['tables'][$action]++;
        $report['tables']['items'][] = ['slug' => $slug, 'action' => $action, 'id' => $postId];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, int>   $tableSlugMap
     * @param array<string, mixed> $report
     */
    private function importQueryEntry(array $entry, string $mode, bool $dryRun, bool $allowJs, array $tableSlugMap, array &$report): void {
        $slug  = sanitize_title((string)($entry['slug'] ?? ''));
        $title = sanitize_text_field((string)($entry['title'] ?? ''));
        if ($slug === '' || $title === '') {
            $report['errors'][] = __('Query entry is missing required "slug" or "title".', 'ha-comyli');
            return;
        }

        $status    = (isset($entry['status']) && in_array($entry['status'], ['publish', 'draft'], true)) ? (string)$entry['status'] : 'publish';
        $sql       = (string)($entry['sql'] ?? '');
        $tableSlug = isset($entry['table_slug']) && is_string($entry['table_slug']) ? sanitize_title(trim($entry['table_slug'])) : '';
        $tableId   = 0;
        if ($tableSlug !== '') {
            if (isset($tableSlugMap[$tableSlug])) {
                $tableId = $tableSlugMap[$tableSlug];
            } else {
                $report['warnings'][] = sprintf(
                    /* translators: 1: query slug, 2: referenced table slug */
                    __('Query "%1$s": referenced table_slug "%2$s" was not found; linked to local WordPress DB.', 'ha-comyli'),
                    $slug,
                    $tableSlug
                );
            }
        }

        $interval = isset($entry['schedule_interval']) ? sanitize_key((string)$entry['schedule_interval']) : 'none';
        if (!in_array($interval, self::VALID_INTERVALS, true)) {
            $interval = 'none';
        }

        $existing = $this->findPostBySlug(QueryManager::POST_TYPE, $slug);
        if ($existing !== null && $mode === 'create_only') {
            $report['queries']['skipped']++;
            $report['queries']['items'][] = ['slug' => $slug, 'action' => 'skipped'];
            return;
        }

        $action = $existing !== null ? 'updated' : 'created';
        if ($dryRun) {
            $report['queries'][$action]++;
            $report['queries']['items'][] = ['slug' => $slug, 'action' => 'would_' . $action];
            return;
        }

        $postData = [
            'post_type'   => QueryManager::POST_TYPE,
            'post_name'   => $slug,
            'post_title'  => $title,
            'post_status' => $status,
        ];
        if ($existing !== null) {
            $postData['ID'] = $existing->ID;
            $postId         = wp_update_post(wp_slash($postData), true);
        } else {
            $postData['post_content'] = '';
            $postId                   = wp_insert_post(wp_slash($postData), true);
        }

        if (is_wp_error($postId)) {
            $report['errors'][] = sprintf(
                /* translators: 1: query slug, 2: error message */
                __('Query "%1$s": %2$s', 'ha-comyli'),
                $slug,
                $postId->get_error_message()
            );
            return;
        }

        $postId = (int)$postId;
        // Write raw SQL directly to avoid wp_kses_post corrupting `<`, `>`, or quotes.
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- preserves raw SQL operators safely
        $wpdb->update(
            $wpdb->posts,
            ['post_content' => $sql],
            ['ID' => $postId]
        );
        clean_post_cache($postId);

        $cap = trim(sanitize_text_field((string)($entry['capability'] ?? '')));
        if ($cap === '') {
            delete_post_meta($postId, QueryManager::META_CAPABILITY);
        } else {
            update_post_meta($postId, QueryManager::META_CAPABILITY, wp_slash($cap));
        }

        update_post_meta($postId, QueryManager::META_DESCRIPTION, wp_slash(sanitize_text_field((string)($entry['description'] ?? ''))));
        update_post_meta($postId, QueryManager::META_CATEGORY, wp_slash(sanitize_text_field((string)($entry['legacy_category'] ?? ''))));
        update_post_meta($postId, QueryManager::META_TABLE_ID, $tableId);
        update_post_meta($postId, QueryManager::META_CUSTOM_CSS, wp_slash($this->stripTagWrapper((string)($entry['custom_css'] ?? ''), 'style')));
        if ($allowJs) {
            update_post_meta($postId, QueryManager::META_CUSTOM_JS, wp_slash($this->stripTagWrapper((string)($entry['custom_js'] ?? ''), 'script')));
        }

        if (isset($entry['categories']) && is_array($entry['categories'])) {
            $termIds = [];
            foreach ($entry['categories'] as $cat) {
                if (!is_array($cat)) {
                    continue;
                }
                $catSlug = sanitize_title((string)($cat['slug'] ?? ''));
                $catName = sanitize_text_field((string)($cat['name'] ?? $catSlug));
                if ($catSlug === '') {
                    continue;
                }
                $term = get_term_by('slug', $catSlug, 'category');
                if ($term instanceof \WP_Term) {
                    $termIds[] = (int)$term->term_id;
                } else {
                    $created = wp_insert_term($catName, 'category', ['slug' => $catSlug]);
                    if (!is_wp_error($created) && isset($created['term_id'])) {
                        $termIds[] = (int)$created['term_id'];
                    }
                }
            }
            wp_set_post_categories($postId, $termIds, false);
        }

        update_post_meta($postId, QueryScheduler::META_INTERVAL, $interval);
        if ($interval !== 'none' && !get_post_meta($postId, QueryScheduler::META_NEXT_RUN, true)) {
            $delta = match ($interval) {
                'daily'   => DAY_IN_SECONDS,
                'weekly'  => 7 * DAY_IN_SECONDS,
                'monthly' => 30 * DAY_IN_SECONDS,
            };
            update_post_meta($postId, QueryScheduler::META_NEXT_RUN, time() + $delta);
        }

        $report['queries'][$action]++;
        $report['queries']['items'][] = ['slug' => $slug, 'action' => $action, 'id' => $postId];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function renderImportReportNotice(array $report): void {
        $isOk    = !empty($report['ok']);
        $dryRun  = !empty($report['dry_run']);
        $class   = $isOk ? ($dryRun ? 'notice-info' : 'notice-success') : 'notice-error';
        $tCounts = $report['tables'] ?? ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $qCounts = $report['queries'] ?? ['created' => 0, 'updated' => 0, 'skipped' => 0];
        ?>
        <div class="notice <?php echo esc_attr($class); ?> is-dismissible">
            <p>
                <strong><?php echo $dryRun ? esc_html__('Dry run complete:', 'ha-comyli') : esc_html__('Import complete:', 'ha-comyli'); ?></strong>
                <?php
                printf(
                    /* translators: 1-3: table created/updated/skipped counts, 4-6: query created/updated/skipped counts */
                    esc_html__('Tables: %1$d created, %2$d updated, %3$d skipped | Queries: %4$d created, %5$d updated, %6$d skipped.', 'ha-comyli'),
                    (int)($tCounts['created'] ?? 0),
                    (int)($tCounts['updated'] ?? 0),
                    (int)($tCounts['skipped'] ?? 0),
                    (int)($qCounts['created'] ?? 0),
                    (int)($qCounts['updated'] ?? 0),
                    (int)($qCounts['skipped'] ?? 0)
                );
                ?>
            </p>
            <?php if (!empty($report['warnings'])) : ?>
                <ul style="margin:4px 0 8px 18px; list-style:disc;">
                    <?php foreach ($report['warnings'] as $warn) : ?>
                        <li><?php echo esc_html((string)$warn); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($report['errors'])) : ?>
                <ul style="margin:4px 0 8px 18px; list-style:disc; color:#b32d2e;">
                    <?php foreach ($report['errors'] as $err) : ?>
                        <li><?php echo esc_html((string)$err); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * @param array<string, mixed> $report
     */
    private function storeNoticeAndRedirect(array $report): void {
        set_transient($this->noticeTransientKey(), $report, 60);
        wp_safe_redirect(
            add_query_arg(
                [
                    'post_type' => $this->config->plugin['type'],
                    'page'      => self::PAGE_SLUG,
                    'imported'  => '1',
                ],
                admin_url('edit.php')
            )
        );
        exit;
    }

    private function noticeTransientKey(): string {
        return 'comyli_import_result_' . get_current_user_id();
    }

    private function findPostBySlug(string $postType, string $slug): ?\WP_Post {
        $posts = get_posts([
            'post_type'      => $postType,
            'name'           => $slug,
            'post_status'    => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => 1,
        ]);
        return (!empty($posts) && $posts[0] instanceof \WP_Post) ? $posts[0] : null;
    }

    /**
     * @return array<int, string>
     */
    private function mapTableIdsToSlugs(): array {
        $map   = [];
        $posts = get_posts([
            'post_type'      => $this->config->plugin['type'],
            'post_status'    => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
        ]);
        foreach ($posts as $post) {
            if ($post instanceof \WP_Post) {
                $map[(int)$post->ID] = (string)$post->post_name;
            }
        }
        return $map;
    }

    /**
     * @return array<string, int>
     */
    private function mapTableSlugsToIds(): array {
        $map   = [];
        $posts = get_posts([
            'post_type'      => $this->config->plugin['type'],
            'post_status'    => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
        ]);
        foreach ($posts as $post) {
            if ($post instanceof \WP_Post) {
                $map[(string)$post->post_name] = (int)$post->ID;
            }
        }
        return $map;
    }

    /**
     * @param mixed $raw
     * @return array<int, string>
     */
    private function normalizeSlugList(mixed $raw): array {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $slug = sanitize_title(trim((string)$item));
            if ($slug !== '') {
                $out[] = $slug;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<int, string> $allowedSlugs
     */
    private function matchesSlugFilters(string $slug, string $prefix, array $allowedSlugs): bool {
        if ($prefix !== '' && !str_starts_with($slug, $prefix)) {
            return false;
        }
        if (!empty($allowedSlugs) && !in_array($slug, $allowedSlugs, true)) {
            return false;
        }
        return true;
    }

    private function stripTagWrapper(string $input, string $tag): string {
        $pattern = '/<\/?\s*' . $tag . '\b[^>]*>/i';
        do {
            $prev  = $input;
            $input = (string)preg_replace($pattern, '', $input);
        } while ($input !== $prev);
        return trim($input);
    }
}
