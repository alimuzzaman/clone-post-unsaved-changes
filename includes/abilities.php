<?php
/**
 * Abilities API integration: lets AI assistants and other clients copy a
 * saved post into a new draft through the WordPress Abilities API.
 *
 * The hooks below only fire on WordPress versions that include the API.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wp_abilities_api_categories_init', 'clone_post_unsaved_changes_register_ability_category' );
add_action( 'wp_abilities_api_init', 'clone_post_unsaved_changes_register_abilities' );

/**
 * Register the ability category for this plugin.
 *
 * @return void
 */
function clone_post_unsaved_changes_register_ability_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	wp_register_ability_category(
		'clone-post-unsaved-changes',
		array(
			'label'       => __( 'Clone Post', 'clone-post-unsaved-changes' ),
			'description' => __( 'Copy posts into new drafts.', 'clone-post-unsaved-changes' ),
		)
	);
}

/**
 * Register the "copy post to new draft" ability.
 *
 * @return void
 */
function clone_post_unsaved_changes_register_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	wp_register_ability(
		'clone-post-unsaved-changes/copy-post',
		array(
			'label'               => __( 'Copy post to new draft', 'clone-post-unsaved-changes' ),
			'description'         => __( 'Copies a saved post, page or custom post type entry into a new draft owned by the current user. The original is not changed. Elementor documents are not supported.', 'clone-post-unsaved-changes' ),
			'category'            => 'clone-post-unsaved-changes',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'ID of the post to copy.', 'clone-post-unsaved-changes' ),
					),
					'title'   => array(
						'type'        => 'string',
						'description' => __( 'Title for the new draft. Defaults to the source title with a "(Copy)" suffix.', 'clone-post-unsaved-changes' ),
					),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'id'       => array(
						'type'        => 'integer',
						'description' => __( 'ID of the new draft.', 'clone-post-unsaved-changes' ),
					),
					'title'    => array( 'type' => 'string' ),
					'status'   => array( 'type' => 'string' ),
					'edit_url' => array( 'type' => 'string' ),
				),
			),
			'permission_callback' => 'clone_post_unsaved_changes_ability_can_copy',
			'execute_callback'    => 'clone_post_unsaved_changes_ability_copy',
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
				'show_in_rest' => true,
			),
		)
	);
}

/**
 * Permission check for the copy ability: the same rules as "Copy to new draft".
 *
 * @param mixed $input Ability input.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_ability_can_copy( $input = null ) {
	$post_id = is_array( $input ) && isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;

	return clone_post_unsaved_changes_can_copy_saved_post( $post_id ? get_post( $post_id ) : null );
}

/**
 * Run the copy ability.
 *
 * @param mixed $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function clone_post_unsaved_changes_ability_copy( $input = null ) {
	$post_id = is_array( $input ) && isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
	$title   = is_array( $input ) && isset( $input['title'] ) && is_string( $input['title'] ) ? $input['title'] : '';

	$target_id = clone_post_unsaved_changes_copy_saved_post( $post_id, $title );
	if ( is_wp_error( $target_id ) ) {
		return $target_id;
	}

	return array(
		'id'       => (int) $target_id,
		'title'    => (string) get_post_field( 'post_title', $target_id ),
		'status'   => (string) get_post_status( $target_id ),
		'edit_url' => (string) get_edit_post_link( $target_id, 'raw' ),
	);
}
