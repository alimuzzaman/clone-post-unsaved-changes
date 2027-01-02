# Clone Post with Unsaved Changes to a Draft

Adds a **Save As** button to the WordPress block editor that clones the current post or page — including unsaved changes — into a new draft and opens it.

- **Author:** [Alimuzzaman Alim](https://profiles.wordpress.org/alimuzzamanalim/)
- **Requires:** WordPress 6.6+ · PHP 7.4+
- **License:** GPL-2.0-or-later

> For the end-user description, installation, and FAQ, see [`readme.txt`](readme.txt) (the WordPress.org-formatted readme). This file is the developer guide.

## What it does

One click copies a supported Gutenberg post into a brand-new **draft** and opens it (in the current tab or a new tab) — the original is never touched. The plugin's authenticated REST endpoint (`POST /clone-post-unsaved-changes/v1/drafts`) copies saved core fields, taxonomies, and non-excluded post meta, then overlays supported unsaved block-editor changes.

- **Generic adapter:** Supports public, REST-enabled post types (configurable via `clone_post_unsaved_changes_supported_post_types`), excluding attachments, revisions, autosaves, trashed posts, and WooCommerce product variations. Copies core fields, taxonomies, featured-media ID, format, template, sticky state (for posts), and non-excluded saved post meta (preserving serialized values and backslashes).
- **Post meta contract:**
  - **Saved server-side meta:** All non-excluded `wp_postmeta` rows are copied by default (capturing ACF, Yoast SEO, Rank Math, theme settings, and classic Custom Fields). Core operational/adapter keys (`_edit_*`, `_wp_old_*`, `_wp_trash_meta_*`, `_oembed_*`, `_pingme`, `_encloseme`, `_elementor*`, `_wc_*`, `_product_*`, `_dp_*`, `_thumbnail_id`, `_wp_page_template`, etc.) are excluded automatically. Customize via `clone_post_unsaved_changes_excluded_meta_keys` (supports `*` wildcards), narrow explicitly via `clone_post_unsaved_changes_allowed_meta_keys`, or revert to REST-only saved meta with `add_filter( 'clone_post_unsaved_changes_copy_all_saved_meta', '__return_false' )`.
  - **Unsaved client-sent meta:** Strictly allowlisted to registered `show_in_rest` keys with `edit_post_meta` capability checks and `sanitize_meta()`. Only changed keys are transmitted from the editor.
- **Custom database tables:** Unknown tables are never guessed blindly. Built-in adapters automatically copy **Meta Box Custom Tables** (`MB_Custom_Table_API`), **ACF Custom Database Tables**, and **The Events Calendar** v6+ (`tribe_events`) when active, and bespoke tables can be registered declaratively via `clone_post_unsaved_changes_custom_tables` (with automatic rollback on failure).
- **Elementor adapter:** Verified `4.2`–`4.4` `wp-page` and `wp-post` documents use a separate adapter that mirrors persistent defaults, captures the unsaved container snapshot before any save, verifies persisted payload + CSS, and fingerprints the source before and after.
- **WooCommerce adapter:** Uses WooCommerce's native `WC_Admin_Duplicate_Product` workflow for `product` posts when invoked via a block-editor integration.

## Developer Hooks

| Hook | Type | Purpose |
|---|---|---|
| `clone_post_unsaved_changes_excluded_meta_keys` | Filter | Add exact or wildcard (`*`) meta keys to exclude from cloning |
| `clone_post_unsaved_changes_excluded_taxonomies` | Filter | Add exact or wildcard (`*`) taxonomy slugs to exclude from cloning (`post_format` and Polylang's `post_translations` are excluded by default) |
| `clone_post_unsaved_changes_allowed_meta_keys` | Filter | Narrow cloning to an explicit meta-key allowlist |
| `clone_post_unsaved_changes_copy_all_saved_meta` | Filter | Return `false` to restrict saved meta copying to `show_in_rest` keys only |
| `clone_post_unsaved_changes_supported_post_types` | Filter | Explicitly allow/restrict REST-enabled post types |
| `clone_post_unsaved_changes_draft_args` | Filter | Modify `wp_insert_post()` arguments before insert (`post_type` and `post_status = 'draft'` remain enforced) |
| `clone_post_unsaved_changes_custom_tables` | Filter | Register bespoke `$wpdb` custom tables to clone with rollback cleanup |
| `clone_post_unsaved_changes_enable_metabox_custom_tables` | Filter | Toggle automatic Meta Box custom-table row cloning (default `true`) |
| `clone_post_unsaved_changes_enable_acf_custom_tables` | Filter | Toggle automatic ACF custom-table field cloning (default `true`) |
| `clone_post_unsaved_changes_enable_tec_custom_tables` | Filter | Toggle automatic The Events Calendar v6+ table sync on `tribe_events` (default `true`) |
| `clone_post_unsaved_changes_acf_group_uses_custom_table` | Filter | Control whether an ACF field group uses custom database tables (`$uses_custom_table, $group, $source`) |
| `clone_post_unsaved_changes_clone_custom_data` | Filter | Run custom cloning logic inside the draft rollback boundary (return `WP_Error` to roll back) |
| `clone_post_unsaved_changes_after_clone` | Action | Fires after a draft and its custom data have been cloned (`$target_id, $source, $valid, $adapter`) |
| `clone_post_unsaved_changes_elementor_version_supported` | Filter | Override the verified Elementor version check (runtime API checks still apply) |

### Example: Registering a Custom Database Table

```php
add_filter(
	'clone_post_unsaved_changes_custom_tables',
	function ( $tables, $source ) {
		if ( 'my_cpt' === $source->post_type ) {
			$tables[] = array(
				'table'           => 'my_custom_fields', // auto-prefixed with $wpdb->prefix
				'post_id_column'  => 'post_id',
				'primary_key'     => 'id',
				'exclude_columns' => array( 'created_at' ),
			);
		}
		return $tables;
	},
	10,
	2
);
```

## Development

```bash
pnpm install       # install dependencies
pnpm start         # development build, watch mode
pnpm build         # one-off production build
pnpm typecheck     # tsc --noEmit (strict type checking)
pnpm lint:js       # eslint via wp-scripts
pnpm lint:pkg-json # validate package.json via wp-scripts
pnpm test:unit     # run JS (node:test) & PHP CLI offline unit tests
pnpm test:unit:js  # run JS unit tests only
pnpm test:unit:php # run PHP CLI unit tests only
pnpm plugin-zip    # build a distributable plugin zip
```

> **Always run `pnpm build` after editing `src/`** — the PHP loads the compiled `build/` output, not `src/`. `build/` is gitignored, so it must be produced wherever the plugin is packaged/deployed.

## Architecture

```
clone-post-unsaved-changes.php  Entry point: asset enqueueing & screen eligibility hints.
uninstall.php                   Cleans up idempotency options and scheduled cron hooks.
includes/
  rest-controller.php           Authenticated POST /clone-post-unsaved-changes/v1/drafts endpoint,
                                idempotency, saved/overlay meta engine, Elementor & Woo adapters.
  list-actions.php              "Copy to new draft" row, bulk and admin bar actions for saved posts.
  abilities.php                 Abilities API: `clone-post-unsaved-changes/copy-post`.
  cli.php                       WP-CLI command `wp clone-post-unsaved-changes copy`.
  site-health.php               Site Health info section (versions, feature availability, record count).
  custom-tables.php             Meta Box, ACF custom-table, TEC v6+, and declarative $wpdb table cloning + rollback.
tests/
  unit/                         Offline JS (`node:test`) and PHP CLI unit suites.
  contract/                     WP-CLI database/REST contract suite.
  e2e/                          Playwright block-editor, Elementor & post-list specs.
assets/
  elementor-editor.js           Elementor Save As modal & snapshot capture.
  elementor-editor.css          Elementor Save As button & modal styles.
src/
  index.tsx                     Entry point — registers the editor plugin.
  types.ts                      Shared request/response/config types.
  title.ts                      Smart "(Copy)" / "(Copy 2)" title builder.
  preferences.ts                WordPress core/preferences sync with localStorage fallback.
  api/payload.ts                Constrained unsaved editor overlay, meta diffing & preflight.
  api/draft.ts                  Plugin REST client: createDraftCopy, openDraft, quickCopy.
  hooks/useToolbarSlot.ts       MutationObserver portal slot in `.editor-header__settings`.
  components/
    SaveAsModal.tsx             Form dialog (title, open-in-new-tab, don't-ask, visibility).
    SaveAsPlugin.tsx            Orchestration: buttons, ⋮ menu, Command Palette, shortcut, guards.
```

## Internationalization

All user-facing strings use `__`/`sprintf` from `@wordpress/i18n` (JS) and `__()`, etc. (PHP) with the `clone-post-unsaved-changes` text domain, wired via `wp_set_script_translations()`.

## License

[GPL-2.0-or-later](LICENSE)
