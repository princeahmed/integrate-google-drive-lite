<?php

/**
 * Plugin Name: Integrate Google Drive
 * Plugin URI:  https://softlabbd.com/integrate-google-drive
 * Description: Seamless Google Drive integration for WordPress, allowing you to embed, share, play, and download documents and media files directly from Google Drive to your WordPress site.
 * Version:     2.1.3
 * Requires at least: 6.2
 * Tested up to: 7.1.5
 * Requires PHP: 7.4
 * Author:      SoftLab
 * Author URI:  https://softlabbd.com/
 * Text Domain: integrate-google-drive
 * Domain Path: /languages/
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 *
 * @package IGD
 */
use IGD\Main;
defined( 'ABSPATH' ) || exit;
/*
 * Thumbnails already saved on this site are answered right here, before the rest of the plugins,
 * the theme and "init" load. Anything not saved yet continues to the full handler (IGD\Hooks::preview_image).
 */
if ( !empty( $_GET['igd_preview_image'] ) ) {
    if ( !class_exists( 'IGD\\PreviewImage', false ) ) {
        require_once __DIR__ . '/classes/PreviewImage.php';
    }
    \IGD\PreviewImage::serve_saved();
}
if ( function_exists( 'igd_fs' ) ) {
    igd_fs()->set_basename( false, __FILE__ );
} else {
    // DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE `function_exists` CALL ABOVE TO PROPERLY WORK.
    if ( !function_exists( 'igd_fs' ) ) {
        // Create a helper function for easy SDK access.
        function igd_fs() {
            global $igd_fs;
            if ( !isset( $igd_fs ) ) {
                // Include Freemius SDK.
                require_once dirname( __FILE__ ) . '/freemius/start.php';
                $igd_fs = fs_dynamic_init( array(
                    'id'               => '9618',
                    'slug'             => 'integrate-google-drive',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_eb27e7eaa4f2692b385aec28288f2',
                    'is_premium'       => false,
                    'is_org_compliant' => true,
                    'premium_suffix'   => '(PRO)',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'trial'            => array(
                        'days'               => 7,
                        'is_require_payment' => false,
                    ),
                    'menu'             => array(
                        'slug'       => 'integrate-google-drive',
                        'first-path' => 'admin.php?page=integrate-google-drive-dashboard',
                        'contact'    => false,
                        'support'    => false,
                    ),
                    'is_live'          => true,
                ) );
            }
            return $igd_fs;
        }

        // Init Freemius.
        igd_fs();
        // Signal that SDK was initiated.
        do_action( 'igd_fs_loaded' );
    }
    /** Plugin version */
    define( 'IGD_VERSION', '2.1.3' );
    /** Plugin file */
    define( 'IGD_FILE', __FILE__ );
    /** Plugin paths */
    define( 'IGD_PATH', trailingslashit( plugin_dir_path( IGD_FILE ) ) );
    define( 'IGD_URL', trailingslashit( plugin_dir_url( IGD_FILE ) ) );
    define( 'IGD_INCLUDES', IGD_PATH . 'includes/' );
    define( 'IGD_ASSETS', IGD_URL . 'assets' );
    /**
     * Load autoloader.
     */
    require_once trailingslashit( IGD_PATH ) . 'vendor/autoload.php';
    /**
     * Global helper.
     */
    if ( !function_exists( 'igd' ) ) {
        function igd() : Main {
            return Main::instance();
        }

    }
    igd();
}