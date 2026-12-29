# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A WordPress plugin (**"Clone Post with Unsaved Changes to a Draft"**, slug/text-domain `clone-post-unsaved-changes`) that adds a **"Save As"** button to the Gutenberg block editor (plus a verified Elementor `4.2`–`4.4` adapter and a server-side WooCommerce adapter). Clicking it clones the current post/page — including unsaved edits — into a new **draft** via a dedicated authenticated REST endpoint (`POST /clone-post-unsaved-changes/v1/drafts`), then opens the new draft in the current or a new tab. The action is exposed in the header toolbar, the post sidebar, the editor's ⋮ (Options) menu, and the Command Palette (`Ctrl/⌘ + K`).

## Commands

```bash
pnpm build         # one-off production build via @wordpress/scripts
pnpm start         # watch mode for development
pnpm typecheck     # tsc --noEmit (strict type checking)
pnpm lint:js       # eslint via wp-scripts
pnpm lint:pkg-json # validate package.json via wp-scripts
pnpm test:unit     # run offline JS & PHP unit test suites
pnpm test:unit:js  # run Node unit tests (`node:test`)
pnpm test:unit:php # run PHP CLI unit tests
pnpm format        # prettier via wp-scripts
pnpm plugin-zip    # build a distributable plugin zip
```

A `pnpm-lock.yaml` is committed; use `pnpm`.

## Architecture

1. **`clone-post-unsaved-changes.php`** — Plugin entry point. Requires `includes/custom-tables.php`, `includes/rest-controller.php`, `includes/cli.php` (the `wp clone-post-unsaved-changes copy` WP-CLI command), `includes/abilities.php` (the `clone-post-unsaved-changes/copy-post` ability for the WordPress Abilities API), `includes/site-health.php` (a Site Health info section) and `includes/list-actions.php` (the "Copy to new draft" row action and "Copy to new drafts" bulk action on post list screens, the front-end admin bar link and the Classic Editor Publish box link, all gated by the `clone_post_unsaved_changes_enable_copy_actions` filter, which copy the saved post through `clone_post_unsaved_changes_run_clone()`). On `enqueue_block_editor_assets` it loads `build/index.js` (reading `build/index.asset.php`), passes server-side eligibility hints (`clonePostUnsavedChangesConfig`), and wires JS translations via `wp_set_script_translations()`. Also enqueues `assets/elementor-editor.{js,css}` on verified Elementor `4.2`–`4.4` `wp-post`/`wp-page` screens.
2. **`uninstall.php`** — Removes `clone_post_unsaved_changes_*` idempotency options and copy-notice transients, and clears `clone_post_unsaved_changes_expire_idempotency` cron events on plugin deletion.
3. **`includes/rest-controller.php`** — Registers `POST /clone-post-unsaved-changes/v1/drafts` with capability checks, user-scoped request-ID idempotency (short in-progress TTL + 24h retention, expired records removed by per-record cron and by `clone_post_unsaved_changes_sweep_expired_idempotency()` after each successful copy), Yoast-style saved meta copying (`maybe_unserialize` + `wp_slash` + wildcard excludelist) paired with strict REST-only client meta overlay validation, Elementor `4.2`–`4.4` document/CSS adapter, WooCommerce native duplicate adapter, and PHP lifecycle hooks.
4. **`includes/custom-tables.php`** — Copies custom-table data inside the draft rollback boundary: built-in Meta Box (`MB_Custom_Table_API`), ACF Custom Database Tables, and The Events Calendar v6+ (`tribe_events`) adapters, declarative `clone_post_unsaved_changes_custom_tables` registry (with toggle/group filters `enable_*_custom_tables`, `acf_group_uses_custom_table`), and `clone_post_unsaved_changes_clone_custom_data` filter. Also remember `clone_post_unsaved_changes_excluded_taxonomies` in `rest-controller.php`.
5. **`src/`** — Block editor UI in TypeScript/TSX:
   - `index.tsx` — entry; `registerPlugin('clone-post-unsaved-changes', …)`.
   - `types.ts` — shared request/response/config types.
   - `title.ts` — smart `(Copy)` / `(Copy 2)` title builder.
   - `preferences.ts` — `core/preferences` sync with `localStorage` fallback & migration.
   - `api/payload.ts` — constrained unsaved overlay, dirty-meta diffing, non-inherited core field reporting.
   - `api/draft.ts` — REST client (`createDraftCopy`, `openDraft`, `redirectToEditor`, `quickCopy` with in-flight guard).
   - `hooks/useToolbarSlot.ts` — `MutationObserver`-backed portal container in `.editor-header__settings`.
   - `components/SaveAsModal.tsx` — form dialog (Enter submit, auto-focus, title, open-in-new-tab, don't-ask, visibility, clickable Open draft link).
   - `components/SaveAsPlugin.tsx` — orchestration: eligibility guards, buttons, ⋮ menu, Command Palette command, shortcut, and dialog state.
6. **`tests/`** — Offline unit suites (`tests/unit/js/unit.test.mjs`, `tests/unit/php/run.php`), WP-CLI database/REST contract runner (`tests/contract/run.php`, `tests/fixtures/clone-contract-fixtures.php`), and Playwright E2E specs (`tests/e2e/*.spec.ts`).
7. **Build pipeline** — `@wordpress/scripts` with **no custom webpack config**: auto-detects `src/index.tsx` and emits `build/index.js` + `build/index.asset.php`. **Always run `pnpm build` after editing `src/` — PHP loads `build/`, not `src/`.** Run `pnpm typecheck` separately because Babel strips types at build time.

## Conventions / gotchas

- **Text domain must equal the slug** (`clone-post-unsaved-changes`) for WordPress.org language packs.
- **`build/` and `node_modules/` are gitignored** — `build/` must be produced wherever the plugin is packaged/deployed.
- **WordPress's generated types for `PluginPostStatusInfo` / `PluginMoreMenuItem` are incomplete**, so `SaveAsPlugin.tsx` re-types them locally with a documented cast.
- Always preserve the **two-tier meta security model**: server-side saved meta uses the wildcard excludelist (with optional narrowing allowlist), while client-supplied `$edited['meta']` MUST remain strictly `show_in_rest` + `current_user_can('edit_post_meta')` + `sanitize_meta()`.
- The ⋮ menu item and Command Palette command always remain available on eligible posts even when both buttons are hidden.
