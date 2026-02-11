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
		} elseif ( ! empty( Helpers::get_settings( 'mediaLibraryFolders', [] ) ) ) {

			add_filter( 'pre_get_posts', function ( $query ) {

				// Check if we are performing a WooCommerce import to avoid modifying the attachment query
				if ( defined( 'DOING_AJAX' ) && DOING_AJAX && isset( $_POST['action'] ) && $_POST['action'] === 'woocommerce_do_ajax_product_import' ) {
					return $query;
				}

				// Ensure we're only targeting 'attachment' post type
				if ( ! isset( $query->query_vars['post_type'] ) || $query->query_vars['post_type'] !== 'attachment' ) {
					return $query;
				}

				// Meta query to include media without '_igd_media_folder_id' or with '_igd_media_replace_id'
				$meta_query[] = [
					'relation' => 'OR',
					[
						'key'     => '_igd_media_folder_id',
						'compare' => 'NOT EXISTS',
					],
					[
						'key'     => '_igd_media_replace_id',
						'compare' => 'EXISTS',
					],
				];

				$query->set( 'meta_query', $meta_query );

				return $query;

			} );
		}

		// Load EDD integration
		if ( $this->is_active( 'edd' ) ) {
			EDD::instance();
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

			// Elementor
			if ( $this->is_active( 'elementor' ) || $this->is_active( 'elementor-form' ) || $this->is_active( 'metform' ) ) {
				Elementor::instance();
			}

			// Load WPForms integration
			if ( $this->is_active( 'wpforms' ) && defined( 'WPFORMS_VERSION' ) ) {
				new WPForms();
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
				new NinjaForms();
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
			if ( in_array( $hook, [ 'toplevel_page_wpcf7', 'contact_page_wpcf7-new' ] ) ) {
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

	/**
	 * Check if integration is active
	 *
	 * @param $key
	 *
	 * @return bool
	 */
	public function is_active( $key ) {

		$integrations = Helpers::get_settings( 'integrations', [
			'classic-editor',
			'gutenberg-editor',
			'elementor',
			'cf7',
		] );

		return in_array( $key, $integrations );
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;
	}

}