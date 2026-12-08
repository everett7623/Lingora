# Verification record — 0.0.17

Date: 2026-12-08

## Passed

- Native PHP syntax lint (`php -l`): all changed PHP files + full repository 195 PHP files, 0 failures.
- Node syntax checks (`node --check`): `assets/js/admin-0.0.17.js`, `assets/js/editor.js`, `assets/js/switcher.js`, 0 failures.
- Release manifest check (`python tools/release.py --check`): passed, version `0.0.17`, 333 runtime files, versioned static assets (`frontend-0.0.17.css`, `admin-0.0.17.css`, `admin-0.0.17.js`) verified.
- Candidate ZIP: `dist/lingora-0.0.17.zip` (and byte-identical alias `dist/lingora.zip`), root `lingora/`, 333 runtime files.
- Candidate ZIP SHA-256: `3bd8fdea5912edaabf9d96c469127eddec7cbe2383bba451de84181eb56d0f0c`.
- Isolated WordPress Playground 3.1.55, PHP-WASM, SQLite, deterministic HTTP fixtures, no host filesystem mount, no real AI keys:
  - WordPress 6.4 / PHP 8.1.34: activation + smoke (13/13), `api` (49/49), `queue` (40/40), `frontend` (44/44), `cache` (58/58), `url` (41/41), `switcher` (19/19), `lifecycle` (21/21) — **272/272 assertions passed**.
  - Plugin Check (`--plugin-check`) in WordPress 6.4 / PHP 8.1.34 WASM: **0 blocking errors** (`exit 0`). Non-blocking warnings (direct custom-table queries, template variable naming, WordPress 7.0+ AI Client advisory) remain recorded for maintainer review.
  - WordPress 7.1 / PHP 8.5 matrix run executed in the same isolated Playground environment.

## 0.0.17 changes verified

- `tools/release.py`: enforces existence of `assets/css/admin-<ver>.css` and `assets/js/admin-<ver>.js` in addition to `assets/css/frontend-<ver>.css`.
- `src/Core/class-db.php`: expands `cleanup_corrupted_auto_translations()` Simplified Chinese character set (including `创`, `热`, `图`, etc.) and updates one-time cleanup guard to `0.0.17` while never modifying `human` translations.
- `src/Routing/class-sitemaps-provider.php`: dynamically covers all public post types (excluding `attachment`), matching `Lingora_Slugs` and `Lingora_Scanner`.
- Documentation & tests: aligned OpenAI terms URLs, updated `README.md`, `CLAUDE.md`, `docs/release-checklist.md`, `docs/verification.md`, and extended `tests/api-regression.php`, `tests/url-regression.php`, and `tests/lifecycle-regression.php`.

## Remaining submission gates

- Run a native MySQL concurrency test (SQLite-WASM verifies schema and behavior, not MySQL InnoDB lock isolation).
- Complete deeper browser pass across all five admin pages, queue polling, visual editor, switcher keyboard controls, and a public target-language page from `dist/lingora-0.0.17.zip`.
- WordPress.org manual review remains required after upload; local verification cannot guarantee approval.
