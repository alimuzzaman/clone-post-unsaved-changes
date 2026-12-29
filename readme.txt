=== Clone Post with Unsaved Changes to a Draft ===
Contributors: alimuzzamanalim
Tags: duplicate post, duplicate page, clone, copy, draft
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Duplicate or clone any post or page into a new draft — including unsaved changes — in one click, right from the block editor.

== Description ==

**Clone Post with Unsaved Changes to a Draft** adds a **Save As** button to the WordPress block editor. One click copies the post you are editing — including its unsaved changes — into a brand-new draft and opens it, so you can branch, version, or template your content without manually duplicating anything.

It works with supported Gutenberg posts, pages, and public REST-enabled custom post types. The plugin copies saved core fields, registered taxonomies, and non-excluded post meta (preserving serialized data and custom fields from plugins like ACF, Yoast SEO, and Rank Math), then applies supported unsaved block-editor changes. Copies are always drafts. Elementor 4.2 to 4.4 post/page documents have a separate version-gated adapter that mirrors Elementor's persistent document defaults, captures the unsaved editor snapshot before any save, verifies that Elementor persisted the complete snapshot, and writes it only to the new draft; other versions and document types fail closed. WooCommerce products use WooCommerce's native duplicate workflow only when a block-editor integration invokes the server adapter; classic Woo product screens, product variations, and unsaved Woo-specific fields remain outside this contract. Meta Box Custom Tables and ACF Custom Database Tables are copied via their native APIs when installed, and developers can register bespoke custom tables or lifecycle hooks via filters.

= Features =

* **Save As button** in the editor header, next to the native *Save* button.
* Optionally add a **Save As** button to the post sidebar from the dialog (hidden by default to keep the sidebar clutter-free), plus always-available access in the editor's **⋮ (Options)** menu and the **Command Palette** (`Ctrl/⌘ + K`).
* **Copy to new draft** link under each post on the Posts, Pages and custom post type list screens, plus a **Copy to new drafts** bulk action, for copying saved posts without opening the editor.
* **Copy to new draft** in the admin bar when you view a post on the site: one click copies it and opens the new draft.
* **Abilities API**: the `clone-post-unsaved-changes/copy-post` ability lets Abilities API clients, such as AI assistants, copy a post into a draft, with the same permission checks.
* **WP-CLI**: `wp clone-post-unsaved-changes copy <id>... --user=<user>` copies saved posts into drafts from the command line.
* A confirmation dialog lets you set the new draft's title before copying (press **Enter** to submit immediately).
* Smart copy titles avoid stacked suffixes — `(Copy)` automatically increments to `(Copy 2)`, `(Copy 3)`, and so on.
* **"Open new draft in a new tab"** lets you branch your unsaved edits without leaving the original editor tab.
* **"Don't ask next time"** turns the dialog off for instant copies — Ctrl/⌘-click the button to bring it back.
* Press **Ctrl/⌘ + Alt + S** to trigger Save As without reaching for the mouse.
* Preferences sync across browsers using WordPress User Preferences.
* Show or hide the header toolbar and post sidebar buttons from the dialog (the sidebar button starts hidden by default); the **⋮** menu item and Command Palette command always stay available.
* Copies are always created as **drafts**, so you never overwrite the original.
* Uses a dedicated authenticated endpoint with capability checks, user-scoped idempotency, and rollback cleanup.
* Extensible with developer filters for custom meta exclusions, custom database tables, and hooks before a copy (`clone_post_unsaved_changes_pre_clone`), after it, and when it fails.
* Fully translatable (proper `wp_set_script_translations` integration).

= How it works =

The plugin sends a constrained snapshot of the current block-editor state to its own authenticated endpoint. The server reads the saved source post, creates a draft for the current user, then applies supported edits and redirects you to the new draft. Nothing is changed on the original post.

== Installation ==

1. Upload the `clone-post-unsaved-changes` folder to the `/wp-content/plugins/` directory, or install the plugin through the **Plugins** screen in WordPress.
2. Activate the plugin through the **Plugins** screen.
3. Edit any existing post or page — the **Save As** button appears in the editor toolbar.

== Frequently Asked Questions ==

= Does it work on new, unsaved posts? =

No. There is nothing to copy until a post has been saved at least once, so the button is hidden on brand-new posts.

= Does it copy my unsaved changes? =

Yes, for supported block-editor fields: title, content, excerpt, featured media, discussion settings, sticky state for posts, format, template, parent, menu order, REST taxonomies, and registered REST-visible meta. If another dirty field cannot be copied safely, Save As stops before creating a draft.

= Does it work with pages and custom post types? =

Supported public post types must be available through the REST API and use the block editor. Attachments, autosaves, revisions, and trashed posts are not handled by the generic adapter. WooCommerce products require the native WooCommerce adapter and a block-editor integration; product variations and the standard classic Woo product editor remain unsupported. Custom post types that use Elementor require the separate Elementor adapter.

= What gets copied? =

Supported core post fields, registered taxonomies, and non-excluded saved post meta are copied, with current editor changes overlaid. The new draft belongs to the current user, has a fresh slug/guid, and does not inherit the source password, dates, status, or author. Sticky state is copied for posts, subject to WordPress's sticky capability. Featured media is reused by ID. Operational/internal meta keys (such as `_edit_lock`, `_edit_last`, `_wp_old_*`, `_oembed_*`) are excluded automatically, and developers can customize exclusions with `clone_post_unsaved_changes_excluded_meta_keys` (supports `*` wildcards) or narrow to an explicit allowlist with `clone_post_unsaved_changes_allowed_meta_keys`. Unsaved meta changes sent from the editor always remain strictly limited to registered `show_in_rest` keys with capability checks. WooCommerce product meta is handled only by WooCommerce's native CRUD adapter. Meta Box Custom Tables and ACF Custom Database Tables are copied via their native APIs when active, and bespoke custom tables can be registered via the `clone_post_unsaved_changes_custom_tables` filter. The generic adapter does not directly copy files, attachments, comments, revisions, child records, or unregistered custom tables.

= Does it support Elementor or WooCommerce products? =

Elementor 4.2, 4.3, and 4.4 post/page documents use a separate, version-gated adapter. Save As mirrors Elementor's persistent-setting defaults, captures the current document container settings and element tree without invoking Elementor's `save_builder`/autosave request, writes the frozen data to a new draft through Elementor's document API, verifies the draft status, persisted element/settings payload, and CSS generation, and checks that the source post, meta, and taxonomy relationships did not change. Other Elementor versions and document types fail closed. WooCommerce products use WooCommerce's own CRUD duplicate workflow for saved product data; unsaved product-specific fields and the normal classic product editor are not claimed as supported.

= Can I copy a post without opening the editor? =

Yes. On the Posts, Pages or a custom post type list screen, hover a post and click **Copy to new draft** (or **Copy and edit** to open the copy straight away), or select several posts and choose **Copy to new drafts** from the Bulk actions menu. When viewing a post on the site, **Copy to new draft** is also in the admin bar. This copies the saved post; unsaved changes exist only in an open editor, so use **Save As** there.

= Does it work with the Classic Editor? =

Partly. **Copy to new draft** (post list, admin bar, WP-CLI and a link in the Classic Editor's Publish box) copies saved posts of post types that use the Classic Editor. The **Save As** button, which also keeps unsaved changes, needs the block editor.

= Can I copy posts with WP-CLI? =

Yes. Run `wp clone-post-unsaved-changes copy 42 --user=editor` to copy post 42 into a new draft owned by that user. Pass several IDs to copy several posts, `--title="New title"` to name a single copy, `--count=3` to make several copies of each post, and `--porcelain` to print only the new draft IDs. The user needs the same permissions as for the **Copy to new draft** link.

= I hid both buttons — how do I get them back? =

Open the editor's **⋮ (Options)** menu and choose **Save As** (or **⋮ (Options) → Panels** in WordPress 7.2+); that item is always available. Uncheck the "Hide" options in the dialog.

== Development ==

Development happens on GitHub. Bug reports, feature requests, and pull requests are welcome:

[https://github.com/alimuzzaman/clone-post-unsaved-changes](https://github.com/alimuzzaman/clone-post-unsaved-changes)

== Screenshots ==

1. The Save As button in the block editor toolbar.
2. The Save As dialog with title, "don't ask", and visibility options.
3. The Save As action in the post sidebar.

== Changelog ==

= 1.4.3 =
* New: Support and GitHub links in the plugin row on the Plugins screen.
* Fix: deleting the plugin now also removes its short-lived copy-notice transients from the options table.

= 1.4.2 =
* New: `clone_post_unsaved_changes_pre_clone` filter. Return a `WP_Error` to stop a copy before anything is created; the message is shown to the user.
* New: `clone_post_unsaved_changes_clone_failed` action fires when a copy is blocked or fails, for logging.

= 1.4.1 =
* New: a section on Tools > Site Health > Info shows the plugin version, whether the installed Elementor version is supported, WooCommerce and Abilities API availability, whether WP-Cron is disabled, and how many Save As request records are stored. Useful when asking for support.

= 1.4.0 =
* New: Abilities API support. On WordPress versions with the Abilities API, the `clone-post-unsaved-changes/copy-post` ability lets Abilities API clients, such as AI assistants, copy a saved post into a new draft, with the same permission checks as "Copy to new draft". It is available over REST; an MCP server exposes it only when you opt in there.

= 1.3.7 =
* New: `wp clone-post-unsaved-changes copy <id> --count=3` makes several copies of each post (up to 20), titled "(Copy)", "(Copy 2)", "(Copy 3)".

= 1.3.6 =
* New: `wp clone-post-unsaved-changes copy <id> --title="New title"` sets the title of the copy.
* New: `clone_post_unsaved_changes_copy_title` filter to change the default title of copies made from the post list, admin bar, Classic Editor Publish box or WP-CLI.

= 1.3.5 =
* Improvement: the notice after a bulk copy now links to the new drafts (the first five).
* Improvement: one bulk action copies at most 50 posts, which makes a timeout on a very large selection less likely. Posts over the limit are reported in a notice. Change the limit with the `clone_post_unsaved_changes_bulk_copy_limit` filter.

= 1.3.4 =
* New: "Copy and edit" link under each post on the list screens. It copies the post and opens the new draft in the editor.

= 1.3.3 =
* New: "Copy to new draft" link in the Publish box of the Classic Editor. It copies the last saved version of the post and opens the new draft.

= 1.3.2 =
* New: "Copy to new draft" (post list, bulk action, admin bar and WP-CLI) now also copies posts of post types that use the Classic Editor. Save As in the editor still needs the block editor.

= 1.3.1 =
* Improvement: expired Save As request records are now also cleaned up after each successful copy, so they no longer pile up in the options table on sites where WP-Cron is disabled.
* Fix: a Save As request that runs longer than five minutes keeps its result, so retrying it returns the same draft instead of creating a second one.

= 1.3.0 =
* New: WP-CLI command `wp clone-post-unsaved-changes copy <id>... --user=<user>` copies one or more saved posts into new drafts. Add `--porcelain` to print only the new draft IDs.

= 1.2.1 =
* New: "Copy to new draft" link in the admin bar when viewing a post, page or custom post type entry. It copies the saved post and opens the new draft.
* New: `clone_post_unsaved_changes_enable_copy_actions` filter to hide the row and admin bar copy links for some or all posts. Such posts are also refused by the bulk action.
* Fix: the "Copy to new drafts" bulk action is no longer offered on list screens of post types that cannot be copied.

= 1.2.0 =
* New: "Copy to new draft" link under each post on the Posts, Pages and custom post type list screens.
* New: "Copy to new drafts" bulk action to copy several posts at once.
* List copies use the same rules as Save As: the copy is a draft owned by you, and Elementor documents are left out.

= 1.1.1 =
* Support Elementor 4.3 and 4.4: Save As now loads in the Elementor editor on versions 4.2 through 4.4 (it was limited to 4.2).
* Show a version-neutral message when the installed Elementor version is not supported.

= 1.1.0 =
* Fix double-serialization and backslash loss when copying saved post metadata, preserve uninstantiated serialized PHP objects raw, deduplicate `save_post`-initialized meta, and diff dirty block-editor meta keys so unrelated third-party meta no longer blocks Save As.
* Copy all non-excluded saved post metadata by default (supporting ACF, Yoast SEO, Rank Math, theme settings, and custom fields) with expanded default exclusions (Divi, Beaver Builder, Breakdance, Jetpack, TranslatePress, Duplicate Post) and `clone_post_unsaved_changes_excluded_meta_keys` (`*` wildcards), while keeping client-supplied unsaved meta strictly REST-allowlisted with schema and capability checks.
* Add custom-table cloning support: built-in Meta Box Custom Tables, ACF Custom Database Tables, and The Events Calendar v6+ (`tribe_events`) adapters, declarative `clone_post_unsaved_changes_custom_tables` registry with multi-row rollback cleanup, and PHP lifecycle hooks.
* Add Polylang and WPML language sync (`wpml_set_element_language_details` without sharing source translation groups), `clone_post_unsaved_changes_excluded_taxonomies`, Jetpack Markdown preservation, Simple Custom Post Order support, KSES `rgba()` inline color preservation, and clean excluded `category` clearing.
* Add "Open new draft in a new tab" with synchronous popup-blocker handling and "Copy link", Command Palette (`Ctrl/⌘ + K`) integration, smart `(Copy 2)` title incrementing (including full-width CJK parentheses), and WordPress User Preferences sync (`core/preferences`).
* Improve modal accessibility, Enter-key submission, focus management, narrow-viewport toolbar button layout, `quickCopy` retry guards, shortcut handling (including WordPress 7.1 editor-canvas iframe forwarding), and hide Save As on unsupported screens/posts.
* Improve Elementor 4.2.x adapter styling, new-tab option, frozen-snapshot error feedback, document-switch guards, and rollback cleanup.
* Add Multisite-aware `uninstall.php` cleanup and refresh translation `.pot` catalog.

= 1.0.3 =
* Add WordPress 7.1 iframe-editor coverage for Save As, including unsaved title, content, and excerpt changes.
* Support REST-enabled custom post types with registered REST-visible metadata and direct source-state checks.
* Add version-pinned Elementor 4.2.3 and bounded WooCommerce native-duplication adapters.
* Make retries idempotent, expire request records, and keep development files out of production archives.

= 1.0.2 =
* Prevent duplicate drafts when a Save As request fails for a reason unrelated to post meta.
* New copies now start with a **(Copy)** title, making them easier to distinguish.
* Add a Ctrl/⌘ + Alt + S keyboard shortcut for Save As.
* Show confirmation while the new draft is opening.


= 1.0.1 =
* Fix spacing of the sidebar button and update screenshots to full-page landscape views.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.4.3 =
Adds support links on the Plugins screen and completes the uninstall cleanup.

= 1.4.2 =
Adds developer hooks to block a copy and to log failed copies.

= 1.4.1 =
Adds a plugin section to the Site Health info screen.

= 1.4.0 =
Adds a copy-post ability for the WordPress Abilities API.

= 1.3.7 =
Adds a --count option to the WP-CLI command.

= 1.3.6 =
Adds a --title option to the WP-CLI command and a filter for copy titles.

= 1.3.5 =
Bulk copy notices link to the new drafts, and one bulk action copies at most 50 posts.

= 1.3.4 =
Adds a Copy and edit link to the post list.

= 1.3.3 =
Adds a Copy to new draft link to the Classic Editor Publish box.

= 1.3.2 =
Copy to new draft now works for post types that use the Classic Editor.

= 1.3.1 =
Cleans up expired Save As request records on sites where WP-Cron is disabled.

= 1.3.0 =
Adds a WP-CLI command to copy saved posts into new drafts.

= 1.2.1 =
Adds a "Copy to new draft" link to the admin bar and a filter to turn the copy actions off.

= 1.2.0 =
Adds "Copy to new draft" row and bulk actions to the post list screens.

= 1.1.1 =
Restores Save As in the Elementor editor on Elementor 4.3 and 4.4.

= 1.1.0 =
Fixes serialized/backslash meta corruption and dirty-meta blocking, copies non-excluded post meta safely, adds Meta Box/ACF/TEC custom-table cloning, WPML/Polylang sync, Open in New Tab, Command Palette support, Multisite uninstall cleanup, and security/a11y/editor UX hardening.

= 1.0.3 =
Adds WordPress 7.1 iframe-editor coverage, bounded custom-post-type metadata cloning, Elementor/WooCommerce adapters, safer retries, and clean production packaging.

= 1.0.2 =
Improves Save As reliability with a default copy title, keyboard shortcut, and clearer confirmation when opening a new draft.

= 1.0.1 =
Minor styling fix for sidebar button layout.

= 1.0.0 =
Initial release.
