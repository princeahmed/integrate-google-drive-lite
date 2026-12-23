<?php

namespace IGD\Integrations\Divi;

use IGD\Shortcode;

defined( 'ABSPATH' ) || exit;

class GoogleDriveModules {

	private static $instance = null;

	public function __construct() {
		add_action( 'init', [ $this, 'register_module' ] );
		add_action( 'divi_visual_builder_assets_before_enqueue_scripts', [ $this, 'register_visual_builder_assets' ] );

		// The module list shown in the builder is cached; refresh it when modules change
		add_action( 'igd_modules_changed', [ __CLASS__, 'forget_options' ] );
	}

	public function register_module() {
		if ( ! class_exists( '\ET\Builder\Packages\ModuleLibrary\ModuleRegistration' ) ) {
			return;
		}

		$module_json_path = $this->prepare_runtime_module_json_path();

		if ( ! file_exists( $module_json_path . 'module.json' ) ) {
			return;
		}

		\ET\Builder\Packages\ModuleLibrary\ModuleRegistration::register_module(
			$module_json_path,
			[
				'render_callback' => [ self::class, 'render_callback' ],
			]
		);
	}

	private function prepare_runtime_module_json_path() {
		$source_path = plugin_dir_path( __FILE__ ) . 'modules-json/google-drive-modules/';
		$upload_dir  = wp_upload_dir();

		if ( ! empty( $upload_dir['error'] ) ) {
			return $source_path;
		}

		$runtime_path = trailingslashit( $upload_dir['basedir'] ) . 'integrate-google-drive/divi-5/google-drive-modules/';

		if ( ! wp_mkdir_p( $runtime_path ) ) {
			return $source_path;
		}

		$options = $this->get_shortcode_options();
		$sig     = md5( wp_json_encode( $options ) . '|' . IGD_VERSION );

		// Written only when the module list (or the plugin) changed, not on every request
		if ( get_option( 'igd_divi5_module_sig' ) === $sig && file_exists( $runtime_path . 'module.json' ) ) {
			return $runtime_path;
		}

		$module_json = json_decode( file_get_contents( $source_path . 'module.json' ), true );

		if ( empty( $module_json ) ) {
			return $source_path;
		}

		$module_json['attributes']['shortcodeId']['settings']['innerContent']['item']['component']['props']['options'] = $options;

		file_put_contents(
			$runtime_path . 'module.json',
			wp_json_encode( $module_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
		);

		if ( file_exists( $source_path . 'conversion-outline.json' ) ) {
			copy( $source_path . 'conversion-outline.json', $runtime_path . 'conversion-outline.json' );
		}

		update_option( 'igd_divi5_module_sig', $sig, false );

		return $runtime_path;
	}

	public static function forget_options() {
		delete_transient( 'igd_divi5_module_options' );
	}

	private function get_shortcode_options() {
		$cached = get_transient( 'igd_divi5_module_options' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$options = $this->build_shortcode_options();
		set_transient( 'igd_divi5_module_options', $options, DAY_IN_SECONDS );

		return $options;
	}

	private function build_shortcode_options() {
		$options = [
			'' => [
				'label' => __( 'Select Module', 'integrate-google-drive' ),
			],
		];

		// As saved: only ids and titles are needed (resolving modules would read Drive)
		$shortcodes = Shortcode::get_shortcodes( false );

		if ( empty( $shortcodes ) ) {
			return $options;
		}

		foreach ( $shortcodes as $shortcode ) {
			if ( empty( $shortcode['id'] ) ) {
				continue;
			}

			$options[ (string) $shortcode['id'] ] = [
				'label' => sprintf(
					'#%1$s - %2$s',
					$shortcode['id'],
					$shortcode['title'] ?? __( 'Untitled Module', 'integrate-google-drive' )
				),
			];
		}

		return $options;
	}

	public function register_visual_builder_assets() {
		if ( ! class_exists( '\ET\Builder\VisualBuilder\Assets\PackageBuildManager' ) ) {
			return;
		}

		$base_path = plugin_dir_path( __FILE__ );
		$base_url  = plugin_dir_url( __FILE__ );

		if ( file_exists( $base_path . 'scripts/bundle.js' ) ) {
			\ET\Builder\VisualBuilder\Assets\PackageBuildManager::register_package_build(
				[
					'name'    => 'igd-divi-5-builder-bundle',
					'version' => IGD_VERSION,
					'script'  => [
						'src'                => $base_url . 'scripts/bundle.js',
						'deps'               => [
							'divi-module-library',
							'divi-vendor-wp-hooks',
						],
						'enqueue_top_window' => false,
						'enqueue_app_window' => true,
					],
				]
			);
		}

		if ( file_exists( $base_path . 'styles/vb-bundle.css' ) ) {
			\ET\Builder\VisualBuilder\Assets\PackageBuildManager::register_package_build(
				[
					'name'    => 'igd-divi-5-builder-style',
					'version' => IGD_VERSION,
					'style'   => [
						'src'                => $base_url . 'styles/vb-bundle.css',
						'deps'               => [],
						'enqueue_top_window' => false,
						'enqueue_app_window' => true,
					],
				]
			);
		}
	}

	/** Module styles, enqueued by the render callback on pages that show the module. */
	public static function enqueue_frontend_assets() {
		$style = plugin_dir_path( __FILE__ ) . 'styles/bundle.css';

		if ( file_exists( $style ) && ! wp_style_is( 'igd-divi-5-module', 'enqueued' ) ) {
			wp_enqueue_style(
				'igd-divi-5-module',
				plugin_dir_url( __FILE__ ) . 'styles/bundle.css',
				[],
				IGD_VERSION
			);
		}
	}

	public static function render_callback( $attrs ) {
		$id = self::get_attr_value( $attrs, 'shortcodeId' );

		if ( empty( $id ) ) {
			$id = self::get_attr_value( $attrs, 'id' );
		}

		if ( empty( $id ) ) {
			return '';
		}

		self::enqueue_frontend_assets();

		return Shortcode::instance()->render_shortcode( [ 'id' => absint( $id ) ] );
	}

	private static function get_attr_value( $attrs, $key ) {
		if ( empty( $attrs[ $key ] ) ) {
			return '';
		}

		$attr = $attrs[ $key ];

		if ( is_scalar( $attr ) ) {
			return $attr;
		}

		if ( isset( $attr['innerContent']['desktop']['value'] ) ) {
			return $attr['innerContent']['desktop']['value'];
		}

		if ( isset( $attr['desktop']['value'] ) ) {
			return $attr['desktop']['value'];
		}

		if ( isset( $attr['value'] ) ) {
			return $attr['value'];
		}

		return '';
	}

	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
