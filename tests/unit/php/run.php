<?php
/**
 * Standalone PHP CLI unit tests for clone-post-unsaved-changes.
 *
 * Compatible with PHP 7.4 through PHP 8.5 without requiring a live database or
 * WordPress installation.
 *
 * @package ClonePostUnsavedChanges
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );

$clone_unit_errors = array();
set_error_handler(
	static function ( $severity, $message, $file, $line ) use ( &$clone_unit_errors ) {
		if ( 0 === ( error_reporting() & $severity ) ) {
			return false;
		}
		$clone_unit_errors[] = sprintf( '%s in %s:%d', $message, $file, $line );
		return true;
	}
);

$clone_unit_state = array(
	'filters'         => array(),
	'registered_meta' => array(),
	'caps'            => array(),
	'posts'           => array(),
	'post_meta'       => array(),
	'sticky_posts'    => array(),
	'deleted_posts'   => array(),
	'unstick_calls'   => array(),
	'deleted_fields'  => array(),
	'tec_deleted'     => array(),
	'mb_deleted'      => array(),
);

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID = 0;
		public $post_type = 'post';
		public $post_status = 'publish';
		public $post_title = '';
		public $post_content = '';
		public $post_content_filtered = '';
		public $post_excerpt = '';
		public $comment_status = 'open';
		public $ping_status = 'open';
		public $post_parent = 0;
		public $menu_order = 0;
		public $post_author = 1;

		public function __construct( $fields = array() ) {
			foreach ( $fields as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_Post_Type' ) ) {
	class WP_Post_Type {
		public $name = 'post';
		public $public = true;
		public $show_in_rest = true;
		public $cap;

		public function __construct( $fields = array() ) {
			$this->cap = (object) array( 'create_posts' => 'edit_posts' );
			foreach ( $fields as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $json_params = array();
		private $params = array();

		public function __construct( $method = 'POST', $route = '' ) {
			unset( $method, $route );
		}

		public function get_json_params() {
			return $this->json_params;
		}

		public function get_params() {
			return $this->params;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const CREATABLE = 'POST';
	}
}

class CloneUnit_Wpdb {
	public $prefix = 'wp_';
	public $postmeta = 'wp_postmeta';
	public $posts = 'wp_posts';
	public $last_error = '';

	/** @var array<string, bool> */
	public $existing_tables = array();
	/** @var array<string, array<int, array<string, mixed>>> */
	public $table_rows = array();
	/** @var callable|null */
	public $insert_callback = null;
	/** @var array<int, array<string, mixed>> */
	public $delete_calls = array();

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		return array(
			'query' => $query,
			'args'  => $args,
		);
	}

	public function get_var( $query ) {
		if ( is_array( $query ) && isset( $query['query'] ) && 0 === strpos( $query['query'], 'SHOW TABLES LIKE' ) ) {
			$needle = str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), (string) $query['args'][0] );
			foreach ( array_keys( $this->existing_tables ) as $table ) {
				if ( 0 === strcasecmp( $table, $needle ) ) {
					return $table;
				}
			}
			return null;
		}
		return null;
	}

	public function get_results( $query, $output = ARRAY_A ) {
		unset( $output );
		if ( is_array( $query ) && isset( $query['query'] ) && 'SELECT * FROM %i WHERE %i = %d' === $query['query'] ) {
			$table     = (string) $query['args'][0];
			$col       = (string) $query['args'][1];
			$source_id = (int) $query['args'][2];
			$rows      = isset( $this->table_rows[ $table ] ) ? $this->table_rows[ $table ] : array();
			$matched   = array();
			foreach ( $rows as $row ) {
				if ( isset( $row[ $col ] ) && (int) $row[ $col ] === $source_id ) {
					$matched[] = $row;
				}
			}
			return $matched;
		}
		if ( is_array( $query ) && isset( $query['query'] ) && preg_match( '/FROM `([^`]+)` WHERE `([^`]+)` = %d/', $query['query'], $m ) ) {
			$table     = $m[1];
			$col       = $m[2];
			$source_id = (int) $query['args'][0];
			$rows      = isset( $this->table_rows[ $table ] ) ? $this->table_rows[ $table ] : array();
			$matched   = array();
			foreach ( $rows as $row ) {
				if ( isset( $row[ $col ] ) && (int) $row[ $col ] === $source_id ) {
					$matched[] = $row;
				}
			}
			return $matched;
		}
		return array();
	}

	public function insert( $table, $data ) {
		if ( is_callable( $this->insert_callback ) ) {
			return call_user_func( $this->insert_callback, $table, $data );
		}
		$this->table_rows[ $table ][] = $data;
		return 1;
	}

	public function delete( $table, $where, $where_format = null ) {
		unset( $where_format );
		$this->delete_calls[] = array(
			'table' => $table,
			'where' => $where,
		);
		if ( ! isset( $this->table_rows[ $table ] ) ) {
			return 0;
		}
		$before = count( $this->table_rows[ $table ] );
		$this->table_rows[ $table ] = array_values(
			array_filter(
				$this->table_rows[ $table ],
				static function ( $row ) use ( $where ) {
					foreach ( $where as $col => $val ) {
						if ( ! isset( $row[ $col ] ) || (string) $row[ $col ] !== (string) $val ) {
							return true;
						}
					}
					return false;
				}
			)
		);
		return $before - count( $this->table_rows[ $table ] );
	}
}

$wpdb = new CloneUnit_Wpdb();

class CloneUnit_Mb_Custom_Table_Api {
	public static $rows = array();
	public static $exists_rows = array();
	public static $added = array();
	public static $fail_add = false;

	public static function get( $object_id, $table ) {
		return isset( self::$rows[ $table ][ $object_id ] ) ? self::$rows[ $table ][ $object_id ] : array();
	}

	public static function exists( $object_id, $table ) {
		return ! empty( self::$exists_rows[ $table ][ $object_id ] );
	}

	public static function add( $object_id, $table, $row ) {
		if ( self::$fail_add ) {
			return false;
		}
		self::$added[] = array(
			'object_id' => $object_id,
			'table'     => $table,
			'row'       => $row,
		);
		return true;
	}

	public static function update( $object_id, $table, $row ) {
		return self::add( $object_id, $table, $row );
	}

	public static function delete( $object_id, $table ) {
		global $clone_unit_state;
		$clone_unit_state['mb_deleted'][] = array( $object_id, $table );
	}
}
class_alias( 'CloneUnit_Mb_Custom_Table_Api', 'MB_Custom_Table_API' );

function rwmb_get_registry( $type ) {
	unset( $type );
	return new class() {
		public $boxes = array();
		public function get_by( $args ) {
			unset( $args );
			return array(
				new class() {
					public $meta_box = array(
						'storage_type' => 'custom_table',
						'table'        => 'wp_mb_custom',
						'post_types'   => array( 'book' ),
					);
				},
			);
		}
	};
}

class CloneUnit_Tec_Events {
	public static $fail = false;
	public static $updated = array();

	public function update( $post_id ) {
		if ( self::$fail ) {
			return false;
		}
		self::$updated[] = $post_id;
		return true;
	}

	public function delete( $post_id ) {
		global $clone_unit_state;
		$clone_unit_state['tec_deleted'][] = $post_id;
	}
}
class_alias( 'CloneUnit_Tec_Events', 'TEC\\Events\\Custom_Tables\\V1\\Updates\\Events' );

function tribe( $service ) {
	if ( 'TEC\\Events\\Custom_Tables\\V1\\Updates\\Events' === $service ) {
		return new CloneUnit_Tec_Events();
	}
	return null;
}

function clone_unit_reset_state() {
	global $clone_unit_state, $wpdb, $clone_unit_errors;
	$clone_unit_errors = array();
	$clone_unit_state  = array(
		'filters'         => array(),
		'registered_meta' => array(),
		'caps'            => array(),
		'posts'           => array(),
		'post_meta'       => array(),
		'sticky_posts'    => array(),
		'deleted_posts'   => array(),
		'unstick_calls'   => array(),
		'deleted_fields'  => array(),
		'tec_deleted'     => array(),
		'mb_deleted'      => array(),
	);
	$wpdb                           = new CloneUnit_Wpdb();
	CloneUnit_Mb_Custom_Table_Api::$rows        = array();
	CloneUnit_Mb_Custom_Table_Api::$exists_rows = array();
	CloneUnit_Mb_Custom_Table_Api::$added       = array();
	CloneUnit_Mb_Custom_Table_Api::$fail_add    = false;
	CloneUnit_Tec_Events::$fail     = false;
	CloneUnit_Tec_Events::$updated  = array();
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	global $clone_unit_state;
	$clone_unit_state['filters'][ $hook ][ $priority ][] = array(
		'callback' => $callback,
		'args'     => $accepted_args,
	);
	return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}

function apply_filters( $hook, $value, ...$args ) {
	global $clone_unit_state;
	if ( empty( $clone_unit_state['filters'][ $hook ] ) ) {
		return $value;
	}
	ksort( $clone_unit_state['filters'][ $hook ] );
	$all_args = array_merge( array( $value ), $args );
	foreach ( $clone_unit_state['filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$slice       = array_slice( $all_args, 0, max( 1, (int) $entry['args'] ) );
			$all_args[0] = call_user_func_array( $entry['callback'], $slice );
		}
	}
	return $all_args[0];
}

function do_action( $hook, ...$args ) {
	global $clone_unit_state;
	if ( empty( $clone_unit_state['filters'][ $hook ] ) ) {
		return;
	}
	ksort( $clone_unit_state['filters'][ $hook ] );
	foreach ( $clone_unit_state['filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			call_user_func_array( $entry['callback'], array_slice( $args, 0, (int) $entry['args'] ) );
		}
	}
}

function __( $text, $domain = 'default' ) {
	unset( $domain );
	return $text;
}

function __return_false() {
	return false;
}

function absint( $maybeint ) {
	return abs( (int) $maybeint );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : addslashes( (string) $value );
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function register_rest_route( $namespace, $route, $args = array() ) {
	unset( $namespace, $route, $args );
	return true;
}

function rest_authorization_required_code() {
	return 403;
}

function current_user_can( $capability, ...$args ) {
	global $clone_unit_state;
	if ( isset( $clone_unit_state['caps'][ $capability ] ) ) {
		$entry = $clone_unit_state['caps'][ $capability ];
		return is_callable( $entry ) ? (bool) call_user_func_array( $entry, $args ) : (bool) $entry;
	}
	return true;
}

function get_registered_meta_keys( $object_type, $object_subtype = '' ) {
	global $clone_unit_state;
	unset( $object_type );
	return isset( $clone_unit_state['registered_meta'][ $object_subtype ] )
		? $clone_unit_state['registered_meta'][ $object_subtype ]
		: array();
}

function get_post( $post = null, $output = 'OBJECT' ) {
	global $clone_unit_state;
	unset( $output );
	$id = is_object( $post ) ? $post->ID : (int) $post;
	return isset( $clone_unit_state['posts'][ $id ] ) ? $clone_unit_state['posts'][ $id ] : null;
}

function get_post_meta( $post_id, $key = '', $single = false ) {
	global $clone_unit_state;
	$meta = isset( $clone_unit_state['post_meta'][ $post_id ] ) ? $clone_unit_state['post_meta'][ $post_id ] : array();
	if ( '' === $key ) {
		return $meta;
	}
	if ( ! isset( $meta[ $key ] ) ) {
		return $single ? '' : array();
	}
	return $single ? $meta[ $key ][0] : $meta[ $key ];
}

function unstick_post( $post_id ) {
	global $clone_unit_state;
	$clone_unit_state['unstick_calls'][] = (int) $post_id;
	$clone_unit_state['sticky_posts']    = array_values(
		array_diff( $clone_unit_state['sticky_posts'], array( (int) $post_id ) )
	);
}

function wp_delete_post( $post_id, $force_delete = false ) {
	global $clone_unit_state;
	$clone_unit_state['deleted_posts'][] = array( (int) $post_id, (bool) $force_delete );
	return true;
}

require_once __DIR__ . '/../../../includes/custom-tables.php';
require_once __DIR__ . '/../../../includes/rest-controller.php';
require_once __DIR__ . '/../../../includes/list-actions.php';

$clone_unit_passed = 0;
$clone_unit_failed = 0;

function clone_unit_test( $name, $fn ) {
	global $clone_unit_passed, $clone_unit_failed, $clone_unit_errors;
	clone_unit_reset_state();
	try {
		$fn();
		if ( ! empty( $clone_unit_errors ) ) {
			throw new RuntimeException( 'Unexpected PHP warning/notice: ' . implode( '; ', $clone_unit_errors ) );
		}
		++$clone_unit_passed;
		fwrite( STDOUT, "PASS: {$name}\n" );
	} catch ( Throwable $e ) {
		++$clone_unit_failed;
		fwrite( STDERR, "FAIL: {$name} -> {$e->getMessage()}\n" );
	}
}

function clone_unit_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

clone_unit_test(
	'meta excludelist blocks defaults, new integration keys, wildcards, and filter removals of defaults',
	static function () {
		$source = new WP_Post( array( 'ID' => 10, 'post_type' => 'post' ) );

		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_edit_lock', $source ), '_edit_lock excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_elementor_data', $source ), '_elementor_data excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_jetpack_related_posts_cache', $source ), '_jetpack* excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_trp_original_strings', $source ), '_trp_* excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_cdp_origin', $source ), '_cdp_* excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_fl_builder_draft_history', $source ), '_fl_builder_draft* excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_et_dynamic_cached_shortcodes', $source ), '_et_dynamic_cached_* excluded' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( 'wp_old_slug', $source ) === false, 'unrelated key allowed' );

		add_filter(
			'clone_post_unsaved_changes_excluded_meta_keys',
			static function ( $patterns ) {
				unset( $patterns );
				return array( 'custom_secret_*' );
			}
		);

		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( '_edit_lock', $source ), 'core default exclusion cannot be removed by filter' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_excluded( 'custom_secret_token', $source ), 'custom wildcard added by filter works' );
	}
);

clone_unit_test(
	'two-tier meta allowlist keeps client meta strictly REST-only regardless of saved-meta filters',
	static function () {
		global $clone_unit_state;
		$source = new WP_Post( array( 'ID' => 11, 'post_type' => 'book' ) );

		$clone_unit_state['registered_meta']['book'] = array(
			'public_rest_key' => array( 'show_in_rest' => true ),
			'hidden_key'      => array( 'show_in_rest' => false ),
		);

		clone_unit_assert( clone_post_unsaved_changes_saved_meta_is_allowed( 'unregistered_acf_field', $source ), 'saved meta copies unregistered keys by default' );
		clone_unit_assert( ! clone_post_unsaved_changes_meta_is_allowed( 'unregistered_acf_field', $source ), 'client meta rejects unregistered keys' );
		clone_unit_assert( ! clone_post_unsaved_changes_meta_is_allowed( 'hidden_key', $source ), 'client meta rejects show_in_rest=false' );
		clone_unit_assert( clone_post_unsaved_changes_meta_is_allowed( 'public_rest_key', $source ), 'client meta allows show_in_rest=true with cap' );

		$clone_unit_state['caps']['edit_post_meta'] = false;
		clone_unit_assert( ! clone_post_unsaved_changes_meta_is_allowed( 'public_rest_key', $source ), 'client meta enforces edit_post_meta capability' );
		$clone_unit_state['caps']['edit_post_meta'] = true;

		add_filter( 'clone_post_unsaved_changes_copy_all_saved_meta', '__return_false' );
		clone_unit_assert( ! clone_post_unsaved_changes_saved_meta_is_allowed( 'unregistered_acf_field', $source ), 'copy_all_saved_meta=false narrows saved meta to REST keys' );
		clone_unit_assert( clone_post_unsaved_changes_saved_meta_is_allowed( 'public_rest_key', $source ), 'copy_all_saved_meta=false keeps show_in_rest key' );
	}
);

clone_unit_test(
	'taxonomy excludelist protects defaults and supports wildcards',
	static function () {
		$source = new WP_Post( array( 'ID' => 12, 'post_type' => 'post' ) );

		add_filter(
			'clone_post_unsaved_changes_excluded_taxonomies',
			static function () {
				return array( 'internal_*' );
			}
		);

		clone_unit_assert( clone_post_unsaved_changes_taxonomy_is_excluded( 'post_format', $source ), 'post_format always excluded' );
		clone_unit_assert( clone_post_unsaved_changes_taxonomy_is_excluded( 'post_translations', $source ), 'post_translations always excluded' );
		clone_unit_assert( clone_post_unsaved_changes_taxonomy_is_excluded( 'internal_queue', $source ), 'wildcard taxonomy exclusion matches' );
		clone_unit_assert( ! clone_post_unsaved_changes_taxonomy_is_excluded( 'category', $source ), 'regular taxonomy stays included' );
	}
);

clone_unit_test(
	'KSES inline color helper permits rgb/rgba/hsl/hsla and rejects unsafe CSS expressions',
	static function () {
		clone_unit_assert( clone_post_unsaved_changes_allow_safe_inline_color_css( false, 'color: rgba(12, 34, 56, 0.5)' ), 'rgba allowed' );
		clone_unit_assert( clone_post_unsaved_changes_allow_safe_inline_color_css( false, 'background-color: hsla(120, 50%, 50%, .25)' ), 'hsla allowed' );
		clone_unit_assert( ! clone_post_unsaved_changes_allow_safe_inline_color_css( false, 'background: url(https://evil.example/x.png)' ), 'url() rejected' );
		clone_unit_assert( ! clone_post_unsaved_changes_allow_safe_inline_color_css( false, 'width: expression(alert(1))' ), 'expression() rejected' );
		clone_unit_assert( ! clone_post_unsaved_changes_allow_safe_inline_color_css( false, 'color: rgba(0,0,0,0) /* comment */' ), 'comments rejected' );
	}
);

clone_unit_test(
	'validate_request rejects malformed fields, scalars, statuses, and invalid Elementor payloads',
	static function () {
		$base = array(
			'source_id'  => 5,
			'request_id' => '550e8400-e29b-41d4-a716-446655440000',
			'copy_title' => 'My Copy',
			'editor'     => 'block',
			'edited'     => array( 'title' => 'My Copy', 'menu_order' => -2 ),
		);
		$ok = clone_post_unsaved_changes_validate_request( $base );
		clone_unit_assert( is_array( $ok ) && 5 === $ok['source_id'], 'valid signed menu_order passes' );

		$bad_cases = array(
			array_merge( $base, array( 'source_id' => 0 ) ),
			array_merge( $base, array( 'request_id' => 'not-a-uuid' ) ),
			array_merge( $base, array( 'copy_title' => '   ' ) ),
			array_merge( $base, array( 'edited' => array( 'featured_media' => 'abc' ) ) ),
			array_merge( $base, array( 'edited' => array( 'menu_order' => array( 1 ) ) ) ),
			array_merge( $base, array( 'edited' => array( 'comment_status' => 'maybe' ) ) ),
			array_merge( $base, array( 'edited' => array( 'unknown_prop' => '1' ) ) ),
			array_merge(
				$base,
				array(
					'editor' => 'elementor',
					'edited' => array(
						'elementor' => array(
							'elements' => array(),
							'settings' => array( 'post_status' => 'publish' ),
						),
					),
				)
			),
		);
		foreach ( $bad_cases as $idx => $case ) {
			clone_unit_assert( is_wp_error( clone_post_unsaved_changes_validate_request( $case ) ), "bad request case {$idx} rejected" );
		}

		// Deeply nested Elementor tree (> 64 levels) fails closed.
		$deep = array( 'leaf' => 1 );
		for ( $i = 0; $i < 66; $i++ ) {
			$deep = array( $deep );
		}
		clone_unit_assert(
			is_wp_error(
				clone_post_unsaved_changes_validate_elementor_payload(
					array(
						'elements' => $deep,
						'settings' => array( 'foo' => 'bar' ),
					)
				)
			),
			'excessively deep Elementor snapshot rejected'
		);
	}
);

clone_unit_test(
	'incomplete class detector flags direct and nested uninstantiated objects safely',
	static function () {
		$incomplete = @unserialize( 'O:21:"CloneUnitMissingClass":1:{s:1:"a";i:1;}', array( 'allowed_classes' => false ) );
		clone_unit_assert( clone_post_unsaved_changes_contains_incomplete_class( $incomplete ), 'direct incomplete object detected' );
		clone_unit_assert( clone_post_unsaved_changes_contains_incomplete_class( array( 'nested' => array( $incomplete ) ) ), 'nested incomplete object detected' );
		clone_unit_assert( ! clone_post_unsaved_changes_contains_incomplete_class( array( 'nested' => array( 'ok' => 123 ) ) ), 'plain array clean' );
	}
);

clone_unit_test(
	'elementor value subset comparator and draft rollback handle Backbone fields and sticky cleanup',
	static function () {
		global $clone_unit_state;
		clone_unit_assert(
			clone_post_unsaved_changes_elementor_value_contains(
				array(
					'id'         => 'abc',
					'isLocked'   => true,
					'isInner'    => false,
					'settings'   => array( 'color' => '#fff' ),
				),
				array(
					'id'       => 'abc',
					'settings' => array( 'color' => '#fff', 'padding' => '10px' ),
				)
			),
			'strips Backbone-only properties and allows extra defaults'
		);
		clone_unit_assert(
			! clone_post_unsaved_changes_elementor_value_contains(
				array( 'settings' => array( 'color' => '#000' ) ),
				array( 'settings' => array( 'color' => '#fff' ) )
			),
			'mismatched setting fails closed'
		);

		clone_post_unsaved_changes_rollback_draft( 77 );
		clone_unit_assert( array( 77 ) === $clone_unit_state['unstick_calls'], 'rollback unsticks post' );
		clone_unit_assert( array( array( 77, true ) ) === $clone_unit_state['deleted_posts'], 'rollback force-deletes draft' );
	}
);

clone_unit_test(
	'custom-tables declarative registry validates identifiers, case-insensitive SHOW TABLES, multi-row rollback, and callbacks',
	static function () {
		global $wpdb;
		$source = new WP_Post( array( 'ID' => 25, 'post_type' => 'book' ) );

		clone_unit_assert( 'valid_col_1' === clone_post_unsaved_changes_valid_sql_identifier( 'valid_col_1' ), 'valid SQL identifier accepted' );
		clone_unit_assert( '' === clone_post_unsaved_changes_valid_sql_identifier( 'bad-col; DROP' ), 'unsafe SQL identifier rejected' );

		// Case-insensitive SHOW TABLES LIKE (macOS/Windows lower_case_table_names), plus explicit prefixed flag, primary_key, exclude_columns, and row_callback.
		$wpdb->existing_tables['WP_BOOKS_CUSTOM'] = true;
		$wpdb->table_rows['wp_books_custom']      = array(
			array( 'id' => 1, 'post_id' => 25, 'sku' => 'A', 'secret' => 'drop-me' ),
			array( 'id' => 2, 'post_id' => 25, 'sku' => 'B', 'secret' => 'drop-me' ),
		);
		add_filter(
			'clone_post_unsaved_changes_custom_tables',
			static function ( $tables ) {
				$tables[] = array(
					'table'           => 'wp_books_custom',
					'prefixed'        => true,
					'primary_key'     => 'id',
					'exclude_columns' => array( 'secret' ),
					'row_callback'    => static function ( $row, $target_id ) {
						$row['sku'] = $row['sku'] . '-' . $target_id;
						return $row;
					},
				);
				return $tables;
			}
		);

		$rollback = array();
		$res      = clone_post_unsaved_changes_clone_registered_custom_tables( 99, $source, $rollback );
		clone_unit_assert( true === $res, 'declarative table clone succeeded' );
		clone_unit_assert( 4 === count( $wpdb->table_rows['wp_books_custom'] ), 'two cloned rows inserted' );
		clone_unit_assert( 'A-99' === $wpdb->table_rows['wp_books_custom'][2]['sku'] && ! isset( $wpdb->table_rows['wp_books_custom'][2]['id'], $wpdb->table_rows['wp_books_custom'][2]['secret'] ), 'PK, exclude_columns, and row_callback honored' );

		// Multi-row rollback when second row fails insert: first inserted row MUST be deleted.
		$inserts = 0;
		$wpdb->insert_callback = static function ( $table, $data ) use ( &$inserts, $wpdb ) {
			++$inserts;
			if ( 2 === $inserts ) {
				return false;
			}
			$wpdb->table_rows[ $table ][] = $data;
			return 1;
		};
		$fail_res = clone_post_unsaved_changes_clone_custom_data( 100, $source, array(), 'core' );
		clone_unit_assert( is_wp_error( $fail_res ), 'row 2 insert failure returns WP_Error' );
		foreach ( $wpdb->table_rows['wp_books_custom'] as $row ) {
			clone_unit_assert( 100 !== (int) $row['post_id'], 'partial row 1 for post 100 rolled back' );
		}

		// Unprefixed table without `prefixed` flag looks up `$wpdb->prefix . table` (not hardcoded raw table) and fails closed if missing.
		$wpdb->insert_callback = null;
		add_filter(
			'clone_post_unsaved_changes_custom_tables',
			static function () {
				return array( array( 'table' => 'nonexistent_table' ) );
			}
		);
		$missing_res = clone_post_unsaved_changes_clone_custom_data( 101, $source, array(), 'core' );
		clone_unit_assert( is_wp_error( $missing_res ) && 'clone_post_unsaved_changes_invalid_custom_table' === $missing_res->get_error_code(), 'missing table fails closed' );
	}
);

clone_unit_test(
	'Meta Box and TEC v6+ custom-table adapters copy rows and roll back on downstream failure',
	static function () {
		global $clone_unit_state;
		$source = new WP_Post( array( 'ID' => 30, 'post_type' => 'book' ) );
		CloneUnit_Mb_Custom_Table_Api::$rows['wp_mb_custom'][30] = array(
			'ID'   => 30,
			'isbn' => '978-0',
		);

		$fail_downstream = static function () {
			return new WP_Error( 'forced', 'Downstream failed', array( 'status' => 500 ) );
		};
		add_filter( 'clone_post_unsaved_changes_clone_custom_data', $fail_downstream );
		$res = clone_post_unsaved_changes_clone_custom_data( 105, $source, array(), 'core' );
		clone_unit_assert( is_wp_error( $res ), 'downstream failure returned' );
		clone_unit_assert( array( array( 105, 'wp_mb_custom' ) ) === $clone_unit_state['mb_deleted'], 'Meta Box row rolled back' );

		// TEC v6+ adapter rolls back via delete() when downstream fails.
		$tec_source = new WP_Post( array( 'ID' => 31, 'post_type' => 'tribe_events' ) );
		$tec_res    = clone_post_unsaved_changes_clone_custom_data( 106, $tec_source, array(), 'core' );
		clone_unit_assert( is_wp_error( $tec_res ), 'TEC downstream failure returned' );
		clone_unit_assert( array( 106 ) === CloneUnit_Tec_Events::$updated, 'TEC update() invoked for tribe_events' );
		clone_unit_assert( array( 106 ) === $clone_unit_state['tec_deleted'], 'TEC delete() invoked during rollback' );
	}
);

clone_unit_test(
	'Elementor adapter accepts only the minor versions it was run against',
	static function () {
		foreach ( array( '4.2.0', '4.2.4', '4.3.6', '4.4.4', '4.4.99' ) as $version ) {
			clone_unit_assert( clone_post_unsaved_changes_elementor_version_in_verified_range( $version ), "Elementor {$version} accepted" );
		}
		foreach ( array( '3.35.0', '4.1.9', '4.5.0', '5.0.0', '', null, 4.4 ) as $version ) {
			clone_unit_assert( ! clone_post_unsaved_changes_elementor_version_in_verified_range( $version ), 'Elementor ' . var_export( $version, true ) . ' rejected' );
		}
	}
);

clone_unit_test(
	'List copy title matches the editor copy-title rules',
	static function () {
		$cases = array(
			'Hello'           => 'Hello (Copy)',
			'Hello (Copy)'    => 'Hello (Copy 2)',
			'Hello (Copy 2)'  => 'Hello (Copy 3)',
			'Hello (copy 9)'  => 'Hello (Copy 10)',
			'Hello（Copy）'     => 'Hello (Copy 2)',
			'  Padded  '      => 'Padded (Copy)',
			''                => '(Copy)',
			'(Copy)'          => '(Copy 2)',
			'Copy that'       => 'Copy that (Copy)',
			'A (Copy) B'      => 'A (Copy) B (Copy)',
			'Price (Copy 0)'  => 'Price (Copy 2)',
		);
		foreach ( $cases as $title => $expected ) {
			$actual = clone_post_unsaved_changes_build_copy_title( $title );
			clone_unit_assert( $expected === $actual, "copy title for '{$title}' is '{$actual}', expected '{$expected}'" );
		}
	}
);

fwrite( STDOUT, sprintf( "\nPHP Unit Summary: %d passed, %d failed\n", $clone_unit_passed, $clone_unit_failed ) );
exit( $clone_unit_failed > 0 ? 1 : 0 );
