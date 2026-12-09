<?php
/**
 * Custom-table cloning adapters and declarative registry.
 *
 * WordPress has no central registry for arbitrary plugin-owned tables, so
 * unknown tables are never guessed blindly. Instead, this module supports:
 *  1. Official-API adapters when Meta Box Custom Tables or ACF Custom Database
 *     Tables are active.
 *  2. A declarative `clone_post_unsaved_changes_custom_tables` filter for
 *     bespoke `$wpdb` tables, with strict identifier validation and rollback.
 *  3. A `clone_post_unsaved_changes_clone_custom_data` filter so third-party
 *     integrations can run custom cloning logic inside the draft rollback
 *     boundary.
 *
 * @package ClonePostUnsavedChanges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clone supported custom-table data for a newly created draft.
 *
 * If any adapter or hook returns a WP_Error, any rows already copied by this
 * module are deleted before the error is returned to the caller (which deletes
 * the draft post).
 *
 * @param int                  $target_id New draft post ID.
 * @param WP_Post              $source    Source post object.
 * @param array<string, mixed> $valid     Validated REST request data.
 * @param string               $adapter   Active adapter ('core', 'woocommerce', 'elementor').
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_clone_custom_data( $target_id, $source, $valid, $adapter ) {
	$rollback = array();

	$mb_result = clone_post_unsaved_changes_clone_metabox_custom_tables( $target_id, $source, $rollback );
	if ( is_wp_error( $mb_result ) ) {
		clone_post_unsaved_changes_rollback_custom_data( $rollback );
		return $mb_result;
	}

	$acf_result = clone_post_unsaved_changes_clone_acf_custom_tables( $target_id, $source, $rollback );
	if ( is_wp_error( $acf_result ) ) {
		clone_post_unsaved_changes_rollback_custom_data( $rollback );
		return $acf_result;
	}

	$tec_result = clone_post_unsaved_changes_clone_tec_custom_tables( $target_id, $source, $rollback );
	if ( is_wp_error( $tec_result ) ) {
		clone_post_unsaved_changes_rollback_custom_data( $rollback );
		return $tec_result;
	}

	$table_result = clone_post_unsaved_changes_clone_registered_custom_tables( $target_id, $source, $rollback );
	if ( is_wp_error( $table_result ) ) {
		clone_post_unsaved_changes_rollback_custom_data( $rollback );
		return $table_result;
	}

	/**
	 * Run custom cloning logic inside the draft rollback boundary.
	 *
	 * Return a WP_Error to fail closed: copied custom-table rows and the new
	 * draft post will both be deleted.
	 *
	 * @param true|WP_Error        $result    Current clone status.
	 * @param int                  $target_id New draft post ID.
	 * @param WP_Post              $source    Source post object.
	 * @param array<string, mixed> $valid     Validated request data.
	 * @param string               $adapter   Active adapter name.
	 */
	$custom = apply_filters( 'clone_post_unsaved_changes_clone_custom_data', true, $target_id, $source, $valid, $adapter );
	if ( is_wp_error( $custom ) ) {
		clone_post_unsaved_changes_rollback_custom_data( $rollback );
		return $custom;
	}

	return true;
}

/**
 * Roll back any custom-table rows written during a failed clone attempt.
 *
 * @param array<int, callable> $rollback List of cleanup callbacks.
 * @return void
 */
function clone_post_unsaved_changes_rollback_custom_data( $rollback ) {
	foreach ( array_reverse( $rollback ) as $cleanup ) {
		if ( is_callable( $cleanup ) ) {
			try {
				$cleanup();
			} catch ( Throwable $exception ) {
				// Keep rolling back remaining entries even if one cleanup fails.
				unset( $exception );
			}
		}
	}
}

/**
 * Copy Meta Box custom-table rows through MB_Custom_Table_API when available.
 *
 * @param int                  $target_id New draft post ID.
 * @param WP_Post              $source    Source post object.
 * @param array<int, callable> $rollback  Rollback callbacks by reference.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_clone_metabox_custom_tables( $target_id, $source, &$rollback ) {
	if ( ! class_exists( 'MB_Custom_Table_API' ) || ! function_exists( 'rwmb_get_registry' ) ) {
		return true;
	}

	/**
	 * Toggle automatic Meta Box custom-table cloning.
	 *
	 * @param bool    $enabled Whether to copy Meta Box custom-table rows.
	 * @param WP_Post $source  Source post object.
	 */
	if ( ! apply_filters( 'clone_post_unsaved_changes_enable_metabox_custom_tables', true, $source ) ) {
		return true;
	}

	$registry = rwmb_get_registry( 'meta_box' );
	if ( ! is_object( $registry ) || ! method_exists( $registry, 'get_by' ) ) {
		return true;
	}

	$meta_boxes = $registry->get_by( array( 'object_type' => 'post' ) );
	if ( ! is_array( $meta_boxes ) ) {
		return true;
	}

	$tables = array();
	foreach ( $meta_boxes as $meta_box ) {
		if ( ! is_object( $meta_box ) ) {
			continue;
		}
		$box          = isset( $meta_box->meta_box ) && is_array( $meta_box->meta_box ) ? $meta_box->meta_box : array();
		$storage_type = isset( $box['storage_type'] ) ? $box['storage_type'] : ( $meta_box->storage_type ?? '' );
		$table        = isset( $box['table'] ) ? $box['table'] : ( $meta_box->table ?? '' );
		$post_types   = isset( $box['post_types'] ) ? $box['post_types'] : ( $meta_box->post_types ?? array() );

		if ( 'custom_table' !== $storage_type || ! is_string( $table ) || '' === $table || ! is_array( $post_types ) ) {
			continue;
		}
		if ( ! in_array( $source->post_type, $post_types, true ) ) {
			continue;
		}
		$tables[ $table ] = $table;
	}

	foreach ( $tables as $table ) {
		if ( ! method_exists( 'MB_Custom_Table_API', 'get' ) ) {
			continue;
		}

		$row = \MB_Custom_Table_API::get( $source->ID, $table );
		if ( ! is_array( $row ) || empty( $row ) ) {
			continue;
		}

		unset( $row['ID'] );
		if ( empty( $row ) ) {
			continue;
		}

		$saved = false;
		if ( method_exists( 'MB_Custom_Table_API', 'exists' ) && \MB_Custom_Table_API::exists( $target_id, $table ) && method_exists( 'MB_Custom_Table_API', 'update' ) ) {
			$saved = \MB_Custom_Table_API::update( $target_id, $table, $row );
		} elseif ( method_exists( 'MB_Custom_Table_API', 'add' ) ) {
			$saved = \MB_Custom_Table_API::add( $target_id, $table, $row );
		}

		if ( false === $saved ) {
			return new WP_Error(
				'clone_post_unsaved_changes_custom_table_failed',
				__( 'A Meta Box custom-table row could not be copied.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}

		$rollback[] = static function () use ( $target_id, $table ) {
			if ( method_exists( 'MB_Custom_Table_API', 'delete' ) ) {
				\MB_Custom_Table_API::delete( $target_id, $table );
			}
		};
	}

	return true;
}

/**
 * Copy ACF custom-table fields through ACF's field API when an ACF custom
 * database table driver is active.
 *
 * Standard ACF fields stored in wp_postmeta are already copied by the saved
 * post-meta routine, so this adapter runs only when an ACF custom-table driver
 * is detected.
 *
 * @param int                  $target_id New draft post ID.
 * @param WP_Post              $source    Source post object.
 * @param array<int, callable> $rollback  Rollback callbacks by reference.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_clone_acf_custom_tables( $target_id, $source, &$rollback ) {
	global $wpdb;

	$has_custom_table_driver = defined( 'ACF_CUSTOM_DATABASE_TABLES_VERSION' )
		|| class_exists( 'ACFCustomDatabaseTables\\Module' )
		|| class_exists( 'ACF_Custom_Database_Tables' );

	if ( ! $has_custom_table_driver ) {
		return true;
	}

	if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) || ! function_exists( 'get_field' ) || ! function_exists( 'update_field' ) ) {
		return true;
	}

	/**
	 * Toggle automatic ACF custom-table cloning.
	 *
	 * @param bool    $enabled Whether to copy ACF custom-table fields.
	 * @param WP_Post $source  Source post object.
	 */
	if ( ! apply_filters( 'clone_post_unsaved_changes_enable_acf_custom_tables', true, $source ) ) {
		return true;
	}

	$groups = acf_get_field_groups( array( 'post_id' => $source->ID ) );
	if ( ! is_array( $groups ) || empty( $groups ) ) {
		return true;
	}

	$layout_types = array( 'tab', 'accordion', 'message', 'separator' );

	foreach ( $groups as $group ) {
		if ( ! is_array( $group ) || empty( $group['key'] ) ) {
			continue;
		}
		$has_group_table = ! empty( $group['acfcdt_table_name'] )
			|| ! empty( $group['custom_table'] )
			|| ( isset( $group['acf_ct_enable'] ) && $group['acf_ct_enable'] );
		/**
		 * Filter whether an ACF field group writes to custom database tables.
		 *
		 * Defaults to true when an ACF custom-table driver is active unless the
		 * group explicitly disables custom tables, or false can be returned to
		 * skip standard wp_postmeta-only groups.
		 *
		 * @param bool                 $uses_custom_table Whether to copy this group via ACF APIs.
		 * @param array<string, mixed> $group             ACF field group config.
		 * @param WP_Post              $source            Source post object.
		 */
		$uses_custom_table = apply_filters( 'clone_post_unsaved_changes_acf_group_uses_custom_table', $has_group_table || ! array_key_exists( 'acf_ct_enable', $group ), $group, $source );
		if ( ! $uses_custom_table ) {
			continue;
		}

		$fields = acf_get_fields( $group['key'] );
		if ( ! is_array( $fields ) ) {
			continue;
		}
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$field_type = isset( $field['type'] ) ? (string) $field['type'] : '';
			if ( in_array( $field_type, $layout_types, true ) ) {
				continue;
			}
			$field_key = $field['key'];
			// Pass $format_value = false so raw stored values (IDs, arrays) are
			// transferred intact through ACF's custom-table storage layer.
			$value = get_field( $field_key, $source->ID, false );
			if ( null === $value ) {
				continue;
			}

			$prev_error = isset( $wpdb->last_error ) ? $wpdb->last_error : '';
			$updated    = update_field( $field_key, $value, $target_id );
			if ( false === $updated && isset( $wpdb->last_error ) && '' !== $wpdb->last_error && $wpdb->last_error !== $prev_error ) {
				return new WP_Error(
					'clone_post_unsaved_changes_custom_table_failed',
					__( 'An ACF custom-table field could not be copied.', 'clone-post-unsaved-changes' ),
					array( 'status' => 500 )
				);
			}

			$rollback[] = static function () use ( $field_key, $target_id ) {
				if ( function_exists( 'delete_field' ) ) {
					delete_field( $field_key, $target_id );
				}
			};
		}
	}

	return true;
}

/**
 * Sync The Events Calendar v6+ custom tables (`wp_tec_events`, `wp_tec_occurrences`)
 * after post meta has been copied for `tribe_events` drafts.
 *
 * @param int                  $target_id New draft post ID.
 * @param WP_Post              $source    Source post object.
 * @param array<int, callable> $rollback  Rollback callbacks by reference.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_clone_tec_custom_tables( $target_id, $source, &$rollback ) {
	if ( 'tribe_events' !== $source->post_type || ! function_exists( 'tribe' ) ) {
		return true;
	}

	$events_class = 'TEC\\Events\\Custom_Tables\\V1\\Updates\\Events';
	if ( ! class_exists( $events_class ) ) {
		return true;
	}

	/**
	 * Toggle automatic The Events Calendar custom-table synchronization.
	 *
	 * @param bool    $enabled Whether to sync TEC v6+ custom tables.
	 * @param WP_Post $source  Source post object.
	 */
	if ( ! apply_filters( 'clone_post_unsaved_changes_enable_tec_custom_tables', true, $source ) ) {
		return true;
	}

	$updater = tribe( $events_class );
	if ( ! is_object( $updater ) || ! method_exists( $updater, 'update' ) ) {
		return true;
	}

	$updated = $updater->update( $target_id );
	if ( false === $updated || is_wp_error( $updated ) ) {
		return is_wp_error( $updated )
			? $updated
			: new WP_Error(
				'clone_post_unsaved_changes_custom_table_failed',
				__( 'The Events Calendar custom-table data could not be copied.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
	}

	$rollback[] = static function () use ( $target_id, $updater ) {
		if ( method_exists( $updater, 'delete' ) ) {
			$updater->delete( $target_id );
		}
	};

	return true;
}

/**
 * Validate a SQL identifier (table or column name) for declarative table specs.
 *
 * @param mixed $identifier Candidate identifier.
 * @return string Empty string when invalid.
 */
function clone_post_unsaved_changes_valid_sql_identifier( $identifier ) {
	if ( ! is_string( $identifier ) || '' === $identifier || ! preg_match( '/^[A-Za-z0-9_]+$/', $identifier ) ) {
		return '';
	}
	return $identifier;
}

/**
 * Copy rows from developer-registered custom database tables.
 *
 * Example filter registration:
 *
 *   add_filter( 'clone_post_unsaved_changes_custom_tables', function( $tables, $source ) {
 *       if ( 'my_cpt' === $source->post_type ) {
 *           $tables[] = array(
 *               'table'           => 'my_custom_fields',
 *               'post_id_column'  => 'post_id',
 *               'primary_key'     => 'id',
 *               'exclude_columns' => array( 'created_at' ),
 *           );
 *       }
 *       return $tables;
 *   }, 10, 2 );
 *
 * @param int                  $target_id New draft post ID.
 * @param WP_Post              $source    Source post object.
 * @param array<int, callable> $rollback  Rollback callbacks by reference.
 * @return true|WP_Error
 */
function clone_post_unsaved_changes_clone_registered_custom_tables( $target_id, $source, &$rollback ) {
	global $wpdb;

	/**
	 * Register bespoke custom database tables to copy when cloning a post.
	 *
	 * Each entry is an associative array:
	 * - `table` (string, required): Table name (unprefixed unless `prefixed` is true).
	 * - `prefixed` (bool, optional): Set true if `table` already includes `$wpdb->prefix`.
	 * - `post_id_column` (string, optional): Foreign key column referencing `wp_posts.ID` (default `'post_id'`).
	 * - `primary_key` (string|null, optional): Auto-increment PK column to omit on insert (default `'id'`).
	 * - `exclude_columns` (string[], optional): Columns to omit when inserting the cloned row.
	 * - `row_callback` (callable, optional): `fn( array $row, int $target_id, WP_Post $source ): array|null|WP_Error`.
	 *
	 * @param array<int, array<string, mixed>> $tables Custom table definitions.
	 * @param WP_Post                          $source Source post object.
	 */
	$specs = apply_filters( 'clone_post_unsaved_changes_custom_tables', array(), $source );
	if ( ! is_array( $specs ) || empty( $specs ) ) {
		return true;
	}

	foreach ( $specs as $spec ) {
		if ( ! is_array( $spec ) || empty( $spec['table'] ) ) {
			return new WP_Error(
				'clone_post_unsaved_changes_invalid_custom_table',
				__( 'A registered custom table definition is invalid.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}

		$raw_table = clone_post_unsaved_changes_valid_sql_identifier( $spec['table'] );
		if ( '' === $raw_table ) {
			return new WP_Error(
				'clone_post_unsaved_changes_invalid_custom_table',
				__( 'A registered custom table name is invalid.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}

		$prefixed   = ! empty( $spec['prefixed'] );
		$table_name = $prefixed ? $raw_table : $wpdb->prefix . $raw_table;
		if ( '' === clone_post_unsaved_changes_valid_sql_identifier( $table_name ) ) {
			return new WP_Error(
				'clone_post_unsaved_changes_invalid_custom_table',
				__( 'A registered custom table name is invalid.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}

		$post_id_col = isset( $spec['post_id_column'] ) ? clone_post_unsaved_changes_valid_sql_identifier( $spec['post_id_column'] ) : 'post_id';
		if ( '' === $post_id_col ) {
			return new WP_Error(
				'clone_post_unsaved_changes_invalid_custom_table',
				__( 'A registered custom table post_id_column is invalid.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}

		$primary_key = null;
		if ( array_key_exists( 'primary_key', $spec ) ) {
			if ( null !== $spec['primary_key'] && '' !== $spec['primary_key'] ) {
				$primary_key = clone_post_unsaved_changes_valid_sql_identifier( $spec['primary_key'] );
				if ( '' === $primary_key ) {
					return new WP_Error(
						'clone_post_unsaved_changes_invalid_custom_table',
						__( 'A registered custom table primary_key is invalid.', 'clone-post-unsaved-changes' ),
						array( 'status' => 500 )
					);
				}
			}
		} else {
			$primary_key = 'id';
		}

		$exclude_cols = isset( $spec['exclude_columns'] ) && is_array( $spec['exclude_columns'] ) ? $spec['exclude_columns'] : array();
		$row_callback = isset( $spec['row_callback'] ) && is_callable( $spec['row_callback'] ) ? $spec['row_callback'] : null;

		// Fail closed if a registered table does not exist instead of letting
		// wpdb log a raw SQL error and silently skip copying.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking existence of a developer-registered custom table.
		$existing_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );
		if ( ! is_string( $existing_table ) || 0 !== strcasecmp( $existing_table, $table_name ) ) {
			return new WP_Error(
				'clone_post_unsaved_changes_invalid_custom_table',
				__( 'A registered custom table does not exist.', 'clone-post-unsaved-changes' ),
				array( 'status' => 500 )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table and column identifiers are regex-validated above and identifier-quoted with %i.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %d', $table_name, $post_id_col, $source->ID ), ARRAY_A );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			continue;
		}

		$inserted_for_table = false;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( null !== $primary_key && $primary_key !== $post_id_col ) {
				unset( $row[ $primary_key ] );
			}
			foreach ( $exclude_cols as $col ) {
				if ( is_string( $col ) ) {
					unset( $row[ $col ] );
				}
			}
			$row[ $post_id_col ] = $target_id;

			if ( $row_callback ) {
				$row = call_user_func( $row_callback, $row, $target_id, $source );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				if ( ! is_array( $row ) ) {
					continue;
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Developer-registered custom table insert.
			$inserted = $wpdb->insert( $table_name, $row );
			if ( false === $inserted ) {
				return new WP_Error(
					'clone_post_unsaved_changes_custom_table_failed',
					__( 'A custom-table row could not be copied.', 'clone-post-unsaved-changes' ),
					array( 'status' => 500 )
				);
			}
			if ( ! $inserted_for_table ) {
				$rollback[]         = static function () use ( $wpdb, $table_name, $post_id_col, $target_id ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rollback for custom-table rows created in this request.
					$wpdb->delete( $table_name, array( $post_id_col => $target_id ), array( '%d' ) );
				};
				$inserted_for_table = true;
			}
		}
	}

	return true;
}
