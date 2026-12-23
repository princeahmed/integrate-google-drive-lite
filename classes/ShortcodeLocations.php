<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks where each module is used ("Used on" in the modules list).
 *
 * Detects modules placed with:
 *  - the [integrate_google_drive id=…] shortcode (quoted or unquoted id), in any editor, shortcode block or text widget
 *  - the Gutenberg "Google Drive Module" block (igd/shortcodes)
 *  - the Divi 4 module ([igd_shortcodes id=…]) and the Divi 5 module (igd/google-drive-modules)
 *  - the Elementor "Google Drive Modules" widget (stored in _elementor_data)
 *  - classic and block widgets in active sidebars
 *  - synced patterns (reusable blocks) and block theme templates
 */
class ShortcodeLocations {

	const SCAN_VERSION = 2;

	private static $instance = null;

	public function __construct() {
		// Posts, pages, products, templates, synced patterns…
		add_action( 'save_post', [ $this, 'handle_post_save' ], 20, 2 );
		add_action( 'trashed_post', [ $this, 'remove_post' ] );
		add_action( 'untrashed_post', [ $this, 'sync_post' ] );
		add_action( 'before_delete_post', [ $this, 'remove_post' ] );

		// Elementor saves its data after save_post.
		add_action( 'elementor/document/after_save', [ $this, 'handle_elementor_save' ] );
		add_action( 'updated_post_meta', [ $this, 'handle_meta_update' ], 10, 3 );
		add_action( 'added_post_meta', [ $this, 'handle_meta_update' ], 10, 3 );

		// Widgets.
		foreach ( [ 'sidebars_widgets', 'widget_block', 'widget_text', 'widget_custom_html' ] as $option ) {
			add_action( "update_option_{$option}", [ $this, 'sync_widgets' ] );
			add_action( "add_option_{$option}", [ $this, 'sync_widgets' ] );
		}

		// One-time backfill for modules placed before tracking worked.
		add_action( 'admin_init', [ $this, 'maybe_rescan' ] );
	}

	/* ------------------------------------------------------------------
	 * Hooks
	 * ------------------------------------------------------------------ */

	public function handle_post_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$this->sync_post( $post_id );
	}

	public function handle_elementor_save( $document ) {
		if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) ) {
			$this->sync_post( $document->get_main_id() );
		}
	}

	public function handle_meta_update( $meta_id, $post_id, $meta_key ) {
		if ( '_elementor_data' === $meta_key && ! wp_is_post_revision( $post_id ) ) {
			$this->sync_post( $post_id );
		}
	}

	public function maybe_rescan() {
		if ( (int) get_option( 'igd_locations_scan_version' ) >= self::SCAN_VERSION ) {
			return;
		}

		$this->rescan_all();
		update_option( 'igd_locations_scan_version', self::SCAN_VERSION, false );
	}

	/* ------------------------------------------------------------------
	 * Sync
	 * ------------------------------------------------------------------ */

	/**
	 * Re-detect one post and update every module's locations accordingly.
	 */
	public function sync_post( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return;
		}

		$ids   = $this->is_valid_post( $post ) ? $this->get_post_module_ids( $post ) : [];
		$entry = $this->post_entry( $post );

		$this->apply( 'post', (string) $post->ID, $ids, $entry );
	}

	public function remove_post( $post_id ) {
		$this->apply( 'post', (string) $post_id, [], [] );
	}

	/**
	 * Rebuild widget locations from the active sidebars.
	 */
	public function sync_widgets() {
		$found = $this->get_widget_locations(); // [ widget_key => [ ids, entry ] ]

		$modules = $this->get_modules();

		foreach ( $modules as $module_id => $locations ) {
			$new = array_values( array_filter( $locations, static function ( $l ) {
				return 'widget' !== ( $l['type'] ?? '' );
			} ) );

			foreach ( $found as $key => $data ) {
				if ( in_array( $module_id, $data['ids'], true ) ) {
					$new[] = $data['entry'] + [ 'shortcode_id' => $module_id ];
				}
			}

			if ( $new !== $locations ) {
				$this->save_module( $module_id, $new );
			}
		}
	}

	/**
	 * Full rebuild: every eligible post, Elementor page and widget.
	 */
	public function rescan_all() {
		global $wpdb;

		$modules = $this->get_modules();

		if ( empty( $modules ) ) {
			return;
		}

		$result = array_fill_keys( array_keys( $modules ), [] );

		$types    = array_map( 'esc_sql', $this->get_post_types() );
		$statuses = array_map( 'esc_sql', $this->get_post_statuses() );

		// Only posts that can contain a module: shortcode, block, Divi or Elementor widget.
		$post_ids = $wpdb->get_col(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data'
			WHERE p.post_type IN ('" . implode( "','", $types ) . "')
			AND p.post_status IN ('" . implode( "','", $statuses ) . "')
			AND ( p.post_content LIKE '%integrate_google_drive%'
				OR p.post_content LIKE '%wp:igd/%'
				OR p.post_content LIKE '%igd_shortcodes%'
				OR m.meta_value LIKE '%igd_shortcodes%' )"
		);

		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post ) {
				continue;
			}

			$entry = $this->post_entry( $post );

			foreach ( $this->get_post_module_ids( $post ) as $module_id ) {
				if ( isset( $result[ $module_id ] ) ) {
					$result[ $module_id ][] = $entry + [ 'shortcode_id' => $module_id ];
				}
			}
		}

		foreach ( $this->get_widget_locations() as $data ) {
			foreach ( $data['ids'] as $module_id ) {
				if ( isset( $result[ $module_id ] ) ) {
					$result[ $module_id ][] = $data['entry'] + [ 'shortcode_id' => $module_id ];
				}
			}
		}

		foreach ( $result as $module_id => $locations ) {
			if ( $locations !== $modules[ $module_id ] ) {
				$this->save_module( $module_id, $locations );
			}
		}
	}

	/**
	 * Replace one location (post or widget) across all modules.
	 */
	private function apply( $kind, $key, array $ids, array $entry ) {
		$modules = $this->get_modules();

		foreach ( $modules as $module_id => $locations ) {
			$new = array_values( array_filter( $locations, static function ( $l ) use ( $key ) {
				return (string) ( $l['post_id'] ?? '' ) !== $key;
			} ) );

			if ( in_array( $module_id, $ids, true ) ) {
				$new[] = $entry + [ 'shortcode_id' => $module_id ];
			}

			if ( $new !== $locations ) {
				$this->save_module( $module_id, $new );
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Detection
	 * ------------------------------------------------------------------ */

	/**
	 * All module IDs used by a post: content + Elementor data.
	 */
	public function get_post_module_ids( $post ) {
		$ids = $this->extract_module_ids( (string) $post->post_content );

		$elementor = get_post_meta( $post->ID, '_elementor_data', true );

		if ( ! empty( $elementor ) && false !== strpos( is_string( $elementor ) ? $elementor : wp_json_encode( $elementor ), 'igd_shortcodes' ) ) {
			$ids = array_merge( $ids, $this->extract_elementor_ids( $elementor ) );
		}

		return array_values( array_unique( array_map( 'intval', array_filter( $ids ) ) ) );
	}

	/**
	 * Module IDs in post content (shortcodes and blocks).
	 */
	public function extract_module_ids( $content ) {
		$ids = [];

		if ( '' === $content ) {
			return $ids;
		}

		// [integrate_google_drive id=7] · id="7" · id='7' · [igd_shortcodes id="7"] (Divi 4)
		if ( preg_match_all( '/\[(?:integrate_google_drive|igd_shortcodes)\b[^\]]*?\bid\s*=\s*(?:&quot;|&#039;|["\'])?\s*(\d+)/i', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}

		// <!-- wp:igd/shortcodes {"id":7} /--> and Divi 5 <!-- wp:igd/google-drive-modules {...} /-->
		if ( preg_match_all( '/<!--\s+wp:igd\/(?:shortcodes|google-drive-modules)\s+(\{.*?\})\s+\/?-->/s', $content, $m ) ) {
			foreach ( $m[1] as $json ) {
				$attrs = json_decode( $json, true );

				if ( is_array( $attrs ) ) {
					$found = $this->find_id_in_attrs( $attrs );

					if ( $found ) {
						$ids[] = $found;
					}
				}
			}
		}

		// Synced patterns (reusable blocks) placed in this content.
		if ( preg_match_all( '/<!--\s+wp:block\s+\{"ref":(\d+)/', $content, $m ) ) {
			foreach ( array_unique( $m[1] ) as $ref ) {
				$pattern = get_post( (int) $ref );

				if ( $pattern && 'wp_block' === $pattern->post_type && $pattern->post_content !== $content ) {
					$ids = array_merge( $ids, $this->extract_module_ids( $pattern->post_content ) );
				}
			}
		}

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Find the module id inside block attributes: {"id":7}, {"id":"7"} or Divi 5 {"id":{"desktop":{"value":"7"}}}.
	 */
	private function find_id_in_attrs( $attrs ) {
		if ( isset( $attrs['id'] ) ) {
			$id = $attrs['id'];

			if ( is_array( $id ) ) {
				array_walk_recursive( $id, static function ( $v ) use ( &$found ) {
					if ( empty( $found ) && is_numeric( $v ) ) {
						$found = (int) $v;
					}
				} );

				return $found ?? 0;
			}

			return is_numeric( $id ) ? (int) $id : 0;
		}

		foreach ( $attrs as $value ) {
			if ( is_array( $value ) ) {
				$found = $this->find_id_in_attrs( $value );

				if ( $found ) {
					return $found;
				}
			}
		}

		return 0;
	}

	/**
	 * Module IDs used by Elementor "Google Drive Modules" widgets.
	 */
	private function extract_elementor_ids( $data ) {
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}

		$ids = [];

		if ( ! is_array( $data ) ) {
			return $ids;
		}

		$walk = function ( $elements ) use ( &$walk, &$ids ) {
			foreach ( (array) $elements as $el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}

				if ( 'igd_shortcodes' === ( $el['widgetType'] ?? '' ) && ! empty( $el['settings']['module_id'] ) ) {
					$ids[] = (int) $el['settings']['module_id'];
				}

				// Shortcodes typed into Elementor text/shortcode widgets.
				foreach ( [ 'shortcode', 'editor', 'html' ] as $field ) {
					if ( ! empty( $el['settings'][ $field ] ) && is_string( $el['settings'][ $field ] ) ) {
						$ids = array_merge( $ids, $this->extract_module_ids( $el['settings'][ $field ] ) );
					}
				}

				if ( ! empty( $el['elements'] ) ) {
					$walk( $el['elements'] );
				}
			}
		};

		$walk( $data );

		return $ids;
	}

	/**
	 * Widgets in active sidebars that show a module.
	 *
	 * @return array [ widget_id => [ 'ids' => int[], 'entry' => array ] ]
	 */
	private function get_widget_locations() {
		global $wp_registered_sidebars;

		$sidebars = get_option( 'sidebars_widgets', [] );
		$found    = [];

		if ( ! is_array( $sidebars ) ) {
			return $found;
		}

		$options = [
			'block'       => [ 'content' ],
			'text'        => [ 'text' ],
			'custom_html' => [ 'content' ],
		];

		foreach ( $sidebars as $sidebar_id => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar_id || ! is_array( $widgets ) ) {
				continue;
			}

			$sidebar_name = $wp_registered_sidebars[ $sidebar_id ]['name'] ?? ucwords( str_replace( [ '-', '_' ], ' ', $sidebar_id ) );

			foreach ( $widgets as $widget_id ) {
				if ( ! preg_match( '/^(.+)-(\d+)$/', $widget_id, $m ) || ! isset( $options[ $m[1] ] ) ) {
					continue;
				}

				$instances = get_option( 'widget_' . $m[1], [] );
				$instance  = $instances[ (int) $m[2] ] ?? null;

				if ( ! is_array( $instance ) ) {
					continue;
				}

				$ids = [];

				foreach ( $options[ $m[1] ] as $field ) {
					if ( ! empty( $instance[ $field ] ) && is_string( $instance[ $field ] ) ) {
						$ids = array_merge( $ids, $this->extract_module_ids( $instance[ $field ] ) );
					}
				}

				if ( $ids ) {
					$found[ $widget_id ] = [
						'ids'   => array_values( array_unique( $ids ) ),
						'entry' => [
							'type'    => 'widget',
							'title'   => sprintf( __( '%s (widget)', 'integrate-google-drive' ), $sidebar_name ),
							'post_id' => 'widget:' . $widget_id,
							'status'  => 'publish',
							'url'     => admin_url( 'widgets.php' ),
						],
					];
				}
			}
		}

		return $found;
	}

	/* ------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	private function post_entry( $post ) {
		$url = get_permalink( $post->ID );

		// Templates and synced patterns have no public page: link to the editor instead.
		if ( in_array( $post->post_type, [ 'wp_block', 'wp_template', 'wp_template_part' ], true ) || ! $url || is_wp_error( $url ) ) {
			$url = get_edit_post_link( $post->ID, 'raw' ) ?: '';
		}

		return [
			'type'      => $post->post_type,
			'title'     => '' !== $post->post_title ? $post->post_title : sprintf( __( '(no title) #%d', 'integrate-google-drive' ), $post->ID ),
			'post_id'   => $post->ID,
			'status'    => $post->post_status,
			'url'       => $url,
			'edit_url'  => get_edit_post_link( $post->ID, 'raw' ) ?: '',
		];
	}

	/**
	 * @return array [ module_id => locations[] ]
	 */
	private function get_modules() {
		global $wpdb;

		$table = $wpdb->prefix . 'integrate_google_drive_shortcodes';
		$rows  = $wpdb->get_results( "SELECT id, locations FROM $table", ARRAY_A );

		$modules = [];

		foreach ( (array) $rows as $row ) {
			$modules[ (int) $row['id'] ] = ModuleStore::locations( $row['locations'] ?? '' );
		}

		return $modules;
	}

	private function save_module( $module_id, array $locations ) {
		global $wpdb;

		$wpdb->update(
			$wpdb->prefix . 'integrate_google_drive_shortcodes',
			[ 'locations' => maybe_serialize( array_values( $locations ) ) ],
			[ 'id' => (int) $module_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}

	/* ------------------------------------------------------------------
	 * Rules
	 * ------------------------------------------------------------------ */

	private function is_valid_post( $post ) {
		return in_array( $post->post_type, $this->get_post_types(), true )
		       && in_array( $post->post_status, $this->get_post_statuses(), true );
	}

	private function get_post_types() {
		$post_types = array_values( get_post_types( [ 'public' => true ], 'names' ) );
		$post_types = array_diff( $post_types, [ 'attachment' ] );

		// Block theme templates and synced patterns.
		$post_types[] = 'wp_template';
		$post_types[] = 'wp_template_part';
		$post_types[] = 'wp_block';

		return array_values( array_unique( $post_types ) );
	}

	private function get_post_statuses() {
		return [ 'publish', 'pending', 'draft', 'future', 'private' ];
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;
	}
}
