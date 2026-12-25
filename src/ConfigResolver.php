<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * Resolves declarative JSON table configurations without eval().
 * Replaces LegacySpecifics with structured, safe, role-aware configuration handling.
 */
class ConfigResolver {
    private ?Config $config;

    public function __construct(?Config $config = null) {
        $this->config = $config;
    }

    public function register(): void {
        add_filter('comyli_config', [$this, 'resolveConfig'], 10, 2);
    }

    /**
     * Resolves and applies global defaults and table-specific declarative configuration.
     *
     * @param array<string, mixed> $config
     * @param string $stdTbl
     * @return array<string, mixed>
     */
    public function resolveConfig(array $config, string $stdTbl = ''): array {
        if (empty($stdTbl) && !empty($config['stdTbl'])) {
            $stdTbl = (string)$config['stdTbl'];
        }

        // 1. Resolve raw advanced config JSON
        $advancedConfig = $this->loadAdvancedConfig($config, $stdTbl);

        // 2. Global Defaults (Audit columns & default foreign keys)
        $inheritGlobal = $advancedConfig['ui']['inherit_global_defaults'] ?? true;
        if ($inheritGlobal !== false) {
            $config = $this->applyGlobalDefaults($config, $advancedConfig);
        }

        if (empty($advancedConfig)) {
            return $config;
        }

        $mysqli = $config['mysqli'] ?? null;
        if (!($mysqli instanceof \mysqli)) {
            $mysqli = null;
        }

        $context = [
            'stdTbl'  => $stdTbl,
            'columns' => [],
        ];

        // 3. UI and Query options
        if (!empty($advancedConfig['ui']) && is_array($advancedConfig['ui'])) {
            $ui = $advancedConfig['ui'];
            if (!empty($ui['stdQry'])) {
                $config['stdQry'] = sanitize_text_field($ui['stdQry']);
            }
            if (isset($ui['insert_top'])) {
                $config['gui']['insert_top'] = !empty($ui['insert_top']) ? 1 : 0;
            }
            if (isset($ui['insert_bottom'])) {
                $config['gui']['insert_bottom'] = !empty($ui['insert_bottom']) ? 1 : 0;
            }

            // Default sorting order if not specified in request (passed via config instead of mutating $_GET)
            if (!empty($ui['default_order'])) {
                $orderCol = sanitize_text_field($ui['default_order']);
                $orderDir = !empty($ui['default_dir']) ? strtoupper(sanitize_text_field($ui['default_dir'])) : 'ASC';
                $config['default_order'] = $orderCol;
                $config['default_dir'] = in_array($orderDir, ['ASC', 'DESC'], true) ? $orderDir : 'ASC';
            }
        }

        // 4. Columns configuration
        if (!empty($advancedConfig['columns']) && is_array($advancedConfig['columns'])) {
            foreach ($advancedConfig['columns'] as $colName => $colSettings) {
                if (!is_array($colSettings)) {
                    continue;
                }

                // Default value
                if (isset($colSettings['default'])) {
                    $resolvedDef = self::resolveTokens($colSettings['default'], $context, $mysqli);
                    $config['value'][$colName] = $resolvedDef;
                    $context['columns'][$colName] = $resolvedDef;
                }

                // Insert-only default value (valueP)
                if (isset($colSettings['default_insert'])) {
                    $rawIns = $colSettings['default_insert'];
                    $resolvedIns = ($rawIns === '{now}') ? '{now}' : self::resolveTokens($rawIns, $context, $mysqli);
                    $config['valueP'][$colName] = $resolvedIns;
                    $context['columns'][$colName] = $resolvedIns;
                }

                // Forced hidden value (valueH)
                if (isset($colSettings['forced'])) {
                    $resolvedForced = self::resolveTokens($colSettings['forced'], $context, $mysqli);
                    $config['valueH'][$colName] = $resolvedForced;
                    $context['columns'][$colName] = $resolvedForced;
                }

                // Post override on insert (postOverride)
                if (isset($colSettings['post_override'])) {
                    $rawOverride = $colSettings['post_override'];
                    if (is_string($rawOverride) && (str_contains($rawOverride, '{column:') || preg_match('/\{sql(?:_pad\d+)?:/i', $rawOverride))) {
                        $config['postOverrideRaw'][$colName] = $rawOverride;
                    }
                    $config['postOverride'][$colName] = self::resolveTokens($rawOverride, $context, $mysqli);
                }

                // Readonly
                if (!empty($colSettings['readonly'])) {
                    $config['readonly'][$colName] = true;
                }

                // Step attribute
                if (isset($colSettings['step'])) {
                    $config['param_step'][$colName] = (string)$colSettings['step'];
                }

                // HTML Parameters / Constraints
                $paramAttrs = [];
                if (isset($colSettings['min'])) {
                    $paramAttrs[] = "min='" . esc_attr((string)$colSettings['min']) . "'";
                }
                if (isset($colSettings['max'])) {
                    $paramAttrs[] = "max='" . esc_attr((string)$colSettings['max']) . "'";
                }
                if (isset($colSettings['pattern'])) {
                    $paramAttrs[] = "pattern='" . esc_attr((string)$colSettings['pattern']) . "'";
                }
                if (isset($colSettings['placeholder'])) {
                    $paramAttrs[] = "placeholder='" . esc_attr((string)$colSettings['placeholder']) . "'";
                }
                if (!empty($colSettings['required'])) {
                    $paramAttrs[] = "required";
                }
                if (!empty($colSettings['attr']) && is_string($colSettings['attr'])) {
                    $comyliId = (int)($config['comyli_id'] ?? 0);
                    $allowUnfiltered = false;
                    if (!function_exists('user_can')) {
                        $allowUnfiltered = true;
                    } elseif ($comyliId > 0) {
                        $postAuthorId = (int)get_post_field('post_author', $comyliId);
                        $allowUnfiltered = $postAuthorId > 0 && (user_can($postAuthorId, 'unfiltered_html') || user_can($postAuthorId, 'manage_options'));
                    } elseif (current_user_can('unfiltered_html') || current_user_can('manage_options')) {
                        $allowUnfiltered = true;
                    }
                    $cleanAttr = self::sanitizeHtmlParam($colSettings['attr'], $allowUnfiltered);
                    if (!empty($cleanAttr)) {
                        $paramAttrs[] = $cleanAttr;
                    }
                }

                if (!empty($paramAttrs)) {
                    $currentParam = $config['param'][$colName] ?? '';
                    $config['param'][$colName] = trim($currentParam . ' ' . implode(' ', $paramAttrs));
                }
            }
        }

        $requestUri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash((string)$_SERVER['REQUEST_URI'])) : '';
        $isLightweightAction = (isset($_GET['action']) && $_GET['action'] === 'heartbeat')
            || ($requestUri !== '' && str_contains($requestUri, '/comyli/v1/heartbeat'));

        // 6. Foreign Keys & Display Expressions
        if (!$isLightweightAction && !empty($advancedConfig['foreign_key_display']) && is_array($advancedConfig['foreign_key_display'])) {
            foreach ($advancedConfig['foreign_key_display'] as $refTable => $displayExpr) {
                if (is_string($refTable) && $refTable !== '' && is_string($displayExpr) && trim($displayExpr) !== '') {
                    $config['foreignKey']['display'][$refTable] = trim($displayExpr);
                }
            }
        }
        if (!$isLightweightAction && !empty($advancedConfig['foreign_keys']) && is_array($advancedConfig['foreign_keys'])) {
            foreach ($advancedConfig['foreign_keys'] as $colName => $fkDef) {
                if (!is_array($fkDef)) {
                    continue;
                }

                $explicitMode = isset($fkDef['mode']) ? (string)$fkDef['mode'] : '';
                $mode = in_array($explicitMode, ['input', 'datalist', 'suggestion', 'select', 'select2'], true) ? $explicitMode : 'input';
                $listKey = !empty($fkDef['list_key']) ? (string)$fkDef['list_key'] : $colName;
                $source = $fkDef['source'] ?? 'sql';

                if ($source === 'sql') {
                    $query = self::resolveTokens((string)($fkDef['query'] ?? ''), $context, null);
                    if (!empty($query)) {
                        // If select/select2/suggestion mode or complex query requiring immediate resolution
                        if (
                            in_array($mode, ['suggestion', 'select', 'select2'], true)
                            || str_contains(strtoupper($query), ' JOIN ')
                            || str_contains(strtoupper($query), ' WHERE ')
                            || str_contains(strtoupper($query), ' GROUP BY ')
                        ) {
                            if ($mysqli instanceof \mysqli) {
                                $items = [];
                                try {
                                    $res = $mysqli->query($query);
                                    if ($res) {
                                        while ($r = $res->fetch_row()) {
                                            if (isset($r[0])) {
                                                $val = (string)$r[0];
                                                $label = (isset($r[1]) && $r[1] !== null) ? (string)$r[1] : $val;
                                                $items[] = [
                                                    'value' => $val,
                                                    'label' => $label,
                                                ];
                                            }
                                        }
                                    }
                                } catch (\mysqli_sql_exception $e) {
                                    // Leave FK list empty if query fails
                                }
                                $config['foreignKey']['list'][$listKey] = $items;
                            } else {
                                $config['foreignKey']['list'][$listKey] = $query;
                            }
                        } else {
                            $config['foreignKey']['list'][$listKey] = $query;
                        }
                    }
                } elseif ($source === 'wp_option') {
                    $optName = (string)($fkDef['option'] ?? '');
                    $prop = (string)($fkDef['property'] ?? '');
                    $raw = get_option($optName, '{}');
                    $decoded = is_string($raw) ? json_decode($raw) : $raw;
                    $items = [];
                    foreach ((array)$decoded as $item) {
                        if (is_object($item) && !empty($prop) && isset($item->$prop)) {
                            $items[] = (string)$item->$prop;
                        } elseif (is_array($item) && !empty($prop) && isset($item[$prop])) {
                            $items[] = (string)$item[$prop];
                        } elseif (is_scalar($item)) {
                            $items[] = (string)$item;
                        }
                    }
                    $config['foreignKey']['list'][$listKey] = $items;
                } elseif ($source === 'wp_users') {
                    $field = (string)($fkDef['field'] ?? 'user_login');
                    $includeEmpty = !empty($fkDef['include_empty']);
                    $users = get_users();
                    $items = $includeEmpty ? [""] : [];
                    foreach ($users as $user) {
                        if (isset($user->$field)) {
                            $items[] = (string)$user->$field;
                        }
                    }
                    $config['foreignKey']['list'][$listKey] = $items;
                }

                $config['foreignKey'][$mode][$colName] = $listKey;
                if ($explicitMode !== '' && in_array($explicitMode, ['input', 'datalist', 'suggestion', 'select', 'select2'], true)) {
                    $config['foreignKey']['mode'][$colName] = $explicitMode;
                }
            }
        }

        // 7. Readonly unless user has capability
        if (!empty($advancedConfig['readonly_unless_capability']) && is_array($advancedConfig['readonly_unless_capability'])) {
            $cap = (string)($advancedConfig['readonly_unless_capability']['capability'] ?? '');
            $columns = (array)($advancedConfig['readonly_unless_capability']['columns'] ?? []);
            $currentUser = wp_get_current_user();

            $hasAccess = false;
            if ($currentUser && !empty($currentUser->ID) && !empty($cap)) {
                if (current_user_can($cap) || in_array($cap, (array)$currentUser->roles, true)) {
                    $hasAccess = true;
                }
            }

            if (!$hasAccess) {
                foreach ($columns as $col) {
                    $config['readonly'][(string)$col] = true;
                }
            }
        }

        // 8. Access Rules (evaluated in order, first matching rule wins)
        if (!empty($advancedConfig['access_rules']) && is_array($advancedConfig['access_rules'])) {
            $currentUser = wp_get_current_user();
            $isExport = (isset($_GET['Y3N2']) && $_GET['Y3N2'] === '1') 
                || (isset($_GET['aW1n']) && $_GET['aW1n'] === '1') 
                || !empty($_GET['csv']);

            foreach ($advancedConfig['access_rules'] as $rule) {
                if (!is_array($rule)) {
                    continue;
                }

                $caps = (array)($rule['capabilities'] ?? []);
                $ruleMatches = false;

                if (empty($caps) || in_array('*', $caps, true)) {
                    $ruleMatches = true;
                } else {
                    foreach ($caps as $c) {
                        if ($c === '*' || current_user_can($c) || ($currentUser && in_array($c, (array)$currentUser->roles, true))) {
                            $ruleMatches = true;
                            break;
                        }
                    }
                }

                if ($ruleMatches) {
                    // Edit permission (respect explicit or permission locks)
                    if (isset($rule['edit'])) {
                        $config['edit'] = (empty($config['_comyli_edit_locked']) && !empty($rule['edit'])) ? 1 : 0;
                    }

                    // Visible columns (limit_cols) applied across all configured tables (even when empty [])
                    if (array_key_exists('visible_columns', $rule) && is_array($rule['visible_columns'])) {
                        $colMap = [];
                        foreach ($rule['visible_columns'] as $col) {
                            $colMap[(string)$col] = true;
                        }
                        $tablesToLimit = [];
                        if (!empty($config['tables']) && is_array($config['tables'])) {
                            foreach ($config['tables'] as $tName) {
                                $tName = trim((string)$tName);
                                if ($tName !== '') {
                                    $tablesToLimit[] = $tName;
                                }
                            }
                        }
                        if ($stdTbl !== '' && !in_array($stdTbl, $tablesToLimit, true)) {
                            $tablesToLimit[] = $stdTbl;
                        }
                        foreach ($tablesToLimit as $tLimit) {
                            $config['limit_cols'][$tLimit] = $colMap;
                        }
                    }

                    // Readonly columns
                    if (!empty($rule['readonly_columns']) && is_array($rule['readonly_columns'])) {
                        foreach ($rule['readonly_columns'] as $col) {
                            $config['readonly'][(string)$col] = true;
                        }
                    }

                    // Dynamic role-dependent CSS (appended to custom_css for Shortcode rendering)
                    if (!empty($rule['custom_css']) && is_string($rule['custom_css']) && !$isExport) {
                        $currentCss = $config['custom_css'] ?? '';
                        $config['custom_css'] = trim($currentCss . "\n" . $rule['custom_css']);
                    }

                    // First matched rule determines the access configuration
                    break;
                }
            }
        }

        // 9. Maintenance / Auto-generators (only on interactive renders, never on heartbeat/noInterface)
        $isAjaxNoInterface = !empty($config['noInterface']) || !empty($_GET['Y3N2']) || !empty($_GET['aW1n']);
        if (!$isLightweightAction && !$isAjaxNoInterface && !empty($advancedConfig['maintenance']) && is_array($advancedConfig['maintenance']) && $mysqli instanceof \mysqli) {
            $maint = $advancedConfig['maintenance'];
            if (!empty($maint['ensure_quarterly_dates']) && is_array($maint['ensure_quarterly_dates'])) {
                $qDef = $maint['ensure_quarterly_dates'];
                $maintTbl = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($qDef['table'] ?? 'tbl_naechstekontrolldaten'));
                if ($maintTbl !== '') {
                    $years = max(1, min(10, (int)($qDef['years_ahead'] ?? 3)));
                    $months = (array)($qDef['months'] ?? [1, 2, 3, 4]);
                    $day = max(1, min(28, (int)($qDef['day'] ?? 1)));
                    $currYear = (int)(function_exists('wp_date') ? wp_date('Y') : gmdate('Y'));

                    for ($y = 0; $y < $years; $y++) {
                        foreach ($months as $m) {
                            $mInt = max(1, min(12, (int)$m));
                            $dateStr = sprintf('%04d-%02d-%02d', $currYear + $y, $mInt, $day);
                            $escapedDate = $mysqli->real_escape_string($dateStr);
                            try {
                                @$mysqli->query("INSERT IGNORE INTO `{$maintTbl}` VALUES('{$escapedDate}')");
                            } catch (\mysqli_sql_exception $e) {
                                // Ignore strict mode / constraint failures
                            }
                        }
                    }
                }
            }
        }

        return $config;
    }

    /**
     * Loads the advanced configuration for a table from post meta, attributes, or built-in presets.
     *
     * @param array<string, mixed> $config
     * @param string $stdTbl
     * @return array<string, mixed>
     */
    private function loadAdvancedConfig(array $config, string $stdTbl): array {
        // 1. From pre-resolved config array
        if (!empty($config['advanced_config'])) {
            $raw = $config['advanced_config'];
            if (is_array($raw)) {
                return $raw;
            }
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        // 2. From Post Meta if comyli_id is available
        $postId = (int)($config['comyli_id'] ?? 0);
        if ($postId > 0) {
            $metaVal = get_post_meta($postId, '_comyli_advanced_config', true);
            if (!empty($metaVal)) {
                $decoded = is_string($metaVal) ? json_decode($metaVal, true) : $metaVal;
                if (is_array($decoded) && !empty($decoded)) {
                    return $decoded;
                }
            }
        }

        return [];
    }

    /**
     * Applies standard global defaults across all tables (audit fields, global foreign keys).
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $advancedConfig
     * @return array<string, mixed>
     */
    public function applyGlobalDefaults(array $config, array $advancedConfig = []): array {
        $autoAudit = $advancedConfig['ui']['auto_audit_columns'] ?? true;
        if ($autoAudit) {
            $currentUser = wp_get_current_user();
            $userLogin = ($currentUser && !empty($currentUser->ID) && !empty($currentUser->user_login)) ? $currentUser->user_login : 'System';

            $config['valueH']['lastChangedUser'] = $userLogin;
            $config['readonly']['created'] = true;
            $config['postOverride']['created'] = function_exists('current_time') ? current_time('mysql') : gmdate('Y-m-d H:i:s');
            $config['readonly']['createdUser'] = true;
            $config['valueP']['createdUser'] = $userLogin;
        }

        return $config;
    }

    /**
     * Resolves dynamic safe placeholder tokens in values and SQL queries without using eval().
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     * @param \mysqli|null $mysqli
     * @return mixed
     */
    public static function resolveTokens(mixed $value, array $context = [], ?\mysqli $mysqli = null): mixed {
        if (!is_string($value)) {
            return $value;
        }

        $str = $value;

        // Current date / time tokens (WordPress local timezone)
        $localDate = function_exists('wp_date') ? wp_date('Y-m-d') : gmdate('Y-m-d');
        $localDateTime = function_exists('current_time') ? current_time('mysql') : gmdate('Y-m-d H:i:s');
        $localYear = function_exists('wp_date') ? wp_date('Y') : gmdate('Y');

        $str = str_replace('{current_date}', $localDate, $str);
        $str = str_replace('{current_datetime}', $localDateTime, $str);
        $str = str_replace('{current_year}', $localYear, $str);

        // User tokens
        if (str_contains($str, '{current_user_login}')) {
            $u = wp_get_current_user();
            $str = str_replace('{current_user_login}', ($u && !empty($u->ID) && !empty($u->user_login)) ? $u->user_login : '', $str);
        }
        if (str_contains($str, '{current_user_id}')) {
            $str = str_replace('{current_user_id}', (string)get_current_user_id(), $str);
        }
        if (str_contains($str, '{current_user_fullname}')) {
            $u = wp_get_current_user();
            $fullName = '';
            if ($u && !empty($u->ID)) {
                $first = get_user_meta($u->ID, 'first_name', true);
                $last  = get_user_meta($u->ID, 'last_name', true);
                $fullName = implode(', ', array_filter([trim((string)$last), trim((string)$first)], static fn(string $p): bool => $p !== ''));
                if (empty($fullName)) {
                    $fullName = $u->display_name ?: $u->user_login;
                }
            }
            $str = str_replace('{current_user_fullname}', $fullName, $str);
        }

        // Year letter token: {year_letter:2024} -> calculates A-Z cyclically from base year
        $str = (string)preg_replace_callback('/\{year_letter:(\d{4})\}/', static function (array $m) use ($localYear): string {
            $baseYear = (int)$m[1];
            $currentYear = (int)$localYear;
            return chr(ord('A') + ((($currentYear - $baseYear) % 26) + 26) % 26);
        }, $str);

        $isSqlTemplate = (bool)preg_match('/^\{sql(?:_pad(\d+))?:(SELECT\s+.+)\}$/is', trim($str));

        // Reference other evaluated columns: {column:Px} (SQL-escaped only inside {sql:...} queries)
        $str = (string)preg_replace_callback('/\{column:([a-zA-Z0-9_]+)\}/', static function (array $m) use ($context, $mysqli, $isSqlTemplate): string {
            $col = $m[1];
            $val = (string)($context['columns'][$col] ?? '');
            if (!$isSqlTemplate) {
                return $val;
            }
            if ($mysqli instanceof \mysqli) {
                return $mysqli->real_escape_string($val);
            }
            return addslashes($val);
        }, $str);

        // SQL resolution: {sql:SELECT ...} or {sql_pad4:SELECT ...} (supports combined prefixes)
        $str = (string)preg_replace_callback('/\{sql(?:_pad(\d+))?:(SELECT\s+[^\}]+)\}/is', static function (array $sqlMatches) use ($mysqli): string {
            $padLen = !empty($sqlMatches[1]) ? (int)$sqlMatches[1] : 0;
            $query = trim($sqlMatches[2]);

            if ($mysqli instanceof \mysqli) {
                try {
                    $res = $mysqli->query($query);
                    if ($res && ($row = $res->fetch_row())) {
                        $scalar = $row[0] ?? '';
                        if ($padLen > 0) {
                            return str_pad((string)$scalar, $padLen, '0', STR_PAD_LEFT);
                        }
                        return (string)$scalar;
                    }
                } catch (\mysqli_sql_exception $e) {
                    return $padLen > 0 ? str_pad('1', $padLen, '0', STR_PAD_LEFT) : '';
                }
            }
            return $padLen > 0 ? str_pad('1', $padLen, '0', STR_PAD_LEFT) : '';
        }, $str);

        return $str;
    }

    /**
     * Sanitizes custom HTML attributes allowed on inputs.
     */
    private static function sanitizeHtmlParam(string $attr, bool $allowEventAttrs = false): string {
        $allowed = ['min', 'max', 'step', 'pattern', 'placeholder', 'readonly', 'required', 'style'];
        if ($allowEventAttrs) {
            $allowed[] = 'onInput';
        }
        $clean = [];

        if (preg_match_all('/([a-zA-Z_-]+)\s*=\s*(["\'])(.*?)\2/s', $attr, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $name = $m[1];
                $val = $m[3];
                if (in_array(strtolower($name), array_map('strtolower', $allowed), true)) {
                    $clean[] = $name . '="' . esc_attr($val) . '"';
                }
            }
        }

        return implode(' ', $clean);
    }

    /**
     * Safely encodes data into base64url format without dependency on external classes.
     */
    public static function base64urlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
