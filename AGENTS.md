# CloseHub Connector — Agent Guide

## Project purpose

This is a WordPress plugin that connects a WordPress site to **CloseHub** (a marketing agency management platform built on Laravel + Filament). It replaces the multiple credentials that CloseHub previously required — WordPress Application Password, WooCommerce consumer key/secret, and Gravity Forms API key — with a single generated API key.

The user installs the plugin, goes to **Settings → CloseHub**, and copies two values into CloseHub:

1. Site URL
2. API Key (`chk_` prefix, 48 hex chars)

## Stack

- **Language**: PHP 8.1+
- **Minimum WordPress**: 6.4
- **No build step** — plain PHP, no JavaScript compilation, no npm
- **No manual autoloader for plugin classes** — `includes/*.php` files are loaded via `require_once` in `closehub-connector.php`, not PSR-4
- **Composer dependencies**: `composer.json`'s `require` (currently `wordpress/mcp-adapter`) ships to production — `closehub_init()` loads `vendor/autoload.php` when present to autoload it. `require-dev` (`php-stubs/*`) is IDE/PHPStan-only. The release workflow (`.github/workflows/deploy.yml`) runs `composer install --no-dev` before packaging, so only production packages (`wordpress/mcp-adapter`, `automattic/jetpack-autoloader`, Composer's own autoloader machinery) end up in the shipped `vendor/`; `.distignore` does not exclude `vendor/`.

## File structure

```
closehub-connector.php          Bootstrap: plugin header, activation/deactivation hooks, init
uninstall.php                   Removes closehub_api_key from wp_options on uninstall
readme.txt                      WordPress.org plugin directory listing
composer.json                   Dev stubs only (wordpress, woocommerce, gravity-forms)
phpstan.neon                    PHPStan config (level 5)
.distignore                     Files excluded from the .zip release build
includes/
    class-language-abilities.php MCP abilities for WPML languages (list/add/set default) and duplicate-post; link/unlink live in class-content-abilities.php, the WPML calls in class-wpml.php
    class-translatepress.php    Optional TranslatePress bridge: languages (trp_settings), per-language post URLs, and the error WPML-only operations return on TranslatePress
    class-network.php           Multisite scope layer for MCP abilities (fanout / targeted / once) and the closehub/list-sites ability
    class-api-key.php           Generate, store, verify, and regenerate the API key; also authenticates it as an MCP Bearer token
    class-rest-api.php          All REST endpoints under /wp-json/closehub/v1/
    class-woocommerce-stats.php Store statistics maths for GET /woocommerce/store-stats, on plain order rows so it is testable without WordPress
    class-admin.php             Settings → CloseHub admin page
    class-request-log.php       MCP request log: one install-wide table ({$wpdb->base_prefix}closehub_mcp_log) filled from rest_post_dispatch for the MCP route (auth failures included), pruned daily by WP-Cron; `summarize()` is pure and unit tested
    class-request-log-admin.php "MCP log" tab of Settings → CloseHub (`&tab=mcp-log`, rendered through `CloseHub_Admin::render_page()`; Network Admin → Settings on multisite): totals, top tools/clients/IPs, filterable list, clear button
    class-discovery-cache.php   Transient cache of MCP `tools/list` / `server/discover` answers (rest_pre_dispatch / rest_post_dispatch), invalidated on plugin/theme changes
    class-oauth.php             MCP OAuth 2.1 + PKCE authorization server
    class-pattern-abilities.php MCP abilities to read block patterns (list-theme-patterns metadata only, get-theme-pattern content) so a client can build landing pages and send them to create-post
    class-content-abilities.php MCP abilities for posts/orders (list/get/create/update/trash, precise Gutenberg block replacement, WooCommerce order summary)
    class-site-abilities.php    MCP abilities for the go-live checklist (search-replace, robots.txt, noindex, permalinks, .htaccess, timezone/email, author reassign, plugin install/update, user creation, cache purge)
```

## REST API

All endpoints live under the `closehub/v1` namespace and require the `X-CloseHub-Key` header (or `closehub_key` query param as fallback). Authentication is handled by `CloseHub_REST_API::check_api_key()` using `hash_equals()`. The endpoints and their URLs are identical on a single site and on a multisite network — there is no separate namespace, key header, or admin page for multisite; behavior branches internally on `is_multisite()`.

| Method | Endpoint | Class method | Notes |
|--------|----------|--------------|-------|
| GET | `/ping` | `ping()` | Returns site name, URL, WP version, plugin version and `capabilities` (`seo_partial_update`: the SEO fields of `PUT /posts/{id}` are updated only when sent) |
| POST | `/posts` | `create_post()` | Creates a WP post; args: `title`, `content`, `excerpt`, `status` (`draft`/`publish`/`pending`/`future`), `date` (site local, `Y-m-d\TH:i:s`), `date_gmt` (UTC, wins over `date`), `categories`, `featured_image_url`, `seo_title`, `seo_description`, `seo_focus_keyword` |
| PUT | `/posts/{id}` | `update_post()` | Updates a WP post; same optional args as create (including `date`/`date_gmt`), all optional here; an omitted `seo_*` field keeps its stored value, an empty string clears it; `template` sets the page template slug (validated against `wp_get_theme()->get_page_templates( null, $post_type )`, `default`/`""` removes it) |
| GET | `/woocommerce/orders` | `get_woocommerce_orders()` | Returns order count, total sales, average order; args: `after`, `before`, `status` |
| GET | `/woocommerce/store-stats` | `get_woocommerce_store_stats()` | Best sellers, best customers (display name only, never the e-mail), new customers, orders by weekday × hour slot and unpaid orders (pending/failed/draft checkout) of a period; args: `after`, `before`, `top` (1–50, default 10). The maths lives in `CloseHub_WooCommerce_Stats` |
| GET | `/gravity-forms/forms` | `list_forms()` | Lists all forms with entry count |
| GET | `/gravity-forms/forms/{id}` | `get_form()` | Form details + last entry date |
| GET | `/gravity-forms/forms/{id}/entries` | `get_form_entries()` | Entry count for a date range |
| POST | `/elm-releases` | `create_elm_release()` | Creates an Easy License Manager release and updates the product's WooCommerce download file in one call; args: `product_id` or `product_sku` (one required), `version`, `changelog`, `zip_url`, optional `tested`, `requires`, `requires_php`, `upgrade_notice` |
| PUT | `/elm-releases/{id}` | `update_elm_release()` | Updates fields on an existing release (all optional; only given fields change) and, if `zip_url` is given, the release's product download file |

WooCommerce, Gravity Forms, and Easy License Manager endpoints return `503` with a clear message if those plugins are not active.

### Multisite behavior

Each public callback's business logic lives in a private `*_data()` method (e.g. `ping()` calls `get_ping_data()`). The callbacks don't call `rest_ensure_response()` directly — they go through `respond( $data_builder, $network_key = null )`:

- On a single site (`is_multisite() === false`): calls `$data_builder()` once and returns it via `rest_ensure_response()`, exactly like before multisite support existed. Response shape is unchanged.
- On a network (`is_multisite() === true`): calls `run_across_network( $data_builder, $network_key )`, which loops over `get_sites()`, does `switch_to_blog()` / `restore_current_blog()` around each call, and returns `{ "sites": [ { "site_id", "url", ...data or "error" }, ... ] }`. `$network_key` is only needed when `$data_builder()` returns a plain list rather than an associative array (e.g. `list_forms_data()` nests its result under `"forms"` per site instead of merging numeric keys into the entry).

This means `POST /posts` creates the post on every site of the network, `GET /woocommerce/orders` returns per-site order stats, etc. — the client always talks to the same URL and key; only the shape of a successful response differs (single object vs. `{ sites: [...] }`).

### Multisite behavior for MCP abilities

Abilities are wrapped at registration by `CloseHub_Network::execute()` / `permission()` (see each class's `ability()` helper). `CloseHub_Network::SCOPES` maps every ability id to a scope; unlisted abilities default to `targeted`. When adding an ability, add it to that map.

- `fanout`: read-only abilities only (never a write: a forgotten `site_ids` must not create one copy per site). Runs on every site (or `site_ids`), returns `{ "sites": [ { "site_id", "site_url", ...data | "error" } ] }`.
- `targeted`: requires `site_id` on multisite; returns the data with `site_id`/`site_url` merged in, or the `WP_Error`. Use for anything keyed by a post ID, file, or per-site setting.
- `once`: server-wide (plugin install/updates); runs once on the current site.

Ability callbacks stay single-site (`switch_to_blog()` is done by the wrapper); never fan out inside a callback. Capabilities are checked per site after switching. On a single site the wrapper is a pass-through.

Abilities registered by **other plugins** (`rank-math/*`, `wp-rocket/*`, `imagify/*`, `woocommerce/*`, `meta-box/*`…) are wrapped automatically on multisite by `CloseHub_Network::wrap_external_ability()`, hooked to `wp_register_ability_args`. They become `targeted`: `site_id` is added to the input schema, results are tagged with `site_id`/`site_url` (non-associative results go under `result`), and the output schema is widened to match. `closehub/`, `mcp-adapter/` and `core/` abilities are skipped; return `false` from the `closehub_network_wrap_ability` filter to opt another one out. A wrapped ability refuses to run (`closehub_plugin_inactive`) on a site where the plugin that defines its callback is neither active on that site nor network-active. Caveat: a plugin that caches its settings in memory per request (not via `get_option()`) can return the main site's values after `switch_to_blog()`; verify such abilities on a real network.

TranslatePress keeps one post for every language, so `CloseHub_TranslatePress` only manages languages and reports `language_urls`; everything WPML-specific (`language`/`translation_of` on create, link/unlink, `duplicate-post`, `missing_translation`) returns `closehub_translatepress_unsupported`. It reads the current site's `trp_settings` option instead of TranslatePress' in-memory settings, and `add-language` is refused on a switched site (`closehub_translatepress_other_site`). `CloseHub_Language_Abilities` uses WPML when both plugins are active. `list-string-translations` / `save-string-translations` read and write TranslatePress' dictionary tables through its own query component (`get_string_rows`, `insert_strings`, `update_strings`); a post's strings are the originals linked to it by `post_parent_id` in `trp_original_meta`, plus the strings captured on the last `render: true`. Many themes (Divi) render content outside `the_content`, so TranslatePress never writes that meta: `render` makes one loopback request per language with a single-use token (`closehub_trp_capture`, checked against a transient) and `CloseHub_TranslatePress::capture_strings()` records what TranslatePress parsed from the `trp_translateable_strings` filter into the `_closehub_trp_strings` post meta. Both are refused on a switched site because the query component builds table names from the first site's settings. Post slug translations are not covered: their API belongs to the paid SEO Pack add-on.

`CloseHub_Pattern_Abilities` has the same limit: `WP_Block_Patterns_Registry` is built once per request, so after `switch_to_blog()` it still holds the originating site's theme/core/plugin patterns. On another site the list returns synced (`wp_block`) patterns only, with a `notice`, and `get-theme-pattern` by slug returns `closehub_patterns_other_site`.

WPML is one of those plugins: it loads its settings and active languages once per request and does not reload them on `switch_to_blog()`. `CloseHub_WPML` therefore reads the switched site's own `icl_languages` table and `icl_sitepress_settings` option, refuses `add-language`/`set-default-language` (`closehub_wpml_other_site`) while WPML's in-memory state belongs to another site, and makes `duplicate-post` use its plain copy instead of WPML's duplication in that case.

## Key classes

### `CloseHub_API_Key` (`includes/class-api-key.php`)

Manages the `closehub_api_key` option. On a single-site install it lives in that site's `wp_options` — behavior is untouched from before multisite support. On a multisite network it lives in `wp_sitemeta` via `get_site_option()`/`update_site_option()`, so every site in the network reads and writes the exact same value; there is no separate per-site key on multisite.

- `maybe_generate()` — called on activation; only generates if no key exists yet
- `get()` — returns current key, generates one if missing
- `verify( $candidate )` — constant-time comparison via `hash_equals()`
- `regenerate()` — generates a new key and overwrites the old one; records the current user as the MCP acting user (`closehub_api_key_user`)
- `authenticate( $token )` / `get_user_id()` — MCP Bearer auth: returns the user the key acts as (last user to generate it, else the first administrator / super admin)

Key format: `chk_` + 48 hex characters (`bin2hex( random_bytes( 24 ) )`). The storage backend (`stored()`/`persist()`) is the only thing that branches on `is_multisite()`; all public methods are identical for both cases.

### `CloseHub_REST_API` (`includes/class-rest-api.php`)

Registers all routes on `rest_api_init`, same routes regardless of multisite. Every route uses `check_api_key` as its `permission_callback`. Input is sanitized via `sanitize_callback` in the route arg definitions, not inside the callbacks. See "Multisite behavior" above for how `respond()`/`run_across_network()` fan a callback out across the network.

### `CloseHub_Admin` (`includes/class-admin.php`)

On a single site, adds one page at **Settings → CloseHub** with two tabs: Settings (the API key, endpoint, MCP URL, acting user, Claude Team steps, and an Advanced OAuth section) and MCP log (`CloseHub_Request_Log_Admin`), `manage_options` capability required; the regenerate action uses a nonce (`closehub_regenerate_key`) and redirects with a `closehub_notice=regenerated` query param on success.

On multisite, the per-site Settings page is not registered at all — instead a **Network Admin → Settings → CloseHub** page is added (`manage_network_options` capability required), showing the single key shared by the whole network plus a table of every site in it. This avoids a non-super-admin site admin being able to view/regenerate the network-wide key. `register()` picks one branch or the other based on `is_multisite()`.

### MCP request log

`CloseHub_Request_Log` records one row per HTTP request to `/mcp/mcp-adapter-default-server` (method, tool, `site_id` argument, status, `isError`/JSON-RPC error message, duration, user, auth, IP, user agent, session). How the request authenticated comes from `CloseHub_OAuth::last_auth()`, set in `authenticate()`. Logging never changes the response and swallows its own errors. Retention: `closehub_mcp_log_retention_days` (default 30); disable with `closehub_mcp_log_enabled`. On a network a row is shown under its target `site_id` when there is one, otherwise under the site that received it (`SITE_EXPR`); the admin site filter, totals and top tables use the same rule. Request arguments and response bodies are never stored, only their summary. The table is dropped on uninstall.

### MCP discovery cache

`CloseHub_Discovery_Cache` stores the `result` of a successful `tools/list` or `server/discover` answer in a transient and replays it, with the new JSON-RPC `id`, for an identical request. The key covers the key generation (site option `closehub_mcp_discovery_generation`), a fingerprint (`CLOSEHUB_VERSION`, active plugins, network-active plugins, theme, registered tool count), blog, user, user locale, method, params, the `MCP-Protocol-Version`/`Mcp-Method`/`Mcp-Name` headers and, for session revisions, the negotiated version. Before serving it still runs the MCP route's own permission callback and, for session revisions (anything but 2026-07-28), the adapter's `HttpSessionValidator`; `server/discover` is only cached under 2026-07-28. Batches, notifications, other methods, errors and anonymous requests always go to the adapter. Responses carry `X-CloseHub-MCP-Cache: MISS|HIT`. `flush()` bumps the generation and runs on `activated_plugin`, `deactivated_plugin`, `switch_theme`, `upgrader_process_complete` and `active_plugins`/`active_sitewide_plugins` updates. TTL: `closehub_mcp_discovery_cache_ttl` (default 12 h); disable with `closehub_mcp_discovery_cache_enabled`. It only skips the adapter's request handling: WordPress loading, REST route registration and tool registration still run on every request.

## Conventions

- `defined( 'ABSPATH' ) || exit;` at the top of every file.
- No output buffering or `echo` outside the admin render method.
- All user-facing strings use `esc_html_e()` / `esc_html()` for output escaping.
- No direct `$wpdb` queries for anything with a WP/WooCommerce/GF API — uses those instead. The exception is `CloseHub_OAuth`'s three custom tables (`clients`/`codes`/`tokens`), which have no core API to route through; every query there is parameterized via `$wpdb->prepare()`.
- Classes are loaded manually; no PSR-4 autoloading at runtime.

## Adding a new endpoint

1. Put the business logic in a private `*_data()` method that returns `array|WP_Error`.
2. Add a `register_rest_route()` call inside `CloseHub_REST_API::register_routes()` with `'permission_callback' => [ $this, 'check_api_key' ]`.
3. Define `sanitize_callback` and `validate_callback` in the `args` array.
4. Wire the public callback through `$this->respond( fn() => $this->*_data( $request ) )` so it automatically works both on a single site and across a network — pass a string as the second argument only if `*_data()` returns a plain list rather than an associative array (see `list_forms()`).
5. Document it in the table above and in `readme.txt` (Available Endpoints section).

## CloseHub side (Laravel app)

The counterpart lives in `/Users/davidperez/Apps/app-closehub`. The WordPress integration is handled by:

- `app/Services/WordPress/WordPressClient.php` — publishes posts
- `app/Services/WordPress/WooCommerceClient.php` — fetches WooCommerce orders
- `app/Services/WordPress/GravityFormsClient.php` — lists forms and counts entries
- `app/Services/WordPress/WordPressAuth.php` — builds the authenticated HTTP client

Those classes currently use Basic Auth (username + app password) + WooCommerce consumer key/secret. They will need to be updated to send `X-CloseHub-Key` to the plugin endpoints instead.

### Cache purge (`closehub/clear-cache`)

`CloseHub_Site_Abilities::clear_cache()` dispatches to the first active entry of `cache_providers()`, a slug-keyed list (`label`, `is_active`, `purge`) passed through the `closehub_clear_cache_providers` filter. Two ship today, in this order: WP Rocket (`wp-rocket`, via `rocket_clean_domain()` / `rocket_clean_post()` / `rocket_clean_minify()`) and LiteSpeed Cache (`litespeed`, via the `litespeed_purge_all` / `litespeed_purge_post` actions). To support another cache plugin, add one entry whose `purge( $scope, $post_ids, $minify )` returns `{ cleared, post_ids, failed_post_ids?, minify_cleared? }` — the ability's input/output contract must not change. Always use the cache plugin's public API, never delete cache files directly. It purges the current blog only, like every other site ability.

Multisite caveats (WP Rocket):
- `rocket_clean_domain()` resolves the current blog's home URL and `rocket_clean_minify()` uses `get_current_blog_id()`, so both target the right site after `switch_to_blog()`.
- `rocket_clean_domain()` runs only once per request (it bails once `rocket_after_clean_domain` has fired), and both it and `rocket_clean_post()` return void while `rocket_is_importing()` is true. `purge_wp_rocket()` checks those conditions up front and reports `cleared: false` instead of reading void as success. A future network-wide fan-out would need a separate request per blog, or a WP Rocket API that allows it, to purge more than the first site.
- On a subdirectory network, the main site's cache folder (`cache/wp-rocket/<host>/`) contains the subsites' folders, and WP Rocket does not preserve them, so `scope=all` on the main site also purges every subsite. That's WP Rocket's behavior; we don't delete files ourselves to work around it.

LiteSpeed caveats:
- Purges are queued and sent to the web server as an `X-LiteSpeed-Purge` response header when the request ends, so `cleared: true` means "queued", not "confirmed". On a non-LiteSpeed server (or without QUIC.cloud) the header has no effect.
- `litespeed_purge_post` silently ignores posts whose status is not `publish`/`trash`/`private`/`draft`; `purge_litespeed()` reports those in `failed_post_ids`.
- There is no public action to clear only CSS/JS, so `minify_cleared` is `true` only with `scope=all` (`litespeed_purge_all` already includes CSS/JS).

### Product backorders (`closehub/set-product-backorders`)

`CloseHub_Site_Abilities::set_product_backorders()` changes only the WooCommerce backorders setting (`no` / `notify` / `yes`) of up to 500 products or variations per call, through `WC_Product::set_backorders()` + `save()`; stock, price and every other field are left alone. `dry_run` defaults to `true` and returns `would_change` rows without saving. An optional `sku` per item is compared with the real SKU and a mismatch is reported as an error, not changed. Each item returns `before`, `after` and `status` (`changed`, `unchanged`, `would_change`, `error`), plus `counts`. Changed products and their parents are purged through `clear_cache()` (scope `posts`). Needs `edit_products`. `get-post` on a product or variation returns `backorders`.

### SEO plugins

SEO title/description/focus keyword are written for every active plugin among Rank Math (`rank_math_*`), Yoast (`_yoast_wpseo_*`) and SEOPress (`_seopress_titles_title`, `_seopress_titles_desc`, `_seopress_analysis_target_kw`), and read back with that same precedence (`CloseHub_REST_API::cms_metadata()`). `closehub/set-post-noindex` writes only the first active one; SEOPress stores `_seopress_robots_index = 'yes'` for noindex and deletes the meta to clear it.

When changing a code path used by a registered MCP ability, update the ability schema and permission checks as needed so its behavior stays aligned with the REST endpoint.

## Release

The `.distignore` file controls what is excluded from the release `.zip`. `AGENTS.md`, `CLAUDE.md`, `phpstan.neon`, `composer.json`, and `composer.lock` are all excluded, but `vendor/` is not — `.github/workflows/deploy.yml` runs `composer install --no-dev` before packaging so it ships with only `wordpress/mcp-adapter` and its own runtime dependencies (`php-stubs/*` dev packages are stripped by `--no-dev`). The release artifact contains:

```
closehub-connector.php
uninstall.php
readme.txt
includes/
vendor/        (production dependencies only, see above)
```
