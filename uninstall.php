<?php
/**
 * Uninstall cleanup for Clone Post with Unsaved Changes to a Draft.
 *
 * Removes idempotency options and copy-notice transients, and unschedules any pending expiration
 * cron events across single-site and Multisite installations when the plugin is
 * deleted through WordPress.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up plugin idempotency options and cron events on the active site.
 *
 * @return void
 */
function clone_post_unsaved_changes_uninstall_site() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of plugin-owned idempotency options.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'clone_post_unsaved_changes_' ) . '%'
		)
	);

	// Copy-result notices are stored as short-lived transients, one per user.
	foreach ( array( '_transient_clone_post_unsaved_changes_notice_', '_transient_timeout_clone_post_unsaved_changes_notice_' ) as $clone_post_unsaved_changes_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of plugin-owned transients.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $clone_post_unsaved_changes_prefix ) . '%'
			)
		);
	}

	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( 'clone_post_unsaved_changes_expire_idempotency' );
	}
}

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	$clone_post_unsaved_changes_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $clone_post_unsaved_changes_site_ids as $clone_post_unsaved_changes_site_id ) {
		switch_to_blog( (int) $clone_post_unsaved_changes_site_id );
		clone_post_unsaved_changes_uninstall_site();
		restore_current_blog();
	}
} else {
	clone_post_unsaved_changes_uninstall_site();
}
