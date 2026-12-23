<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

class Admin {
    /**
     * @var null
     */
    protected static $instance = null;

    private $pages = [];

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'admin_menu' ] );

        // Sort the Google Drive menu once every page (Freemius' Account included) is added
        add_action( 'admin_menu', [ $this, 'sort_menu' ], PHP_INT_MAX );
        add_action( 'admin_head', [ $this, 'menu_styles' ] );

        add_action( 'admin_init', [ $this, 'init_update' ] );

        // Remove admin notices from plugin pages
        add_action( 'admin_init', [ $this, 'show_review_popup' ] );

        // admin body class
        add_filter( 'admin_body_class', [ $this, 'admin_body_class' ] );

        //Handle custom app authorization
        add_action( 'admin_init', [ $this, 'app_authorization' ] );

        add_action( 'admin_notices', [ $this, 'display_notices' ] );
        add_action( 'admin_notices', [ $this, 'display_backup_announcement' ], 5 );

        // The old Get Started page now lives in the Dashboard.
        // Runs on admin_menu: WordPress rejects unknown pages right after it, before admin_init.
        add_action( 'admin_menu', [ $this, 'redirect_legacy_pages' ], 1 );

        Dashboard::instance();
    }

    /**
     * Send old Get Started links to the Dashboard.
     */
    public function redirect_legacy_pages() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
        $tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
        // phpcs:enable

        $target = '';

        // Pages renamed in 1.7: keep old bookmarks and links working (query args are kept)
        foreach ( self::PAGE_SLUGS as $key => $new ) {
            if ( 'integrate-google-drive-' . str_replace( '_', '-', $key ) === $page ) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $args = array_map( 'sanitize_text_field', wp_unslash( array_diff_key( $_GET, [ 'page' => 1 ] ) ) );
                wp_safe_redirect( self::page_url( $key, $args ) );
                exit;
            }
        }

        // Insights was renamed Analytics in 1.7: the Insights address (in old emails and bookmarks) still works
        if ( isset( self::OLD_PAGE_SLUGS[ $page ] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $args = array_map( 'sanitize_text_field', wp_unslash( array_diff_key( $_GET, [ 'page' => 1 ] ) ) );
            wp_safe_redirect( self::page_url( self::OLD_PAGE_SLUGS[ $page ], $args ) );
            exit;
        }

        if ( 'integrate-google-drive-getting-started' === $page ) {
            $target = 'admin.php?page=integrate-google-drive-dashboard';
        } elseif ( 'integrate-google-drive-settings' === $page ) {
            // Settings tabs that moved to their own pages
            $moved = [
                'privatefolders' => 'admin.php?page=integrate-google-drive-user-folders#setup',
                'statistics'     => 'admin.php?page=' . self::page_slug( 'statistics' ) . '#settings',
                'proofing'       => 'admin.php?page=integrate-google-drive-client-reviews#settings',
            ];
            $target = $moved[ $tab ] ?? '';
        }

        if ( $target ) {
            wp_safe_redirect( admin_url( $target ) );
            exit;
        }
    }

    public function display_notices() {
        // Only show notices to users who can manage options
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Display migration notice if needed
        $this->display_migration_notice();

        // Display account-related notices
        $this->display_account_notices();

        // Display account reconnection notice
        $this->display_account_reconnection_notice();
    }

    /**
     * Announce Backup & Restore (2.1) on every admin page until the user dismisses it.
     */
    public function display_backup_announcement() {

        if ( ! current_user_can( 'manage_options' ) || get_user_meta( get_current_user_id(), 'igd_backup_notice_dismissed', true ) ) {
            return;
        }

        // On a network, Backup & Restore is for network admins on the main site.
        if ( is_multisite() && ( ! is_main_site() || ! is_super_admin() ) ) {
            return;
        }

        if ( ! Helpers::user_can_access( 'backup' ) ) {
            return;
        }

        // Not on the Backup & Restore page itself.
        if ( isset( $_GET['page'] ) && 'integrate-google-drive-backup' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }

        $backup_url = admin_url( 'admin.php?page=integrate-google-drive-backup' );
        $video_url  = 'https://youtu.be/SmnMbB7Ctdw';
        $logo_url   = IGD_ASSETS . '/images/integrate-google-drive-logo.svg';
        $nonce      = wp_create_nonce( 'igd_backup_notice' );

        include trailingslashit( IGD_PATH ) . 'views/notice/backup-announce.php';
    }

    /**
     * Display migration notice if migration is in progress.
     */
    private function display_migration_notice() {

        $migration_status = get_option( 'igd_migration_1_5_1_status' );

        if ( 'run' !== $migration_status && 'running' !== $migration_status ) {
            return;
        }

        ob_start();
        include trailingslashit(IGD_PATH) . 'views/notice/migration-1.5.1.php';
        $notice_html = ob_get_clean();

        igd()->add_notice( 'warning igd-migration-notice warning', $notice_html );
    }

    /**
     * Display lost authorization notice for accounts.
     */
    private function display_account_notices() {

        $accounts = Account::instance()->get_accounts();

        if ( empty( $accounts ) ) {
            return;
        }

        // Prepare common variables
        $icon_url       = esc_url( IGD_ASSETS . '/images/drive.png' );
        $refresh_url    = esc_url( admin_url( 'admin.php?page=integrate-google-drive-settings&tab=accounts' ) );
        $plugin_name    = esc_html__( 'Integrate Google Drive', 'integrate-google-drive' );
        $refresh_text   = esc_html__( 'Reconnect account', 'integrate-google-drive' );
        $alt_text       = esc_attr__( 'Google Drive icon', 'integrate-google-drive' );
        $lost_auth_text = esc_html__( 'lost authorization for account', 'integrate-google-drive' );

        // Display notice for each account with lost authorization
        foreach ( $accounts as $account ) {
            // Skip accounts that don't have lost authorization
            if ( empty( $account['lost'] ) && empty( $account['is_lost'] ) ) {
                continue;
            }

            $email = esc_html( $account['email'] ?? '' );

            $msg = sprintf(
                    '<img src="%1$s" width="32" alt="%2$s" /> <strong>%3$s</strong> %4$s <strong>%5$s</strong>. <a class="button" href="%6$s">%7$s</a>',
                    $icon_url,
                    $alt_text,
                    $plugin_name,
                    $lost_auth_text,
                    $email,
                    $refresh_url,
                    $refresh_text
            );

            igd()->add_notice( 'error igd-lost-auth-notice', $msg );
        }
    }

    /**
     * Display account reconnection notice.
     */
    private function display_account_reconnection_notice() {
        if ( ! get_option( 'igd_account_notice' ) ) {
            return;
        }

        ob_start();
        include IGD_PATH . 'views/notice/account.php';
        $notice_html = ob_get_clean();

        igd()->add_notice( 'info igd-account-notice error', $notice_html );
    }

    public function admin_body_class( $classes ) {
        global $current_screen;

        // Return early if current screen is not available
        if ( ! is_object( $current_screen ) ) {
            return $classes;
        }

        $admin_pages = Admin::instance()->get_pages();

        // Check if current page is one of our admin pages
        if ( in_array( $current_screen->id, $admin_pages, true ) ) {
            $page_key = array_search( $current_screen->id, $admin_pages, true );

            if ( false !== $page_key ) {
                $classes .= ' igd-admin-page igd_' . $page_key . ' ';
            }
        }

        return $classes;
    }

    public function show_review_popup() {
        // Only show popup to users who can manage options
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Check if rating notice is enabled and not in timeout period
        $rating_notice   = get_option( 'igd_rating_notice' );
        $notice_interval = get_transient( 'igd_rating_notice_interval' );

        if ( 'off' === $rating_notice || 'off' === $notice_interval ) {
            return;
        }

        // Add flag to localized data to show review popup
        add_filter( 'igd_localize_data', function ( $data ) {
            $data['showReviewPopup'] = true;

            return $data;
        } );
    }

    public function app_authorization() {
        // Check if this is the authorization callback
        if ( ! isset( $_GET['action'] ) || 'integrate-google-drive-authorization' !== sanitize_key( $_GET['action'] ) ) {
            return;
        }

        // Validate and sanitize the state parameter
        if ( ! isset( $_GET['state'] ) ) {
            wp_safe_redirect( home_url() );
            exit;
        }

        // Decode and validate the redirect URL
        $redirect_url = $this->validate_and_decode_state( sanitize_text_field( wp_unslash( $_GET['state'] ) ) );

        if ( false === $redirect_url ) {
            wp_safe_redirect( home_url() );
            exit;
        }

        // Remove 'action' from query parameters
        unset( $_GET['action'] );

        // Build the final redirect URL with remaining parameters
        $params    = http_build_query( $_GET );
        $final_url = esc_url_raw( $redirect_url . '&' . $params );

        // Execute the redirect
        wp_redirect( $final_url );
        exit;
    }

    /**
     * Validate and decode the state parameter from authorization callback.
     *
     * @param string $encoded_state The base64-encoded state parameter.
     *
     * @return string|false The decoded URL if valid, false otherwise.
     */
    private function validate_and_decode_state( $encoded_state ) {
        // Decode the state parameter
        $state_url = base64_decode( $encoded_state, true );

        if ( false === $state_url ) {
            return false;
        }

        // Validate the URL
        if ( false === filter_var( $state_url, FILTER_VALIDATE_URL ) ) {
            return false;
        }

        // Validate that the URL belongs to the current website domain
        if ( ! $this->is_valid_redirect_domain( $state_url ) ) {
            return false;
        }

        return $state_url;
    }

    /**
     * Check if the redirect URL belongs to the current website domain.
     *
     * @param string $redirect_url The URL to validate.
     *
     * @return bool True if the domain matches, false otherwise.
     */
    private function is_valid_redirect_domain( $redirect_url ) {
        $current_domain  = wp_parse_url( home_url(), PHP_URL_HOST );
        $redirect_domain = wp_parse_url( $redirect_url, PHP_URL_HOST );

        return $current_domain === $redirect_domain;
    }

    public function init_update() {
        // Only run updates if user can manage options
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $updater = Update::instance();

        // Resume independently of igd_version; a failed/batched migration is retried
        // on subsequent administrator requests, even after ordinary upgrades finish.
        $updater->preserve_download_grants();

        if ( $updater->needs_update() ) {
            $updater->perform_updates();
        }

    }

    public function admin_menu() {

        $main_menu_added = false;

        $access_rights = [
                'file_browser' => [
                        'view'          => [ App::class, 'view' ],
                        'title'         => __( 'File Browser - Integrate Google Drive', 'integrate-google-drive' ),
                        'submenu_title' => __( 'File Browser', 'integrate-google-drive' )
                ],

                'shortcode_builder' => [
                        'view'          => [ Shortcode::class, 'view' ],
                        'title'         => __( 'Module Builder - Integrate Google Drive', 'integrate-google-drive' ),
                        'submenu_title' => __( 'Module Builder', 'integrate-google-drive' )
                ],

                'private_files' => [
                        'view'          => [ $this, 'render_private_folders_page' ],
                        'title'         => __( 'User Folders - Integrate Google Drive', 'integrate-google-drive' ),
                        'submenu_title' => __( 'User Folders', 'integrate-google-drive' )
                ],

                'dashboard' => [
                        'view'          => [ Dashboard::instance(), 'render' ],
                        'title'         => __( 'Dashboard - Integrate Google Drive', 'integrate-google-drive' ),
                        'submenu_title' => __( 'Dashboard', 'integrate-google-drive' )
                ],

                'proofing_submissions' => [
                        'view'          => [ $this, 'render_proofing_submissions_page' ],
                        'title'         => __( 'Client Reviews - Integrate Google Drive', 'integrate-google-drive' ),
                        'submenu_title' => __( 'Client Reviews', 'integrate-google-drive' ),
                ],


        ];

        $access_rights = apply_filters( 'igd_admin_menu_pages', $access_rights );

        // Settings page is always added to end
        $access_rights['settings'] = [
                'view'          => [ $this, 'render_settings_page' ],
                'title'         => __( 'Settings - Integrate Google Drive', 'integrate-google-drive' ),
                'submenu_title' => __( 'Settings', 'integrate-google-drive' )
        ];

        foreach ( $access_rights as $access_right => $page_config ) {

            $can_access = Helpers::user_can_access( $access_right );

            if ( $can_access ) {
                if ( ! $main_menu_added ) {
                    $this->pages[ $access_right . '_page' ] = $this->add_main_menu_page( $page_config['title'], $page_config['submenu_title'], $page_config['view'] );
                    $main_menu_added                        = true;
                } else {
                    // Dashboard is listed first in the Google Drive menu
                    $position = 'dashboard' === $access_right ? 0 : 90;

                    $this->pages[ $access_right . '_page' ] = $this->add_submenu_page( $page_config['title'], $page_config['submenu_title'], $page_config['view'], $access_right, $position );
                }
            }

        }

    }

    /**
     * The Google Drive menu, in groups:
     * overview, everyday tools, features that manage people and data, reports, site backups, then setup.
     * A group's first page gets a divider above it.
     */
    const MENU_ORDER = [
        'dashboard'            => 'overview',
        'file_browser'         => 'tools',
        'shortcode_builder'    => 'tools',
        'private_files'        => 'features',
        'proofing_submissions' => 'features',
        'sheet_sync'           => 'features',
        'statistics'           => 'reports',
        'backup'               => 'site',
        'settings'             => 'setup',
        'account'              => 'setup',
    ];

    /**
     * Put the Google Drive submenu in MENU_ORDER. Pages it doesn't list (added by add-ons) go before Settings.
     */
    public function sort_menu() {
        global $submenu;

        $parent = 'integrate-google-drive';

        if ( empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
            return;
        }

        $keys  = array_keys( self::MENU_ORDER );
        $ranks = [];

        foreach ( $keys as $rank => $key ) {
            $ranks[ self::page_slug( $key ) ] = $rank;
        }

        // The top-level page takes the place of the first page the user can open (the File Browser for admins)
        $ranks[ $parent ] = $ranks[ self::page_slug( 'file_browser' ) ];

        foreach ( $this->pages as $page_key => $hook ) {
            $key = substr( $page_key, 0, - 5 ); // "<key>_page"

            if ( isset( self::MENU_ORDER[ $key ] ) && strpos( (string) $hook, 'toplevel_page_' ) === 0 ) {
                $ranks[ $parent ] = array_search( $key, $keys, true );
            }
        }

        $unknown = array_search( 'settings', $keys, true ) - 0.5; // add-on pages: just before Settings
        $items   = [];

        foreach ( array_values( $submenu[ $parent ] ) as $index => $item ) {
            $slug    = $item[2] ?? '';
            $items[] = [ $ranks[ $slug ] ?? $unknown, $index, $item ];
        }

        // Stable: equal ranks keep the order WordPress had
        usort( $items, function ( $a, $b ) {
            return [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ];
        } );

        $sorted     = [];
        $last_group = null;

        foreach ( $items as $entry ) {
            list( $rank, , $item ) = $entry;

            $key   = is_int( $rank ) ? $keys[ $rank ] : '';
            $group = $key ? self::MENU_ORDER[ $key ] : $last_group; // add-on pages join the group before them

            if ( null !== $last_group && $group !== $last_group ) {
                $item[4] = trim( ( $item[4] ?? '' ) . ' igd-menu-group' );
            }

            $last_group = $group;
            $sorted[]   = $item;
        }

        $submenu[ $parent ] = $sorted; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
    }

    /** The dividers between the menu groups, on every admin page (the menu shows everywhere). */
    public function menu_styles() {
        echo '<style>#toplevel_page_integrate-google-drive .wp-submenu li.igd-menu-group{margin-top:6px;padding-top:6px;border-top:1px solid rgba(240,246,252,.1)}#toplevel_page_integrate-google-drive.wp-not-current-submenu .wp-submenu li.igd-menu-group{margin-top:4px;padding-top:4px}</style>';
    }

    private function add_main_menu_page( $title, $submenu_title, $view ) {

        $page = add_menu_page(
                __( 'Integrate Google Drive', 'integrate-google-drive' ),
                __( 'Google Drive', 'integrate-google-drive' ),
                'read',
                'integrate-google-drive',
                $view,
                IGD_ASSETS . '/images/drive.png',
                11
        );

        add_submenu_page( 'integrate-google-drive', $title, $submenu_title, 'read', 'integrate-google-drive' );

        return $page;
    }

    /** Page addresses that differ from their access key (old address => kept as a redirect). */
    const PAGE_SLUGS = [
        'statistics'           => 'analytics',
        'proofing_submissions' => 'client-reviews',
        'private_files'        => 'user-folders',
        'shortcode_builder'    => 'modules',
    ];

    /** Addresses a page had after its first rename (old slug => access key): redirected too. */
    const OLD_PAGE_SLUGS = [
        'integrate-google-drive-insights' => 'statistics',
    ];

    /**
     * The admin page slug for an access key, e.g. 'shortcode_builder' => 'integrate-google-drive-modules'.
     */
    public static function page_slug( $key ) {
        return 'integrate-google-drive-' . ( self::PAGE_SLUGS[ $key ] ?? str_replace( '_', '-', $key ) );
    }

    public static function page_url( $key, $args = [] ) {
        return add_query_arg( $args, admin_url( 'admin.php?page=' . self::page_slug( $key ) ) );
    }

    private function add_submenu_page( $title, $submenu_title, $view, $slug, $priority = 90 ) {
        return add_submenu_page( 'integrate-google-drive', $title, $submenu_title, 'read', self::page_slug( $slug ), $view, $priority );
    }

    public function render_settings_page() { ?>
        <div id="igd-settings"></div>
    <?php }

    public function render_private_folders_page() { ?>
        <div id="igd-private-folders-app"></div>
    <?php }

    public function render_proofing_submissions_page() { ?>
        <div id="proof-selections-view" class="proof-selections-view"></div>
    <?php }

    public function get_pages() {
        return array_filter( $this->pages );
    }

    /**
     * @return Admin|null
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

}

Admin::instance();
