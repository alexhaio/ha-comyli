<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * Handles WordPress REST API endpoints for high-performance AJAX routing.
 */
class RestApi {
    private Config $pluginConfig;

    public function __construct(Config $pluginConfig) {
        $this->pluginConfig = $pluginConfig;
    }

    public function register(): void {
        add_action('rest_api_init', [$this, 'registerEndpoints']);
    }

    public function registerEndpoints(): void {
        register_rest_route('comyli/v1', '/heartbeat', [
            'methods' => 'GET',
            'callback' => [$this, 'handleHeartbeat'],
            'permission_callback' => '__return_true', 
        ]);

        register_rest_route('comyli/v1', '/syncState', [
            'methods' => 'POST',
            'callback' => [$this, 'handleSyncState'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('comyli/v1', '/save', [
            'methods' => 'POST',
            'callback' => [$this, 'handleSave'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('comyli/v1', '/user-columns', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handleSaveUserColumns'],
            'permission_callback' => static function (): bool {
                return function_exists('is_user_logged_in') && is_user_logged_in();
            },
        ]);

        // AP4: Headless REST-API Endpoints
        register_rest_route('comyli/v1', '/query/(?P<name>[a-zA-Z0-9_-]+)', [
            'methods'             => 'GET',
            'callback'            => [$this, 'api_execute_query'],
            'permission_callback' => [$this, 'api_check_query_permission'],
        ]);

        register_rest_route('comyli/v1', '/table/(?P<name>[a-zA-Z0-9_-]+)', [
            'methods'             => ['GET', 'POST', 'PUT', 'DELETE'],
            'callback'            => [$this, 'api_handle_table'],
            'permission_callback' => [$this, 'api_check_table_permission'],
        ]);

        // Admin REST-API endpoints for comyli table configurations and DB schema
        register_rest_route('comyli/v1', '/table-configs', [
            'methods'             => 'GET',
            'callback'            => [$this, 'api_list_table_configs'],
            'permission_callback' => [$this, 'api_check_table_configs_permission'],
        ]);

        register_rest_route('comyli/v1', '/table-config/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'api_get_table_config'],
                'permission_callback' => [$this, 'api_check_table_config_permission'],
            ],
            [
                'methods'             => ['POST', 'PUT', 'PATCH'],
                'callback'            => [$this, 'api_update_table_config'],
                'permission_callback' => [$this, 'api_check_table_config_permission'],
            ],
        ]);

        register_rest_route('comyli/v1', '/table-config/(?P<id>\d+)/schema', [
            'methods'             => 'GET',
            'callback'            => [$this, 'api_get_table_config_schema'],
            'permission_callback' => [$this, 'api_check_table_config_permission'],
        ]);
    }

    private function bootstrapConfig(\WP_REST_Request $request): array {
        require_once dirname(__DIR__) . '/sql-admin/index.php';

        $postConfig = [];
        $ctxData = [];

        $ctxToken = (string)$request->get_param('comyli_ctx');
        if ($ctxToken !== '') {
            $verified = Shortcode::verifyContext($ctxToken);
            if ($verified === null) {
                return [];
            }
            $ctxData = $verified;
        }

        $postId = (int)($ctxData['comyli_id'] ?? $request->get_param('comyli_id'));

        if ($postId > 0) {
            $resolved = ConnectionManager::resolve_table_config($postId, true);
            if ($resolved) {
                $postConfig = $resolved;
            } elseif (!empty($ctxData)) {
                $post = get_post($postId);
                if ($post && !post_password_required($post) && ($post->post_status === 'publish' || ($post->post_status === 'draft' && current_user_can('edit_post', $post->ID)))) {
                    if ($post->post_type === 'comyli') {
                        return [];
                    }
                    $tableToResolve = '';
                    if (!empty($ctxData['table']) || !empty($ctxData['tables'])) {
                        $tableToResolve = trim(explode(',', (string)($ctxData['table'] ?: $ctxData['tables']))[0]);
                    }
                    if ($tableToResolve !== '') {
                        $resolvedTbl = ConnectionManager::resolve_table_config($tableToResolve, true);
                        if ($resolvedTbl) {
                            $postConfig = array_merge($resolvedTbl, $postConfig);
                            $postId = (int)($resolvedTbl['comyli_id'] ?? $postId);
                        }
                    }
                } else {
                    return [];
                }
            } else {
                // Unsigned requests without comyli_ctx cannot target arbitrary posts/pages
                return [];
            }
        } elseif (!empty($ctxData)) {
            if (!empty($ctxData['table']) || !empty($ctxData['tables'])) {
                $firstTable = trim(explode(',', (string)($ctxData['table'] ?: $ctxData['tables']))[0]);
                $resolved = ConnectionManager::resolve_table_config($firstTable, true);
                if ($resolved) {
                    $postConfig = $resolved;
                    $postId = (int)($resolved['comyli_id'] ?? 0);
                }
            } elseif (!empty($ctxData['query']) || !empty($ctxData['qry'])) {
                $qIdent = (string)($ctxData['query'] ?: $ctxData['qry']);
                $queryPost = QueryManager::find_query_post($qIdent);
                if ($queryPost) {
                    $tableId = (int)get_post_meta($queryPost->ID, QueryManager::META_TABLE_ID, true);
                    if ($tableId > 0) {
                        $resolved = ConnectionManager::resolve_table_config($tableId, true);
                        if ($resolved) {
                            $postConfig = $resolved;
                            $postId = (int)($resolved['comyli_id'] ?? 0);
                        }
                    }
                }
            }
        }

        if (!empty($ctxData)) {
            $postConfig = array_merge($postConfig, $ctxData);
        }

        if (!empty($postConfig['table']) && empty($postConfig['tables'])) {
            $postConfig['tables'] = $postConfig['table'];
        }

        $hasQuery = !empty($postConfig['query']) || !empty($postConfig['qry']);
        if (empty($postConfig['tables']) && $postId <= 0 && !$hasQuery) {
            return [];
        }

        $config = array_merge($this->pluginConfig->plugin, $postConfig);
        $config['comyli_id'] = $postId;
        $config['is_wp'] = true;
        $config['prevent_auto_run'] = true;
        $config['unslash'] = static function($value) {
            return function_exists('wp_unslash') ? \wp_unslash($value) : stripslashes_deep($value);
        };
        $config['csrf_generator'] = static function(): string {
            return function_exists('wp_create_nonce') ? wp_create_nonce('comyli_row_action') : '';
        };
        $config['csrf_validator'] = static function(?string $token): bool {
            return $token !== null && function_exists('wp_verify_nonce') && (bool)wp_verify_nonce($token, 'comyli_row_action');
        };

        try {
            $config['mysqli'] = ConnectionManager::get_connection_for_config($config);
        } catch (\Exception $e) {
            return [];
        }

        if (is_array($config['tables'] ?? null)) {
            $tablesArr = array_values(array_filter(array_map('trim', $config['tables'])));
        } else {
            $tablesArr = array_values(array_filter(array_map('trim', explode(',', (string)($config['tables'] ?? '')))));
        }
        $config['tables'] = $tablesArr;
        $config['stdTbl'] = $tablesArr[0] ?? (string)($config['table'] ?? '');

        $queryToCheck = !empty($config['query']) ? (string)$config['query'] : (string)($config['qry'] ?? '');
        if ($queryToCheck !== '' && class_exists(Permissions::class) && !Permissions::can_view_query($queryToCheck, $postId ?: null)) {
            return [];
        }

        if ($queryToCheck === '' && class_exists(Permissions::class)) {
            foreach ($tablesArr as $tblCheck) {
                if ($tblCheck !== '' && !Permissions::can_view_table($tblCheck, $postId ?: null)) {
                    return [];
                }
            }
        }

        $activeTbl = (string)($config['table'] ?: $config['stdTbl']);
        $canEditPerm = true;
        if ($activeTbl !== '' && class_exists(Permissions::class)) {
            $canEditPerm = Permissions::can_edit_table($activeTbl, $postId ?: null);
        }
        $explicitEditFalse = array_key_exists('edit', $ctxData) && empty($ctxData['edit']);

        if ($explicitEditFalse || !$canEditPerm) {
            $config['_comyli_edit_locked'] = true;
        }
        if (!empty($config['edit']) && !$canEditPerm) {
            $config['edit'] = false;
        }

        $config = apply_filters('comyli_config', $config, $config['stdTbl']);
        if (!empty($config['stdTbl'])) {
            $config = apply_filters('comyli_config_' . $config['stdTbl'], $config);
        }

        if (!empty($config['_comyli_edit_locked']) || !$canEditPerm) {
            $config['edit'] = 0;
        }

        $config['where'] = Shortcode::normalizeWhere($config['where'] ?? []);
        if (!empty($config['where'])) {
            if (!isset($config['valueH']) || !is_array($config['valueH'])) {
                $config['valueH'] = [];
            }
            foreach ($config['where'] as $wCol => $wVal) {
                if ($wVal !== null && !array_key_exists($wCol, $config['valueH'])) {
                    $config['valueH'][$wCol] = (string)$wVal;
                }
            }
        }

        return $config;
    }

    private function prepareGlobals(\WP_REST_Request $request): void {
        // Re-slash REST params so downstream Security::unslash() does not double-unslash literal backslashes
        $_GET = array_merge($_GET, wp_slash($request->get_query_params()));
        $_POST = array_merge($_POST, wp_slash($request->get_body_params()));
    }

    public function handleHeartbeat(\WP_REST_Request $request) {
        $config = $this->bootstrapConfig($request);
        if (empty($config)) {
            return new \WP_REST_Response('Forbidden or Invalid Context', 403);
        }

        $this->prepareGlobals($request);
        $_GET['action'] = 'heartbeat';

        require_once($this->pluginConfig->plugin['path'] . '/sql-admin/index.php');

        if (!class_exists('\\Comyli\\Standalone\\App')) {
            return new \WP_REST_Response('App class not found', 500);
        }

        ob_start();
        $app = new \Comyli\Standalone\App($config);
        $app->run();
        $output = (string)ob_get_clean();

        $response = new \WP_REST_Response($output, 200);
        $response->header('Content-Type', 'text/plain; charset=utf-8');
        return $response;
    }

    public function handleSyncState(\WP_REST_Request $request) {
        $config = $this->bootstrapConfig($request);
        if (empty($config)) {
            return new \WP_REST_Response(['error' => 'Forbidden or Invalid Context'], 403);
        }

        $this->prepareGlobals($request);
        $_GET['action'] = 'syncState';
        $_SERVER['REQUEST_METHOD'] = 'POST';

        require_once($this->pluginConfig->plugin['path'] . '/sql-admin/index.php');

        if (!class_exists('\\Comyli\\Standalone\\App')) {
            return new \WP_REST_Response(['error' => 'App class not found'], 500);
        }

        ob_start();
        $app = new \Comyli\Standalone\App($config);
        $app->run();
        $output = (string)ob_get_clean();

        $decoded = json_decode($output, true);
        if (is_array($decoded)) {
            return new \WP_REST_Response($decoded, 200);
        }

        return new \WP_REST_Response(['error' => 'Ungültige Synchronisierungsantwort.', 'raw' => $output], 500);
    }

    public function handleSave(\WP_REST_Request $request) {
        $config = $this->bootstrapConfig($request);
        if (empty($config)) {
            return new \WP_REST_Response('Forbidden or Invalid Context', 403);
        }
        if (empty($config['edit'])) {
            return new \WP_REST_Response('Keine Berechtigung zum Bearbeiten dieser Tabelle.', 403);
        }

        $this->prepareGlobals($request);
        require_once dirname(__DIR__) . '/sql-admin/index.php';

        $config['noInterface'] = 1;
        $_GET[\Comyli\Standalone\Security::base64urlEncode('noInterface')] = '1';
        $_SERVER['REQUEST_METHOD'] = 'POST';

        if (!class_exists('\\Comyli\\Standalone\\App')) {
            return new \WP_REST_Response('App class not found', 500);
        }

        ob_start();
        $app = new \Comyli\Standalone\App($config);
        $app->run();
        $output = (string)ob_get_clean();

        $statusCode = http_response_code() ?: 200;
        $response = new \WP_REST_Response($output, $statusCode);
        $response->header('Content-Type', 'text/plain; charset=utf-8');
        return $response;
    }

    /**
     * Persists per-user visually hidden columns scoped to the active table or query context.
     */
    public function handleSaveUserColumns(\WP_REST_Request $request) {
        $ctxToken = (string)$request->get_param('comyli_ctx');
        $ctxData = Shortcode::verifyContext($ctxToken);
        if ($ctxData === null) {
            return new \WP_REST_Response(['error' => 'Ungültiger Kontext-Token.'], 403);
        }

        $jsonBody = $request->get_json_params();
        $body = is_array($jsonBody) ? $jsonBody : [];

        $comyliId = (int)($ctxData['comyli_id'] ?? 0);
        $activeQry = trim((string)($body['active_qry'] ?? $request->get_param('active_qry') ?? (!empty($ctxData['query']) ? $ctxData['query'] : ($ctxData['qry'] ?? ''))));
        $activeTable = trim((string)($body['active_table'] ?? $request->get_param('active_table') ?? ($ctxData['table'] ?? ($ctxData['stdTbl'] ?? ''))));

        if ($activeQry !== '') {
            if (!Permissions::can_view_query($activeQry, $comyliId ?: null)) {
                return new \WP_REST_Response(['error' => 'Keine Berechtigung für diese Abfrage.'], 403);
            }
            $contextKey = 'qry:' . preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($activeQry));
        } else {
            $allowedTables = [];
            if (!empty($ctxData['tables'])) {
                $allowedTables = array_values(array_filter(array_map('trim', explode(',', (string)$ctxData['tables']))));
            }
            foreach (['table', 'stdTbl'] as $k) {
                if (!empty($ctxData[$k]) && !in_array((string)$ctxData[$k], $allowedTables, true)) {
                    $allowedTables[] = (string)$ctxData[$k];
                }
            }
            $tblClean = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $activeTable);
            if ($tblClean === '' && !empty($allowedTables)) {
                $tblClean = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $allowedTables[0]);
            }
            if ($tblClean === '' || (!empty($allowedTables) && !in_array($tblClean, $allowedTables, true))) {
                return new \WP_REST_Response(['error' => 'Ungültige Tabelle für Kontext.'], 403);
            }
            $tblId = (int)($ctxData['comyli_id'] ?? 0);
            if (!Permissions::can_view_table($tblClean, $tblId ?: null)) {
                return new \WP_REST_Response(['error' => 'Keine Berechtigung für diese Tabelle.'], 403);
            }
            $contextKey = 'tbl:' . $comyliId . ':' . $tblClean;
        }

        $rawHidden = $body['hidden_cols'] ?? $request->get_param('hidden_cols');
        $cleanCols = [];
        if (is_array($rawHidden)) {
            foreach ($rawHidden as $col) {
                if (!is_scalar($col)) {
                    continue;
                }
                $colName = trim(sanitize_text_field((string)$col));
                if ($colName !== '' && $colName !== '_actions' && strlen($colName) <= 128) {
                    $cleanCols[] = $colName;
                }
                if (count($cleanCols) >= 200) {
                    break;
                }
            }
        }
        $cleanCols = array_values(array_unique($cleanCols));

        $userId = get_current_user_id();
        $savedMap = get_user_meta($userId, '_comyli_hidden_cols', true);
        if (!is_array($savedMap)) {
            $savedMap = [];
        }

        if (empty($cleanCols)) {
            unset($savedMap[$contextKey]);
        } else {
            $savedMap[$contextKey] = $cleanCols;
        }

        update_user_meta($userId, '_comyli_hidden_cols', $savedMap);

        return new \WP_REST_Response([
            'success'     => true,
            'context_key' => $contextKey,
            'hidden_cols' => $cleanCols,
        ], 200);
    }

    /**
     * AP4/AP6: Permission callback for headless query endpoint.
     */
    public function api_check_query_permission(\WP_REST_Request $request): bool {
        $name = (string)$request->get_param('name');
        return Permissions::can_view_query($name);
    }

    /**
     * Resolves a configured CPT table for headless REST access (strictly rejects unconfigured tables).
     *
     * @return array<string, mixed>|null
     */
    private function resolveConfiguredRestTable(string $rawName): ?array {
        $rawName = trim($rawName);
        if ($rawName === '') {
            return null;
        }

        $resolved = ConnectionManager::resolve_table_config($rawName, true);
        if (!$resolved) {
            return null;
        }

        $tableList = array_values(array_filter(array_map('trim', explode(',', (string)($resolved['tables'] ?? '')))));
        $targetTable = in_array($rawName, $tableList, true) ? $rawName : ($tableList[0] ?? '');
        $table = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $targetTable);
        if ($table === '') {
            return null;
        }

        $resolved['_resolved_table'] = $table;
        $resolved['_resolved_table_list'] = $tableList;
        return $resolved;
    }

    /**
     * AP4/AP6: Permission callback for headless table endpoint.
     * Strictly allows only tables configured as published CoMyLi CPTs (or drafts editable by current user).
     */
    public function api_check_table_permission(\WP_REST_Request $request): bool {
        $rawName = (string)$request->get_param('name');
        $resolved = $this->resolveConfiguredRestTable($rawName);
        if (!$resolved) {
            return false;
        }

        $table = (string)$resolved['_resolved_table'];
        $tblId = (int)($resolved['comyli_id'] ?? 0);
        $method = $request->get_method();
        if ($method === 'GET') {
            return Permissions::can_view_table($table, $tblId ?: null);
        }
        return Permissions::can_edit_table($table, $tblId ?: null);
    }

    /**
     * AP4: Headless REST-API Query Execution.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function api_execute_query(\WP_REST_Request $request) {
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$request->get_param('name'));
        if (empty($name)) {
            return new \WP_REST_Response(['error' => 'Ungültiger Abfragename.'], 400);
        }

        if (!Permissions::can_view_query($name)) {
            return new \WP_REST_Response(['error' => 'Keine Berechtigung zum Ausführen dieser Abfrage.'], 403);
        }

        require_once dirname(__DIR__) . '/sql-admin/index.php';

        $config = $this->pluginConfig->plugin;
        $rawParams = $request->get_params();
        $reservedRouteParams = ['name', 'page', 'limit', 'rest_route', '_locale'];
        foreach ($reservedRouteParams as $rp) {
            unset($rawParams[$rp]);
        }
        $config['params'] = $rawParams;

        $queryPost = QueryManager::find_query_post($name);
        if ($queryPost) {
            $linkedTblId = (int)get_post_meta($queryPost->ID, QueryManager::META_TABLE_ID, true);
            if ($linkedTblId > 0) {
                $config['comyli_id'] = $linkedTblId;
            }
        }

        try {
            $mysqli = ConnectionManager::get_connection_for_query($name);
        } catch (\Exception $e) {
            return new \WP_REST_Response(['error' => 'Datenbankfehler: ' . $e->getMessage()], 500);
        }
        $config['mysqli'] = $mysqli;

        $configHandler = new \Comyli\Standalone\ConfigHandler($config);
        $sql = \Comyli\Standalone\FieldHandler::resolveSQL($name, $configHandler);

        if (empty($sql)) {
            return new \WP_REST_Response(['error' => "Abfrage '$name' wurde nicht gefunden."], 404);
        }

        $page = max(1, (int)$request->get_param('page') ?: 1);
        $limit = max(1, min(500, (int)$request->get_param('limit') ?: 25));
        $offset = ($page - 1) * $limit;

        // Total count (newline guards trailing SQL -- comments)
        $countSql = "SELECT COUNT(*) FROM ($sql\n) AS count_subq";
        try {
            $countRes = $mysqli ? $mysqli->query($countSql) : null;
            $totalRows = ($countRes && $r = $countRes->fetch_row()) ? (int)$r[0] : 0;

            // Data query
            $dataSql = "SELECT * FROM ($sql\n) AS data_subq LIMIT $limit OFFSET $offset";
            $dataRes = $mysqli ? $mysqli->query($dataSql) : null;
        } catch (\mysqli_sql_exception $e) {
            return new \WP_REST_Response(['error' => 'SQL-Fehler: ' . $e->getMessage()], 500);
        }

        if (!$dataRes) {
            $err = $mysqli ? $mysqli->error : 'Datenbankfehler';
            return new \WP_REST_Response(['error' => $err], 500);
        }

        $columns = [];
        foreach ($dataRes->fetch_fields() as $f) {
            $colType = 'string';
            if (in_array($f->type, [1, 2, 3, 8, 9])) $colType = 'int';
            elseif (in_array($f->type, [4, 5, 246])) $colType = 'float';
            elseif (in_array($f->type, [10, 11, 12])) $colType = 'date';
            $columns[] = [
                'name'  => $f->name,
                'label' => ucfirst(str_replace('_', ' ', $f->name)),
                'type'  => $colType,
            ];
        }

        $data = [];
        while ($row = $dataRes->fetch_assoc()) {
            foreach ($row as $rk => $rv) {
                if (is_string($rv) && function_exists('mb_check_encoding') && !mb_check_encoding($rv, 'UTF-8')) {
                    $row[$rk] = '[BINARY]';
                }
            }
            $data[] = $row;
        }

        return new \WP_REST_Response([
            'query'      => $name,
            'total_rows' => $totalRows,
            'page'       => $page,
            'limit'      => $limit,
            'columns'    => $columns,
            'data'       => $data,
        ], 200);
    }

    /**
     * Checks whether a column is allowed by limit_cols configuration.
     *
     * @param array<string, mixed> $config
     */
    private function isRestColumnVisible(array $config, string $table, string $colname): bool {
        $limits = $config['limit_cols'] ?? [];
        if (!is_array($limits) || !isset($limits[$table]) || !is_array($limits[$table])) {
            return true;
        }
        if (isset($limits[$table][$colname]) && $limits[$table][$colname] === true) {
            return true;
        }
        return in_array($colname, $limits[$table], true);
    }

    /**
     * AP4: Headless REST-API Table Operations (CRUD) - strictly restricted to configured CPT tables.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public function api_handle_table(\WP_REST_Request $request) {
        $rawName = (string)$request->get_param('name');
        $resolved = $this->resolveConfiguredRestTable($rawName);
        if (!$resolved) {
            return new \WP_REST_Response(['error' => 'Tabelle ist nicht über CoMyLi konfiguriert.'], 403);
        }

        $table = (string)$resolved['_resolved_table'];
        $tableList = (array)$resolved['_resolved_table_list'];
        unset($resolved['_resolved_table'], $resolved['_resolved_table_list']);

        require_once dirname(__DIR__) . '/sql-admin/index.php';

        try {
            $mysqli = ConnectionManager::get_connection_for_config($resolved);
        } catch (\Exception $e) {
            return new \WP_REST_Response(['error' => 'Datenbankfehler: ' . $e->getMessage()], 500);
        }

        $method = $request->get_method();
        $tblId = (int)($resolved['comyli_id'] ?? 0);
        $canEditPerm = Permissions::can_edit_table($table, $tblId ?: null);

        // Apply declarative JSON config & filters (access_rules, visible_columns, readonly, valueH, postOverride)
        $config = array_merge($this->pluginConfig->plugin, $resolved);
        $config['mysqli'] = $mysqli;
        $config['is_wp'] = true;
        $config['tables'] = $tableList;
        $config['stdTbl'] = $table;
        $config['edit'] = $canEditPerm ? 1 : 0;
        if (!$canEditPerm) {
            $config['_comyli_edit_locked'] = true;
        }

        $config = apply_filters('comyli_config', $config, $table);
        $config = apply_filters('comyli_config_' . $table, $config);

        if (!empty($config['_comyli_edit_locked']) || !$canEditPerm) {
            $config['edit'] = 0;
        }

        if ($method !== 'GET' && empty($config['edit'])) {
            return new \WP_REST_Response(['error' => 'Keine Berechtigung zum Bearbeiten dieser Tabelle.'], 403);
        }

        $db = new \Comyli\Standalone\Database($mysqli);

        // Introspect columns and primary key
        $colRes = $db->query("SHOW COLUMNS FROM `$table`");
        if (!$colRes || !($colRes instanceof \mysqli_result)) {
            return new \WP_REST_Response(['error' => "Tabelle '$table' nicht gefunden oder nicht lesbar."], 404);
        }

        $columns = [];
        $validCols = [];
        $visibleCols = [];
        $pkCols = [];
        $pkCol = 'id';
        while ($col = $colRes->fetch_assoc()) {
            $fieldName = (string)$col['Field'];
            $validCols[$fieldName] = true;
            $isPri = (($col['Key'] ?? '') === 'PRI');
            if ($isPri) {
                $pkCols[] = $fieldName;
                $pkCol = $fieldName;
            }

            if (!$this->isRestColumnVisible($config, $table, $fieldName)) {
                continue;
            }
            $visibleCols[$fieldName] = true;

            $typeStr = strtolower($col['Type'] ?? '');
            $type = 'string';
            if (str_contains($typeStr, 'int')) $type = 'int';
            elseif (str_contains($typeStr, 'float') || str_contains($typeStr, 'decimal') || str_contains($typeStr, 'double')) $type = 'float';
            elseif (str_contains($typeStr, 'date') || str_contains($typeStr, 'time')) $type = 'date';

            $columns[] = [
                'name'    => $fieldName,
                'label'   => ucfirst(str_replace('_', ' ', $fieldName)),
                'type'    => $type,
                'primary' => $isPri,
            ];
        }

        $hasLimitCols = is_array($config['limit_cols'][$table] ?? null);
        if ($hasLimitCols && empty($visibleCols)) {
            return new \WP_REST_Response(['error' => 'Keine sichtbaren Spalten für diese Tabelle freigegeben.'], 403);
        }

        // Build forced row-scoping WHERE constraints ($config['where'])
        $forcedClauses = [];
        $forcedParams = [];
        $forcedValuesMap = is_array($config['where'] ?? null) ? $config['where'] : [];
        foreach ($forcedValuesMap as $wCol => $wVal) {
            if (!is_string($wCol) || !isset($validCols[$wCol]) || !preg_match('/^[a-zA-Z0-9_]+$/', $wCol)) {
                continue;
            }
            if ($wVal === null) {
                $forcedClauses[] = "`$wCol` IS NULL";
            } else {
                $forcedClauses[] = "`$wCol` = ?";
                $forcedParams[] = (string)$wVal;
            }
        }

        if ($method === 'GET') {
            $page = max(1, (int)$request->get_param('page') ?: 1);
            $limit = max(1, min(500, (int)$request->get_param('limit') ?: 25));
            $offset = ($page - 1) * $limit;

            $selectList = !empty($visibleCols)
                ? implode(', ', array_map(static fn($c) => "`$c`", array_keys($visibleCols)))
                : '*';

            $reservedKeys = ['page', 'limit', 'id', 'name', 'rest_route', '_wpnonce', '_locale', 'order', 'dir', 'comyli_ctx', 'comyli_id'];
            $whereClauses = $forcedClauses;
            $whereParams = $forcedParams;
            foreach ($request->get_query_params() as $qKey => $qVal) {
                if (!is_string($qKey) || in_array($qKey, $reservedKeys, true)) {
                    continue;
                }
                if (!isset($validCols[$qKey]) || !isset($visibleCols[$qKey])) {
                    continue;
                }
                if (is_scalar($qVal) && (string)$qVal !== '') {
                    $whereClauses[] = "`$qKey` = ?";
                    $whereParams[] = (string)$qVal;
                }
            }
            $whereSql = !empty($whereClauses) ? (' WHERE ' . implode(' AND ', $whereClauses)) : '';

            $countRes = !empty($whereParams)
                ? $db->executePrepared("SELECT COUNT(*) FROM `$table`" . $whereSql, $whereParams)
                : $db->query("SELECT COUNT(*) FROM `$table`");
            $totalRows = ($countRes instanceof \mysqli_result && ($r = $countRes->fetch_row())) ? (int)$r[0] : 0;

            $dataSql = "SELECT $selectList FROM `$table`" . $whereSql . " LIMIT $limit OFFSET $offset";
            $dataRes = !empty($whereParams)
                ? $db->executePrepared($dataSql, $whereParams)
                : $db->query($dataSql);
            $rows = [];
            if ($dataRes instanceof \mysqli_result) {
                while ($row = $dataRes->fetch_assoc()) {
                    $rows[] = $row;
                }
            }

            return new \WP_REST_Response([
                'table'      => $table,
                'total_rows' => $totalRows,
                'page'       => $page,
                'limit'      => $limit,
                'columns'    => $columns,
                'data'       => $rows,
            ], 200);
        }

        $readonlyCols = is_array($config['readonly'] ?? null) ? $config['readonly'] : [];
        $forcedValues = is_array($config['valueH'] ?? null) ? $config['valueH'] : [];
        $insertValuesP = is_array($config['valueP'] ?? null) ? $config['valueP'] : [];
        $defaultValues = is_array($config['value'] ?? null) ? $config['value'] : [];
        $postOverrides = is_array($config['postOverride'] ?? null) ? $config['postOverride'] : [];
        $postOverrideRaw = is_array($config['postOverrideRaw'] ?? null) ? $config['postOverrideRaw'] : [];
        $currentUserLogin = (function_exists('wp_get_current_user') && wp_get_current_user()->exists())
            ? wp_get_current_user()->user_login
            : 'System';

        $normalizeRestVal = static function ($v) {
            if ($v === null) {
                return null;
            }
            if (is_array($v) || is_object($v)) {
                $enc = wp_json_encode($v, JSON_UNESCAPED_UNICODE);
                return $enc !== false ? $enc : '[]';
            }
            return $v;
        };

        if ($method === 'POST') {
            $data = $request->get_json_params() ?: $request->get_body_params();
            if (empty($data) || !is_array($data)) {
                return new \WP_REST_Response(['error' => 'Keine Daten übergeben.'], 400);
            }

            // Filter writable submitted fields (enforce visible + not readonly + not forced)
            $writeData = [];
            foreach ($data as $k => $v) {
                if (!isset($validCols[$k]) || !isset($visibleCols[$k])) {
                    continue;
                }
                if (!empty($readonlyCols[$k]) || isset($forcedValues[$k]) || array_key_exists($k, $forcedValuesMap) || in_array($k, ['lastChanged', 'lstChanged', 'letzte_aenderung', 'lastChangedUser'], true)) {
                    continue;
                }
                $writeData[$k] = $normalizeRestVal($v);
            }

            // Apply insert-only defaults (valueP, e.g. createdUser) when not submitted
            foreach ($insertValuesP as $pk => $pv) {
                if (isset($validCols[$pk]) && (!array_key_exists($pk, $writeData) || $writeData[$pk] === '')) {
                    $writeData[$pk] = $pv;
                }
            }

            // Apply forced hidden values (valueH & config['where'])
            foreach ($forcedValues as $fk => $fv) {
                if (isset($validCols[$fk])) {
                    $writeData[$fk] = $fv;
                }
            }
            foreach ($forcedValuesMap as $wk => $wv) {
                if (isset($validCols[$wk])) {
                    $writeData[$wk] = ($wv === null) ? null : (string)$wv;
                }
            }

            // Apply dynamic post_override on insert (seeded with value & valueP)
            $evalCols = array_merge($defaultValues, $insertValuesP, $writeData);
            $evalContext = ['stdTbl' => $table, 'columns' => $evalCols];
            foreach ($postOverrideRaw as $ok => $rawTpl) {
                if (isset($validCols[$ok])) {
                    $writeData[$ok] = ConfigResolver::resolveTokens($rawTpl, $evalContext, $mysqli);
                    $evalContext['columns'][$ok] = $writeData[$ok];
                }
            }
            foreach ($postOverrides as $ok => $ov) {
                if (!isset($postOverrideRaw[$ok]) && isset($validCols[$ok])) {
                    $writeData[$ok] = $ov;
                }
            }

            $cols = [];
            $placeholders = [];
            $params = [];
            foreach ($writeData as $k => $v) {
                $cols[] = "`$k`";
                if ($v === null) {
                    $placeholders[] = 'NULL';
                } else {
                    $placeholders[] = '?';
                    $params[] = $v;
                }
            }

            foreach (['lastChanged', 'lstChanged', 'letzte_aenderung'] as $lcName) {
                if (isset($validCols[$lcName])) {
                    $cols[] = "`$lcName`";
                    $placeholders[] = 'CURRENT_TIMESTAMP';
                }
            }
            if (isset($validCols['lastChangedUser'])) {
                $cols[] = "`lastChangedUser`";
                $placeholders[] = '?';
                $params[] = $currentUserLogin;
            }

            if (empty($cols)) {
                return new \WP_REST_Response(['error' => 'Keine gültigen Tabellenspalten übergeben.'], 400);
            }

            $sql = "INSERT INTO `$table` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $placeholders) . ")";
            $affected = $db->executePrepared($sql, $params);
            if ($affected === false) {
                return new \WP_REST_Response(['error' => $db->getError()], 500);
            }

            return new \WP_REST_Response([
                'success'   => true,
                'insert_id' => $mysqli->insert_id,
            ], 201);
        }

        if ($method === 'PUT') {
            $data = $request->get_json_params() ?: $request->get_body_params();
            if (!is_array($data)) {
                $data = [];
            }
            $targetPkCols = !empty($pkCols) ? $pkCols : [$pkCol];
            $pkWhereClauses = [];
            $pkWhereParams = [];
            foreach ($targetPkCols as $pCol) {
                $pVal = $data[$pCol] ?? ($pCol === $pkCol ? ($request->get_param('id') ?? ($data['id'] ?? null)) : $request->get_param($pCol));
                if ($pVal === null || $pVal === '') {
                    return new \WP_REST_Response(['error' => "Primärschlüssel '$pCol' erforderlich."], 400);
                }
                $pkWhereClauses[] = "`$pCol` = ?";
                $pkWhereParams[] = (string)$pVal;
            }

            if (empty($config['primaryEdit'])) {
                foreach ($targetPkCols as $pCol) {
                    unset($data[$pCol]);
                }
            }

            $writeData = [];
            foreach ($data as $k => $v) {
                if (!isset($validCols[$k]) || !isset($visibleCols[$k])) {
                    continue;
                }
                if (!empty($readonlyCols[$k]) || isset($forcedValues[$k]) || array_key_exists($k, $forcedValuesMap) || in_array($k, ['lastChanged', 'lstChanged', 'letzte_aenderung', 'lastChangedUser'], true)) {
                    continue;
                }
                $writeData[$k] = $normalizeRestVal($v);
            }
            foreach ($forcedValues as $fk => $fv) {
                if (isset($validCols[$fk]) && !in_array($fk, $targetPkCols, true)) {
                    $writeData[$fk] = $fv;
                }
            }

            $sets = [];
            $params = [];
            foreach ($writeData as $k => $v) {
                if ($v === null) {
                    $sets[] = "`$k` = NULL";
                } else {
                    $sets[] = "`$k` = ?";
                    $params[] = $v;
                }
            }

            foreach (['lastChanged', 'lstChanged', 'letzte_aenderung'] as $lcName) {
                if (isset($validCols[$lcName]) && !empty($sets)) {
                    $sets[] = "`$lcName` = CURRENT_TIMESTAMP";
                }
            }
            if (isset($validCols['lastChangedUser']) && !empty($sets)) {
                $sets[] = "`lastChangedUser` = ?";
                $params[] = $currentUserLogin;
            }

            if (empty($sets)) {
                return new \WP_REST_Response(['error' => 'Keine zu aktualisierenden Spalten übergeben.'], 400);
            }

            $whereClauses = array_merge($pkWhereClauses, $forcedClauses);
            foreach ($pkWhereParams as $pkP) {
                $params[] = $pkP;
            }
            foreach ($forcedParams as $fp) {
                $params[] = $fp;
            }
            $sql = "UPDATE `$table` SET " . implode(', ', $sets) . " WHERE " . implode(' AND ', $whereClauses);
            $updated = $db->executePrepared($sql, $params);
            if ($updated === false) {
                return new \WP_REST_Response(['error' => $db->getError()], 500);
            }

            return new \WP_REST_Response([
                'success' => true,
                'updated' => $updated,
            ], 200);
        }

        if ($method === 'DELETE') {
            $jsonParams = $request->get_json_params();
            $jsonArr = is_array($jsonParams) ? $jsonParams : [];
            $targetPkCols = !empty($pkCols) ? $pkCols : [$pkCol];
            $pkWhereClauses = [];
            $pkWhereParams = [];
            foreach ($targetPkCols as $pCol) {
                $pVal = $request->get_param($pCol) ?? ($jsonArr[$pCol] ?? ($pCol === $pkCol ? ($request->get_param('id') ?? ($jsonArr['id'] ?? null)) : null));
                if ($pVal === null || $pVal === '') {
                    return new \WP_REST_Response(['error' => "Primärschlüssel '$pCol' erforderlich."], 400);
                }
                $pkWhereClauses[] = "`$pCol` = ?";
                $pkWhereParams[] = (string)$pVal;
            }

            $whereClauses = array_merge($pkWhereClauses, $forcedClauses);
            $delParams = array_merge($pkWhereParams, $forcedParams);
            $sql = "DELETE FROM `$table` WHERE " . implode(' AND ', $whereClauses);
            $deleted = $db->executePrepared($sql, $delParams);
            if ($deleted === false) {
                return new \WP_REST_Response(['error' => $db->getError()], 500);
            }

            return new \WP_REST_Response([
                'success' => true,
                'deleted' => $deleted,
            ], 200);
        }

        return new \WP_REST_Response(['error' => 'Methode nicht unterstützt.'], 405);
    }

    /**
     * Permission check for listing comyli table configurations.
     */
    public function api_check_table_configs_permission(\WP_REST_Request $request): bool {
        return is_user_logged_in() && current_user_can('edit_posts');
    }

    /**
     * Permission check for reading/editing a single comyli table configuration or its schema.
     */
    public function api_check_table_config_permission(\WP_REST_Request $request): bool {
        $id = (int)$request->get_param('id');
        if ($id <= 0) {
            return false;
        }
        return is_user_logged_in() && current_user_can('edit_post', $id);
    }

    /**
     * Loads and normalizes a comyli post's stored configuration (meta + serialized post_content fallback).
     *
     * @return array<string, mixed>
     */
    private function loadTableConfigData(\WP_Post $post): array {
        $data = [];
        $unser = maybe_unserialize($post->post_content);
        if (is_array($unser)) {
            $data = $unser;
        }

        $meta = get_post_meta($post->ID);
        foreach ($meta as $k => $v) {
            if (str_starts_with($k, '_comyli_') && isset($v[0])) {
                $key = substr($k, 8);
                $data[$key] = maybe_unserialize($v[0]);
            }
        }

        return $data;
    }

    /**
     * Formats a comyli post and its configuration for REST responses (excluding plaintext dbpass).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function formatTableConfigResponse(\WP_Post $post, array $data): array {
        $boolVal = static fn(string $key): bool => !empty($data[$key]) && $data[$key] !== '0';

        return [
            'id'              => (int)$post->ID,
            'title'           => $post->post_title,
            'status'          => $post->post_status,
            'use_wp_db'       => $boolVal('use_wp_db'),
            'db'              => (string)($data['db'] ?? ''),
            'dbuser'          => (string)($data['dbuser'] ?? ''),
            'has_dbpass'      => ((string)($data['dbpass'] ?? '') !== ''),
            'dbserver'        => (string)($data['dbserver'] ?? ''),
            'tables'          => (string)($data['tables'] ?? ''),
            'limit'           => max(1, (int)($data['limit'] ?? 100)),
            'edit'            => $boolVal('edit'),
            'primaryEdit'     => $boolVal('primaryEdit'),
            'listQueries'     => $boolVal('listQueries'),
            'listTables'      => $boolVal('listTables'),
            'csvExport'       => $boolVal('csvExport'),
            'showTypes'       => $boolVal('showTypes'),
            'capability_view' => (string)($data['capability_view'] ?? ''),
            'capability_edit' => (string)($data['capability_edit'] ?? ''),
            'custom_css'      => (string)($data['custom_css'] ?? ''),
            'custom_js'       => (string)($data['custom_js'] ?? ''),
            'advanced_config' => (string)($data['advanced_config'] ?? ''),
        ];
    }

    /**
     * GET /wp-json/comyli/v1/table-configs
     */
    public function api_list_table_configs(\WP_REST_Request $request): \WP_REST_Response {
        $postType = (string)($this->pluginConfig->plugin['type'] ?? 'comyli');
        $posts = get_posts([
            'post_type'      => $postType,
            'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => -1,
            'orderby'        => 'ID',
            'order'          => 'DESC',
        ]);

        $items = [];
        foreach ($posts as $post) {
            if (!($post instanceof \WP_Post) || !current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $data = $this->loadTableConfigData($post);
            $items[] = [
                'id'     => (int)$post->ID,
                'title'  => $post->post_title,
                'status' => $post->post_status,
                'tables' => (string)($data['tables'] ?? ''),
            ];
        }

        return new \WP_REST_Response($items, 200);
    }

    /**
     * GET /wp-json/comyli/v1/table-config/(?P<id>\d+)
     */
    public function api_get_table_config(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int)$request->get_param('id');
        $post = get_post($id);
        $postType = (string)($this->pluginConfig->plugin['type'] ?? 'comyli');

        if (!($post instanceof \WP_Post) || $post->post_type !== $postType) {
            return new \WP_REST_Response(['error' => 'Tabellen-Konfiguration nicht gefunden.'], 404);
        }

        $data = $this->loadTableConfigData($post);
        return new \WP_REST_Response($this->formatTableConfigResponse($post, $data), 200);
    }

    /**
     * POST|PUT|PATCH /wp-json/comyli/v1/table-config/(?P<id>\d+)
     */
    public function api_update_table_config(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int)$request->get_param('id');
        $post = get_post($id);
        $postType = (string)($this->pluginConfig->plugin['type'] ?? 'comyli');

        if (!($post instanceof \WP_Post) || $post->post_type !== $postType) {
            return new \WP_REST_Response(['error' => 'Tabellen-Konfiguration nicht gefunden.'], 404);
        }

        $existing = $this->loadTableConfigData($post);

        // Preserve existing password unless explicitly changed or cleared
        $dbpass = (string)($existing['dbpass'] ?? '');
        if ($request->has_param('dbpass_clear') && !empty($request->get_param('dbpass_clear'))) {
            $dbpass = '';
        } elseif ($request->has_param('dbpass')) {
            $incomingPass = $request->get_param('dbpass');
            if ($incomingPass !== null && (string)$incomingPass !== '') {
                $dbpass = (string)$incomingPass;
            }
        }

        $boolParam = static function (string $key) use ($request, $existing): int {
            if ($request->has_param($key)) {
                $val = $request->get_param($key);
                if (is_bool($val)) {
                    return $val ? 1 : 0;
                }
                return (!empty($val) && $val !== '0' && $val !== 'false') ? 1 : 0;
            }
            return (!empty($existing[$key]) && $existing[$key] !== '0') ? 1 : 0;
        };

        $textParam = static function (string $key, bool $trim = false) use ($request, $existing): string {
            if ($request->has_param($key)) {
                $val = sanitize_text_field((string)$request->get_param($key));
                return $trim ? trim($val) : $val;
            }
            return (string)($existing[$key] ?? '');
        };

        $limit = $request->has_param('limit')
            ? max(1, absint($request->get_param('limit')))
            : max(1, (int)($existing['limit'] ?? 100));

        $stripWrapper = static function (string $input, string $tag): string {
            $pattern = '/<\/?\s*' . $tag . '\b[^>]*>/i';
            do {
                $prev = $input;
                $input = (string)preg_replace($pattern, '', $input);
            } while ($input !== $prev);
            return trim($input);
        };

        $customCss = $request->has_param('custom_css')
            ? $stripWrapper((string)$request->get_param('custom_css'), 'style')
            : (string)($existing['custom_css'] ?? '');

        $customJs = ($request->has_param('custom_js') && current_user_can('unfiltered_html'))
            ? $stripWrapper((string)$request->get_param('custom_js'), 'script')
            : (string)($existing['custom_js'] ?? '');

        $advancedConfig = (string)($existing['advanced_config'] ?? '');
        if ($request->has_param('advanced_config')) {
            $rawAdvanced = $request->get_param('advanced_config');
            if ($rawAdvanced === null) {
                $advancedConfig = '';
            } elseif (is_array($rawAdvanced) || is_object($rawAdvanced)) {
                $encoded = wp_json_encode($rawAdvanced, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                if ($encoded === false) {
                    return new \WP_REST_Response(['error' => 'Ungültiges JSON in advanced_config.'], 400);
                }
                $advancedConfig = $encoded;
            } else {
                $trimmed = trim((string)$rawAdvanced);
                if ($trimmed !== '') {
                    json_decode($trimmed, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        return new \WP_REST_Response(
                            ['error' => 'Ungültiges JSON in advanced_config: ' . json_last_error_msg()],
                            400
                        );
                    }
                }
                $advancedConfig = $trimmed;
            }
        }

        $data = [
            'use_wp_db'       => $boolParam('use_wp_db'),
            'db'              => $textParam('db'),
            'dbuser'          => $textParam('dbuser'),
            'dbpass'          => $dbpass,
            'dbserver'        => $textParam('dbserver'),
            'tables'          => $textParam('tables'),
            'limit'           => $limit,
            'edit'            => $boolParam('edit'),
            'primaryEdit'     => $boolParam('primaryEdit'),
            'listQueries'     => $boolParam('listQueries'),
            'listTables'      => $boolParam('listTables'),
            'csvExport'       => $boolParam('csvExport'),
            'showTypes'       => $boolParam('showTypes'),
            'capability_view' => $textParam('capability_view', true),
            'capability_edit' => $textParam('capability_edit', true),
            'custom_css'      => $customCss,
            'custom_js'       => $customJs,
            'advanced_config' => $advancedConfig,
        ];

        $postContentData = $data;
        $postContentData['dbpass'] = '';
        $postUpdate = [
            'ID'           => $id,
            'post_content' => wp_slash(serialize($postContentData)),
        ];

        if ($request->has_param('title')) {
            $postUpdate['post_title'] = sanitize_text_field((string)$request->get_param('title'));
        }
        if ($request->has_param('status')) {
            $newStatus = sanitize_key((string)$request->get_param('status'));
            $allowedStatuses = array_keys(get_post_statuses());
            if (!in_array($newStatus, $allowedStatuses, true)) {
                return new \WP_REST_Response(['error' => 'Ungültiger Post-Status.'], 400);
            }
            if (in_array($newStatus, ['publish', 'future', 'private'], true) && $newStatus !== $post->post_status && !current_user_can('publish_posts')) {
                return new \WP_REST_Response(['error' => 'Keine Berechtigung zum Veröffentlichen.'], 403);
            }
            $postUpdate['post_status'] = $newStatus;
        }

        $updatedPostId = wp_update_post($postUpdate, true);
        if (is_wp_error($updatedPostId)) {
            return new \WP_REST_Response(['error' => $updatedPostId->get_error_message()], 500);
        }

        foreach ($data as $key => $val) {
            update_post_meta($id, '_comyli_' . $key, wp_slash($val));
        }

        $updatedPost = get_post($id);
        if (!($updatedPost instanceof \WP_Post)) {
            return new \WP_REST_Response(['error' => 'Fehler beim Laden der aktualisierten Konfiguration.'], 500);
        }

        return new \WP_REST_Response($this->formatTableConfigResponse($updatedPost, $data), 200);
    }

    /**
     * GET /wp-json/comyli/v1/table-config/(?P<id>\d+)/schema
     */
    public function api_get_table_config_schema(\WP_REST_Request $request): \WP_REST_Response {
        $id = (int)$request->get_param('id');
        $post = get_post($id);
        $postType = (string)($this->pluginConfig->plugin['type'] ?? 'comyli');

        if (!($post instanceof \WP_Post) || $post->post_type !== $postType) {
            return new \WP_REST_Response(['error' => 'Tabellen-Konfiguration nicht gefunden.'], 404);
        }

        $data = $this->loadTableConfigData($post);
        $rawTables = (string)($data['tables'] ?? '');
        $tables = array_values(array_filter(array_map('trim', explode(',', $rawTables)), static fn($t) => $t !== ''));

        try {
            $mysqli = ConnectionManager::get_connection_for_config($data);
        } catch (\Exception $e) {
            return new \WP_REST_Response(['error' => 'Datenbankfehler: ' . $e->getMessage()], 500);
        }

        $schema = [];
        foreach ($tables as $tableName) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) {
                $schema[$tableName] = ['error' => 'Ungültiger Tabellenname.'];
                continue;
            }
            try {
                $res = $mysqli->query("SHOW COLUMNS FROM `$tableName`");
            } catch (\mysqli_sql_exception $e) {
                $schema[$tableName] = ['error' => $e->getMessage()];
                continue;
            }
            if (!$res) {
                $schema[$tableName] = ['error' => $mysqli->error ?: 'Tabellenschema konnte nicht geladen werden.'];
                continue;
            }
            $cols = [];
            while ($row = $res->fetch_assoc()) {
                $cols[] = [
                    'Field'   => (string)($row['Field'] ?? ''),
                    'Type'    => (string)($row['Type'] ?? ''),
                    'Null'    => (string)($row['Null'] ?? ''),
                    'Key'     => (string)($row['Key'] ?? ''),
                    'Default' => $row['Default'] ?? null,
                    'Extra'   => (string)($row['Extra'] ?? ''),
                ];
            }
            $res->free();
            $schema[$tableName] = $cols;
        }

        return new \WP_REST_Response([
            'id'     => $id,
            'tables' => $tables,
            'schema' => $schema,
        ], 200);
    }
}
