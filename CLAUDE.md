# CLAUDE.md

## Project

Lingora is an AI-assisted WordPress multilingual plugin for WordPress 6.4+ and PHP 8.1+. It is a single-site plugin: network activation is rejected until a separate Multisite data-isolation design exists.

Production has no asset build and no runtime dependency manager. PHP, CSS, and JavaScript are loaded from the plugin source. Development-only Node tooling, tests, and documentation are excluded from the release ZIP.

## Source layout

- `lingora.php` is the plugin entry point; it only loads `src/bootstrap.php`.
- `src/bootstrap.php` explicitly requires every runtime class in dependency order (no autoloader). `Lingora_Sitemap` still loads `src/Routing/class-sitemaps-provider.php` on demand because it extends a core sitemap class.
- `src/` groups the classes by responsibility: `Core`, `Support`, `Admin`, `AI`, `Translation`, `Language`, `Routing`, `Frontend`, `Rest`, and `Integration`. Class names are unchanged (`Lingora_*`, one `class-*.php` file each).
- `src/Core/class-plugin.php` constructs every service.
- `src/Support/class-text.php` provides UTF-8 length/substr fallbacks when `mbstring` is unavailable.
- `src/Support/class-content.php` is the shared public-content boundary.
- `src/Core/class-db.php` owns the four custom tables, idempotent schema migrations, and the request-level lookup memo (cleared on every write).
- `src/Translation/class-translator.php` owns dictionary lookup, the optional synchronous on-the-fly path, queue claims, retries, and AI consent checks.
- `src/Frontend/class-page-cache.php` owns the translated page cache and its global version token.
- `src/Translation/class-scanner.php` owns the resumable public-post scanner.
- `src/Routing/class-rewrite.php` owns language detection and URL conversion.
- `src/Admin/class-admin.php` and `templates/admin/` contain the five-page admin shell; `assets/` contains the versioned admin script/styles (`assets/js/admin-<version>.js`, `assets/css/admin-<version>.css`), editor and switcher scripts, the versioned frontend styles (`assets/css/frontend-<version>.css`), and the bundled `assets/vendor/flag-icons/` SVGs.

The plugin does not duplicate posts. `{prefix}lingora_strings` stores original text keyed by `hash + context`; `{prefix}lingora_translations` stores per-language `auto` or `human` rows; `{prefix}lingora_queue` stores token-claimed background work; `{prefix}lingora_pages` stores compressed finished HTML of target-language pages, one row per URL, language and device. Do not change the hash algorithm without a migration.

## Security and privacy invariants

- AI network requests require both explicit `lingora_settings.ai_consent === true` and valid credentials.
- HTTP uses WordPress safe HTTP functions, HTTPS endpoints, no credentials/query/fragment in the configured authority, zero redirects, bounded response size, and redacted errors.
- Human translations cannot be overwritten by automatic writes, including an in-flight AI response. Queue claims are token and lease fenced.
- Shared collection accepts public published unprotected content only. It excludes admin/REST/AJAX/cron/preview/search/feed/commerce/authenticated requests and dynamic shortcode output.
- When a source becomes private or is deleted, pending work is removed while existing dictionary rows stay available for controlled data retention; source visibility blocks further lookup, AI, and public output.
- API keys never appear in frontend data and are masked in bootstrap responses.
- Visitor requests do not call AI unless the administrator explicitly enables `translate_on_fly` (off by default). Missing strings are batch-queued, and the queue is kicked at `shutdown` after the page has been sent.
- The page cache stores only anonymous, query-free, public GET responses with HTTP 200 and no foreign `Set-Cookie`, and only when no translation work is pending. Commenter and post-password cookies block both collection and caching; cart, session and leftover login cookies (`wordpress_`, `wp-settings-`, `woocommerce_`, `wp_woocommerce_session_`, `edd_`, `PHPSESSID`, extendable via `lingora_page_cache_bypass_cookies`) bypass the cache. Pages with pending work define `DONOTCACHEPAGE` and send no-cache headers so external caches never freeze half-translated output. Any translation write, public content change, or relevant option change rotates the version token via direct SQL (safe inside output-buffer callbacks).

## Lifecycle

`plugins_loaded` calls `Lingora_Plugin::boot()`. Rewrite detection is registered immediately so URL prefixes are removed before WordPress parses the request. Remaining services register at `init` priority 0 after options/database migration and textdomain loading. The boot and initialize methods are idempotent.

Queue statuses are `pending`, `delayed`, `claimed`, and terminal `failed`; manual work is counted separately. A worker run processes up to 8 claims of 12 rows within a 20-second budget (25 seconds shared per request), splits batches at 4000 bytes of source text, releases unprocessed claims, and reschedules `lingora_run_queue` while work remains. `GET /lingora/v1/jobs` returns `queue`, `scan`, and `stats`. `/scan`, `/queue`, and `/missing` return HTTP 202 and do not claim that translation has completed.

Scanner state is persisted in `lingora_scan_state`, bounded to 20 posts per cron step, guarded by a stale lease, and idempotent on repeated triggers. Scanned fragments pass through the same typography filters as the front end (`wptexturize`, `convert_chars`, `wpautop` for classic content, `capital_P_dangit`, `convert_smilies`) so hashes match rendered text; publishing a public post schedules `lingora_scan_post` for that post. Slug link generation never calls AI synchronously; it reads stored normalized slugs and queues public missing slugs.

## Verification

Native checks:

```sh
php -l src/Module/class-xxx.php
node --check assets/js/admin-0.0.17.js
node --check assets/js/editor.js
node --check assets/js/switcher.js
python tools/release.py --check
```

Isolated runtime checks use official `@wp-playground/cli` 3.1.55 in OS temp storage, WASM PHP, SQLite, copied plugin files, and deterministic offline HTTP fixtures:

```sh
npm run sandbox:setup
node tools/playground.mjs --wp=6.4 --php=8.1 --php-file=tests/frontend-regression.php --php-file=tests/url-regression.php --php-file=tests/api-regression.php --php-file=tests/queue-regression.php --php-file=tests/cache-regression.php
node tools/playground.mjs --wp=6.4 --php=8.1 --plugin-check
python tools/release.py --output dist/lingora-0.0.17.zip
```

The runner has no host filesystem mount, no real API keys, and no real AI calls. Plugin Check runs in the sandbox and produces a report; its static findings still require maintainer review and do not guarantee WordPress.org approval. See `docs/development.md`, `docs/release-checklist.md`, and `docs/external-services.md`.

## Coding rules

Use WordPress naming, ABSPATH guards, late escaping, prepared values, static table helpers, nonce/capability checks, Chinese source strings in the `lingora` text domain, and `wp.i18n` for JavaScript. Never add remote scripts or fonts. Do not add network activation, telemetry, promotional links, or arbitrary remote code.
