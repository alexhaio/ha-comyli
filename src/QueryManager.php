<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * Manages the Custom Post Type 'comyli_query' for defining SQL queries and capability requirements.
 * Provides backend GUI for queries, capabilities, database connections, and block/shortcode integrations.
 */
class QueryManager {
    public const POST_TYPE = 'comyli_query';
    public const META_CAPABILITY = '_comyli_capability';
    public const META_DESCRIPTION = '_comyli_description';
    public const META_CATEGORY = '_comyli_category';
    public const META_TABLE_ID = '_comyli_table_id';
    public const META_CUSTOM_CSS = '_comyli_custom_css';
    public const META_CUSTOM_JS = '_comyli_custom_js';

    private Config $config;

    /** @var array<string, \WP_Post|null> */
    private static array $queryPostCache = [];

    /**
     * Clears per-request query lookup cache after saves or imports.
     */
    public static function clear_cache(): void {
        self::$queryPostCache = [];
    }

    public function __construct(Config $config) {
        $this->config = $config;
    }

    public function register(): void {
        add_action('init', [$this, 'registerPostType']);
        add_action('add_meta_boxes', [$this, 'addMetaBoxes']);
        add_action('save_post_' . self::POST_TYPE, [$this, 'savePost']);
        add_filter('wp_insert_post_data', [$this, 'filterPostData'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueEditorAssets']);
        
        // Revision support for SQL queries and metadata
        add_filter('_wp_post_revision_fields', [$this, 'filterRevisionFields'], 10, 2);
        add_filter('wp_post_revision_meta_keys', [$this, 'filterRevisionMetaKeys']);
        add_action('wp_restore_post_revision', [$this, 'restoreRevisionMeta'], 10, 2);

        // Custom Columns in post list
        add_filter('manage_' . self::POST_TYPE . '_posts_columns', [$this, 'setCustomColumns']);
        add_action('manage_' . self::POST_TYPE . '_posts_custom_column', [$this, 'renderCustomColumn'], 10, 2);
    }

    public function registerPostType(): void {
        $labels = [
            'name'               => 'Abfragen (Queries)',
            'singular_name'      => 'Abfrage',
            'menu_name'          => 'Abfragen',
            'all_items'          => 'Alle Abfragen',
            'add_new'            => 'Erstellen',
            'add_new_item'       => 'Neue Abfrage erstellen',
            'edit_item'          => 'Abfrage bearbeiten',
            'new_item'           => 'Neue Abfrage',
            'view_item'          => 'Abfrage ansehen',
            'search_items'       => 'Abfragen suchen',
            'not_found'          => 'Keine Abfragen gefunden.',
            'not_found_in_trash' => 'Keine Abfragen im Papierkorb.',
        ];

        $args = [
            'labels'             => $labels,
            'public'             => false,
            'publicly_queryable' => false,
            'show_ui'            => true,
            'show_in_menu'       => 'edit.php?post_type=' . $this->config->plugin['type'],
            'query_var'          => false,
            'rewrite'            => false,
            'capability_type'    => 'post',
            'has_archive'        => false,
            'hierarchical'       => false,
            'menu_position'      => 31,
            'menu_icon'          => 'dashicons-database',
            'supports'           => ['title', 'revisions'],
            'taxonomies'         => ['category'],
        ];

        register_post_type(self::POST_TYPE, $args);
        register_taxonomy_for_object_type('category', self::POST_TYPE);
    }

    public function enqueueEditorAssets(string $hook): void {
        global $post_type;
        if ($post_type === self::POST_TYPE) {
            $url = $this->config->plugin['url'];
            $ver = defined('HA_COMYLI_VERSION') ? HA_COMYLI_VERSION : '3.6.3';
            wp_enqueue_style('prism-css', $url . 'sql-admin/assets/prism.min.css', [], $ver);
            wp_enqueue_script('codejar-js', $url . 'sql-admin/assets/codejar.js', [], $ver, true);
            wp_enqueue_script('prism-js', $url . 'sql-admin/assets/prism.min.js', [], $ver, true);
            wp_enqueue_script('prism-sql-js', $url . 'sql-admin/assets/prism-sql.min.js', ['prism-js'], $ver, true);

            // Select2 for capability selection
            wp_enqueue_style('select2', $url . 'select2/select2.min.css', [], '4.0.13');
            wp_enqueue_script('select2', $url . 'select2/select2.min.js', ['jquery'], '4.0.13', true);
        }
    }

    public function addMetaBoxes(): void {
        // 1. SQL Editor
        add_meta_box(
            'comyli_query_sql_box',
            'SQL-Abfragecode',
            [$this, 'renderSqlBox'],
            self::POST_TYPE,
            'normal',
            'high'
        );

        // 2. Berechtigungs- und Datenquellen-Konfiguration
        add_meta_box(
            'comyli_query_perms_box',
            'Datenbank-Quelle & Berechtigung',
            [$this, 'renderPermissionsBox'],
            self::POST_TYPE,
            'normal',
            'high'
        );

        // 3. Regelmäßige Ausführung & Archivierung
        add_meta_box(
            'comyli_query_schedule_box',
            'Automatische Ausführung & Archivierung (CSV)',
            [$this, 'renderSchedulerBox'],
            self::POST_TYPE,
            'normal',
            'default'
        );

        // 4. Custom CSS
        add_meta_box(
            'comyli_query_custom_css_box',
            'Benutzerdefiniertes CSS (Custom CSS für diese Abfrage)',
            [$this, 'renderCustomCssBox'],
            self::POST_TYPE,
            'normal',
            'default'
        );

        // 5. Custom JS
        add_meta_box(
            'comyli_query_custom_js_box',
            'Benutzerdefiniertes JavaScript (Custom JS für diese Abfrage)',
            [$this, 'renderCustomJsBox'],
            self::POST_TYPE,
            'normal',
            'default'
        );

        // 6. Info & Shortcode / Block
        add_meta_box(
            'comyli_query_usage_box',
            'Verwendung & Integration',
            [$this, 'renderUsageBox'],
            self::POST_TYPE,
            'side',
            'default'
        );
    }

    public function renderSqlBox(\WP_Post $post): void {
        wp_nonce_field('comyli_save_query_meta', 'comyli_query_nonce');
        $sql = $post->post_content;
        ?>
        <div style="margin-bottom:12px;">
            <p class="description">
                Geben Sie hier Ihre SQL-Abfrage ein. Unterstützt benannte Parameter (z. B. <code>:unterkunft_id</code>) und dynamische Kontext-Token (z. B. <code>{current_user_id}</code>).
            </p>
            <div id="comyli_sql_editor" style="width:100%; min-height:220px; font-family:monospace; font-size:13px; background:#fff; border:1px solid #ccd0d4; padding:12px; box-sizing:border-box; border-radius:4px; line-height:1.5;"></div>
            <textarea id="comyli_sql_code" name="comyli_sql_code" style="display:none;"><?php echo esc_textarea($sql); ?></textarea>
        </div>

        <div style="background:#f0f6fc; border-left:4px solid #2271b1; padding:8px 12px; font-size:12px; color:#1d2327;">
            <strong>Parameter-Hilfe:</strong> Verwenden Sie <code>:param_name</code> in der SQL-Abfrage, um Werte dynamisch per Shortcode (<code>params="param_name=123"</code>) oder REST-API zu binden.
        </div>

        <script>
        jQuery(document).ready(function($) {
            const editor = document.getElementById('comyli_sql_editor');
            const hidden = document.getElementById('comyli_sql_code');
            if (editor && hidden) {
                editor.textContent = hidden.value;
                if (typeof CodeJar !== 'undefined') {
                    const highlight = el => {
                        if (typeof Prism !== 'undefined' && Prism.languages && Prism.languages.sql) {
                            el.innerHTML = Prism.highlight(el.textContent, Prism.languages.sql, 'sql');
                        }
                    };
                    const jar = CodeJar(editor, highlight);
                    jar.updateCode(hidden.value);
                    jar.onUpdate(code => {
                        hidden.value = code;
                    });
                } else {
                    editor.setAttribute('contenteditable', 'true');
                    editor.addEventListener('input', () => {
                        hidden.value = editor.textContent;
                    });
                }
            }
        });
        </script>
        <?php
    }

    public function renderPermissionsBox(\WP_Post $post): void {
        $currentCap = get_post_meta($post->ID, self::META_CAPABILITY, true);
        $desc = get_post_meta($post->ID, self::META_DESCRIPTION, true);
        
        $currentTableId = (int)get_post_meta($post->ID, self::META_TABLE_ID, true);
        if ($currentTableId === 0 && isset($_GET['comyli_table_id'])) {
            $currentTableId = (int)$_GET['comyli_table_id'];
        }

        // Dynamically fetch all capabilities registered in the WordPress system
        $systemCaps = self::get_all_system_capabilities();
        $tableOptions = ConnectionManager::get_all_tables_options();
        ?>
        <table class="form-table">
            <tbody>
                <tr>
                    <th scope="row"><label for="comyli_table_id">Datenquelle / Datenbank</label></th>
                    <td>
                        <select id="comyli_table_id" name="comyli_table_id" style="min-width:320px; max-width:100%;">
                            <option value="0" <?php selected($currentTableId, 0); ?>>Lokale WordPress-Datenbank (Standard)</option>
                            <?php foreach ($tableOptions as $opt): ?>
                                <option value="<?php echo esc_attr($opt['id']); ?>" <?php selected($currentTableId, $opt['id']); ?>>
                                    <?php echo esc_html($opt['title'] . ' (DB: ' . $opt['db_info'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">
                            Wählen Sie eine definierte Tabelle, um deren Datenbankverbindung (Server, Port, Benutzer, Passwort) für diese Abfrage zu nutzen, oder wählen Sie die Standard-WordPress-Datenbank.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="comyli_capability">Erforderliche Berechtigung (Capability)</label></th>
                    <td>
                        <select id="comyli_capability" name="comyli_capability" class="comyli-cap-select2" style="width:100%; min-width:320px;">
                            <option value="" <?php selected((string)$currentCap, ''); ?>>— Keine Capability (Jeder darf zugreifen) —</option>
                            <?php if (!empty($currentCap) && !in_array($currentCap, $systemCaps, true)): ?>
                                <option value="<?php echo esc_attr($currentCap); ?>" selected><?php echo esc_html($currentCap); ?> (Benutzerdefiniert)</option>
                            <?php endif; ?>
                            <?php foreach ($systemCaps as $cap): ?>
                                <option value="<?php echo esc_attr($cap); ?>" <?php selected($currentCap, $cap); ?>>
                                    <?php echo esc_html($cap); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">
                            Wählen Sie eine im System vorhandene WordPress-Capability aus oder tippen Sie eine eigene ein. Bleibt das Feld leer, kann jeder (auch ohne spezielle Berechtigung oder Anmeldung) auf diese Abfrage zugreifen.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="comyli_description">Kurzbeschreibung (für Abfrage-Listen)</label></th>
                    <td>
                        <input type="text" id="comyli_description" name="comyli_description" value="<?php echo esc_attr($desc); ?>" class="large-text" placeholder="z. B. Auslastungsquote aller Gemeinschaftsunterkünfte nach Kommunen">
                        <p class="description">Wird im Block <em>CoMyLi Abfrage-Liste</em> und in Übersichten angezeigt.</p>
                    </td>
                </tr>

            </tbody>
        </table>

        <script>
        jQuery(document).ready(function($) {
            if (typeof $.fn.select2 !== 'undefined') {
                $('#comyli_capability').select2({
                    placeholder: {
                        id: '',
                        text: '— Keine Capability (Jeder darf zugreifen) —'
                    },
                    allowClear: true,
                    tags: true,
                    width: 'resolve'
                }).on('select2:clear', function() {
                    $(this).val('').trigger('change');
                });
            }
        });
        </script>
        <?php
    }

    public function renderSchedulerBox(\WP_Post $post): void {
        $interval = get_post_meta($post->ID, QueryScheduler::META_INTERVAL, true) ?: 'none';
        $lastRun  = (int)get_post_meta($post->ID, QueryScheduler::META_LAST_RUN, true);
        $nextRun  = (int)get_post_meta($post->ID, QueryScheduler::META_NEXT_RUN, true);
        $archives = get_post_meta($post->ID, QueryScheduler::META_ARCHIVES, true);
        if (!is_array($archives)) {
            $archives = [];
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status notice after redirect
        if (isset($_GET['comyli_archived'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $msg = sanitize_text_field(Config::scalar_input($_GET, 'comyli_msg'));
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ($_GET['comyli_archived'] === '1') {
                echo '<div class="notice notice-success is-dismissible" style="margin:10px 0;"><p>' . esc_html($msg ?: 'Abfrage erfolgreich ausgeführt und archiviert.') . '</p></div>';
            } else {
                echo '<div class="notice notice-error is-dismissible" style="margin:10px 0;"><p>' . esc_html($msg ?: 'Fehler bei der Archivierung.') . '</p></div>';
            }
        }
        ?>
        <table class="form-table">
            <tbody>
                <tr>
                    <th scope="row"><label for="comyli_schedule_interval">Ausführungs-Intervall</label></th>
                    <td>
                        <select id="comyli_schedule_interval" name="comyli_schedule_interval" style="min-width:260px;">
                            <option value="none" <?php selected($interval, 'none'); ?>>Deaktiviert (Keine automatische Archivierung)</option>
                            <option value="daily" <?php selected($interval, 'daily'); ?>>Täglich</option>
                            <option value="weekly" <?php selected($interval, 'weekly'); ?>>Wöchentlich</option>
                            <option value="monthly" <?php selected($interval, 'monthly'); ?>>Monatlich (alle 30 Tage)</option>
                        </select>
                        <p class="description">
                            Wird per WP-Cron bei erstmöglicher Gelegenheit ausgeführt. Das Abfrageergebnis wird als CSV-Datei auf dem Server archiviert und steht zum Download bereit.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Status</th>
                    <td>
                        <div style="font-size:13px; line-height:1.8;">
                            <strong>Letzte Archivierung:</strong> 
                            <?php echo $lastRun ? esc_html(wp_date('d.m.Y H:i:s', $lastRun)) : '<em>Noch nie ausgeführt</em>'; ?><br>
                            
                            <strong>Nächste geplante Ausführung:</strong> 
                            <?php 
                            if ($interval === 'none') {
                                echo '<em>Inaktiv</em>';
                            } elseif ($nextRun > 0) {
                                echo esc_html(wp_date('d.m.Y H:i:s', $nextRun));
                                if ($nextRun <= time()) {
                                    echo ' <span style="color:#d97706; font-weight:bold;">(fällig bei nächstem Aufruf)</span>';
                                }
                            } else {
                                echo '<em>Ausstehend beim nächsten Lauf</em>';
                            }
                            ?>
                        </div>
                        <?php if ($post->post_status === 'publish'): 
                            $manualUrl = wp_nonce_url(
                                add_query_arg([
                                    'action'   => 'comyli_run_archive_now',
                                    'query_id' => $post->ID,
                                ], admin_url('admin-post.php')),
                                'comyli_manual_archive_' . $post->ID
                            );
                        ?>
                            <div style="margin-top:10px;">
                                <a href="<?php echo esc_url($manualUrl); ?>" class="button button-secondary">
                                    ▶ Jetzt manuell ausführen & archivieren
                                </a>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>

        <h4 style="margin:20px 0 10px 0; border-top:1px solid #ccd0d4; padding-top:15px;">Archivierte CSV-Dateien (<?php echo absint(count($archives)); ?>)</h4>
        <?php if (empty($archives)): ?>
            <p style="color:#64748b; font-style:italic;">Noch keine Archive vorhanden. Aktivieren Sie ein Intervall oder führen Sie die Abfrage manuell aus.</p>
        <?php else: ?>
            <table class="widefat striped" style="max-width:100%; font-size:12px;">
                <thead>
                    <tr>
                        <th>Erstellt am</th>
                        <th>Dateiname</th>
                        <th>Zeilen</th>
                        <th>Größe</th>
                        <th style="text-align:right;">Aktionen</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($archives as $arc): 
                        $downloadUrl = wp_nonce_url(
                            add_query_arg([
                                'action'     => 'comyli_download_archive',
                                'query_id'   => $post->ID,
                                'archive_id' => $arc['id'],
                            ], admin_url('admin-post.php')),
                            'comyli_download_archive_' . $post->ID
                        );

                        $deleteUrl = wp_nonce_url(
                            add_query_arg([
                                'action'     => 'comyli_delete_archive',
                                'query_id'   => $post->ID,
                                'archive_id' => $arc['id'],
                            ], admin_url('admin-post.php')),
                            'comyli_delete_archive_' . $post->ID
                        );
                    ?>
                        <tr>
                            <td><strong><?php echo esc_html(wp_date('d.m.Y H:i:s', (int)($arc['created_at'] ?? 0))); ?></strong></td>
                            <td><code><?php echo esc_html($arc['filename'] ?? ''); ?></code></td>
                            <td><?php echo esc_html(number_format_i18n((int)($arc['row_count'] ?? 0))); ?></td>
                            <td><?php echo esc_html((string)size_format((int)($arc['file_size'] ?? 0))); ?></td>
                            <td style="text-align:right;">
                                <a href="<?php echo esc_url($downloadUrl); ?>" class="button button-small button-primary" style="margin-right:5px;">
                                    ⬇ CSV herunterladen
                                </a>
                                <a href="<?php echo esc_url($deleteUrl); ?>" class="button button-small" style="color:#dc2626; border-color:#dc2626;" onclick="return confirm('Archiv wirklich löschen?');">
                                    Löschen
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    public function renderCustomCssBox(\WP_Post $post): void {
        $customCss = (string)get_post_meta($post->ID, self::META_CUSTOM_CSS, true);
        ?>
        <div style="margin-bottom:10px;">
            <p class="description">
                Geben Sie hier spezifisches CSS für diese Abfrage ein. Das CSS wird automatisch angewendet, wenn diese Abfrage gerendert wird.
            </p>
            <div id="comyli_query_css_editor" style="width:100%; min-height:180px; font-family:monospace; font-size:13px; background:#fff; border:1px solid #ccd0d4; padding:12px; box-sizing:border-box; border-radius:4px; line-height:1.5;"></div>
            <textarea id="comyli_query_custom_css" name="comyli_query_custom_css" style="display:none;"><?php echo esc_textarea($customCss); ?></textarea>
        </div>
        <div style="background:#f8fafc; border-left:4px solid #0284c7; padding:8px 12px; font-size:12px; color:#334155;">
            <strong>Hilfreiche CSS-Selektoren für Abfrage-Ergebnisse:</strong><br>
            <code>.comyli .td[data-col="Spaltenname"] { font-weight: bold; }</code> (Bestimmte Spalte hervorheben)<br>
            <code>.comyli .td[data-col="Beschreibung"] { width: 350px; }</code> (Spaltenbreite anpassen)<br>
            <code>.comyli .tr:hover { background-color: #f8fafc; }</code> (Zeilen-Highlight)<br>
            <code>.comyli .comyli-colnames-row &gt; .td { font-weight: bold; background: #e2e8f0; }</code> (Spaltenüberschriften formatieren)
        </div>
        <script>
        jQuery(document).ready(function($) {
            const editorEl = document.getElementById('comyli_query_css_editor');
            const hiddenEl = document.getElementById('comyli_query_custom_css');
            if (typeof CodeJar !== 'undefined' && editorEl && hiddenEl) {
                const highlight = el => {
                    if (typeof Prism !== 'undefined' && Prism.languages && Prism.languages.css) {
                        el.innerHTML = Prism.highlight(el.textContent, Prism.languages.css, 'css');
                    } else {
                        el.textContent = el.textContent;
                    }
                };
                const jar = CodeJar(editorEl, highlight);
                jar.updateCode(hiddenEl.value);
                jar.onUpdate(code => {
                    hiddenEl.value = code;
                });
            } else if (editorEl && hiddenEl) {
                editorEl.style.display = 'none';
                hiddenEl.style.display = 'block';
                hiddenEl.style.width = '100%';
                hiddenEl.style.minHeight = '180px';
                hiddenEl.style.fontFamily = 'monospace';
            }
        });
        </script>
        <?php
    }

    public function renderCustomJsBox(\WP_Post $post): void {
        $customJs = (string)get_post_meta($post->ID, self::META_CUSTOM_JS, true);
        ?>
        <div style="margin-bottom:10px;">
            <p class="description">
                Geben Sie hier spezifisches JavaScript für diese Abfrage ein. Das Script wird automatisch ausgeführt, wenn diese Abfrage gerendert wird.
            </p>
            <div id="comyli_query_js_editor" style="width:100%; min-height:180px; font-family:monospace; font-size:13px; background:#fff; border:1px solid #ccd0d4; padding:12px; box-sizing:border-box; border-radius:4px; line-height:1.5;"></div>
            <textarea id="comyli_query_custom_js" name="comyli_query_custom_js" style="display:none;"><?php echo esc_textarea($customJs); ?></textarea>
        </div>
        <div style="background:#f8fafc; border-left:4px solid #f59e0b; padding:8px 12px; font-size:12px; color:#334155;">
            <strong>JavaScript-Hinweis:</strong><br>
            Sie können Standard-JavaScript oder jQuery (<code>jQuery(document).ready(function($) { ... })</code>) verwenden.<br>
            Die Abfrageergebnisse stehen im DOM unter <code>.comyli</code> zur Verfügung.
        </div>
        <script>
        jQuery(document).ready(function($) {
            const editorEl = document.getElementById('comyli_query_js_editor');
            const hiddenEl = document.getElementById('comyli_query_custom_js');
            if (typeof CodeJar !== 'undefined' && editorEl && hiddenEl) {
                const highlight = el => {
                    if (typeof Prism !== 'undefined' && Prism.languages && (Prism.languages.javascript || Prism.languages.js)) {
                        const lang = Prism.languages.javascript || Prism.languages.js;
                        el.innerHTML = Prism.highlight(el.textContent, lang, 'javascript');
                    } else {
                        el.textContent = el.textContent;
                    }
                };
                const jar = CodeJar(editorEl, highlight);
                jar.updateCode(hiddenEl.value);
                jar.onUpdate(code => {
                    hiddenEl.value = code;
                });
            } else if (editorEl && hiddenEl) {
                editorEl.style.display = 'none';
                hiddenEl.style.display = 'block';
                hiddenEl.style.width = '100%';
                hiddenEl.style.minHeight = '180px';
                hiddenEl.style.fontFamily = 'monospace';
            }
        });
        </script>
        <?php
    }

    public function renderUsageBox(\WP_Post $post): void {
        $slug = $post->post_name ?: sanitize_title($post->post_title ?: 'abfrage-' . $post->ID);
        $shortcode = '[comyli_table query="' . $slug . '" layout="clean"]';
        ?>
        <p><strong>Query-Bezeichner:</strong><br>
        <code><?php echo esc_html($slug); ?></code></p>

        <p><strong>Shortcode:</strong><br>
        <input type="text" readonly value="<?php echo esc_attr($shortcode); ?>" style="width:100%; font-family:monospace; font-size:12px;" onclick="this.select();"></p>

        <p><strong>Gutenberg-Block:</strong><br>
        Fügen Sie den Block <em>CoMyLi Tabelle</em> ein und wählen Sie <code><?php echo esc_html($slug); ?></code> als Abfrage.</p>

        <p><strong>In Abfrage-Liste anzeigen:</strong><br>
        Mit dem Block <em>CoMyLi Abfrage-Liste</em> (oder <code>[comyli_query_list]</code>) wird diese Abfrage allen berechtigten Nutzern automatisch im Dashboard angeboten.</p>
        <?php
    }

    public function setCustomColumns(array $columns): array {
        $newCols = [];
        $newCols['cb'] = $columns['cb'] ?? '<input type="checkbox" />';
        $newCols['title'] = 'Abfragetitel';
        $newCols['slug'] = 'Bezeichner (Slug)';
        $newCols['table'] = 'Datenquelle / DB';
        $newCols['category'] = 'Kategorie';
        $newCols['capability'] = 'Erforderliche Capability';
        $newCols['archive'] = 'Archivierung';
        $newCols['shortcode'] = 'Shortcode';
        $newCols['date'] = 'Erstellt / Geändert';
        return $newCols;
    }

    public function renderCustomColumn(string $column, int $post_id): void {
        $post = get_post($post_id);
        switch ($column) {
            case 'slug':
                echo '<code>' . esc_html($post->post_name) . '</code>';
                break;
            case 'table':
                $tableId = (int)get_post_meta($post_id, self::META_TABLE_ID, true);
                if ($tableId > 0) {
                    $tbl = get_post($tableId);
                    if ($tbl) {
                        $editUrl = get_edit_post_link($tableId) ?: '';
                        echo '<a href="' . esc_url($editUrl) . '"><strong>' . esc_html($tbl->post_title) . '</strong></a>';
                    } else {
                        echo '<span style="color:#64748b;">Tabelle #' . absint($tableId) . '</span>';
                    }
                } else {
                    echo '<span style="color:#0284c7;">WordPress-DB</span>';
                }
                break;
            case 'category':
                $categories = get_the_category($post_id);
                if (!empty($categories)) {
                    $catLinks = [];
                    foreach ($categories as $cat) {
                        $catUrl = add_query_arg([
                            'post_type'     => self::POST_TYPE,
                            'category_name' => $cat->slug,
                        ], 'edit.php');
                        $catLinks[] = '<a href="' . esc_url($catUrl) . '" style="background:#e0f2fe; color:#0369a1; padding:2px 8px; border-radius:12px; font-size:11px; text-decoration:none; font-weight:500;">' . esc_html($cat->name) . '</a>';
                    }
                    echo implode(' ', $catLinks);
                } else {
                    $legacyCat = get_post_meta($post_id, self::META_CATEGORY, true);
                    echo $legacyCat ? '<span style="background:#f1f5f9; color:#475569; padding:2px 8px; border-radius:12px; font-size:11px;">' . esc_html($legacyCat) . '</span>' : '—';
                }
                break;
            case 'capability':
                $cap = get_post_meta($post_id, self::META_CAPABILITY, true);
                if (empty($cap)) {
                    echo '<span style="color:#059669; font-weight:600;">✓ Öffentlich (für alle)</span>';
                } elseif ($cap === 'manage_options') {
                    echo '<span style="color:#dc2626; font-weight:600;">🔒 Admin (manage_options)</span>';
                } else {
                    echo '<span style="background:#fef3c7; color:#92400e; padding:3px 8px; border-radius:4px; font-family:monospace; font-size:11px; font-weight:600;">🔒 ' . esc_html($cap) . '</span>';
                }
                break;
            case 'archive':
                $interval = get_post_meta($post_id, QueryScheduler::META_INTERVAL, true) ?: 'none';
                $archives = get_post_meta($post_id, QueryScheduler::META_ARCHIVES, true);
                $count = is_array($archives) ? count($archives) : 0;
                
                $labels = [
                    'daily'   => 'Täglich',
                    'weekly'  => 'Wöchentlich',
                    'monthly' => 'Monatlich',
                    'none'    => '—',
                ];
                $intLabel = $labels[$interval] ?? '—';
                echo '<strong>' . esc_html($intLabel) . '</strong>';
                if ($count > 0) {
                    echo '<br><span style="color:#64748b; font-size:11px;">' . absint($count) . ' Archive</span>';
                }
                break;
            case 'shortcode':
                $slug = $post->post_name ?: 'abfrage-' . $post_id;
                echo '<input type="text" readonly value="[comyli_table query=&quot;' . esc_attr($slug) . '&quot; layout=&quot;clean&quot;]" style="width:100%; font-size:11px; font-family:monospace;" onclick="this.select();">';
                break;
        }
    }

    public function savePost(int $post_id): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        $queryNonce = sanitize_text_field(Config::scalar_input($_POST, 'comyli_query_nonce'));
        if ($queryNonce === '' || !wp_verify_nonce($queryNonce, 'comyli_save_query_meta')) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        // Save SQL in post_content if not already persisted by filterPostData
        if (isset($_POST['comyli_sql_code']) && is_scalar($_POST['comyli_sql_code'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw SQL must preserve <, >, quotes
            $sql = Config::scalar_input($_POST, 'comyli_sql_code');
            $currentPost = get_post($post_id);
            if ($currentPost && $currentPost->post_content !== $sql) {
                global $wpdb;
                $wpdb->update(
                    $wpdb->posts,
                    ['post_content' => $sql],
                    ['ID' => $post_id]
                );
                clean_post_cache($post_id);
            }
        }

        // Meta fields
        $cap = trim(sanitize_text_field(Config::scalar_input($_POST, 'comyli_capability')));
        if ($cap === '') {
            delete_post_meta($post_id, self::META_CAPABILITY);
        } else {
            update_post_meta($post_id, self::META_CAPABILITY, wp_slash($cap));
        }
        if (isset($_POST['comyli_description'])) {
            update_post_meta($post_id, self::META_DESCRIPTION, wp_slash(sanitize_text_field(Config::scalar_input($_POST, 'comyli_description'))));
        }
        if (isset($_POST['comyli_category'])) {
            update_post_meta($post_id, self::META_CATEGORY, wp_slash(sanitize_text_field(Config::scalar_input($_POST, 'comyli_category'))));
        }

        if (isset($_POST['comyli_query_custom_css'])) {
            $rawCss = Config::strip_tag_wrapper(Config::scalar_input($_POST, 'comyli_query_custom_css'), 'style');
            update_post_meta($post_id, self::META_CUSTOM_CSS, wp_slash($rawCss));
        }

        if (isset($_POST['comyli_query_custom_js']) && current_user_can('unfiltered_html')) {
            $rawJs = Config::strip_tag_wrapper(Config::scalar_input($_POST, 'comyli_query_custom_js'), 'script');
            update_post_meta($post_id, self::META_CUSTOM_JS, wp_slash($rawJs));
        }
        
        // Associated table / external DB
        $tableId = absint(Config::scalar_input($_POST, 'comyli_table_id', '0'));
        update_post_meta($post_id, self::META_TABLE_ID, $tableId);

        // Schedule interval
        if (isset($_POST['comyli_schedule_interval'])) {
            $newInterval = sanitize_key(Config::scalar_input($_POST, 'comyli_schedule_interval', 'none'));
            QueryScheduler::sync_schedule_meta($post_id, $newInterval, true);
        }

        self::clear_cache();
        wp_cache_delete('ha_comyli_query_counts', 'ha_comyli');
    }

    /**
     * Extracts all capabilities present across all user roles in WordPress.
     *
     * @return array<int, string>
     */
    public static function get_all_system_capabilities(): array {
        global $wp_roles;
        if (!isset($wp_roles)) {
            $wp_roles = new \WP_Roles();
        }

        $caps = [];
        if (!empty($wp_roles->roles) && is_array($wp_roles->roles)) {
            foreach ($wp_roles->roles as $roleKey => $roleData) {
                if (!empty($roleData['capabilities']) && is_array($roleData['capabilities'])) {
                    foreach ($roleData['capabilities'] as $capName => $granted) {
                        $caps[$capName] = true;
                    }
                }
            }
        }

        // Standard WordPress Core capabilities
        $coreCaps = [
            'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_options',
            'edit_pages', 'publish_pages', 'upload_files', 'moderate_comments',
        ];
        foreach ($coreCaps as $c) {
            $caps[$c] = true;
        }

        $list = array_keys($caps);
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /**
     * Retrieves the raw SQL code of a query by its slug, title or post ID.
     * Optionally prioritizes queries associated with a specific table ID.
     */
    public static function get_query_sql(string $queryIdentifier, ?int $tableId = null): ?string {
        $post = self::find_query_post($queryIdentifier, $tableId);
        if ($post && !empty($post->post_content)) {
            return $post->post_content;
        }
        return null;
    }

    /**
     * Retrieves the required capability for a given query identifier.
     * Optionally prioritizes queries associated with a specific table ID.
     */
    public static function get_query_capability(string $queryIdentifier, ?int $tableId = null): string {
        $post = self::find_query_post($queryIdentifier, $tableId);
        if ($post) {
            $cap = get_post_meta($post->ID, self::META_CAPABILITY, true);
            if ($cap !== '') {
                return $cap;
            }
        }
        return '';
    }

    /**
     * Returns an array of all available queries that the given user has permission to view.
     * 
     * @param int|null $userId User ID to check against (defaults to current logged-in user).
     * @param string|null $category Optional category filter.
     * @return array<int, array<string, mixed>>
     */
    public static function get_available_queries(?int $userId = null, ?string $category = null): array {
        $args = [
            'post_type'      => self::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ];

        $posts = get_posts($args);
        $available = [];

        foreach ($posts as $p) {
            $slug = $p->post_name ?: 'abfrage-' . $p->ID;
            $terms = get_the_category($p->ID);
            $catNames = !empty($terms) ? wp_list_pluck($terms, 'name') : [];
            $catSlugs = !empty($terms) ? wp_list_pluck($terms, 'slug') : [];
            $legacyCat = get_post_meta($p->ID, self::META_CATEGORY, true);
            if (!empty($legacyCat) && !in_array($legacyCat, $catNames, true)) {
                $catNames[] = $legacyCat;
            }

            if ($category) {
                $match = false;
                foreach ($catNames as $cn) {
                    if (strcasecmp($cn, $category) === 0) {
                        $match = true;
                        break;
                    }
                }
                if (!$match) {
                    foreach ($catSlugs as $cs) {
                        if (strcasecmp($cs, $category) === 0) {
                            $match = true;
                            break;
                        }
                    }
                }
                if (!$match) {
                    continue;
                }
            }

            $cap = get_post_meta($p->ID, self::META_CAPABILITY, true);
            $canView = true;

            if (!empty($cap) && function_exists('current_user_can')) {
                if ($userId) {
                    $canView = user_can($userId, 'manage_options') || user_can($userId, $cap);
                } else {
                    $canView = current_user_can('manage_options') || current_user_can($cap);
                }
            }

            if ($canView) {
                $available[] = [
                    'id'          => $p->ID,
                    'title'       => $p->post_title,
                    'slug'        => $slug,
                    'capability'  => $cap,
                    'description' => get_post_meta($p->ID, self::META_DESCRIPTION, true),
                    'category'    => implode(', ', $catNames),
                    'categories'  => $catNames,
                    'shortcode'   => '[comyli_table query="' . $slug . '" layout="clean"]',
                ];
            }
        }

        return $available;
    }

    /**
     * Intercept post save to write SQL code into post_content prior to revision creation.
     */
    public function filterPostData(array $data, array $postarr): array {
        if (($data['post_type'] ?? '') === self::POST_TYPE && isset($_POST['comyli_sql_code']) && is_scalar($_POST['comyli_sql_code'])) {
            $queryNonce = sanitize_text_field(Config::scalar_input($_POST, 'comyli_query_nonce'));
            if ($queryNonce !== '' && wp_verify_nonce($queryNonce, 'comyli_save_query_meta')) {
                // wp_insert_post() expects slashed data and applies wp_unslash() internally
                $data['post_content'] = wp_slash(Config::scalar_input($_POST, 'comyli_sql_code'));
            }
        }
        return $data;
    }

    /**
     * Customize field labels on the revision diff screen.
     */
    public function filterRevisionFields(array $fields, mixed $post): array {
        $postType = is_array($post) ? ($post['post_type'] ?? '') : ($post->post_type ?? '');
        if ($postType === self::POST_TYPE) {
            $fields['post_title'] = 'Abfragetitel';
            $fields['post_content'] = 'SQL-Abfragecode';
        }
        return $fields;
    }

    /**
     * Include QueryManager metadata keys in revisions.
     */
    public function filterRevisionMetaKeys(array $keys): array {
        $keys[] = self::META_TABLE_ID;
        $keys[] = self::META_CAPABILITY;
        $keys[] = self::META_DESCRIPTION;
        $keys[] = self::META_CUSTOM_CSS;
        $keys[] = self::META_CUSTOM_JS;
        return $keys;
    }

    /**
     * Restore metadata when restoring a revision.
     */
    public function restoreRevisionMeta(int $postId, int $revisionId): void {
        $parent = get_post($postId);
        if (!$parent || $parent->post_type !== self::POST_TYPE) {
            return;
        }

        $metaKeys = [self::META_TABLE_ID, self::META_CAPABILITY, self::META_DESCRIPTION, self::META_CUSTOM_CSS, self::META_CUSTOM_JS];
        foreach ($metaKeys as $metaKey) {
            if ($metaKey === self::META_CUSTOM_JS && !current_user_can('unfiltered_html')) {
                continue;
            }
            if (metadata_exists('post', $revisionId, $metaKey)) {
                $metaVal = get_metadata('post', $revisionId, $metaKey, true);
                update_post_meta($postId, $metaKey, wp_slash($metaVal));
            }
        }
    }

    /**
     * Checks whether the current user is allowed to resolve a given query post status.
     */
    private static function canResolvePostStatus(\WP_Post $post): bool {
        if ($post->post_status === 'publish') {
            return true;
        }
        if ($post->post_status === 'draft' && function_exists('current_user_can') && current_user_can('edit_post', $post->ID)) {
            return true;
        }
        return false;
    }

    /**
     * Finds a comyli_query post by slug, post name, title or ID.
     * Optionally prioritizes queries associated with a specific table ID.
     */
    public static function find_query_post(string $queryIdentifier, ?int $tableId = null): ?\WP_Post {
        $clean = trim($queryIdentifier);
        if ($clean === '') {
            return null;
        }

        $canEdit = function_exists('current_user_can') && current_user_can('edit_posts');
        $cacheKey = ($canEdit ? 'ed:' : 'pub:') . ($tableId ?? 0) . ':' . strtolower($clean);
        if (array_key_exists($cacheKey, self::$queryPostCache)) {
            return self::$queryPostCache[$cacheKey];
        }

        $allowedStatuses = $canEdit ? ['publish', 'draft'] : 'publish';
        
        // 1. By ID if numeric
        if (is_numeric($clean)) {
            $p = get_post((int)$clean);
            if ($p && $p->post_type === self::POST_TYPE && self::canResolvePostStatus($p)) {
                self::$queryPostCache[$cacheKey] = $p;
                return $p;
            }
        }

        // 2. If tableId provided, prioritize queries linked to that table
        if ($tableId && $tableId > 0) {
            $tablePosts = get_posts([
                'post_type'      => self::POST_TYPE,
                'posts_per_page' => -1,
                'post_status'    => $allowedStatuses,
                'meta_key'       => self::META_TABLE_ID,
                'meta_value'     => $tableId,
            ]);
            foreach ($tablePosts as $tp) {
                if (($tp->post_name === sanitize_title($clean) || strcasecmp($tp->post_title, $clean) === 0) && self::canResolvePostStatus($tp)) {
                    self::$queryPostCache[$cacheKey] = $tp;
                    return $tp;
                }
            }
        }

        // 3. By post_name (slug)
        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'name'           => sanitize_title($clean),
            'posts_per_page' => 1,
            'post_status'    => $allowedStatuses,
        ]);
        if (!empty($posts) && self::canResolvePostStatus($posts[0])) {
            self::$queryPostCache[$cacheKey] = $posts[0];
            return $posts[0];
        }

        // 3b. By underscore / dash variation (skip redundant query when unchanged)
        $altName = str_contains($clean, '_') ? str_replace('_', '-', $clean) : str_replace('-', '_', $clean);
        if ($altName !== $clean) {
            $posts = get_posts([
                'post_type'      => self::POST_TYPE,
                'name'           => sanitize_title($altName),
                'posts_per_page' => 1,
                'post_status'    => $allowedStatuses,
            ]);
            if (!empty($posts) && self::canResolvePostStatus($posts[0])) {
                self::$queryPostCache[$cacheKey] = $posts[0];
                return $posts[0];
            }
        }

        // 4. By exact title
        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'title'          => $clean,
            'posts_per_page' => 1,
            'post_status'    => $allowedStatuses,
        ]);
        if (!empty($posts) && self::canResolvePostStatus($posts[0])) {
            self::$queryPostCache[$cacheKey] = $posts[0];
            return $posts[0];
        }

        self::$queryPostCache[$cacheKey] = null;
        return null;
    }
}
