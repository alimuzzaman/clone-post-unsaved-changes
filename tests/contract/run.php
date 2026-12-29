<?php
/**
 * Executable database/REST contract runner.
 *
 * Run from a disposable WordPress install with:
 *
 *   wp --require=tests/fixtures/clone-contract-fixtures.php \
 *      eval-file tests/contract/run.php
 *
 * The script emits one JSON document. It deliberately uses the WordPress REST
 * dispatcher rather than calling a plugin class directly, so the authenticated
 * permission callback, request schema, idempotency, and compensating cleanup
 * are covered together. It does not require credentials in source control:
 * WP-CLI supplies the current user and the test site supplies its nonce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "This file must be run by WP-CLI (or inside WordPress).\n" );
	exit( 2 );
}

if ( ! function_exists( 'clone_contract_register_fixtures' ) ) {
	fwrite(
		STDERR,
		"Load tests/fixtures/clone-contract-fixtures.php with WP-CLI --require first.\n"
	);
	exit( 2 );
}

clone_contract_register_fixtures();

$clone_contract_action = getenv( 'CLONE_CONTRACT_ACTION' );
$clone_contract_action = $clone_contract_action ? $clone_contract_action : 'run';
$clone_contract_keep   = '1' === getenv( 'CLONE_CONTRACT_KEEP' );

/**
 * Return a compact, deterministic representation of a response.
 *
 * @param mixed $response REST response or WP_Error.
 * @return array<string,mixed>
 */
function clone_contract_response_info( $response ) {
	if ( is_wp_error( $response ) ) {
		$status = $response->get_error_data();
		if ( is_array( $status ) && isset( $status['status'] ) ) {
			$status = (int) $status['status'];
		} else {
			$status = 0;
		}

		return array(
			'error'  => true,
			'code'   => $response->get_error_code(),
			'message'=> $response->get_error_message(),
			'status' => $status,
		);
	}

	$data = method_exists( $response, 'get_data' ) ? $response->get_data() : null;
	return array(
		'error'  => false,
		'status' => method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 0,
		'data'   => $data,
	);
}

/**
 * Create an assertion record without stopping the remaining matrix.
 *
 * @param array<string,mixed> $result Result document passed by reference.
 * @param string              $name   Stable assertion name.
 * @param bool                $passed Whether the assertion passed.
 * @param mixed               $details Optional diagnostic details.
 * @return void
 */
function clone_contract_assert( &$result, $name, $passed, $details = null ) {
	$record = array( 'name' => $name, 'passed' => (bool) $passed );
	if ( null !== $details ) {
		$record['details'] = $details;
	}
	$result['assertions'][] = $record;
	if ( ! $passed ) {
		$result['ok'] = false;
		$result['failures'][] = array( 'name' => $name, 'details' => $details );
	}
}

/**
 * Ensure a term exists and return its ID.
 *
 * @param string $taxonomy Taxonomy slug.
 * @param string $name     Human-readable name.
 * @param string $slug     Stable slug.
 * @param int    $parent   Optional parent term ID.
 * @return int
 */
function clone_contract_term( $taxonomy, $name, $slug, $parent = 0 ) {
	$existing = term_exists( $slug, $taxonomy );
	if ( is_array( $existing ) ) {
		return (int) $existing['term_id'];
	}
	if ( is_int( $existing ) ) {
		return $existing;
	}

	$created = wp_insert_term(
		$name,
		$taxonomy,
		array(
			'slug'   => $slug,
			'parent' => (int) $parent,
		)
	);
	if ( is_wp_error( $created ) ) {
		throw new RuntimeException( $created->get_error_message() );
	}
	return (int) $created['term_id'];
}

/**
 * Insert a fixture post and throw on failure.
 *
 * @param array<string,mixed> $postarr Post fields.
 * @return int
 */
function clone_contract_insert_post( $postarr ) {
	$post_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $post_id ) ) {
		throw new RuntimeException( $post_id->get_error_message() );
	}
	return (int) $post_id;
}

/**
 * Build all rows used by the contract checks.
 *
 * @return array<string,mixed>
 */
function clone_contract_create_fixture() {
	global $wpdb;

	$user_id = (int) getenv( 'CLONE_CONTRACT_USER_ID' );
	if ( ! $user_id ) {
		$user_id = (int) get_current_user_id();
	}
	if ( ! $user_id ) {
		$users = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ids',
			)
		);
		$user_id = ! empty( $users ) ? (int) $users[0] : 0;
	}
	if ( ! $user_id ) {
		throw new RuntimeException( 'No authenticated editor user was found; set CLONE_CONTRACT_USER_ID.' );
	}
	wp_set_current_user( $user_id );

	$nonce = wp_create_nonce( 'wp_rest' );
	$suffix = strtolower( wp_generate_password( 8, false, false ) );

	$topic_parent = clone_contract_term(
		'clone_contract_topic',
		'Contract topic parent ' . $suffix,
		'clone-contract-topic-parent-' . $suffix
	);
	$topic_child = clone_contract_term(
		'clone_contract_topic',
		'Contract topic child ' . $suffix,
		'clone-contract-topic-child-' . $suffix,
		$topic_parent
	);
	$label_one = clone_contract_term(
		'clone_contract_label',
		'Contract label one ' . $suffix,
		'clone-contract-label-one-' . $suffix
	);
	$label_two = clone_contract_term(
		'clone_contract_label',
		'Contract label two ' . $suffix,
		'clone-contract-label-two-' . $suffix
	);
	$category_one = clone_contract_term(
		'category',
		'Contract category one ' . $suffix,
		'clone-contract-category-one-' . $suffix
	);
	$category_two = clone_contract_term(
		'category',
		'Contract category two ' . $suffix,
		'clone-contract-category-two-' . $suffix
	);
	$tag_one = clone_contract_term(
		'post_tag',
		'Contract tag one ' . $suffix,
		'clone-contract-tag-one-' . $suffix
	);
	$tag_two = clone_contract_term(
		'post_tag',
		'Contract tag two ' . $suffix,
		'clone-contract-tag-two-' . $suffix
	);

	$parent_id = clone_contract_insert_post(
		array(
			'post_type'    => 'clone_contract_item',
			'post_status'  => 'publish',
			'post_title'   => 'Clone contract parent ' . $suffix,
			'post_content' => '<!-- wp:paragraph --><p>Parent fixture.</p><!-- /wp:paragraph -->',
			'post_author'  => $user_id,
		)
	);

	// An attachment row is enough to verify reference reuse. No file is copied
	// by this fixture; a production adapter must not manufacture one either.
	$attachment_id = clone_contract_insert_post(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_title'     => 'Clone contract thumbnail ' . $suffix,
			'post_mime_type' => 'image/png',
			'post_author'    => $user_id,
		)
	);
	update_post_meta( $attachment_id, '_wp_attached_file', 'clone-contract/' . $suffix . '.png' );

	$source_id = clone_contract_insert_post(
		array(
			'post_type'      => 'clone_contract_item',
			'post_status'    => 'publish',
			'post_title'     => 'Clone contract source ' . $suffix,
			'post_name'      => 'clone-contract-source-' . $suffix,
			'post_content'   => '<!-- wp:paragraph --><p>Saved source content.</p><!-- /wp:paragraph -->',
			'post_excerpt'    => 'Saved source excerpt.',
			'post_author'    => $user_id,
			'post_parent'    => $parent_id,
			'menu_order'     => 19,
			'comment_status' => 'open',
			'ping_status'    => 'closed',
			'post_password'  => 'clone-contract-password',
		)
	);
	set_post_thumbnail( $source_id, $attachment_id );
	update_post_meta( $source_id, '_wp_page_template', 'contract-template.php' );
	add_post_type_support( 'clone_contract_item', 'post-formats' );
	if ( function_exists( 'add_theme_support' ) ) {
		add_theme_support( 'post-formats', array( 'quote' ) );
	}
	set_post_format( $source_id, 'quote' );
	wp_set_object_terms( $source_id, array( $topic_child ), 'clone_contract_topic' );
	wp_set_object_terms( $source_id, array( $label_one, $label_two ), 'clone_contract_label' );
	wp_set_object_terms( $source_id, array( $category_one ), 'category' );
	wp_set_object_terms( $source_id, array( $tag_one ), 'post_tag' );

	$sticky_source_id = clone_contract_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Sticky contract source ' . $suffix,
			'post_content' => 'Sticky source content.',
			'post_author'  => $user_id,
		)
	);
	stick_post( $sticky_source_id );

	add_post_meta( $source_id, 'clone_contract_allowed', 'saved allowlisted value' );
	add_post_meta( $source_id, 'clone_contract_repeated', 'saved repeated A' );
	add_post_meta( $source_id, 'clone_contract_repeated', 'saved repeated B' );
	add_post_meta(
		$source_id,
		'clone_contract_serialized',
		array(
			'saved' => true,
			'kind'  => 'serialized fixture',
		)
	);
	add_post_meta( $source_id, 'clone_contract_default', 'saved default value' );
	add_post_meta( $source_id, 'clone_contract_slashes', wp_slash( 'C:\\Users\\demo\\"quoted"\\path' ) );
	add_post_meta( $source_id, 'clone_contract_private', 'saved custom field value' );
	add_post_meta( $source_id, '_clone_contract_internal', 'saved internal plugin value' );
	add_post_meta( $source_id, '_edit_lock', (string) time() );

	$comment_id = wp_insert_comment(
		array(
			'comment_post_ID' => $source_id,
			'comment_author'  => 'Clone contract fixture',
			'comment_content' => 'Source comment must not be cloned.',
			'comment_approved'=> 1,
		)
	);
	if ( ! $comment_id ) {
		throw new RuntimeException( 'Could not create source comment fixture.' );
	}

	$revision_id = wp_save_post_revision( $source_id );
	if ( ! $revision_id ) {
		$revision_id = clone_contract_insert_post(
			array(
				'post_type'      => 'revision',
				'post_status'    => 'inherit',
				'post_parent'    => $source_id,
				'post_title'     => 'Revision fixture',
				'post_content'   => 'Revision content.',
				'post_author'    => $user_id,
			)
		);
	}

	$child_id = clone_contract_insert_post(
		array(
			'post_type'   => 'clone_contract_item',
			'post_status' => 'draft',
			'post_parent' => $source_id,
			'post_title'  => 'Clone contract child ' . $suffix,
			'post_author' => $user_id,
		)
	);

	global $wpdb;
	$table = $wpdb->prefix . 'clone_contract_data';
	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS `{$table}` (\n" .
		"  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n" .
		"  `post_id` bigint(20) unsigned NOT NULL,\n" .
		"  `payload` longtext NOT NULL,\n" .
		"  PRIMARY KEY (`id`), KEY `post_id` (`post_id`)\n" .
		") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
	);
	$wpdb->insert(
		$table,
		array(
			'post_id' => $source_id,
			'payload' => 'custom table data must not be copied',
		),
		array( '%d', '%s' )
	);

	$state = array(
		'user_id'       => $user_id,
		'nonce'         => $nonce,
		'suffix'        => $suffix,
		'parent_id'     => $parent_id,
		'source_id'     => $source_id,
		'sticky_source_id' => $sticky_source_id,
		'attachment_id' => $attachment_id,
		'child_id'      => $child_id,
		'revision_id'   => (int) $revision_id,
		'comment_id'    => (int) $comment_id,
		'table'         => $table,
		'topic_parent'  => $topic_parent,
		'topic_child'   => $topic_child,
		'label_one'     => $label_one,
		'label_two'     => $label_two,
		'category_one'  => $category_one,
		'category_two'  => $category_two,
		'tag_one'       => $tag_one,
		'tag_two'       => $tag_two,
	);
	update_option( 'clone_contract_fixture_state', $state, false );
	return $state;
}

/**
 * Snapshot source-owned state before and after the clone.
 *
 * @param int $post_id Post ID.
 * @return array<string,mixed>
 */
function clone_contract_snapshot( $post_id ) {
	global $wpdb;
	$post = get_post( $post_id );
	if ( ! $post ) {
		return array( 'missing' => true );
	}

	// Keep a raw SQL view alongside the WordPress API view. This makes the
	// contract a database diff as well as a REST/object-model assertion: the
	// source row and its owned rows must be byte-for-byte stable, while the
	// target rows can be inspected directly in wp_posts, wp_postmeta, and
	// wp_term_relationships.
	$db_post = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT ID, post_author, post_date, post_modified, post_status, post_type, post_title, post_content, post_excerpt, post_parent, menu_order, post_password, post_name, guid, comment_status, ping_status FROM {$wpdb->posts} WHERE ID = %d",
			$post_id
		),
		ARRAY_A
	);
	$db_meta = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id",
			$post_id
		),
		ARRAY_A
	);
	$db_terms = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT term_taxonomy_id, term_order FROM {$wpdb->term_relationships} WHERE object_id = %d ORDER BY term_taxonomy_id, term_order",
			$post_id
		),
		ARRAY_A
	);

	$terms = array();
	$objects = get_object_taxonomies( $post->post_type, 'objects' );
	foreach ( $objects as $taxonomy => $tax_object ) {
		if ( empty( $tax_object->show_in_rest ) || 'post_format' === $taxonomy ) {
			continue;
		}
		$term_ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		$terms[ $taxonomy ] = is_wp_error( $term_ids ) ? array() : array_map( 'intval', $term_ids );
		sort( $terms[ $taxonomy ], SORT_NUMERIC );
	}

	$meta = get_post_meta( $post_id );
	foreach ( $meta as $key => $values ) {
		foreach ( $values as $index => $value ) {
			$meta[ $key ][ $index ] = maybe_unserialize( $value );
		}
	}
	ksort( $meta );

	$table = $wpdb->prefix . 'clone_contract_data';
	$custom_rows = $wpdb->get_results(
		$wpdb->prepare( "SELECT post_id, payload FROM `{$table}` WHERE post_id = %d ORDER BY id", $post_id ),
		ARRAY_A
	);

	return array(
		'id'              => (int) $post->ID,
		'post_type'       => $post->post_type,
		'post_status'     => $post->post_status,
		'post_title'      => $post->post_title,
		'post_content'    => $post->post_content,
		'post_excerpt'    => $post->post_excerpt,
		'post_parent'     => (int) $post->post_parent,
		'menu_order'      => (int) $post->menu_order,
		'comment_status'  => $post->comment_status,
		'ping_status'     => $post->ping_status,
		'post_password'   => $post->post_password,
		'post_name'       => $post->post_name,
		'guid'            => $post->guid,
		'template'        => get_post_meta( $post_id, '_wp_page_template', true ),
		'format'          => get_post_format( $post_id ),
		'sticky'          => is_sticky( $post_id ),
		'thumbnail'       => (int) get_post_thumbnail_id( $post_id ),
		'terms'           => $terms,
		'meta'            => $meta,
		'comments'        => (int) get_comments( array( 'post_id' => $post_id, 'count' => true ) ),
		'revisions'       => count( wp_get_post_revisions( $post_id, array( 'fields' => 'ids' ) ) ),
		'children'        => array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => $post->post_type,
					'post_parent'    => $post_id,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		),
		'custom_rows'     => $custom_rows,
		'db'              => array(
			'post'                => $db_post,
			'postmeta'            => $db_meta,
			'term_relationships'  => $db_terms,
			'custom_table'        => $custom_rows,
		),
	);
}

/**
 * Count fixture-type posts. The result is used to prove no orphan target was
 * left on rejected or partially failed requests.
 *
 * @param string $post_type Type to count. Empty means every post type,
 *                          including denied product-like types.
 * @return int
 */
function clone_contract_count_posts( $post_type = '' ) {
	$ids = get_posts(
		array(
			'post_type'      => $post_type ? $post_type : 'any',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	return count( $ids );
}

/**
 * Dispatch a JSON-like request through the REST server.
 *
 * @param array<string,mixed> $body Request body.
 * @param int                 $user_id Authenticated user.
 * @param string              $nonce REST nonce.
 * @return mixed
 */
function clone_contract_dispatch( $body, $user_id, $nonce ) {
	wp_set_current_user( (int) $user_id );
	$request = new WP_REST_Request( 'POST', '/clone-post-unsaved-changes/v1/drafts' );
	$request->set_header( 'X-WP-Nonce', $nonce ? $nonce : wp_create_nonce( 'wp_rest' ) );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body_params( $body );
	return rest_do_request( $request );
}

/**
 * Assert a rejected request and no extra fixture post.
 *
 * @param array<string,mixed> $result Result document.
 * @param string              $name Assertion name.
 * @param array<string,mixed> $body Request body.
 * @param array<string,mixed> $state Fixture state.
 * @return array<string,mixed> Response info.
 */
function clone_contract_expect_rejected( &$result, $name, $body, $state ) {
	$before = clone_contract_count_posts();
	$response = clone_contract_dispatch( $body, $state['user_id'], $state['nonce'] );
	$info = clone_contract_response_info( $response );
	$after = clone_contract_count_posts();
	$rejected = ! empty( $info['error'] ) || ( isset( $info['status'] ) && $info['status'] >= 400 );
	clone_contract_assert(
		$result,
		$name . ': request rejected',
		$rejected,
		$info
	);
	clone_contract_assert(
		$result,
		$name . ': no target post created',
		$before === $after,
		array( 'before' => $before, 'after' => $after, 'response' => $info )
	);
	return $info;
}

/**
 * Delete only rows created by this fixture and remove its table/state.
 *
 * @param array<string,mixed>|null $state Fixture state.
 * @param array<int,int>           $target_ids Targets created by this run.
 * @return void
 */
function clone_contract_cleanup( $state, $target_ids = array() ) {
	global $wpdb;
	foreach ( array_unique( array_map( 'intval', $target_ids ) ) as $target_id ) {
		if ( $target_id > 0 ) {
			if ( is_sticky( $target_id ) ) {
				unstick_post( $target_id );
			}
			wp_delete_post( $target_id, true );
		}
	}
	if ( ! is_array( $state ) ) {
		delete_option( 'clone_contract_fixture_targets' );
		return;
	}
	foreach ( array( 'child_id', 'source_id', 'sticky_source_id', 'parent_id', 'attachment_id', 'revision_id' ) as $key ) {
		if ( ! empty( $state[ $key ] ) ) {
			if ( is_sticky( (int) $state[ $key ] ) ) {
				unstick_post( (int) $state[ $key ] );
			}
			wp_delete_post( (int) $state[ $key ], true );
		}
	}
	if ( ! empty( $state['comment_id'] ) ) {
		wp_delete_comment( (int) $state['comment_id'], true );
	}
	foreach ( array( 'topic_parent', 'topic_child', 'label_one', 'label_two', 'category_one', 'category_two', 'tag_one', 'tag_two' ) as $key ) {
		if ( ! empty( $state[ $key ] ) ) {
			$term = get_term( (int) $state[ $key ] );
			if ( $term && ! is_wp_error( $term ) ) {
				wp_delete_term( (int) $state[ $key ], $term->taxonomy );
			}
		}
	}
	if ( ! empty( $state['table'] ) && preg_match( '/^[A-Za-z0-9_]+$/', $state['table'] ) ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$state['table']}`" );
	}
	delete_option( 'clone_contract_fixture_state' );
	delete_option( 'clone_contract_fixture_targets' );
}

/**
 * Register product-like post types used solely to exercise the hard deny list.
 *
 * @return void
 */
function clone_contract_register_unsupported_types() {
	foreach ( array( 'product', 'product_variation' ) as $post_type ) {
		if ( post_type_exists( $post_type ) ) {
			continue;
		}
		register_post_type(
			$post_type,
			array(
				'public'       => true,
				'show_ui'      => false,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
	}
}

/**
 * Create a source in a denied post type.
 *
 * @param string $post_type Post type.
 * @param int    $user_id   Author.
 * @return int
 */
function clone_contract_denied_source( $post_type, $user_id ) {
	return clone_contract_insert_post(
		array(
			'post_type'   => $post_type,
			'post_status' => 'publish',
			'post_title'  => 'Denied source ' . $post_type . ' ' . wp_generate_password( 5, false, false ),
			'post_author' => $user_id,
		)
	);
}

/**
 * Whether this disposable site can exercise the optional native WooCommerce path.
 *
 * @return bool
 */
function clone_contract_woocommerce_available() {
	return function_exists( 'wc_get_product' ) && class_exists( 'WC_Product_Simple' ) && class_exists( 'WC_Admin_Duplicate_Product' );
}

/**
 * Create one disposable native product without requiring WooCommerce in every
 * contract environment.
 *
 * @param array<string,mixed> $state Fixture state.
 * @return int
 */
function clone_contract_create_woocommerce_product( $state ) {
	$product = new WC_Product_Simple();
	$product->set_name( 'Woo contract source ' . $state['suffix'] );
	$product->set_status( 'publish' );
	$product->set_description( 'Saved WooCommerce product description.' );
	$product->set_short_description( 'Saved WooCommerce product excerpt.' );
	$product->set_regular_price( '19.99' );
	$product->set_image_id( (int) $state['attachment_id'] );
	$product->set_manage_stock( false );
	$product->save();
	return (int) $product->get_id();
}

/**
 * Build the supported post-level overlay for a native WooCommerce product.
 *
 * @param int                  $source_id WooCommerce source ID.
 * @param array<string,mixed>  $state     Fixture state.
 * @return array<string,mixed>
 */
function clone_contract_woocommerce_body( $source_id, $state ) {
	return array(
		'source_id'  => $source_id,
		'request_id' => wp_generate_uuid4(),
		'editor'     => 'block',
		'copy_title' => 'Unsaved Woo clone title ' . $state['suffix'],
		'edited'     => array(
			'title'          => 'Unsaved Woo clone title ' . $state['suffix'],
			'content'        => 'Unsaved WooCommerce product description.',
			'excerpt'        => 'Unsaved WooCommerce product excerpt.',
			'featured_media' => 0,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'parent'         => 0,
			'menu_order'     => 0,
			'taxonomies'     => array(),
		),
	);
}

/**
 * Build a request body for the frozen endpoint schema.
 *
 * @param array<string,mixed> $state Fixture state.
 * @return array<string,mixed>
 */
function clone_contract_success_body( $state ) {
	return array(
		'source_id'  => (int) $state['source_id'],
		'request_id' => wp_generate_uuid4(),
		'editor'     => 'block',
		'copy_title' => 'Unsaved clone title ' . $state['suffix'],
		'edited'     => array(
			'title'          => 'Unsaved clone title ' . $state['suffix'],
			'content'        => '<!-- wp:paragraph --><p>Unsaved overlay content.</p><!-- /wp:paragraph -->',
			'excerpt'        => 'Unsaved overlay excerpt.',
			'featured_media' => (int) $state['attachment_id'],
			'comment_status' => 'closed',
			'ping_status'    => 'open',
			'format'         => 'quote',
			'template'       => 'contract-template.php',
			'taxonomies'     => array(
				'categories' => array( (int) $state['category_two'] ),
				'tags'       => array( (int) $state['tag_two'] ),
			),
			'meta'           => array(
				'clone_contract_allowed'    => 'unsaved allowlisted value',
				'clone_contract_repeated'   => array( 'unsaved repeated A', 'unsaved repeated B' ),
				'clone_contract_serialized' => array( 'saved' => false, 'kind' => 'unsaved object' ),
			),
		),
	);
}

/**
 * Build a request that leaves the source format untouched in the overlay.
 *
 * @param array<string,mixed> $state Fixture state.
 * @return array<string,mixed>
 */
function clone_contract_format_fallback_body( $state ) {
	$body = clone_contract_success_body( $state );
	unset( $body['edited']['format'] );
	$body['request_id'] = wp_generate_uuid4();
	$body['copy_title'] = 'Format fallback clone ' . $state['suffix'];
	$body['edited']['title'] = $body['copy_title'];
	return $body;
}

/**
 * Build the small post fixture body used to exercise sticky post state.
 *
 * @param array<string,mixed> $state  Fixture state.
 * @param bool|null           $sticky Optional unsaved sticky value.
 * @return array<string,mixed>
 */
function clone_contract_sticky_body( $state, $sticky = null ) {
	$edited = array(
		'title'          => 'Sticky clone title ' . $state['suffix'],
		'content'        => 'Sticky clone content.',
		'excerpt'        => '',
		'featured_media' => 0,
		'comment_status' => 'open',
		'ping_status'    => 'closed',
		'format'         => '',
		'template'       => '',
		'parent'         => 0,
		'menu_order'     => 0,
		'taxonomies'     => array(),
	);
	if ( null !== $sticky ) {
		$edited['sticky'] = $sticky;
	}

	return array(
		'source_id'  => (int) $state['sticky_source_id'],
		'request_id' => wp_generate_uuid4(),
		'editor'     => 'block',
		'copy_title' => $edited['title'],
		'edited'     => $edited,
	);
}

/**
 * Run the positive and negative contract matrix.
 *
 * @param array<string,mixed> $state Fixture state.
 * @return array<string,mixed>
 */
function clone_contract_run( $state ) {
	$result = array(
		'ok'         => true,
		'contract'   => 'clone-post-unsaved-changes/v1/drafts',
		'assertions' => array(),
		'failures'   => array(),
		'target_ids' => array(),
		'environment'=> array(
			'wordpress' => get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
			'user_id'   => (int) $state['user_id'],
		),
	);

	$routes = rest_get_server()->get_routes();
	$route_ready = isset( $routes['/clone-post-unsaved-changes/v1/drafts'] );
	$result['environment']['route_registered'] = $route_ready;
	if ( ! $route_ready ) {
		clone_contract_assert(
			$result,
			'endpoint route is registered',
			false,
			array( 'hint' => 'Activate the plugin implementation before running this fixture.' )
		);
		return $result;
	}

	$source_before = clone_contract_snapshot( (int) $state['source_id'] );
	$body = clone_contract_success_body( $state );
	$before_count = clone_contract_count_posts();
	$response = clone_contract_dispatch( $body, $state['user_id'], $state['nonce'] );
	$info = clone_contract_response_info( $response );
	$result['responses']['success'] = $info;
	$target_id = ! empty( $info['data']['id'] ) ? (int) $info['data']['id'] : 0;
	if ( $target_id ) {
		$result['target_ids'][] = $target_id;
	}
	clone_contract_assert( $result, 'positive request returns a target ID', $target_id > 0, $info );
	clone_contract_assert(
		$result,
		'positive request creates exactly one post',
		clone_contract_count_posts() === $before_count + ( $target_id ? 1 : 0 ),
		array( 'before' => $before_count, 'after' => clone_contract_count_posts() )
	);

	if ( $target_id ) {
		$target = clone_contract_snapshot( $target_id );
		clone_contract_assert( $result, 'target is a draft', 'draft' === $target['post_status'], $target['post_status'] );
		clone_contract_assert( $result, 'target keeps the source post type', 'clone_contract_item' === $target['post_type'], $target['post_type'] );
		clone_contract_assert(
			$result,
			'target wp_posts row contains the draft overlay',
			isset( $target['db']['post'] ) && 'draft' === $target['db']['post']['post_status'] && $body['copy_title'] === $target['db']['post']['post_title'] && $body['edited']['content'] === $target['db']['post']['post_content'],
			$target['db']['post']
		);
		clone_contract_assert( $result, 'edited title is applied', $body['copy_title'] === $target['post_title'], $target['post_title'] );
		clone_contract_assert( $result, 'edited content is applied', $body['edited']['content'] === $target['post_content'], $target['post_content'] );
		clone_contract_assert( $result, 'edited excerpt is applied', $body['edited']['excerpt'] === $target['post_excerpt'], $target['post_excerpt'] );
		clone_contract_assert( $result, 'source parent is copied', $source_before['post_parent'] === $target['post_parent'], array( 'source' => $source_before['post_parent'], 'target' => $target['post_parent'] ) );
		clone_contract_assert( $result, 'source menu order is copied', $source_before['menu_order'] === $target['menu_order'], array( 'source' => $source_before['menu_order'], 'target' => $target['menu_order'] ) );
		clone_contract_assert( $result, 'edited discussion settings are applied', 'closed' === $target['comment_status'] && 'open' === $target['ping_status'], array( 'comment' => $target['comment_status'], 'ping' => $target['ping_status'] ) );
		clone_contract_assert( $result, 'source template is copied', $source_before['template'] === $target['template'], array( 'source' => $source_before['template'], 'target' => $target['template'] ) );
		clone_contract_assert( $result, 'source format is copied', $source_before['format'] === $target['format'], array( 'source' => $source_before['format'], 'target' => $target['format'] ) );
		clone_contract_assert( $result, 'featured-media reference is reused', $source_before['thumbnail'] === $target['thumbnail'] && $target['thumbnail'] === (int) $state['attachment_id'], array( 'source' => $source_before['thumbnail'], 'target' => $target['thumbnail'] ) );
		clone_contract_assert( $result, 'source password is not copied', '' === $target['post_password'], $target['post_password'] );
		clone_contract_assert( $result, 'source slug is not reused', $source_before['post_name'] !== $target['post_name'], array( 'source' => $source_before['post_name'], 'target' => $target['post_name'] ) );
		clone_contract_assert( $result, 'saved custom taxonomy sets are copied dynamically', $source_before['terms']['clone_contract_topic'] === $target['terms']['clone_contract_topic'] && $source_before['terms']['clone_contract_label'] === $target['terms']['clone_contract_label'], array( 'source' => $source_before['terms'], 'target' => $target['terms'] ) );
		clone_contract_assert( $result, 'edited core taxonomy sets are applied', array( (int) $state['category_two'] ) === $target['terms']['category'] && array( (int) $state['tag_two'] ) === $target['terms']['post_tag'], array( 'target' => $target['terms'] ) );
		clone_contract_assert( $result, 'allowlisted single meta is replaced', array( 'unsaved allowlisted value' ) === $target['meta']['clone_contract_allowed'], $target['meta']['clone_contract_allowed'] );
		clone_contract_assert( $result, 'allowlisted repeated meta preserves every row', array( 'unsaved repeated A', 'unsaved repeated B' ) === $target['meta']['clone_contract_repeated'], $target['meta']['clone_contract_repeated'] );
		clone_contract_assert( $result, 'allowlisted serialized meta is replaced', array( array( 'saved' => false, 'kind' => 'unsaved object' ) ) === $target['meta']['clone_contract_serialized'], $target['meta']['clone_contract_serialized'] );
		clone_contract_assert( $result, 'filter-narrowed meta excludes another registered key', ! isset( $target['meta']['clone_contract_default'] ), array_keys( $target['meta'] ) );
		clone_contract_assert( $result, 'private and operational meta are absent', ! isset( $target['meta']['clone_contract_private'], $target['meta']['_clone_contract_internal'], $target['meta']['_edit_lock'], $target['meta']['_elementor_data'], $target['meta']['_elementor_edit_mode'] ), array_keys( $target['meta'] ) );
		clone_contract_assert( $result, 'comments are not copied', 0 === $target['comments'], $target['comments'] );
		clone_contract_assert( $result, 'revisions are not copied', 0 === $target['revisions'], $target['revisions'] );
		clone_contract_assert( $result, 'child posts are not copied', empty( $target['children'] ), $target['children'] );
		clone_contract_assert( $result, 'custom-table rows are not copied', empty( $target['custom_rows'] ), $target['custom_rows'] );
	}

	// With no narrowing filter installed, all non-excluded saved meta is copied
	// (including serialized arrays, backslash strings, and unregistered plugin
	// meta), operational keys remain excluded, and registered REST meta accepts
	// unsaved overlays.
	$default_meta_body = clone_contract_success_body( $state );
	$default_meta_body['request_id'] = wp_generate_uuid4();
	$default_meta_body['copy_title'] = 'Default registered meta clone ' . $state['suffix'];
	$default_meta_body['edited']['title'] = $default_meta_body['copy_title'];
	$default_meta_body['edited']['sticky'] = false;
	$default_meta_body['edited']['meta'] = array( 'clone_contract_default' => 'unsaved default value' );
	remove_filter( 'clone_post_unsaved_changes_allowed_meta_keys', 'clone_contract_allowed_meta_keys', 10 );
	$exclude_wildcard = static function ( $patterns ) {
		$patterns[] = '_clone_contract_*';
		return $patterns;
	};
	add_filter( 'clone_post_unsaved_changes_excluded_meta_keys', $exclude_wildcard, 10, 1 );
	try {
		$default_meta_response = clone_contract_response_info( clone_contract_dispatch( $default_meta_body, $state['user_id'], $state['nonce'] ) );
	} finally {
		remove_filter( 'clone_post_unsaved_changes_excluded_meta_keys', $exclude_wildcard, 10 );
		add_filter( 'clone_post_unsaved_changes_allowed_meta_keys', 'clone_contract_allowed_meta_keys', 10, 3 );
	}
	$default_meta_target_id = ! empty( $default_meta_response['data']['id'] ) ? (int) $default_meta_response['data']['id'] : 0;
	$result['responses']['default_registered_meta'] = $default_meta_response;
	if ( $default_meta_target_id ) {
		$result['target_ids'][] = $default_meta_target_id;
	}
	$default_meta_target = $default_meta_target_id ? clone_contract_snapshot( $default_meta_target_id ) : array();
	clone_contract_assert(
		$result,
		'registered show_in_rest meta is copied without a narrowing filter',
		$default_meta_target_id > 0 && isset( $default_meta_target['meta']['clone_contract_default'] ) && array( 'unsaved default value' ) === $default_meta_target['meta']['clone_contract_default'],
		array(
			'response' => $default_meta_response,
			'meta'     => isset( $default_meta_target['meta'] ) ? $default_meta_target['meta'] : array(),
		)
	);
	clone_contract_assert(
		$result,
		'unmodified saved serialized meta is preserved without double-serialization',
		$default_meta_target_id > 0 && isset( $default_meta_target['meta']['clone_contract_serialized'] ) && array( array( 'saved' => true, 'kind' => 'serialized fixture' ) ) === $default_meta_target['meta']['clone_contract_serialized'],
		isset( $default_meta_target['meta']['clone_contract_serialized'] ) ? $default_meta_target['meta']['clone_contract_serialized'] : null
	);
	clone_contract_assert(
		$result,
		'saved meta containing backslashes is preserved intact',
		$default_meta_target_id > 0 && isset( $default_meta_target['meta']['clone_contract_slashes'] ) && array( 'C:\\Users\\demo\\"quoted"\\path' ) === $default_meta_target['meta']['clone_contract_slashes'],
		isset( $default_meta_target['meta']['clone_contract_slashes'] ) ? $default_meta_target['meta']['clone_contract_slashes'] : null
	);
	clone_contract_assert(
		$result,
		'saved non-excluded custom fields are copied while wildcard and operational keys stay excluded',
		$default_meta_target_id > 0
			&& isset( $default_meta_target['meta']['clone_contract_private'] )
			&& array( 'saved custom field value' ) === $default_meta_target['meta']['clone_contract_private']
			&& ! isset( $default_meta_target['meta']['_clone_contract_internal'], $default_meta_target['meta']['_edit_lock'] ),
		isset( $default_meta_target['meta'] ) ? array_keys( $default_meta_target['meta'] ) : array()
	);

	// Declarative custom-table cloning, lifecycle hooks, and rollback on failure.
	$after_clone_fired = array();
	$register_custom_table = static function ( $tables, $source ) use ( $state ) {
		if ( (int) $state['source_id'] === (int) $source->ID ) {
			$tables[] = array(
				'table'          => $state['table'],
				'prefixed'       => true,
				'post_id_column' => 'post_id',
				'primary_key'    => 'id',
			);
		}
		return $tables;
	};
	$track_after_clone = static function ( $new_id, $source, $valid, $adapter ) use ( &$after_clone_fired ) {
		$after_clone_fired = array(
			'target_id' => (int) $new_id,
			'source_id' => (int) $source->ID,
			'adapter'   => $adapter,
		);
	};
	$force_publish_attempt = static function ( $fields ) {
		$fields['post_status'] = 'publish';
		return $fields;
	};
	$custom_table_body = clone_contract_success_body( $state );
	$custom_table_body['request_id'] = wp_generate_uuid4();
	$custom_table_body['copy_title'] = 'Custom table registered clone ' . $state['suffix'];
	$custom_table_body['edited']['title'] = $custom_table_body['copy_title'];
	add_filter( 'clone_post_unsaved_changes_custom_tables', $register_custom_table, 10, 2 );
	add_filter( 'clone_post_unsaved_changes_draft_args', $force_publish_attempt, 10, 1 );
	add_action( 'clone_post_unsaved_changes_after_clone', $track_after_clone, 10, 4 );
	try {
		$custom_table_response = clone_contract_response_info( clone_contract_dispatch( $custom_table_body, $state['user_id'], $state['nonce'] ) );
	} finally {
		remove_filter( 'clone_post_unsaved_changes_custom_tables', $register_custom_table, 10 );
		remove_filter( 'clone_post_unsaved_changes_draft_args', $force_publish_attempt, 10 );
		remove_action( 'clone_post_unsaved_changes_after_clone', $track_after_clone, 10 );
	}
	$custom_table_target_id = ! empty( $custom_table_response['data']['id'] ) ? (int) $custom_table_response['data']['id'] : 0;
	if ( $custom_table_target_id ) {
		$result['target_ids'][] = $custom_table_target_id;
	}
	$custom_table_target = $custom_table_target_id ? clone_contract_snapshot( $custom_table_target_id ) : array();
	clone_contract_assert(
		$result,
		'registered custom-table rows are copied to the new draft',
		$custom_table_target_id > 0 && ! empty( $custom_table_target['custom_rows'] ) && 'custom table data must not be copied' === $custom_table_target['custom_rows'][0]['payload'],
		$custom_table_target
	);
	clone_contract_assert(
		$result,
		'draft_args filter cannot override draft status and after_clone action fires',
		$custom_table_target_id > 0
			&& 'draft' === $custom_table_target['post_status']
			&& $after_clone_fired === array( 'target_id' => $custom_table_target_id, 'source_id' => (int) $state['source_id'], 'adapter' => 'core' ),
		array( 'status' => isset( $custom_table_target['post_status'] ) ? $custom_table_target['post_status'] : null, 'hook' => $after_clone_fired )
	);

	// Verify rollback deletes copied custom-table rows when clone_custom_data fails.
	global $wpdb;
	$custom_rows_before_fail = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$state['table']}`" );
	$fail_custom_data = static function () {
		return new WP_Error( 'clone_contract_forced_failure', 'Forced custom data failure.', array( 'status' => 500 ) );
	};
	$rollback_body = clone_contract_success_body( $state );
	$rollback_body['request_id'] = wp_generate_uuid4();
	add_filter( 'clone_post_unsaved_changes_custom_tables', $register_custom_table, 10, 2 );
	add_filter( 'clone_post_unsaved_changes_clone_custom_data', $fail_custom_data, 10, 1 );
	try {
		clone_contract_expect_rejected( $result, 'custom-table failure rolls back draft post', $rollback_body, $state );
	} finally {
		remove_filter( 'clone_post_unsaved_changes_custom_tables', $register_custom_table, 10 );
		remove_filter( 'clone_post_unsaved_changes_clone_custom_data', $fail_custom_data, 10 );
	}
	$custom_rows_after_fail = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$state['table']}`" );
	clone_contract_assert(
		$result,
		'custom-table failure rolls back copied custom-table rows',
		$custom_rows_before_fail === $custom_rows_after_fail,
		array( 'before' => $custom_rows_before_fail, 'after' => $custom_rows_after_fail )
	);

	// Verify missing registered custom table fails closed with a WP_Error.
	$missing_table_filter = static function ( $tables ) {
		$tables[] = array( 'table' => 'clone_contract_nonexistent_table' );
		return $tables;
	};
	$missing_table_body = clone_contract_success_body( $state );
	$missing_table_body['request_id'] = wp_generate_uuid4();
	add_filter( 'clone_post_unsaved_changes_custom_tables', $missing_table_filter, 10, 1 );
	try {
		clone_contract_expect_rejected( $result, 'missing registered custom table fails closed', $missing_table_body, $state );
	} finally {
		remove_filter( 'clone_post_unsaved_changes_custom_tables', $missing_table_filter, 10 );
	}

	// Verify null overlay meta deletes the copied meta key and featured_media => 0 removes thumbnail.
	$clear_overlay_body = clone_contract_success_body( $state );
	$clear_overlay_body['request_id'] = wp_generate_uuid4();
	$clear_overlay_body['copy_title'] = 'Cleared meta and thumbnail clone ' . $state['suffix'];
	$clear_overlay_body['edited']['title'] = $clear_overlay_body['copy_title'];
	$clear_overlay_body['edited']['featured_media'] = 0;
	$clear_overlay_body['edited']['meta'] = array( 'clone_contract_allowed' => null );
	$clear_overlay_response = clone_contract_response_info( clone_contract_dispatch( $clear_overlay_body, $state['user_id'], $state['nonce'] ) );
	$clear_overlay_id = ! empty( $clear_overlay_response['data']['id'] ) ? (int) $clear_overlay_response['data']['id'] : 0;
	if ( $clear_overlay_id ) {
		$result['target_ids'][] = $clear_overlay_id;
	}
	$clear_overlay_target = $clear_overlay_id ? clone_contract_snapshot( $clear_overlay_id ) : array();
	clone_contract_assert(
		$result,
		'null overlay meta deletes copied key and featured_media 0 clears thumbnail',
		$clear_overlay_id > 0 && ! isset( $clear_overlay_target['meta']['clone_contract_allowed'] ) && 0 === $clear_overlay_target['thumbnail'],
		$clear_overlay_target
	);

	// Verify sticky_posts option is cleaned up when draft creation rolls back.
	$sticky_option_before = get_option( 'sticky_posts', array() );
	$sticky_rollback_body = clone_contract_sticky_body( $state, true );
	$sticky_rollback_body['request_id'] = wp_generate_uuid4();
	add_filter( 'clone_post_unsaved_changes_clone_custom_data', $fail_custom_data, 10, 1 );
	try {
		clone_contract_expect_rejected( $result, 'sticky draft failure rolls back post', $sticky_rollback_body, $state );
	} finally {
		remove_filter( 'clone_post_unsaved_changes_clone_custom_data', $fail_custom_data, 10 );
	}
	$sticky_option_after = get_option( 'sticky_posts', array() );
	clone_contract_assert(
		$result,
		'sticky draft rollback cleans up sticky_posts option',
		$sticky_option_before === $sticky_option_after,
		array( 'before' => $sticky_option_before, 'after' => $sticky_option_after )
	);

	// Verify unauthenticated requests are rejected with no target created.
	$unauth_body = clone_contract_success_body( $state );
	$unauth_body['request_id'] = wp_generate_uuid4();
	$unauth_before = clone_contract_count_posts();
	$unauth_response = clone_contract_response_info( clone_contract_dispatch( $unauth_body, 0, '' ) );
	wp_set_current_user( (int) $state['user_id'] );
	clone_contract_assert(
		$result,
		'unauthenticated request is rejected with no target',
		( ! empty( $unauth_response['error'] ) || ( isset( $unauth_response['status'] ) && $unauth_response['status'] >= 400 ) ) && $unauth_before === clone_contract_count_posts(),
		$unauth_response
	);

	$format_fallback_body = clone_contract_format_fallback_body( $state );
	$format_fallback      = clone_contract_dispatch( $format_fallback_body, $state['user_id'], $state['nonce'] );
	$format_fallback_info = clone_contract_response_info( $format_fallback );
	$format_fallback_id   = ! empty( $format_fallback_info['data']['id'] ) ? (int) $format_fallback_info['data']['id'] : 0;
	$result['responses']['format_fallback'] = $format_fallback_info;
	$format_fallback_target = $format_fallback_id ? clone_contract_snapshot( $format_fallback_id ) : array();
	clone_contract_assert(
		$result,
		'source format is copied when not edited',
		$format_fallback_id > 0 && $source_before['format'] === $format_fallback_target['format'],
		array(
			'source' => $source_before['format'],
			'target' => isset( $format_fallback_target['format'] ) ? $format_fallback_target['format'] : null,
		)
	);
	if ( $format_fallback_id ) {
		$result['target_ids'][] = $format_fallback_id;
	}
	$invalid_format = $body;
	$invalid_format['request_id'] = wp_generate_uuid4();
	$invalid_format['edited']['format'] = 'clone-contract-invalid-format';
	clone_contract_expect_rejected( $result, 'invalid format leaves no target', $invalid_format, $state );

	$sticky_before = clone_contract_snapshot( (int) $state['sticky_source_id'] );
	$sticky_fallback = clone_contract_dispatch( clone_contract_sticky_body( $state ), $state['user_id'], $state['nonce'] );
	$sticky_fallback_info = clone_contract_response_info( $sticky_fallback );
	$sticky_fallback_id = ! empty( $sticky_fallback_info['data']['id'] ) ? (int) $sticky_fallback_info['data']['id'] : 0;
	$sticky_fallback_target = $sticky_fallback_id ? clone_contract_snapshot( $sticky_fallback_id ) : array();
	$result['responses']['sticky_fallback'] = $sticky_fallback_info;
	clone_contract_assert( $result, 'saved sticky state is copied', $sticky_fallback_id > 0 && true === $sticky_fallback_target['sticky'], $sticky_fallback_target );
	if ( $sticky_fallback_id ) {
		$result['target_ids'][] = $sticky_fallback_id;
	}

	$sticky_override = clone_contract_sticky_body( $state, false );
	$sticky_override_response = clone_contract_dispatch( $sticky_override, $state['user_id'], $state['nonce'] );
	$sticky_override_info = clone_contract_response_info( $sticky_override_response );
	$sticky_override_id = ! empty( $sticky_override_info['data']['id'] ) ? (int) $sticky_override_info['data']['id'] : 0;
	$sticky_override_target = $sticky_override_id ? clone_contract_snapshot( $sticky_override_id ) : array();
	$result['responses']['sticky_override'] = $sticky_override_info;
	clone_contract_assert( $result, 'unsaved sticky change is applied', $sticky_override_id > 0 && false === $sticky_override_target['sticky'], $sticky_override_target );
	if ( $sticky_override_id ) {
		$result['target_ids'][] = $sticky_override_id;
	}
	$sticky_after = clone_contract_snapshot( (int) $state['sticky_source_id'] );
	clone_contract_assert( $result, 'sticky source remains unchanged', serialize( $sticky_before ) === serialize( $sticky_after ), array( 'before' => $sticky_before, 'after' => $sticky_after ) );

	$source_after = clone_contract_snapshot( (int) $state['source_id'] );
	clone_contract_assert( $result, 'source row and owned state remain unchanged', serialize( $source_before ) === serialize( $source_after ), array( 'before' => $source_before, 'after' => $source_after ) );
	clone_contract_assert( $result, 'direct SQL source rows remain unchanged', serialize( $source_before['db'] ) === serialize( $source_after['db'] ), array( 'before' => $source_before['db'], 'after' => $source_after['db'] ) );

	// The same body, including request_id, must return the original target and
	// must not insert another draft.
	$replay_before = clone_contract_count_posts();
	$replay = clone_contract_dispatch( $body, $state['user_id'], $state['nonce'] );
	$replay_info = clone_contract_response_info( $replay );
	$result['responses']['replay'] = $replay_info;
	$replay_id = ! empty( $replay_info['data']['id'] ) ? (int) $replay_info['data']['id'] : 0;
	clone_contract_assert( $result, 'same request_id replays the same target', $target_id > 0 && $replay_id === $target_id, array( 'first' => $target_id, 'replay' => $replay_id, 'response' => $replay_info ) );
	clone_contract_assert( $result, 'same request_id creates no duplicate', $replay_before === clone_contract_count_posts(), array( 'before' => $replay_before, 'after' => clone_contract_count_posts() ) );

	$conflict = $body;
	$conflict['copy_title'] = 'Conflicting request payload';
	$conflict_info = clone_contract_response_info( clone_contract_dispatch( $conflict, $state['user_id'], $state['nonce'] ) );
	$result['responses']['idempotency_conflict'] = $conflict_info;
	clone_contract_assert( $result, 'same request_id with a different payload is rejected', ! empty( $conflict_info['error'] ) || $conflict_info['status'] >= 400, $conflict_info );

	$idempotency_option = 'clone_post_unsaved_changes_' . md5( $state['user_id'] . ':' . $body['request_id'] );
	$idempotency_record = get_option( $idempotency_option, array() );
	clone_contract_assert(
		$result,
		'idempotency records have bounded retention',
		isset( $idempotency_record['expires_at'] ) && (int) $idempotency_record['expires_at'] > time(),
		$idempotency_record
	);
	clone_contract_assert(
		$result,
		'idempotency cleanup is scheduled at reservation time',
		false !== wp_next_scheduled( 'clone_post_unsaved_changes_expire_idempotency', array( $idempotency_option ) ),
		wp_next_scheduled( 'clone_post_unsaved_changes_expire_idempotency', array( $idempotency_option ) )
	);
	$idempotency_record['expires_at'] = time() - 1;
	update_option( $idempotency_option, $idempotency_record, false );
	do_action( 'clone_post_unsaved_changes_expire_idempotency', $idempotency_option );
	clone_contract_assert(
		$result,
		'expired idempotency records are removed',
		false === get_option( $idempotency_option, false ),
		get_option( $idempotency_option, false )
	);
	wp_clear_scheduled_hook( 'clone_post_unsaved_changes_expire_idempotency', array( $idempotency_option ) );

	clone_contract_register_unsupported_types();
	if ( clone_contract_woocommerce_available() ) {
		$result['environment']['woocommerce_editor'] = function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( 'product' ) ? 'block' : 'classic';
		$result['environment']['woocommerce_adapter_test'] = 'enabled (forced block-editor contract)';
		$woo_source_id = clone_contract_create_woocommerce_product( $state );
		$woo_before    = clone_contract_snapshot( $woo_source_id );
		$woo_body      = clone_contract_woocommerce_body( $woo_source_id, $state );
		$force_product_block_editor = static function ( $use_block_editor, $post_type ) {
			return 'product' === $post_type ? true : $use_block_editor;
		};
		add_filter( 'use_block_editor_for_post_type', $force_product_block_editor, 10, 2 );
		try {
			$woo_response = clone_contract_response_info( clone_contract_dispatch( $woo_body, $state['user_id'], $state['nonce'] ) );
		} finally {
			remove_filter( 'use_block_editor_for_post_type', $force_product_block_editor, 10 );
		}
		$woo_target_id = ! empty( $woo_response['data']['id'] ) ? (int) $woo_response['data']['id'] : 0;
		$result['responses']['woocommerce'] = $woo_response;
		clone_contract_assert( $result, 'WooCommerce product returns a native draft target', $woo_target_id > 0, $woo_response );
		clone_contract_assert( $result, 'WooCommerce product response has the adapter marker', isset( $woo_response['data']['adapter'] ) && 'woocommerce' === $woo_response['data']['adapter'], $woo_response );
		if ( $woo_target_id ) {
			$result['target_ids'][] = $woo_target_id;
			$woo_target         = clone_contract_snapshot( $woo_target_id );
			$woo_target_product = wc_get_product( $woo_target_id );
				clone_contract_assert( $result, 'WooCommerce target is a draft', 'draft' === $woo_target['post_status'], $woo_target );
				clone_contract_assert( $result, 'WooCommerce saved product data uses native duplication', $woo_target_product && '19.99' === $woo_target_product->get_regular_price(), $woo_target_product ? $woo_target_product->get_regular_price() : null );
				clone_contract_assert( $result, 'WooCommerce supported core overlay is applied', $woo_body['copy_title'] === $woo_target['post_title'] && $woo_body['edited']['content'] === $woo_target['post_content'] && $woo_body['edited']['excerpt'] === $woo_target['post_excerpt'], $woo_target );
				clone_contract_assert( $result, 'WooCommerce featured-media removal overlay is applied', 0 === $woo_target['thumbnail'], $woo_target['thumbnail'] );
		}
		$woo_after = clone_contract_snapshot( $woo_source_id );
		clone_contract_assert( $result, 'WooCommerce source remains unchanged', serialize( $woo_before ) === serialize( $woo_after ), array( 'before' => $woo_before, 'after' => $woo_after ) );
		$woo_dirty = $woo_body;
		$woo_dirty['request_id'] = wp_generate_uuid4();
		$woo_dirty['edited']['regular_price'] = '1.00';
		clone_contract_expect_rejected( $result, 'unsaved WooCommerce-specific fields are rejected before insertion', $woo_dirty, $state );
		wp_delete_post( $woo_source_id, true );
	} else {
		$result['environment']['woocommerce_adapter_test'] = 'skipped: WooCommerce native APIs are unavailable';
		$denied_id = clone_contract_denied_source( 'product', $state['user_id'] );
		$denied = $body;
		$denied['source_id'] = $denied_id;
		$denied['request_id'] = wp_generate_uuid4();
		clone_contract_expect_rejected( $result, 'product sources are explicitly unsupported without WooCommerce', $denied, $state );
		wp_delete_post( $denied_id, true );
	}
	foreach ( array( 'product_variation' ) as $post_type ) {
		$denied_id = clone_contract_denied_source( $post_type, $state['user_id'] );
		$denied = $body;
		$denied['source_id'] = $denied_id;
		$denied['request_id'] = wp_generate_uuid4();
		clone_contract_expect_rejected( $result, $post_type . ' sources are explicitly unsupported', $denied, $state );
		wp_delete_post( $denied_id, true );
	}

	$elementor_id = clone_contract_insert_post(
		array(
			'post_type'   => 'clone_contract_item',
			'post_status' => 'publish',
			'post_title'  => 'Elementor document fixture ' . $state['suffix'],
			'post_author' => $state['user_id'],
		)
	);
	update_post_meta( $elementor_id, '_elementor_edit_mode', 'builder' );
	update_post_meta( $elementor_id, '_elementor_data', '[]' );
	$elementor = $body;
	$elementor['source_id'] = $elementor_id;
	$elementor['request_id'] = wp_generate_uuid4();
	clone_contract_expect_rejected( $result, 'Elementor document enters no generic clone', $elementor, $state );
	wp_delete_post( $elementor_id, true );

	$elementor_mode = $body;
	$elementor_mode['request_id'] = wp_generate_uuid4();
	$elementor_mode['editor'] = 'elementor';
	clone_contract_expect_rejected( $result, 'Elementor editor mode is rejected for non-Elementor sources or without Elementor adapter', $elementor_mode, $state );

	$elementor_reserved = $body;
	$elementor_reserved['request_id'] = wp_generate_uuid4();
	$elementor_reserved['editor'] = 'elementor';
	$elementor_reserved['edited'] = array(
		'elementor' => array(
			'elements' => array(),
			'settings' => array( 'post_status' => 'publish' ),
		),
	);
	clone_contract_expect_rejected( $result, 'Elementor reserved settings are rejected before insertion', $elementor_reserved, $state );

	$elementor_malformed = $body;
	$elementor_malformed['request_id'] = wp_generate_uuid4();
	$elementor_malformed['editor'] = 'elementor';
	$elementor_malformed['edited'] = array( 'elementor' => array( 'elements' => array() ) );
	clone_contract_expect_rejected( $result, 'Malformed Elementor snapshots are rejected before insertion', $elementor_malformed, $state );

	foreach ( array( 'trash', 'auto-draft' ) as $status ) {
		$status_id = clone_contract_insert_post(
			array(
				'post_type'   => 'clone_contract_item',
				'post_status' => $status,
				'post_title'  => 'Unsupported ' . $status . ' fixture',
				'post_author' => $state['user_id'],
			)
		);
		$status_body = $body;
		$status_body['source_id'] = $status_id;
		$status_body['request_id'] = wp_generate_uuid4();
		clone_contract_expect_rejected( $result, $status . ' sources enter no clone', $status_body, $state );
		wp_delete_post( $status_id, true );
	}

	$attachment_body = $body;
	$attachment_body['source_id'] = (int) $state['attachment_id'];
	$attachment_body['request_id'] = wp_generate_uuid4();
	clone_contract_expect_rejected( $result, 'attachment sources enter no clone', $attachment_body, $state );

	$revision_body = $body;
	$revision_body['source_id'] = (int) $state['revision_id'];
	$revision_body['request_id'] = wp_generate_uuid4();
	clone_contract_expect_rejected( $result, 'revision sources enter no clone', $revision_body, $state );

	$unknown_field = $body;
	$unknown_field['request_id'] = wp_generate_uuid4();
	$unknown_field['edited']['unknown_field'] = 'must reject';
	clone_contract_expect_rejected( $result, 'unsupported dirty field is rejected before insertion', $unknown_field, $state );

	$unknown_taxonomy = $body;
	$unknown_taxonomy['request_id'] = wp_generate_uuid4();
	$unknown_taxonomy['edited']['taxonomies']['clone_contract_unknown'] = array( 1 );
	clone_contract_expect_rejected( $result, 'unsupported dirty taxonomy is rejected before insertion', $unknown_taxonomy, $state );

	$invalid_term = $body;
	$invalid_term['request_id'] = wp_generate_uuid4();
	$invalid_term['edited']['taxonomies']['categories'] = array( 999999999 );
	clone_contract_expect_rejected( $result, 'invalid term failure leaves no target', $invalid_term, $state );

	$private_meta = $body;
	$private_meta['request_id'] = wp_generate_uuid4();
	$private_meta['edited']['meta']['clone_contract_private'] = 'must reject';
	clone_contract_expect_rejected( $result, 'unallowlisted meta is rejected before insertion', $private_meta, $state );

	$missing_source = $body;
	$missing_source['source_id'] = 999999999;
	$missing_source['request_id'] = wp_generate_uuid4();
	clone_contract_expect_rejected( $result, 'missing source is rejected before insertion', $missing_source, $state );

	// Excluded `category` taxonomy on standard `post` clears WP's default Uncategorized term.
	$exclude_category = static function ( $taxonomies ) {
		$taxonomies[] = 'category';
		return $taxonomies;
	};
	$excluded_cat_body = clone_contract_sticky_body( $state, false );
	$excluded_cat_body['copy_title'] = 'Excluded category post ' . $state['suffix'];
	$excluded_cat_body['edited']['title'] = $excluded_cat_body['copy_title'];
	add_filter( 'clone_post_unsaved_changes_excluded_taxonomies', $exclude_category, 10, 1 );
	try {
		$excluded_cat_response = clone_contract_response_info( clone_contract_dispatch( $excluded_cat_body, $state['user_id'], $state['nonce'] ) );
	} finally {
		remove_filter( 'clone_post_unsaved_changes_excluded_taxonomies', $exclude_category, 10 );
	}
	$excluded_cat_target_id = ! empty( $excluded_cat_response['data']['id'] ) ? (int) $excluded_cat_response['data']['id'] : 0;
	if ( $excluded_cat_target_id ) {
		$result['target_ids'][] = $excluded_cat_target_id;
	}
	$excluded_cat_terms = $excluded_cat_target_id ? wp_get_object_terms( $excluded_cat_target_id, 'category', array( 'fields' => 'ids' ) ) : array( 'missing' );
	clone_contract_assert(
		$result,
		'excluding category leaves zero terms instead of WordPress default category',
		$excluded_cat_target_id > 0 && is_array( $excluded_cat_terms ) && empty( $excluded_cat_terms ),
		$excluded_cat_terms
	);

	// save_post-initialized meta deduplication, expanded default exclusions, and raw serialized objects.
	$meta_edge_source_id = clone_contract_insert_post(
		array(
			'post_type'    => 'clone_contract_item',
			'post_status'  => 'publish',
			'post_title'   => 'Meta edge source ' . $state['suffix'],
			'post_content' => 'Meta edge source content.',
			'post_author'  => $state['user_id'],
		)
	);
	add_post_meta( $meta_edge_source_id, 'clone_contract_default', 'saved default value' );
	add_post_meta( $meta_edge_source_id, '_jetpack_related_posts_cache', 'cached-jetpack' );
	add_post_meta( $meta_edge_source_id, '_trp_test', 'cached-translatepress' );
	add_post_meta( $meta_edge_source_id, '_cdp_origin', 'cached-cdp' );
	$raw_serialized_obj = 'O:28:"CloneContractUninstantiable":1:{s:1:"x";i:1;}';
	$wpdb->insert(
		$wpdb->postmeta,
		array(
			'post_id'    => $meta_edge_source_id,
			'meta_key'   => 'clone_contract_raw_object',
			'meta_value' => $raw_serialized_obj,
		),
		array( '%d', '%s', '%s' )
	);
	$init_meta_on_save = static function ( $post_id, $post, $update ) {
		if ( ! $update && 'draft' === $post->post_status && 'clone_contract_item' === $post->post_type ) {
			add_post_meta( $post_id, 'clone_contract_default', 'save_post_init' );
		}
	};
	$meta_edge_body = array(
		'source_id'  => $meta_edge_source_id,
		'request_id' => wp_generate_uuid4(),
		'editor'     => 'block',
		'copy_title' => 'Meta edge target ' . $state['suffix'],
		'edited'     => array( 'title' => 'Meta edge target ' . $state['suffix'] ),
	);
	remove_filter( 'clone_post_unsaved_changes_allowed_meta_keys', 'clone_contract_allowed_meta_keys', 10 );
	add_action( 'save_post', $init_meta_on_save, 10, 3 );
	try {
		$meta_edge_response = clone_contract_response_info( clone_contract_dispatch( $meta_edge_body, $state['user_id'], $state['nonce'] ) );
	} finally {
		remove_action( 'save_post', $init_meta_on_save, 10 );
		add_filter( 'clone_post_unsaved_changes_allowed_meta_keys', 'clone_contract_allowed_meta_keys', 10, 3 );
		wp_delete_post( $meta_edge_source_id, true );
	}
	$meta_edge_target_id = ! empty( $meta_edge_response['data']['id'] ) ? (int) $meta_edge_response['data']['id'] : 0;
	if ( $meta_edge_target_id ) {
		$result['target_ids'][] = $meta_edge_target_id;
	}
	$meta_edge_snapshot = $meta_edge_target_id ? clone_contract_snapshot( $meta_edge_target_id ) : array();
	$copied_raw_obj = $meta_edge_target_id ? $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
			$meta_edge_target_id,
			'clone_contract_raw_object'
		)
	) : null;
	clone_contract_assert(
		$result,
		'save_post-initialized meta is replaced without duplication and new default exclusions stay omitted',
		$meta_edge_target_id > 0
			&& isset( $meta_edge_snapshot['meta']['clone_contract_default'] )
			&& array( 'saved default value' ) === $meta_edge_snapshot['meta']['clone_contract_default']
			&& ! isset(
				$meta_edge_snapshot['meta']['_jetpack_related_posts_cache'],
				$meta_edge_snapshot['meta']['_trp_test'],
				$meta_edge_snapshot['meta']['_cdp_origin']
			),
		isset( $meta_edge_snapshot['meta'] ) ? $meta_edge_snapshot['meta'] : $meta_edge_response
	);
	clone_contract_assert(
		$result,
		'serialized PHP object meta is preserved raw without class instantiation',
		$meta_edge_target_id > 0 && $raw_serialized_obj === $copied_raw_obj,
		array( 'expected' => $raw_serialized_obj, 'actual' => $copied_raw_obj )
	);

	// post_content_filtered preservation vs clearing and KSES rgba() inline color CSS preservation.
	$kses_source_content = '<!-- wp:paragraph --><p><span style="color: rgba(12, 34, 56, 0.5)">Highlight</span></p><!-- /wp:paragraph -->';
	$filtered_source_id  = clone_contract_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Filtered KSES source ' . $state['suffix'],
			'post_content' => $kses_source_content,
			'post_author'  => $state['user_id'],
		)
	);
	$wpdb->update(
		$wpdb->posts,
		array( 'post_content_filtered' => 'Markdown source payload' ),
		array( 'ID' => $filtered_source_id ),
		array( '%s' ),
		array( '%d' )
	);
	clean_post_cache( $filtered_source_id );
	$was_unfiltered = current_user_can( 'unfiltered_html' );
	$deny_unfiltered = static function ( $caps, $cap ) {
		if ( 'unfiltered_html' === $cap ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	};
	add_filter( 'map_meta_cap', $deny_unfiltered, 10, 2 );
	if ( function_exists( 'kses_init_filters' ) ) {
		kses_init_filters();
	}
	try {
		$keep_filtered_body = array(
			'source_id'  => $filtered_source_id,
			'request_id' => wp_generate_uuid4(),
			'editor'     => 'block',
			'copy_title' => 'Keep filtered clone ' . $state['suffix'],
			'edited'     => array( 'title' => 'Keep filtered clone ' . $state['suffix'] ),
		);
		$keep_filtered_resp = clone_contract_response_info( clone_contract_dispatch( $keep_filtered_body, $state['user_id'], $state['nonce'] ) );
		$keep_filtered_id   = ! empty( $keep_filtered_resp['data']['id'] ) ? (int) $keep_filtered_resp['data']['id'] : 0;
		if ( $keep_filtered_id ) {
			$result['target_ids'][] = $keep_filtered_id;
		}
		$keep_filtered_post = $keep_filtered_id ? get_post( $keep_filtered_id ) : null;
		clone_contract_assert(
			$result,
			'unedited content preserves post_content_filtered and KSES rgba() inline color',
			$keep_filtered_post
				&& 'Markdown source payload' === $keep_filtered_post->post_content_filtered
				&& 1 === preg_match( '/rgba\(\s*12\s*,\s*34\s*,\s*56\s*,\s*0\.5\s*\)/', $keep_filtered_post->post_content ),
			$keep_filtered_post ? array( 'filtered' => $keep_filtered_post->post_content_filtered, 'content' => $keep_filtered_post->post_content ) : $keep_filtered_resp
		);

		$edit_filtered_body = array(
			'source_id'  => $filtered_source_id,
			'request_id' => wp_generate_uuid4(),
			'editor'     => 'block',
			'copy_title' => 'Edited filtered clone ' . $state['suffix'],
			'edited'     => array(
				'title'   => 'Edited filtered clone ' . $state['suffix'],
				'content' => '<!-- wp:paragraph --><p><span style="color: rgba(12, 34, 56, 0.5)">Edited</span></p><!-- /wp:paragraph -->',
			),
		);
		$edit_filtered_resp = clone_contract_response_info( clone_contract_dispatch( $edit_filtered_body, $state['user_id'], $state['nonce'] ) );
		$edit_filtered_id   = ! empty( $edit_filtered_resp['data']['id'] ) ? (int) $edit_filtered_resp['data']['id'] : 0;
		if ( $edit_filtered_id ) {
			$result['target_ids'][] = $edit_filtered_id;
		}
		$edit_filtered_post = $edit_filtered_id ? get_post( $edit_filtered_id ) : null;
		clone_contract_assert(
			$result,
			'edited content clears post_content_filtered while keeping KSES rgba() inline color',
			$edit_filtered_post
				&& '' === $edit_filtered_post->post_content_filtered
				&& 1 === preg_match( '/rgba\(\s*12\s*,\s*34\s*,\s*56\s*,\s*0\.5\s*\)/', $edit_filtered_post->post_content ),
			$edit_filtered_post ? array( 'filtered' => $edit_filtered_post->post_content_filtered, 'content' => $edit_filtered_post->post_content ) : $edit_filtered_resp
		);
	} finally {
		remove_filter( 'map_meta_cap', $deny_unfiltered, 10 );
		if ( $was_unfiltered && function_exists( 'kses_remove_filters' ) ) {
			kses_remove_filters();
		}
		wp_delete_post( $filtered_source_id, true );
	}

	// Empty taxonomy overlay enforces assign_terms capability (403) before modifying terms.
	$category_tax     = get_taxonomy( 'category' );
	$prev_assign_cap  = $category_tax ? $category_tax->cap->assign_terms : 'edit_posts';
	$revoke_assign_cap = static function ( $caps, $cap ) {
		if ( 'clone_contract_assign_tax' === $cap ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	};
	$empty_tax_forbid = $body;
	$empty_tax_forbid['request_id'] = wp_generate_uuid4();
	$empty_tax_forbid['edited']['taxonomies']['categories'] = array();
	if ( $category_tax ) {
		$category_tax->cap->assign_terms = 'clone_contract_assign_tax';
	}
	add_filter( 'map_meta_cap', $revoke_assign_cap, 10, 2 );
	try {
		$forbid_info = clone_contract_expect_rejected( $result, 'empty taxonomy overlay respects assign_terms cap', $empty_tax_forbid, $state );
		if ( ! empty( $forbid_info['data']['id'] ) ) {
			$result['target_ids'][] = (int) $forbid_info['data']['id'];
		}
		clone_contract_assert(
			$result,
			'empty taxonomy assign_terms rejection returns HTTP 403',
			isset( $forbid_info['status'] ) && 403 === (int) $forbid_info['status'],
			$forbid_info
		);
	} finally {
		remove_filter( 'map_meta_cap', $revoke_assign_cap, 10 );
		if ( $category_tax ) {
			$category_tax->cap->assign_terms = $prev_assign_cap;
		}
	}

	// Invalid scalar/type inputs are rejected with HTTP 400 and create no posts.
	$invalid_scalar_cases = array(
		'non-numeric featured_media' => static function ( $payload ) {
			$payload['edited']['featured_media'] = 'abc';
			return $payload;
		},
		'array menu_order'           => static function ( $payload ) {
			$payload['edited']['menu_order'] = array( 1 );
			return $payload;
		},
		'invalid comment_status'     => static function ( $payload ) {
			$payload['edited']['comment_status'] = 'invalid';
			return $payload;
		},
		'array copy_title'           => static function ( $payload ) {
			$payload['copy_title'] = array( 'bad' );
			return $payload;
		},
	);
	foreach ( $invalid_scalar_cases as $label => $mutate ) {
		$invalid_payload = $mutate( $body );
		$invalid_payload['request_id'] = wp_generate_uuid4();
		$invalid_info = clone_contract_expect_rejected( $result, 'invalid scalar type (' . $label . ')', $invalid_payload, $state );
		clone_contract_assert(
			$result,
			'invalid scalar type (' . $label . ') returns HTTP 400',
			isset( $invalid_info['status'] ) && 400 === (int) $invalid_info['status'],
			$invalid_info
		);
	}

	// List-screen copy: the saved post goes through the same clone path, with
	// no unsaved overlay and a generated "(Copy)" title.
	if ( function_exists( 'clone_post_unsaved_changes_copy_saved_post' ) ) {
		wp_set_current_user( (int) $state['user_id'] );
		$list_source_before = clone_contract_snapshot( (int) $state['source_id'] );
		$list_source        = get_post( (int) $state['source_id'] );
		$list_target_id     = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		$list_ok            = is_int( $list_target_id ) && $list_target_id > 0;
		if ( $list_ok ) {
			$result['target_ids'][] = $list_target_id;
		}
		$list_target = $list_ok ? get_post( $list_target_id ) : null;
		clone_contract_assert( $result, 'list copy returns a new draft ID', $list_ok && $list_target_id !== (int) $state['source_id'], $list_target_id );
		clone_contract_assert( $result, 'list copy creates a draft', $list_target && 'draft' === $list_target->post_status, $list_target ? $list_target->post_status : null );
		clone_contract_assert(
			$result,
			'list copy keeps saved content and gets a (Copy) title',
			$list_target
				&& $list_target->post_content === $list_source->post_content
				&& clone_post_unsaved_changes_build_copy_title( $list_source->post_title ) === $list_target->post_title,
			$list_target ? $list_target->post_title : null
		);
		clone_contract_assert( $result, 'list copy is owned by the current user', $list_target && (int) $list_target->post_author === (int) $state['user_id'], null );
		clone_contract_assert( $result, 'list copy leaves the source unchanged', clone_contract_snapshot( (int) $state['source_id'] ) === $list_source_before, null );

		$list_count_before = clone_contract_count_posts();
		wp_set_current_user( 0 );
		$list_denied = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		wp_set_current_user( (int) $state['user_id'] );
		clone_contract_assert( $result, 'list copy is refused without edit capability', is_wp_error( $list_denied ), is_wp_error( $list_denied ) ? $list_denied->get_error_code() : $list_denied );
		$list_missing = clone_post_unsaved_changes_copy_saved_post( PHP_INT_MAX );
		clone_contract_assert( $result, 'list copy is refused for a missing post', is_wp_error( $list_missing ), null );
		$list_disable = static function ( $enabled, $post ) use ( $state ) {
			return (int) $post->ID === (int) $state['source_id'] ? false : $enabled;
		};
		add_filter( 'clone_post_unsaved_changes_enable_copy_actions', $list_disable, 10, 2 );
		$list_disabled = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		remove_filter( 'clone_post_unsaved_changes_enable_copy_actions', $list_disable, 10 );
		clone_contract_assert(
			$result,
			'list copy is refused when the copy-actions filter returns false',
			is_wp_error( $list_disabled ) && 'clone_post_unsaved_changes_copy_actions_disabled' === $list_disabled->get_error_code(),
			is_wp_error( $list_disabled ) ? $list_disabled->get_error_code() : $list_disabled
		);
		clone_contract_assert( $result, 'refused list copies create no posts', clone_contract_count_posts() === $list_count_before, null );

		if ( function_exists( 'clone_post_unsaved_changes_copy_saved_posts' ) ) {
			$batch = clone_post_unsaved_changes_copy_saved_posts( array( (int) $state['source_id'], (string) $state['source_id'], PHP_INT_MAX ) );
			foreach ( $batch['created'] as $batch_target_id ) {
				$result['target_ids'][] = (int) $batch_target_id;
			}
			clone_contract_assert(
				$result,
				'batch copy copies each source once and reports failures per ID',
				array( (int) $state['source_id'] ) === array_keys( $batch['created'] )
					&& array( PHP_INT_MAX ) === array_keys( $batch['errors'] )
					&& 'draft' === get_post_status( reset( $batch['created'] ) ),
				$batch
			);
		}
	}

	// Saved copies work for post types that use the Classic Editor; the REST
	// endpoint still requires the block editor.
	if ( function_exists( 'clone_post_unsaved_changes_copy_saved_post' ) ) {
		add_filter( 'use_block_editor_for_post_type', '__return_false', 99 );
		$classic_target_id = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		$classic_body               = clone_contract_success_body( $state );
		$classic_body['request_id'] = wp_generate_uuid4();
		$classic_rest               = clone_contract_response_info( clone_contract_dispatch( $classic_body, $state['user_id'], $state['nonce'] ) );
		remove_filter( 'use_block_editor_for_post_type', '__return_false', 99 );
		if ( is_int( $classic_target_id ) ) {
			$result['target_ids'][] = $classic_target_id;
		}
		if ( ! empty( $classic_rest['data']['id'] ) ) {
			$result['target_ids'][] = (int) $classic_rest['data']['id'];
		}
		clone_contract_assert( $result, 'saved copy works when the post type uses the Classic Editor', is_int( $classic_target_id ) && 'draft' === get_post_status( $classic_target_id ), is_wp_error( $classic_target_id ) ? $classic_target_id->get_error_code() : $classic_target_id );
		clone_contract_assert(
			$result,
			'REST Save As still requires the block editor',
			isset( $classic_rest['data']['code'] ) && 'clone_post_unsaved_changes_unsupported_editor' === $classic_rest['data']['code'],
			$classic_rest
		);
	}

	// The Classic Editor Publish box gets a copy link for eligible posts only.
	if ( function_exists( 'clone_post_unsaved_changes_submitbox_link' ) ) {
		ob_start();
		clone_post_unsaved_changes_submitbox_link( get_post( (int) $state['source_id'] ) );
		$submitbox_html = (string) ob_get_clean();
		ob_start();
		clone_post_unsaved_changes_submitbox_link( null );
		wp_set_current_user( 0 );
		clone_post_unsaved_changes_submitbox_link( get_post( (int) $state['source_id'] ) );
		wp_set_current_user( (int) $state['user_id'] );
		$submitbox_none = (string) ob_get_clean();
		clone_contract_assert(
			$result,
			'Publish box copy link targets the source with a nonce and opens the draft',
			false !== strpos( $submitbox_html, 'action=clone_post_unsaved_changes_copy' )
				&& false !== strpos( $submitbox_html, 'post=' . (int) $state['source_id'] )
				&& false !== strpos( $submitbox_html, 'open=1' )
				&& false !== strpos( $submitbox_html, '_wpnonce=' ),
			$submitbox_html
		);
		clone_contract_assert( $result, 'Publish box copy link is hidden without a post or permission', '' === $submitbox_none, $submitbox_none );
	}

	// Bulk copies stop at the limit and report what was left out.
	if ( function_exists( 'clone_post_unsaved_changes_handle_bulk_copy' ) ) {
		$bulk_limit = static function () {
			return 1;
		};
		$bulk_extra = wp_insert_post( array( 'post_type' => get_post_type( (int) $state['source_id'] ), 'post_status' => 'publish', 'post_title' => 'Contract bulk limit' ) );
		add_filter( 'clone_post_unsaved_changes_bulk_copy_limit', $bulk_limit );
		$bulk_before = clone_contract_count_posts();
		clone_post_unsaved_changes_handle_bulk_copy( 'edit.php', 'clone_post_unsaved_changes_bulk_copy', array( (int) $state['source_id'], $bulk_extra ) );
		remove_filter( 'clone_post_unsaved_changes_bulk_copy_limit', $bulk_limit );
		$bulk_notice = get_transient( 'clone_post_unsaved_changes_notice_' . get_current_user_id() );
		delete_transient( 'clone_post_unsaved_changes_notice_' . get_current_user_id() );
		if ( is_array( $bulk_notice ) && ! empty( $bulk_notice['created'] ) ) {
			foreach ( $bulk_notice['created'] as $bulk_created_id ) {
				$result['target_ids'][] = (int) $bulk_created_id;
			}
		}
		$result['target_ids'][] = (int) $bulk_extra;
		clone_contract_assert(
			$result,
			'bulk copy stops at the limit and records the skipped count',
			is_array( $bulk_notice )
				&& 1 === count( $bulk_notice['created'] )
				&& 1 === (int) $bulk_notice['skipped']
				&& 1 === (int) $bulk_notice['limit']
				&& clone_contract_count_posts() === $bulk_before + 1,
			$bulk_notice
		);
	}

	// Copy titles: explicit title, then the filter, then the default.
	if ( function_exists( 'clone_post_unsaved_changes_copy_saved_post' ) ) {
		$title_explicit_id = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'], '  Contract custom title  ' );
		$title_filter      = static function ( $title, $source ) {
			return 'Filtered: ' . $source->ID;
		};
		add_filter( 'clone_post_unsaved_changes_copy_title', $title_filter, 10, 2 );
		$title_filtered_id = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		$title_kept_id     = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'], 'Contract kept title' );
		remove_filter( 'clone_post_unsaved_changes_copy_title', $title_filter, 10 );
		add_filter( 'clone_post_unsaved_changes_copy_title', '__return_empty_string' );
		$title_fallback_id = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		remove_filter( 'clone_post_unsaved_changes_copy_title', '__return_empty_string' );
		foreach ( array( $title_explicit_id, $title_filtered_id, $title_kept_id, $title_fallback_id ) as $title_id ) {
			if ( is_int( $title_id ) ) {
				$result['target_ids'][] = $title_id;
			}
		}
		clone_contract_assert(
			$result,
			'copy title: explicit title is used and not filtered, the filter replaces the default, an empty filter result falls back',
			is_int( $title_explicit_id ) && 'Contract custom title' === get_post( $title_explicit_id )->post_title
				&& is_int( $title_kept_id ) && 'Contract kept title' === get_post( $title_kept_id )->post_title
				&& is_int( $title_filtered_id ) && 'Filtered: ' . (int) $state['source_id'] === get_post( $title_filtered_id )->post_title
				&& is_int( $title_fallback_id ) && clone_post_unsaved_changes_build_copy_title( get_post( (int) $state['source_id'] )->post_title ) === get_post( $title_fallback_id )->post_title,
			array( $title_explicit_id, $title_filtered_id, $title_fallback_id )
		);
	}

	// Several copies of one source are numbered in order.
	if ( function_exists( 'clone_post_unsaved_changes_copy_saved_posts' ) ) {
		$count_outcome = clone_post_unsaved_changes_copy_saved_posts( array( (int) $state['source_id'] ), '', 3 );
		$count_titles  = array();
		foreach ( isset( $count_outcome['drafts'] ) ? $count_outcome['drafts'] : array() as $count_draft ) {
			$result['target_ids'][] = (int) $count_draft['target_id'];
			$count_titles[]         = get_post_field( 'post_title', (int) $count_draft['target_id'] );
		}
		$count_base = clone_post_unsaved_changes_build_copy_title( get_post_field( 'post_title', (int) $state['source_id'] ) );
		clone_contract_assert(
			$result,
			'count makes that many drafts with (Copy), (Copy 2), (Copy 3) style titles',
			3 === count( $count_titles )
				&& $count_base === $count_titles[0]
				&& clone_post_unsaved_changes_build_copy_title( $count_titles[0] ) === $count_titles[1]
				&& clone_post_unsaved_changes_build_copy_title( $count_titles[1] ) === $count_titles[2]
				&& 3 === count( array_unique( $count_titles ) ),
			$count_titles
		);
	}

	// Abilities API: the copy ability follows the same rules as the list copy.
	if ( function_exists( 'wp_get_ability' ) && function_exists( 'clone_post_unsaved_changes_ability_copy' ) ) {
		$ability = wp_get_ability( 'clone-post-unsaved-changes/copy-post' );
		clone_contract_assert( $result, 'copy-post ability is registered', null !== $ability, null );
		if ( $ability ) {
			$ability_input  = array( 'post_id' => (int) $state['source_id'], 'title' => 'Contract ability copy' );
			$ability_output = $ability->execute( $ability_input );
			if ( is_array( $ability_output ) && ! empty( $ability_output['id'] ) ) {
				$result['target_ids'][] = (int) $ability_output['id'];
			}
			clone_contract_assert(
				$result,
				'copy-post ability creates a draft with the requested title',
				is_array( $ability_output )
					&& 'draft' === $ability_output['status']
					&& 'Contract ability copy' === $ability_output['title']
					&& 'draft' === get_post_status( (int) $ability_output['id'] ),
				is_wp_error( $ability_output ) ? $ability_output->get_error_message() : $ability_output
			);
			$ability_count = clone_contract_count_posts();
			wp_set_current_user( 0 );
			$ability_denied = $ability->execute( $ability_input );
			wp_set_current_user( (int) $state['user_id'] );
			$ability_invalid = $ability->execute( array( 'post_id' => 'abc' ) );
			clone_contract_assert(
				$result,
				'copy-post ability refuses a logged-out caller and invalid input, creating nothing',
				is_wp_error( $ability_denied ) && is_wp_error( $ability_invalid ) && clone_contract_count_posts() === $ability_count,
				array( is_wp_error( $ability_denied ) ? $ability_denied->get_error_code() : $ability_denied, is_wp_error( $ability_invalid ) ? $ability_invalid->get_error_code() : $ability_invalid )
			);

			// A caller without permission learns nothing about which posts exist,
			// and no site filter runs for them.
			$ability_probe_calls = 0;
			$ability_probe       = static function ( $enabled ) use ( &$ability_probe_calls ) {
				++$ability_probe_calls;
				return $enabled;
			};
			add_filter( 'clone_post_unsaved_changes_enable_copy_actions', $ability_probe );
			wp_set_current_user( 0 );
			$ability_probe_existing = clone_post_unsaved_changes_ability_can_copy( array( 'post_id' => (int) $state['source_id'] ) );
			$ability_probe_missing  = clone_post_unsaved_changes_ability_can_copy( array( 'post_id' => PHP_INT_MAX ) );
			$ability_probe_negative = clone_post_unsaved_changes_ability_can_copy( array( 'post_id' => -1 * (int) $state['source_id'] ) );
			wp_set_current_user( (int) $state['user_id'] );
			$ability_probe_negative_admin = clone_post_unsaved_changes_ability_can_copy( array( 'post_id' => -1 * (int) $state['source_id'] ) );
			remove_filter( 'clone_post_unsaved_changes_enable_copy_actions', $ability_probe );
			clone_contract_assert(
				$result,
				'copy-post permission check gives the same answer for existing and missing posts and rejects a negative ID',
				false === $ability_probe_existing && false === $ability_probe_missing && false === $ability_probe_negative && false === $ability_probe_negative_admin && 0 === $ability_probe_calls,
				array( $ability_probe_existing, $ability_probe_missing, $ability_probe_negative, $ability_probe_negative_admin, $ability_probe_calls )
			);
		}
	}

	// Site Health info section.
	if ( function_exists( 'clone_post_unsaved_changes_debug_information' ) ) {
		$health_option = 'clone_post_unsaved_changes_' . md5( 'contract-health-' . wp_generate_uuid4() );
		$health_before = clone_post_unsaved_changes_count_idempotency_records();
		add_option( $health_option, array( 'hash' => 'x', 'target_id' => 1, 'expires_at' => time() + HOUR_IN_SECONDS ), '', false );
		$health = apply_filters( 'debug_information', array() );
		delete_option( $health_option );
		$health_fields = isset( $health['clone-post-unsaved-changes']['fields'] ) ? $health['clone-post-unsaved-changes']['fields'] : array();
		clone_contract_assert(
			$result,
			'Site Health section reports the version and the stored record count',
			isset( $health_fields['version']['value'], $health_fields['request_records']['value'], $health_fields['elementor']['value'] )
				&& CLONE_POST_UNSAVED_CHANGES_VERSION === $health_fields['version']['value']
				&& $health_before + 1 === $health_fields['request_records']['value'],
			$health_fields
		);
	}

	// pre_clone can block a copy before anything is created; clone_failed reports it.
	if ( function_exists( 'clone_post_unsaved_changes_run_clone_steps' ) ) {
		$hook_seen  = array();
		$hook_block = static function () {
			return new WP_Error( 'contract_blocked', 'Blocked by contract test.', array( 'status' => 403 ) );
		};
		$hook_failed = static function ( $error, $source ) use ( &$hook_seen ) {
			$hook_seen[] = array( $error->get_error_code(), (int) $source->ID );
		};
		add_filter( 'clone_post_unsaved_changes_pre_clone', $hook_block );
		add_action( 'clone_post_unsaved_changes_clone_failed', $hook_failed, 10, 2 );
		$hook_count = clone_contract_count_posts();
		$hook_list  = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		$hook_body               = clone_contract_success_body( $state );
		$hook_body['request_id'] = wp_generate_uuid4();
		$hook_rest               = clone_contract_response_info( clone_contract_dispatch( $hook_body, $state['user_id'], $state['nonce'] ) );
		remove_filter( 'clone_post_unsaved_changes_pre_clone', $hook_block );
		$hook_retry = clone_contract_response_info( clone_contract_dispatch( $hook_body, $state['user_id'], $state['nonce'] ) );
		remove_action( 'clone_post_unsaved_changes_clone_failed', $hook_failed, 10 );
		if ( ! empty( $hook_retry['data']['id'] ) ) {
			$result['target_ids'][] = (int) $hook_retry['data']['id'];
		}
		clone_contract_assert(
			$result,
			'pre_clone blocks list and REST copies without creating posts, and clone_failed fires for each',
			is_wp_error( $hook_list ) && 'contract_blocked' === $hook_list->get_error_code()
				&& isset( $hook_rest['status'] ) && 403 === (int) $hook_rest['status']
				&& array( array( 'contract_blocked', (int) $state['source_id'] ), array( 'contract_blocked', (int) $state['source_id'] ) ) === $hook_seen,
			array( $hook_seen, $hook_rest )
		);
		clone_contract_assert( $result, 'a blocked REST request can be retried with the same request ID once unblocked', ! empty( $hook_retry['data']['id'] ) && clone_contract_count_posts() === $hook_count + 1, $hook_retry );

		// Returning false blocks too, and a failure listener that throws does
		// not change the error or lock the request record.
		$hook_throw = static function () {
			throw new RuntimeException( 'Listener failed.' );
		};
		add_filter( 'clone_post_unsaved_changes_pre_clone', '__return_false' );
		add_action( 'clone_post_unsaved_changes_clone_failed', $hook_throw );
		$hook_count              = clone_contract_count_posts();
		$hook_false              = clone_post_unsaved_changes_copy_saved_post( (int) $state['source_id'] );
		$hook_body['request_id'] = wp_generate_uuid4();
		$hook_false_rest         = clone_contract_response_info( clone_contract_dispatch( $hook_body, $state['user_id'], $state['nonce'] ) );
		remove_filter( 'clone_post_unsaved_changes_pre_clone', '__return_false' );
		remove_action( 'clone_post_unsaved_changes_clone_failed', $hook_throw );
		$hook_false_retry = clone_contract_response_info( clone_contract_dispatch( $hook_body, $state['user_id'], $state['nonce'] ) );
		if ( ! empty( $hook_false_retry['data']['id'] ) ) {
			$result['target_ids'][] = (int) $hook_false_retry['data']['id'];
		}
		clone_contract_assert(
			$result,
			'pre_clone returning false blocks the copy, and a throwing clone_failed listener leaves the error and the retry intact',
			is_wp_error( $hook_false ) && 'clone_post_unsaved_changes_copy_blocked' === $hook_false->get_error_code()
				&& isset( $hook_false_rest['status'] ) && 403 === (int) $hook_false_rest['status']
				&& ! empty( $hook_false_retry['data']['id'] ) && clone_contract_count_posts() === $hook_count + 1,
			array( is_wp_error( $hook_false ) ? $hook_false->get_error_code() : $hook_false, $hook_false_rest, $hook_false_retry )
		);
	}

	// A title filter that adds a prefix adds it once per copy.
	if ( function_exists( 'clone_post_unsaved_changes_copy_saved_posts' ) ) {
		$prefix_filter = static function ( $title ) {
			return 'Draft: ' . $title;
		};
		add_filter( 'clone_post_unsaved_changes_copy_title', $prefix_filter );
		$prefix_outcome = clone_post_unsaved_changes_copy_saved_posts( array( (int) $state['source_id'] ), '', 3 );
		remove_filter( 'clone_post_unsaved_changes_copy_title', $prefix_filter );
		$prefix_titles = array();
		foreach ( isset( $prefix_outcome['drafts'] ) ? $prefix_outcome['drafts'] : array() as $prefix_draft ) {
			$result['target_ids'][] = (int) $prefix_draft['target_id'];
			$prefix_titles[]        = get_post_field( 'post_title', (int) $prefix_draft['target_id'], 'raw' );
		}
		$prefix_ok = 3 === count( $prefix_titles ) && 3 === count( array_unique( $prefix_titles ) );
		foreach ( $prefix_titles as $prefix_title ) {
			$prefix_ok = $prefix_ok && 1 === substr_count( $prefix_title, 'Draft: ' );
		}
		clone_contract_assert( $result, 'count applies the title filter once per copy', $prefix_ok, $prefix_titles );
	}

	// A Classic Editor post type that is not REST-enabled, the default for
	// custom post types, can be copied too.
	if ( function_exists( 'clone_post_unsaved_changes_copy_saved_post' ) ) {
		register_post_type(
			'clone_contract_plain',
			array(
				'public'       => true,
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		$plain_source_id = wp_insert_post(
			array(
				'post_type'    => 'clone_contract_plain',
				'post_status'  => 'publish',
				'post_title'   => 'Contract plain source',
				'post_content' => 'Plain content.',
			)
		);
		$plain_target_id = clone_post_unsaved_changes_copy_saved_post( (int) $plain_source_id );
		clone_contract_assert(
			$result,
			'saved copy works for a post type without REST support',
			is_int( $plain_target_id ) && 'draft' === get_post_status( $plain_target_id ) && 'clone_contract_plain' === get_post_type( $plain_target_id ) && 'Plain content.' === get_post_field( 'post_content', $plain_target_id, 'raw' ),
			is_wp_error( $plain_target_id ) ? $plain_target_id->get_error_code() : $plain_target_id
		);
		if ( is_int( $plain_target_id ) ) {
			wp_delete_post( $plain_target_id, true );
		}
		wp_delete_post( (int) $plain_source_id, true );
		unregister_post_type( 'clone_contract_plain' );
	}

	// Plugins screen: support links on this plugin's row only.
	if ( function_exists( 'clone_post_unsaved_changes_plugin_row_meta' ) ) {
		$row_own   = apply_filters( 'plugin_row_meta', array( 'Version' ), 'clone-post-unsaved-changes/clone-post-unsaved-changes.php', array(), 'all' );
		$row_other = apply_filters( 'plugin_row_meta', array( 'Version' ), 'contract-other/other.php', array(), 'all' );
		clone_contract_assert(
			$result,
			'plugin row gets Support and GitHub links, other plugins do not',
			is_array( $row_own ) && false !== strpos( implode( ' ', $row_own ), 'wordpress.org/support/plugin/clone-post-unsaved-changes' )
				&& false !== strpos( implode( ' ', $row_own ), 'github.com/alimuzzaman/clone-post-unsaved-changes' )
				&& is_array( $row_other ) && false === strpos( implode( ' ', $row_other ), 'clone-post-unsaved-changes' ),
			array( $row_own, $row_other )
		);
	}

	// Expired idempotency records are removed without WP-Cron; valid and
	// legacy records stay.
	if ( function_exists( 'clone_post_unsaved_changes_sweep_expired_idempotency' ) ) {
		$sweep_expired = 'clone_post_unsaved_changes_' . md5( 'contract-expired-' . wp_generate_uuid4() );
		$sweep_valid   = 'clone_post_unsaved_changes_' . md5( 'contract-valid-' . wp_generate_uuid4() );
		$sweep_legacy  = 'clone_post_unsaved_changes_' . md5( 'contract-legacy-' . wp_generate_uuid4() );
		add_option( $sweep_expired, array( 'hash' => 'x', 'target_id' => 1, 'expires_at' => time() - 10 ), '', false );
		add_option( $sweep_valid, array( 'hash' => 'x', 'target_id' => 1, 'expires_at' => time() + HOUR_IN_SECONDS ), '', false );
		add_option( $sweep_legacy, array( 'hash' => 'x', 'target_id' => 1 ), '', false );
		// A reservation whose copy may still be running, and one long abandoned.
		$sweep_running   = 'clone_post_unsaved_changes_' . md5( 'contract-running-' . wp_generate_uuid4() );
		$sweep_abandoned = 'clone_post_unsaved_changes_' . md5( 'contract-abandoned-' . wp_generate_uuid4() );
		add_option( $sweep_running, array( 'hash' => 'x', 'target_id' => 0, 'expires_at' => time() - 10 ), '', false );
		add_option( $sweep_abandoned, array( 'hash' => 'x', 'target_id' => 0, 'expires_at' => time() - 2 * HOUR_IN_SECONDS ), '', false );
		$sweep_removed = clone_post_unsaved_changes_sweep_expired_idempotency( 100000 );
		clone_contract_assert(
			$result,
			'sweep keeps a recently expired unfinished reservation and removes an abandoned one',
			is_array( get_option( $sweep_running, false ) ) && false === get_option( $sweep_abandoned, false ),
			$sweep_removed
		);
		delete_option( $sweep_running );
		clone_contract_assert(
			$result,
			'sweep removes expired idempotency records and keeps valid and legacy ones',
			$sweep_removed >= 1
				&& false === get_option( $sweep_expired, false )
				&& is_array( get_option( $sweep_valid, false ) )
				&& is_array( get_option( $sweep_legacy, false ) ),
			$sweep_removed
		);

		add_option( $sweep_expired, array( 'hash' => 'x', 'target_id' => 1, 'expires_at' => time() - 10 ), '', false );
		$sweep_body               = clone_contract_success_body( $state );
		$sweep_body['request_id'] = wp_generate_uuid4();
		$sweep_info               = clone_contract_response_info( clone_contract_dispatch( $sweep_body, $state['user_id'], $state['nonce'] ) );
		if ( ! empty( $sweep_info['data']['id'] ) ) {
			$result['target_ids'][] = (int) $sweep_info['data']['id'];
		}
		clone_contract_assert(
			$result,
			'a successful Save As request clears expired idempotency records',
			! empty( $sweep_info['data']['id'] ) && false === get_option( $sweep_expired, false ),
			$sweep_info
		);
		delete_option( $sweep_expired );
		delete_option( $sweep_valid );
		delete_option( $sweep_legacy );
	}

	return $result;
}

/**
 * Main action dispatcher.
 */
$clone_contract_state = null;
$clone_contract_targets = array();
$clone_contract_result = array(
	'ok'         => true,
	'action'     => $clone_contract_action,
	'assertions' => array(),
	'failures'   => array(),
);

try {
	if ( 'teardown' === $clone_contract_action ) {
		$clone_contract_state = get_option( 'clone_contract_fixture_state', null );
		$clone_contract_targets = get_option( 'clone_contract_fixture_targets', array() );
		clone_contract_cleanup( $clone_contract_state, $clone_contract_targets );
		$clone_contract_result['message'] = 'Fixture state and rows removed.';
	} else {
		$clone_contract_state = clone_contract_create_fixture();
		$clone_contract_result['fixture'] = $clone_contract_state;
		if ( 'setup' === $clone_contract_action ) {
			$clone_contract_result['message'] = 'Fixture rows created; rerun with CLONE_CONTRACT_ACTION=run.';
		} else {
			$clone_contract_result = array_merge( $clone_contract_result, clone_contract_run( $clone_contract_state ) );
			$clone_contract_targets = isset( $clone_contract_result['target_ids'] ) ? $clone_contract_result['target_ids'] : array();
			if ( $clone_contract_keep ) {
				update_option( 'clone_contract_fixture_targets', $clone_contract_targets, false );
			}
		}
	}
} catch ( Throwable $clone_contract_error ) {
	$clone_contract_result['ok'] = false;
	$clone_contract_result['error'] = array(
		'class'   => get_class( $clone_contract_error ),
		'message' => $clone_contract_error->getMessage(),
		'file'    => $clone_contract_error->getFile(),
		'line'    => $clone_contract_error->getLine(),
	);
}

if ( ! $clone_contract_keep && 'setup' !== $clone_contract_action && 'teardown' !== $clone_contract_action ) {
	clone_contract_cleanup( $clone_contract_state, $clone_contract_targets );
	$clone_contract_result['cleanup'] = 'completed';
} elseif ( 'setup' === $clone_contract_action ) {
	$clone_contract_result['cleanup'] = 'skipped (CLONE_CONTRACT_ACTION=setup)';
} else {
	$clone_contract_result['cleanup'] = 'kept (set CLONE_CONTRACT_ACTION=teardown to remove)';
}

echo wp_json_encode( $clone_contract_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
if ( empty( $clone_contract_result['ok'] ) ) {
	exit( 1 );
}
