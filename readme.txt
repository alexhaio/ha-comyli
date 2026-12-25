=== CoMyLi - Configurable-MySQL-Light-Interface ===
Contributors: alexhaio, ha
Tags: mysql, admin, table, crud, gutenberg
Requires at least: 6.6
Requires PHP: 8.0
Tested up to: 7.2
Stable tag: 3.8.2
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Universal block-based MySQL database table viewer, reporting and CRUD engine for WordPress portals and extensions.

== Description ==

CoMyLi (Configurable MySQL Light Interface) transforms MySQL databases and SQL queries into interactive, responsive frontend tables, charts, and reporting dashboards.

= Features =

* **Gutenberg Blocks:** Drag-and-drop data tables (`ha-comyli/query-table`), interactive Chart.js diagrams (`ha-comyli/chart`), live KPI metric tiles (`ha-comyli/kpi-card`), and report overviews (`ha-comyli/query-list`).
* **QueryManager (CPT `comyli_query`):** WordPress backend editor for reusable SQL queries with syntax highlighting, parameter bindings, category filters, and capability-based access control.
* **External Database Connection Manager:** Map queries and tables to external MySQL database servers or the local WordPress database with automatic credential resolution.
* **Scheduled Queries & CSV Archiving:** Recurring WP-Cron query execution (daily, weekly, monthly) with automatic server-side CSV archiving and secure downloads.
* **Dynamic System Capabilities:** Full integration with WordPress roles and capabilities via Select2 search, eliminating hardcoded permission strings.
* **Clean & Embedded Mode:** Seamless integration into modal windows, tabs, and dashboard cards (`layout="clean"` or `comyli_render()`).
* **Dynamic Context Parameters:** Parameterized SQL queries (`:parameter_name`) with automatic token resolution (`{current_user_id}`, `{current_user_name}`, `{get:param}`).
* **Headless REST API:** Modern JSON endpoints for SPA/Vue/React applications (`/wp-json/comyli/v1/query/{name}` and strictly configured `/wp-json/comyli/v1/table/{name}`).
* **Unified CSV Export:** Header-safe, buffer-cleared CSV streaming with UTF-8 BOM, semicolon delimiter, and column visibility enforcement across frontend, shortcodes, blocks, and scheduled archives.
* **Custom CSS & JavaScript Editors:** Dedicated syntax-highlighted CSS and JS editors per table (`comyli`) and per query (`comyli_query`) with WordPress revision tracking and automatic frontend injection.
* **Custom Column Renderers:** Powerful hook system (`apply_filters('comyli_render_cell')` and `apply_filters('comyli_render_column_{name}')`).
* **LiveSync (Auto / An / Aus):** Real-time optimistic concurrency synchronization with multi-user collision protection.
* **Declarative JSON Table Configuration (ConfigResolver):** Define column defaults, forced audit values, dynamic token replacements, foreign keys, role-based access rules, and data-col CSS styling via clean JSON in the WordPress backend without eval().
* **JSON Export / Import (Admin UI & WP-CLI):** Portable, Git-friendly JSON seed export and idempotent slug-based import (`wp comyli export` / `wp comyli import`) for tables (`comyli`) and queries (`comyli_query`) without exporting database passwords.
* **Auto-Updates via GitHub:** Native integration with Plugin-Update-Checker (PUC v5).

= Gutenberg Blocks =

1. **CoMyLi Tabelle (`ha-comyli/query-table`):**
   * Attributes: `query` (string), `table` (string), `params` (string, e.g. `id=123&status=aktiv`), `layout` (`clean` | `default`), `limit` (number, 5–200), `filter` (boolean), `csvExport` (boolean), `edit` (boolean).
2. **CoMyLi Diagramm (`ha-comyli/chart`):**
   * Attributes: `query` (string), `table` (string), `params` (string), `chartType` (`bar` | `line` | `pie` | `doughnut`), `labelColumn` (string), `valueColumn` (string), `title` (string), `height` (number, 200–800).
3. **CoMyLi KPI-Kachel (`ha-comyli/kpi-card`):**
   * Attributes: `query` (string), `table` (string), `params` (string), `title` (string), `unit` (string), `trend` (string), `trendDirection` (`up` | `down` | `neutral`), `icon` (string), `color` (hex string).
4. **CoMyLi Abfrage-Liste (`ha-comyli/query-list`):**
   * Attributes: `title` (string), `category` (string), `layout` (`grid` | `list`), `showCount` (boolean), `showDesc` (boolean).

= Shortcodes =

* **`[comyli_table]` / `[comyli]` / `[ha-comyli]`:**
  * `id`: Post ID of a configured `comyli` table post.
  * `query` / `qry`: Slug, title, or ID of a `comyli_query` post.
  * `table` / `tables`: Database table name or `comyli` post slug.
  * `params`: Query string (`key=val&key2=val2`) or JSON string for `:param_name` placeholders.
  * `layout`: `clean` (default, embedded view without sidebar) or `default` (full UI with sidebar).
  * `limit`: Rows per page (default: `25`).
  * `filter`: `1` (show search & column filters) or `0` (hide).
  * `csvExport`: `1` (show CSV export button) or `0` (hide).
  * `edit`: `1` (enable inline editing/insert/delete if user has `can_edit_table` capability) or `0` (read-only).
  * Example: `[comyli_table query="offene-posten" params="jahr=2026" layout="clean" limit="50" csvExport="1"]`

* **`[comyli_query_list]` / `[comyli_queries]`:**
  * Renders an interactive overview of all queries accessible to the current user.
  * Attributes: `title` (string), `category` (category slug or name), `layout` (`grid` | `list`), `showCount` (`1` | `0`), `showDesc` (`1` | `0`).
  * Example: `[comyli_query_list category="Controlling" layout="grid"]`

= Dynamic SQL Parameters & Context Tokens =

Note: Placeholders are automatically escaped and quoted as SQL literals where appropriate; do not wrap them in single quotes in your SQL code.

* `{current_user_id}`: Current WordPress user ID (integer, `0` for guests).
* `{current_user_name}`: Current WordPress `user_login` (quoted SQL string).
* `{get:param_name}`: Reads `$_GET['param_name']` from the URL and escapes it safely.
* `:param_name`: Binds values passed via `params` attribute or `$_GET['param_name']`.
* `[QRY]sub_query_name[/QRY]`: Embeds another query as a subquery `(SELECT ...) AS sub_query_name`.

= Programmatic PHP Rendering =

`echo comyli_render(['query' => 'my_query', 'params' => ['status' => 'aktiv'], 'layout' => 'clean', 'limit' => 25, 'filter' => true, 'csvExport' => false, 'edit' => false]);`

= Headless REST API & Developer Hooks =

* `GET /wp-json/comyli/v1/query/{name}?page=1&limit=25` – Executes a query and returns columns, pagination metadata, and rows.
* `GET|POST|PUT|DELETE /wp-json/comyli/v1/table/{name}` – CRUD operations strictly scoped to tables configured as `comyli` Custom Post Types (enforcing `access_rules`, `visible_columns`, `readonly`, `forced`, and `post_override`).
* Filters: `comyli_config`, `comyli_config_{$table}`, `comyli_render_cell`, `comyli_render_column_{$colName}`, `comyli_cap_query_{$queryName}`, `comyli_cap_table_view_{$table}`, `comyli_cap_table_edit_{$table}`.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/ha-comyli` directory, or install via GitHub Updater.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Define MySQL database tables under 'CoMyLi Tabellen' or create queries in the 'Abfragen (Queries)' editor.
4. Add tables or queries via Gutenberg blocks, shortcode `[comyli_table query="MyQuery" layout="clean"]`, or in PHP via `echo comyli_render(['query' => 'MyQuery']);`.

== Changelog ==

= 3.8.2 =
* Fixed (`src/ImportExport.php`): Dry-run imports now record virtual table slugs in Pass 1 to prevent false missing `table_slug` warnings in Pass 2; empty `limit` defaults to `100` instead of `1`; clears `QueryManager` and query count caches after imports.
* Fixed (`src/QueryScheduler.php`, `src/QueryManager.php`, `ha-comyli.php`): `sync_schedule_meta()` clears stale `META_NEXT_RUN` timestamps when set to `none`; parent `/ha-comyli-archives/` directory now gets `index.php`/`.htaccess` protection; `ensureCronScheduled()` runs only in admin/cron contexts (plus scheduled on plugin activation); explicit HTTP status codes on archive `wp_die()` errors.
* Fixed (`src/ConfigResolver.php`, `src/ConnectionManager.php`, `src/RestApi.php`, `src/Permissions.php`): Fixed `{current_user_fullname}` comma fallback when first/last name are empty; applied `parse_host_spec()` to local `DB_HOST` fallback; resolved `{now}` in REST `POST` `valueP`; blocked numeric unpublished queries in `Permissions::can_view_query()` and aligned DocBlock; invalidated `ConnectionManager` cache on table saves/updates; added `wp_slash()` on `QueryManager` description/category meta.
* Improved & Deduplicated: Added `Config::strip_tag_wrapper()`, `Config::scalar_input()`, `ConnectionManager::load_table_post_data()`, `parse_host_spec()`, `open_mysqli_connection()`, `QueryScheduler::compute_next_run()`, `FieldHandler::LAST_CHANGED_COLUMNS`, `FieldHandler::getEnumDefinition()` (reusing cached column metadata), `HtmlRenderer::renderPrimaryHidden()`, and `Security::stripTagWrapper()`; eliminated `get_file_data()` disk I/O in `Assets::getVersion()`, N+1 slug lookups in `ImportExport`, and duplicate `QueryManager::find_query_post()` lookups; throttled `blocks.js` `MutationObserver` and `functions.js` toolbar `resize` listener with `requestAnimationFrame`.
* Improved: Added full PHP 8.0-compatible type hints across `ha-comyli.php`, `src/`, and `sql-admin/index.php`.

= 3.8.1 =
* Added: Native JSON Export/Import (`src/ImportExport.php`) under **CoMyLi Tabellen → Import / Export** (`manage_options`) for `comyli` tables and `comyli_query` queries (`schema_version: 1`, pretty-printed `advanced_config`, slug-based `table_slug` linking, WP categories, `schedule_interval`, dry-run preview, `upsert` / `create_only` modes, raw SQL `<`/`>` preservation).
* Added: WP-CLI commands (`src/CliCommand.php`): `wp comyli export` (`--type`, `--slug-prefix`, `--table-slugs`, `--query-slugs`, `--include-drafts`, `--no-timestamp`, stdout `-`) and `wp comyli import` (`--mode=upsert|create_only`, `--type`, `--dry-run`, stdin `-`).
* Security: `_comyli_dbpass` credentials and runtime archive logs are never exported, and existing database passwords on the target site are always preserved during imports.
* Added: `ConnectionManager::clear_cache()` to reset per-request caches immediately after bulk imports.

= 3.8.0 =
* Added: Auto-discovery of SQL foreign key constraints via `INFORMATION_SCHEMA.KEY_COLUMN_USAGE` (`addConstraints()`) with configurable `$config['foreignKey']['display'][$refTable]` and automatic display column detection (`nachname`+`vorname`, `bezeichnung`, `name`, `titel`, `grund`, etc.).
* Added: Automatic FK UI mode resolution (`select` for `<= 200` options, `datalist` for `> 200`, or explicit `foreignKey['mode'][$col]`) across Edit, Add, ReadOnly (`<span class="selectInfo">`), and Filter-row (`<select class="filter">` with `= ID` values), plus selective `<datalist>` emission.
* Added: `DATETIME ON UPDATE CURRENT_TIMESTAMP` detection via `SHOW FULL COLUMNS` (`Extra`) in `FieldHandler::getFieldInfo()`, enforcing read-only UI rendering and automatic skip on save.
* Added: `ActionHandler::handlePost()` conversion of `$config['format']['decimalSeparator']` back to `.` on `FLOAT`/`DOUBLE`/`DECIMAL` columns, plus `{now}` support for `valueP` insert defaults.
* Added: Unified `HtmlRenderer::fsFileLink()` helper for clickable, XSS-safe file links on `VARCHAR` file paths (`[FS_FILE]`, `./files/`, `./dokumente/`, `./sprachzertifikate/`, `./personen-vermerke/`) in both Edit (`mkText`) and ReadOnly views.

= 3.7.3 =
* Fixed: Restored explicit `height: 52px` on `.comyli .seitenListe` (`display: table-cell` ignores `min-height`) and added `syncToolbarHeight()` in `sql-admin/functions.js` so wrapped toolbars never overlap the search/filter row underneath.

= 3.7.2 =
* Fixed: Preserved non-form query parameters (such as `?p=` or sibling table parameters) in `COMYLI.buildMergedFormUrl()` when submitting filter/sort/pagination via `history.pushState()`, and strengthened `getActiveTableParam()` `.comyli-layout` container resolution (`sql-admin/functions.js`).
* Fixed: Replaced `strip_tags()` with `wp_strip_all_tags()` (`src/Shortcode.php`), added `wp_unslash()` + `sanitize_text_field()` to `REQUEST_URI` (`src/ConfigResolver.php`), `comyli_query_nonce` (`src/QueryManager.php`), and `Security::getScalarParam($_SERVER, 'REQUEST_METHOD')` (`sql-admin/index.php`).
* Improved: Encapsulated `uninstall.php` logic in `ha_comyli_uninstall()` and added `wp_cache_*` caching for admin/block metadata lookups (`src/Blocks.php`, `src/PostType.php`).

= 3.7.1 =
* Fixed: Added unified `Security::getScalarParam()` helper across all `$_GET`/`$_POST` parameter reads in `sql-admin/index.php` (including filter, search, date-range, sort, export, table/query routing, and Live-Sync `clientRows`) to prevent PHP 8 `Array to string conversion` warnings on array-shaped query parameters.
* Updated: Bumped `Tested up to` metadata to WordPress `7.2`.

= 3.7.0 =
* Security: Excluded `comyli` CPT from site search and RSS feeds/excerpts, and stripped `dbpass` from `wp_posts.post_content` so credentials only reside in `_comyli_dbpass` post meta.
* Security: Restricted unconfigured core table defaults (`Permissions` -> `manage_options`), block editor `SHOW TABLES` enumeration, `custom_js`/`onInput` attributes (`unfiltered_html`), REST publish transitions (`publish_posts`), HMAC `comyli_ctx` verification on CSV/REST, `limit_cols` across all tables and headless REST `GET`, `$config['where']` enforcement across all headless CRUD methods, single-pass literal/comment-aware SQL parameter binding, `insert` action checks, and safe `mkBlob()` URL scheme filtering.
* Fixed: Eliminated `wp_unslash()` double-stripping in `PostType`, `QueryManager`, and `RestApi` (`wp_slash()` before `update_post_meta()` & REST `prepareGlobals()`), empty `comyli_limit` defaulting to `1`, and wrapped `mysqli` queries/connections in PHP 8.4 `\mysqli_sql_exception` guards across all modules.
* Fixed: Gutenberg `ha-comyli/chart` `ServerSideRender` preview (`wp-server-side-render` + live Canvas init), `ui.default_order` without global `$_GET` mutation, clamped pagination offset before query execution, `datetime-local` `step='1'`, `NOT NULL` empty numeric defaults, `qry` alias permission lookup, composite PKs on REST `PUT`/`DELETE`, `QueryScheduler` comment-safe param check + unique filenames + archive cleanup on deletion, and full trash/auto-draft cleanup in `uninstall.php`.
* Improved: Frontend JS & CSS polish (`sql-admin/functions.js`, `sql-admin/style.css`, `css/style.css`, `css/blocks.css`): excluded `.comyli-bulk-check` from triggering auto-save, fixed `TINYINT(1)` PK handling in `ajaxLoad()`, debounced CodeJar `.sql-editor` saves, namespaced `<datalist>` IDs per table instance, fixed undo-delete Live-Sync race, enabled column shrinking on resize, and improved toolbar/toast/grid responsive CSS.

= 3.6.9 =
* Improved: Comprehensive Live-Sync hardening and promotion from Alpha to Final status (`sql-admin/index.php`, `sql-admin/functions.js`).
* Fixed: Fast-path `heartbeat` applies active user filters (`FilterHandler::getWhereClause`) and returns `MAX(lastChanged)|COUNT(*)` to detect both edits and deletions accurately within filtered views.
* Fixed: `handleSyncState()` supports composite primary keys, string-normalizes `delete` IDs for JS compatibility on integer PKs, handles `NULL` `lastChanged` rows cleanly, and supports Read-Only `.formView` tables and multi-table pages across AJAX filter reloads.

= 3.6.8 =
* Fixed: Live-Sync (`performLiveSync`) and `performHeartbeat` (`sql-admin/functions.js`) now preserve active filter, fulltext search, sort, pagination, and limit parameters from `window.location.search`, preventing unfiltered rows from being loaded into filtered frontend views after editing.

= 3.6.7 =
* Fixed: Table, query, and `access_rules` custom CSS (`_comyli_custom_css`) is now enqueued via a fresh late handle (`comyli-custom-css-*`) instead of `wp_add_inline_style('TAwp_CSS', ...)`, preventing WordPress from silently dropping inline CSS when `TAwp_CSS` was already printed in `wp_head()`.
* Fixed: Custom JS (`_comyli_custom_js`) is now attached to a dedicated footer handle (`comyli-custom-js-*`) depending on `TA_JS`, resolving the WordPress 6.3+ `defer` + `after` inline script conflict.
* Fixed: PHP 8.4 `fputcsv()` deprecation warning (missing `$escape` parameter) in `QueryScheduler` and CSV export streaming (`sql-admin/index.php`).
* Fixed: `RestApi::bootstrapConfig()` now normalizes shortcode attributes via `Shortcode::normalizeShortcodeAtts()`, preventing `edit="false"` bypasses on REST saves.
* Fixed: Auto-save `change` event forwarding (`detail.userAction`) for `.sql-editor` CodeJar fields (`sql-admin/functions.js`), opening-tag-only `data-col` injection check, and `mkBlob()` filename parsing without slashes (`sql-admin/index.php`).

= 3.6.6 =
* Fixed: Server-side normalization of MySQL `JSON` columns (type `245`) during INSERT/UPDATE (`sql-admin/index.php`) so empty NOT NULL JSON fields default to `[]`, nullable empty fields save `NULL`, and non-JSON scalar values are safely JSON-encoded.
* Fixed: Client-side `.select2Input` synchronization (`sql-admin/functions.js`) ensures `hiddenInput` never stays empty (`[]`), preserves existing database values missing from `<datalist>`, uses `$(select).trigger('change')` for initial Select2 rendering, and binds `select2:select`, `select2:unselect`, and `select2:clear`.

= 3.6.5 =
* Added: Protected admin REST API endpoints under `comyli/v1` for listing, reading, updating, and introspecting `comyli` table configurations (`/table-configs`, `/table-config/{id}`, `/table-config/{id}/schema`) with `has_dbpass` masking, `advanced_config` JSON validation, `post_content` + `_comyli_*` meta sync, and `SHOW COLUMNS` schema output.
* Added: Real `<select>` and Select2 (`mode: "select"` / `mode: "select2"`) foreign key dropdowns supporting 1-column and 2-column SQL queries (`value` + `label`), empty option (`— Keine Auswahl —` / `allowClear: true`), filter dropdowns, and LiveSync event propagation.

= 3.6.4 =
* Added: Per-table capability settings (`_comyli_capability_view` & `_comyli_capability_edit`) with Select2 UI in the `comyli` table editor.
* Fixed: Configured `comyli` tables without an explicit view capability (`_comyli_capability_view` empty) are now accessible to all users (including users without capabilities and guests) via shortcodes (`[ha-comyli id=...]`), blocks, and REST API.

= 3.6.3 =
* Improved: Applied `ha-wordpress-plugin-development` standards: added GDPR-compliant `uninstall.php` teardown, `.distignore`, `/languages/ha-comyli.pot` with `lang_dir_for_domain` filter, `HA_COMYLI_VERSION` constant, `Plugin URI`/`Requires at least`/`Requires PHP`/`Domain Path` headers, and direct plugin overview action links (`Tabellen`, `Abfragen`).

= 3.6.2 =
* Improved: Resolved WordPress Plugin Check (PCP) best-practice issues across plugin metadata, late escaping (`esc_html`, `esc_attr`, `wp_add_inline_style`/`wp_add_inline_script`), proper `wp_unslash()` + input sanitization, script/style versioning and footer loading, `wp_delete_file()`, `wp_strip_all_tags()`, and moved CodeJar/Prism frontend assets into `Assets.php`.

= 3.6.1 =
* Fixed: Leaving the query capability field (`_comyli_capability`) empty in `QueryManager` now reliably clears the meta value on save (including Select2 clear) and allows unrestricted access to the query for all users (including guests), even when the query is linked to a `comyli` table (`_comyli_table_id`).
* Improved: Clarified capability UI labels (`— Keine Capability (Jeder darf zugreifen) —` / `✓ Öffentlich (für alle)`) in `QueryManager` and `PostType`, distinguishing unrestricted empty capabilities from `read`.

= 3.6.0 =
* Added: Server-enforced HMAC-signed `where` filter support in `comyli_render()`, `Shortcode::renderDirect()`, `FilterHandler`, `ActionHandler` (scoped INSERT/UPDATE/DELETE and automatic `valueH` prefill), `RestApi` (`save`, `syncState`, `heartbeat`), and CSV export.
* Added: Prepared column equality filtering on headless `GET /wp-json/comyli/v1/table/{name}` for visible schema columns (e.g. `?person_id=123`).
* Added: Support for `letzte_aenderung` alongside `lastChanged` / `lstChanged` for LiveSync and optimistic locking.

= 3.5.4 =
* Improved: Added per-user, per-table/query visual column visibility toggle (`👁 Spalten` popover) stored in `wp_usermeta` (`_comyli_hidden_cols`) via `POST /wp-json/comyli/v1/user-columns` (with `localStorage` fallback for guests) without removing hidden/required/automatic form inputs from the DOM.
* Fixed: Removed `position: sticky; top: 32px` on `display: table-cell` header cells (`.comyli .comyli-colnames-row > .td`) and legacy JS `left` header offset adjustments that caused individual column headers to shift downward over data rows.
* Improved: Anchored the full-text search input inside `.comyli-search-cell` and added `data-col` attributes to search row filler cells so hiding columns never hides the search box or misaligns the search row.

= 3.5.3 =
* Improved: Added an interactive filter help info button (`ⓘ`) next to the filter action controls that opens a popover with practical operator and wildcard examples (`=`, `!=`, `!~`, `%`, `_`, `>=`, `<`, date ranges).

= 3.5.2 =
* Improved: Added viewport-pinned floating horizontal scrollbar proxy (`.comyli-floating-scrollbar`) with bidirectionally synced scroll position, `ResizeObserver` width tracking, `◀` / `▶` quick-scroll buttons, and vertical mouse-wheel translation when hovering the bar.
* Improved: Enabled `overflow-x: auto` on `.comyli-main` in default layout as well as clean layout so wide tables stay cleanly contained within the plugin layout.

= 3.5.1 =
* Fixed: Declared missing static property `PostType::$queryCountsCache` to prevent a PHP 8 fatal error in the `comyli` admin post list.
* Fixed: Added `admin_notices` handler (`PostType::renderJsonValidationNotice`) to display saved JSON syntax validation errors for `_comyli_advanced_config`.
* Fixed: Updated sticky/print table header CSS selector in `sql-admin/style.css` from `#colNames > .td` to `.comyli .comyli-colnames-row > .td`.

= 3.5.0 =
* Security: Replaced unsigned client-side `comyli_atts` REST/CSV round-tripping with HMAC-SHA256 signed `comyli_ctx` context tokens, removed `window.COMYLI_ENV.atts` exposure and plaintext `dbpass` DOM value rendering, and enforced WordPress nonce CSRF protection on row actions.
* Security: Strictly restricted `/wp-json/comyli/v1/table/{name}` and frontend URL table selection (`getRequestedTable`) to configured `comyli` tables; enforced `edit`, `visible_columns`, `readonly`, `forced` (`valueH`), `post_override`, and `primaryEdit` server-side on inserts and updates (both UI and REST CRUD).
* Security & Privacy: Replaced external CDN Chart.js reference with local `js/chart.umd.min.js` bundle (v4.4.2), stripped style/script wrappers safely, escaped JS toast notifications, and guarded draft posts/tables via capability checks.
* Improved: Unified CSV exports across frontend tables, blocks, shortcodes, queries, and `QueryScheduler` to consistent UTF-8 BOM + `;` delimiter format, respecting `visible_columns` (`limit_cols`), writing column headers even for 0-row results, and honoring local WordPress timezone (`wp_date`).
* Improved: Multi-table page support via unique form/instance scoping, `data-comyli-env`, delegated event handling (sorting, bulk delete, pagination, inline edit, AJAX insert `[Hinzuf]`, Select2 initialization), and fast-path early Heartbeat handling.
* Fixed: Dynamic `{column:...}` and `{sql:...}` `post_override` tokens now evaluate at POST submit time with submitted values even on `readonly` columns; preserved leading zeros in SQL parameter escaping; added cycle detection to `[QRY]` subquery resolution; normalized WordPress lowercase shortcode attributes (`csvExport`, `listQueries`, `listTables`, etc.); added `params` support to `chart` and `kpi-card` blocks.
* Cleanup: Removed obsolete legacy classes (`Ajax`, `AdminMenu`, `AbstractDatatype`, `*Type`), unused stylesheets, `vendor/`, and redundant inline `<script>` blocks; added plugin activation/deactivation hooks and admin JSON validation error notices.

= 3.4.1 =
* Fixed: Sidebar with available queries (`listQueries`) now properly displays in the frontend when "Verfügbare Abfragen auflisten" is enabled, resolving a conflict where default clean embedded layout suppressed the sidebar.
* Fixed: Query resolution in table sidebar now includes both table-assigned queries and global queries (`_comyli_table_id = 0` / unassigned) for WordPress database tables.
* Fixed: Query links in sidebar use `add_query_arg` to preserve existing URL query parameters and cleanly toggle between tables and queries.
* Fixed: Queries without explicit capability restriction are publicly viewable without requiring the `read` capability check.
* Improved: Only base64url-decode requested queries if passed via GET parameter, preserving plaintext shortcode query identifiers.

= 3.4.0 =
* Major Architecture: Completely retired and removed all legacy file-based query handling, directory scanning, and server filesystem fallbacks in favor of 100% database-stored QueryManager (CPT `comyli_query`) queries.
* Cleanup: Removed file query editor metabox, `.sql` saving/deleting handlers, and filesystem creation routines in `PostType`.
* Cleanup: Removed frontend query modal and CodeJar scripts in `sql-admin/index.php`.
* Cleanup: Removed file migration buttons, handlers, and directory scan helpers (`get_default_queries_dir`, `resolve_queries_dir`, `find_sql_files`, `ensure_queries_dir`, `migrate_file_queries`) from `QueryManager`.
* Performance: Streamlined Gutenberg block discovery and query lookup by eliminating filesystem I/O across blocks, shortcodes, REST API, and AJAX.

= 3.3.1 =
* Fixed: Resolved form action collision in QueryManager editor where nested scheduler forms overrode WordPress post action, causing redirection to the posts overview without saving query changes.
* Improved: Replaced nested scheduler action forms with direct nonce-verified admin URLs for manual archiving and archive file deletion.
* Improved: Direct SQL post content updates via $wpdb->update to prevent re-entrant post update hooks and recursion during query saves.

= 3.3.0 =
* Added: One-click SQL Query Importer to migrate file-based `.sql` queries into database-stored `comyli_query` posts (available in the query list, tables overview, and individual table editors).
* Improved: Query resolution priority now checks database-stored queries before disk files, with table-level ID scoping and original file slug fallback (`_comyli_original_slug`).
* Improved: Sidebar query list deduplication prevents duplicate entries when a query exists both in the database and as a legacy file.
* Cleanup: Fully removed legacy fallback presets and obsolete configuration migration handlers.

= 3.2.1 =
* Fixed: Self-contained `base64urlEncode` helper in `ConfigResolver` to prevent fatal error when resolving table configs before `sql-admin/index.php` is loaded.
* Fixed: Defensive `wp_get_current_user()` user object validation in `ConfigResolver` audit fields and token resolution.

= 3.2.0 =
* Major Architecture: Completely retired and removed `LegacySpecifics.php` in favor of declarative JSON table configurations evaluated via `ConfigResolver`.
* Security & Clean Code: Zero `eval()` usage; all dynamic behaviors (dates, user logins, year letters, and scalar queries) are resolved through safe, strictly validated tokens (`{current_date}`, `{current_user_fullname}`, `{year_letter:2024}`, `{column:Col}`, `{sql:...}`, `{sql_pad4:...}`).
* CSS & Layout: Added `data-col="<column>"` attributes to all header, filter, action, data, and insert table cells, allowing reliable column styling independent of shifting `:nth-of-type(...)` indices when columns are hidden by user roles.
* Role-Based Access: Introduced declarative `access_rules` supporting multi-capability matching, read-only permissions, column whitelisting (`visible_columns` / `limit_cols`), and role-dependent inline `custom_css`.
* Backend UI: Added a CodeJar-powered JSON configuration editor metabox with real-time JSON syntax validation and inline documentation for table configurations.
* Migration: Updated one-click migration routine (`migrateAllTables()`) to safely populate `_comyli_advanced_config` and queries paths for all legacy tables without disrupting existing functionality.

= 3.1.6 =
* Added: Comprehensive `README.md` and expanded `readme.txt` documentation covering all Gutenberg blocks, shortcodes, dynamic parameters, REST API endpoints, and developer hooks.
* Fixed: Implemented `LegacySpecifics::migrateConfigs()` with nonce protection to prevent a fatal error when migrating legacy table configurations.
* Fixed: Nonce mismatch when deleting CSV archives other than the most recent entry in `QueryManager` / `QueryScheduler`.
* Fixed: Table event bindings (`COMYLI.initTable()` and bulk selection/deletion) now properly re-initialize after AJAX filtering, sorting, and pagination.
* Fixed: Automatic removal of trailing semicolons in SQL queries to prevent syntax errors in subquery wrappers.
* Fixed: Added external database support via `ConnectionManager` and prepared statements to the headless `/wp-json/comyli/v1/table/{name}` REST endpoint.
* Fixed: `base64url_encode` and `base64url_decode` global regex replacements and Modulo-4 padding in frontend JavaScript, and scoped column resize handles strictly to table headers (`#colNames > .td`).

= 3.1.5 =
* Improved: Persistent query storage moved to `wp-content/comyli-queries/` by default, protecting custom queries from being wiped during plugin updates.
* Fixed: Canonical query path resolution supporting relative, absolute, and Windows/Unix directory formats across admin, shortcode, AJAX, and REST API.
* Fixed: Recursive directory discovery and case-insensitive resolution for queries located in subfolders.
* Added: Automatic directory creation and security hardening (`.htaccess` and `index.php`) preventing public web access to raw `.sql` files.

= 3.1.4 =
* Fixed: Volltextsuche input field decoupled from column 2 width via CSS absolute overlay (placeholder and query remain fully visible without forcing column expansion).
* Fixed: Trailing single quote on last ENUM values in filter dropdown and edit mode (`aktiv, inaktiv`).
* Added: Column descriptions (Comments) from database schema restored with circular info badges (`ⓘ`) in table headers and hover tooltips.

= 3.1.3 =
* Added: Custom JavaScript Editor in Table Definition (`comyli`) with syntax highlighting and automatic frontend injection.
* Added: Custom JavaScript Editor in Query Editor (`comyli_query`) with syntax highlighting, automatic frontend injection, and full WordPress revision tracking.

= 3.1.2 =
* Fixed: Accurate database source detection and display in the "Alle Tabellen" admin column (correctly resolving external host vs. local WordPress database).
* Added: Custom CSS Editor in Table Definition (`comyli`) with syntax highlighting and automatic frontend injection.
* Added: Custom CSS Editor in Query Editor (`comyli_query`) with syntax highlighting, automatic frontend injection, and full WordPress revision tracking.

= 3.1.1 =
* Improved: Descriptive CSV filenames taking direct reference to table and query names (e.g. `tabelle_{table}_abfrage_{query}_{date}.csv`).
* Added: Full WordPress revisions support in QueryManager (`comyli_query`) with syntax diff viewer for SQL queries and metadata restoration.
* Improved: Replaced custom category text field with standard WordPress post categories (`category` taxonomy) with sidebar selection and admin list filters.

= 3.1.0 =
* Added: QueryManager Custom Post Type (`comyli_query`) with syntax-highlighted SQL editor and capability protection.
* Added: Gutenberg Block `ha-comyli/query-list` and shortcode `[comyli_query_list]` for dashboard report listings.
* Added: Central `ConnectionManager` with automatic credential resolution for external databases across blocks, shortcodes, and REST API.
* Added: Database connection reuse in QueryManager to execute queries directly against external table databases.
* Added: Dynamic WordPress capability selection via Select2 with custom tag creation.
* Added: `QueryScheduler` with automated WP-Cron execution (daily, weekly, monthly), CSV generation, and download management.
* Fixed: Output buffering in CSV export preventing `<script>` and `<style>` tags from corrupting exported CSV files.
* Fixed: External database connection fallback to WordPress DB when displaying tables in the frontend.
* Removed: Hardcoded capability array and isolated local DB checkbox in QueryManager.
* Maintenance: Departmental query files removed from public repository; added `.gitignore` rules for query directories.

= 3.0.0 =
* Added: Gutenberg Blocks for Abfrage-Tabellen (`ha-comyli/query-table`), Chart.js-Diagramme (`ha-comyli/chart`), and KPI-Kacheln (`ha-comyli/kpi-card`).
* Added: Clean / Embedded Layout (`layout="clean"`) and programmatic PHP helper `comyli_render()`.
* Added: Dynamic Context Parameters with safe escaping (`:param_name`, `{current_user_id}`, `{current_user_name}`, `{get:param}`).
* Added: Headless REST-API Endpoints (`/wp-json/comyli/v1/query/{name}`, `/wp-json/comyli/v1/table/{name}`).
* Added: Custom Column Renderers and Formatter Hooks (`comyli_render_cell`, `comyli_render_column_{name}`).
* Added: Granular WordPress Capability Matrix (`Permissions` / `Comyli_Permissions`).
* Fixed: Optimistic concurrency locking false-positives and LiveSync multi-user synchronization.
* Removed: Legacy Dark Mode.
