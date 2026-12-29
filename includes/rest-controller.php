<?php
/**
 * REST controller for server-owned draft cloning.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', 'clone_post_unsaved_changes_register_rest_routes' );
add_action(
	'clone_post_unsaved_changes_expire_idempotency',
	'clone_post_unsaved_changes_expire_idempotency_option'
);

/**
 * Register the private draft-cloning endpoint.
 *
 * @return void
 */
function clone_post_unsaved_changes_register_rest_routes() {
	register_rest_route(
		'clone-post-unsaved-changes/v1',
		'/drafts',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'clone_post_unsaved_changes_create_draft',
			'permission_callback' => 'clone_post_unsaved_changes_can_create_draft',
			'args'                => array(
				'source_id'  => array(
					'description' => __( 'Source post ID to clone.', 'clone-post-unsaved-changes' ),
					'type'        => 'integer',
					'required'    => true,
				),
				'request_id' => array(
					'description' => __( 'Client-generated UUID v1-v5 for idempotent retries.', 'clone-post-unsaved-changes' ),
					'type'        => 'string',
					'required'    => true,
				),
				'copy_title' => array(
					'description' => __( 'Title for the newly created draft.', 'clone-post-unsaved-changes' ),
					'type'        => 'string',
					'required'    => true,
				),
				'editor'     => array(
					'description' => __( 'Editor adapter identifier.', 'clone-post-unsaved-changes' ),
					'type'        => 'string',
					'required'    => true,
					'enum'        => array( 'block', 'elementor' ),
				),
				'edited'     => array(
					'description'       => __( 'Constrained unsaved editor state overlay.', 'clone-post-unsaved-changes' ),
					'required'          => true,
					'validate_callback' => static function ( $value ) {
						return is_array( $value );
					},
				),
			),
		)
	);
}

/**
 * Extract request parameters consistently across JSON and form/REST-dispatched calls.
 *
 * `WP_REST_Request::get_json_params()` returns an empty array (not null) when
 * no raw JSON body was supplied, so fall back to `get_params()` whenever empty.
 *
 * @param WP_REST_Request $request Request object.
 * @return array<string, mixed>
 */
function clone_post_unsaved_changes_request_params( WP_REST_Request $request ) {
	$json_params = $request->get_json_params();
	if ( is_array( $json_params ) && ! empty( $json_params ) ) {
		return $json_params;
	}
	$params = $request->get_params();
	return is_array( $params ) ? $params : array();
}

/**
 * Check source and target capabilities before cloning.
 *
 * @param WP_REST_Request $request Request object.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_can_create_draft( WP_REST_Request $request ) {
	$params = clone_post_unsaved_changes_request_params( $request );

	return clone_post_unsaved_changes_user_can_copy( isset( $params['source_id'] ) ? absint( $params['source_id'] ) : 0 );
}

/**
 * Check that the current user may edit the source and create a post of its type.
 *
 * Shared by the REST endpoint and the list-table copy actions.
 *
 * @param int $source_id Source post ID.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_user_can_copy( $source_id ) {
	$source_id = absint( $source_id );
	if ( ! $source_id ) {
		return new WP_Error(
			'clone_post_unsaved_changes_forbidden_source',
			__( 'You cannot copy this post.', 'clone-post-unsaved-changes' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	$source = get_post( $source_id );
	if ( ! $source || ! current_user_can( 'edit_post', $source_id ) ) {
		return new WP_Error(
			'clone_post_unsaved_changes_forbidden_source',
			__( 'You cannot copy this post.', 'clone-post-unsaved-changes' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	$post_type = get_post_type_object( $source->post_type );
	if ( ! $post_type ) {
		return new WP_Error(
			'clone_post_unsaved_changes_forbidden_target',
			__( 'You cannot create a draft of this post type.', 'clone-post-unsaved-changes' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	$cap = ! empty( $post_type->cap->create_posts )
		? $post_type->cap->create_posts
		: $post_type->cap->edit_posts;

	if ( ! current_user_can( $cap ) ) {
		return new WP_Error(
			'clone_post_unsaved_changes_forbidden_target',
			__( 'You cannot create a draft of this post type.', 'clone-post-unsaved-changes' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	return true;
}

/**
 * Create a draft from a saved source post plus a constrained editor overlay.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error
 */
function clone_post_unsaved_changes_create_draft( WP_REST_Request $request ) {
	$params = clone_post_unsaved_changes_request_params( $request );
	$valid  = clone_post_unsaved_changes_validate_request( $params );

	if ( is_wp_error( $valid ) ) {
		return $valid;
	}

	$source_id = $valid['source_id'];
	$source    = get_post( $source_id );
	$type      = get_post_type_object( $source->post_type );
	$eligible  = clone_post_unsaved_changes_validate_source( $source, $type, $valid['editor'] );

	if ( is_wp_error( $eligible ) ) {
		return $eligible;
	}
	$meta_valid = clone_post_unsaved_changes_validate_meta_overlay( $valid['edited'], $source );
	if ( is_wp_error( $meta_valid ) ) {
		return $meta_valid;
	}
	$adapter = 'product' === $source->post_type ? 'woocommerce' : ( 'elementor' === $valid['editor'] ? 'elementor' : 'core' );
	if ( 'woocommerce' === $adapter ) {
		$woocommerce_overlay = clone_post_unsaved_changes_validate_woocommerce_overlay( $valid['edited'] );
		if ( is_wp_error( $woocommerce_overlay ) ) {
			return $woocommerce_overlay;
		}
	}

	$canonical         = clone_post_unsaved_changes_canonicalize(
		array(
			'user_id'    => get_current_user_id(),
			'source_id'  => $valid['source_id'],
			'copy_title' => $valid['copy_title'],
			'editor'     => $valid['editor'],
			'edited'     => $valid['edited'],
		)
	);
	$encoded_canonical = wp_json_encode( $canonical );
	if ( false === $encoded_canonical ) {
		return new WP_Error(
			'clone_post_unsaved_changes_invalid_request',
			__( 'The Save As request could not be encoded safely.', 'clone-post-unsaved-changes' ),
			array( 'status' => 400 )
		);
	}

	$hash                = hash( 'sha256', $encoded_canonical );
	$option              = 'clone_post_unsaved_changes_' . md5( get_current_user_id() . ':' . $valid['request_id'] );
	$existing            = get_option( $option, false );
	$in_progress_expires = time() + ( 5 * MINUTE_IN_SECONDS );
	$expires_at          = time() + DAY_IN_SECONDS;

	if ( false !== $existing ) {
		if ( clone_post_unsaved_changes_idempotency_is_expired( $existing ) ) {
			clone_post_unsaved_changes_delete_expired_idempotency_option( $option, $existing );
		} else {
			return clone_post_unsaved_changes_existing_request_response( $existing, $hash );
		}
	}

	$reservation = array(
		'hash'       => $hash,
		'target_id'  => 0,
		'expires_at' => $in_progress_expires,
	);

	// add_option is atomic, which prevents two simultaneous requests with the
	// same idempotency key from creating two drafts. A bounded reservation TTL
	// ensures an interrupted PHP process cannot lock retries for 24 hours.
	if ( ! add_option( $option, $reservation, '', false ) ) {
		$existing = get_option( $option, false );
		if ( clone_post_unsaved_changes_idempotency_is_expired( $existing ) ) {
			clone_post_unsaved_changes_delete_expired_idempotency_option( $option, $existing );
			if ( ! add_option( $option, $reservation, '', false ) ) {
				return clone_post_unsaved_changes_existing_request_response( get_option( $option, false ), $hash );
			}
		} else {
			return clone_post_unsaved_changes_existing_request_response( $existing, $hash );
		}
	}
	// Schedule cleanup as soon as the reservation exists, so an interrupted
	// request cannot leave an orphaned idempotency option indefinitely.
	wp_schedule_single_event( $expires_at, 'clone_post_unsaved_changes_expire_idempotency', array( $option ) );

	$target_id = clone_post_unsaved_changes_run_clone( $source, $valid, $adapter );
	if ( is_wp_error( $target_id ) ) {
		clone_post_unsaved_changes_release_idempotency( $option );
		return $target_id;
	}

	$record = array(
		'hash'       => $hash,
		'target_id'  => $target_id,
		'editor'     => $valid['editor'],
		'adapter'    => $adapter,
		'expires_at' => $expires_at,
	);
	if ( ! update_option( $option, $record, false ) ) {
		// The reservation row is gone: the copy outlived its reservation and
		// another process cleaned it up. Store the result again so a retry of
		// this request finds the draft instead of creating a second one.
		wp_cache_delete( $option, 'options' );
		add_option( $option, $record, '', false );
	}

	// Each record also has its own cron event; this covers sites where WP-Cron
	// is disabled or an event was lost.
	clone_post_unsaved_changes_sweep_expired_idempotency();

	return new WP_REST_Response(
		array(
			'id'       => $target_id,
			'edit_url' => clone_post_unsaved_changes_edit_url( $target_id, $valid['editor'] ),
			'editor'   => 'elementor' === $valid['editor'] ? 'elementor' : 'core',
			'adapter'  => $adapter,
		),
		201
	);
}

/**
 * Create and fully populate the draft for an already validated request.
 *
 * Inserts the draft through the adapter, copies Elementor and custom-table
 * data, and deletes the draft again when any of those steps fails.
 *
 * @param WP_Post              $source  Source post.
 * @param array<string, mixed> $valid   Validated request data.
 * @param string               $adapter Active adapter ('core', 'woocommerce', 'elementor').
 * @return int|WP_Error New draft ID.
 */
function clone_post_unsaved_changes_run_clone( $source, $valid, $adapter ) {
	/**
	 * Filters whether a copy may start, after all built-in checks have passed.
	 *
	 * Return a WP_Error to stop the copy; its message is shown to the user.
	 * Returning false also stops it, with a generic message. Applies to Save As
	 * and to every "Copy to new draft" action. Nothing has been created yet
	 * when this runs.
	 *
	 * @param null|false|WP_Error  $block   Null to allow the copy.
	 * @param WP_Post              $source  Source post object.
	 * @param array<string, mixed> $valid   Validated request data.
	 * @param string               $adapter Active adapter ('core', 'woocommerce', 'elementor').
	 */
	$block = apply_filters( 'clone_post_unsaved_changes_pre_clone', null, $source, $valid, $adapter );
	if ( false === $block ) {
		$block = new WP_Error(
			'clone_post_unsaved_changes_copy_blocked',
			__( 'This post cannot be copied right now.', 'clone-post-unsaved-changes' ),
			array( 'status' => 403 )
		);
	}
	$result = is_wp_error( $block ) ? $block : clone_post_unsaved_changes_run_clone_steps( $source, $valid, $adapter );

	if ( is_wp_error( $result ) ) {
		/**
		 * Fires when a copy was blocked by the filter above or failed part way.
		 *
		 * The partial draft has been sent for deletion by then. Copies refused
		 * earlier, by the permission or source checks, do not reach this action.
		 *
		 * @param WP_Error             $error   Why the copy did not complete.
		 * @param WP_Post              $source  Source post object.
		 * @param array<string, mixed> $valid   Validated request data.
		 * @param string               $adapter Active adapter ('core', 'woocommerce', 'elementor').
		 */
		try {
			do_action( 'clone_post_unsaved_changes_clone_failed', $result, $source, $valid, $adapter );
		} catch ( Throwable $exception ) {
			// A listener that throws must not replace the error the user gets,
			// nor keep the request record locked against a retry.
			unset( $exception );
		}
	}

	return $result;
}

/**
 * Run the copy steps: insert the draft, copy extended data, roll back on failure.
 *
 * @param WP_Post              $source  Source post.
 * @param array<string, mixed> $valid   Validated request data.
 * @param string               $adapter Active adapter ('core', 'woocommerce', 'elementor').
 * @return int|WP_Error New draft ID.
 */
function clone_post_unsaved_changes_run_clone_steps( $source, $valid, $adapter ) {
	$target_id = 'woocommerce' === $adapter
		? clone_post_unsaved_changes_insert_woocommerce_draft( $source, $valid )
		: clone_post_unsaved_changes_insert_draft( $source, $valid );
	if ( is_wp_error( $target_id ) ) {
		return $target_id;
	}

	try {
		if ( 'elementor' === $valid['editor'] ) {
			$elementor = clone_post_unsaved_changes_clone_elementor_document( $source, $target_id, $valid['edited']['elementor'] );
			if ( is_wp_error( $elementor ) ) {
				clone_post_unsaved_changes_rollback_draft( $target_id, $adapter );
				return $elementor;
			}
		}

		$custom_data = clone_post_unsaved_changes_clone_custom_data( $target_id, $source, $valid, $adapter );
		if ( is_wp_error( $custom_data ) ) {
			clone_post_unsaved_changes_rollback_draft( $target_id, $adapter );
			return $custom_data;
		}
	} catch ( Throwable $exception ) {
		clone_post_unsaved_changes_rollback_draft( $target_id, $adapter );
		return new WP_Error(
			'clone_post_unsaved_changes_adapter_failed',
			__( 'Save As failed while copying extended post data.', 'clone-post-unsaved-changes' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Fires after a draft copy has been fully populated and verified.
	 *
	 * @param int                  $target_id New draft post ID.
	 * @param WP_Post              $source    Source post object.
	 * @param array<string, mixed> $valid     Validated REST request data.
	 * @param string               $adapter   Active adapter ('core', 'woocommerce', 'elementor').
	 */
	do_action( 'clone_post_unsaved_changes_after_clone', $target_id, $source, $valid, $adapter );

	return $target_id;
}

/**
 * Release an idempotency reservation and clear its expiration cron hook.
 *
 * @param string $option Option name.
 * @return void
 */
function clone_post_unsaved_changes_release_idempotency( $option ) {
	delete_option( $option );
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'clone_post_unsaved_changes_expire_idempotency', array( $option ) );
	}
}

/**
 * Atomically delete an expired idempotency option only if its stored value
 * still matches the expired record we observed (avoiding TOCTOU deletion of a
 * concurrent request's fresh reservation).
 *
 * @param string $option          Option name.
 * @param mixed  $expected_record Observed expired value.
 * @return bool Whether the record was removed by this call.
 */
function clone_post_unsaved_changes_delete_expired_idempotency_option( $option, $expected_record ) {
	global $wpdb;

	if ( isset( $wpdb->options ) && method_exists( $wpdb, 'delete' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-delete prevents concurrent TOCTOU lock deletion.
		$deleted = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $option,
				'option_value' => maybe_serialize( $expected_record ),
			),
			array( '%s', '%s' )
		);
		if ( ! $deleted ) {
			// Another request replaced the record first; its cleanup event must stay.
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option, 'options' );
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( 'clone_post_unsaved_changes_expire_idempotency', array( $option ) ) ) {
			wp_clear_scheduled_hook( 'clone_post_unsaved_changes_expire_idempotency', array( $option ) );
		}
		return true;
	}

	clone_post_unsaved_changes_release_idempotency( $option );
	return true;
}

/**
 * Return whether an idempotency record has passed its bounded retention time.
 *
 * Legacy records without an expiry remain valid so an upgrade cannot create a
 * duplicate for a request made by an earlier plugin version.
 *
 * @param mixed $record Stored idempotency record.
 * @return bool
 */
function clone_post_unsaved_changes_idempotency_is_expired( $record ) {
	return is_array( $record ) && isset( $record['expires_at'] ) && time() >= (int) $record['expires_at'];
}

/**
 * Remove one expired idempotency record from the options table.
 *
 * @param string $option Option name.
 * @return void
 */
function clone_post_unsaved_changes_expire_idempotency_option( $option ) {
	if ( ! is_string( $option ) || 0 !== strpos( $option, 'clone_post_unsaved_changes_' ) ) {
		return;
	}
	$record = get_option( $option, false );
	if ( clone_post_unsaved_changes_idempotency_is_expired( $record ) ) {
		delete_option( $option );
	}
}

/**
 * Delete expired idempotency records without relying on WP-Cron.
 *
 * Looks at the oldest records first and removes those past their retention
 * time. Records that are still valid, and legacy records without an expiry,
 * are left alone and never read, so they cannot hold the sweep up. A
 * reservation whose copy has not finished is kept for an extra hour past its
 * expiry, because that copy may still be running in another request.
 *
 * @param int $limit Maximum number of records to inspect.
 * @return int Number of expired records removed.
 */
function clone_post_unsaved_changes_sweep_expired_idempotency( $limit = 200 ) {
	global $wpdb;

	if ( ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'get_results' ) ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix scan of plugin-owned idempotency options; no core API lists options by prefix.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND CHAR_LENGTH( option_name ) = %d AND option_value LIKE %s ORDER BY option_id ASC LIMIT %d",
			$wpdb->esc_like( 'clone_post_unsaved_changes_' ) . '%',
			strlen( 'clone_post_unsaved_changes_' ) + 32,
			'%' . $wpdb->esc_like( '"expires_at"' ) . '%',
			max( 1, absint( $limit ) )
		)
	);

	$removed = 0;
	foreach ( (array) $rows as $row ) {
		// Idempotency records are named by an md5 hash; skip anything else.
		if ( ! isset( $row->option_name, $row->option_value ) || 1 !== preg_match( '/^clone_post_unsaved_changes_[a-f0-9]{32}$/', $row->option_name ) ) {
			continue;
		}
		$record = maybe_unserialize( $row->option_value );
		if ( ! clone_post_unsaved_changes_idempotency_is_expired( $record ) ) {
			continue;
		}
		if ( empty( $record['target_id'] ) && time() < (int) $record['expires_at'] + HOUR_IN_SECONDS ) {
			continue;
		}
		if ( clone_post_unsaved_changes_delete_expired_idempotency_option( $row->option_name, $record ) ) {
			++$removed;
		}
	}

	return $removed;
}

/**
 * Validate the JSON request without accepting arbitrary edited post fields.
 *
 * @param array<string, mixed> $params Request params.
 * @return array<string, mixed>|WP_Error
 */
function clone_post_unsaved_changes_validate_request( $params ) {
	$source_id  = isset( $params['source_id'] ) ? absint( $params['source_id'] ) : 0;
	$request_id = isset( $params['request_id'] ) && is_string( $params['request_id'] ) ? $params['request_id'] : '';
	$copy_title = isset( $params['copy_title'] ) && is_string( $params['copy_title'] ) ? $params['copy_title'] : '';
	$editor     = isset( $params['editor'] ) && is_string( $params['editor'] ) ? $params['editor'] : '';
	$edited     = isset( $params['edited'] ) && is_array( $params['edited'] ) ? $params['edited'] : null;

	if ( ! $source_id || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $request_id ) || '' === trim( $copy_title ) || ! in_array( $editor, array( 'block', 'elementor' ), true ) || null === $edited ) {
		return new WP_Error(
			'clone_post_unsaved_changes_invalid_request',
			__( 'The Save As request is invalid.', 'clone-post-unsaved-changes' ),
			array( 'status' => 400 )
		);
	}

	$allowed = array( 'title', 'content', 'excerpt', 'featured_media', 'comment_status', 'ping_status', 'format', 'sticky', 'template', 'parent', 'menu_order', 'taxonomies', 'meta' );
	if ( 'elementor' === $editor ) {
		$allowed[] = 'elementor';
	}
	foreach ( array_keys( $edited ) as $key ) {
		if ( ! in_array( $key, $allowed, true ) ) {
			return new WP_Error(
				'clone_post_unsaved_changes_unsupported_dirty_fields',
				__( 'This post has unsaved fields that Save As cannot safely copy.', 'clone-post-unsaved-changes' ),
				array( 'status' => 400 )
			);
		}
	}

	foreach ( array( 'title', 'content', 'excerpt', 'format', 'template' ) as $string_field ) {
		if ( array_key_exists( $string_field, $edited ) && ! is_string( $edited[ $string_field ] ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The Save As request contains an invalid text field.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	foreach ( array( 'comment_status', 'ping_status' ) as $status_field ) {
		if ( array_key_exists( $status_field, $edited ) && ( ! is_string( $edited[ $status_field ] ) || ! in_array( $edited[ $status_field ], array( 'open', 'closed' ), true ) ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The Save As request contains an invalid discussion setting.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	foreach ( array( 'featured_media', 'parent' ) as $uint_field ) {
		if ( array_key_exists( $uint_field, $edited ) && ! clone_post_unsaved_changes_is_int_like( $edited[ $uint_field ], false ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The Save As request contains an invalid numeric field.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	if ( array_key_exists( 'menu_order', $edited ) && ! clone_post_unsaved_changes_is_int_like( $edited['menu_order'], true ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The Save As request contains an invalid menu order.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( isset( $edited['taxonomies'] ) && ! is_array( $edited['taxonomies'] ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The taxonomy changes are invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( isset( $edited['meta'] ) && ! is_array( $edited['meta'] ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The meta changes are invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( 'elementor' === $editor ) {
		$elementor_valid = isset( $edited['elementor'] ) ? clone_post_unsaved_changes_validate_elementor_payload( $edited['elementor'] ) : new WP_Error( 'clone_post_unsaved_changes_invalid_elementor_payload', __( 'The Elementor document snapshot is missing.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		if ( is_wp_error( $elementor_valid ) ) {
			return $elementor_valid;
		}
	} elseif ( isset( $edited['elementor'] ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'The Elementor snapshot is only valid for Elementor requests.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	return array(
		'source_id'  => $source_id,
		'request_id' => $request_id,
		'copy_title' => $copy_title,
		'editor'     => $editor,
		'edited'     => $edited,
	);
}

/**
 * Check whether a value is an integer (or base-10 integer string).
 *
 * @param mixed $value        Candidate value.
 * @param bool  $allow_signed Whether negative values are allowed.
 * @return bool
 */
function clone_post_unsaved_changes_is_int_like( $value, $allow_signed = false ) {
	if ( is_int( $value ) ) {
		return $allow_signed || 0 <= $value;
	}
	if ( is_string( $value ) && '' !== $value ) {
		$pattern = $allow_signed ? '/^-?\d+$/' : '/^\d+$/';
		return 1 === preg_match( $pattern, $value );
	}
	return false;
}

/**
 * Validate the frozen Elementor document snapshot accepted by the pinned adapter.
 *
 * @param mixed $payload Elementor data captured from the current editor.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_validate_elementor_payload( $payload ) {
	if ( ! is_array( $payload ) || array_diff( array_keys( $payload ), array( 'elements', 'settings' ) ) || ! array_key_exists( 'elements', $payload ) || ! array_key_exists( 'settings', $payload ) || ! is_array( $payload['elements'] ) || ! is_array( $payload['settings'] ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_elementor_payload', __( 'The Elementor document snapshot is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	$element_keys = array_keys( $payload['elements'] );
	if ( ! empty( $element_keys ) && range( 0, count( $element_keys ) - 1 ) !== $element_keys ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_elementor_payload', __( 'The Elementor element snapshot is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	$setting_keys = array_keys( $payload['settings'] );
	if ( ! empty( $setting_keys ) && range( 0, count( $setting_keys ) - 1 ) === $setting_keys ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_elementor_payload', __( 'The Elementor settings snapshot is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	foreach ( array( 'ID', 'post_id', 'post_status', 'post_author', 'post_title', 'post_name', 'post_date', 'post_modified', 'guid', 'post_content', 'post_excerpt' ) as $reserved ) {
		if ( array_key_exists( $reserved, $payload['settings'] ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_elementor_payload', __( 'The Elementor snapshot contains a protected post field.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}

	$encoded = wp_json_encode( $payload );
	if ( false === $encoded || strlen( $encoded ) > 5 * 1024 * 1024 || ! clone_post_unsaved_changes_elementor_payload_depth_is_safe( $payload, 0 ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_elementor_payload', __( 'The Elementor snapshot is too large or deeply nested.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	return true;
}

/**
 * Keep the pinned Elementor payload bounded before passing it to its API.
 *
 * @param mixed $value Current payload value.
 * @param int   $depth Current nesting depth.
 * @return bool
 */
function clone_post_unsaved_changes_elementor_payload_depth_is_safe( $value, $depth ) {
	if ( $depth > 64 ) {
		return false;
	}
	if ( ! is_array( $value ) ) {
		return true;
	}
	foreach ( $value as $child ) {
		if ( ! clone_post_unsaved_changes_elementor_payload_depth_is_safe( $child, $depth + 1 ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Reject post types and documents that need a dedicated adapter.
 *
 * @param WP_Post      $source Source post.
 * @param WP_Post_Type $type   Source type object.
 * @param string       $editor Requested editor adapter: 'block', 'elementor', or 'saved' for a copy of the saved post made outside an editor.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_validate_source( $source, $type, $editor ) {
	// A saved copy is made on the server and does not go through the REST API,
	// so only editor copies need a REST-enabled post type.
	if ( ! $type || ( 'saved' !== $editor && ! $type->show_in_rest ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_post_type', __( 'This post type is not supported by Save As.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	/**
	 * Optionally restrict or explicitly allow REST-enabled post types for Save As.
	 *
	 * Return an array of post-type slugs to replace the default `public` check,
	 * or return null to use the default rule (`$type->public && $type->show_in_rest`).
	 * Security boundaries (attachments, revisions, autosaves, trashed posts,
	 * product variations) remain enforced regardless.
	 *
	 * @param string[]|null $supported_post_types Explicit post-type list or null.
	 * @param WP_Post       $source               Source post object.
	 */
	$supported_types = apply_filters( 'clone_post_unsaved_changes_supported_post_types', null, $source );
	if ( null !== $supported_types ) {
		if ( ! is_array( $supported_types ) || ! in_array( $source->post_type, $supported_types, true ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_unsupported_post_type', __( 'This post type is not supported by Save As.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	} elseif ( ! $type->public ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_post_type', __( 'This post type is not supported by Save As.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( 'product_variation' === $source->post_type ) {
		return new WP_Error( 'clone_post_unsaved_changes_woocommerce_unsupported', __( 'WooCommerce products require WooCommerce’s own duplicate workflow.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( 'product' === $source->post_type ) {
		if ( ! clone_post_unsaved_changes_woocommerce_is_available() ) {
			return new WP_Error( 'clone_post_unsaved_changes_woocommerce_unsupported', __( 'WooCommerce’s product duplicate API is not available.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
		if ( 'block' !== $editor ) {
			return new WP_Error( 'clone_post_unsaved_changes_unsupported_editor', __( 'Save As currently supports the block editor only.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
		// WooCommerce owns this unprefixed capability filter; mirror its native
		// duplicate workflow while keeping our own globals prefixed.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce-owned hook.
		$duplicate_cap = apply_filters( 'woocommerce_duplicate_product_capability', 'manage_woocommerce' );
		if ( ! is_string( $duplicate_cap ) || '' === $duplicate_cap || ! current_user_can( $duplicate_cap ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_woocommerce_unsupported', __( 'This WooCommerce product cannot be duplicated safely.', 'clone-post-unsaved-changes' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( ! wc_get_product( $source->ID ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_woocommerce_unsupported', __( 'This WooCommerce product cannot be duplicated safely.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	// 'saved' copies a saved post without an editor snapshot (list, admin bar
	// and WP-CLI copies), so the post type does not need the block editor.
	if ( 'block' === $editor ) {
		if ( ! function_exists( 'use_block_editor_for_post_type' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/post.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( function_exists( 'use_block_editor_for_post_type' ) && ! use_block_editor_for_post_type( $source->post_type ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_unsupported_editor', __( 'Save As currently supports the block editor only.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	if ( in_array( $source->post_status, array( 'trash', 'auto-draft' ), true ) || 'attachment' === $source->post_type || wp_is_post_revision( $source ) || wp_is_post_autosave( $source ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_source', __( 'This source post cannot be copied.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	$is_elementor = 'elementor_library' === $source->post_type || metadata_exists( 'post', $source->ID, '_elementor_data' ) || metadata_exists( 'post', $source->ID, '_elementor_edit_mode' );
	if ( $is_elementor && 'elementor' !== $editor ) {
		return new WP_Error( 'clone_post_unsaved_changes_elementor_unsupported', __( 'Elementor documents require the Elementor Save As adapter.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( 'elementor' === $editor && ! $is_elementor ) {
		return new WP_Error( 'clone_post_unsaved_changes_elementor_unsupported', __( 'This post is not an Elementor document.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( 'elementor' === $editor ) {
		$elementor = clone_post_unsaved_changes_validate_elementor_document( $source );
		if ( is_wp_error( $elementor ) ) {
			return $elementor;
		}
	}

	return true;
}

/**
 * Reject changed meta that the server is not explicitly configured to copy.
 *
 * @param array<string, mixed> $edited Editor overlay.
 * @param WP_Post              $source Source post.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_validate_meta_overlay( $edited, $source ) {
	if ( empty( $edited['meta'] ) ) {
		return true;
	}
	foreach ( array_keys( $edited['meta'] ) as $key ) {
		if ( ! is_string( $key ) || ! clone_post_unsaved_changes_meta_is_allowed( $key, $source ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_meta_unsupported', __( 'This post has changed meta that Save As is not configured to copy.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	return true;
}

/**
 * Return an idempotent prior response or a conflict.
 *
 * @param mixed  $existing Stored request state.
 * @param string $hash     Canonical payload hash.
 * @return WP_REST_Response|WP_Error
 */
function clone_post_unsaved_changes_existing_request_response( $existing, $hash ) {
	if ( ! is_array( $existing ) || empty( $existing['hash'] ) || ! hash_equals( (string) $existing['hash'], $hash ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_idempotency_conflict', __( 'This request ID was already used for different copy data.', 'clone-post-unsaved-changes' ), array( 'status' => 409 ) );
	}

	$target_id = isset( $existing['target_id'] ) ? absint( $existing['target_id'] ) : 0;
	if ( ! $target_id ) {
		return new WP_Error( 'clone_post_unsaved_changes_request_in_progress', __( 'This Save As request is still being processed.', 'clone-post-unsaved-changes' ), array( 'status' => 409 ) );
	}

	if ( ! get_post( $target_id ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_idempotency_conflict', __( 'This request ID cannot be reused.', 'clone-post-unsaved-changes' ), array( 'status' => 409 ) );
	}

	$editor  = isset( $existing['editor'] ) && 'elementor' === $existing['editor'] ? 'elementor' : 'block';
	$adapter = isset( $existing['adapter'] ) && in_array( $existing['adapter'], array( 'core', 'elementor', 'woocommerce' ), true ) ? $existing['adapter'] : ( 'elementor' === $editor ? 'elementor' : 'core' );

	return new WP_REST_Response(
		array(
			'id'       => $target_id,
			'edit_url' => clone_post_unsaved_changes_edit_url( $target_id, $editor ),
			'editor'   => 'elementor' === $editor ? 'elementor' : 'core',
			'adapter'  => $adapter,
		),
		200
	);
}

/**
 * Check that WooCommerce's documented native product duplicator is loaded.
 *
 * @return bool
 */
function clone_post_unsaved_changes_woocommerce_is_available() {
	return function_exists( 'wc_get_product' ) && class_exists( 'WC_Admin_Duplicate_Product' ) && method_exists( 'WC_Admin_Duplicate_Product', 'product_duplicate' );
}

/**
 * Reject unsaved product-owned fields and core fields with no product meaning.
 *
 * The native WooCommerce duplicator owns product data and meta. This endpoint
 * may overlay only the same post-level fields it already understands safely.
 *
 * @param array<string,mixed> $edited Editor overlay.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_validate_woocommerce_overlay( $edited ) {
	if ( ! empty( $edited['meta'] ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_meta_unsupported', __( 'Unsaved WooCommerce product meta cannot be copied safely.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( isset( $edited['sticky'] ) && true === clone_post_unsaved_changes_normalize_boolean( $edited['sticky'] ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_dirty_fields', __( 'Sticky status is not supported for WooCommerce products.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( isset( $edited['format'] ) && ! in_array( (string) $edited['format'], array( '', 'standard' ), true ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_dirty_fields', __( 'Post formats are not supported for WooCommerce products.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( isset( $edited['template'] ) && '' !== (string) $edited['template'] ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_dirty_fields', __( 'Post templates are not supported for WooCommerce products.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	return true;
}

/**
 * Duplicate a saved WooCommerce product with WooCommerce's native workflow.
 *
 * @param WP_Post             $source Source product post.
 * @param array<string,mixed> $valid  Validated request data.
 * @return int|WP_Error
 */
function clone_post_unsaved_changes_insert_woocommerce_draft( $source, $valid ) {
	$source_fingerprint = clone_post_unsaved_changes_source_fingerprint( $source->ID );
	if ( is_wp_error( $source_fingerprint ) ) {
		return $source_fingerprint;
	}

	$product = wc_get_product( $source->ID );
	if ( ! $product ) {
		return new WP_Error( 'clone_post_unsaved_changes_woocommerce_unsupported', __( 'This WooCommerce product cannot be duplicated safely.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	$target_id         = 0;
	$tracked_duplicate = null;
	$track_duplicate   = static function ( $duplicate, $original ) use ( $source, &$tracked_duplicate ) {
		if ( is_object( $original ) && method_exists( $original, 'get_id' ) && $source->ID === (int) $original->get_id() ) {
			$tracked_duplicate = $duplicate;
		}
	};
	$track_new_product = static function ( $product_id, $duplicate ) use ( &$target_id, &$tracked_duplicate ) {
		if ( is_object( $tracked_duplicate ) && $duplicate === $tracked_duplicate ) {
			$target_id = absint( $product_id );
		}
	};
	add_action( 'woocommerce_product_duplicate_before_save', $track_duplicate, PHP_INT_MAX, 2 );
	add_action( 'woocommerce_new_product', $track_new_product, PHP_INT_MAX, 2 );

	try {
		$duplicator = new WC_Admin_Duplicate_Product();
		$duplicate  = $duplicator->product_duplicate( $product );
		if ( ! is_object( $duplicate ) || ! method_exists( $duplicate, 'get_id' ) ) {
			$error = new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'WooCommerce could not create the new draft.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
		} else {
			$target_id = absint( $duplicate->get_id() );
			$error     = 0 === $target_id ? new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'WooCommerce could not create the new draft.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) ) : null;
		}
	} catch ( Throwable $exception ) {
		$error = new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'WooCommerce could not create the new draft.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}
	remove_action( 'woocommerce_product_duplicate_before_save', $track_duplicate, PHP_INT_MAX );
	remove_action( 'woocommerce_new_product', $track_new_product, PHP_INT_MAX );

	if ( isset( $error ) && is_wp_error( $error ) ) {
		clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id );
		return $error;
	}

	$target = get_post( $target_id );
	if ( ! $target || 'product' !== $target->post_type || 'draft' !== $target->post_status ) {
		clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id );
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'WooCommerce changed the new draft unexpectedly.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}
	$source_unchanged = clone_post_unsaved_changes_source_unchanged( $source->ID, $source_fingerprint );
	if ( is_wp_error( $source_unchanged ) ) {
		clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id );
		return $source_unchanged;
	}

	$overlay = clone_post_unsaved_changes_apply_woocommerce_core_overlay( $target_id, $source, $valid );
	if ( is_wp_error( $overlay ) ) {
		clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id );
		return $overlay;
	}
	clone_post_unsaved_changes_sync_post_language( $target_id, $source );
	$source_unchanged = clone_post_unsaved_changes_source_unchanged( $source->ID, $source_fingerprint );
	if ( is_wp_error( $source_unchanged ) ) {
		clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id );
		return $source_unchanged;
	}

	return $target_id;
}

/**
 * Apply supported post-level edits without touching WooCommerce-owned data.
 *
 * @param int                 $target_id Target product ID.
 * @param WP_Post             $source    Source product post.
 * @param array<string,mixed> $valid     Validated request data.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_apply_woocommerce_core_overlay( $target_id, $source, $valid ) {
	$edited = $valid['edited'];
	$fields = array(
		'ID'          => $target_id,
		'post_author' => get_current_user_id(),
		'post_title'  => $valid['copy_title'],
	);
	$map    = array(
		'content'        => 'post_content',
		'excerpt'        => 'post_excerpt',
		'comment_status' => 'comment_status',
		'ping_status'    => 'ping_status',
		'parent'         => 'post_parent',
		'menu_order'     => 'menu_order',
	);
	foreach ( $map as $edited_key => $post_key ) {
		if ( array_key_exists( $edited_key, $edited ) ) {
			if ( 'parent' === $edited_key ) {
				$fields[ $post_key ] = absint( $edited[ $edited_key ] );
			} elseif ( 'menu_order' === $edited_key ) {
				$fields[ $post_key ] = (int) $edited[ $edited_key ];
			} else {
				$fields[ $post_key ] = $edited[ $edited_key ];
			}
		}
	}

	$allow_safe_css = ! current_user_can( 'unfiltered_html' );
	if ( $allow_safe_css ) {
		add_filter( 'safecss_filter_attr_allow_css', 'clone_post_unsaved_changes_allow_safe_inline_color_css', 10, 2 );
	}
	try {
		$updated = wp_update_post( wp_slash( $fields ), true );
	} finally {
		if ( $allow_safe_css ) {
			remove_filter( 'safecss_filter_attr_allow_css', 'clone_post_unsaved_changes_allow_safe_inline_color_css', 10 );
		}
	}
	if ( is_wp_error( $updated ) || (int) $updated !== $target_id ) {
		return is_wp_error( $updated ) ? $updated : new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'WooCommerce could not update the new draft.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	$taxonomy_result = clone_post_unsaved_changes_apply_woocommerce_taxonomy_overlay( $target_id, $source, $edited );
	if ( is_wp_error( $taxonomy_result ) ) {
		return $taxonomy_result;
	}
	$thumbnail_result = clone_post_unsaved_changes_apply_woocommerce_thumbnail_overlay( $target_id, $source, $edited );
	if ( is_wp_error( $thumbnail_result ) ) {
		return $thumbnail_result;
	}

	$target = get_post( $target_id );
	if ( ! $target || 'draft' !== $target->post_status ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'WooCommerce changed the new draft unexpectedly.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	return true;
}

/**
 * Apply the existing REST taxonomy overlay rules to a native product duplicate.
 *
 * @param int                 $target_id Target product ID.
 * @param WP_Post             $source    Source product post.
 * @param array<string,mixed> $edited    Editor overlay.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_apply_woocommerce_taxonomy_overlay( $target_id, $source, $edited ) {
	$taxonomies = get_object_taxonomies( $source->post_type, 'objects' );
	$overlays   = isset( $edited['taxonomies'] ) ? $edited['taxonomies'] : array();
	$rest_bases = array();
	foreach ( $taxonomies as $taxonomy ) {
		if ( $taxonomy->show_in_rest && ! clone_post_unsaved_changes_taxonomy_is_excluded( $taxonomy->name, $source ) ) {
			$rest_bases[] = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
		}
	}
	foreach ( array_keys( $overlays ) as $rest_base ) {
		if ( ! in_array( $rest_base, $rest_bases, true ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'A taxonomy is not available for this post type.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	foreach ( $taxonomies as $taxonomy ) {
		if ( clone_post_unsaved_changes_taxonomy_is_excluded( $taxonomy->name, $source ) ) {
			continue;
		}
		$rest_base = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
		if ( ! $taxonomy->show_in_rest || ! array_key_exists( $rest_base, $overlays ) ) {
			continue;
		}
		$terms = $overlays[ $rest_base ];
		if ( ! is_array( $terms ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'A taxonomy value is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( $taxonomy->cap->assign_terms ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_forbidden_term', __( 'You cannot assign one of the copied terms.', 'clone-post-unsaved-changes' ), array( 'status' => 403 ) );
		}
		$terms = array_values( array_unique( array_map( 'absint', $terms ) ) );
		foreach ( $terms as $term_id ) {
			$term = get_term( $term_id, $taxonomy->name );
			if ( ! $term || is_wp_error( $term ) || ! current_user_can( 'assign_term', $term->term_id ) ) {
				return new WP_Error( 'clone_post_unsaved_changes_forbidden_term', __( 'You cannot assign one of the copied terms.', 'clone-post-unsaved-changes' ), array( 'status' => 403 ) );
			}
		}
		$set = wp_set_object_terms( $target_id, $terms, $taxonomy->name, false );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
	}

	return true;
}

/**
 * Apply the existing featured-media overlay rule to a native product duplicate.
 *
 * @param int                 $target_id Target product ID.
 * @param WP_Post             $source    Source product post.
 * @param array<string,mixed> $edited    Editor overlay.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_apply_woocommerce_thumbnail_overlay( $target_id, $source, $edited ) {
	$thumbnail_id = array_key_exists( 'featured_media', $edited ) ? absint( $edited['featured_media'] ) : get_post_thumbnail_id( $source );
	if ( $thumbnail_id && 'attachment' !== get_post_type( $thumbnail_id ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_featured_media', __( 'The featured media is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( $thumbnail_id ) {
		if ( false === set_post_thumbnail( $target_id, $thumbnail_id ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'The featured media could not be copied.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
		}
	} elseif ( array_key_exists( 'featured_media', $edited ) && metadata_exists( 'post', $target_id, '_thumbnail_id' ) && ! delete_post_thumbnail( $target_id ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'The featured media could not be removed.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}
	if ( (int) get_post_thumbnail_id( $target_id ) !== $thumbnail_id ) {
		return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'The featured media could not be copied.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	return true;
}

/**
 * Delete a failed native duplicate and any variations it created.
 *
 * @param int $target_id Native duplicate product ID.
 * @return void
 */
function clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id ) {
	$target_id = absint( $target_id );
	if ( ! $target_id ) {
		return;
	}
	$children = get_posts(
		array(
			'post_type'      => 'product_variation',
			'post_parent'    => $target_id,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $children as $child_id ) {
		wp_delete_post( (int) $child_id, true );
	}
	$product = function_exists( 'wc_get_product' ) ? wc_get_product( $target_id ) : false;
	if ( $product && method_exists( $product, 'delete' ) ) {
		$product->delete( true );
		return;
	}
	wp_delete_post( $target_id, true );
}

/**
 * Delete a partially populated draft, Elementor CSS cache, and sticky_posts reference.
 *
 * WordPress core's wp_delete_post() does not remove the post ID from the
 * `sticky_posts` option, so rollback must unstick explicitly.
 *
 * @param int    $target_id Draft post ID.
 * @param string $adapter   Active adapter ('core', 'woocommerce', 'elementor').
 * @return void
 */
function clone_post_unsaved_changes_rollback_draft( $target_id, $adapter = 'core' ) {
	$target_id = absint( $target_id );
	if ( ! $target_id ) {
		return;
	}
	if ( function_exists( 'unstick_post' ) ) {
		unstick_post( $target_id );
	}
	if ( 'elementor' === $adapter ) {
		$css_class = 'Elementor\\Core\\Files\\CSS\\Post';
		if ( class_exists( $css_class ) && method_exists( $css_class, 'create' ) ) {
			try {
				$post_css = $css_class::create( $target_id );
				if ( is_object( $post_css ) && method_exists( $post_css, 'delete' ) ) {
					$post_css->delete();
				}
			} catch ( Throwable $exception ) {
				// Best-effort CSS file cleanup before deleting the draft.
				unset( $exception );
			}
		}
	}
	if ( 'woocommerce' === $adapter ) {
		clone_post_unsaved_changes_cleanup_woocommerce_duplicate( $target_id );
		return;
	}
	wp_delete_post( $target_id, true );
}

/**
 * Allow safe rgb/rgba/hsl/hsla inline color declarations under KSES for users
 * without `unfiltered_html` so Gutenberg highlight marks are preserved.
 *
 * @param bool   $allow_css       Whether the CSS declaration is already allowed.
 * @param string $css_test_string CSS declaration with other allowed functions stripped.
 * @return bool
 */
function clone_post_unsaved_changes_allow_safe_inline_color_css( $allow_css, $css_test_string ) {
	if ( $allow_css || ! is_string( $css_test_string ) || '' === $css_test_string ) {
		return $allow_css;
	}

	$stripped = preg_replace(
		'/\b(?:rgba?|hsla?)\(\s*[0-9.%\s,\/+-]+\s*\)/',
		'',
		$css_test_string
	);

	if ( null === $stripped || $stripped === $css_test_string ) {
		return $allow_css;
	}

	return 0 === preg_match( '%[\\\(&=}]|/\*%', $stripped );
}

/**
 * Insert and populate the new draft, deleting it on any population failure.
 *
 * @param WP_Post              $source Source post.
 * @param array<string, mixed> $valid  Validated request data.
 * @return int|WP_Error
 */
function clone_post_unsaved_changes_insert_draft( $source, $valid ) {
	global $wpdb;

	$edited = $valid['edited'];
	$fields = array(
		'post_type'      => $source->post_type,
		'post_status'    => 'draft',
		'post_author'    => get_current_user_id(),
		'post_title'     => $valid['copy_title'],
		'post_content'   => $source->post_content,
		'post_excerpt'   => $source->post_excerpt,
		'comment_status' => $source->comment_status,
		'ping_status'    => $source->ping_status,
		'post_parent'    => (int) $source->post_parent,
		'menu_order'     => (int) $source->menu_order,
	);

	// Preserve post_content_filtered (e.g. Jetpack Markdown source) only when
	// the block editor did not modify post_content.
	if ( ( ! array_key_exists( 'content', $edited ) || $edited['content'] === $source->post_content ) && '' !== (string) $source->post_content_filtered ) {
		$fields['post_content_filtered'] = $source->post_content_filtered;
	}

	$map = array(
		'content'        => 'post_content',
		'excerpt'        => 'post_excerpt',
		'comment_status' => 'comment_status',
		'ping_status'    => 'ping_status',
		'parent'         => 'post_parent',
		'menu_order'     => 'menu_order',
	);
	foreach ( $map as $edited_key => $post_key ) {
		if ( array_key_exists( $edited_key, $edited ) ) {
			if ( 'parent' === $edited_key ) {
				$fields[ $post_key ] = absint( $edited[ $edited_key ] );
			} elseif ( 'menu_order' === $edited_key ) {
				$fields[ $post_key ] = (int) $edited[ $edited_key ];
			} else {
				$fields[ $post_key ] = $edited[ $edited_key ];
			}
		}
	}

	// Avoid duplicate menu_order triggering a full re-index under Simple Custom Post Order.
	if ( ! array_key_exists( 'menu_order', $edited ) && class_exists( 'SCPO_Engine' ) && isset( $wpdb->posts ) ) {
		$scpo_options = get_option( 'scporder_options', array() );
		$scpo_objects = isset( $scpo_options['objects'] ) && is_array( $scpo_options['objects'] ) ? $scpo_options['objects'] : array();
		if ( in_array( $source->post_type, $scpo_objects, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match Simple Custom Post Order sequential max lookup.
			$max_order            = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(menu_order) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish', 'pending', 'draft', 'private', 'future')",
					$source->post_type
				)
			);
			$fields['menu_order'] = (int) $max_order + 1;
		}
	}

	/**
	 * Filter the wp_insert_post() arguments before creating the new draft.
	 *
	 * `post_type` and `post_status` ('draft') are enforced after filtering so
	 * Save As never publishes or changes the post type unexpectedly.
	 *
	 * @param array<string, mixed> $fields Arguments for wp_insert_post().
	 * @param WP_Post              $source Source post object.
	 * @param array<string, mixed> $valid  Validated request data.
	 */
	$filtered_fields = apply_filters( 'clone_post_unsaved_changes_draft_args', $fields, $source, $valid );
	if ( is_array( $filtered_fields ) ) {
		$fields = $filtered_fields;
	}
	$fields['post_type']   = $source->post_type;
	$fields['post_status'] = 'draft';

	$allow_safe_css  = ! current_user_can( 'unfiltered_html' );
	$toggle_markdown = class_exists( 'WPCom_Markdown' )
		&& method_exists( 'WPCom_Markdown', 'get_instance' )
		&& method_exists( 'WPCom_Markdown', 'unload_markdown_for_posts' )
		&& method_exists( 'WPCom_Markdown', 'load_markdown_for_posts' );

	if ( $allow_safe_css ) {
		add_filter( 'safecss_filter_attr_allow_css', 'clone_post_unsaved_changes_allow_safe_inline_color_css', 10, 2 );
	}
	if ( $toggle_markdown ) {
		\WPCom_Markdown::get_instance()->unload_markdown_for_posts();
	}
	try {
		$target_id = wp_insert_post( wp_slash( $fields ), true );
	} finally {
		if ( $toggle_markdown ) {
			\WPCom_Markdown::get_instance()->load_markdown_for_posts();
		}
		if ( $allow_safe_css ) {
			remove_filter( 'safecss_filter_attr_allow_css', 'clone_post_unsaved_changes_allow_safe_inline_color_css', 10 );
		}
	}
	if ( is_wp_error( $target_id ) ) {
		return $target_id;
	}

	$result = clone_post_unsaved_changes_populate_draft( $target_id, $source, $edited );
	if ( is_wp_error( $result ) ) {
		clone_post_unsaved_changes_rollback_draft( $target_id, 'core' );
		return $result;
	}

	return $target_id;
}

/**
 * Preserve the source post's language assignment in Polylang or WPML without
 * linking the cloned draft into the source post's translation group.
 *
 * @param int     $target_id New draft post ID.
 * @param WP_Post $source    Source post object.
 * @return string Language taxonomy slug handled explicitly (e.g. 'language'), or empty string.
 */
function clone_post_unsaved_changes_sync_post_language( $target_id, $source ) {
	if ( function_exists( 'pll_get_post_language' ) && function_exists( 'pll_set_post_language' ) ) {
		$source_lang = pll_get_post_language( $source->ID );
		if ( is_string( $source_lang ) && '' !== $source_lang ) {
			pll_set_post_language( $target_id, $source_lang );
			return 'language';
		}
	}

	if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_post_language_details' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML-owned hook.
		$lang_details = apply_filters( 'wpml_post_language_details', null, $source->ID );
		if ( is_array( $lang_details ) && ! empty( $lang_details['language_code'] ) ) {
			$wpml_args = array(
				'element_id'           => $target_id,
				'element_type'         => 'post_' . $source->post_type,
				'trid'                 => null,
				'language_code'        => $lang_details['language_code'],
				'source_language_code' => null,
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML-owned hook.
			do_action( 'wpml_set_element_language_details', $wpml_args );
		}
	}

	return '';
}

/**
 * Return the default list of internal/sync-breaking taxonomies that must not
 * be copied generically.
 *
 * - `post_format` is handled explicitly via `set_post_format()`.
 * - `post_translations` (Polylang) binds posts into shared translation groups;
 *   copying it would link the new draft to the original post's translations.
 *
 * @return string[]
 */
function clone_post_unsaved_changes_default_excluded_taxonomies() {
	return array(
		'post_format',
		'post_translations',
	);
}

/**
 * Check whether a taxonomy should be excluded from generic term copying.
 *
 * @param string  $taxonomy_name Taxonomy slug.
 * @param WP_Post $source        Source post.
 * @return bool
 */
function clone_post_unsaved_changes_taxonomy_is_excluded( $taxonomy_name, $source ) {
	$defaults = clone_post_unsaved_changes_default_excluded_taxonomies();

	/**
	 * Filter the excluded taxonomy names (supports `*` wildcards).
	 *
	 * Core internal taxonomies (`post_format`, `post_translations`) remain
	 * excluded even if removed by a filter.
	 *
	 * @param string[] $patterns  Excluded taxonomy names or patterns.
	 * @param int      $source_id Source post ID.
	 * @param string   $post_type Source post type.
	 */
	$filtered = apply_filters( 'clone_post_unsaved_changes_excluded_taxonomies', $defaults, $source->ID, $source->post_type );
	$patterns = is_array( $filtered ) ? array_unique( array_merge( $defaults, $filtered ) ) : $defaults;

	foreach ( $patterns as $pattern ) {
		if ( ! is_string( $pattern ) || '' === $pattern ) {
			continue;
		}
		if ( false === strpos( $pattern, '*' ) ) {
			if ( $pattern === $taxonomy_name ) {
				return true;
			}
			continue;
		}
		$regex = '/^' . str_replace( '\\*', '.*', preg_quote( $pattern, '/' ) ) . '$/';
		if ( 1 === preg_match( $regex, $taxonomy_name ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Populate terms, core metadata, and allowed post meta.
 *
 * @param int                  $target_id New post ID.
 * @param WP_Post              $source    Source post.
 * @param array<string, mixed> $edited    Editor overlay.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_populate_draft( $target_id, $source, $edited ) {
	$taxonomies = get_object_taxonomies( $source->post_type, 'objects' );
	$overlays   = isset( $edited['taxonomies'] ) ? $edited['taxonomies'] : array();
	$rest_bases = array();
	foreach ( $taxonomies as $taxonomy ) {
		if ( $taxonomy->show_in_rest && ! clone_post_unsaved_changes_taxonomy_is_excluded( $taxonomy->name, $source ) ) {
			$rest_bases[] = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
		}
	}
	foreach ( array_keys( $overlays ) as $rest_base ) {
		if ( ! in_array( $rest_base, $rest_bases, true ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'A taxonomy is not available for this post type.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}

	// wp_insert_post() assigns the site's default category automatically on
	// posts; clear it first so excluding `category` doesn't retain it.
	if ( is_object_in_taxonomy( $source->post_type, 'category' ) ) {
		wp_set_object_terms( $target_id, array(), 'category' );
	}

	$handled_lang_taxonomy = clone_post_unsaved_changes_sync_post_language( $target_id, $source );

	foreach ( $taxonomies as $taxonomy ) {
		if ( clone_post_unsaved_changes_taxonomy_is_excluded( $taxonomy->name, $source ) ) {
			continue;
		}
		if ( '' !== $handled_lang_taxonomy && $handled_lang_taxonomy === $taxonomy->name ) {
			continue;
		}

		$rest_base     = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;
		$has_overlay   = $taxonomy->show_in_rest && array_key_exists( $rest_base, $overlays );
		$is_user_faced = $taxonomy->public || $taxonomy->show_ui || $taxonomy->show_in_rest;

		if ( $has_overlay ) {
			$terms = $overlays[ $rest_base ];
		} else {
			$terms = wp_get_object_terms(
				$source->ID,
				$taxonomy->name,
				array(
					'fields'  => 'ids',
					'orderby' => 'term_order',
				)
			);
			if ( is_wp_error( $terms ) ) {
				return $terms;
			}
		}

		if ( ! is_array( $terms ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_request', __( 'A taxonomy value is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}

		// Enforce assign_terms before iterating so empty arrays cannot clear
		// restricted taxonomies without permission.
		if ( ( $has_overlay || $is_user_faced ) && ! current_user_can( $taxonomy->cap->assign_terms ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_forbidden_term', __( 'You cannot assign one of the copied terms.', 'clone-post-unsaved-changes' ), array( 'status' => 403 ) );
		}

		$terms = array_values( array_unique( array_map( 'absint', $terms ) ) );
		foreach ( $terms as $term_id ) {
			$term = get_term( $term_id, $taxonomy->name );
			if ( ! $term || is_wp_error( $term ) ) {
				return new WP_Error( 'clone_post_unsaved_changes_forbidden_term', __( 'You cannot assign one of the copied terms.', 'clone-post-unsaved-changes' ), array( 'status' => 403 ) );
			}
			if ( ( $has_overlay || $is_user_faced ) && ! current_user_can( 'assign_term', $term->term_id ) ) {
				return new WP_Error( 'clone_post_unsaved_changes_forbidden_term', __( 'You cannot assign one of the copied terms.', 'clone-post-unsaved-changes' ), array( 'status' => 403 ) );
			}
		}
		$set = wp_set_object_terms( $target_id, $terms, $taxonomy->name, false );
		if ( is_wp_error( $set ) ) {
			return $set;
		}
	}

	$supports_formats = post_type_supports( $source->post_type, 'post-formats' );
	if ( ! $supports_formats ) {
		if ( array_key_exists( 'format', $edited ) && ! in_array( (string) $edited['format'], array( '', 'standard' ), true ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_format', __( 'Post formats are not supported for this post type.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	} else {
		$format = array_key_exists( 'format', $edited ) ? (string) $edited['format'] : (string) get_post_format( $source );
		if ( '' !== $format && 'standard' !== $format && ! in_array( sanitize_key( $format ), get_post_format_slugs(), true ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_format', __( 'The post format is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
		$format_result = set_post_format( $target_id, $format ? $format : false );
		if ( is_wp_error( $format_result ) || false === $format_result ) {
			return new WP_Error(
				'clone_post_unsaved_changes_incomplete_clone',
				__( 'The post format could not be copied.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}
		$expected_format = 'standard' === $format ? '' : sanitize_key( $format );
		if ( (string) get_post_format( $target_id ) !== $expected_format ) {
			return new WP_Error(
				'clone_post_unsaved_changes_incomplete_clone',
				__( 'The post format could not be copied.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}
	}

	if ( 'post' !== $source->post_type && array_key_exists( 'sticky', $edited ) ) {
		$sticky_value = clone_post_unsaved_changes_normalize_boolean( $edited['sticky'] );
		if ( false !== $sticky_value ) {
			return new WP_Error( 'clone_post_unsaved_changes_unsupported_dirty_fields', __( 'Sticky status is only supported for posts.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}
	if ( 'post' === $source->post_type ) {
		$sticky = array_key_exists( 'sticky', $edited ) ? clone_post_unsaved_changes_normalize_boolean( $edited['sticky'] ) : is_sticky( $source->ID );
		if ( null === $sticky ) {
			return new WP_Error( 'clone_post_unsaved_changes_invalid_sticky', __( 'The sticky status is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
		$post_type = get_post_type_object( $source->post_type );
		if ( $sticky && $post_type && ! current_user_can( $post_type->cap->edit_others_posts ) && ! current_user_can( $post_type->cap->publish_posts ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_forbidden_sticky', __( 'You cannot make this draft sticky.', 'clone-post-unsaved-changes' ), array( 'status' => 403 ) );
		}
		if ( $sticky ) {
			stick_post( $target_id );
		} else {
			unstick_post( $target_id );
		}
		if ( is_sticky( $target_id ) !== $sticky ) {
			return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'The sticky status could not be copied.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
		}
	}

	$thumbnail_id = array_key_exists( 'featured_media', $edited ) ? absint( $edited['featured_media'] ) : get_post_thumbnail_id( $source );
	if ( $thumbnail_id && 'attachment' !== get_post_type( $thumbnail_id ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_invalid_featured_media', __( 'The featured media is invalid.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	if ( $thumbnail_id ) {
		$thumbnail_result = set_post_thumbnail( $target_id, $thumbnail_id );
		if ( false === $thumbnail_result ) {
			return new WP_Error(
				'clone_post_unsaved_changes_incomplete_clone',
				__( 'The featured media could not be copied.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}
	} elseif ( array_key_exists( 'featured_media', $edited ) && metadata_exists( 'post', $target_id, '_thumbnail_id' ) && ! delete_post_thumbnail( $target_id ) ) {
		return new WP_Error(
			'clone_post_unsaved_changes_incomplete_clone',
			__( 'The featured media could not be removed.', 'clone-post-unsaved-changes' ),
			array( 'status' => 500 )
		);
	}
	if ( (int) get_post_thumbnail_id( $target_id ) !== $thumbnail_id ) {
		return new WP_Error(
			'clone_post_unsaved_changes_incomplete_clone',
			__( 'The featured media could not be copied.', 'clone-post-unsaved-changes' ),
			array( 'status' => 500 )
		);
	}

	$template = array_key_exists( 'template', $edited ) ? (string) $edited['template'] : get_page_template_slug( $source );
	if ( '' !== $template ) {
		if ( false === update_post_meta( $target_id, '_wp_page_template', wp_slash( $template ) ) ) {
			return new WP_Error(
				'clone_post_unsaved_changes_incomplete_clone',
				__( 'The page template could not be copied.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}
	} elseif ( metadata_exists( 'post', $target_id, '_wp_page_template' ) && ! delete_post_meta( $target_id, '_wp_page_template' ) ) {
		return new WP_Error(
			'clone_post_unsaved_changes_incomplete_clone',
			__( 'The page template could not be cleared.', 'clone-post-unsaved-changes' ),
			array( 'status' => 500 )
		);
	}

	$meta_result = clone_post_unsaved_changes_copy_allowed_meta( $target_id, $source, $edited );
	if ( is_wp_error( $meta_result ) ) {
		return $meta_result;
	}

	return true;
}

/**
 * Normalize the REST boolean values accepted for the sticky attribute.
 *
 * @param mixed $value Raw sticky overlay value.
 * @return bool|null
 */
function clone_post_unsaved_changes_normalize_boolean( $value ) {
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( ! in_array( $value, array( 0, 1, '0', '1', 'false', 'true' ), true ) ) {
		return null;
	}
	return rest_sanitize_boolean( $value );
}

/**
 * Check recursively whether an unserialized structure contains an incomplete
 * class instance (`__PHP_Incomplete_Class`).
 *
 * @param mixed $value Unserialized value inspected with `allowed_classes => false`.
 * @return bool
 */
function clone_post_unsaved_changes_contains_incomplete_class( $value ) {
	if ( $value instanceof __PHP_Incomplete_Class ) {
		return true;
	}
	if ( ! is_array( $value ) ) {
		return false;
	}
	foreach ( $value as $item ) {
		if ( clone_post_unsaved_changes_contains_incomplete_class( $item ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Copy saved post meta rows and apply allowed unsaved REST meta overlays.
 *
 * Saved rows are inspected with `allowed_classes => false` and passed via
 * `wp_slash()` so arrays, JSON strings, and values containing backslashes are
 * preserved without double-serialization, slash loss, or object instantiation.
 *
 * @param int                  $target_id New post ID.
 * @param WP_Post              $source    Source post.
 * @param array<string, mixed> $edited    Editor overlay.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_copy_allowed_meta( $target_id, $source, $edited ) {
	global $wpdb;

	$source_meta = get_post_meta( $source->ID );
	foreach ( $source_meta as $key => $values ) {
		$key = (string) $key;
		if ( ! clone_post_unsaved_changes_saved_meta_is_allowed( $key, $source ) ) {
			continue;
		}
		delete_post_meta( $target_id, $key );
		foreach ( $values as $value ) {
			if ( is_string( $value ) && is_serialized( $value ) ) {
				$trimmed = trim( $value );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Inspect serialized meta without instantiating classes.
				$unserialized = @unserialize( $trimmed, array( 'allowed_classes' => false ) );
				$is_valid     = ( false !== $unserialized || 'b:0;' === $trimmed );
				$has_object   = clone_post_unsaved_changes_contains_incomplete_class( $unserialized );

				if ( ! $is_valid || null === $unserialized || $has_object ) {
					if ( isset( $wpdb->postmeta ) && method_exists( $wpdb, 'insert' ) ) {
						$meta_row = array(
							'post_id'    => $target_id,
							// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Column name for postmeta insert, not a meta query filter.
							'meta_key'   => $key,
							// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Column name for postmeta insert, not a meta query filter.
							'meta_value' => $value,
						);
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert raw serialized objects/edge strings directly without instantiating PHP classes.
						$inserted = $wpdb->insert( $wpdb->postmeta, $meta_row, array( '%d', '%s', '%s' ) );
						if ( false === $inserted ) {
							return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'A permitted meta value could not be copied.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
						}
						wp_cache_delete( $target_id, 'post_meta' );
						continue;
					}
					continue;
				}
				$normalized = wp_slash( $unserialized );
			} else {
				$normalized = wp_slash( $value );
			}

			if ( false === add_post_meta( $target_id, $key, $normalized ) ) {
				return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'A permitted meta value could not be copied.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
			}
		}
	}

	if ( empty( $edited['meta'] ) ) {
		return true;
	}
	foreach ( $edited['meta'] as $key => $value ) {
		if ( ! is_string( $key ) || ! clone_post_unsaved_changes_meta_is_allowed( $key, $source ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_meta_unsupported', __( 'This post has changed meta that Save As is not configured to copy.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post_meta', $target_id, $key ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'You cannot update one of the copied meta keys.', 'clone-post-unsaved-changes' ), array( 'status' => rest_authorization_required_code() ) );
		}
		delete_post_meta( $target_id, $key );
		if ( null === $value ) {
			continue;
		}
		$registered = clone_post_unsaved_changes_registered_meta( $key, $source->post_type );
		$schema     = ( isset( $registered['show_in_rest'] ) && is_array( $registered['show_in_rest'] ) && isset( $registered['show_in_rest']['schema'] ) && is_array( $registered['show_in_rest']['schema'] ) )
			? $registered['show_in_rest']['schema']
			: null;

		$values = ! empty( $registered['single'] ) ? array( $value ) : ( is_array( $value ) ? $value : array( $value ) );
		if ( $schema && empty( $registered['single'] ) && function_exists( 'rest_validate_value_from_schema' ) && 'array' === ( isset( $schema['type'] ) ? $schema['type'] : '' ) ) {
			$valid_schema = rest_validate_value_from_schema( $values, $schema, $key );
			if ( is_wp_error( $valid_schema ) ) {
				return $valid_schema;
			}
			if ( function_exists( 'rest_sanitize_value_from_schema' ) ) {
				$sanitized = rest_sanitize_value_from_schema( $values, $schema, $key );
				if ( is_wp_error( $sanitized ) ) {
					return $sanitized;
				}
				$values = is_array( $sanitized ) ? $sanitized : $values;
			}
		}

		foreach ( $values as $meta_value ) {
			if ( $schema && ! empty( $registered['single'] ) && function_exists( 'rest_validate_value_from_schema' ) ) {
				$valid_schema = rest_validate_value_from_schema( $meta_value, $schema, $key );
				if ( is_wp_error( $valid_schema ) ) {
					return $valid_schema;
				}
				if ( function_exists( 'rest_sanitize_value_from_schema' ) ) {
					$meta_value = rest_sanitize_value_from_schema( $meta_value, $schema, $key );
					if ( is_wp_error( $meta_value ) ) {
						return $meta_value;
					}
				}
			}
			$meta_value = sanitize_meta( $key, $meta_value, 'post', $source->post_type );
			if ( false === add_post_meta( $target_id, $key, wp_slash( $meta_value ) ) ) {
				return new WP_Error( 'clone_post_unsaved_changes_incomplete_clone', __( 'A permitted meta value could not be updated.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
			}
		}
	}

	return true;
}

/**
 * Return the default list of operational or adapter-owned meta key patterns
 * that must never be copied generically. Supports `*` wildcards.
 *
 * @return string[]
 */
function clone_post_unsaved_changes_default_excluded_meta_keys() {
	return array(
		'_edit_*',
		'_wp_old_*',
		'_wp_trash_meta_*',
		'_wp_desired_post_slug',
		'_wp_attached_file',
		'_wp_attachment_*',
		'_pingme',
		'_encloseme',
		'_oembed_*',
		'_thumbnail_id',
		'_wp_page_template',
		'_elementor*',
		'_wc_*',
		'_product_*',
		'_clone_post_unsaved_changes_*',
		'_dp_*',
		'_cdp_*',
		'_icl_lang_duplicate_of',
		'_trp_*',
		'_jetpack*',
		'_wpas*',
		'_publicize*',
		'rank_math_analytic_object_id',
		'rank_math_internal_links_processed',
		'_yoast_indexnow_last_ping',
		'_fl_builder_draft*',
		'_fl_builder_history_*',
		'_breakdance_css_file_paths_cache',
		'_breakdance_dependency_cache',
		'breakdance_created_at',
		'_breakdance_created_at',
		'_et_dynamic_cached_*',
		'_et_builder_dynamic_assets_loading_attr_threshold',
	);
}

/**
 * Check whether a meta key matches an exact or wildcard (`*`) exclusion pattern.
 *
 * @param string  $key    Meta key.
 * @param WP_Post $source Source post.
 * @return bool
 */
function clone_post_unsaved_changes_meta_is_excluded( $key, $source ) {
	$defaults = clone_post_unsaved_changes_default_excluded_meta_keys();

	/**
	 * Filter the excluded post meta key patterns (supports `*` wildcards).
	 *
	 * Core operational/adapter keys remain excluded even if removed by a filter.
	 *
	 * @param string[] $patterns  Exclusion patterns.
	 * @param int      $source_id Source post ID.
	 * @param string   $post_type Source post type.
	 */
	$filtered = apply_filters( 'clone_post_unsaved_changes_excluded_meta_keys', $defaults, $source->ID, $source->post_type );
	$patterns = is_array( $filtered ) ? array_unique( array_merge( $defaults, $filtered ) ) : $defaults;

	foreach ( $patterns as $pattern ) {
		if ( ! is_string( $pattern ) || '' === $pattern ) {
			continue;
		}
		if ( false === strpos( $pattern, '*' ) ) {
			if ( $pattern === $key ) {
				return true;
			}
			continue;
		}
		$regex = '/^' . str_replace( '\\*', '.*', preg_quote( $pattern, '/' ) ) . '$/';
		if ( 1 === preg_match( $regex, $key ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Decide whether a saved post-meta key from the database should be copied.
 *
 * Copies all non-excluded saved post meta by default (matching WordPress post
 * duplication plugins so ACF, SEO, and theme settings survive cloning). Sites
 * that supply `clone_post_unsaved_changes_allowed_meta_keys` narrow the set
 * explicitly, and `clone_post_unsaved_changes_copy_all_saved_meta` can return
 * false to restrict saved copying to REST-registered keys only.
 *
 * @param string  $key    Meta key.
 * @param WP_Post $source Source post.
 * @return bool
 */
function clone_post_unsaved_changes_saved_meta_is_allowed( $key, $source ) {
	if ( clone_post_unsaved_changes_meta_is_excluded( $key, $source ) ) {
		return false;
	}

	$allowed = apply_filters( 'clone_post_unsaved_changes_allowed_meta_keys', null, $source->ID, $source->post_type );
	if ( null !== $allowed ) {
		if ( ! is_array( $allowed ) || ! in_array( $key, $allowed, true ) ) {
			return false;
		}
		return clone_post_unsaved_changes_meta_is_allowed( $key, $source );
	}

	/**
	 * Control whether all non-excluded saved post meta is copied server-side.
	 *
	 * Return false to restrict saved meta copying strictly to registered
	 * `show_in_rest` meta keys. Client-supplied unsaved overlays always remain
	 * strictly REST-allowlisted regardless of this filter.
	 *
	 * @param bool   $copy_all  Whether to copy all non-excluded saved meta.
	 * @param int    $source_id Source post ID.
	 * @param string $post_type Source post type.
	 */
	$copy_all = apply_filters( 'clone_post_unsaved_changes_copy_all_saved_meta', true, $source->ID, $source->post_type );
	if ( $copy_all ) {
		return true;
	}

	return clone_post_unsaved_changes_meta_is_allowed( $key, $source );
}

/**
 * Decide whether a client-supplied unsaved meta key is safe and exposed through
 * the WordPress REST contract.
 *
 * Client overlays remain strictly allowlisted to registered `show_in_rest`
 * keys with capability checks so untrusted requests cannot write arbitrary or
 * protected meta.
 *
 * @param string  $key    Meta key.
 * @param WP_Post $source Source post.
 * @return bool
 */
function clone_post_unsaved_changes_meta_is_allowed( $key, $source ) {
	if ( clone_post_unsaved_changes_meta_is_excluded( $key, $source ) ) {
		return false;
	}

	$allowed = apply_filters( 'clone_post_unsaved_changes_allowed_meta_keys', null, $source->ID, $source->post_type );
	if ( null !== $allowed && ( ! is_array( $allowed ) || ! in_array( $key, $allowed, true ) ) ) {
		return false;
	}

	if ( ! current_user_can( 'edit_post_meta', $source->ID, $key ) ) {
		return false;
	}

	$registered = clone_post_unsaved_changes_registered_meta( $key, $source->post_type );

	return isset( $registered['show_in_rest'] ) && (bool) $registered['show_in_rest'];
}

/**
 * Return the registration for one post-meta key, respecting post subtype.
 *
 * @param string $key       Meta key.
 * @param string $post_type Post type.
 * @return array<string, mixed>
 */
function clone_post_unsaved_changes_registered_meta( $key, $post_type ) {
	$registered = get_registered_meta_keys( 'post', $post_type );
	if ( isset( $registered[ $key ] ) ) {
		return $registered[ $key ];
	}
	$registered = get_registered_meta_keys( 'post' );
	return isset( $registered[ $key ] ) ? $registered[ $key ] : array();
}

/**
 * Recursively sort associative arrays before hashing an idempotency payload.
 *
 * @param mixed $value Value to normalize.
 * @return mixed
 */
function clone_post_unsaved_changes_canonicalize( $value ) {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	foreach ( $value as $key => $child ) {
		$value[ $key ] = clone_post_unsaved_changes_canonicalize( $child );
	}
	if ( ! empty( $value ) && range( 0, count( $value ) - 1 ) !== array_keys( $value ) ) {
		ksort( $value );
	}
	return $value;
}

/**
 * Check whether an Elementor version string is inside the range the adapter
 * was run against (the editor E2E spec passes on 4.2.4, 4.3.6 and 4.4.4).
 *
 * @param mixed $version Elementor version string.
 * @return bool
 */
function clone_post_unsaved_changes_elementor_version_in_verified_range( $version ) {
	return is_string( $version )
		&& version_compare( $version, '4.2.0', '>=' )
		&& version_compare( $version, '4.5.0', '<' );
}

/**
 * Check whether the installed Elementor version is within the verified adapter range.
 *
 * @return bool
 */
function clone_post_unsaved_changes_elementor_version_supported() {
	if ( ! defined( 'ELEMENTOR_VERSION' ) || ! is_string( ELEMENTOR_VERSION ) ) {
		return false;
	}
	$supported = clone_post_unsaved_changes_elementor_version_in_verified_range( ELEMENTOR_VERSION );

	/**
	 * Filter whether the active Elementor version is accepted by the Elementor Save As adapter.
	 *
	 * Runtime document API checks, target persistence checks, and source-immutability
	 * checks remain enforced even when widened via this filter.
	 *
	 * @param bool   $supported Whether the detected version is supported.
	 * @param string $version   Installed ELEMENTOR_VERSION constant.
	 */
	return (bool) apply_filters( 'clone_post_unsaved_changes_elementor_version_supported', $supported, ELEMENTOR_VERSION );
}

/**
 * Validate the narrowly verified Elementor adapter before a draft is inserted.
 *
 * Elementor does not publish a generic cross-version clone contract. The
 * adapter is therefore gated to verified minor versions plus runtime API checks.
 *
 * @param WP_Post $source Elementor source post.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_validate_elementor_document( $source ) {
	if ( ! clone_post_unsaved_changes_elementor_version_supported() || ! class_exists( 'Elementor\\Plugin' ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_elementor_version', __( 'Save As does not support this Elementor version yet.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	$documents = \Elementor\Plugin::instance()->documents;
	if ( ! is_object( $documents ) || ! method_exists( $documents, 'get' ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_elementor_version', __( 'The installed Elementor document API is not supported.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	$document = $documents->get( $source->ID );
	if ( ! is_object( $document ) || ! method_exists( $document, 'get_name' ) || ! in_array( $document->get_name(), array( 'wp-page', 'wp-post' ), true ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_elementor_unsupported', __( 'This Elementor document type is not supported by Save As.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}

	foreach ( array( 'save', 'set_is_built_with_elementor', 'get_edit_url' ) as $method ) {
		if ( ! method_exists( $document, $method ) ) {
			return new WP_Error( 'clone_post_unsaved_changes_unsupported_elementor_version', __( 'The installed Elementor document API is not supported.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
		}
	}

	return true;
}

/**
 * Clone Elementor data through its document API, not raw Elementor meta.
 *
 * @param WP_Post              $source    Elementor source post.
 * @param int                  $target_id New WordPress draft ID.
 * @param array<string, mixed> $payload   Frozen Elementor editor data.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_clone_elementor_document( $source, $target_id, $payload ) {
	$valid = clone_post_unsaved_changes_validate_elementor_document( $source );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}

	$valid_payload = clone_post_unsaved_changes_validate_elementor_payload( $payload );
	if ( is_wp_error( $valid_payload ) ) {
		return $valid_payload;
	}

	$target_document = \Elementor\Plugin::instance()->documents->get( $target_id );
	if ( ! is_object( $target_document ) || ! method_exists( $target_document, 'save' ) || ! method_exists( $target_document, 'set_is_built_with_elementor' ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'Elementor could not prepare the new draft.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	$source_fingerprint = clone_post_unsaved_changes_source_fingerprint( $source->ID );
	if ( is_wp_error( $source_fingerprint ) ) {
		return $source_fingerprint;
	}

	$target_document->set_is_built_with_elementor( true );
	$saved = $target_document->save(
		array(
			'elements' => $payload['elements'],
			'settings' => $payload['settings'],
		)
	);
	if ( false === $saved || is_wp_error( $saved ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'Elementor could not save the new draft.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}
	$target = get_post( $target_id );
	if ( ! $target || 'draft' !== $target->post_status ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'Elementor changed the new draft status unexpectedly.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}
	$target_payload = clone_post_unsaved_changes_elementor_target_contains_payload( $target_id, $payload );
	if ( is_wp_error( $target_payload ) ) {
		return $target_payload;
	}
	$source_unchanged = clone_post_unsaved_changes_source_unchanged( $source->ID, $source_fingerprint );
	if ( is_wp_error( $source_unchanged ) ) {
		return $source_unchanged;
	}

	$css_class = 'Elementor\\Core\\Files\\CSS\\Post';
	if ( ! class_exists( $css_class ) || ! method_exists( $css_class, 'create' ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_elementor_version', __( 'The installed Elementor CSS API is not supported.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	$post_css = $css_class::create( $target_id );
	if ( ! is_object( $post_css ) || ! method_exists( $post_css, 'update' ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_unsupported_elementor_version', __( 'The installed Elementor CSS API is not supported.', 'clone-post-unsaved-changes' ), array( 'status' => 400 ) );
	}
	$css_updated = $post_css->update();
	if ( false === $css_updated ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'Elementor could not generate the new draft stylesheet.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}
	$source_unchanged = clone_post_unsaved_changes_source_unchanged( $source->ID, $source_fingerprint );
	if ( is_wp_error( $source_unchanged ) ) {
		return $source_unchanged;
	}

	return true;
}

/**
 * Verify that Elementor persisted every submitted element and setting.
 *
 * Elementor normalizes the JSON on save (for example by adding defaults and
 * generated IDs), so this is a deep-subset check rather than a byte-for-byte
 * comparison. A missing submitted value is still a hard adapter failure.
 *
 * @param int                  $target_id New draft ID.
 * @param array<string, mixed> $payload   Frozen editor payload.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_elementor_target_contains_payload( $target_id, $payload ) {
	$stored_elements = get_post_meta( $target_id, '_elementor_data', true );
	$stored_settings = get_post_meta( $target_id, '_elementor_page_settings', true );
	$stored_elements = is_string( $stored_elements ) ? json_decode( $stored_elements, true ) : $stored_elements;
	$stored_settings = is_string( $stored_settings ) ? json_decode( $stored_settings, true ) : $stored_settings;
	if ( ( null === $stored_elements || '' === $stored_elements ) && empty( $payload['elements'] ) ) {
		$stored_elements = array();
	}
	// Elementor does not create _elementor_page_settings when the
	// document settings object is empty. Treat that representation as an empty
	// object, but keep non-empty submitted settings fail-closed.
	if ( ( null === $stored_settings || '' === $stored_settings ) && empty( $payload['settings'] ) ) {
		$stored_settings = array();
	}

	if ( ! is_array( $stored_elements ) || ! is_array( $stored_settings ) || ! clone_post_unsaved_changes_elementor_value_contains( $payload['elements'], $stored_elements ) || ! clone_post_unsaved_changes_elementor_value_contains( $payload['settings'], $stored_settings ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'Elementor did not persist the complete editor snapshot.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	return true;
}

/**
 * Check whether an expected JSON value is contained in a normalized value.
 *
 * @param mixed $expected Expected subset.
 * @param mixed $actual   Persisted value.
 * @return bool
 */
function clone_post_unsaved_changes_elementor_value_contains( $expected, $actual ) {
	if ( ! is_array( $expected ) ) {
		if ( ( is_int( $expected ) || is_float( $expected ) ) && ( is_int( $actual ) || is_float( $actual ) ) ) {
			return (float) $expected === (float) $actual;
		}
		return $expected === $actual;
	}
	if ( ! is_array( $actual ) ) {
		return false;
	}

	$is_list = ! empty( $expected ) && range( 0, count( $expected ) - 1 ) === array_keys( $expected );
	if ( $is_list ) {
		foreach ( $expected as $index => $value ) {
			if ( ! array_key_exists( $index, $actual ) || ! clone_post_unsaved_changes_elementor_value_contains( $value, $actual[ $index ] ) ) {
				return false;
			}
		}
		return true;
	}

	foreach ( $expected as $key => $value ) {
		// These are editor-only Backbone model fields. Elementor
		// intentionally strips them before writing _elementor_data.
		if ( in_array( $key, array( 'isLocked', 'interactions', 'editSettings', 'defaultEditSettings' ), true ) ) {
			continue;
		}
		if ( 'isInner' === $key && false === $value && ! array_key_exists( $key, $actual ) ) {
			continue;
		}
		if ( ! array_key_exists( $key, $actual ) || ! clone_post_unsaved_changes_elementor_value_contains( $value, $actual[ $key ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Fingerprint the source post and its owned database relationships.
 *
 * @param int $source_id Source post ID.
 * @return string|WP_Error
 */
function clone_post_unsaved_changes_source_fingerprint( $source_id ) {
	$source = get_post( $source_id, ARRAY_A );
	if ( ! is_array( $source ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'The source post could not be read safely.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	$meta = get_post_meta( $source_id );
	ksort( $meta );
	$terms = array();
	foreach ( get_object_taxonomies( $source['post_type'] ) as $taxonomy ) {
		$term_ids = wp_get_object_terms( $source_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $term_ids ) ) {
			return $term_ids;
		}
		sort( $term_ids, SORT_NUMERIC );
		$terms[ $taxonomy ] = $term_ids;
	}
	ksort( $terms );

	$encoded = wp_json_encode(
		array(
			'post'  => $source,
			'meta'  => $meta,
			'terms' => $terms,
		)
	);
	if ( false === $encoded ) {
		return new WP_Error( 'clone_post_unsaved_changes_adapter_failed', __( 'The source post could not be fingerprinted safely.', 'clone-post-unsaved-changes' ), array( 'status' => 500 ) );
	}

	return hash( 'sha256', $encoded );
}

/**
 * Verify the source fingerprint after a target adapter operation.
 *
 * @param int    $source_id   Source post ID.
 * @param string $fingerprint Original source fingerprint.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_source_unchanged( $source_id, $fingerprint ) {
	$current = clone_post_unsaved_changes_source_fingerprint( $source_id );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	if ( ! hash_equals( $fingerprint, $current ) ) {
		return new WP_Error( 'clone_post_unsaved_changes_source_changed', __( 'The original post changed while the copy was being created.', 'clone-post-unsaved-changes' ), array( 'status' => 409 ) );
	}
	return true;
}

/**
 * Return the editor-specific URL after cloning.
 *
 * @param int    $post_id Draft post ID.
 * @param string $editor  Target editor.
 * @return string
 */
function clone_post_unsaved_changes_edit_url( $post_id, $editor ) {
	if ( 'elementor' === $editor && class_exists( 'Elementor\\Plugin' ) ) {
		$document = \Elementor\Plugin::instance()->documents->get( $post_id );
		if ( is_object( $document ) && method_exists( $document, 'get_edit_url' ) ) {
			return (string) $document->get_edit_url();
		}
	}

	return (string) get_edit_post_link( $post_id, 'raw' );
}
