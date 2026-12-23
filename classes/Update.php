<?php

namespace IGD;

defined( 'ABSPATH' ) || exit();

class Update {

	private static $instance = null;

	/**
	 * Array of plugin versions that require database upgrades.
	 *
	 * @var array
	 */
	private static $required_updates = array(
		'1.5.0',
		'1.5.1',
		'1.5.2',
		'1.5.3',
		'1.5.6',
		'1.6.0',
	);

	/**
	 * Get the installed plugin version from the database.
	 *
	 * @return string
	 */
	public function get_installed_version() {
		return get_option( 'igd_version', 0 );
	}

	/** Versioned, bounded preservation of old grant records without changing URLs/expiry. */
	public function preserve_download_grants() {
		global $wpdb;
		$key = 'igd_download_grants_migration_v1';
		$state = get_option( $key, [ 'cursor' => 0, 'complete' => false ] );
		if ( ! empty( $state['complete'] ) ) { return; }
		$prefix = '_transient_igd_download_grant_';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id > %d AND option_name LIKE %s ORDER BY option_id ASC LIMIT 100",
			(int) $state['cursor'], $wpdb->esc_like( $prefix ) . '%'
		), ARRAY_A );
		if ( ! is_array( $rows ) || $wpdb->last_error ) {
			error_log( '[IGD] Download grant preservation query failed; will retry.' );
			return;
		}
		foreach ( $rows as $row ) {
			$hash = substr( $row['option_name'], strlen( $prefix ) );
			$grant = maybe_unserialize( $row['option_value'] );
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) || ! is_array( $grant )
				|| ! isset( $grant['id'], $grant['account'], $grant['folder'], $grant['expires'] )
				|| ! is_string( $grant['id'] ) || ! is_string( $grant['account'] )
				|| ! is_bool( $grant['folder'] ) || ! is_int( $grant['expires'] ) ) {
				error_log( '[IGD] Invalid legacy download grant record; preservation paused.' );
				return;
			}
			$target = 'igd_download_grant_' . $hash;
			if ( ! add_option( $target, $grant, '', false ) && get_option( $target, false ) !== $grant ) {
				error_log( '[IGD] Download grant preservation write failed; will retry.' );
				return;
			}
			$state['cursor'] = (int) $row['option_id'];
			if ( ! update_option( $key, $state, false ) && get_option( $key ) !== $state ) { return; }
		}
		if ( count( $rows ) < 100 ) {
			$state['complete'] = true;
			update_option( $key, $state, false );
		}
	}

	/**
	 * Check if a database or plugin update is required.
	 *
	 * @return bool
	 */
	public function needs_update() {
		$plugin_version = $this->get_installed_version();

		// If both versions are empty, it's likely a fresh install, no updates required
		// Check $db_version in future
		if ( empty( $plugin_version ) ) {
			return false;
		}

		// Check if the installed DB version is older than the current version
		return version_compare( $plugin_version, IGD_VERSION, '<' );
	}

	/**
	 * Perform all the necessary updates.
	 *
	 * @return void
	 */
	public function perform_updates() {
		$installed_version = $this->get_installed_version();

		foreach ( self::$required_updates as $version ) {
			// Check if this update needs to be applied
			if ( version_compare( $installed_version, $version, '<' ) ) {
				$this->apply_update( $version );
			}
		}

		$this->clear_builder_caches();

		// Finalize by setting the version numbers after updates are complete
		update_option( 'igd_version', IGD_VERSION );

	}

	/**
	 * Elementor's element cache keeps rendered widget markup, including module markup made for one visitor
	 * (nonces, upload contexts). Drop it so pages are rendered again with this version.
	 */
	private function clear_builder_caches() {
		if ( did_action( 'elementor/loaded' ) || class_exists( '\Elementor\Plugin' ) ) {
			delete_post_meta_by_key( '_elementor_element_cache' );
		}
	}

	/**
	 * Apply updates for a specific version.
	 *
	 * @param string $version Version to be updated.
	 *
	 * @return void
	 */
	private function apply_update( $version ) {

		$update_file = trailingslashit( IGD_PATH ) . "updates/Update-$version.php";

		if ( file_exists( $update_file ) ) {
			include_once $update_file;
		} else {
			error_log( "[IGD Update Error] Update file for version $version not found." );
		}

		// Optionally add logging or error handling here
		update_option( 'igd_version', IGD_VERSION );

	}

	/**
	 * Get singleton instance of the Update class.
	 *
	 * @return Update
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

}
