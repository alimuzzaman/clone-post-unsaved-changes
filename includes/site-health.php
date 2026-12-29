<?php
/**
 * Site Health: a "Clone Post" section on Tools > Site Health > Info.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'debug_information', 'clone_post_unsaved_changes_debug_information' );

/**
 * Add plugin details to the Site Health info screen.
 *
 * Nothing here is private: versions, feature availability and a record count.
 *
 * @param array<string, mixed> $info Site Health debug information.
 * @return array<string, mixed>
 */
function clone_post_unsaved_changes_debug_information( $info ) {
	if ( ! is_array( $info ) ) {
		return $info;
	}

	$yes = __( 'Yes', 'clone-post-unsaved-changes' );
	$no  = __( 'No', 'clone-post-unsaved-changes' );

	if ( defined( 'ELEMENTOR_VERSION' ) ) {
		$elementor = sprintf(
			/* translators: 1: Elementor version, 2: "supported" or "not supported". */
			__( '%1$s (%2$s)', 'clone-post-unsaved-changes' ),
			ELEMENTOR_VERSION,
			clone_post_unsaved_changes_elementor_version_supported()
				? __( 'supported', 'clone-post-unsaved-changes' )
				: __( 'not supported', 'clone-post-unsaved-changes' )
		);
	} else {
		$elementor = __( 'Not active', 'clone-post-unsaved-changes' );
	}

	$info['clone-post-unsaved-changes'] = array(
		'label'  => __( 'Clone Post with Unsaved Changes to a Draft', 'clone-post-unsaved-changes' ),
		'fields' => array(
			'version'         => array(
				'label' => __( 'Version', 'clone-post-unsaved-changes' ),
				'value' => CLONE_POST_UNSAVED_CHANGES_VERSION,
			),
			'elementor'       => array(
				'label' => __( 'Elementor', 'clone-post-unsaved-changes' ),
				'value' => $elementor,
			),
			'woocommerce'     => array(
				'label' => __( 'WooCommerce product duplication available', 'clone-post-unsaved-changes' ),
				'value' => clone_post_unsaved_changes_woocommerce_is_available() ? $yes : $no,
			),
			'abilities_api'   => array(
				'label' => __( 'Abilities API available', 'clone-post-unsaved-changes' ),
				'value' => function_exists( 'wp_register_ability' ) ? $yes : $no,
			),
			'wp_cron'         => array(
				'label' => __( 'WP-Cron disabled', 'clone-post-unsaved-changes' ),
				'value' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? $yes : $no,
			),
			'request_records' => array(
				'label' => __( 'Stored Save As request records', 'clone-post-unsaved-changes' ),
				'value' => clone_post_unsaved_changes_count_idempotency_records(),
			),
		),
	);

	return $info;
}

/**
 * Count the Save As request records currently stored in the options table.
 *
 * @return int
 */
function clone_post_unsaved_changes_count_idempotency_records() {
	global $wpdb;

	if ( ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'get_var' ) ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count of plugin-owned idempotency options for Site Health; no core API counts options by prefix.
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND CHAR_LENGTH( option_name ) = %d",
			$wpdb->esc_like( 'clone_post_unsaved_changes_' ) . '%',
			// Records are named by an md5 hash; other options with the prefix are not records.
			strlen( 'clone_post_unsaved_changes_' ) + 32
		)
	);
}
