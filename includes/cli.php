<?php
/**
 * WP-CLI command: copy saved posts into new drafts.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	WP_CLI::add_command( 'clone-post-unsaved-changes copy', 'clone_post_unsaved_changes_cli_copy' );
}

/**
 * Copy one or more saved posts into new drafts.
 *
 * Each copy follows the same rules as the "Copy to new draft" link on the
 * post list: the draft is owned by the user given with --user, and that user
 * must be allowed to edit the source and create posts of its type.
 *
 * ## OPTIONS
 *
 * <id>...
 * : One or more IDs of posts to copy.
 *
 * [--title=<title>]
 * : Title for the new draft. Only with a single ID. Default: the source title
 * with a "(Copy)" suffix.
 *
 * [--porcelain]
 * : Print only the new draft IDs, one per line.
 *
 * ## EXAMPLES
 *
 *     # Copy post 42 as the user "editor".
 *     $ wp clone-post-unsaved-changes copy 42 --user=editor
 *     Success: Copied post 42 to draft 108.
 *
 *     # Copy post 42 with a title of your own.
 *     $ wp clone-post-unsaved-changes copy 42 --user=1 --title="Spring campaign"
 *     Success: Copied post 42 to draft 110.
 *
 *     # Copy several posts and keep only the new IDs.
 *     $ wp clone-post-unsaved-changes copy 42 43 --user=1 --porcelain
 *     108
 *     109
 *
 * @param string[]             $args       Positional arguments.
 * @param array<string, mixed> $assoc_args Named arguments.
 * @return void
 */
function clone_post_unsaved_changes_cli_copy( $args, $assoc_args ) {
	if ( ! get_current_user_id() ) {
		WP_CLI::error( 'Pass --user=<id|login|email>: the new drafts are created as that user.' );
	}
	foreach ( $args as $arg ) {
		// "42abc" would otherwise be read as post 42.
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', (string) $arg ) ) {
			WP_CLI::error( sprintf( '"%s" is not a post ID. Nothing was copied.', $arg ) );
		}
	}

	// A bare --title arrives as true, which would become the title "1".
	if ( isset( $assoc_args['title'] ) && ( ! is_string( $assoc_args['title'] ) || '' === trim( $assoc_args['title'] ) ) ) {
		WP_CLI::error( '--title needs a value, for example --title="Spring campaign".' );
	}
	$title = isset( $assoc_args['title'] ) ? $assoc_args['title'] : '';
	if ( '' !== $title && count( array_unique( array_map( 'absint', $args ) ) ) > 1 ) {
		WP_CLI::error( '--title works with a single ID: several copies would get the same title.' );
	}

	$porcelain = ! empty( $assoc_args['porcelain'] );
	$outcome   = clone_post_unsaved_changes_copy_saved_posts( $args, $title );

	foreach ( $outcome['created'] as $source_id => $target_id ) {
		if ( $porcelain ) {
			WP_CLI::line( (string) $target_id );
		} else {
			WP_CLI::success( sprintf( 'Copied post %1$d to draft %2$d.', $source_id, $target_id ) );
		}
	}
	foreach ( $outcome['errors'] as $source_id => $message ) {
		WP_CLI::warning( sprintf( 'Post %1$d was not copied: %2$s', $source_id, $message ) );
	}

	if ( $outcome['errors'] ) {
		WP_CLI::halt( 1 );
	}
}

/**
 * Copy several saved posts and report the outcome per source ID.
 *
 * @param array<int, int|string> $source_ids Source post IDs; duplicates are copied once.
 * @param string                 $title      Optional title for the copies.
 * @return array{created: array<int, int>, errors: array<int, string>} Both keyed by source ID.
 */
function clone_post_unsaved_changes_copy_saved_posts( $source_ids, $title = '' ) {
	$outcome = array(
		'created' => array(),
		'errors'  => array(),
	);

	foreach ( array_unique( array_map( 'absint', (array) $source_ids ) ) as $source_id ) {
		$result = clone_post_unsaved_changes_copy_saved_post( $source_id, $title );
		if ( is_wp_error( $result ) ) {
			$outcome['errors'][ $source_id ] = $result->get_error_message();
		} else {
			$outcome['created'][ $source_id ] = (int) $result;
		}
	}

	return $outcome;
}
