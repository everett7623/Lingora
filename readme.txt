=== Lingora ===
Contributors: everettlabs
Tags: translation, multilingual, ai, language, i18n
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.0.17
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-assisted multilingual engine for WordPress. Translate public site content without duplicating posts.

== Description ==

Lingora keeps one set of WordPress posts and pages, adds directory or query language URLs, and stores translations in its own dictionary tables. It supports rendered HTML text, selected attributes, gettext strings, public slugs, language switchers, hreflang, translated search, optional WooCommerce links, a visual editor, a resumable scanner, and a bounded retry queue.

This release supports single-site WordPress installations. Network activation is rejected until Multisite data isolation is implemented.

= What it does =

* Directory URLs such as `/de/` and `/fr/about/`, or query URLs such as `?lang=de`
* Rendered HTML text and selected public presentation attributes
* Source strings and translations in custom database tables
* Optional automatic, on-the-fly, manual, and background translation
* Public post/page slug translation with normalized hierarchical URLs
* Header and floating language switchers, shortcode `[lingora_switcher]`, widget, and menu injection
* hreflang, canonical URLs, multilingual sitemaps, and translated search
* Administrator visual editor with exact stored string IDs
* Resumable public-content scanning and queue status in the dashboard
* Translated page cache: fully translated target-language pages are served to anonymous visitors without re-rendering, and are never cached while translations are still pending

= Performance =

Visitors never wait for an AI provider by default. Missing strings are queued and processed in the background right after the page is sent; translations are stored once and reused on every later view. Fully translated pages are cached for up to 10 hours and invalidated automatically when content, menus, themes, settings, or translations change. When a page cache plugin is installed (`WP_CACHE`), Lingora leaves page caching to it and marks incomplete pages with `DONOTCACHEPAGE` so they are not cached half-translated.

Draft, private, password-protected, authenticated, admin, REST, AJAX, preview, feed, search, account, cart, and checkout output is excluded from shared collection. Dynamic blocks and shortcodes are not executed by the scanner.

== External services ==

Lingora contacts an AI provider only after an administrator explicitly checks the consent box on the AI Connection screen. When enabled, the selected provider receives public page text, selected attributes, optional public post slugs, the target language, the requested model, and translation instructions. Requests can happen when an administrator tests the connection, reads model names, requests a manual translation, fills missing strings, or enables automatic/background translation. Lingora does not intentionally send drafts, private/password-protected content, administrator pages, authenticated output, or account/cart/checkout pages.

AI providers may charge separately and may process or retain submitted content under their own terms. Review the provider's current terms and privacy policy before enabling it. Qwen (DashScope), SiliconFlow, Dots AI, Sub2API, and custom gateways are administrator-selected services without project-verified legal URLs in this release; confirm their policies before use.

* OpenAI (Chat Completions & Responses API): [terms](https://openai.com/policies/business-terms/) and [privacy](https://openai.com/policies/privacy-policy/)
* Anthropic: [terms](https://www.anthropic.com/legal/commercial-terms) and [privacy](https://www.anthropic.com/legal/privacy)
* DeepSeek: [terms](https://cdn.deepseek.com/policies/zh-CN/deepseek-terms-of-use.html) and [privacy](https://cdn.deepseek.com/policies/zh-CN/deepseek-privacy-policy.html)
* Google Gemini API: [terms](https://ai.google.dev/gemini-api/terms) and [privacy](https://policies.google.com/privacy)
* xAI: [terms](https://x.ai/legal/terms-of-service-enterprise) and [privacy](https://x.ai/legal/privacy-policy)
* OpenRouter: [terms](https://openrouter.ai/terms) and [privacy](https://openrouter.ai/privacy)

Translation data, source strings, queue state, cached anonymous translated pages, and provider settings are stored in WordPress. API keys are masked in REST responses. The optional `lingora_lang` cookie stores the selected language for 30 days. Uninstalling removes Lingora tables, options, credentials, and scheduled jobs; deactivation keeps settings and translations.

== Installation ==

1. Copy the `Lingora` folder into `wp-content/plugins/`.
2. Activate Lingora.
3. Open Lingora → AI 接口, select a provider, review the service links, and explicitly check the consent box before testing or sending content.
4. Add at least one enabled non-default language.
5. Scan public content or visit a target-language URL, then use the visual editor from the admin bar.

== Frequently asked questions ==

= Does Lingora create translated posts? =
No. It keeps one set of public posts and stores translations in dictionary tables.

= Is a page translated again on every visit? =
No. Each string is sent to the AI provider once and stored in the dictionary; later views reuse it. Once a target-language page has no pending strings, Lingora caches the finished HTML for anonymous visitors, so repeat views skip both theme rendering and translation.

= Does adding an API key send my content? =
No. AI network requests require explicit consent. When enabled, selected public content is sent to the configured provider.

= Why is a page not translated? =
Check that the language is enabled, the page is public, the URL is not excluded, consent and credentials are valid, and the queue has not failed. The dashboard reports pending, delayed, claimed, and failed work.

= Does Lingora support Multisite? =
No. This release is for single-site installations.

== Changelog ==

= 0.0.17 =
* Enforce versioned admin CSS and JS filename checks (`admin-<ver>.css`, `admin-<ver>.js`) in `tools/release.py` alongside `frontend-<ver>.css`.
* Expand the one-time safe auto-translation cleanup character set so remaining untranslated Simplified Chinese `zh-tw` auto rows are cleared and re-translated without touching `human` translations.
* Include all public custom post types (excluding attachments) in the multilingual sitemap provider to match slug routing and the content scanner.
* Align OpenAI terms links, update project documentation (`README.md`, `CLAUDE.md`, `docs/release-checklist.md`, `docs/verification.md`), and extend lifecycle uninstall assertions to cover `lingora_cleanup_version`.

= 0.0.16 =
* Narrow the admin left sidebar (`184px`) and tighten main padding to give the right workspace more room.
* Set fixed column proportions on the Strings table and prevent action buttons (`保存` / `AI 翻译`) from wrapping vertically.

= 0.0.15 =
* Use versioned admin CSS/JS filenames (`admin-0.0.15.css`, `admin-0.0.15.js`) so CDN/cache layers that strip `?ver=` query parameters cannot serve stale admin scripts or styles.
* Move `#lingora-toast` to the bottom of the admin main container as well, so feedback never appears out of view at the top of the page.

= 0.0.14 =
* Enqueue admin styles after WordPress core `forms` and raise specificity (with an inline guard) so disabled `<select>` dropdowns never tile the chevron icon on any admin screen (AI Connection, Languages, Settings) even behind aggressive CSS caches.

= 0.0.13 =
* Move AI connection test, model fetch, and save feedback directly below the action buttons on the AI Connection screen.
* Fix disabled `<select>` dropdowns tiling WordPress core's chevron background icon while requests are in flight.

= 0.0.12 =
* Switch batch translation input from numbered plain text (`1. ...`) to a strict JSON array, eliminating leaked numbering prefixes (`1. `, `2. `, `4. `) in translated text and headings, with defensive prefix stripping and resilient JSON extraction.
* Strengthen Traditional Chinese (`zh-tw` / `zh-hant` / `zh-hk`) and Simplified Chinese (`zh`) translation prompts so Simplified Chinese text is always converted to Traditional Chinese instead of returned unchanged.
* Add OpenAI Responses API (`/v1/responses`) protocol support (preset and automatic detection for gateway/custom `/responses` endpoints), skip reasoning/thinking blocks when reading responses, and raise Anthropic `max_tokens` to 8192.
* Add OpenRouter, Qwen (DashScope), and SiliconFlow provider presets.
* One-time safe upgrade cleanup removes corrupted `auto` translations with leaked numeric prefixes and untranslated Simplified Chinese `zh-tw` auto rows (never modifying `human` translations) and invalidates the page cache.

= 0.0.11 =
* Add a translated page cache for anonymous visitors, with automatic invalidation and page-cache plugin compatibility (`DONOTCACHEPAGE` while translations are pending). Visitors with cart, session, or login cookies are never served cached pages; sites can add cookie prefixes with the `lingora_page_cache_bypass_cookies` filter.
* Synchronous on-the-fly AI translation is now off by default and is turned off once on upgrade; missing strings go to the background queue, which starts right after the page is sent.
* The background queue now processes several batches per run within a time budget and reschedules itself instead of handling only 12 strings every 5 minutes.
* Batch translation requests are split by text size so long paragraphs no longer truncate the model's JSON response.
* Far fewer database queries on target-language pages: batched string inserts and queueing, request-level lookup caching, one gettext preload per request, and no slug lookups for numeric URL segments.
* Scanned text now goes through the same typography filters as the front end, so pre-translated strings match rendered pages; published posts are pre-translated right away.
* Gettext output that is already translated is no longer collected again as new source text.
* Exclusion paths starting with `/` match whole path segments, so `/feed` no longer excludes pages such as `/feedback/`.
* Requests carrying commenter or post-password cookies are never collected into the shared dictionary or cached.
* Fix an infinite 301 redirect on the target-language home page (`/de/` → `/de/`) when the site uses a static front page.
* Fix inline `<script>`/`<style>` content and JSON-LD losing closing-tag text such as `"</div>"` on translated pages.
* Translated pages no longer contain a stray `<?xml encoding="UTF-8">` line, and keep UTF-8 text instead of HTML entities (non-Latin pages are up to about 2.7× smaller).

= 0.0.10 =
* Use a versioned frontend CSS filename so themes removing query parameters cannot reuse cached styles from older releases.

= 0.0.9 =
* Replace simulated flags with bundled SVG country flags and support regional language codes.
* Fix theme navigation styles hiding language labels, dropdown positioning, and footer initialization.
* Improve the searchable admin language picker, keyboard focus, and legacy flag records.
* Update asset versions and ship the complete flag resources and license in the installation ZIP.

= 0.0.8 =
* Fix language prefix stripping on root (non-subdirectory) installs; language pages no longer 404.
* Restore translated URLs for all public custom post types, not only posts, pages, and products.
* Skip withdrawn or private sources when reverse-mapping translated slugs and make collisions deterministic.
* Show provider error messages without double-encoded entities.

= 0.0.7 =
* Protect human translations from automatic queue writes and add token-guarded retries with visible failures.
* Add resumable public-content scanning, privacy boundaries, explicit AI consent, and async job status.
* Harden URL routing, language validation, slug normalization, REST input validation, and provider endpoint safety.
* Add isolated WordPress regression tooling, external-service documentation, and reproducible release manifests.

= 0.0.6 =
* Language URL examples follow the site's default and first target language.
* Chinese admin navigation and strings status filters.

= 0.0.1 =
* Initial multilingual URL, provider, editor, switcher, gettext, slug, sitemap, search, and WooCommerce implementation.
