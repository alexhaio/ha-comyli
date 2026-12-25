<?php
namespace ha\CoMyLi;

defined('ABSPATH') or die('Nope.');

/**
 * WP-CLI commands for exporting and importing CoMyLi table and query definitions.
 */
class CliCommand {
    private Config $config;
    private ImportExport $importExport;

    public function __construct(Config $config, ImportExport $importExport) {
        $this->config       = $config;
        $this->importExport = $importExport;
    }

    /**
     * Exports CoMyLi table definitions (`comyli`) and SQL queries (`comyli_query`) as JSON.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : Output JSON file path. Omit or use `-` to write to stdout.
     *
     * [--type=<type>]
     * : Entities to export (`all`, `tables`, `queries`).
     * ---
     * default: all
     * options:
     *   - all
     *   - tables
     *   - queries
     * ---
     *
     * [--slug-prefix=<prefix>]
     * : Only export entries whose slug starts with this prefix.
     *
     * [--table-slugs=<slugs>]
     * : Comma-separated list of table slugs to export.
     *
     * [--query-slugs=<slugs>]
     * : Comma-separated list of query slugs to export.
     *
     * [--include-drafts]
     * : Include draft posts in addition to published posts.
     *
     * [--timestamp]
     * : Include `exported_at` timestamp. Pass `--no-timestamp` for deterministic Git diffs.
     * ---
     * default: true
     * ---
     *
     * ## EXAMPLES
     *
     *     wp comyli export comyli-seed.json --no-timestamp
     *     wp comyli export --type=queries --slug-prefix=mig_ --no-timestamp
     *
     * @param array<int, string>    $args
     * @param array<string, mixed>  $assocArgs
     */
    public function export(array $args, array $assocArgs): void {
        $type = (string)($assocArgs['type'] ?? 'all');
        if (!in_array($type, ['all', 'tables', 'queries'], true)) {
            \WP_CLI::error('Invalid --type value. Expected: all, tables, or queries.');
        }

        $payload = $this->importExport->buildExportPayload([
            'include_tables'    => $type === 'all' || $type === 'tables',
            'include_queries'   => $type === 'all' || $type === 'queries',
            'include_drafts'    => isset($assocArgs['include-drafts']),
            'include_timestamp' => (bool)\WP_CLI\Utils\get_flag_value($assocArgs, 'timestamp', true),
            'slug_prefix'       => (string)($assocArgs['slug-prefix'] ?? ''),
            'table_slugs'       => (string)($assocArgs['table-slugs'] ?? ''),
            'query_slugs'       => (string)($assocArgs['query-slugs'] ?? ''),
        ]);
        $json = $this->importExport->encodePayload($payload);

        $target = isset($args[0]) ? trim((string)$args[0]) : '-';
        if ($target === '' || $target === '-') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming raw JSON to stdout
            fwrite(STDOUT, $json);
            return;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI output file requested by operator
        $written = @file_put_contents($target, $json);
        if ($written === false) {
            \WP_CLI::error(sprintf('Failed to write export file: %s', $target));
        }

        \WP_CLI::success(
            sprintf(
                'Exported %d table(s) and %d query/queries to %s',
                count($payload['tables']),
                count($payload['queries']),
                $target
            )
        );
    }

    /**
     * Imports CoMyLi table definitions and SQL queries from a JSON file or stdin.
     *
     * ## OPTIONS
     *
     * <file>
     * : Input JSON file path, or `-` to read from stdin.
     *
     * [--mode=<mode>]
     * : Conflict handling mode (`upsert` or `create_only`).
     * ---
     * default: upsert
     * options:
     *   - upsert
     *   - create_only
     * ---
     *
     * [--type=<type>]
     * : Entities to import (`all`, `tables`, `queries`).
     * ---
     * default: all
     * options:
     *   - all
     *   - tables
     *   - queries
     * ---
     *
     * [--dry-run]
     * : Preview changes without modifying the database.
     *
     * ## EXAMPLES
     *
     *     wp comyli import comyli-seed.json --dry-run
     *     wp comyli import comyli-seed.json --mode=upsert
     *
     * @param array<int, string>   $args
     * @param array<string, mixed> $assocArgs
     */
    public function import(array $args, array $assocArgs): void {
        if (empty($args[0])) {
            \WP_CLI::error('Please provide an input JSON file path or `-` for stdin.');
        }

        $source = trim((string)$args[0]);
        $type   = (string)($assocArgs['type'] ?? 'all');
        $mode   = (string)($assocArgs['mode'] ?? 'upsert');
        $dryRun = isset($assocArgs['dry-run']);

        if (!in_array($type, ['all', 'tables', 'queries'], true)) {
            \WP_CLI::error('Invalid --type value. Expected: all, tables, or queries.');
        }
        if (!in_array($mode, ['upsert', 'create_only'], true)) {
            \WP_CLI::error('Invalid --mode value. Expected: upsert or create_only.');
        }

        if ($source === '-') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI stdin input
            $raw = (string)file_get_contents('php://stdin');
        } else {
            if (!is_readable($source)) {
                \WP_CLI::error(sprintf('Import file is not readable: %s', $source));
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI local file input
            $raw = (string)file_get_contents($source);
        }

        $payload = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
            \WP_CLI::error(sprintf('Invalid JSON input: %s', json_last_error_msg()));
        }

        $report = $this->importExport->importPayload($payload, [
            'mode'            => $mode,
            'dry_run'         => $dryRun,
            'include_tables'  => $type === 'all' || $type === 'tables',
            'include_queries' => $type === 'all' || $type === 'queries',
        ]);

        foreach ($report['warnings'] as $warning) {
            \WP_CLI::warning((string)$warning);
        }

        $summary = sprintf(
            '%sTables: %d created, %d updated, %d skipped | Queries: %d created, %d updated, %d skipped',
            $dryRun ? '[DRY RUN] ' : '',
            (int)$report['tables']['created'],
            (int)$report['tables']['updated'],
            (int)$report['tables']['skipped'],
            (int)$report['queries']['created'],
            (int)$report['queries']['updated'],
            (int)$report['queries']['skipped']
        );

        if (!$report['ok']) {
            foreach ($report['errors'] as $error) {
                \WP_CLI::warning((string)$error);
            }
            \WP_CLI::error($summary);
        }

        if ($dryRun) {
            \WP_CLI::log($summary);
        } else {
            \WP_CLI::success($summary);
        }
    }
}
