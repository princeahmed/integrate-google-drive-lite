<?php

namespace IGD\Integrations\Divi;

defined( 'ABSPATH' ) || exit;

class Divi {

	private static $instance = null;

	public function __construct() {

		add_action( 'divi_extensions_init', [ $this, 'initialize_extension' ] );
		$this->initialize_divi_5_module();
	}

	public function initialize_extension() {

		if ( class_exists( 'IGD\Integrations\Divi\DiviExtension' ) ) {
			return;
		}

		require_once plugin_dir_path( __FILE__ ) . 'includes/DiviExtension.php';
	}

	public function initialize_divi_5_module() {
		$module_file = plugin_dir_path( __FILE__ ) . 'divi-5/GoogleDriveModules.php';

		if ( file_exists( $module_file ) ) {
			require_once $module_file;
			GoogleDriveModules::instance();
		}
	}

	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

}
