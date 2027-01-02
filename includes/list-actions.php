<?php
/**
 * "Copy to new draft" actions outside the block editor: row and bulk actions
 * on the post list screens, and an admin bar link.
 *
 * These actions copy the saved post through the same server path as the
 * editor's Save As button, with no unsaved overlay.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'post_row_actions', 'clone_post_unsaved_changes_row_actions', 10, 2 );
add_filter( 'page_row_actions', 'clone_post_unsaved_changes_row_actions', 10, 2 );
add_action( 'admin_action_clone_post_unsaved_changes_copy', 'clone_post_unsaved_changes_handle_row_copy' );
add_action( 'current_screen', 'clone_post_unsaved_changes_register_bulk_action' );
add_action( 'admin_notices', 'clone_post_unsaved_changes_render_list_notice' );
add_action( 'admin_bar_menu', 'clone_post_unsaved_changes_admin_bar_node', 81 );
add_action( 'post_submitbox_misc_actions', 'clone_post_unsaved_changes_submitbox_link' );

/**
 * Build the default title for a copy, without stacking "(Copy)" suffixes.
 *
 * Mirrors `buildCopyTitle()` in `src/title.ts`: "Hello" becomes "Hello (Copy)",
 * "Hello (Copy)" becomes "Hello (Copy 2)", and so on.
 *
 * @param string $title Source post title.
 * @return string
 */
function clone_post_unsaved_changes_build_copy_title( $title ) {
	$trimmed = trim( (string) $title );
	if ( '' === $trimmed ) {
		return __( '(Copy)', 'clone-post-unsaved-changes' );
	}

	$copy_word = __( 'Copy', 'clone-post-unsaved-changes' );
	$pattern   = '/^(.*?)\s*[\(（]' . preg_quote( $copy_word, '/' ) . '(?:\s+(\d+))?[\)）]$/iu';
	if ( 1 === preg_match( $pattern, $trimmed, $match ) ) {
		$base   = trim( $match[1] );
		$parsed = isset( $match[2] ) && '' !== $match[2] ? (int) $match[2] : 1;
		$next   = $parsed >= 1 ? $parsed + 1 : 2;
		if ( '' === $base ) {
			/* translators: %d: copy sequence number, starting at 2. */
			return sprintf( __( '(Copy %d)', 'clone-post-unsaved-changes' ), $next );
		}
		/* translators: 1: original post title, 2: copy sequence number starting at 2. */
		return sprintf( __( '%1$s (Copy %2$d)', 'clone-post-unsaved-changes' ), $base, $next );
	}

	/* translators: %s: the original post title. */
	return sprintf( __( '%s (Copy)', 'clone-post-unsaved-changes' ), $trimmed );
}

/**
 * Check whether the current user can copy a saved post from a list screen.
 *
 * Uses the same capability and source rules as the block-editor Save As
 * button, except that the post type may use the Classic Editor. Elementor
 * documents are left out.
 *
 * @param WP_Post|null $post Candidate source post.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_can_copy_saved_post( $post ) {
	// A missing post and a post the user may not copy get the same answer, and
	// the capability check runs before any site filter sees the post.
	$allowed = clone_post_unsaved_changes_user_can_copy( $post instanceof WP_Post ? $post->ID : 0 );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	/**
	 * Filters whether the "Copy to new draft" actions are offered for a post.
	 *
	 * Return false to hide the row action and admin bar link for this post and
	 * to refuse the copy. The bulk action stays in the menu, because it is not
	 * tied to one post, and reports such posts as not copied. The editor's
	 * Save As button is not affected.
	 *
	 * @param bool    $enabled Whether the copy actions are offered. Default true.
	 * @param WP_Post $post    Candidate source post.
	 */
	if ( ! apply_filters( 'clone_post_unsaved_changes_enable_copy_actions', true, $post ) ) {
		return new WP_Error(
			'clone_post_unsaved_changes_copy_actions_disabled',
			__( 'Copying is turned off for this post.', 'clone-post-unsaved-changes' ),
			array( 'status' => 403 )
		);
	}

	// Saved copies do not need the block editor, so post types edited in the
	// Classic Editor qualify. Products keep the block-editor rule of Save As.
	return clone_post_unsaved_changes_validate_source( $post, get_post_type_object( $post->post_type ), 'product' === $post->post_type ? 'block' : 'saved' );
}

/**
 * Copy a saved post into a new draft owned by the current user.
 *
 * @param int    $source_id Source post ID.
 * @param string $title     Optional title for the copy. Default: the source title with a "(Copy)" suffix.
 * @return int|WP_Error New draft ID.
 */
function clone_post_unsaved_changes_copy_saved_post( $source_id, $title = '' ) {
	$source   = get_post( absint( $source_id ) );
	$eligible = clone_post_unsaved_changes_can_copy_saved_post( $source );
	if ( is_wp_error( $eligible ) ) {
		return $eligible;
	}

	$default_title = clone_post_unsaved_changes_build_copy_title( $source->post_title );
	if ( is_string( $title ) && '' !== trim( $title ) ) {
		// A title the caller chose is used as given.
		$title = trim( $title );
	} else {
		/**
		 * Filters the default title of a copy made from the post list, admin
		 * bar, Classic Editor Publish box or WP-CLI.
		 *
		 * Titles typed into the Save As dialog or passed by the caller, such as
		 * `--title` in WP-CLI, are not filtered.
		 *
		 * @param string  $title  Default title for the new draft.
		 * @param WP_Post $source Source post.
		 */
		$title = apply_filters( 'clone_post_unsaved_changes_copy_title', $default_title, $source );
		if ( ! is_string( $title ) || '' === trim( $title ) ) {
			$title = $default_title;
		}
	}

	$valid = array(
		'source_id'  => (int) $source->ID,
		'request_id' => wp_generate_uuid4(),
		'copy_title' => $title,
		'editor'     => 'product' === $source->post_type ? 'block' : 'saved',
		'edited'     => array(),
	);

	return clone_post_unsaved_changes_run_clone( $source, $valid, 'product' === $source->post_type ? 'woocommerce' : 'core' );
}

/**
 * Build the nonce-protected URL that copies a saved post.
 *
 * @param int  $post_id Source post ID.
 * @param bool $open    Open the new draft in its editor instead of returning to the list.
 * @return string Unescaped URL.
 */
function clone_post_unsaved_changes_copy_url( $post_id, $open = false ) {
	$args = array(
		'action' => 'clone_post_unsaved_changes_copy',
		'post'   => absint( $post_id ),
	);
	if ( $open ) {
		$args['open'] = 1;
	}

	return wp_nonce_url( add_query_arg( $args, admin_url( 'admin.php' ) ), 'clone_post_unsaved_changes_copy_' . absint( $post_id ) );
}

/**
 * Add a "Copy to new draft" link to the admin bar.
 *
 * Shown when viewing a single post on the front end. Clicking it copies the
 * saved post and opens the new draft in the editor.
 *
 * @param WP_Admin_Bar $admin_bar Admin bar instance.
 * @return void
 */
function clone_post_unsaved_changes_admin_bar_node( $admin_bar ) {
	$post = ! is_admin() && is_singular() ? get_queried_object() : null;
	if ( ! $post instanceof WP_Post || is_wp_error( clone_post_unsaved_changes_can_copy_saved_post( $post ) ) ) {
		return;
	}

	$admin_bar->add_node(
		array(
			'id'    => 'clone-post-unsaved-changes-copy',
			'title' => esc_html__( 'Copy to new draft', 'clone-post-unsaved-changes' ),
			'href'  => clone_post_unsaved_changes_copy_url( $post->ID, true ),
		)
	);
}

/**
 * Add a "Copy to new draft" link to the Publish box of the Classic Editor.
 *
 * The link copies the last saved version of the post and opens the new draft.
 *
 * @param WP_Post|null $post Post being edited.
 * @return void
 */
function clone_post_unsaved_changes_submitbox_link( $post = null ) {
	if ( ! $post instanceof WP_Post || is_wp_error( clone_post_unsaved_changes_can_copy_saved_post( $post ) ) ) {
		return;
	}

	printf(
		'<div class="misc-pub-section clone-post-unsaved-changes-copy"><a href="%1$s">%2$s</a><br /><span class="description">%3$s</span></div>',
		esc_url( clone_post_unsaved_changes_copy_url( $post->ID, true ) ),
		esc_html__( 'Copy to new draft', 'clone-post-unsaved-changes' ),
		esc_html__( 'Copies the last saved version. Unsaved changes are not included.', 'clone-post-unsaved-changes' )
	);
}

/**
 * Add the "Copy to new draft" and "Copy and edit" links to a post row.
 *
 * The first returns to the list with a notice; the second opens the new draft.
 *
 * @param array<string, string> $actions Row action links.
 * @param WP_Post               $post    Row post.
 * @return array<string, string>
 */
function clone_post_unsaved_changes_row_actions( $actions, $post ) {
	if ( ! is_array( $actions ) || is_wp_error( clone_post_unsaved_changes_can_copy_saved_post( $post ) ) ) {
		return $actions;
	}

	$url = clone_post_unsaved_changes_copy_url( $post->ID );

	$actions['clone_post_unsaved_changes_copy'] = sprintf(
		'<a href="%1$s" aria-label="%2$s">%3$s</a>',
		esc_url( $url ),
		/* translators: %s: post title. */
		esc_attr( sprintf( __( 'Copy &#8220;%s&#8221; to a new draft', 'clone-post-unsaved-changes' ), _draft_or_post_title( $post ) ) ),
		esc_html__( 'Copy to new draft', 'clone-post-unsaved-changes' )
	);

	$actions['clone_post_unsaved_changes_copy_edit'] = sprintf(
		'<a href="%1$s" aria-label="%2$s">%3$s</a>',
		esc_url( clone_post_unsaved_changes_copy_url( $post->ID, true ) ),
		/* translators: %s: post title. */
		esc_attr( sprintf( __( 'Copy &#8220;%s&#8221; to a new draft and edit it', 'clone-post-unsaved-changes' ), _draft_or_post_title( $post ) ) ),
		esc_html__( 'Copy and edit', 'clone-post-unsaved-changes' )
	);

	return $actions;
}

/**
 * Return the list screen URL to send the user back to after a copy.
 *
 * @param string $post_type Post type of the copied post.
 * @return string
 */
function clone_post_unsaved_changes_list_sendback( $post_type ) {
	$fallback = add_query_arg( 'post_type', $post_type, admin_url( 'edit.php' ) );
	$sendback = wp_get_referer();
	if ( ! $sendback || 'edit.php' !== basename( (string) wp_parse_url( $sendback, PHP_URL_PATH ) ) ) {
		$sendback = $fallback;
	}

	return remove_query_arg( array( 'trashed', 'untrashed', 'deleted', 'locked', 'ids' ), $sendback );
}

/**
 * Handle the single-row "Copy to new draft" link.
 *
 * @return void
 */
function clone_post_unsaved_changes_handle_row_copy() {
	$source_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	check_admin_referer( 'clone_post_unsaved_changes_copy_' . $source_id );

	$source = get_post( $source_id );
	$result = clone_post_unsaved_changes_copy_saved_post( $source_id );

	// Both redirects stay inside wp-admin, which can be on another host than the site.
	add_filter( 'allowed_redirect_hosts', 'clone_post_unsaved_changes_allow_admin_host' );

	// The admin bar link opens the new draft; the list link returns to the list.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified above.
	$edit_url = ! is_wp_error( $result ) && ! empty( $_GET['open'] ) ? get_edit_post_link( (int) $result, 'raw' ) : '';
	if ( $edit_url ) {
		wp_safe_redirect( $edit_url );
		exit;
	}

	clone_post_unsaved_changes_store_list_notice(
		is_wp_error( $result ) ? array() : array( (int) $result ),
		is_wp_error( $result ) ? array( $result->get_error_message() ) : array()
	);

	wp_safe_redirect( clone_post_unsaved_changes_list_sendback( $source ? $source->post_type : 'post' ) );
	exit;
}

/**
 * Let the copy redirects reach wp-admin when it is served from its own host.
 *
 * @param string[] $hosts Hosts `wp_safe_redirect()` accepts.
 * @return string[]
 */
function clone_post_unsaved_changes_allow_admin_host( $hosts ) {
	$admin_host = wp_parse_url( admin_url(), PHP_URL_HOST );
	if ( is_array( $hosts ) && is_string( $admin_host ) && '' !== $admin_host && ! in_array( $admin_host, $hosts, true ) ) {
		$hosts[] = $admin_host;
	}

	return $hosts;
}

/**
 * Tell whether posts of a type can be copied at all, before looking at one post.
 *
 * Mirrors the post-type rules of `clone_post_unsaved_changes_validate_source()`
 * so the bulk action is not offered where every copy would be refused.
 *
 * @param WP_Post_Type|null $type Post type object.
 * @return bool
 */
function clone_post_unsaved_changes_post_type_can_be_copied( $type ) {
	if ( ! $type || in_array( $type->name, array( 'attachment', 'product_variation', 'elementor_library' ), true ) ) {
		return false;
	}
	// Non-public types qualify only when a site lists them through the filter.
	if ( ! $type->public && ! has_filter( 'clone_post_unsaved_changes_supported_post_types' ) ) {
		return false;
	}
	if ( 'product' === $type->name && ! clone_post_unsaved_changes_woocommerce_is_available() ) {
		return false;
	}
	// Saved copies need neither REST nor the block editor; products keep both rules.
	if ( 'product' !== $type->name ) {
		return true;
	}

	return $type->show_in_rest && ( ! function_exists( 'use_block_editor_for_post_type' ) || use_block_editor_for_post_type( $type->name ) );
}

/**
 * Register the bulk action on list screens of supported post types.
 *
 * @param WP_Screen $screen Current admin screen.
 * @return void
 */
function clone_post_unsaved_changes_register_bulk_action( $screen ) {
	if ( ! $screen instanceof WP_Screen || 'edit' !== $screen->base || '' === (string) $screen->post_type ) {
		return;
	}
	$type = get_post_type_object( $screen->post_type );
	$cap  = $type && ! empty( $type->cap->create_posts )
		? $type->cap->create_posts
		: ( $type ? $type->cap->edit_posts : '' );
	if ( ! $type || '' === $cap || ! current_user_can( $cap ) || ! clone_post_unsaved_changes_post_type_can_be_copied( $type ) ) {
		return;
	}

	add_filter( 'bulk_actions-' . $screen->id, 'clone_post_unsaved_changes_bulk_actions' );
	add_filter( 'handle_bulk_actions-' . $screen->id, 'clone_post_unsaved_changes_handle_bulk_copy', 10, 3 );
}

/**
 * Add "Copy to new drafts" to the bulk actions menu.
 *
 * @param array<string, mixed> $actions Bulk actions.
 * @return array<string, mixed>
 */
function clone_post_unsaved_changes_bulk_actions( $actions ) {
	// The Trash view lists posts that cannot be copied.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view check.
	if ( is_array( $actions ) && ( ! isset( $_GET['post_status'] ) || 'trash' !== $_GET['post_status'] ) ) {
		// Not the row action's name: admin.php fires `admin_action_{action}` on
		// list screens too, which would run the single-copy handler here.
		$actions['clone_post_unsaved_changes_bulk_copy'] = __( 'Copy to new drafts', 'clone-post-unsaved-changes' );
	}

	return $actions;
}

/**
 * Copy every selected post. WordPress verifies the bulk nonce before this runs.
 *
 * @param string $sendback Redirect URL.
 * @param string $action   Selected bulk action.
 * @param int[]  $post_ids Selected post IDs.
 * @return string
 */
function clone_post_unsaved_changes_handle_bulk_copy( $sendback, $action, $post_ids ) {
	if ( 'clone_post_unsaved_changes_bulk_copy' !== $action ) {
		return $sendback;
	}

	$created  = array();
	$errors   = array();
	$post_ids = array_values( array_unique( array_map( 'absint', (array) $post_ids ) ) );

	/**
	 * Filters how many posts one bulk copy may create.
	 *
	 * Each copy runs in the same request, so a very large selection can time
	 * out. Posts over the limit are left alone and reported in the notice.
	 *
	 * A value that is not a whole number of 1 or more is ignored and the
	 * default applies.
	 *
	 * @param int $limit Maximum posts copied per bulk action. Default 50.
	 */
	$limit   = apply_filters( 'clone_post_unsaved_changes_bulk_copy_limit', 50 );
	$limit   = is_numeric( $limit ) && (int) $limit >= 1 ? (int) $limit : 50;
	$skipped = max( 0, count( $post_ids ) - $limit );
	foreach ( array_slice( $post_ids, 0, $limit ) as $post_id ) {
		$result = clone_post_unsaved_changes_copy_saved_post( $post_id );
		if ( is_wp_error( $result ) ) {
			$errors[] = $result->get_error_message();
		} else {
			$created[] = (int) $result;
		}
	}
	clone_post_unsaved_changes_store_list_notice( $created, $errors, $skipped, $limit );

	return $sendback;
}

/**
 * Keep the outcome of a list copy for the next page load of the same user.
 *
 * @param int[]    $created New draft IDs.
 * @param string[] $errors  Error messages for posts that were not copied.
 * @param int      $skipped Posts left out because the bulk limit was reached.
 * @param int      $limit   Bulk limit that applied.
 * @return void
 */
function clone_post_unsaved_changes_store_list_notice( $created, $errors, $skipped = 0, $limit = 0 ) {
	set_transient(
		'clone_post_unsaved_changes_notice_' . get_current_user_id(),
		array(
			'created' => array_values( array_map( 'absint', $created ) ),
			'errors'  => array_values( array_unique( array_map( 'strval', $errors ) ) ),
			'failed'  => count( $errors ),
			'skipped' => absint( $skipped ),
			'limit'   => absint( $limit ),
		),
		MINUTE_IN_SECONDS
	);
}

/**
 * Show the outcome of the last list copy once.
 *
 * @return void
 */
function clone_post_unsaved_changes_render_list_notice() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'edit' !== $screen->base ) {
		return;
	}
	$key    = 'clone_post_unsaved_changes_notice_' . get_current_user_id();
	$notice = get_transient( $key );
	if ( ! is_array( $notice ) ) {
		return;
	}
	delete_transient( $key );

	$created = isset( $notice['created'] ) && is_array( $notice['created'] ) ? array_filter( array_map( 'get_post', $notice['created'] ) ) : array();
	$errors  = isset( $notice['errors'] ) && is_array( $notice['errors'] ) ? $notice['errors'] : array();
	$failed  = isset( $notice['failed'] ) ? absint( $notice['failed'] ) : count( $errors );

	if ( 1 === count( $created ) ) {
		$draft = reset( $created );
		printf(
			'<div class="notice notice-success is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			/* translators: %s: title of the new draft. */
			esc_html( sprintf( __( 'Draft created: %s.', 'clone-post-unsaved-changes' ), _draft_or_post_title( $draft ) ) ),
			esc_url( (string) get_edit_post_link( $draft->ID, 'raw' ) ),
			esc_html__( 'Edit draft', 'clone-post-unsaved-changes' )
		);
	} elseif ( count( $created ) > 1 ) {
		// Link the first few drafts so they can be opened from the notice.
		$links = array();
		foreach ( array_slice( $created, 0, 5 ) as $draft ) {
			$links[] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( (string) get_edit_post_link( $draft->ID, 'raw' ) ),
				esc_html( _draft_or_post_title( $draft ) )
			);
		}
		$more = count( $created ) - count( $links );
		printf(
			'<div class="notice notice-success is-dismissible"><p>%1$s %2$s%3$s</p></div>',
			/* translators: %d: number of drafts created. */
			esc_html( sprintf( _n( '%d draft created.', '%d drafts created.', count( $created ), 'clone-post-unsaved-changes' ), count( $created ) ) ),
			wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => array() ) ) ),
			/* translators: %d: number of further drafts not listed. */
			$more > 0 ? ' ' . esc_html( sprintf( _n( 'and %d more.', 'and %d more.', $more, 'clone-post-unsaved-changes' ), $more ) ) : ''
		);
	}

	$skipped = isset( $notice['skipped'] ) ? absint( $notice['skipped'] ) : 0;
	if ( $skipped > 0 ) {
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of posts not copied, 2: maximum posts per bulk copy. */
					_n( '%1$d post was not copied: the limit for one bulk action is %2$d. Select it again to copy it.', '%1$d posts were not copied: the limit for one bulk action is %2$d. Select them again to copy them.', $skipped, 'clone-post-unsaved-changes' ),
					$skipped,
					isset( $notice['limit'] ) ? absint( $notice['limit'] ) : 0
				)
			)
		);
	}

	if ( $failed > 0 ) {
		printf(
			'<div class="notice notice-error is-dismissible"><p>%1$s %2$s</p></div>',
			/* translators: %d: number of posts that were not copied. */
			esc_html( sprintf( _n( '%d post could not be copied.', '%d posts could not be copied.', $failed, 'clone-post-unsaved-changes' ), $failed ) ),
			esc_html( implode( ' ', $errors ) )
		);
	}
}
