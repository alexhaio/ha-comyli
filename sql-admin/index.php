<?php
/**
 * Configurable-MySQL-Light-Interface - CoMyLI (Refactored)
 * 
 * Standalone Single-File SQL Administrator.
 * Secures inputs via Prepared Statements and outputs via strict Escaping.
 */
namespace Comyli\Standalone;

if (!defined('ABSPATH') && session_status() === PHP_SESSION_NONE) {
    session_start();
}

// -----------------------------------------------------------------------------
// 1. SECURITY & HELPERS
// -----------------------------------------------------------------------------

class Security {
    private static ?ConfigHandler $config = null;

    public static function setConfig(ConfigHandler $config): void {
        self::$config = $config;
    }

    public static function escapeHtml(?string $string): string {
        return htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8');
    }

    public static function escapeAttr(?string $string): string {
        return htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8');
    }

    public static function generateCsrfToken(): string {
        if (self::$config && $cb = self::$config->get('csrf_generator')) {
            return $cb();
        }
        if (empty($_SESSION['comyli_csrf'])) {
            $_SESSION['comyli_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['comyli_csrf'];
    }

    public static function verifyCsrfToken(string|array|null $token): bool {
        if (!is_string($token)) {
            return false;
        }
        if (self::$config && $cb = self::$config->get('csrf_validator')) {
            return $cb($token);
        }
        if (empty($_SESSION['comyli_csrf']) || empty($token)) {
            return false;
        }
        return hash_equals($_SESSION['comyli_csrf'], $token);
    }

    public static function base64urlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64urlDecode(string $data): string {
        $padLen = (4 - (strlen($data) % 4)) % 4;
        return (string)base64_decode(strtr($data, '-_', '+/') . str_repeat('=', $padLen));
    }

    public static function unslash($value) {
        if (self::$config && $cb = self::$config->get('unslash')) {
            return $cb($value);
        }
        return $value;
    }

    /**
     * Reads a scalar request value, applies unslash(), and rejects arrays/non-scalars cleanly.
     */
    public static function getScalarParam(array $source, string $key, string $default = ''): string {
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            return $default;
        }
        $val = self::unslash((string)$source[$key]);
        return is_scalar($val) ? (string)$val : $default;
    }
}

// -----------------------------------------------------------------------------
// 2. DATABASE (MySQLi Wrapper with Prepared Statements)
// -----------------------------------------------------------------------------

class Database {
    private \mysqli $mysqli;
    public string $customError = '';

    public function __construct(\mysqli $mysqli) {
        $this->mysqli = $mysqli;
        if ($this->mysqli->connect_errno) {
            die('CoMyLi Connect Error: ' . $this->mysqli->connect_errno);
        }
    }

    public function getMysqli(): \mysqli {
        return $this->mysqli;
    }

    /**
     * Executes a raw query (use only for trusted SELECTs or structural queries)
     */
    public function query(string $sql): \mysqli_result|bool {
        try {
            return $this->mysqli->query($sql);
        } catch (\mysqli_sql_exception $e) {
            $this->customError = $e->getMessage();
            return false;
        }
    }

    /**
     * Executes a prepared statement and returns the result.
     *
     * @param string $sql The query string with ? placeholders
     * @param array $params The parameters to bind
     * @return \mysqli_result|bool|int Returns result for SELECT, affected_rows for INSERT/UPDATE/DELETE, or false on failure
     */
    public function executePrepared(string $sql, array $params = []) {
        try {
            $stmt = $this->mysqli->prepare($sql);
            if (!$stmt) {
                $this->customError = $this->mysqli->error;
                return false;
            }

            if (!empty($params)) {
                $types = '';
                foreach ($params as $param) {
                    if (is_int($param)) {
                        $types .= 'i';
                    } elseif (is_float($param)) {
                        $types .= 'd';
                    } else {
                        $types .= 's';
                    }
                }
                $stmt->bind_param($types, ...$params);
            }

            if (!$stmt->execute()) {
                $this->customError = $stmt->error ?: $this->mysqli->error;
                $stmt->close();
                return false;
            }

            $result = $stmt->get_result(); // Only works for SELECT, SHOW, DESCRIBE
            if ($result === false) {
                $affected = $stmt->affected_rows;
                $stmt->close();
                return $affected >= 0 ? $affected : false;
            }

            $stmt->close();
            return $result;
        } catch (\mysqli_sql_exception $e) {
            $this->customError = $e->getMessage();
            return false;
        }
    }

    public function getError(): string {
        if ($this->customError !== '') {
            return $this->customError;
        }
        return $this->mysqli->error;
    }
}

// -----------------------------------------------------------------------------
// 3. CONFIGURATION HANDLER
// -----------------------------------------------------------------------------

/**
 * Handles the configuration array for the CoMyLi Standalone Application.
 */
class ConfigHandler {
    private array $config;

    public function __construct(array $override = []) {
        $defaults = [
            'version' => 30800,
            'sqlLogDuration' => 60 * 60 * 24 * 7,
            'path' => [
                'codejar' => 'assets/codejar.js',
                'prismjs' => 'assets/prism.min.js',
                'prismcss' => 'assets/prism.min.css',
                'prismsql' => 'assets/prism-sql.min.js',
                'chartJS' => '../js/chart.umd.min.js',
                'css' => 'style.css',
                'js' => 'functions.js',
                'jquery' => ''
            ],
            'localPath' => [
                'files' => './files/'
            ],
            'format' => [
                'decimalSeparator' => ','
            ],
            'db' => '',
            'limit' => 100,
            'edit' => 0,
            'insert' => 1,
            'eval' => 0,
            'editSQL' => 0,
            'primaryEdit' => 0,
            'filter' => 1,
            'pages' => 1,
            'showTypes' => 0,
            'listQueries' => 0,
            'listTables' => 0,
            'csvExport' => 0,
            'imgShow' => 0,
            'noInterface' => 0,
            'gui' => [
                'insert_top' => 0,
                'insert_bottom' => 1
            ],
            'limit_cols' => [],
            'global' => [
                'fileCode' => '[FS_FILE]'
            ],
            'valueH' => [],
            'valueP' => []
        ];

        // LDAP default logic only in standalone mode outside WordPress
        if (!defined('ABSPATH') && (isset($_SESSION["ldap"]["cn"][0]) || isset($_SESSION["ldap"]["samaccountname"][0]))) {
            $user = !empty($_SESSION["ldap"]["cn"][0]) ? $_SESSION["ldap"]["cn"][0] : $_SESSION["ldap"]["samaccountname"][0];
            $defaults['valueH']['lastChangedUser'] = $user;
            $defaults['valueP']['createdUser'] = $user;
        }

        $this->config = array_replace_recursive($defaults, $override);
    }

    public function get(string $key, $default = null) {
        return $this->config[$key] ?? $default;
    }

    public function set(string $key, $value): void {
        $this->config[$key] = $value;
    }

    public function getArray(string $key): array {
        if (!isset($this->config[$key])) return [];
        if (is_array($this->config[$key])) return $this->config[$key];

        if (is_string($this->config[$key])) {
            $cols = array_map('trim', explode(',', $this->config[$key]));
            $res = [];
            foreach ($cols as $c) {
                if ($c !== '') $res[$c] = true;
            }
            if ($key === 'limit_cols') {
                $table = $this->config['tables'][0] ?? '';
                if ($table) return [$table => $res];
            }
            return $res;
        }
        return [];
    }

    public function getAll(): array {
        return $this->config;
    }
}

// -----------------------------------------------------------------------------
// 4. FIELD & DATA FORMATTING
// -----------------------------------------------------------------------------

class FieldHandler {
    private static array $tableColumnsCache = [];

    /**
     * Retrieves full column information (including comments, defaults, types) for a table.
     */
    public static function getTableColumns(string $table, Database $db): array {
        if (empty($table)) return [];
        if (!isset(self::$tableColumnsCache[$table])) {
            self::$tableColumnsCache[$table] = [];
            $escaped = $db->getMysqli()->real_escape_string($table);
            $res = $db->query("SHOW FULL COLUMNS FROM `$escaped`");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    self::$tableColumnsCache[$table][$row['Field']] = $row;
                }
            }
        }
        return self::$tableColumnsCache[$table];
    }

    /**
     * Extracts and maps field information from a mysqli_field object.
     */
    public static function getFieldInfo(object $val, Database $db): array {
        $info = [
            'name' => $val->name,
            'table' => $val->table,
            'type' => $val->type,
            'decimals' => $val->decimals ?? 0,
            'max_length' => $val->max_length ?? 0,
            'length' => $val->length ?? 0,
            'def' => $val->def ?? '',
            'flag' => [
                'notNull'   => ($val->flags & 1),
                'primary'   => ($val->flags & 2),
                'unique'    => ($val->flags & 4),
                'multiple'  => ($val->flags & 8),
                'blob'      => ($val->flags & 16),
                'unsigned'  => ($val->flags & 32),
                'zerofill'  => ($val->flags & 64),
                'binary'    => ($val->flags & 128),
                'enum'      => ($val->flags & 256),
                'autoincr'  => ($val->flags & 512),
                'timestamp' => ($val->flags & 2048),
                'noDefault' => ($val->flags & 4096),
                'onUpdate'  => ($val->flags & 8192),
            ]
        ];

        // Column comments and Default detection
        $tableName = !empty($val->orgtable) ? $val->orgtable : $val->table;
        $fieldName = !empty($val->orgname) ? $val->orgname : $val->name;
        $info['comment'] = '';

        if (!empty($tableName)) {
            $cols = self::getTableColumns($tableName, $db);
            if (isset($cols[$fieldName])) {
                $info['comment'] = $cols[$fieldName]['Comment'] ?? '';
                if (empty($info['def']) && !$info['flag']['noDefault'] && isset($cols[$fieldName]['Default'])) {
                    $info['default'] = $cols[$fieldName]['Default'];
                }
                if (in_array((int)$val->type, [7, 12], true) && empty($info['flag']['onUpdate'])) {
                    $extra = (string)($cols[$fieldName]['Extra'] ?? '');
                    if (stripos($extra, 'on update') !== false) {
                        $info['flag']['onUpdate'] = 8192;
                    }
                }
            }
        }

        return $info;
    }

    /**
     * Safely escapes a parameter value for inclusion in SQL while preserving leading-zero identifiers.
     */
    public static function escapeSqlLiteral($value, ConfigHandler $config): string {
        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value) || (is_string($value) && ($value === '0' || (ctype_digit($value) && $value[0] !== '0')))) {
            return (string)(int)$value;
        }
        if (is_float($value) || (is_string($value) && preg_match('/^-?(?:0|[1-9]\d*)\.\d+$/', $value))) {
            return (string)(float)$value;
        }

        $str = (string)$value;
        if ($mysqli = $config->get('mysqli')) {
            if ($mysqli instanceof \mysqli) {
                return "'" . $mysqli->real_escape_string($str) . "'";
            }
        }
        if (function_exists('esc_sql')) {
            return "'" . esc_sql($str) . "'";
        }
        return "'" . addslashes($str) . "'";
    }

    /**
     * Replaces SQL tokens outside string literals and SQL comments.
     */
    private static function replaceTokensOutsideLiterals(string $sql, callable $replacer): string {
        $len = strlen($sql);
        $out = '';
        $buf = '';
        $i = 0;
        $quote = null;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($quote !== null) {
                $out .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $out .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === $quote) {
                    if ($next === $quote) {
                        $out .= $next;
                        $i += 2;
                        continue;
                    }
                    $quote = null;
                }
                $i++;
                continue;
            }

            if ($ch === '-' && $next === '-') {
                if ($buf !== '') {
                    $out .= $replacer($buf);
                    $buf = '';
                }
                $nl = strpos($sql, "\n", $i);
                if ($nl === false) {
                    $out .= substr($sql, $i);
                    $i = $len;
                } else {
                    $out .= substr($sql, $i, $nl - $i + 1);
                    $i = $nl + 1;
                }
                continue;
            }

            if ($ch === '/' && $next === '*') {
                if ($buf !== '') {
                    $out .= $replacer($buf);
                    $buf = '';
                }
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    $out .= substr($sql, $i);
                    $i = $len;
                } else {
                    $out .= substr($sql, $i, $end - $i + 2);
                    $i = $end + 2;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                if ($buf !== '') {
                    $out .= $replacer($buf);
                    $buf = '';
                }
                $quote = $ch;
                $out .= $ch;
                $i++;
                continue;
            }

            $buf .= $ch;
            $i++;
        }

        if ($buf !== '') {
            $out .= $replacer($buf);
        }

        return $out;
    }

    /**
     * Resolves dynamic context tokens ({current_user_id}, {current_user_name}, {get:param})
     * and named placeholders (:param_name) safely outside SQL string literals and comments.
     */
    public static function resolveParameters(string $sql, ConfigHandler $config): string {
        $userId = function_exists('get_current_user_id') ? (int)get_current_user_id() : 0;
        $userName = '';
        if (function_exists('wp_get_current_user')) {
            $u = wp_get_current_user();
            if ($u && !empty($u->user_login)) {
                $userName = $u->user_login;
            }
        }

        // Prepare :param_name map
        $params = $config->get('params');
        $paramMap = [];
        if (is_array($params)) {
            $paramMap = $params;
        } elseif (is_string($params) && !empty($params)) {
            $trimmed = trim($params);
            if (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $paramMap = $decoded;
                }
            } else {
                parse_str($trimmed, $parsed);
                if (is_array($parsed)) {
                    $paramMap = $parsed;
                }
            }
        }
        foreach ($_GET as $gk => $gv) {
            if (!isset($paramMap[$gk]) && is_scalar($gv)) {
                $paramMap[$gk] = Security::unslash($gv);
            }
        }

        return self::replaceTokensOutsideLiterals($sql, function (string $chunk) use ($config, $userId, $userName, $paramMap): string {
            return (string)preg_replace_callback(
                '/\{current_user_id\}|\{current_user_name\}|\{get:([a-zA-Z0-9_-]+)\}|:([a-zA-Z_][a-zA-Z0-9_]*)/',
                function (array $m) use ($config, $userId, $userName, $paramMap): string {
                    if ($m[0] === '{current_user_id}') {
                        return (string)$userId;
                    }
                    if ($m[0] === '{current_user_name}') {
                        return self::escapeSqlLiteral($userName, $config);
                    }
                    if (!empty($m[1])) {
                        $val = Security::getScalarParam($_GET, $m[1]);
                        return self::escapeSqlLiteral($val, $config);
                    }
                    if (!empty($m[2]) && array_key_exists($m[2], $paramMap)) {
                        return self::escapeSqlLiteral($paramMap[$m[2]], $config);
                    }
                    return $m[0];
                },
                $chunk
            );
        });
    }

    /**
     * Resolves custom [QRY] markers recursively with cycle detection and binds dynamic parameters.
     *
     * @param string[] $visited
     */
    public static function resolveSQL(string $qryName, ConfigHandler $config, array $visited = []): string {
        $cleanQryName = trim((string)preg_replace('/\.sql$/i', '', $qryName));
        if ($cleanQryName === '' || in_array($cleanQryName, $visited, true)) {
            return '';
        }
        $visited[] = $cleanQryName;

        $tableId = intval($config->get('comyli_id', 0));
        $tblParam = $tableId > 0 ? $tableId : null;

        // Capability check via Permissions (bypassed only for trusted system cron via skip_perm_check)
        if (!$config->get('skip_perm_check') && class_exists('\\ha\\CoMyLi\\Permissions') && !\ha\CoMyLi\Permissions::can_view_query($cleanQryName, $tblParam)) {
            return '';
        }

        $qry = '';
        if (class_exists('\\ha\\CoMyLi\\QueryManager')) {
            $dbSql = \ha\CoMyLi\QueryManager::get_query_sql($cleanQryName, $tblParam);
            if (!empty($dbSql)) {
                $qry = $dbSql;
            }
        }

        if (empty($qry)) {
            return '';
        }

        $match = preg_split("/(\[QRY\]|\[QUERY\])(.*?)(\[\/QRY\]|\[\/QUERY\])/ims", $qry, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (is_array($match) && sizeof($match) > 1) {
            $resolved = '';
            for ($i = 0; $i < sizeof($match); $i += 4) {
                $resolved .= $match[$i];
                if (!empty($match[$i + 2])) {
                    $subTarget = trim((string)$match[$i + 2]);
                    $subSql = self::resolveSQL($subTarget, $config, $visited);
                    if ($subSql === '') {
                        return '';
                    }
                    $subAlias = preg_replace('/[^a-zA-Z0-9_]/', '_', $subTarget) ?: 'subq';
                    $resolved .= "(" . $subSql . "\n) AS `" . $subAlias . "` ";
                }
            }
            $qry = $resolved;
        }

        // Resolve dynamic context parameters and tokens
        $qry = self::resolveParameters($qry, $config);

        return rtrim(trim($qry), "; \t\n\r\0\x0B");
    }
}

class FilterHandler {
    private ConfigHandler $config;
    
    public function __construct(ConfigHandler $config) {
        $this->config = $config;
    }

    /**
     * Builds parameterized WHERE fragments from server-signed config['where'] constraints.
     *
     * @param array<int, array<string, mixed>> $fields
     * @return array{clauses: string[], params: string[]}
     */
    public static function buildForcedWhere(ConfigHandler $config, array $fields): array {
        $forced = $config->get('where', []);
        if (!is_array($forced) || empty($forced)) {
            return ['clauses' => [], 'params' => []];
        }

        $valid = [];
        foreach ($fields as $f) {
            if (!empty($f['name'])) {
                $valid[(string)$f['name']] = true;
            }
        }

        $clauses = [];
        $params = [];
        foreach ($forced as $col => $val) {
            if (!is_string($col) || !isset($valid[$col])) {
                continue;
            }
            if ($val === null) {
                $clauses[] = "`$col` IS NULL";
            } else {
                $clauses[] = "`$col` = ?";
                $params[] = (string)$val;
            }
        }

        return ['clauses' => $clauses, 'params' => $params];
    }
    
    public function getWhereClause(array $fields): array {
        $where = [];
        $params = [];
        $types = "";

        // Programmatic server-enforced scope constraints (e.g. ['person_id' => 123])
        $forced = self::buildForcedWhere($this->config, $fields);
        if (!empty($forced['clauses'])) {
            $where = array_merge($where, $forced['clauses']);
            $params = array_merge($params, $forced['params']);
            $types .= str_repeat("s", count($forced['params']));
        }

        // Volltextsuche (Search row)
        $searchKey = Security::base64urlEncode('search');
        $search = Security::getScalarParam($_GET, $searchKey);
        if ($search !== '') {
            $orClauses = [];
            foreach ($fields as $field) {
                // only search text/string fields or numeric
                // skip binary blobs (252 with binary flag) and json (245)
                $isBinaryBlob = ($field['type'] == 252 && !empty($field['flag']['binary']));
                if (!$isBinaryBlob && $field['type'] != 245) {
                    $orClauses[] = "`" . $field['name'] . "` LIKE ?";
                    $params[] = "%$search%";
                }
            }
            if (!empty($orClauses)) {
                $where[] = "(" . implode(" OR ", $orClauses) . ")";
                $types = str_repeat("s", count($params));
            }
        }
        
        foreach ($fields as $field) {
            $key = Security::base64urlEncode("whereA01" . $field['name']);
            $keyFrom = Security::base64urlEncode("whereA01from_" . $field['name']);
            $keyTo = Security::base64urlEncode("whereA01to_" . $field['name']);
            
            $valFrom = Security::getScalarParam($_GET, $keyFrom);
            $valTo = Security::getScalarParam($_GET, $keyTo);
            // Handle Date Ranges
            if ($valFrom !== '' || $valTo !== '') {
                
                if ($valFrom !== '' && $valTo !== '') {
                    $where[] = "`" . $field['name'] . "` BETWEEN ? AND ?";
                    $params[] = $valFrom;
                    $params[] = $valTo . " 23:59:59"; // Cover the whole end day
                    $types .= "ss";
                } elseif ($valFrom !== '') {
                    $where[] = "`" . $field['name'] . "` >= ?";
                    $params[] = $valFrom;
                    $types .= "s";
                } elseif ($valTo !== '') {
                    $where[] = "`" . $field['name'] . "` <= ?";
                    $params[] = $valTo . " 23:59:59";
                    $types .= "s";
                }
            }
            // Normal field handling
            elseif (($val = Security::getScalarParam($_GET, $key)) !== '') {
                
                if (preg_match('/^(<=|>=|<|>|!=|=)\s*(.+)$/', trim($val), $matches)) {
                    $op = $matches[1];
                    $cleanVal = ltrim($matches[2]);
                    $where[] = "`" . $field['name'] . "` $op ?";
                    $params[] = $cleanVal;
                    $types .= "s";
                } elseif (str_starts_with(trim($val), '!~')) {
                    $cleanVal = ltrim(substr(trim($val), 2));
                    if (strpos($cleanVal, '%') === false && strpos($cleanVal, '_') === false) $cleanVal = "%" . $cleanVal . "%";
                    $where[] = "`" . $field['name'] . "` NOT LIKE ?";
                    $params[] = $cleanVal;
                    $types .= "s";
                } else {
                    if (strpos($val, '%') === false && strpos($val, '_') === false) $val = "%" . $val . "%";
                    $where[] = "`" . $field['name'] . "` LIKE ?";
                    $params[] = $val;
                    $types .= "s";
                }
            }
        }
        
        return [
            'sql' => empty($where) ? "" : " WHERE " . implode(" AND ", $where),
            'params' => $params,
            'types' => $types
        ];
    }
}

// -----------------------------------------------------------------------------
// 5. HTML RENDERING (Table & Forms)
// -----------------------------------------------------------------------------

class HtmlRenderer {
    private ConfigHandler $config;
    private Database $db;
    private string $uid = '';
    /** @var array<string, array<int, array{value: string, label: string}>> */
    private array $fkOptionsCache = [];
    /** @var array<string, array<string, string>> */
    private array $fkLabelMap = [];
    /** @var array<string, string> */
    private array $fkModes = [];
    /** @var array<string, string> */
    private array $fkListKeys = [];
    private bool $constraintsPrepared = false;

    public function __construct(ConfigHandler $config, Database $db) {
        $this->config = $config;
        $this->db = $db;
    }

    /**
     * Detects common human-readable display column(s) on a referenced FK table.
     */
    private function detectDisplayExpression(string $refTable): string {
        $cols = FieldHandler::getTableColumns($refTable, $this->db);
        if (empty($cols)) {
            return '';
        }
        $lowerMap = [];
        foreach ($cols as $cName => $_meta) {
            $lowerMap[strtolower((string)$cName)] = (string)$cName;
        }
        if (isset($lowerMap['nachname'], $lowerMap['vorname'])) {
            return "CONCAT(COALESCE(`{$lowerMap['nachname']}`, ''), ', ', COALESCE(`{$lowerMap['vorname']}`, ''))";
        }
        $candidates = ['bezeichnung', 'name', 'titel', 'title', 'grund', 'beschreibung', 'label', 'user_login', 'display_name', 'kuerzel', 'code'];
        foreach ($candidates as $cand) {
            if (isset($lowerMap[$cand])) {
                return "`{$lowerMap[$cand]}`";
            }
        }
        return '';
    }

    /**
     * Auto-discovers SQL foreign key constraints via INFORMATION_SCHEMA and configures FK modes.
     */
    private function addConstraints(string $table): void {
        if ($table === '') {
            return;
        }
        $fk = $this->config->getArray('foreignKey');
        $escapedTable = $this->db->getMysqli()->real_escape_string($table);
        $sql = "SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = '$escapedTable'
                  AND REFERENCED_TABLE_NAME IS NOT NULL";
        try {
            $res = $this->db->query($sql);
        } catch (\Throwable $e) {
            return;
        }
        if (!$res) {
            return;
        }
        $changed = false;
        while ($row = $res->fetch_assoc()) {
            $col = (string)($row['COLUMN_NAME'] ?? '');
            $refTable = (string)($row['REFERENCED_TABLE_NAME'] ?? '');
            $refCol = (string)($row['REFERENCED_COLUMN_NAME'] ?? '');
            if ($col === '' || $refTable === '' || $refCol === '') {
                continue;
            }
            $alreadyConfigured = isset($fk['input'][$col]) || isset($fk['suggestion'][$col]) || isset($fk['select'][$col]) || isset($fk['select2'][$col]);
            if ($alreadyConfigured) {
                continue;
            }

            $displayExpr = '';
            if (!empty($fk['display'][$refTable]) && is_string($fk['display'][$refTable])) {
                $displayExpr = $fk['display'][$refTable];
            } else {
                $displayExpr = $this->detectDisplayExpression($refTable);
            }

            $escapedRefTable = str_replace('`', '``', $refTable);
            $escapedRefCol = str_replace('`', '``', $refCol);
            if ($displayExpr !== '') {
                $fkSql = "SELECT `$escapedRefCol`, $displayExpr FROM `$escapedRefTable` ORDER BY 2";
            } else {
                $fkSql = "SELECT `$escapedRefCol` FROM `$escapedRefTable` ORDER BY 1";
            }

            $fk['list'][$col] = $fkSql;
            $fk['input'][$col] = $col;
            $changed = true;
        }
        if ($changed) {
            $this->config->set('foreignKey', $fk);
        }
    }

    /**
     * Resolves FK modes ('select' for <= 200 options, 'datalist' for > 200) before rendering filters/rows.
     */
    public function prepareForeignKeys(string $table = ''): void {
        if ($this->constraintsPrepared) {
            return;
        }
        $this->constraintsPrepared = true;

        if ($table !== '') {
            $this->addConstraints($table);
        }

        $fk = $this->config->getArray('foreignKey');
        $explicitModes = is_array($fk['mode'] ?? null) ? $fk['mode'] : [];
        $allCols = [];

        foreach (['select2', 'select', 'input', 'suggestion'] as $group) {
            if (!empty($fk[$group]) && is_array($fk[$group])) {
                foreach ($fk[$group] as $colName => $listKey) {
                    if (!isset($allCols[$colName])) {
                        $allCols[$colName] = ['group' => $group, 'listKey' => (string)$listKey];
                    }
                }
            }
        }

        if (empty($allCols)) {
            return;
        }

        $changed = false;
        foreach ($allCols as $colName => $meta) {
            $listKey = $meta['listKey'];
            $group = $meta['group'];
            $options = $this->resolveForeignKeyOptions($listKey);

            $explicit = isset($explicitModes[$colName]) ? (string)$explicitModes[$colName] : '';
            if (in_array($explicit, ['select', 'select2', 'datalist', 'input', 'suggestion'], true)) {
                $mode = $explicit;
            } elseif ($group === 'select2' || $group === 'select' || $group === 'suggestion') {
                $mode = $group;
            } else {
                $mode = (count($options) <= 200) ? 'select' : 'datalist';
            }

            $this->fkModes[$colName] = $mode;
            $this->fkListKeys[$colName] = $listKey;
            $fk['_mode'][$colName] = $mode;

            if ($mode === 'select' && !isset($fk['select'][$colName])) {
                $fk['select'][$colName] = $listKey;
                $changed = true;
            } elseif ($mode === 'datalist' && !isset($fk['input'][$colName]) && !isset($fk['suggestion'][$colName])) {
                $fk['input'][$colName] = $listKey;
                $changed = true;
            }
        }
        $fk['_mode'] = $this->fkModes;
        if ($changed || !empty($this->fkModes)) {
            $this->config->set('foreignKey', $fk);
        }
    }

    public function renderField(array $info, ?string $value, ?array $infos = null, ?array $row = null): string {
        $value = $value ?? '';

        // Value Overrides
        if (isset($this->config->getArray('valueOverride')[$info['name']])) {
            $value = (string)$this->config->getArray('valueOverride')[$info['name']];
        }

        $type = $info['type'];
        $colName = $info['name'];
        $fk = $this->config->getArray('foreignKey');
        $resolvedMode = $this->fkModes[$colName] ?? '';

        if ($resolvedMode !== '') {
            return $this->mkSelect($info, $value, $resolvedMode);
        } elseif (isset($fk['select2'][$colName])) {
            return $this->mkSelect($info, $value, 'select2');
        } elseif (isset($fk['select'][$colName])) {
            return $this->mkSelect($info, $value, 'select');
        } elseif (isset($fk['input'][$colName])) {
            return $this->mkSelect($info, $value, 'input');
        } elseif (isset($fk['suggestion'][$colName])) {
            return $this->mkSelect($info, $value, 'suggestion');
        } elseif ($type == 1) {
            return $this->mkBool($info, $value);
        } elseif (in_array($type, [2, 3, 8, 9])) {
            return $this->mkInt($info, $value);
        } elseif (in_array($type, [4, 5, 246])) {
            return $this->mkFloat($info, $value);
        } elseif ($type == 10) {
            return $this->mkDate($info, $value);
        } elseif (in_array($type, [7, 12])) {
            return $this->mkTimestamp($info, $value);
        } elseif ($type == 245) {
            return $this->mkJSON($info, $value);
        } elseif ($type == 252 && ($info['flag']['binary'] ?? false)) {
            return $this->mkBlob($info, $value, $infos, $row);
        } elseif ($type == 252) {
            return $this->mkTextarea($info, $value);
        } elseif ($type == 254) {
            return $this->mkEnum($info, $value);
        } else {
            return $this->mkText($info, $value);
        }
    }

    public function renderFilterField(array $info, string $value, string $key, string $formId = 'fsp'): string {
        $type = $info['type'];
        $fAttr = "form='" . Security::escapeAttr($formId) . "'";

        // Date (10), Datetime (12), Timestamp (7)
        if (in_array($type, [7, 10, 12])) {
            $keyFrom = Security::base64urlEncode("whereA01from_" . $info['name']);
            $keyTo = Security::base64urlEncode("whereA01to_" . $info['name']);
            $valFrom = Security::escapeAttr(Security::getScalarParam($_GET, $keyFrom));
            $valTo = Security::escapeAttr(Security::getScalarParam($_GET, $keyTo));

            $out = "<div style='display:flex; flex-direction:column; gap:4px; width:100%;'>";
            $out .= "<div style='display:flex; align-items:center;'><span style='font-size:0.8em; margin-right:4px; width:25px; color:#64748b;'>Von</span> <input $fAttr class='filter' name='" . Security::escapeAttr($keyFrom) . "' type='date' value='$valFrom' style='font-size:0.9em; padding:2px; flex:1;' /></div>";
            $out .= "<div style='display:flex; align-items:center;'><span style='font-size:0.8em; margin-right:4px; width:25px; color:#64748b;'>Bis</span> <input $fAttr class='filter' name='" . Security::escapeAttr($keyTo) . "' type='date' value='$valTo' style='font-size:0.9em; padding:2px; flex:1;' /></div>";
            $out .= "</div>";
            return $out;
        }

        $baseAttr = "$fAttr name='" . Security::escapeAttr($key) . "' class='filter' size='1'";

        // Enum Dropdown
        if (!empty($info['flag']['enum']) || $type == 254) {
            $table = !empty($info['table']) ? $info['table'] : '';
            $field = $info['name'];
            $finfoType = '';
            if (!empty($table)) {
                $cols = FieldHandler::getTableColumns($table, $this->db);
                if (isset($cols[$field])) {
                    $finfoType = $cols[$field]['Type'] ?? '';
                }
            }
            if (empty($finfoType) && !empty($table)) {
                $escapedTable = $this->db->getMysqli()->real_escape_string($table);
                $escapedField = $this->db->getMysqli()->real_escape_string($field);
                $res = $this->db->query("SHOW COLUMNS FROM `$escapedTable` WHERE Field = '$escapedField'");
                if ($res && $finfo = $res->fetch_object()) {
                    $finfoType = $finfo->Type ?? '';
                }
            }
            if (!empty($finfoType)) {
                $parts = [];
                if (preg_match_all("/'((?:''|[^'])*)'/", $finfoType, $matches)) {
                    $parts = array_map(function($v) { return str_replace("''", "'", $v); }, $matches[1]);
                }
                if (!empty($parts)) {
                    $out = "<select $baseAttr>";
                    $out .= "<option value=''></option>";
                    foreach ($parts as $p) {
                        $sel = ($p === $value) ? " selected" : "";
                        $out .= "<option value='" . Security::escapeAttr($p) . "'$sel>" . Security::escapeHtml($p) . "</option>";
                    }
                    $out .= "</select>";
                    return $out;
                }
            }
        }

        // Bool Dropdown
        if ($type == 1) {
            $out = "<select $baseAttr>";
            $out .= "<option value=''></option>";
            $out .= "<option value='1'" . ($value === '1' ? ' selected' : '') . ">True (1)</option>";
            $out .= "<option value='0'" . ($value === '0' ? ' selected' : '') . ">False (0)</option>";
            $out .= "</select>";
            return $out;
        }

        // Foreign Key Select / Select2 Dropdown Filter
        $fkConfig = $this->config->getArray('foreignKey');
        $fkMode = $this->fkModes[$info['name']] ?? '';
        $fkSelectList = null;
        if ($fkMode === 'select2' || $fkMode === 'select') {
            $fkSelectList = $this->fkListKeys[$info['name']] ?? ($fkConfig['select2'][$info['name']] ?? ($fkConfig['select'][$info['name']] ?? null));
        } elseif ($fkMode === '') {
            $fkSelectList = $fkConfig['select2'][$info['name']] ?? ($fkConfig['select'][$info['name']] ?? null);
        }
        if ($fkSelectList !== null) {
            $options = $this->resolveForeignKeyOptions((string)$fkSelectList);
            $out = "<select $baseAttr title='" . Security::escapeAttr($info['name']) . "'><option value=''>Alle</option>";
            foreach ($options as $opt) {
                $exactVal = '= ' . $opt['value'];
                $sel = ($value === $exactVal || $value === $opt['value']) ? ' selected' : '';
                $out .= "<option value='" . Security::escapeAttr($exactVal) . "'$sel>" . Security::escapeHtml($opt['label']) . "</option>";
            }
            $out .= "</select>";
            return $out;
        }

        // Foreign Key Suggestion/Input/Datalist Dropdown
        if (in_array($fkMode, ['datalist', 'input', 'suggestion'], true) || isset($fkConfig['input'][$info['name']]) || isset($fkConfig['suggestion'][$info['name']])) {
            $fkList = $this->fkListKeys[$info['name']] ?? ($fkConfig['input'][$info['name']] ?? $fkConfig['suggestion'][$info['name']]);
            $placeholders = ['= Meier', '!~ Müller', '%GmbH%', '!= Leer'];
            $randomPlaceholder = $placeholders[array_rand($placeholders)];
            return "<div style='display:flex;'><input $baseAttr list='" . Security::escapeAttr($this->scopedDatalistId((string)$fkList)) . "' value='" . Security::escapeAttr($value) . "' placeholder='" . Security::escapeAttr($randomPlaceholder) . "' title='" . Security::escapeAttr($info['name']) . "'></div>";
        }

        // Default text input
        $numericTypes = [1, 2, 3, 4, 5, 8, 9, 246];
        if (in_array($type, $numericTypes)) {
            $placeholders = ['>= 100', '< 50', '!= 0', '= 10'];
        } else {
            $placeholders = ['= Meier', '!~ Müller', '%GmbH%', '!= Leer'];
        }
        $randomPlaceholder = $placeholders[array_rand($placeholders)];

        return "<div style='display:flex;'><input type='text' $baseAttr value='" . Security::escapeAttr($value) . "' placeholder='" . Security::escapeAttr($randomPlaceholder) . "' title='" . Security::escapeAttr($info['name']) . "'></div>";
    }

    private function scopedDatalistId(string $id): string {
        return ($this->uid !== '' ? $this->uid . '_' : '') . $id;
    }

    /**
     * Resolves and caches foreign key options as ['value' => string, 'label' => string] pairs.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function resolveForeignKeyOptions(string $fkList): array {
        if ($fkList === '') {
            return [];
        }
        if (isset($this->fkOptionsCache[$fkList])) {
            return $this->fkOptionsCache[$fkList];
        }

        $raw = $this->config->getArray('foreignKey')['list'][$fkList] ?? null;
        $options = [];

        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_array($item) && array_key_exists('value', $item)) {
                    $val = (string)$item['value'];
                    $label = array_key_exists('label', $item) ? (string)$item['label'] : $val;
                    $options[] = ['value' => $val, 'label' => $label];
                } elseif (is_scalar($item)) {
                    $str = (string)$item;
                    $options[] = ['value' => $str, 'label' => $str];
                }
            }
        } elseif (is_string($raw) && trim($raw) !== '') {
            $res = $this->db->query($raw);
            if ($res) {
                while ($row = $res->fetch_row()) {
                    if (isset($row[0])) {
                        $val = (string)$row[0];
                        $label = (isset($row[1]) && $row[1] !== null) ? (string)$row[1] : $val;
                        $options[] = ['value' => $val, 'label' => $label];
                    }
                }
            }
        }

        $this->fkOptionsCache[$fkList] = $options;
        $labelMap = [];
        foreach ($options as $opt) {
            if (!isset($labelMap[$opt['value']])) {
                $labelMap[$opt['value']] = $opt['label'];
            }
        }
        $this->fkLabelMap[$fkList] = $labelMap;
        return $options;
    }

    private function mkSelect(array $info, string $value, string $type = 'input'): string {
        $fk = $this->config->getArray('foreignKey');
        $fkList = $this->fkListKeys[$info['name']] ?? (string)($fk[$type][$info['name']] ?? ($fk['input'][$info['name']] ?? ($fk['select'][$info['name']] ?? '')));
        $param = $this->config->getArray('param')[$info['name']] ?? '';

        if ($type === 'select' || $type === 'select2') {
            $options = $this->resolveForeignKeyOptions($fkList);
            $selectClass = $type === 'select2' ? 'comyli-fk-select2' : 'comyli-fk-select';

            $out = "<div class='td'><select name='" . Security::escapeAttr($info['name']) . "' size='1' class='" . Security::escapeAttr($selectClass) . "'";
            if ($param) {
                $out .= " $param";
            }
            $out .= ">";
            $out .= "<option value=''" . ($value === '' ? ' selected' : '') . ">— Keine Auswahl —</option>";

            $matched = false;
            foreach ($options as $opt) {
                $isSel = ($value !== '' && $opt['value'] === $value);
                if ($isSel) {
                    $matched = true;
                }
                $out .= "<option value='" . Security::escapeAttr($opt['value']) . "'" . ($isSel ? ' selected' : '') . ">" . Security::escapeHtml($opt['label']) . "</option>";
            }
            if ($value !== '' && !$matched) {
                $out .= "<option value='" . Security::escapeAttr($value) . "' selected>" . Security::escapeHtml($value) . "</option>";
            }
            $out .= "</select>";
        } else {
            $out = "<div class='td'><input name='" . Security::escapeAttr($info['name']) . "' list='" . Security::escapeAttr($this->scopedDatalistId($fkList)) . "' value='" . Security::escapeAttr($value) . "'";
            if ($param) $out .= " $param";
            if ($type === 'input' || $type === 'datalist') $out .= " data-strict='true'";
            $out .= " />";
            if ($value !== '') {
                $this->resolveForeignKeyOptions($fkList);
                $label = $this->fkLabelMap[$fkList][$value] ?? '';
                if ($label !== '' && $label !== $value) {
                    $out .= " <span class='selectInfo'>(" . Security::escapeHtml($label) . ")</span>";
                }
            }
        }

        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkJSON(array $info, string $value): string {
        if ($value === "null" || $value === "") $value = '[]';
        $param = $this->config->getArray('param')[$info['name']] ?? '';
        $fk = $this->config->getArray('foreignKey');
        $fkList = $fk['input'][$info['name']] ?? ($fk['suggestion'][$info['name']] ?? $info['name']);

        $out = "<div class='td'>";
        $out .= "<input type='hidden' name='" . Security::escapeAttr($info['name']) . "' class='jsonInput' value='" . Security::escapeAttr($value) . "' />";
        $out .= "<select class='select2Input' size='1' data-label='" . Security::escapeAttr($info['name']) . "' data-list='" . Security::escapeAttr($this->scopedDatalistId($info['name'])) . "' data-fk-list='" . Security::escapeAttr($this->scopedDatalistId((string)$fkList)) . "' multiple='multiple'";
        if ($param) $out .= " $param";
        $out .= "></select></div>";
        return $out;
    }

    private function mkBool(array $info, string $value): string {
        $param = $this->config->getArray('param')[$info['name']] ?? '';
        $out = "<div class='td'><input type='hidden' name='" . Security::escapeAttr($info['name']) . "' value='0' />";
        $out .= "<input type='checkbox' name='" . Security::escapeAttr($info['name']) . "' value='1'";
        if ($param) $out .= " $param";
        if ($value === '1') $out .= " checked";
        $out .= " />";
        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkInt(array $info, string $value): string {
        if ($value === '' && isset($this->config->getArray('value')[$info['name']])) {
            $value = $this->config->getArray('value')[$info['name']];
        }
        $param = $this->config->getArray('param')[$info['name']] ?? '';

        $out = "<div class='td'><input name='" . Security::escapeAttr($info['name']) . "'";
        if ($value !== '') $out .= " value='" . Security::escapeAttr($value) . "'";
        $out .= " step='1' type='number' size='" . Security::escapeAttr((string)($info['length'] ?? 0)) . "'";
        if ($param) $out .= " $param";
        $out .= " />";
        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkFloat(array $info, string $value): string {
        if ($value === '' && isset($this->config->getArray('value')[$info['name']])) {
            $value = $this->config->getArray('value')[$info['name']];
        }
        $param = $this->config->getArray('param')[$info['name']] ?? '';
        $step = $this->config->getArray('param_step')[$info['name']] ?? 'any';

        $out = "<div class='td'><input name='" . Security::escapeAttr($info['name']) . "' type='number' size='" . Security::escapeAttr((string)($info['length'] ?? 0)) . "'";
        if ($value !== '') $out .= " value='" . Security::escapeAttr($value) . "'";
        if ($param) $out .= " $param";
        $out .= " step='" . Security::escapeAttr((string)$step) . "' />";
        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkDate(array $info, string $value): string {
        $iVal = ($value !== '0000-00-00' && $value !== '') ? " value='" . Security::escapeAttr($value) . "'" : "";
        $param = $this->config->getArray('param')[$info['name']] ?? '';

        $out = "<div class='td'><input name='" . Security::escapeAttr($info['name']) . "' type='date'$iVal";
        if ($param) $out .= " $param";
        if ($info['flag']['primary'] ?? false) $out .= " required";
        $out .= " />";
        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "'$iVal />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkTimestamp(array $info, string $value): string {
        if ($info['flag']['onUpdate'] ?? false) {
            $parsedTs = $value !== '' ? strtotime($value) : false;
            $ts = ($parsedTs !== false) ? $parsedTs : time();
            $now = function_exists('wp_date') ? wp_date('d.m.Y', $ts) : gmdate('d.m.Y', $ts);
            $out = "<div class='td' name='" . Security::escapeAttr($info['name']) . "'>" . Security::escapeHtml($now);
            if ($info['flag']['primary'] ?? false) {
                $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
            }
            $out .= "</div>";
        } else {
            $param = $this->config->getArray('param')[$info['name']] ?? '';
            $out = "<div class='td'><input name='" . Security::escapeAttr($info['name']) . "' class='timestamp' type='datetime-local' step='1' value='" . Security::escapeAttr($value) . "'";
            if ($param) $out .= " $param";
            $out .= " />";
            if ($info['flag']['primary'] ?? false) {
                $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
            }
            $out .= "</div>";
        }
        return $out;
    }

    private function mkTextarea(array $info, string $value): string {
        $classes = 'td textarea';
        $textareaClasses = '';

        $nameLower = strtolower($info['name']);
        $isSql = in_array($nameLower, ['sql', 'query', 'sql_query', 'mysql', 'abfrage'], true);

        $configuredEditors = $this->config->getArray('sql_editor');
        if (!empty($configuredEditors[$info['name']])) {
            $isSql = true;
        }

        if ($isSql) {
            $textareaClasses = 'sql-editor';
        }

        return "<div class='$classes'><textarea class='$textareaClasses' name='" . Security::escapeAttr($info['name']) . "'>" . Security::escapeHtml($value) . "</textarea></div>";
    }

    /**
     * Checks if a string matches a configured [FS_FILE] marker or known relative upload path prefix.
     */
    private function isFileLinkValue(string $value): bool {
        if ($value === '') {
            return false;
        }
        $fileCode = (string)($this->config->getArray('global')['fileCode'] ?? '[FS_FILE]');
        if ($fileCode !== '' && str_starts_with($value, $fileCode)) {
            return true;
        }
        $prefixes = array_unique(array_merge(
            ['./files/', './dokumente/', './sprachzertifikate/', './personen-vermerke/'],
            array_filter(array_values($this->config->getArray('localPath')), 'is_string')
        ));
        foreach ($prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($value, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Renders a clickable, XSS-safe link for file paths with optional [FS_FILE] prefix.
     */
    private function fsFileLink(string $rawValue, bool $showMissing = false): string {
        $fileCode = (string)($this->config->getArray('global')['fileCode'] ?? '[FS_FILE]');
        $path = ($fileCode !== '' && str_starts_with($rawValue, $fileCode))
            ? substr($rawValue, strlen($fileCode))
            : $rawValue;
        $trimmed = trim($path);
        if ($trimmed === '') {
            return '';
        }

        $slashPos = strripos($trimmed, '/');
        $fileName = ($slashPos !== false) ? substr($trimmed, $slashPos + 1) : $trimmed;
        if ($fileName === '') {
            $fileName = $trimmed;
        }
        $fileNameShort = (function_exists('mb_strlen') && mb_strlen($fileName, 'UTF-8') > 20)
            ? mb_substr($fileName, 0, 17, 'UTF-8') . '...'
            : ((strlen($fileName) > 20) ? substr($fileName, 0, 17) . '...' : $fileName);

        $isSafeUrl = (bool)preg_match('/^(https?:\/\/|\.\/|\/(?!\/))/i', $trimmed)
            && !preg_match('/^\s*(javascript|vbscript|data):/i', $trimmed);

        if ($showMissing && !file_exists($trimmed)) {
            if ($isSafeUrl) {
                return "<a class='red comyli-file-link' href='" . Security::escapeAttr($trimmed) . "' title='" . Security::escapeAttr($fileName) . "' target='_blank' rel='noopener noreferrer'>fehlt!</a>";
            }
            return "<span class='red'>" . Security::escapeHtml($fileNameShort ?: 'fehlt!') . "</span>";
        }

        if ($isSafeUrl) {
            return "<a class='comyli-file-link' href='" . Security::escapeAttr($trimmed) . "' title='" . Security::escapeAttr($fileName) . "' target='_blank' rel='noopener noreferrer'>" . Security::escapeHtml($fileNameShort) . "</a>";
        }
        return "<span title='" . Security::escapeAttr($fileName) . "'>" . Security::escapeHtml($fileNameShort) . "</span>";
    }

    private function mkText(array $info, string $value): string {
        if ($value === '' && isset($this->config->getArray('value')[$info['name']])) {
            $value = $this->config->getArray('value')[$info['name']];
        }
        $param = $this->config->getArray('param')[$info['name']] ?? '';
        $pattern = $this->config->getArray('pattern')[$info['name']] ?? '';

        $out = "<div class='td'><input name='" . Security::escapeAttr($info['name']) . "' class='mkText'";
        if ($value !== '') $out .= " value='" . Security::escapeAttr($value) . "'";
        if ($pattern) $out .= " pattern='" . Security::escapeAttr($pattern) . "' title='Format: " . Security::escapeAttr($pattern) . "'";
        if ($param) $out .= " $param";
        $out .= " />";
        if ($this->isFileLinkValue($value)) {
            $out .= ' ' . $this->fsFileLink($value);
        }
        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkEnum(array $info, string $value): string {
        $table = $this->db->getMysqli()->real_escape_string($info['table']);
        $field = $this->db->getMysqli()->real_escape_string($info['name']);

        $res = $this->db->query("SHOW COLUMNS FROM `$table` WHERE Field = '$field'");
        $enumOpts = [];
        $isNull = false;

        if ($res && $finfo = $res->fetch_object()) {
            if ($finfo->Null === 'YES') $isNull = true;
            if (!empty($finfo->Type) && preg_match_all("/'((?:''|[^'])*)'/", $finfo->Type, $matches)) {
                $enumOpts = array_map(function($v) { return str_replace("''", "'", $v); }, $matches[1]);
            }
        }

        $param = $this->config->getArray('param')[$info['name']] ?? '';
        $out = "<div class='td'><select name='" . Security::escapeAttr($info['name']) . "' size='1'";
        if ($param) $out .= " $param";
        $out .= ">";

        if ($isNull) {
            $out .= "<option" . ($value === '' ? ' selected' : '') . "></option>";
        }
        foreach ($enumOpts as $opt) {
            $out .= "<option" . ($value === $opt ? ' selected' : '') . " value='" . Security::escapeAttr($opt) . "'>" . Security::escapeHtml($opt) . "</option>";
        }
        $out .= "</select>";
        if ($info['flag']['primary'] ?? false) {
            $out .= "<input type='hidden' name='prim" . Security::escapeAttr($info['name']) . "' value='" . Security::escapeAttr($value) . "' />";
        }
        $out .= "</div>";
        return $out;
    }

    private function mkBlob(array $info, string $value, ?array $infos, ?array $row): string {
        $param = $this->config->getArray('param')[$info['name']] ?? '';
        $pattern = $this->config->getArray('pattern')[$info['name']] ?? '';

        $out = "<div class='td'><input class='mkBlob' type='file' name='" . Security::escapeAttr($info['name']) . "'";
        if ($pattern) $out .= " pattern='" . Security::escapeAttr($pattern) . "' title='Format: " . Security::escapeAttr($pattern) . "'";
        if ($param) $out .= " $param";
        $out .= " />";

        if ($this->isFileLinkValue($value)) {
            $out .= ' ' . $this->fsFileLink($value, true);
        } elseif ($value !== '') {
            $out .= "<span><i>Bild-Blob vorhanden</i></span>";
        }
        $out .= "</div>";
        return $out;
    }

    private function renderDatalists(): void {
        if ($this->config->get('foreignKey')) {
            $fk = $this->config->getArray('foreignKey');
            $datalistKeys = [];
            foreach ($this->fkModes as $colName => $mode) {
                if (in_array($mode, ['datalist', 'input', 'suggestion'], true) && isset($this->fkListKeys[$colName])) {
                    $datalistKeys[] = $this->fkListKeys[$colName];
                }
            }
            if (empty($this->fkModes)) {
                $datalistKeys = array_merge(
                    array_values($fk['input'] ?? []),
                    array_values($fk['suggestion'] ?? [])
                );
            }
            $datalistKeys = array_values(array_unique($datalistKeys));
            if (empty($datalistKeys)) {
                return;
            }
            $datalistLookup = array_flip($datalistKeys);

            if (isset($fk['list']) && is_array($fk['list'])) {
                foreach ($fk['list'] as $id => $qryOrArray) {
                    if (!isset($datalistLookup[$id])) {
                        continue;
                    }
                    $options = $this->resolveForeignKeyOptions((string)$id);
                    echo "<datalist id='" . Security::escapeAttr($this->scopedDatalistId((string)$id)) . "'>";
                    foreach ($options as $opt) {
                        $labelAttr = ($opt['label'] !== $opt['value']) ? Security::escapeHtml($opt['label']) : '';
                        echo "<option value='" . Security::escapeAttr($opt['value']) . "'>" . $labelAttr . "</option>";
                    }
                    echo "</datalist>";
                }
            }
        }
    }

    public function renderTable(string $table, array $fields, array $rows, bool $editMode, bool $insertMode, int $totalRows, int $page, int $limit, string $qryName = ''): string {
        static $instanceCounter = 0;
        $instanceCounter++;
        $this->uid = function_exists('wp_unique_id') ? wp_unique_id('comyli_') : ('comyli_' . $instanceCounter);
        $fspId = 'fsp_' . $this->uid;

        $this->prepareForeignKeys($qryName === '' ? $table : '');
        $this->renderDatalists();

        $orderKey = Security::base64urlEncode('order');
        $dirKey = Security::base64urlEncode('d');

        $visibleFieldNames = [];
        $allColsMeta = [];
        $paramMap = $this->config->getArray('param');
        foreach ($fields as $f) {
            if (!$this->isColVisible($table, $f['name'])) {
                continue;
            }
            $visibleFieldNames[] = $f['name'];
            $paramStr = (string)($paramMap[$f['name']] ?? '');
            $isReq = !empty($f['flag']['primary']) || (bool)preg_match('/\brequired\b/i', $paramStr);
            $allColsMeta[] = [
                'name'     => $f['name'],
                'required' => $isReq,
                'primary'  => !empty($f['flag']['primary']),
            ];
        }
        $visibleFieldsCount = count($visibleFieldNames);

        $colContextKey = $qryName !== ''
            ? 'qry:' . preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($qryName))
            : 'tbl:' . (int)$this->config->get('comyli_id', 0) . ':' . preg_replace('/[^a-zA-Z0-9_]/', '', $table);

        $initialHiddenCols = [];
        if (function_exists('is_user_logged_in') && is_user_logged_in() && function_exists('get_user_meta')) {
            $savedMap = get_user_meta(get_current_user_id(), '_comyli_hidden_cols', true);
            if (is_array($savedMap) && !empty($savedMap[$colContextKey]) && is_array($savedMap[$colContextKey])) {
                foreach ($savedMap[$colContextKey] as $hCol) {
                    $hColStr = (string)$hCol;
                    if ($hColStr !== '_actions' && in_array($hColStr, $visibleFieldNames, true)) {
                        $initialHiddenCols[] = $hColStr;
                    }
                }
                $initialHiddenCols = array_values(array_unique($initialHiddenCols));
            }
        }

        $allColsJson = function_exists('wp_json_encode') ? (string)wp_json_encode($allColsMeta) : (string)json_encode($allColsMeta);
        $hiddenColsJson = function_exists('wp_json_encode') ? (string)wp_json_encode($initialHiddenCols) : (string)json_encode($initialHiddenCols);

        $out = "<div class='table select comyli' data-comyli-uid='" . Security::escapeAttr($this->uid) . "' data-order-key='" . Security::escapeAttr($orderKey) . "' data-dir-key='" . Security::escapeAttr($dirKey) . "' data-col-context='" . Security::escapeAttr($colContextKey) . "' data-active-table='" . Security::escapeAttr($table) . "' data-active-qry='" . Security::escapeAttr($qryName) . "' data-all-cols='" . Security::escapeAttr($allColsJson) . "' data-hidden-cols='" . Security::escapeAttr($hiddenColsJson) . "'>";

        // Output Filter Form for this table instance
        $out .= "<form id='" . Security::escapeAttr($fspId) . "' class='comyli-fsp-form' method='GET'>";
        $out .= "<input type='submit' style='display:none;' aria-hidden='true'>";
        if ($this->config->get('comyli_id')) {
            $out .= "<input type='hidden' name='comyli_id' value='" . Security::escapeAttr((string)$this->config->get('comyli_id')) . "'>";
        }
        if ($this->config->get('comyli_ctx')) {
            $out .= "<input type='hidden' name='comyli_ctx' value='" . Security::escapeAttr((string)$this->config->get('comyli_ctx')) . "'>";
        }
        // Retain safe GET params EXCEPT transient search, whereA01, op_, page, limit, csv, img
        $csvKey = Security::base64urlEncode('csv');
        $imgKey = Security::base64urlEncode('img');
        foreach ($_GET as $key => $val) {
            $decoded = Security::base64urlDecode((string)$key);
            if ($key === 'comyli_id' || $key === 'comyli_ctx' || $key === $csvKey || $key === $imgKey || $decoded === 'search' || str_starts_with($decoded, 'whereA01') || str_starts_with($decoded, 'op_') || $decoded === 'page' || $decoded === 'limit') {
                continue;
            }
            if (is_array($val)) {
                foreach ($val as $subVal) {
                    if (is_scalar($subVal)) {
                        $out .= "<input type='hidden' name='" . Security::escapeAttr((string)$key) . "[]' value='" . Security::escapeAttr((string)$subVal) . "'>";
                    }
                }
            } elseif (is_scalar($val)) {
                $out .= "<input type='hidden' name='" . Security::escapeAttr((string)$key) . "' value='" . Security::escapeAttr((string)$val) . "'>";
            }
        }
        $out .= "</form>";

        $hiddenCssRules = [];
        foreach ($initialHiddenCols as $hCol) {
            $escapedSelectorCol = str_replace(['\\', '"', '</'], ['\\\\', '\\"', '<\\/'], $hCol);
            $hiddenCssRules[] = ".table.select.comyli[data-comyli-uid=\"{$this->uid}\"] .td[data-col=\"{$escapedSelectorCol}\"] { display: none !important; }";
        }
        $out .= "<style class='comyli-user-hidden-css'>" . implode(' ', $hiddenCssRules) . "</style>";

        $hasPK = false;
        $hasLC = false;
        foreach ($fields as $field) {
            if (!empty($field['flag']['primary'])) $hasPK = true;
            if (in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung'], true)) $hasLC = true;
        }
        $showPages = (bool)$this->config->get('pages');
        $showMenu = $showPages || $this->config->get('edit') || $this->config->get('csvExport') || !empty($allColsMeta) || ($hasPK && $hasLC);

        // Toolbar / Pagination Menu
        if ($showMenu) {
            $out .= "<div class='tr menu comyli-no-print'><div class='td seitenListe'><div>";
            if ($showPages) {
                $totalPages = $limit > 0 ? max(1, (int)ceil($totalRows / $limit)) : 1;
                if ($page >= $totalPages) {
                    $page = $totalPages - 1;
                }

                $out .= "$totalRows Eintr&auml;ge | Seite: ";
                $out .= "<select form='" . Security::escapeAttr($fspId) . "' name='" . Security::base64urlEncode('page') . "' class='page'>";
                for ($i = 0; $i < $totalPages; $i++) {
                    $sel = ($i === $page) ? " selected" : "";
                    $out .= "<option value='$i'$sel>" . ($i + 1) . "</option>";
                }
                $out .= "</select>";

                $out .= " <select form='" . Security::escapeAttr($fspId) . "' name='" . Security::base64urlEncode('limit') . "' class='limit'>";
                $limits = [10, 50, 100, 200, 500, 1000];
                if (!in_array($limit, $limits)) $limits[] = $limit;
                sort($limits);
                foreach ($limits as $l) {
                    $sel = ($l === $limit) ? " selected" : "";
                    $out .= "<option value='$l'$sel>$l Zeilen</option>";
                }
                $out .= "</select>";
            } else {
                $out .= "$totalRows Eintr&auml;ge";
            }

            // Bulk Delete Button
            if ($this->config->get('edit')) {
                $out .= " <button type='button' class='comyli-bulk-delete-btn' style='margin-left:20px; color:red; border-color:red; display:none;' title='Ausgewählte Einträge löschen'>&#10008; Ausgewählte löschen</button>";
            }

            // Export Buttons
            if ($this->config->get('csvExport')) {
                $out .= " <button type='submit' form='" . Security::escapeAttr($fspId) . "' name='" . Security::base64urlEncode('csv') . "' value='1' style='margin-left:20px;' title='Als CSV exportieren'>&#128190; CSV</button>";
            }

            // Column Visibility Toggle Button
            if (!empty($allColsMeta)) {
                $hiddenCount = count($initialHiddenCols);
                $colBtnClass = 'comyli-cols-btn' . ($hiddenCount > 0 ? ' has-hidden' : '');
                $colBtnLabel = $hiddenCount > 0 ? "&#128065; Spalten ($hiddenCount ausgeblendet)" : "&#128065; Spalten";
                $out .= " <button type='button' class='$colBtnClass' aria-expanded='false' title='Spalten individuell ein-/ausblenden'>$colBtnLabel</button>";
            }

            if ($hasPK && $hasLC) {
                $out .= " <div style='margin-left:auto; display:flex; align-items:center; gap:5px;'>";
                $out .= " <button type='button' class='comyli-btn-sync comyli-live-sync-btn' onclick='typeof COMYLI !== \"undefined\" && COMYLI.toggleLiveSync(this)' title='Live-Sync umschalten (Auto / An / Aus)' style='background-color:#3b82f6; color:white;'>&#128259; Live-Sync (Auto)</button>";
                $out .= " <span style='font-size:0.85em; color:#64748b; font-weight:bold; cursor:help; padding:2px 5px; border-radius:4px; border:1px solid #cbd5e1;' title='Live-Sync (Auto / An / Aus): Gleicht Änderungen, neue Einträge und Löschungen innerhalb der aktuellen Ansicht automatisch in Echtzeit ab und warnt bei Bearbeitungskonflikten.'>&#9432;</span>";
                $out .= " </div>";
            } else {
                $reason = !$hasLC
                    ? "Live-Sync nicht verfügbar: Tabelle besitzt keine Spalte 'lastChanged' (oder 'lstChanged' / 'letzte_aenderung')."
                    : "Live-Sync nicht verfügbar: Tabelle besitzt keinen Primärschlüssel (Primary Key).";
                $out .= " <div style='margin-left:auto; display:flex; align-items:center; gap:5px;'>";
                $out .= " <button type='button' class='comyli-btn-sync' disabled style='background-color:#94a3b8; color:#f1f5f9; cursor:not-allowed; opacity:0.6;' title='" . Security::escapeAttr($reason) . "'>&#128259; Live-Sync (Inaktiv)</button>";
                $out .= " <span style='font-size:0.85em; color:#64748b; font-weight:bold; cursor:help; padding:2px 5px; border-radius:4px; border:1px solid #cbd5e1;' title='" . Security::escapeAttr($reason) . "'>&#9432;</span>";
                $out .= " </div>";
            }

            $out .= "</div></div></div>";
        }

        // Search & Filter Rows
        if ($this->config->get('filter')) {
            $searchKey = Security::base64urlEncode('search');
            $searchValue = Security::getScalarParam($_GET, $searchKey);
            $out .= "<div class='tr comyli-no-print searchRow'>";
            $out .= "<div class='td comyli-search-cell' data-col='_actions'><input form='" . Security::escapeAttr($fspId) . "' type='submit' value='Suchen &#9775;'><div class='volltextsuche'><input form='" . Security::escapeAttr($fspId) . "' name='" . Security::escapeAttr($searchKey) . "' value='" . Security::escapeAttr($searchValue) . "' placeholder='Volltextsuche'></div></div>";
            foreach ($visibleFieldNames as $vCol) {
                $out .= "<div class='td' data-col='" . Security::escapeAttr($vCol) . "'></div>";
            }
            $out .= "</div>";

            $out .= "<div class='tr comyli-no-print'><div class='td comyli-filter-actions' data-col='_actions'><input form='" . Security::escapeAttr($fspId) . "' class='filter' type='submit' value='Filtern'><a href='#' class='cleanFilter' title='Alle Filter zurücksetzen'>&#129529;</a><button type='button' class='comyli-filter-help-btn' aria-label='Filter-Beispiele anzeigen' aria-expanded='false' title='Filter-Beispiele anzeigen'>&#9432;</button></div>";
            foreach ($fields as $field) {
                if (!$this->isColVisible($table, $field['name'])) continue;

                $key = Security::base64urlEncode("whereA01" . $field['name']);
                $val = Security::getScalarParam($_GET, $key);
                $out .= "<div class='td filterCell' data-col='" . Security::escapeAttr($field['name']) . "'>";
                if ($field['type'] != 252 || !($field['flag']['binary'] ?? false)) {
                    $out .= $this->renderFilterField($field, $val, $key, $fspId);
                }
                $out .= "</div>";
            }
            $out .= "</div>";
        }

        // 1. Header
        $currentOrder = Security::getScalarParam($_GET, $orderKey);
        $currentDir = strtoupper(Security::getScalarParam($_GET, $dirKey));
        if ($currentOrder === '' && $qryName === '' && $this->config->get('default_order')) {
            $currentOrder = (string)$this->config->get('default_order');
            $currentDir = strtoupper((string)($this->config->get('default_dir') ?: 'ASC'));
        }
        if (!in_array($currentDir, ['ASC', 'DESC'], true)) {
            $currentDir = 'ASC';
        }

        $out .= "<div class='tr b colNames comyli-colnames-row'>";
        $out .= "<div class='td' data-col='_actions'><input type='checkbox' class='comyli-bulk-select-all' title='Alle sichtbaren auswählen'></div>";
        foreach ($fields as $field) {
            if (!$this->isColVisible($table, $field['name'])) continue;

            $colName = $field['name'];
            $nextDir = ($currentOrder === $colName && $currentDir === 'ASC') ? 'DESC' : 'ASC';
            $arrow = '';
            if ($currentOrder === $colName) {
                $arrow = $currentDir === 'ASC' ? ' &#9650;' : ' &#9660;';
            }

            $comment = $field['comment'] ?? '';
            $titleAttr = !empty($comment) ? " title='" . Security::escapeAttr($comment) . "'" : "";
            $out .= "<div class='td colNamesWrap' data-col='" . Security::escapeAttr($colName) . "'>";
            $out .= "<div class='colnames comyli-sortable'$titleAttr style='cursor:pointer; user-select:none;' data-sort-col='" . Security::escapeAttr($colName) . "' data-sort-dir='" . Security::escapeAttr($nextDir) . "'>";
            $out .= "<span>" . Security::escapeHtml($colName) . $arrow . "</span>";
            if (!empty($comment)) {
                $out .= "<span class='comyli-col-info' title='" . Security::escapeAttr($comment) . "'>&#9432;</span>";
            }
            $out .= "</div>";
            $out .= "</div>";
        }
        $out .= "</div>";

        // 2. Insert Row (Top)
        if ($insertMode && ($this->config->getArray('gui')['insert_top'] ?? false)) {
            $out .= $this->renderInsertRow($fields, $table);
        }

        // 3. Data Rows
        foreach ($rows as $row) {
            $out .= $this->renderDataRow($fields, $row, $editMode, $table);
        }

        // 4. Insert Row (Bottom)
        if ($insertMode && ($this->config->getArray('gui')['insert_bottom'] ?? true)) {
            $out .= $this->renderInsertRow($fields, $table);
        }

        $out .= "</div>";
        return $out;
    }

    public function renderDataRow(array $fields, array $row, bool $editMode, string $activeTable = ''): string {
        $out = "";

        // 1. Gather all hidden meta fields for this row (Primary Keys + lastChanged)
        $hiddenInputs = "";
        foreach ($fields as $i => $field) {
            $val = $row[$i] ?? '';
            $isPrimary = !empty($field['flag']['primary']);

            if ($isPrimary) {
                $hiddenInputs .= "<input type='hidden' name='prim" . Security::escapeAttr($field['name']) . "' value='" . Security::escapeAttr((string)$val) . "'>";
                if (!$editMode || ($editMode && !$this->config->get('primaryEdit'))) {
                    $hiddenInputs .= "<input type='hidden' name='" . Security::escapeAttr($field['name']) . "' value='" . Security::escapeAttr((string)$val) . "'>";
                }
            }
            if (in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung'], true)) {
                $hiddenInputs .= "<input type='hidden' name='" . Security::escapeAttr($field['name']) . "' value='" . Security::escapeAttr((string)$val) . "'>";
            }
        }

        // 2. Render Row Wrapper
        if ($editMode) {
            $csrf = Security::escapeAttr(Security::generateCsrfToken());
            $out .= "<form class='tr formEdit' method='POST' enctype='multipart/form-data'>"
                . "<div class='td' data-col='_actions' style='white-space:nowrap;'>"
                . $hiddenInputs
                . "<input type='checkbox' class='comyli-bulk-check' style='margin-right:8px;'>"
                . "<input type='hidden' name='csrf_token' value='{$csrf}'>"
                . "<button class='btnSave' type='submit' name='TA_btnSubmit' value='[S]'>&#10004;</button> "
                . "<button class='btnDel' type='submit' name='TA_btnSubmit' value='[X]'>&#10008;</button>"
                . "</div>";
        } else {
            $out .= "<div class='tr formView'>"
                . "<div class='td' data-col='_actions'>" . $hiddenInputs . "</div>";
        }

        // 3. Render Columns
        foreach ($fields as $i => $field) {
            $visTbl = $activeTable !== '' ? $activeTable : (string)($field['table'] ?? '');
            if (!$this->isColVisible($visTbl, $field['name'])) continue;

            $val = $row[$i] ?? '';
            $readonly = !empty($this->config->getArray('readonly')[$field['name']])
                || !empty($field['flag']['onUpdate'])
                || in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung', 'lastChangedUser'], true);
            $valueH = isset($this->config->getArray('valueH')[$field['name']]);
            $isPrimary = !empty($field['flag']['primary']);
            $isAuto = !empty($field['flag']['autoincr']);

            $cellHtml = '';
            if ($editMode && !$readonly && !$valueH && ($this->config->get('primaryEdit') || (!$isPrimary && !$isAuto))) {
                $cellHtml = $this->renderField($field, $val, null, $row);
            } elseif ($editMode && $valueH) {
                $forcedVal = $this->config->getArray('valueH')[$field['name']];
                $cellHtml = "<div class='td'><input type='hidden' name='" . Security::escapeAttr($field['name']) . "' value='" . Security::escapeAttr((string)$forcedVal) . "'>" . Security::escapeHtml((string)$val) . "</div>";
            } else {
                $fkMode = $this->fkModes[$field['name']] ?? '';
                $fkListKey = $this->fkListKeys[$field['name']] ?? '';
                if ($fkMode !== '' && $fkListKey !== '' && (string)$val !== '') {
                    $this->resolveForeignKeyOptions($fkListKey);
                    $fkLabel = $this->fkLabelMap[$fkListKey][(string)$val] ?? '';
                    if ($fkMode === 'select' || $fkMode === 'select2') {
                        $display = $fkLabel !== '' ? $fkLabel : (string)$val;
                        $cellHtml = "<div class='td'>" . Security::escapeHtml($display) . "</div>";
                    } else {
                        $infoHtml = ($fkLabel !== '' && $fkLabel !== (string)$val) ? " <span class='selectInfo'>(" . Security::escapeHtml($fkLabel) . ")</span>" : '';
                        $cellHtml = "<div class='td'>" . Security::escapeHtml((string)$val) . $infoHtml . "</div>";
                    }
                } elseif ($this->isFileLinkValue((string)$val)) {
                    $cellHtml = "<div class='td'>" . $this->fsFileLink((string)$val) . "</div>";
                } else {
                    $cellHtml = "<div class='td'>" . Security::escapeHtml((string)$val) . "</div>";
                }
            }

            if (function_exists('apply_filters')) {
                $tbl = $activeTable !== '' ? $activeTable : ($field['table'] ?? '');
                $cellHtml = apply_filters('comyli_render_cell', $cellHtml, $field['name'], $val, $row, $tbl);
                $cellHtml = apply_filters("comyli_render_column_{$field['name']}", $cellHtml, $val, $row, $tbl);
            }
            if ($cb = $this->config->get('render_cell_callback')) {
                if (is_callable($cb)) {
                    $cellHtml = $cb($cellHtml, $field['name'], $val, $row, $activeTable !== '' ? $activeTable : ($field['table'] ?? ''));
                }
            }

            if (!preg_match('/^\s*<div\b[^>]*\btd\b/i', $cellHtml)) {
                $cellHtml = "<div class='td'>" . $cellHtml . "</div>";
            }
            if (!preg_match('/^\s*<div\b[^>]*\bdata-col=/i', $cellHtml)) {
                $cellHtml = (string)preg_replace('/^(\s*<div\b[^>]*\bclass=[\'"][^\'"]*\btd\b[^\'"]*[\'"])/i', '$1 data-col="' . Security::escapeAttr($field['name']) . '"', $cellHtml);
            }

            $out .= $cellHtml;
        }

        if ($editMode) {
            $out .= "</form>";
        } else {
            $out .= "</div>";
        }

        return $out;
    }

    private function renderInsertRow(array $fields, string $activeTable = ''): string {
        $out = "<form class='tr formAdd' method='POST' enctype='multipart/form-data'>";
        $out .= "<div class='td' data-col='_actions'>";
        $out .= "<input type='hidden' name='csrf_token' value='" . Security::escapeAttr(Security::generateCsrfToken()) . "'>";
        $out .= "<button class='btnAdd' type='submit' name='TA_btnSubmit' value='[Hinzuf]'>&#10009;</button></div>";

        foreach ($fields as $field) {
            $visTbl = $activeTable !== '' ? $activeTable : (string)($field['table'] ?? '');
            if (!$this->isColVisible($visTbl, $field['name'])) continue;

            $readonly = !empty($this->config->getArray('readonly')[$field['name']])
                || !empty($field['flag']['onUpdate'])
                || in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung', 'lastChangedUser'], true);
            $valueH = isset($this->config->getArray('valueH')[$field['name']]);
            $isAuto = !empty($field['flag']['autoincr']);

            if ((!$isAuto || $this->config->get('primaryEdit')) && !$readonly && !$valueH) {
                $default = $this->config->getArray('value')[$field['name']] ?? '';
                $cellHtml = $this->renderField($field, (string)$default);
            } elseif ($valueH) {
                $forcedVal = $this->config->getArray('valueH')[$field['name']];
                $cellHtml = "<div class='td'><input type='hidden' name='" . Security::escapeAttr($field['name']) . "' value='" . Security::escapeAttr((string)$forcedVal) . "'>" . Security::escapeHtml((string)$forcedVal) . "</div>";
            } else {
                $cellHtml = "<div class='td'></div>";
            }
            if (!preg_match('/^\s*<div\b[^>]*\bdata-col=/i', $cellHtml)) {
                $cellHtml = (string)preg_replace('/^(\s*<div\b[^>]*\bclass=[\'"][^\'"]*\btd\b[^\'"]*[\'"])/i', '$1 data-col="' . Security::escapeAttr($field['name']) . '"', $cellHtml);
            }
            $out .= $cellHtml;
        }
        $out .= "</form>";
        return $out;
    }

    public function isColVisible(string $table, string $colname): bool {
        $limits = $this->config->getArray('limit_cols');
        if (!isset($limits[$table]) || !is_array($limits[$table])) return true;

        if (isset($limits[$table][$colname]) && $limits[$table][$colname] === true) {
            return true;
        }

        return in_array($colname, $limits[$table], true);
    }
}

// -----------------------------------------------------------------------------
// 6. ACTION HANDLER (Insert, Update, Delete)
// -----------------------------------------------------------------------------

class ActionHandler {
    private Database $db;
    private ConfigHandler $config;

    public function __construct(Database $db, ConfigHandler $config) {
        $this->db = $db;
        $this->config = $config;
    }

    public function handlePost(array $fields, string $table, array $postData, array $filesData): int|bool {
        if (empty($this->config->get('edit'))) {
            $this->db->customError = 'Bearbeitung ist für diese Tabelle nicht erlaubt.';
            return false;
        }

        if (!Security::verifyCsrfToken($postData['csrf_token'] ?? '')) {
            $this->db->customError = 'Sicherheitsprüfung (CSRF-Token) fehlgeschlagen. Bitte Seite neu laden.';
            return false;
        }

        $btnSubmit = $postData['TA_btnSubmit'] ?? '';
        if (!$btnSubmit) return false;
        if ($btnSubmit === '[Hinzuf]' && empty($this->config->get('insert'))) {
            $this->db->customError = 'Das Hinzufügen neuer Einträge ist für diese Tabelle nicht erlaubt.';
            return false;
        }

        $visChecker = new HtmlRenderer($this->config, $this->db);
        $valueHMap = $this->config->getArray('valueH');
        $valuePMap = $this->config->getArray('valueP');
        $valueMap = $this->config->getArray('value');
        $readonlyMap = $this->config->getArray('readonly');
        $postOverrideMap = $this->config->getArray('postOverride');
        $postOverrideRawMap = $this->config->getArray('postOverrideRaw');
        $primaryEdit = !empty($this->config->get('primaryEdit'));

        $insertCols = [];
        $insertPlaceholders = [];
        $updateSets = [];
        $params = [];

        $primaryKeys = [];
        $primaryParams = [];

        foreach ($fields as $field) {
            $name = $field['name'];
            $isPrimary = $field['flag']['primary'] ?? false;
            if ($isPrimary && isset($postData['prim' . $name])) {
                $primaryKeys[] = "`$name` = ?";
                $primaryParams[] = $postData['prim' . $name];
            }
        }

        $forced = FilterHandler::buildForcedWhere($this->config, $fields);

        // Optimistic locking check for updates
        if ($btnSubmit === '[S]') {
            $lastChangedCol = null;
            $oldLastChanged = null;
            foreach ($fields as $field) {
                if (in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung'], true)) {
                    $lastChangedCol = $field['name'];
                    $oldLastChanged = $postData[$field['name']] ?? null;
                    break;
                }
            }
            if ($lastChangedCol && $oldLastChanged && !empty($primaryKeys)) {
                $lockClauses = array_merge($primaryKeys, $forced['clauses']);
                $lockParams = array_merge($primaryParams, $forced['params']);
                $checkSql = "SELECT `$lastChangedCol` FROM `$table` WHERE " . implode(' AND ', $lockClauses);
                $res = $this->db->executePrepared($checkSql, $lockParams);
                if ($res && $res->num_rows > 0) {
                    $row = $res->fetch_assoc();
                    $dbLastChanged = $row[$lastChangedCol];
                    // Strip decimals from timestamps if they exist (MySQL 5.6+ can have them, PHP often lacks them)
                    $dbLastChanged = preg_replace('/\.\d+$/', '', (string)$dbLastChanged);
                    $oldLastChanged = preg_replace('/\.\d+$/', '', (string)$oldLastChanged);

                    if ($dbLastChanged !== $oldLastChanged) {
                        $this->db->customError = "Der Datensatz wurde inzwischen von jemand anderem geändert. (DB: " . ($dbLastChanged ?: 'NULL') . ", Form: " . ($oldLastChanged ?: 'NULL') . "). Bitte Seite neu laden (Ihre Änderungen gehen andernfalls verloren).";
                        return false;
                    }
                }
            }
        }

        // Evaluate dynamic token overrides (e.g. {sql_pad4:... WHERE col='{column:Col}'}) at POST time for inserts
        $resolvedDynamicOverrides = [];
        if ($btnSubmit === '[Hinzuf]' && !empty($postOverrideRawMap)) {
            $evalCols = $postData;
            foreach ($valueMap as $vk => $vv) {
                if (!isset($evalCols[$vk]) || $evalCols[$vk] === '') {
                    $evalCols[$vk] = $vv;
                }
            }
            foreach ($valuePMap as $vk => $vv) {
                if (!isset($evalCols[$vk]) || $evalCols[$vk] === '') {
                    $evalCols[$vk] = $vv;
                }
            }
            foreach ($valueHMap as $hk => $hv) {
                $evalCols[$hk] = $hv;
            }
            foreach ($postOverrideRawMap as $ok => $rawTpl) {
                if (class_exists('\\ha\\CoMyLi\\ConfigResolver')) {
                    $resolvedVal = \ha\CoMyLi\ConfigResolver::resolveTokens(
                        $rawTpl,
                        ['stdTbl' => $table, 'columns' => $evalCols],
                        $this->db->getMysqli()
                    );
                } else {
                    $resolvedVal = $postOverrideMap[$ok] ?? $rawTpl;
                }
                $resolvedDynamicOverrides[$ok] = $resolvedVal;
                $evalCols[$ok] = $resolvedVal;
            }
        }

        foreach ($fields as $field) {
            $name = $field['name'];

            // Auto-update tracking fields on save
            if (in_array($name, ['lstChanged', 'lastChanged', 'letzte_aenderung'], true)) {
                $insertCols[] = "`$name`";
                $insertPlaceholders[] = "CURRENT_TIMESTAMP";
                $updateSets[] = "`$name` = CURRENT_TIMESTAMP";
                continue;
            }
            if ($name === 'lastChangedUser') {
                $user = isset($valueHMap['lastChangedUser']) ? (string)$valueHMap['lastChangedUser'] : 'System';
                if (function_exists('wp_get_current_user') && \wp_get_current_user()->exists()) {
                    $user = \wp_get_current_user()->user_login;
                }
                $insertCols[] = "`$name`";
                $insertPlaceholders[] = "?";
                $updateSets[] = "`$name` = ?";
                $params[] = $user;
                continue;
            }

            $isVisible = $visChecker->isColVisible($table, $name);
            $isReadonly = !empty($readonlyMap[$name]) || !empty($field['flag']['onUpdate']);
            $isPrimary = !empty($field['flag']['primary']);
            $isAuto = !empty($field['flag']['autoincr']);

            $hasValueH = array_key_exists($name, $valueHMap);
            $hasDynOverride = ($btnSubmit === '[Hinzuf]') && array_key_exists($name, $resolvedDynamicOverrides);
            $hasStaticOverride = ($btnSubmit === '[Hinzuf]') && array_key_exists($name, $postOverrideMap);
            $hasInsertDefault = ($btnSubmit === '[Hinzuf]') && array_key_exists($name, $valuePMap);

            if (!empty($field['flag']['onUpdate']) && !$hasValueH && !$hasDynOverride && !$hasStaticOverride) {
                continue;
            }

            $val = null;
            if ($btnSubmit === '[Hinzuf]') {
                if ($hasDynOverride) {
                    $val = $resolvedDynamicOverrides[$name];
                } elseif ($hasStaticOverride) {
                    $val = $postOverrideMap[$name];
                } elseif ($hasValueH) {
                    $val = $valueHMap[$name];
                } elseif ($hasInsertDefault && (!isset($postData[$name]) || $postData[$name] === '' || $isReadonly || !$isVisible)) {
                    $val = $valuePMap[$name];
                    if ($val === '{now}') {
                        $val = function_exists('current_time') ? current_time('mysql') : date('Y-m-d H:i:s');
                    }
                } elseif (isset($postData[$name]) && $isVisible && !$isReadonly && (!$isAuto || $primaryEdit)) {
                    $val = $postData[$name];
                } else {
                    continue;
                }
            } elseif ($btnSubmit === '[S]') {
                if ($isPrimary && !$primaryEdit) {
                    continue;
                }
                if ($hasValueH) {
                    $val = $valueHMap[$name];
                } elseif (isset($postData[$name]) && $isVisible && !$isReadonly && (!$isAuto || $primaryEdit)) {
                    $val = $postData[$name];
                } else {
                    continue;
                }
            } else {
                continue;
            }

            $colType = (int)($field['type'] ?? 0);
            $decSep = (string)($this->config->getArray('format')['decimalSeparator'] ?? '.');
            if ($decSep !== '' && $decSep !== '.' && is_string($val) && $val !== '' && in_array($colType, [4, 5, 246], true)) {
                $val = str_replace($decSep, '.', $val);
            }
            if ($val === '' && ($field['flag']['notNull'] ?? 0) != 0 && in_array($colType, [1, 2, 3, 4, 5, 8, 9, 16, 246], true)) {
                $val = '0';
            }

            if (($field['type'] ?? 0) == 245) {
                if ($val === '' || $val === null) {
                    if (($field['flag']['notNull'] ?? 0) != 0) {
                        $val = '[]';
                    }
                } else {
                    json_decode((string)$val, true);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $encoded = function_exists('wp_json_encode')
                            ? wp_json_encode([(string)$val], JSON_UNESCAPED_UNICODE)
                            : json_encode([(string)$val], JSON_UNESCAPED_UNICODE);
                        $val = ($encoded !== false) ? $encoded : '[]';
                    }
                }
            }

            if ($val === '' || $val === null) {
                if (($field['flag']['notNull'] ?? 0) == 0) {
                    $insertCols[] = "`$name`";
                    $insertPlaceholders[] = "NULL";
                    $updateSets[] = "`$name` = NULL";
                } else {
                    $insertCols[] = "`$name`";
                    $insertPlaceholders[] = "?";
                    $updateSets[] = "`$name` = ?";
                    $params[] = '';
                }
            } else {
                $insertCols[] = "`$name`";
                $insertPlaceholders[] = "?";
                $updateSets[] = "`$name` = ?";
                $params[] = (string)$val;
            }
        }

        if ($btnSubmit === '[Hinzuf]') {
            $sql = "INSERT INTO `$table` (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertPlaceholders) . ")";
            return $this->db->executePrepared($sql, $params);
        }

        if ($btnSubmit === '[S]') {
            if (empty($primaryKeys)) {
                $dbg = [];
                foreach ($fields as $f) {
                    $dbg[] = $f['name'] . "(PK:" . ($f['flag']['primary'] ? '1' : '0') . ", POST:" . (isset($postData['prim' . $f['name']]) ? '1' : '0') . ")";
                }
                $this->db->customError = "Die Tabelle hat keinen erkannten Prim&auml;rschl&uuml;ssel (" . implode(', ', $dbg) . "). Speichern nicht m&ouml;glich.";
                return false;
            }
            if (empty($updateSets)) {
                return 0; // Nothing to update
            }
            $whereClauses = array_merge($primaryKeys, $forced['clauses']);
            $sql = "UPDATE `$table` SET " . implode(', ', $updateSets) . " WHERE " . implode(' AND ', $whereClauses);
            $fullParams = array_merge($params, $primaryParams, $forced['params']);
            return $this->db->executePrepared($sql, $fullParams);
        }

        if ($btnSubmit === '[X]') {
            if (empty($primaryKeys)) return false;
            $whereClauses = array_merge($primaryKeys, $forced['clauses']);
            $sql = "DELETE FROM `$table` WHERE " . implode(' AND ', $whereClauses);
            $fullParams = array_merge($primaryParams, $forced['params']);
            return $this->db->executePrepared($sql, $fullParams);
        }

        return false;
    }
}

// -----------------------------------------------------------------------------
// 7. APP CORE
// -----------------------------------------------------------------------------

/**
 * Main Application class for CoMyLi Standalone.
 * Coordinates routing, database interaction, action handling, and HTML rendering.
 */
class App {
    private Database $db;
    private ConfigHandler $config;
    private ActionHandler $actionHandler;

    public function __construct(array $config) {
        $this->config = new ConfigHandler($config);
        Security::setConfig($this->config);

        $noInterfaceKey = Security::base64urlEncode('noInterface');
        if (Security::getScalarParam($_GET, $noInterfaceKey) == 1) {
            $this->config->set('noInterface', 1);
        }

        if ($this->config->get('mysqli')) {
            $this->db = new Database($this->config->get('mysqli'));
        } else {
            die('CoMyLi: No mysqli connection provided.');
        }
        $this->actionHandler = new ActionHandler($this->db, $this->config);
    }

    public function run(): void {
        $table = $this->getRequestedTable();
        $qryName = $this->getRequestedQuery();
        $isQuery = !empty($qryName);

        if (empty($table) && !$isQuery) {
            $table = (string)preg_replace('/[^a-zA-Z0-9_]/', '', (string)$this->config->get('stdTbl', ''));
        }

        if ($isQuery) {
            $this->config->set('edit', false);
            $this->config->set('insert', false);
        } elseif (empty($this->config->get('edit'))) {
            $this->config->set('insert', false);
        }

        // Fast-path Heartbeat check (scoped to active filters & forced WHERE, tracks updates + deletions)
        if (isset($_GET['action']) && $_GET['action'] === 'heartbeat' && empty($this->config->get('noInterface'))) {
            if (ob_get_level()) ob_clean();
            if (!headers_sent() && !$this->config->get('is_wp')) {
                header('Content-Type: text/plain; charset=utf-8');
            }
            if (!$isQuery && !empty($table)) {
                $resMeta = $this->db->query("SELECT * FROM `$table` LIMIT 0");
                $lcCol = null;
                $metaFields = [];
                if ($resMeta) {
                    foreach ($resMeta->fetch_fields() as $val) {
                        $metaFields[] = [
                            'name' => $val->name,
                            'type' => $val->type,
                            'flag' => [
                                'binary' => (($val->flags & 128) !== 0),
                            ],
                        ];
                        if ($lcCol === null && in_array($val->name, ['lastChanged', 'lstChanged', 'letzte_aenderung'], true)) {
                            $lcCol = $val->name;
                        }
                    }
                }
                if ($lcCol) {
                    $filterHandler = new FilterHandler($this->config);
                    $filterData = $filterHandler->getWhereClause($metaFields);
                    $hbSql = "SELECT MAX(`$lcCol`), COUNT(*) FROM `$table`" . $filterData['sql'];
                    $resMax = $this->db->executePrepared($hbSql, $filterData['params']);
                    if ($resMax && $resMax->num_rows > 0) {
                        $hbRow = $resMax->fetch_row();
                        $maxTs = preg_replace('/\.\d+$/', '', (string)($hbRow[0] ?? ''));
                        $cnt = (int)($hbRow[1] ?? 0);
                        echo Security::escapeHtml($maxTs . '|' . $cnt);
                    }
                }
            }
            if ($this->config->get('is_wp')) {
                return;
            }
            exit;
        }

        // Handle POST Actions
        $reqMethod = strtoupper(Security::getScalarParam($_SERVER, 'REQUEST_METHOD'));
        if ($reqMethod === 'POST' && !empty($table) && !$isQuery && $this->config->get('edit')) {
            $res = $this->db->query("SELECT * FROM `$table` LIMIT 0");
            $fields = [];
            if ($res) {
                foreach ($res->fetch_fields() as $val) {
                    $fields[] = FieldHandler::getFieldInfo($val, $this->db);
                }
            }
            $postData = Security::unslash($_POST);
            $success = $this->actionHandler->handlePost($fields, $table, $postData, $_FILES);

            if ($this->config->get('noInterface')) {
                if (ob_get_level()) ob_clean();

                if ($success !== false) {
                    http_response_code(200);
                    $newTs = '';
                    $lcCol = null;
                    $pkWheres = [];
                    $pkVals = [];
                    $primaryEdit = !empty($this->config->get('primaryEdit'));
                    foreach ($fields as $field) {
                        if (in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung'], true)) {
                            $lcCol = $field['name'];
                        }
                        if (!empty($field['flag']['primary'])) {
                            $pkName = $field['name'];
                            if ($primaryEdit && isset($postData[$pkName]) && $postData[$pkName] !== '') {
                                $pkWheres[] = "`$pkName` = ?";
                                $pkVals[] = $postData[$pkName];
                            } elseif (isset($postData['prim' . $pkName])) {
                                $pkWheres[] = "`$pkName` = ?";
                                $pkVals[] = $postData['prim' . $pkName];
                            }
                        }
                    }
                    if ($lcCol && !empty($pkWheres)) {
                        $resTs = $this->db->executePrepared("SELECT `$lcCol` FROM `$table` WHERE " . implode(' AND ', $pkWheres), $pkVals);
                        if ($resTs && $resTs->num_rows > 0) {
                            $newTs = $resTs->fetch_row()[0];
                            $newTs = preg_replace('/\.\d+$/', '', (string)$newTs);
                        }
                    }

                    if (is_int($success)) {
                        if ($success > 0) {
                            echo "Daten gespeichert! ($success Zeile(n))";
                        } else {
                            echo "Unverändert. (0 Zeilen aktualisiert)";
                        }
                    } else {
                        echo "Daten gespeichert!";
                    }
                    if ($newTs) {
                        echo "|TS|" . $newTs;
                    }
                    if ($this->config->get('is_wp')) return;
                    exit;
                } else {
                    http_response_code(400);
                    $err = $this->db->customError ?: $this->db->getMysqli()->error;
                    echo "Fehler beim Speichern! " . Security::escapeHtml($err);
                    if ($this->config->get('is_wp')) return;
                    exit;
                }
            }
        }

        // Fallback for noInterface requests that did not trigger a POST action
        if ($this->config->get('noInterface')) {
            if (ob_get_level()) ob_clean();

            http_response_code(400);
            echo "Fehler: Keine gültige Aktion für AJAX-Anfrage gefunden.";
            if ($this->config->get('is_wp')) return;
            exit;
        }

        // Handle Routing
        $isCsv = Security::getScalarParam($_GET, Security::base64urlEncode('csv')) === '1';
        $isImg = Security::getScalarParam($_GET, Security::base64urlEncode('img')) === '1';

        if ($isCsv && $this->config->get('csvExport')) {
            $this->renderCsv($table);
        } elseif ($isImg && !empty($_GET[Security::base64urlEncode('src')])) {
            $this->renderBlob();
        } else {
            $this->renderUi($table);
        }
    }

    private function renderCsv(string $table): void {
        while (ob_get_level()) {
            ob_end_clean();
        }

        $qryName = $this->getRequestedQuery();
        $isQuery = !empty($qryName);
        if ($isQuery) {
            $sqlRaw = FieldHandler::resolveSQL($qryName, $this->config);
            if (empty($sqlRaw)) {
                http_response_code(404);
                echo 'Abfrage nicht gefunden.';
                exit;
            }
            $fromClause = "FROM ($sqlRaw\n) AS subq";
        } else {
            if (empty($table)) {
                http_response_code(404);
                echo 'Keine Tabelle ausgewählt.';
                exit;
            }
            $fromClause = "FROM `$table`";
        }

        $fields = [];
        $metaRes = $this->db->query("SELECT * $fromClause LIMIT 0");
        if (!$metaRes) {
            http_response_code(500);
            echo 'Fehler beim Laden der CSV-Daten: ' . Security::escapeHtml($this->db->getError());
            exit;
        }
        foreach ($metaRes->fetch_fields() as $val) {
            $fields[] = FieldHandler::getFieldInfo($val, $this->db);
        }

        $htmlRenderer = new HtmlRenderer($this->config, $this->db);
        $visibleColNames = [];
        foreach ($fields as $f) {
            if ($htmlRenderer->isColVisible($table, $f['name'])) {
                $visibleColNames[] = $f['name'];
            }
        }

        $nameParts = [];
        if (!empty($table)) {
            $nameParts[] = preg_replace('/[^a-zA-Z0-9_-]/', '_', $table);
        }
        if ($isQuery) {
            $qLabel = $qryName;
            if (strpos($qryName, 'cpt_') === 0 && function_exists('get_post')) {
                $cptId = (int)substr($qryName, 4);
                $cptPost = get_post($cptId);
                if ($cptPost) {
                    $qLabel = $cptPost->post_name ?: $cptPost->post_title;
                }
            }
            $cleanQ = preg_replace('/[^a-zA-Z0-9_-]/', '_', $qLabel);
            $nameParts[] = 'abfrage_' . $cleanQ;
        }

        $baseName = !empty($nameParts) ? implode('_', $nameParts) : 'export';
        $baseName = preg_replace('/_+/', '_', trim($baseName, '_'));
        $timestamp = function_exists('wp_date') ? wp_date('Y-m-d_H-i-s') : gmdate('Y-m-d_H-i-s');
        $filename = $baseName . '_' . $timestamp . '.csv';

        $filterHandler = new FilterHandler($this->config);
        $filterData = $filterHandler->getWhereClause($fields);

        // Sorting
        $orderKey = Security::base64urlEncode('order');
        $dirKey = Security::base64urlEncode('d');
        $orderBy = Security::getScalarParam($_GET, $orderKey);
        $dir = strtoupper(Security::getScalarParam($_GET, $dirKey));

        $orderSql = '';
        if (!empty($orderBy) && in_array($dir, ['ASC', 'DESC'], true)) {
            $valid = false;
            foreach ($fields as $f) {
                if ($f['name'] === $orderBy) {
                    $valid = true;
                    break;
                }
            }
            if ($valid) {
                $orderSql = " ORDER BY `$orderBy` $dir";
            }
        }

        $selectCols = '*';
        if (!empty($visibleColNames) && (!$isQuery || count($visibleColNames) < count($fields))) {
            $selectCols = implode(', ', array_map(static fn($c) => "`$c`", $visibleColNames));
        } elseif (!empty($fields) && empty($visibleColNames)) {
            $visibleColNames = [];
        }

        $res = null;
        if (!empty($visibleColNames)) {
            $sql = "SELECT $selectCols $fromClause" . $filterData['sql'] . $orderSql;
            $res = $this->db->executePrepared($sql, $filterData['params']);
        }

        header('Content-Description: File Transfer');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        // Unified UTF-8 BOM + semicolon delimiter for Microsoft Excel (matching QueryScheduler)
        echo "\xEF\xBB\xBF";

        $fp = fopen('php://output', 'w');
        if ($fp !== false) {
            if (!empty($visibleColNames)) {
                fputcsv($fp, $visibleColNames, ';', '"', '\\');
            }
            if ($res && !empty($visibleColNames)) {
                while ($row = $res->fetch_assoc()) {
                    $line = [];
                    foreach ($visibleColNames as $colName) {
                        $line[] = $row[$colName] ?? '';
                    }
                    fputcsv($fp, $line, ';', '"', '\\');
                }
            }
            fclose($fp);
        }
        exit;
    }

    private function renderBlob(): void {
        // Implementation for Blob image serving
        exit;
    }

    /**
     * Normalizes configured whitelist tables from sequential or associative ConfigHandler arrays.
     *
     * @return string[]
     */
    private function getConfiguredTables(): array {
        $rawTables = $this->config->getArray('tables');
        $tables = [];
        foreach ($rawTables as $k => $v) {
            if ($v === true && is_string($k) && $k !== '') {
                $tables[] = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $k);
            } elseif (is_string($v) && $v !== '') {
                $tables[] = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $v);
            }
        }
        return array_values(array_unique(array_filter($tables)));
    }

    private function getRequestedTable(): string {
        $tables = $this->getConfiguredTables();
        $raw = Security::getScalarParam($_GET, Security::base64urlEncode('table'));
        if ($raw === '') {
            $raw = (string)($this->config->get('table', '') ?: $this->config->get('stdTbl', ''));
        }
        if ($raw === '') {
            return $tables[0] ?? '';
        }

        $rawClean = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $raw);
        $decoded = Security::base64urlDecode($raw);
        $decodedClean = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $decoded);

        // Strictly enforce configured table whitelist to prevent URL parameter tampering (e.g. ?table=wp_users)
        if (!empty($tables)) {
            if ($decodedClean !== '' && in_array($decodedClean, $tables, true)) {
                return $decodedClean;
            }
            if ($rawClean !== '' && in_array($rawClean, $tables, true)) {
                return $rawClean;
            }
            $fallback = (string)preg_replace('/[^a-zA-Z0-9_]/', '', (string)$this->config->get('stdTbl', ''));
            if ($fallback !== '' && in_array($fallback, $tables, true)) {
                return $fallback;
            }
            return $tables[0];
        }

        // No whitelist: only trust explicitly configured single table, never arbitrary URL param
        $cfgTbl = (string)($this->config->get('table', '') ?: $this->config->get('stdTbl', ''));
        return $cfgTbl !== '' ? (string)preg_replace('/[^a-zA-Z0-9_]/', '', $cfgTbl) : '';
    }

    private function getRequestedQuery(): string {
        $qryKey = Security::base64urlEncode('qry');
        if (isset($_GET[$qryKey])) {
            $raw = Security::getScalarParam($_GET, $qryKey);
            $decoded = Security::base64urlDecode($raw);
            if ($decoded !== '' && Security::base64urlEncode($decoded) === rtrim($raw, '=')) {
                return $decoded;
            }
            return $raw;
        }
        return (string)($this->config->get('query', '') ?: ($this->config->get('qry', '') ?: $this->config->get('stdQry', '')));
    }

    private function handleSyncState(string $table, array $fields, array $dbRows, int $totalRows, int $page, int $limit): void {
        if (ob_get_level()) ob_clean();

        if (!headers_sent() && !$this->config->get('is_wp')) {
            header('Content-Type: application/json; charset=utf-8');
        }

        $clientRowsJson = Security::getScalarParam($_POST, 'clientRows', '{}');
        $clientRows = json_decode($clientRowsJson, true) ?: [];

        $htmlRenderer = new HtmlRenderer($this->config, $this->db);
        $htmlRenderer->prepareForeignKeys($table);
        $editMode = (bool)$this->config->get('edit');

        $pkIndexes = [];
        $lcIndex = -1;
        foreach ($fields as $idx => $field) {
            if (!empty($field['flag']['primary'])) $pkIndexes[] = $idx;
            if ($lcIndex === -1 && in_array($field['name'], ['lastChanged', 'lstChanged', 'letzte_aenderung'], true)) $lcIndex = $idx;
        }

        if (empty($pkIndexes) || $lcIndex === -1) {
            echo json_encode(['error' => 'Missing PK or lastChanged']);
            if ($this->config->get('is_wp')) return;
            exit;
        }

        $upsert = [];
        $delete = [];
        $seenClientIds = [];

        foreach ($dbRows as $row) {
            $pkParts = [];
            foreach ($pkIndexes as $pIdx) {
                $pkParts[] = (string)($row[$pIdx] ?? '');
            }
            $id = implode('|', $pkParts);

            $dbLastChanged = (string)($row[$lcIndex] ?? '');
            $dbLastChanged = (string)preg_replace('/\.\d+$/', '', $dbLastChanged); // Normalize timestamp

            $seenClientIds[$id] = true;

            $needsUpdate = false;
            if (!array_key_exists($id, $clientRows)) {
                $needsUpdate = true; // New row
            } else {
                $clientLastChanged = (string)preg_replace('/\.\d+$/', '', (string)$clientRows[$id]);
                if ($dbLastChanged !== $clientLastChanged) {
                    $needsUpdate = true; // Updated row
                }
            }

            if ($needsUpdate) {
                $html = $htmlRenderer->renderDataRow($fields, $row, $editMode, $table);
                $upsert[] = ['id' => $id, 'html' => $html, 'ts' => $dbLastChanged];
            }
        }

        foreach ($clientRows as $clientId => $ts) {
            $clientIdStr = (string)$clientId;
            if (!isset($seenClientIds[$clientIdStr])) {
                $delete[] = $clientIdStr;
            }
        }

        echo json_encode([
            'upsert' => $upsert,
            'delete' => $delete
        ]);
        if ($this->config->get('is_wp')) return;
        exit;
    }

    private function renderUi(string $table): void {
        if ($this->config->get('noInterface')) return;

        $reqMethod = strtoupper(Security::getScalarParam($_SERVER, 'REQUEST_METHOD'));
        $isSyncState = (isset($_GET['action']) && $_GET['action'] === 'syncState' && $reqMethod === 'POST');

        if (!$isSyncState) {
            // Base scripts and styles (only for standalone mode; in WordPress they are enqueued via Assets.php)
            if (!$this->config->get('is_wp')) {
                if ($css = $this->config->getArray('path')['css'] ?? '') {
                    echo "<link rel='stylesheet' href='" . Security::escapeAttr($css) . "'>";
                }
                if ($customCss = $this->config->get('custom_css')) {
                    $cleanCss = (string)$customCss;
                    do {
                        $prevCss = $cleanCss;
                        $cleanCss = (string)preg_replace('/<\/?\s*style\b[^>]*>/i', '', $cleanCss);
                    } while ($cleanCss !== $prevCss);
                    $cleanCss = trim($cleanCss);
                    $strippedCss = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($cleanCss) : (string)preg_replace('/<[^>]*>/', '', $cleanCss);
                    echo "<style class='comyli-custom-css'>\n" . $strippedCss . "\n</style>";
                }
                if ($customJs = $this->config->get('custom_js')) {
                    $cleanJs = (string)$customJs;
                    do {
                        $prevJs = $cleanJs;
                        $cleanJs = (string)preg_replace('/<\/?\s*script\b[^>]*>/i', '', $cleanJs);
                    } while ($cleanJs !== $prevJs);
                    echo "<script class='comyli-custom-js'>\n" . trim($cleanJs) . "\n</script>";
                }
                if ($jquery = $this->config->getArray('path')['jquery'] ?? '') {
                    echo "<script src='" . Security::escapeAttr($jquery) . "'></script>";
                }
                if ($js = $this->config->getArray('path')['js'] ?? '') {
                    echo "<script src='" . Security::escapeAttr($js) . "?v=" . filemtime(__DIR__ . '/functions.js') . "'></script>";
                }
                if ($prismcss = $this->config->getArray('path')['prismcss'] ?? '') {
                    echo "<link rel='stylesheet' href='" . Security::escapeAttr($prismcss) . "'>";
                }
                if ($codejar = $this->config->getArray('path')['codejar'] ?? '') {
                    echo "<script src='" . Security::escapeAttr($codejar) . "'></script>";
                }
                if ($prismjs = $this->config->getArray('path')['prismjs'] ?? '') {
                    echo "<script src='" . Security::escapeAttr($prismjs) . "'></script>";
                }
                if ($prismsql = $this->config->getArray('path')['prismsql'] ?? '') {
                    echo "<script src='" . Security::escapeAttr($prismsql) . "'></script>";
                }
            }

            $configuredTables = $this->getConfiguredTables();
            $hasSidebar = !empty($this->config->get('listQueries')) || !empty($this->config->get('listTables'));
            $isClean = ($this->config->get('layout') === 'clean') && !$hasSidebar;
            $layoutClass = 'comyli comyli-layout';
            if ($isClean) {
                $layoutClass .= ' comyli-clean-layout comyli-embedded-grid';
            }

            $envAttr = '';
            if ($wpEnv = $this->config->get('wp_env')) {
                $envJson = function_exists('wp_json_encode') ? wp_json_encode($wpEnv) : json_encode($wpEnv);
                $envAttr = " data-comyli-env='" . Security::escapeAttr((string)$envJson) . "'";
            }
            echo "<div class='$layoutClass'$envAttr>";

            if ($hasSidebar) {
                echo "<div class='comyli-sidebar'>";

                if ($this->config->get('listTables') && !empty($configuredTables)) {
                    echo "<div class='comyli-sidebar-section'>";
                    echo "<h4 class='comyli-sidebar-title'>Tabellen</h4>";
                    echo "<div class='comyli-nav-list'>";
                    $activeTbl = $this->getRequestedTable();
                    foreach ($configuredTables as $t) {
                        if (!empty($t)) {
                            $url = function_exists('add_query_arg')
                                ? esc_url(add_query_arg([Security::base64urlEncode('table') => Security::base64urlEncode($t), Security::base64urlEncode('qry') => false]))
                                : "?" . Security::base64urlEncode('table') . "=" . Security::base64urlEncode($t);
                            $active = ($activeTbl === $t) ? 'active' : '';
                            echo "<a href='$url' class='comyli-nav-link $active'>" . Security::escapeHtml($t) . "</a>";
                        }
                    }
                    echo "</div></div>";
                }

                if (!empty($this->config->get('listQueries'))) {
                    $cptQueries = [];
                    $tableId = (int)($this->config->get('comyli_id') ?: ($this->config->get('id') ?: 0));
                    if (class_exists('\\ha\\CoMyLi\\QueryManager')) {
                        $postStatus = (function_exists('current_user_can') && current_user_can('edit_posts')) ? ['publish', 'draft'] : 'publish';

                        $args = [
                            'post_type'      => \ha\CoMyLi\QueryManager::POST_TYPE,
                            'posts_per_page' => -1,
                            'post_status'    => $postStatus,
                            'orderby'        => 'title',
                            'order'          => 'ASC',
                        ];

                        if ($tableId > 0) {
                            $useWpDb = !empty($this->config->get('use_wp_db')) || empty($this->config->get('dbserver'));
                            if ($useWpDb) {
                                $args['meta_query'] = [
                                    'relation' => 'OR',
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'value'   => $tableId,
                                        'compare' => '=',
                                    ],
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'value'   => 0,
                                        'compare' => '=',
                                    ],
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'value'   => '',
                                        'compare' => '=',
                                    ],
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'compare' => 'NOT EXISTS',
                                    ],
                                ];
                            } else {
                                $args['meta_query'] = [
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'value'   => $tableId,
                                        'compare' => '=',
                                    ],
                                ];
                            }
                            $cptQueries = get_posts($args);

                            // If no queries specifically tied to this external table, fallback to any unassigned queries
                            if (empty($cptQueries) && !$useWpDb) {
                                $fallbackArgs = $args;
                                $fallbackArgs['meta_query'] = [
                                    'relation' => 'OR',
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'value'   => 0,
                                        'compare' => '=',
                                    ],
                                    [
                                        'key'     => \ha\CoMyLi\QueryManager::META_TABLE_ID,
                                        'compare' => 'NOT EXISTS',
                                    ],
                                ];
                                $cptQueries = get_posts($fallbackArgs);
                            }
                        } else {
                            $cptQueries = get_posts($args);
                        }
                    }

                    if (!empty($cptQueries)) {
                        $activeQry = $this->getRequestedQuery();
                        $sidebarItemsHtml = '';

                        foreach ($cptQueries as $cq) {
                            $slug = $cq->post_name ?: sanitize_title($cq->post_title);
                            if (class_exists('\\ha\\CoMyLi\\Permissions') && !\ha\CoMyLi\Permissions::can_view_query($slug, $tableId ?: null)) {
                                continue;
                            }
                            $url = function_exists('add_query_arg')
                                ? esc_url(add_query_arg([Security::base64urlEncode('qry') => Security::base64urlEncode($slug), Security::base64urlEncode('table') => false]))
                                : "?" . Security::base64urlEncode('qry') . "=" . Security::base64urlEncode($slug);
                            $active = ($activeQry === $slug || $activeQry === $cq->post_name || $activeQry === sanitize_title($cq->post_title)) ? 'active' : '';
                            $sidebarItemsHtml .= "<div class='comyli-nav-item $active'>";
                            $sidebarItemsHtml .= "<a href='$url' class='comyli-nav-link'>⚡ " . Security::escapeHtml($cq->post_title) . "</a>";
                            $sidebarItemsHtml .= "</div>";
                        }

                        if ($sidebarItemsHtml !== '') {
                            echo "<div class='comyli-sidebar-section'>";
                            echo "<h4 class='comyli-sidebar-title'>Abfragen</h4>";
                            echo "<div class='comyli-nav-list'>" . $sidebarItemsHtml . "</div></div>";
                        }
                    }
                }
                echo "</div>"; // End sidebar
            }

            echo "<div class='comyli-main'>";
        }

        $qryName = $this->getRequestedQuery();
        $isQuery = !empty($qryName);
        if ($isQuery) {
            $sqlRaw = FieldHandler::resolveSQL($qryName, $this->config);
            if (empty($sqlRaw)) {
                if (!$isSyncState) {
                    echo "<p>Abfrage <strong>" . Security::escapeHtml($qryName) . "</strong> nicht gefunden.</p></div></div>";
                }
                return;
            }
            $fromClause = "FROM ($sqlRaw\n) AS subq";
        } else {
            $fromClause = "FROM `$table`";
            if (empty($table)) {
                if (!$isSyncState) {
                    echo "<p>Keine Tabelle ausgew&auml;hlt.</p></div></div>";
                }
                return;
            }
        }

        // Fetch schema for filters and table
        $res = $this->db->query("SELECT * $fromClause LIMIT 0");
        $fields = [];
        if ($res) {
            foreach ($res->fetch_fields() as $val) {
                $fields[] = FieldHandler::getFieldInfo($val, $this->db);
            }
        }

        // Apply filters
        $filterHandler = new FilterHandler($this->config);
        $filterData = $filterHandler->getWhereClause($fields);

        // Pagination logic (clamp page against totalRows BEFORE executing paginated query)
        $pageKey = Security::base64urlEncode('page');
        $limitKey = Security::base64urlEncode('limit');
        $page = (int)Security::getScalarParam($_GET, $pageKey, '0');
        if ($page < 0) $page = 0;

        $limit = isset($_GET[$limitKey]) ? (int)Security::getScalarParam($_GET, $limitKey, (string)$this->config->get('limit', 100)) : (int)$this->config->get('limit', 100);
        if ($limit <= 0) $limit = 100;

        $countSql = "SELECT COUNT(*) $fromClause" . $filterData['sql'];
        $countRes = $this->db->executePrepared($countSql, $filterData['params']);
        $totalRows = $countRes ? (int)$countRes->fetch_row()[0] : 0;

        $totalPages = max(1, (int)ceil($totalRows / $limit));
        if ($page >= $totalPages) {
            $page = $totalPages - 1;
        }
        $offset = $page * $limit;

        // Sorting
        $orderKey = Security::base64urlEncode('order');
        $dirKey = Security::base64urlEncode('d');
        $orderBy = Security::getScalarParam($_GET, $orderKey);
        $dir = strtoupper(Security::getScalarParam($_GET, $dirKey));
        if ($orderBy === '' && !$isQuery && $this->config->get('default_order')) {
            $orderBy = (string)$this->config->get('default_order');
            $dir = strtoupper((string)($this->config->get('default_dir') ?: 'ASC'));
        }

        $orderSql = '';
        if (!empty($orderBy) && in_array($dir, ['ASC', 'DESC'], true)) {
            $valid = false;
            foreach ($fields as $f) {
                if ($f['name'] === $orderBy) {
                    $valid = true;
                    break;
                }
            }
            if ($valid) {
                $orderSql = " ORDER BY `$orderBy` $dir";
            }
        }

        $sql = "SELECT * $fromClause" . $filterData['sql'] . $orderSql . " LIMIT $limit OFFSET $offset";
        $res = $this->db->executePrepared($sql, $filterData['params']);

        if (!$res) {
            if ($isSyncState) {
                if (ob_get_level()) ob_clean();
                echo json_encode(['error' => $this->db->getError()]);
                if ($this->config->get('is_wp')) return;
                exit;
            }
            echo "<div class='comyli-error'>Fehler beim Laden der Tabelle: " . Security::escapeHtml($this->db->getError()) . "</div></div></div>";
            return;
        }

        $rows = [];
        while ($row = $res->fetch_row()) {
            $rows[] = $row;
        }

        if ($isSyncState) {
            $this->handleSyncState($table, $fields, $rows, $totalRows, $page, $limit);
            return;
        }

        $htmlRenderer = new HtmlRenderer($this->config, $this->db);
        echo $htmlRenderer->renderTable($table, $fields, $rows, (bool)$this->config->get('edit'), (bool)$this->config->get('insert'), $totalRows, $page, $limit, $qryName);
        echo "</div>"; // End comyli-main
        echo "</div>"; // End comyli-layout
    }
}

// -----------------------------------------------------------------------------
// EXECUTION
// -----------------------------------------------------------------------------

// Ensure $config is available in the global scope (passed by included file in standalone mode)
if (!defined('ABSPATH') && isset($config) && is_array($config) && empty($config['prevent_auto_run'])) {
    $app = new App($config);
    $app->run();
}