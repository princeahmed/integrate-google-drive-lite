<?php

namespace IGD;

use IGD\Integrations\ACF;
use IGD\Integrations\CF7;
use IGD\Integrations\Divi\Divi;
use IGD\Integrations\Dokan;
use IGD\Integrations\EDD;
use IGD\Integrations\Elementor\Elementor;
use IGD\Integrations\FluentForms;
use IGD\Integrations\FormidableForms;
use IGD\Integrations\GravityForms;
use IGD\Integrations\Gutenberg\Gutenberg;
use IGD\Integrations\MediaLibrary\MediaLibrary;
use IGD\Integrations\NinjaForms;
use IGD\Integrations\TinyMCE;
use IGD\Integrations\Tutor;
use IGD\Integrations\Woocommerce\WooCommerceDownloads;
use IGD\Integrations\Woocommerce\WooCommerceUploads;
use IGD\Integrations\WPForms;

defined( 'ABSPATH' ) || exit;

class Integrations {

	private static $instance = null;

	public function __construct() {

		add_filter( 'igd_should_enqueue_admin_scripts', [ $this, 'maybe_enqueue_admin_scripts' ], 10, 2 );

		// Tell the Integrations settings which plugins/themes are actually installed
		add_filter( 'igd_localize_data', [ $this, 'localize_availability' ], 10, 2 );

		// Classic editor
		if ( $this->is_active( 'classic-editor' ) ) {
			TinyMCE::instance();
		}

		// Block editor
		if ( $this->is_active( 'gutenberg-editor' ) ) {
			Gutenberg::instance();
		}

		// Divi
		if ( $this->is_active( 'divi' ) ) {
			Divi::instance();
		}

		// Media Library Integration
		if ( $this->is_active( 'media-library' ) ) {
			MediaLibrary::instance();
		}

		// Load EDD integration (only with Easy Digital Downloads installed)
		if ( $this->is_active( 'edd' ) ) {
			add_action( 'plugins_loaded', function () {
				if ( function_exists( 'EDD' ) || class_exists( 'Easy_Digital_Downloads' ) ) {
					EDD::instance();
				}
			} );
		}

		// Load WooCommerce integration
		if ( $this->is_active( 'woocommerce' ) ) {

			add_action( 'woocommerce_loaded', function () {
				$is_download_active = Helpers::get_settings( 'wooCommerceDownload', true );
				$is_upload_active   = Helpers::get_settings( 'wooCommerceUpload', false );

				$is_dokan_download_active = $this->is_active( 'dokan' ) && Helpers::get_settings( 'dokanDownload', true );
				$is_dokan_upload_active   = $this->is_active( 'dokan' ) && Helpers::get_settings( 'dokanUpload', false );

				if ( $is_download_active || $is_dokan_download_active ) {
					WooCommerceDownloads::instance();
				}

				if ( $is_upload_active || $is_dokan_upload_active ) {
					WooCommerceUploads::instance();
				}

			} );
		}

		// Load Dokan integration
		if ( $this->is_active( 'dokan' ) ) {
			add_action( 'dokan_loaded', function () {
				Dokan::instance();
			} );

		}


		// Tutor LMS
		if ( $this->is_active( 'tutor' ) ) {
			add_action( 'tutor_loaded', function () {
				Tutor::instance();
			} );
		}

		add_action( 'plugins_loaded', function () {

			// Load CF7 integration
			if ( $this->is_active( 'cf7' ) && defined( 'WPCF7_VERSION' ) && version_compare( WPCF7_VERSION, '5.0', '>=' ) ) {
				CF7::instance();
			}

			// Elementor (only with Elementor installed)
			if ( ( $this->is_active( 'elementor' ) || $this->is_active( 'elementor-form' ) || $this->is_active( 'metform' ) )
			     && ( defined( 'ELEMENTOR_VERSION' ) || did_action( 'elementor/loaded' ) ) ) {
				Elementor::instance();
			}

			// Load WPForms integration
			if ( $this->is_active( 'wpforms' ) && defined( 'WPFORMS_VERSION' ) ) {
				// The field extends WPForms_Field, which WPForms may not have loaded yet (it isn't on
				// some admin-ajax requests, which then ended in a fatal error). Wait for it if needed.
				$load_wpforms = function () {
					if ( class_exists( '\WPForms_Field' ) && class_exists( WPForms::class ) ) {
						new WPForms();
					}
				};

				if ( class_exists( '\WPForms_Field', false ) ) {
					$load_wpforms();
				} else {
					add_action( 'wpforms_loaded', $load_wpforms );
				}
			}

			// Load Gravity Forms integration
			if ( $this->is_active( 'gravityforms' ) && class_exists( 'GFAddOn' ) ) {
				new GravityForms();
			}

			// Load Fluent Forms integration
			if ( $this->is_active( 'fluentforms' ) && defined( 'FLUENTFORM' ) ) {
				new FluentForms();
			}

			// Load Formidable Forms integration
			if ( $this->is_active( 'formidableforms' ) && function_exists( 'load_formidable_forms' ) ) {
				new FormidableForms();
			}

			// Load Ninja Forms integration
			if ( $this->is_active( 'ninjaforms' ) && function_exists( 'ninja_forms_three_table_exists' ) ) {
				// Loading the file registers the field; Ninja Forms creates the field object itself.
				// (Creating one here ran its translated settings before init, which WordPress warns about.)
				class_exists( NinjaForms::class );
			}

			// Load ACF integration
			if ( $this->is_active( 'acf' ) && class_exists( 'ACF' ) ) {
				add_action( 'acf/include_field_types', function () {
					ACF::instance();
				} );
			}

		} );

	}

	public function maybe_enqueue_admin_scripts( $should_enqueue, $hook ) {

		if ( $this->is_active( 'gutenberg-editor' ) ) {
			if ( Helpers::is_block_editor() ) {
				return true;
			}
		}

		if ( $this->is_active( 'elementor' ) ) {
			if ( Helpers::is_elementor_editor() ) {
				return true;
			}
		}

		if ( $this->is_active( 'divi' ) ) {
			if ( Helpers::is_divi_builder() ) {
				return true;
			}
		}

		if ( $this->is_active( 'cf7' ) ) {
			// The hook of "Add new" holds the translated menu name (contact_page_… in English only), so match the page too
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

			if ( in_array( $hook, [ 'toplevel_page_wpcf7', 'contact_page_wpcf7-new' ], true ) || in_array( $page, [ 'wpcf7', 'wpcf7-new' ], true ) ) {
				return true;
			}
		}

		//if current screen is related to WooCommerce products, orders, or settings
		if ( $this->is_active( 'woocommerce' ) ) {
			if ( Helpers::is_woocommerce_screen() ) {
				return true;
			}
		}

		if ( $this->is_active( 'fluentforms' ) ) {
			if ( 'toplevel_page_fluent_forms' === $hook ) {
				return true;
			}
		}

		if ( $this->is_active( 'gravityforms' ) ) {
			if ( 'toplevel_page_gf_edit_forms' === $hook ) {
				return true;
			}
		}

		//if acf is active and current screen is related to post editing or creation
		if ( $this->is_active( 'acf' ) ) {
			if ( in_array( $hook, [ 'post.php', 'post-new.php' ] ) ) {
				return true;
			}
		}


		return $should_enqueue;

	}

	public function localize_availability( $data, $hook = '' ) {
		if ( is_admin() && current_user_can( 'manage_options' ) ) {
			$data['integrationsAvailable'] = self::availability();
		}

		return $data;
	}

	/**
	 * Which integrations have their plugin or theme installed and active here.
	 */
	public static function availability() {
		$theme  = function_exists( 'wp_get_theme' ) ? wp_get_theme() : null;
		$parent = $theme ? strtolower( (string) ( $theme->get_template() ?: '' ) ) : '';

		return [
			'media-library'    => true,
			'classic-editor'   => true,
			'gutenberg-editor' => true,
			'elementor'        => defined( 'ELEMENTOR_VERSION' ),
			'elementor-form'   => defined( 'ELEMENTOR_PRO_VERSION' ),
			'metform'          => defined( 'METFORM_VERSION' ) || class_exists( '\\MetForm\\Plugin' ),
			'divi'             => defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_BUILDER_PLUGIN_VERSION' ) || in_array( $parent, [ 'divi', 'extra' ], true ),
			'woocommerce'      => class_exists( 'WooCommerce' ),
			'dokan'            => function_exists( 'dokan' ) || class_exists( 'WeDevs_Dokan' ),
			'edd'              => function_exists( 'EDD' ) || class_exists( 'Easy_Digital_Downloads' ),
			'tutor'            => function_exists( 'tutor' ) || defined( 'TUTOR_VERSION' ),
			'acf'              => class_exists( 'ACF' ),
			'cf7'              => defined( 'WPCF7_VERSION' ),
			'wpforms'          => defined( 'WPFORMS_VERSION' ),
			'gravityforms'     => class_exists( 'GFForms' ),
			'fluentforms'      => defined( 'FLUENTFORM' ),
			'formidableforms'  => function_exists( 'load_formidable_forms' ),
			'ninjaforms'       => class_exists( 'Ninja_Forms' ),
		];
	}

	/**
	 * Check if integration is active
	 *
	 * @param $key
	 *
	 * @return bool
	 */
	public
	function is_active(
		$key
	) {

		$integrations = Helpers::get_settings( 'integrations', [
			'classic-editor',
			'gutenberg-editor',
			'elementor',
			'cf7',
		] );

		return in_array( $key, $integrations );
	}

	public
	static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;
	}

}