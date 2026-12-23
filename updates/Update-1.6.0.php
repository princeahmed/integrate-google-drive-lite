<?php

namespace IGD\Updates;

defined( 'ABSPATH' ) || exit();

class Update_1_6_0 {
	private static $instance;

	private function __construct() {
		$this->clear_cached_folders();
	}

	private function clear_cached_folders() {
		delete_option( 'igd_cached_folders' );
	}

	/**
	 * Gets the singleton instance of the class.
	 *
	 * @return Update_1_6_0
	 */
	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}

Update_1_6_0::instance();
