<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * Manages database connection resolution and table credential mappings.
 * Ensures queries and tables execute on their designated external or local database.
 */
class ConnectionManager {
    /** @var array<string, array<string, mixed>|null> */
    private static array $configCache = [];

    /** @var array<string, \mysqli> */
    private static array $connectionCache = [];

    /** @var array<int, \WP_Post>|null */
    private static ?array $allTablePostsCache = null;

    /**
     * Clears per-request config and table post caches after imports or bulk mutations.
     */
    public static function clear_cache(): void {
        self::$configCache = [];
        self::$allTablePostsCache = null;
    }

    /**
     * Checks if a resolved comyli post is accessible to the current user based on post_status.
     */
    private static function canAccessTablePost(\WP_Post $post): bool {
        if ($post->post_status === 'publish') {
            return true;
        }
        if ($post->post_status === 'draft' && function_exists('current_user_can') && current_user_can('edit_post', $post->ID)) {
            return true;
        }
        return false;
    }

    /**
     * Loads and merges serialized post_content fallback with _comyli_* post meta for a comyli post.
     *
     * @return array<string, mixed>
     */
    public static function load_table_post_data(\WP_Post $post): array {
        $data = [];
        $unserialized = maybe_unserialize($post->post_content);
        if (is_array($unserialized)) {
            $data = $unserialized;
        }

        $meta = get_post_meta($post->ID);
        foreach ($meta as $k => $v) {
            if (str_starts_with($k, '_comyli_') && isset($v[0])) {
                $data[substr($k, 8)] = maybe_unserialize($v[0]);
            }
        }

        return $data;
    }

    /**
     * Parses a MySQL host specification supporting IPv4, IPv6 ([host]:port), host:port, and Unix sockets.
     *
     * @return array{host: string, port: int, socket: ?string}
     */
    private static function parse_host_spec(string $dbserver): array {
        $port = 3306;
        $socket = null;
        $host = trim($dbserver);

        if (str_starts_with($host, '[')) {
            if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $host, $m)) {
                $host = $m[1];
                if (!empty($m[2])) {
                    $port = (int)$m[2];
                }
            }
        } elseif (str_contains($host, ':/') || str_starts_with($host, '/')) {
            if (str_starts_with($host, '/')) {
                $socket = $host;
                $host = 'localhost';
            } else {
                [$host, $socket] = explode(':', $host, 2);
            }
        } elseif (substr_count($host, ':') === 1) {
            [$hostPart, $portPart] = explode(':', $host, 2);
            if (ctype_digit($portPart)) {
                $host = $hostPart;
                $port = (int)$portPart;
            }
        }

        return ['host' => $host, 'port' => $port, 'socket' => $socket];
    }

    /**
     * Opens a utf8mb4 mysqli connection with unified exception and charset handling.
     *
     * @throws \Exception
     */
    private static function open_mysqli_connection(string $host, string $user, string $pass, string $db, int $port, ?string $socket, string $errPrefix): \mysqli {
        try {
            $mysqli = @new \mysqli($host, $user, $pass, $db, $port, $socket);
        } catch (\mysqli_sql_exception $e) {
            throw new \Exception($errPrefix . ': ' . esc_html($e->getMessage()));
        }
        if ($mysqli->connect_error) {
            throw new \Exception($errPrefix . ': ' . esc_html($mysqli->connect_error));
        }

        @$mysqli->set_charset('utf8mb4');
        try {
            @$mysqli->query("SET character_set_results = 'utf8mb4', character_set_client = 'utf8mb4', character_set_connection = 'utf8mb4'");
        } catch (\mysqli_sql_exception $e) {
            // Ignore restricted SET variables
        }

        return $mysqli;
    }

    /**
     * Resolves configuration and database credentials for a table by its post ID, slug, or table name.
     *
     * @param string|int $tableOrId Table name, post slug, or post ID.
     * @param bool $respectStatus Whether to exclude draft posts for users without edit_post capability.
     * @return array<string, mixed>|null Resolved config array, or null if not found.
     */
    public static function resolve_table_config(string|int $tableOrId, bool $respectStatus = false): ?array {
        $tableOrId = is_string($tableOrId) ? trim($tableOrId) : $tableOrId;
        if ($tableOrId === '' || $tableOrId === 0) {
            return null;
        }

        $cacheKey = ($respectStatus ? 'pub:' : 'all:') . (string)$tableOrId;
        if (array_key_exists($cacheKey, self::$configCache)) {
            return self::$configCache[$cacheKey];
        }

        $post = null;

        // 1. By direct numeric ID
        if (is_numeric($tableOrId) && (int)$tableOrId > 0) {
            $candidate = get_post((int)$tableOrId);
            if ($candidate && $candidate->post_type === 'comyli') {
                if (!$respectStatus || self::canAccessTablePost($candidate)) {
                    $post = $candidate;
                }
            }
        }

        // 2. By post_name (slug)
        if (!$post && is_string($tableOrId)) {
            $posts = get_posts([
                'post_type'      => 'comyli',
                'name'           => sanitize_title($tableOrId),
                'posts_per_page' => 1,
                'post_status'    => ['publish', 'draft'],
            ]);
            if (!empty($posts) && (!$respectStatus || self::canAccessTablePost($posts[0]))) {
                $post = $posts[0];
            }
        }

        // 3. By matching table name in _comyli_tables or post_content (cached per request)
        if (!$post && is_string($tableOrId)) {
            if (self::$allTablePostsCache === null) {
                self::$allTablePostsCache = get_posts([
                    'post_type'      => 'comyli',
                    'posts_per_page' => -1,
                    'post_status'    => ['publish', 'draft'],
                ]);
            }

            foreach (self::$allTablePostsCache as $p) {
                if ($respectStatus && !self::canAccessTablePost($p)) {
                    continue;
                }
                $metaTables = (string)get_post_meta($p->ID, '_comyli_tables', true);
                if (empty($metaTables)) {
                    $unserialized = maybe_unserialize($p->post_content);
                    if (is_array($unserialized) && !empty($unserialized['tables'])) {
                        $metaTables = (string)$unserialized['tables'];
                    }
                }

                $tableList = array_map('trim', explode(',', $metaTables));
                if (in_array($tableOrId, $tableList, true)) {
                    $post = $p;
                    break;
                }
            }
        }

        if (!$post) {
            self::$configCache[$cacheKey] = null;
            return null;
        }

        // Build config from post_content and post_meta
        $config = self::load_table_post_data($post);

        $config['comyli_id']   = $post->ID;
        $config['post_title']  = $post->post_title;
        $config['post_name']   = $post->post_name;
        $config['post_status'] = $post->post_status;

        // Normalize use_wp_db boolean
        if (isset($config['use_wp_db'])) {
            $val = $config['use_wp_db'];
            $config['use_wp_db'] = ($val === true || $val === 1 || $val === '1');
        } else {
            // If dbserver is explicitly provided, default to false, else true
            $config['use_wp_db'] = empty($config['dbserver']);
        }

        self::$configCache[$cacheKey] = $config;
        return $config;
    }

    /**
     * Creates or returns a cached mysqli connection object for the given configuration.
     *
     * @param array<string, mixed> $config Configuration array.
     * @return \mysqli
     * @throws \Exception When connection to external database fails.
     */
    public static function get_connection_for_config(array $config): \mysqli {
        $useWpDb = !empty($config['use_wp_db']) || empty($config['dbserver']);

        if ($useWpDb) {
            global $wpdb;
            if (isset($wpdb) && $wpdb->dbh instanceof \mysqli) {
                return $wpdb->dbh;
            }

            if (defined('DB_HOST') && defined('DB_USER') && defined('DB_PASSWORD') && defined('DB_NAME')) {
                $connKey = 'local_wpdb';
                if (isset(self::$connectionCache[$connKey])) {
                    return self::$connectionCache[$connKey];
                }
                $localSpec = self::parse_host_spec((string)DB_HOST);
                $mysqli = self::open_mysqli_connection(
                    $localSpec['host'],
                    (string)DB_USER,
                    (string)DB_PASSWORD,
                    (string)DB_NAME,
                    $localSpec['port'],
                    $localSpec['socket'],
                    'Lokale WordPress-Datenbankverbindung fehlgeschlagen'
                );
                self::$connectionCache[$connKey] = $mysqli;
                return $mysqli;
            }

            throw new \Exception('Keine gültige lokale WordPress-Datenbankverbindung gefunden.');
        }

        $dbserver = (string)($config['dbserver'] ?? '');
        $dbuser   = (string)($config['dbuser'] ?? '');
        $dbpass   = (string)($config['dbpass'] ?? '');
        $db       = (string)($config['db'] ?? '');

        $spec = self::parse_host_spec($dbserver);
        $connKey = hash('sha256', "{$spec['host']}|{$spec['port']}|" . ($spec['socket'] ?? '') . "|$dbuser|$db|$dbpass");
        if (isset(self::$connectionCache[$connKey])) {
            return self::$connectionCache[$connKey];
        }

        $mysqli = self::open_mysqli_connection(
            $spec['host'],
            $dbuser,
            $dbpass,
            $db,
            $spec['port'],
            $spec['socket'],
            'Verbindung zur externen Datenbank (' . esc_html($spec['host']) . ') fehlgeschlagen'
        );

        self::$connectionCache[$connKey] = $mysqli;
        return $mysqli;
    }

    /**
     * Resolves the database connection for a specific table name or ID.
     *
     * @param string|int $tableOrId Table name or Post ID.
     * @return \mysqli
     * @throws \Exception
     */
    public static function get_connection_for_table(string|int $tableOrId): \mysqli {
        $config = self::resolve_table_config($tableOrId);
        if ($config) {
            return self::get_connection_for_config($config);
        }
        return self::get_connection_for_config(['use_wp_db' => true]);
    }

    /**
     * Resolves the database connection for a given query identifier.
     * Checks if the query has an associated table definition with external credentials.
     *
     * @param string|int $queryIdentifier Query slug, title or ID.
     * @return \mysqli
     * @throws \Exception
     */
    public static function get_connection_for_query(string|int $queryIdentifier): \mysqli {
        if (class_exists(QueryManager::class)) {
            $post = QueryManager::find_query_post((string)$queryIdentifier);
            if ($post) {
                $tableId = (int)get_post_meta($post->ID, QueryManager::META_TABLE_ID, true);
                if ($tableId > 0) {
                    $tableConfig = self::resolve_table_config($tableId);
                    if ($tableConfig) {
                        return self::get_connection_for_config($tableConfig);
                    }
                }
            }
        }

        return self::get_connection_for_config(['use_wp_db' => true]);
    }

    /**
     * Returns a formatted list of all available CoMyLi tables for select dropdowns.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_all_tables_options(): array {
        if (self::$allTablePostsCache === null) {
            self::$allTablePostsCache = get_posts([
                'post_type'      => 'comyli',
                'posts_per_page' => -1,
                'post_status'    => ['publish', 'draft'],
                'orderby'        => 'title',
                'order'          => 'ASC',
            ]);
        }

        $options = [];
        foreach (self::$allTablePostsCache as $p) {
            $data = self::load_table_post_data($p);

            $useWpDb = array_key_exists('use_wp_db', $data)
                ? (!empty($data['use_wp_db']) && $data['use_wp_db'] !== '0')
                : empty($data['dbserver']);
            $dbName = (string)($data['db'] ?? '');
            $dbServer = (string)($data['dbserver'] ?? '');
            $tables = (string)($data['tables'] ?? '');

            $dbInfo = $useWpDb ? 'Lokale WordPress-DB' : ($dbName ? "$dbName @ $dbServer" : 'Externe DB');

            $options[] = [
                'id'        => $p->ID,
                'title'     => $p->post_title ?: 'Tabelle #' . $p->ID,
                'slug'      => $p->post_name,
                'tables'    => $tables,
                'db_info'   => $dbInfo,
                'use_wp_db' => $useWpDb,
            ];
        }

        return $options;
    }
}
