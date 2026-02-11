<?php

namespace IGD\Integrations\Divi;

defined( 'ABSPATH' ) || exit;

class Divi {

	private static $instance = null;

	public function __construct() {

		add_action( 'divi_extensions_init', [ $this, 'initialize_extension' ] );
	}

	public function initialize_extension() {

		if ( class_exists( 'IGD\Integrations\Divi\DiviExtension' ) ) {
			return;
		}

		require_once plugin_dir_path( __FILE__ ) . 'includes/DiviExtension.php';
	}

	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

}

