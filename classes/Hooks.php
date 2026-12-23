<?php

namespace IGD;

use IGD\Updates\Migration_1_5_1;

defined( 'ABSPATH' ) || exit();

/**
 * Class Hooks
 *
 * Handles WordPress hooks, filters, and actions for the Integrate Google Drive plugin.
 * Manages authentication, file operations, cron jobs, and various plugin features.
 *
 * @package IGD
 */
class Hooks {
    /**
     * Singleton instance
     *
     * @var Hooks|null
     */
    protected static $instance = null;

    /**
     * Constructor - registers all WordPress hooks and filters
     */
    public function __construct() {

        // Set custom app credentials
        $this->setup_custom_credentials();

        // Handle file operations
        $this->setup_file_operations();

        // IGD render form upload field data
        add_filter( 'igd_render_form_field_data', [ $this, 'render_form_field_data' ], 10, 2 );

        // Handle oAuth authorization
        add_action( 'admin_init', [ $this, 'handle_authorization' ] );

        // Add modules rewrite rules
        add_action( 'init', [ $this, 'add_rewrite_rules' ] );

        // Register query var
        add_filter( 'query_vars', [ $this, 'add_query_vars' ] );

        // Handle migration
        add_action( 'igd_migration_background_process', [ $this, 'run_migration' ] );

        // Add new cron schedules
        add_filter( 'cron_schedules', [ $this, 'cron_schedules' ] );
        add_action( 'init', [ $this, 'init_cron_job' ] );

        // Sync cloud files: only what changed in Google Drive
        add_action( 'igd_sync_interval', [ Helpers::class, 'sync_changes' ] );

        // Cached folder listings: forget them when files are changed through the plugin
        ListingCache::init();

        // Restore sharing permissions
        add_action( 'igd_restore_sharing_interval', [ $this, 'restore_sharing_interval' ] );
    }

    public function restore_sharing_interval() {
        global $wpdb;

        // Get interval setting, fallback to 1 hour if not set
        $interval = Helpers::get_settings( 'restoreManageSharingInterval', 1 );

        if ( 'custom' === $interval ) {
            $interval = intval( Helpers::get_settings( 'customRestoreManageSharingInterval', 1 ) );
        }

        $table = $wpdb->prefix . 'integrate_google_drive_logs';

        // Files shared since the last run (or within the interval the first time)
        $since = get_option( 'igd_restore_sharing_last' );
        $now   = current_time( 'mysql' );
        if ( ! $since ) {
            $since = wp_date( 'Y-m-d H:i:s', current_time( 'timestamp', true ) - max( 1, (int) $interval ) * HOUR_IN_SECONDS );
        }

        $results = $wpdb->get_results(
                $wpdb->prepare(
                        "SELECT DISTINCT file_id, account_id FROM {$table} WHERE type = 'shared' AND created_at BETWEEN %s AND %s",
                        $since, $now
                ),
                ARRAY_A
        );

        update_option( 'igd_restore_sharing_last', $now, false );

        if ( empty( $results ) ) {
            return; // No recent shared files found
        }

        // Group files by account ID
        $accounts_files = [];

        foreach ( $results as $record ) {
            $accounts_files[ $record['account_id'] ][] = $record['file_id'];
        }

        // Sort accounts by account ID for predictable processing order
        ksort( $accounts_files );

        // Process each account's files
        $this->process_shared_files_restoration( $accounts_files );
    }

    /**
     * Process shared files restoration for multiple accounts.
     *
     * @param array $accounts_files Array of files grouped by account ID.
     */
    private function process_shared_files_restoration( $accounts_files ) {
        $api_params = [
                'supportsAllDrives' => true,
        ];

        foreach ( $accounts_files as $account_id => $files ) {
            $this->restore_account_permissions( $account_id, $files, $api_params );
        }
    }

    /**
     * Restore permissions for files in a specific account.
     *
     * @param string $account_id The account ID.
     * @param array $files Array of file IDs.
     * @param array $api_params API parameters.
     */
    private function restore_account_permissions( $account_id, $files, $api_params ) {
        $client = null;

        try {
            $app_instance = App::instance( $account_id );
            $client       = $app_instance->client;
            $drive        = $app_instance->getService();

            $client->setUseBatch( true );
            $batch = new \IGDGoogle_Http_Batch( $client );

            // Queue permission removal for each file
            foreach ( $files as $file_id ) {
                $batch->add( $drive->permissions->delete( $file_id, 'anyoneWithLink', $api_params ), $file_id );
            }

            $batch->execute();

            // Cached copies still say "shared": drop them so the next preview shares again if needed
            Files::delete_ids( $files, $account_id );

        } catch ( \Exception $ex ) {
            error_log(
                    sprintf(
                            'IGD Error: Failed to restore sharing permissions for account %s: %s',
                            esc_attr( $account_id ),
                            esc_attr( $ex->getMessage() )
                    )
            );
        } finally {
            // Later requests in this process must not stay in batch mode after an error
            if ( $client ) {
                $client->setUseBatch( false );
            }
        }
    }

    public function cron_schedules( $schedules ) {
        // Add synchronization schedule
        $schedules = $this->add_sync_schedule( $schedules );

        // Add restore sharing schedule
        $schedules = $this->add_restore_sharing_schedule( $schedules );

        return $schedules;
    }

    private function add_sync_schedule( $schedules ) {
        $auto_sync = Helpers::get_settings( 'autoSync' );

        if ( ! $auto_sync ) {
            return $schedules;
        }

        $interval = Helpers::get_settings( 'syncInterval', '3600' );

        if ( 'custom' === $interval ) {
            $custom_interval = Helpers::get_settings( 'customSyncInterval', 3600 );
            $interval        = intval( $custom_interval );

            // Skip if interval is less than 60 seconds
            if ( $interval < 60 ) {
                return $schedules;
            }
        }

        $schedules['igd_sync_interval'] = [
                'interval' => (int) $interval,
                'display'  => __( 'Integrate Google Drive Synchronize Interval', 'integrate-google-drive' ),
        ];

        return $schedules;
    }

    private function add_restore_sharing_schedule( $schedules ) {
        $restore_permissions = Helpers::get_settings( 'restoreManageSharing' );

        if ( ! $restore_permissions ) {
            return $schedules;
        }

        $interval = Helpers::get_settings( 'restoreManageSharingInterval', 1 );

        if ( 'custom' === $interval ) {
            $custom_interval = Helpers::get_settings( 'customRestoreManageSharingInterval', 1 );
            $interval        = intval( $custom_interval );
        }

        // Convert hours to seconds
        $interval = max( 1, (int) $interval ) * HOUR_IN_SECONDS;

        $schedules['igd_restore_sharing_interval'] = [
                'interval' => $interval,
                'display'  => __( 'Integrate Google Drive Restore Sharing Permissions Interval', 'integrate-google-drive' ),
        ];

        return $schedules;
    }

    public function init_cron_job() {
        // Initialize synchronization hook
        $this->setup_sync_cron();

        // Initialize restore sharing hook
        $this->setup_restore_sharing_cron();
    }

    /**
     * Set up the synchronization cron job.
     */
    private function setup_sync_cron() {
        $auto_sync = Helpers::get_settings( 'autoSync' );
        $sync_hook = 'igd_sync_interval';

        if ( ! $auto_sync ) {
            wp_clear_scheduled_hook( $sync_hook );

            return;
        }

        $interval = Helpers::get_settings( 'syncInterval', '3600' );

        if ( 'custom' === $interval ) {
            $interval = intval( Helpers::get_settings( 'customSyncInterval', 3600 ) );
        }

        $interval = (int) $interval;

        // Validate interval is at least 60 seconds
        if ( $interval < 60 ) {
            wp_clear_scheduled_hook( $sync_hook );

            return;
        }

        $schedules = wp_get_schedules();
        $schedule  = wp_get_schedule( $sync_hook );

        $scheduled_interval = ! empty( $schedules[ $schedule ] ) ? (int) $schedules[ $schedule ]['interval'] : false;

        // If settings changed, clear previous hook
        if ( false !== $scheduled_interval && $scheduled_interval !== $interval ) {
            wp_clear_scheduled_hook( $sync_hook );
        }

        // Schedule if not already scheduled
        if ( ! wp_next_scheduled( $sync_hook ) ) {
            wp_schedule_event( time(), 'igd_sync_interval', $sync_hook );
        }
    }


    /**
     * Set up the restore sharing permissions cron job.
     */
    private function setup_restore_sharing_cron() {
        $restore_permissions = Helpers::get_settings( 'restoreManageSharing' );
        $restore_hook        = 'igd_restore_sharing_interval';

        if ( ! $restore_permissions ) {
            wp_clear_scheduled_hook( $restore_hook );

            return;
        }

        $interval = Helpers::get_settings( 'restoreManageSharingInterval', 1 );

        if ( 'custom' === $interval ) {
            $interval = intval( Helpers::get_settings( 'customRestoreManageSharingInterval', 1 ) );
        }

        // Convert hours to seconds
        $interval = max( 1, (int) $interval ) * HOUR_IN_SECONDS;

        $schedule  = wp_get_schedule( $restore_hook );
        $schedules = wp_get_schedules();

        $scheduled_interval = ! empty( $schedules[ $schedule ] ) ? (int) $schedules[ $schedule ]['interval'] : false;

        // If settings changed, clear previous hook
        if ( false !== $scheduled_interval && $scheduled_interval !== $interval ) {
            wp_clear_scheduled_hook( $restore_hook );
        }

        // Schedule if not already scheduled
        if ( ! wp_next_scheduled( $restore_hook ) ) {
            wp_schedule_event( time(), 'igd_restore_sharing_interval', $restore_hook );
        }


    }


    /**
     * Set up custom Google credentials
     */
    private function setup_custom_credentials() {
        $settings     = Settings::all();
        $clientID     = ! empty( $settings['clientID'] ) ? sanitize_text_field( $settings['clientID'] ) : '';
        $clientSecret = ! empty( $settings['clientSecret'] ) ? sanitize_text_field( $settings['clientSecret'] ) : '';
        $ownApp       = ! empty( $settings['ownApp'] );

        if ( ! empty( $ownApp ) && ! empty( $clientID ) && ! empty( $clientSecret ) ) {
            add_filter( 'igd/client_id', function () use ( $clientID ) {
                return $clientID;
            } );

            add_filter( 'igd/client_secret', function () use ( $clientSecret ) {
                return $clientSecret;
            } );

            add_filter( 'igd/redirect_uri', function () {
                return admin_url( '?action=integrate-google-drive-authorization' );
            } );
        }
    }

    /**
     * Set up file operation handlers
     */
    private function setup_file_operations() {

        // Run before WordPress canonical redirects for subfolder email links.
        add_action( 'template_redirect', [ PdfPreview::class, 'handle_request' ], 0 );
        // Preview image handling: answered on init, before WordPress builds a page for the address
        add_action( 'init', [ $this, 'preview_image' ], 20 );

        // Direct content display
        add_action( 'template_redirect', [ $this, 'direct_content' ] );

        // Secure embed handling
        add_action( 'template_redirect', [ $this, 'secure_embed' ] );

        // Direct download
        add_action( 'template_redirect', [ $this, 'direct_download' ] );

        // Direct stream
        add_action( 'template_redirect', [ $this, 'direct_stream' ] );

        // Update lost account
        add_action( 'igd_lost_authorization_notice', [ $this, 'update_lost_account' ] );

        // Render modules and tables
        add_action( 'template_redirect', [ $this, 'render_module_view' ] );

    }

    /**
     * Run database migrations in batches.
     *
     * Processes migrations incrementally to avoid timeouts on large datasets.
     */
    public function run_migration() {

        $instance = Migration_1_5_1::instance();

        // Work for at most ~20 seconds per run; an unfinished migration continues on the next run
        $deadline = microtime( true ) + 20;

        for ( $batch = 0; $batch < 500 && microtime( true ) < $deadline; $batch ++ ) {
            try {
                $result = $instance->run_batch();
            } catch ( \Throwable $e ) {
                error_log( 'IGD migration stopped: ' . $e->getMessage() );

                return;
            }

            if ( ! empty( $result['completed'] ) ) {
                delete_option( 'igd_migration_1_5_1_status' );

                return;
            }

            usleep( 200000 );
        }

        // Not finished: pick up again shortly
        if ( ! wp_next_scheduled( 'igd_migration_background_process' ) ) {
            wp_schedule_single_event( time() + 30, 'igd_migration_background_process' );
        }
    }

    /**
     * Add rewrite rules for modules and tables.
     *
     * Enables clean URLs for direct module and table access.
     */
    public function add_rewrite_rules() {
        // Register query tags
        add_rewrite_tag( '%igd-modules%', '([0-9]+)' );

        // Module rewrite rule
        add_rewrite_rule(
                '^igd-modules/([0-9]+)/?$',
                'index.php?igd-modules=$matches[1]',
                'top'
        );

    }

    /**
     * Render module view by ID.
     *
     * Creates a fake post and renders the module shortcode.
     */
    public function render_module_view() {
        $module_id = get_query_var( 'igd-modules' );

        if ( ! $module_id ) {
            return;
        }

        $id = esc_attr( $module_id );

        $module = ModuleStore::get_shortcode( $id );

        if ( ! $module ) {
            wp_die( esc_html__( 'Invalid module ID.', 'integrate-google-drive' ), 400 );
        }

        $title = $module['title'] ?? 'IGD Modules';

        // Capture the shortcode output
        ob_start();
        echo do_shortcode( '[integrate_google_drive id="' . $id . '"]' );
        $post_content = ob_get_clean();

        // Create and setup fake post
        $this->setup_fake_post( $post_content, $title, 'igd-modules', $id );
    }

    /**
     * Set up a fake WordPress post for rendering.
     *
     * @param string $post_content The post content (HTML).
     * @param string $title The post title.
     * @param string $post_name The post name/slug.
     * @param int $id The module or table ID.
     */
    private function setup_fake_post( $post_content, $title, $post_name, $id ) {
        global $wp_query, $post;

        // Create the fake post object data
        $fake_post_data = [
                'ID'                => 0,
                'post_author'       => 0,
                'post_date'         => current_time( 'mysql' ),
                'post_date_gmt'     => current_time( 'mysql', 1 ),
                'post_modified'     => current_time( 'mysql' ),
                'post_modified_gmt' => current_time( 'mysql', 1 ),
                'post_content'      => $post_content,
                'post_title'        => $title,
                'post_excerpt'      => '',
                'post_status'       => 'publish',
                'post_type'         => 'page',
                'post_name'         => $post_name,
                'post_parent'       => 0,
                'guid'              => home_url( sprintf( '/?%s=%d', $post_name, $id ) ),
                'menu_order'        => 0,
                'ping_status'       => 'closed',
                'comment_status'    => 'closed',
                'comment_count'     => 0,
                'filter'            => 'raw',
        ];

        // Create WP_Post object
        $post = new \WP_Post( (object) $fake_post_data );

        // Set global WP_Query properties
        $wp_query->post              = $post;
        $wp_query->posts             = [ $post ];
        $wp_query->queried_object    = $post;
        $wp_query->queried_object_id = $post->ID;
        $wp_query->post_count        = 1;
        $wp_query->is_page           = true;
        $wp_query->is_single         = true;
        $wp_query->is_singular       = true;
        $wp_query->is_home           = false;
        $wp_query->is_404            = false;
        $wp_query->max_num_pages     = 1;

        // Set up postdata
        setup_postdata( $post );

        // Optionally remove conflicting filters
        remove_all_filters( 'the_content' );
        remove_all_filters( 'the_excerpt' );
        remove_all_filters( 'the_title' );
    }

    public function update_lost_account( $account_id = null ) {
        if ( ! $account_id ) {
            $account_id = Account::instance()->get_active_account_id();
        }

        $account = Account::instance()->get_accounts( $account_id );

        if ( empty( $account ) ) {
            return;
        }

        $account['lost'] = true;

        Account::instance()->update_account( $account );
    }

    public function direct_download() {
        if ( get_query_var( 'igd_download' ) ) {
            Ajax::instance()->download();
        }
    }

    public function direct_stream() {
        if ( get_query_var( 'igd_stream' ) ) {
            Ajax::instance()->stream_content();
        }
    }

    /**
     * Add query variables for plugin functionality.
     *
     * @param array $vars Existing query variables.
     *
     * @return array Updated query variables.
     */
    public function add_query_vars( $vars ) {
        $new_vars = [
                'igd_preview_image',
                'igd_preview',
                'igd_download',
                'igd_stream',
                'direct_file',
                'secure_embed',
                'igd-modules',
                'igd-tables',
        ];

        return array_merge( $vars, $new_vars );
    }

    /**
     * Serve the thumbnail of a Drive file that the visitor's browser can't load from Google itself.
     *
     * A gallery page can ask for hundreds of these, so the common cases cost as little as possible:
     * a thumbnail already saved on disk is sent without touching the database or Google Drive, and a
     * file that could not be found is remembered for a while instead of being looked up on every view.
     * It runs on `init`, before WordPress builds the page the address would otherwise show.
     */
    public function preview_image() {

        if ( empty( $_GET['igd_preview_image'] ) || headers_sent() ) {
            return;
        }

        // Saved thumbnails and remembered misses are answered first (plugin.php already tried this
        // while the plugin loaded; this covers a thumbnail saved since, and sites that load it differently).
        PreviewImage::serve_saved();

        $request = PreviewImage::request();

        if ( ! $request ) {
            $this->preview_image_error( 400, 'File ID is required.', DAY_IN_SECONDS );
        }

        $id             = $request['id'];
        $account_id     = $request['account_id'];
        $attributes     = $request['attributes'];
        $cache_dir      = $request['cache_dir'];
        $thumbnail_path = $request['thumbnail_path'];
        $miss_path      = $request['miss_path'];

        try {
            // 3. Look the file up: the plugin's own table first, Google Drive only when it isn't there
            $app  = App::instance( $account_id );
            $file = $app->get_file_by_id( $id );

            if ( ! $file ) {
                $this->preview_image_missing( $miss_path, 404 === App::$last_lookup_error );
            }

            $last_modified = ! empty( $file['updated'] ) ? (int) strtotime( $file['updated'] ) : 0;

            // The saved thumbnail still matches the file: keep serving it
            if ( is_file( $thumbnail_path ) && filesize( $thumbnail_path ) > 0 && $last_modified && filemtime( $thumbnail_path ) === $last_modified ) {
                // Rewriting the times restarts the "checked within a day" clock
                touch( $thumbnail_path, $last_modified );
                clearstatcache( true, $thumbnail_path );
                $this->preview_image_send( $thumbnail_path );
            }

            // 4. Get the thumbnail from Google. One try, short timeout: a slow answer must not hold a PHP worker.
            $client = $app->client;

            if ( ! is_object( $client ) || ! method_exists( $client, 'getAuth' ) ) {
                $this->preview_image_missing( $miss_path, false );
            }

            $client->setClassConfig( 'IGDGoogle_Task_Runner', 'retries', 0 );

            // Google's own thumbnail link for the file comes first (it is in the file's details and works for
            // every kind of account). It expires after some hours, so a failed one is renewed once. The
            // older address by file ID is the last resort.
            $fetch = function ( $url ) use ( $client ) {
                // The library forgets these after each request, so they are set for every one
                $client->getIo()->setOptions( [
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_CONNECTTIMEOUT => 5,
                        CURLOPT_TIMEOUT        => 15,
                ] );

                $response = $client->getAuth()->authenticatedRequest( new \IGDGoogle_Http_Request( $url, 'GET' ) );
                $headers  = (array) $response->getResponseHeaders();

                return [
                        'code' => (int) $response->getResponseHttpCode(),
                        'type' => (string) ( $headers['content-type'] ?? '' ),
                        'body' => (string) $response->getResponseBody(),
                ];
            };

            $is_image = function ( $result ) {
                return 200 === $result['code'] && false !== strpos( $result['type'], 'image' ) && '' !== $result['body'];
            };

            $sized_link = function ( $file ) use ( $attributes ) {
                $link = is_array( $file ) && ! empty( $file['thumbnailLink'] ) ? (string) $file['thumbnailLink'] : '';

                return false !== strpos( $link, 'googleusercontent.com' ) ? preg_replace( '/=s\d+$/', $attributes, $link ) : '';
            };

            $result = [ 'code' => 0, 'type' => '', 'body' => '' ];
            $gone   = false;
            $link   = $sized_link( $file );

            if ( $link ) {
                $result = $fetch( $link );
            }

            if ( ! $is_image( $result ) ) {
                // Ask Drive for the file again: a fresh thumbnail link, or the news that the file is gone
                $fresh = $app->get_file_by_id( $id, true );

                if ( ! $fresh ) {
                    $gone = 404 === App::$last_lookup_error;

                    if ( ! $gone ) {
                        $this->preview_image_missing( $miss_path, false );
                    }
                } else {
                    $file          = $fresh;
                    $last_modified = ! empty( $file['updated'] ) ? (int) strtotime( $file['updated'] ) : $last_modified;
                    $fresh_link    = $sized_link( $file );

                    if ( $fresh_link && $fresh_link !== $link ) {
                        $result = $fetch( $fresh_link );
                    }

                    if ( ! $is_image( $result ) ) {
                        $result = $fetch( "https://lh3.google.com/u/0/d/{$id}{$attributes}" );
                    }
                }
            }

            if ( $gone || ! $is_image( $result ) ) {
                // Google is busy or refused: try again soon. Anything else: this file has no thumbnail.
                $this->preview_image_missing( $miss_path, $gone || ! in_array( $result['code'], [ 0, 401, 403, 429, 500, 502, 503 ], true ) );
            }

            $body         = $result['body'];
            $content_type = $result['type'];

            // Save it for the next visitors (written whole, so nobody is served half a file)
            $saved = false;

            if ( wp_mkdir_p( $cache_dir ) ) {
                $temp = $thumbnail_path . '.' . wp_generate_password( 8, false ) . '.tmp';

                if ( false !== @file_put_contents( $temp, $body ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    if ( $last_modified ) {
                        @touch( $temp, $last_modified ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    }

                    $saved = @rename( $temp, $thumbnail_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

                    if ( ! $saved ) {
                        @unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    }
                }
            }

            if ( $saved ) {
                @unlink( $miss_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $this->preview_image_send( $thumbnail_path );
            }

            // The folder can't be written (full disk, file limit): still show the picture
            $this->preview_image_send( '', $body, $content_type, $last_modified );

        } catch ( \Throwable $e ) {
            Helpers::debug_log( 'Preview image: ' . $e->getMessage() );

            // Google could not be reached or took too long: say so briefly, and don't ask again for a moment
            $this->preview_image_missing( $miss_path, false );
        }
    }

    /**
     * Remember that a thumbnail could not be made, then answer.
     *
     * @param string $miss_path Marker file for this Drive file.
     * @param bool   $gone      True when the file does not exist (kept for an hour); false when Google
     *                          could not answer just now (kept for two minutes).
     */
    private function preview_image_missing( $miss_path, $gone ) {
        $ttl    = $gone ? HOUR_IN_SECONDS : 2 * MINUTE_IN_SECONDS;
        $status = $gone ? 404 : 503;

        if ( wp_mkdir_p( dirname( $miss_path ) ) ) {
            @file_put_contents( $miss_path, $status . ':' . ( time() + $ttl ), LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }

        $this->preview_image_error( $status, $gone ? 'File not found.' : 'Google Drive is busy. Please try again shortly.', $gone ? 600 : 120 );
    }

    private function preview_image_error( $status, $message, $max_age ) {
        PreviewImage::error( $status, $message, $max_age );
    }

    private function preview_image_send( $path, $body = '', $content_type = '', $last_modified = 0 ) {
        PreviewImage::send( $path, $body, $content_type, $last_modified );
    }

    public function handle_authorization() {

        if ( empty( $_GET['action'] ) ) {
            return;
        }

        if ( 'authorization' == sanitize_key( $_GET['action'] ) ) {
            $client = Client::instance();

            $account = $client->create_access_token();

            if ( is_wp_error( $account ) ) {
                $payload = [
                    'status'  => 'error',
                    'code'    => $account->get_error_code(),
                    'message' => $account->get_error_message(),
                ];
            } else {
                $payload = [
                    'status'  => 'success',
                    'scope'   => ! empty( $account['scope'] ) ? $account['scope'] : 'entire_drive',
                    'account' => array_intersect_key( $account, array_flip( [ 'id', 'name', 'email', 'photo', 'storage', 'scope', 'lost', 'specific_folders' ] ) ),
                ];
            }

            ?>

            <script type="text/javascript">
                (function () {
                    var payload = <?php echo wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                    var opener = window.opener;

                    // The connect wizard is waiting: hand it the result.
                    try {
                        if (opener && typeof opener.igdConnectWizardResult === 'function') {
                            opener.igdConnectWizardResult(payload);
                            window.close();
                            return;
                        }
                    } catch (e) {}

                    // Older screens: reload the opener as before.
                    if (payload.status === 'success' && opener) {
                        var url = new URL(opener.parent.location.href);
                        url.searchParams.set('account_id', payload.account.id || '');
                        url.searchParams.set('scope', payload.scope);
                        opener.parent.location.href = url.toString();
                    }

                    window.close();
                })();
            </script>
            <?php

            exit();
        }
    }

    public function direct_content() {
        if ( get_query_var( 'direct_file' ) ) {

            ob_start();
            include trailingslashit( IGD_PATH ) . 'views/direct-preview.php';
            echo ob_get_clean();

            exit();
        }
    }

    public function secure_embed() {

        // Check if the query variable 'secure_embed' is set
        if ( ! get_query_var( 'secure_embed' ) ) {
            return;
        }

        // Validate the referer to ensure the request originates from your website
        $referer  = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
        $home_url = esc_url_raw( home_url() );

        // Deny access if the referer is not from your website
        if ( strpos( $referer, $home_url ) !== 0 ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to access this page directly.', 'integrate-google-drive' ), 403 );
        }

        // Validate nonce for security
        $nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'igd' ) ) {
            wp_die( esc_html__( 'Invalid embed URL.', 'integrate-google-drive' ), 400 );
        }

        // Ensure 'secure_embed' and 'id' parameters are provided
        $secure_embed    = sanitize_text_field( $_REQUEST['secure_embed'] ?? '' );
        $encoded_file_id = sanitize_text_field( $_REQUEST['id'] ?? '' );
        if ( empty( $secure_embed ) || empty( $encoded_file_id ) ) {
            wp_die( esc_html__( 'Invalid embed URL.', 'integrate-google-drive' ), 400 );
        }

        // Decode and validate the file ID and account ID
        $file_id            = base64_decode( $encoded_file_id, true );
        $encoded_account_id = sanitize_text_field( $_REQUEST['account_id'] ?? '' );
        $account_id         = ! empty( $encoded_account_id ) ? base64_decode( $encoded_account_id, true ) : '';

        if ( ! $file_id ) {
            wp_die( esc_html__( 'Invalid embed URL.', 'integrate-google-drive' ), 400 );
        }

        // Retrieve the file and check permissions
        $file        = App::instance( $account_id )->get_file_by_id( $file_id );
        $permissions = Permissions::instance( $account_id );

        if ( ! $permissions->has_permission( $file ) ) {
            $permissions->set_permission( $file );
        }

        // Redirect to the secure embed URL
        $redirect_url = "https://drive.google.com/file/d/{$file_id}/preview";
        wp_redirect( esc_url_raw( $redirect_url ) );

        exit();
    }

    public function render_form_field_data( $data, $as_html ) {
        $uploaded_files = ! is_array( $data ) ? json_decode( $data, 1 ) : $data;

        if ( empty( $uploaded_files ) ) {
            return $data;
        }

        $file_count = count( $uploaded_files );

        // Render TEXT only
        if ( ! $as_html ) {
            $formatted_value =
                    // translators: %d: number of files
                    sprintf( _n( '%d file uploaded to Google Drive', '%d files uploaded to Google Drive', $file_count, 'integrate-google-drive' ), $file_count );

            $formatted_value .= "\r\n";

            foreach ( $uploaded_files as $file ) {
                $view_link       = sprintf( 'https://drive.google.com/file/d/%1$s/view', $file['id'] );
                $formatted_value .= $file['name'] . " - (" . $view_link . "), \r\n";
            }

            return $formatted_value;
        }

        $heading_text = sprintf(
                // translators: %d: number of files
                _n(
                        '%d file uploaded to Google Drive',
                        '%d files uploaded to Google Drive',
                        $file_count,
                        'integrate-google-drive'
                ),
                $file_count
        );

        // Render HTML
        ob_start();

        echo '<h3 style="margin-bottom: 15px;">' . esc_html( $heading_text ) . '</h3>';

        foreach ( $uploaded_files as $file ) {

            $file_url = sprintf( 'https://drive.google.com/file/d/%1$s/view', $file['id'] );

            ?>
            <div style="display: block; margin-bottom: 5px;font-weight: 600;">
                <?php echo esc_html( $file['name'] ); ?> -
                <a style="text-decoration: none;font-weight: 400;"
                   href="<?php echo esc_url_raw( $file_url ); ?>"
                   target="_blank"><?php echo esc_url_raw( $file_url ); ?></a>
            </div>
        <?php }

        //Remove any newlines
        return trim( preg_replace( '/\s+/', ' ', ob_get_clean() ) );
    }

    /**
     * @return Hooks|null
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

}
