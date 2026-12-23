<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;
/**
 * Class Shortcode
 *
 * Handles rendering of various shortcode modules (browser, gallery, media, etc).
 * Manages permissions, access control, authentication, and module-specific logic.
 *
 * @package IGD
 */
class Shortcode {
    /**
     * Singleton instance
     *
     * @var Shortcode|null
     */
    protected static $instance = null;

    /**
     * Current module type (browser, gallery, media, etc)
     *
     * @var string|null
     */
    protected $type = null;

    /**
     * Shortcode configuration data
     *
     * @var array
     */
    protected $data;

    /**
     * Static reference to current shortcode
     *
     * @var mixed
     */
    protected static $current_shortcode;

    /**
     * Post id to use while resolving dynamic fields in AJAX previews.
     *
     * @var int
     */
    protected static $context_post_id = 0;

    /**
     * Current user object (when logged in)
     *
     * @var \WP_User|null
     */
    protected $current_user = null;

    /**
     * Constructor - registers shortcode
     */
    public function __construct() {
        add_shortcode( 'integrate_google_drive', [$this, 'render_shortcode'] );
    }

    /**
     * Render the shortcode output.
     *
     * @param array $atts Shortcode attributes (id or data).
     * @param mixed $data Optional shortcode data (if passed directly).
     *
     * @return string|bool|null The rendered HTML output or null if no data.
     */
    public function render_shortcode( $atts = [], $data = null ) {
        $inline_context = !empty( $data ) || !empty( $atts['data'] );
        $this->fetch_data( $atts, $data );
        // Return early if shortcode data is not found
        if ( empty( $this->data ) ) {
            return null;
        }
        // Check if shortcode is enabled
        if ( !empty( $this->data['status'] ) && $this->data['status'] === 'off' ) {
            return null;
        }
        // Set up security and current user
        $this->setup_nonce();
        $this->setup_current_user();
        // Enqueue frontend scripts
        $this->enqueue_scripts();
        // Check access permissions and display appropriate screen if needed
        $access_screen = $this->get_access_screen();
        if ( !is_null( $access_screen ) ) {
            return $access_screen;
        }
        // Handle async loading
        $async_loading = Helpers::get_settings( 'asyncLoading' );
        if ( $async_loading && !$inline_context && !empty( $this->data['id'] ) && !wp_doing_ajax() ) {
            ob_start();
            ?>
            <div class="igd igd-async"
                 data-shortcode-id="<?php 
            echo esc_attr( $this->data['id'] );
            ?>"
                 data-nonce="<?php 
            echo ( !empty( $this->data['nonce'] ) ? esc_attr( $this->data['nonce'] ) : '' );
            ?>"
            >
                <div class="igd-spinner spinner-large"></div>
            </div>
            <?php 
            return ob_get_clean();
        }
        // Preserve server-side integration configuration before rendering transforms folders.
        if ( $inline_context ) {
            $this->data['ajaxContext'] = Access::issue_context( $this->data );
        }
        // Apply module configuration and render
        $this->apply_module_configuration();
        // Client Reviews options for the picking screen
        if ( class_exists( '\\IGD\\ClientReviews' ) && ('review' === $this->type || 'gallery' === $this->type && !empty( $this->data['photoProof'] )) ) {
            $this->data['proofOptions'] = [
                'enableTags'   => (bool) ClientReviews::setting( 'reviewEnableTags' ),
                'showSummary'  => (bool) ClientReviews::setting( 'proofShowSummary' ),
                'requireLabel' => (bool) ClientReviews::setting( 'proofRequireLabel' ),
                'allowChanges' => (bool) ClientReviews::setting( 'proofAllowChanges' ),
                'requireEmail' => (bool) ClientReviews::setting( 'proofRequireEmail' ),
                'sendCopy'     => (bool) ClientReviews::setting( 'proofSendClientCopy' ),
                'reviewTags'   => array_values( (array) ClientReviews::setting( 'reviewTags' ) ),
                'email'        => ( $this->get_user_email() ?: '' ),
                'name'         => ( $this->current_user ? $this->current_user->display_name : '' ),
            ];
        }
        return $this->generate_html();
    }

    /**
     * Fetch shortcode data from attributes or database.
     *
     * @param array $atts Shortcode attributes.
     * @param mixed $data Optional pre-provided data.
     */
    public function fetch_data( $atts, $data ) {
        // Use provided data or retrieve from attributes
        if ( empty( $data ) ) {
            $data = $this->get_data_from_attributes( $atts );
        }
        //if nonce is passed, unset it
        if ( !empty( $data['nonce'] ) ) {
            unset($data['nonce']);
        }
        $this->type = $data['type'] ?? '';
        $this->data = $data;
    }

    /**
     * Set up security measures like nonce and current user.
     */
    public function setup_nonce() {
        if ( !is_user_logged_in() ) {
            $this->data['nonce'] = wp_create_nonce( 'igd-shortcode-nonce' );
        }
    }

    public function setup_current_user() {
        if ( is_user_logged_in() ) {
            $this->current_user = wp_get_current_user();
        } else {
            $this->current_user = false;
        }
    }

    /**
     * Get access denial or login screen if needed.
     *
     * @return string|null The access screen HTML or null if access granted.
     */
    public function get_access_screen() {
        // Check user permissions
        if ( $this->check_user_has_permission() ) {
            return null;
            // Access granted
        }
        // Display login screen for non-logged-in users
        if ( !$this->current_user && (!isset( $this->data['displayLogin'] ) || !empty( $this->data['displayLogin'] )) ) {
            return $this->get_login_screen();
        }
        // Display access denied message
        if ( !isset( $this->data['showAccessDeniedMessage'] ) || !empty( $this->data['showAccessDeniedMessage'] ) ) {
            return $this->get_access_denied_message();
        }
        return '';
        // Access denied even when the denial message is hidden.
    }

    public function get_user_assigned_files() {
        return [];
        $allowed_types = [
            'browser',
            'uploader',
            'gallery',
            'media',
            'search',
            'slider',
            'embed',
            'list',
            'review'
        ];
        if ( !in_array( $this->type, $allowed_types, true ) ) {
            return [];
        }
        $all_folders = !empty( $this->data['allFolders'] );
        $private_folders = !empty( $this->data['privateFolders'] );
        // Only apply logic for private folders
        if ( $all_folders || !$private_folders ) {
            return $this->data['folders'] ?? [];
        }
        // Private folders require login
        if ( !$this->current_user ) {
            return [];
        }
        $user_id = $this->current_user->ID;
        $folders = get_user_meta( $user_id, 'igd_folders', true );
        // Filter uploader folders to directories only
        if ( 'uploader' === $this->type && !empty( $folders ) ) {
            $folders = array_values( array_filter( (array) $folders, function ( $folder ) {
                return Helpers::is_dir( $folder );
            } ) );
        }
        /**
         * Auto-create private folder if enabled
         * Do not auto-create folders for form uploader
         */
        if ( empty( $folders ) && !empty( $this->data['createPrivateFolder'] ) && empty( $this->data['isFormUploader'] ) ) {
            $folders = PrivateFolders::instance()->create_user_folder( $user_id, $this->data );
        }
        /*
         * Prepare user folders data
         */
        $user_files = [];
        foreach ( (array) $folders as $folder ) {
            if ( empty( $folder['id'] ) || empty( $folder['accountId'] ) ) {
                continue;
            }
            $user_files[] = App::instance( $folder['accountId'] )->get_file_by_id( $folder['id'] );
        }
        return array_values( $user_files );
    }

    /**
     * Extract shortcode data from attributes.
     *
     * @param array $atts Shortcode attributes.
     *
     * @return array|null The decoded/retrieved shortcode data.
     */
    public function get_data_from_attributes( $atts ) {
        // Check for encoded data attribute
        if ( !empty( $atts['data'] ) ) {
            if ( !is_string( $atts['data'] ) ) {
                return null;
            }
            $data = json_decode( base64_decode( $atts['data'], true ), true );
            if ( !is_array( $data ) ) {
                return null;
            }
            // Editors without module-builder access cannot mint arbitrary account grants.
            if ( current_user_can( 'manage_options' ) || Helpers::user_can_access( 'shortcode_builder' ) ) {
                return $data;
            }
            return ( !empty( $data['id'] ) && is_scalar( $data['id'] ) && ctype_digit( (string) $data['id'] ) ? self::get_shortcode_data( $data['id'] ) : null );
        }
        // Check for shortcode ID attribute
        if ( empty( $atts['id'] ) ) {
            return null;
        }
        $id = intval( $atts['id'] );
        if ( $id <= 0 ) {
            return null;
        }
        // Fetch shortcode configuration from database
        $shortcode = $this->get_shortcode( $id );
        if ( empty( $shortcode ) || !is_array( $shortcode['config'] ) ) {
            return null;
        }
        // The module's own ID, whatever its saved settings say: a module saved only once has no ID in
        // its settings, and a duplicated one has the original's. Visitors' requests (uploads, browsing)
        // are checked against the module with this ID.
        $config = $shortcode['config'];
        $config['id'] = (int) $shortcode['id'];
        return $config;
    }

    /**
     * Get the access denied message HTML.
     *
     * @return string The HTML markup for access denied message.
     */
    public function get_access_denied_message() {
        ob_start();
        include trailingslashit( IGD_PATH ) . 'templates/shortcode/access-denied.php';
        return ob_get_clean();
    }

    public function get_login_screen() {
        ob_start();
        include trailingslashit( IGD_PATH ) . 'templates/shortcode/login.php';
        return ob_get_clean();
    }

    private function get_password_protected_screen() {
        ob_start();
        include_once trailingslashit( IGD_PATH ) . 'templates/shortcode/password-protected.php';
        return ob_get_clean();
    }

    private function get_email_required_screen() {
        ob_start();
        include_once trailingslashit( IGD_PATH ) . 'templates/shortcode/email-required.php';
        return ob_get_clean();
    }

    /**
     * Check if module requires email verification.
     *
     * @return bool True if email verification is required.
     */
    private function requires_email_verification() {
        $is_proof = 'review' === $this->type || 'gallery' === $this->type && !empty( $this->data['photoProof'] );
        if ( !$is_proof ) {
            return false;
        }
        // Client Reviews can let guests start without the email screen
        if ( class_exists( '\\IGD\\ClientReviews' ) && !ClientReviews::setting( 'proofRequireEmail' ) ) {
            return false;
        }
        return true;
    }

    private function get_user_email() {
        if ( $this->current_user ) {
            return $this->current_user->user_email;
        }
        if ( !empty( $_COOKIE['igd_user_email'] ) && is_string( $_COOKIE['igd_user_email'] ) ) {
            return sanitize_email( $_COOKIE['igd_user_email'] );
        }
        return null;
    }

    private function fetch_user_selection( $user_email ) {
        return Proofing::instance()->get_user_selection( $this->data['id'], $_GET['selection_id'] ?? null );
    }

    /**
     * Set file manipulation permissions based on user roles and shortcode configuration.
     *
     * @return void
     */
    public function set_permissions() {
        // Preview
        $this->data['preview'] = (!isset( $this->data['preview'] ) || !empty( $this->data['preview'] )) && $this->check_permission( 'preview' );
        // Download
        $this->data['download'] = (!isset( $this->data['download'] ) || !empty( $this->data['download'] )) && $this->check_permission( 'download' );
        // Delete
        $this->data['canDelete'] = !empty( $this->data['canDelete'] ) && $this->check_permission( 'canDelete' );
        // Rename
        $this->data['rename'] = !empty( $this->data['rename'] ) && $this->check_permission( 'rename' );
        // Upload
        // Older builders saved upload=false for every module. Dedicated uploaders
        // have no upload toggle; only browser modules use it to disable uploads.
        $this->data['upload'] = ('uploader' === $this->type || !empty( $this->data['upload'] ) || !isset( $this->data['upload'] ) && !empty( $this->data['isFormUploader'] )) && $this->check_permission( 'upload' );
        // New Folder
        $this->data['newFolder'] = !empty( $this->data['newFolder'] ) && $this->check_permission( 'newFolder' );
        // moveCopy
        $this->data['moveCopy'] = !empty( $this->data['moveCopy'] ) && $this->check_permission( 'moveCopy' );
        // Share
        $this->data['allowShare'] = !empty( $this->data['allowShare'] ) && $this->check_permission( 'allowShare' );
        // Search
        $this->data['allowSearch'] = ('search' == $this->type || !empty( $this->data['allowSearch'] )) && $this->check_permission( 'allowSearch' );
        // Create
        $this->data['createDoc'] = !empty( $this->data['createDoc'] ) && $this->check_permission( 'createDoc' );
        // Edit
        $this->data['edit'] = !empty( $this->data['edit'] ) && $this->check_permission( 'edit' );
        // Direct Link
        $this->data['copyLink'] = !empty( $this->data['copyLink'] ) && $this->check_permission( 'copyLink' );
        // Details
        $this->data['details'] = !empty( $this->data['details'] ) && $this->check_permission( 'details' );
        // Details
        $this->data['comment'] = !empty( $this->data['comment'] ) && $this->check_permission( 'comment' );
        // photoProof
        $this->data['photoProof'] = (!empty( $this->data['photoProof'] ) || 'review' == $this->type) && $this->check_permission( 'photoProof' );
    }

    /**
     * Check if user has specific permission.
     *
     * @param string $permission_type The permission type to check.
     *
     * @return bool True if user has permission, false otherwise.
     */
    public function check_permission( $permission_type ) {
        $type_user_key_map = [
            'preview'     => 'previewUsers',
            'download'    => 'downloadUsers',
            'upload'      => 'uploadUsers',
            'allowShare'  => 'shareUsers',
            'createDoc'   => 'createDocumentUsers',
            'edit'        => 'editUsers',
            'copyLink'    => 'copyLinkUsers',
            'details'     => 'detailsUsers',
            'allowSearch' => 'searchUsers',
            'canDelete'   => 'deleteUsers',
            'rename'      => 'renameUsers',
            'moveCopy'    => 'moveCopyUsers',
            'newFolder'   => 'newFolderUsers',
            'comment'     => 'commentUsers',
            'photoProof'  => 'photoProofUsers',
        ];
        $user_key = $type_user_key_map[$permission_type] ?? null;
        $users = ( $user_key && isset( $this->data[$user_key] ) ? $this->data[$user_key] : ['everyone'] );
        // No users defined means everyone has permission
        if ( empty( $users ) ) {
            return true;
        }
        // Everyone has permission by default
        if ( in_array( 'everyone', $users, true ) ) {
            return true;
        }
        // Check if current user has permission
        if ( !$this->current_user ) {
            return false;
        }
        // Check if user's role matches
        if ( !empty( array_intersect( $this->current_user->roles, $users ) ) ) {
            return true;
        }
        // Check if current user ID is in allowed list
        if ( in_array( $this->current_user->ID, $users, true ) ) {
            return true;
        }
        return false;
    }

    public function get_initial_search_term() {
        if ( !empty( $this->data['allowSearch'] ) && !empty( $this->data['initialSearchTerm'] ) && strpos( $this->data['initialSearchTerm'], '%' ) !== false ) {
            $search_template = $this->data['initialSearchTerm'];
            $tag_args = [
                'name' => $search_template,
            ];
            // Add user data
            if ( NameTemplates::contains_tags( 'user', $search_template ) ) {
                if ( $this->current_user ) {
                    $tag_args['user'] = get_userdata( get_current_user_id() );
                }
            }
            // Add the current post to the args
            if ( NameTemplates::contains_tags( 'post', $search_template ) ) {
                global $post;
                if ( !empty( $post ) ) {
                    $tag_args['post'] = $post;
                    // if post is a product get the product
                    if ( $post->post_type == 'product' ) {
                        $product = wc_get_product( $post->ID );
                        if ( !empty( $product ) ) {
                            $tag_args['wc_product'] = $product;
                        }
                    }
                }
            }
            $this->data['initialSearchTerm'] = NameTemplates::replace_template_tags( $tag_args );
        }
    }

    public function process_files() {
        // Check ACF dynamic field files
        if ( !empty( $this->data['acfDynamicFiles'] ) ) {
            $this->data['folders'] = ( !empty( $this->data['acfFieldKey'] ) ? array_values( $this->get_acf_dynamic_field_files( $this->data['acfFieldKey'] ) ) : [] );
        }
        // Set private folders
        if ( !empty( $this->data['privateFolders'] ) ) {
            $this->data['folders'] = $this->get_user_assigned_files();
        }
        // Check if uploader module and selected folder is enabled
        if ( 'uploader' == $this->type && !empty( $this->data['uploadFolderSelection'] ) ) {
            if ( empty( $this->data['folders'] ) ) {
                $this->data['folders'] = array_values( (array) ($this->data['uploadFolders'] ?? []) );
            }
        }
        // First, we check if the 'type' is one of the specified values and 'folders' is not empty.
        if ( !in_array( $this->type, [
            'browser',
            'gallery',
            'media',
            'slider',
            'embed',
            'list',
            'review'
        ] ) || empty( $this->data['folders'] ) ) {
            return;
        }
        // Process based on whether there is a single folder or multiple.
        $is_single_folder = 'list' != $this->type && count( $this->data['folders'] ) == 1 && Helpers::is_dir( reset( $this->data['folders'] ) );
        if ( $is_single_folder ) {
            $this->process_single_folder();
        } else {
            //$this->get_files_from_server();
        }
        // If the type is 'slider' and the user can use premium code, process the files accordingly.
        if ( $this->type == 'slider' ) {
            $this->get_slider_files();
        }
        // If merge folderFiles is enabled get the files from the folders.
        if ( in_array( $this->type, [
            'browser',
            'gallery',
            'embed',
            'media',
            'slider',
            'review',
            'list'
        ] ) && !empty( $this->data['folderFiles'] ) ) {
            $files = [];
            // File List: the files of a picked folder follow the module's sort, as they do in the other modules.
            // Lists saved without a sort keep the order Drive returns (name, A to Z).
            $list_sort = ( 'list' === $this->type && !empty( $this->data['sort']['sortBy'] ) ? $this->data['sort'] : [] );
            foreach ( $this->data['folders'] as $item ) {
                if ( Helpers::is_dir( $item ) ) {
                    // Merge files from folder into $files array if it's a directory.
                    $children = ( !empty( $this->data['mergeSubFolders'] ) ? Helpers::get_all_child_files( $item ) : Helpers::get_child_items( $item ) );
                    if ( $list_sort && !empty( $children ) ) {
                        $children = Helpers::sort_files( $children, $list_sort );
                    }
                    $files = array_merge( $files, (array) $children );
                } else {
                    // Otherwise, just add the single file.
                    $files[] = $item;
                }
            }
            $this->data['folders'] = array_values( $files );
        }
        // File List: "Sort selected files too" sorts the whole list, picked files included.
        // Off (as in lists made before this setting), picked files keep the order from the Source step.
        // Sorted before the limit below, so "newest first" with a limit keeps the newest files.
        if ( 'list' === $this->type && !empty( $this->data['initialFilesSorting'] ) && !empty( $this->data['sort']['sortBy'] ) ) {
            $this->data['folders'] = Helpers::sort_files( $this->data['folders'], $this->data['sort'] );
        }
        // Apply file number limit
        if ( isset( $this->data['fileNumbers'] ) && $this->data['fileNumbers'] > 0 && count( $this->data['folders'] ) > $this->data['fileNumbers'] ) {
            $this->data['folders'] = array_slice( $this->data['folders'], 0, $this->data['fileNumbers'] );
        }
    }

    public function process_single_folder() {
        $folder = reset( $this->data['folders'] );
        $this->data['initParentFolder'] = $folder;
        if ( is_array( $folder ) ) {
            $args = [
                'folder'  => $folder,
                'filters' => ( !empty( $this->data['filters'] ) ? $this->data['filters'] : [] ),
            ];
            if ( !empty( $this->data['sort'] ) ) {
                $args['sort'] = $this->data['sort'];
            }
            // Fetch files
            $account_id = ( !empty( $folder['accountId'] ) ? $folder['accountId'] : '' );
            $files_data = App::instance( $account_id )->get_files( $args );
            if ( isset( $files_data['files'] ) ) {
                $this->data['folders'] = array_values( $files_data['files'] );
            }
        }
    }

    public function get_files_from_server() {
        $folders = $this->data['folders'] ?? [];
        if ( empty( $folders ) || !is_array( $folders ) ) {
            return;
        }
        // Collect valid folder IDs for cache key
        $folder_ids = array_values( array_filter( array_map( fn( $folder ) => ( is_array( $folder ) && !empty( $folder['id'] ) ? $folder['id'] : null ), $folders ) ) );
        if ( empty( $folder_ids ) ) {
            return;
        }
        $cache_key = 'igd_latest_fetch_' . md5( maybe_serialize( $folder_ids ) );
        /*
         * ------------------------------------------------------------------
         * Fetch from Google Drive (cache miss)
         * ------------------------------------------------------------------
         */
        if ( !get_transient( $cache_key ) ) {
            set_transient( $cache_key, true, 2 * HOUR_IN_SECONDS );
            $first_folder = reset( $folders );
            $account_id = $first_folder['accountId'] ?? Account::instance()->get_active_account_id();
            $app = App::instance( $account_id );
            $client = $app->client;
            $service = $app->getService();
            $client->setUseBatch( true );
            $batch = new \IGDGoogle_Http_Batch($client);
            foreach ( $folders as $key => $folder ) {
                if ( empty( $folder['id'] ) ) {
                    unset($folders[$key]);
                    continue;
                }
                try {
                    $request = ( !empty( $folder['shared-drives'] ) ? $service->drives->get( $folder['id'], [
                        'fields' => '*',
                    ] ) : $service->files->get( $folder['id'], [
                        'supportsAllDrives' => true,
                        'fields'            => $app->file_fields,
                    ] ) );
                    $batch->add( $request, (string) $key );
                } catch ( \Exception $e ) {
                    error_log( 'IGD SDK ERROR (Request): ' . $e->getMessage() );
                }
            }
            try {
                $batch_result = $batch->execute();
            } catch ( \Exception $e ) {
                error_log( 'IGD SDK ERROR (Batch Execute): ' . $e->getMessage() );
                $client->setUseBatch( false );
                return;
            }
            $client->setUseBatch( false );
            $removed_ids = [];
            foreach ( $batch_result as $key => $file ) {
                $index = (int) str_replace( 'response-', '', $key );
                $folder_id = $folders[$index]['id'] ?? null;
                // Invalid / failed response
                if ( empty( $file ) || empty( $file->getId() ) || $file instanceof \IGDGoogle_Service_Exception || $file instanceof \IGDGoogle_Exception ) {
                    if ( $folder_id ) {
                        $removed_ids[] = $folder_id;
                    }
                    unset($folders[$index]);
                    continue;
                }
                // Normalize response
                $file = ( $file instanceof \IGDGoogle_Service_Drive_DriveList ? Helpers::drive_map( $file, $account_id ) : Helpers::file_map( $file, $account_id ) );
                Files::add_file( $file );
                $folders[$index] = $file;
            }
            // Cleanup removed files
            if ( !empty( $removed_ids ) ) {
                foreach ( $removed_ids as $removed_id ) {
                    Files::delete( [
                        'id' => $removed_id,
                    ], ['%s'] );
                }
                $this->data['folders'] = array_values( $folders );
                // update the shortcode folders in db
                $raw_data = $this->get_shortcode( $this->data['id'] );
                $raw_data['config']['folders'] = $this->data['folders'];
                self::update_shortcode( $raw_data );
            }
            /*
             * ------------------------------------------------------------------
             * Load from cache
             * ------------------------------------------------------------------
             */
        } else {
            foreach ( $folders as $key => $file ) {
                if ( empty( $file['id'] ) || empty( $file['accountId'] ) ) {
                    unset($folders[$key]);
                    continue;
                }
                $fetched = App::instance( $file['accountId'] )->get_file_by_id( $file['id'] );
                if ( empty( $fetched ) || !is_array( $fetched ) ) {
                    unset($folders[$key]);
                    continue;
                }
                $folders[$key] = $fetched;
            }
            $this->data['folders'] = array_values( $folders );
        }
        /*
         * ------------------------------------------------------------------
         * Final normalization
         * ------------------------------------------------------------------
         */
        // Apply file number limit
        if ( isset( $this->data['fileNumbers'] ) && $this->data['fileNumbers'] > 0 && count( $this->data['folders'] ) > $this->data['fileNumbers'] ) {
            $this->data['folders'] = array_slice( $this->data['folders'], 0, $this->data['fileNumbers'] );
        }
        // Initial sorting
        if ( !empty( $this->data['initialFilesSorting'] ) ) {
            $this->data['folders'] = Helpers::sort_files( $this->data['folders'], $this->data['sort'] ?? [] );
        }
        // Ensure clean numeric indexes for JS
        $this->data['folders'] = array_values( $this->data['folders'] );
    }

    private function get_acf_dynamic_field_files( $field_key ) {
        if ( empty( $field_key ) ) {
            return [];
        }
        $post_id = self::get_context_post_id();
        $files = $this->get_acf_dynamic_field_value( $field_key, $post_id );
        $files = $this->decode_acf_dynamic_field_files( $files );
        if ( empty( $files ) ) {
            return [];
        }
        $files = array_filter( $files, 'is_array' );
        return array_values( array_map( [$this, 'normalize_acf_dynamic_file'], $files ) );
    }

    private function get_acf_dynamic_field_value( $field_key, $post_id ) {
        $files = null;
        if ( function_exists( 'get_field' ) ) {
            $files = ( $post_id ? get_field( $field_key, $post_id ) : get_field( $field_key ) );
        }
        if ( empty( $files ) && $post_id ) {
            $files = get_post_meta( $post_id, $field_key, true );
        }
        return $files;
    }

    private function decode_acf_dynamic_field_files( $files ) {
        if ( is_string( $files ) ) {
            $decoded = json_decode( wp_unslash( $files ), true );
            if ( is_array( $decoded ) ) {
                return $decoded;
            }
        }
        return ( is_array( $files ) ? $files : [] );
    }

    private function normalize_acf_dynamic_file( $file ) {
        if ( isset( $file['account_id'] ) && empty( $file['accountId'] ) ) {
            $file['accountId'] = $file['account_id'];
        }
        if ( isset( $file['view_link'] ) && empty( $file['webViewLink'] ) ) {
            $file['webViewLink'] = $file['view_link'];
        }
        if ( isset( $file['icon_link'] ) && empty( $file['iconLink'] ) ) {
            $file['iconLink'] = $file['icon_link'];
        }
        if ( isset( $file['thumbnail_link'] ) && empty( $file['thumbnailLink'] ) ) {
            $file['thumbnailLink'] = $file['thumbnail_link'];
        }
        if ( !empty( $file['id'] ) ) {
            $file['download_link'] = $this->build_acf_dynamic_download_link( $file );
            $file['preview_link'] = PdfPreview::get_link( $file );
        }
        return $file;
    }

    private function build_acf_dynamic_download_link( $file ) {
        $args = [
            'igd_download' => 1,
            'accountId'    => $file['accountId'] ?? '',
            'ignore_limit' => 1,
            'nonce'        => wp_create_nonce( ( is_user_logged_in() ? 'igd' : 'igd-shortcode-nonce' ) ),
            'shortcodeId'  => $this->data['ajaxContext'] ?? $this->data['id'] ?? '',
        ];
        if ( $this->is_acf_dynamic_folder( $file ) ) {
            $args['file_ids'] = base64_encode( wp_json_encode( [$file['id']] ) );
        } else {
            $args['id'] = $file['id'];
        }
        return add_query_arg( $args, home_url( '/' ) );
    }

    private function is_acf_dynamic_folder( $file ) {
        $type = $file['type'] ?? $file['mimeType'] ?? '';
        $target_type = $file['shortcutDetails']['targetMimeType'] ?? '';
        return 'application/vnd.google-apps.folder' === $type || 'application/vnd.google-apps.folder' === $target_type;
    }

    private function get_slider_files() {
        $files = [];
        foreach ( $this->data['folders'] as $key => $folder ) {
            if ( Helpers::is_dir( $folder ) ) {
                // Merge files from folder into $files array if it's a directory.
                $files = array_merge( $files, Helpers::get_all_child_files( $folder ) );
            } else {
                // Otherwise, just add the single file.
                $files[] = $folder;
            }
        }
        // Filter the $files array to exclude directories and files without 'thumbnailLink'.
        $filtered_files = array_filter( $files, function ( $file ) {
            return !Helpers::is_dir( $file ) && !empty( $file['thumbnailLink'] );
        } );
        // Merge and re-index the folders with the filtered files.
        $this->data['folders'] = array_values( $filtered_files );
    }

    public function set_filters() {
        $filters = [
            'fileNumbers'           => $this->data['fileNumbers'] ?? 0,
            'allowExtensions'       => ( !empty( $this->data['allowExtensions'] ) ? str_replace( ' ', '', $this->data['allowExtensions'] ) : '' ),
            'allowAllExtensions'    => $this->data['allowAllExtensions'] ?? false,
            'allowExceptExtensions' => ( !empty( $this->data['allowExceptExtensions'] ) ? str_replace( ' ', '', $this->data['allowExceptExtensions'] ) : '' ),
            'allowNames'            => $this->data['allowNames'] ?? '',
            'allowAllNames'         => $this->data['allowAllNames'] ?? '',
            'allowExceptNames'      => $this->data['allowExceptNames'] ?? '',
            'nameFilterOptions'     => $this->data['nameFilterOptions'] ?? ['files'],
            'showFiles'             => $this->data['showFiles'] ?? true,
            'showFolders'           => $this->data['showFolders'] ?? true,
        ];
        if ( 'search' != $this->type ) {
            //$filters['showFolders'] = $this->data['showFolders'] ?? true;
        }
        if ( 'gallery' == $this->type ) {
            $filters['isGallery'] = true;
        }
        if ( 'media' == $this->type ) {
            $filters['isMedia'] = true;
        }
        $this->data['filters'] = $filters;
    }

    public function check_filters() {
        if ( in_array( $this->type, [
            'browser',
            'gallery',
            'media',
            'slider',
            'review',
            'list',
            'embed'
        ] ) && !empty( $this->data['folders'] ) ) {
            $this->data['folders'] = array_values( Helpers::filter_files( $this->data['folders'], $this->data['filters'] ) );
        }
    }

    public function set_notifications() {
        $type = $this->type;
        $data = $this->data;
        // Determine if default notifications should be enabled
        $enable_default = ($type === 'review' || $type === 'gallery' && !empty( $data['photoProof'] )) && !isset( $data['enableNotification'] );
        // Exit early if notifications are disabled
        if ( !$enable_default && empty( $data['enableNotification'] ) ) {
            return;
        }
        // Assign default or provided notification values
        $this->data['notifications'] = [
            'downloadNotification'        => $data['downloadNotification'] ?? true,
            'proofNotification'           => $data['proofNotification'] ?? true,
            'uploadNotification'          => $data['uploadNotification'] ?? true,
            'deleteNotification'          => $data['deleteNotification'] ?? true,
            'playNotification'            => $data['playNotification'] ?? $type === 'media',
            'searchNotification'          => $data['searchNotification'] ?? $type === 'search',
            'viewNotification'            => $data['viewNotification'] ?? true,
            'notificationEmail'           => $data['notificationEmail'] ?? '%admin_email%',
            'skipCurrentUserNotification' => $data['skipCurrentUserNotification'] ?? true,
        ];
    }

    // Set active account
    public function set_account() {
        $this->data['accounts'] = Account::instance()->get_accounts();
        $this->data['account'] = Account::instance()->get_active_account();
        if ( empty( $this->data['allFolders'] ) && !empty( $this->data['folders'] ) ) {
            $folder = reset( $this->data['folders'] );
            $this->data['account'] = Account::instance()->get_accounts( $folder['accountId'] );
        }
        // Visitors see the account switcher only in "Everything in my Drive" mode. Otherwise
        // they don't need the Google account's name, email, photo or storage, so keep those private.
        if ( empty( $this->data['allFolders'] ) && !current_user_can( 'manage_options' ) ) {
            $public = function ( $account ) {
                return ( is_array( $account ) ? array_intersect_key( $account, array_flip( [
                    'id',
                    'root_id',
                    'scope',
                    'lost'
                ] ) ) : $account );
            };
            $this->data['accounts'] = ( is_array( $this->data['accounts'] ) ? array_map( $public, $this->data['accounts'] ) : $this->data['accounts'] );
            $this->data['account'] = $public( $this->data['account'] );
        }
    }

    public function generate_html() {
        $width = ( !empty( $this->data['moduleWidth'] ) ? $this->data['moduleWidth'] : '100%' );
        $height = ( !empty( $this->data['moduleHeight'] ) ? $this->data['moduleHeight'] : '' );
        switch ( $this->type ) {
            case 'embed':
                $html = sprintf( '<div class="igd igd-shortcode-wrap igd-shortcode-embed">%s</div>', Embeds::get_embed_content( $this->data ) );
                break;
            default:
                ob_start();
                ?>
                <div class="igd igd-shortcode-wrap igd-shortcode-<?php 
                echo esc_attr( $this->type );
                ?>"
                     data-shortcode-data="<?php 
                echo esc_attr( base64_encode( json_encode( $this->data ) ) );
                ?>"
                     style="--module-width: <?php 
                echo esc_attr( $width );
                ?>; --module-height: <?php 
                echo esc_attr( $height );
                ?>;"
                ></div>
                <?php 
                $html = ob_get_clean();
                break;
        }
        return $html;
    }

    /**
     * Check if current logged-in user has permission to view.
     *
     * @return bool True if user has permission, false otherwise.
     */
    public function check_user_has_permission() {
        /*
         * 1. Private folders require login
         */
        if ( !empty( $this->data['privateFolders'] ) && !is_user_logged_in() ) {
            return false;
        }
        $display_for = $this->data['displayFor'] ?? 'everyone';
        /*
         * 2. Everyone
         */
        if ( 'everyone' === $display_for ) {
            return true;
        }
        /*
         * 3. Logged-in users only
         */
        if ( 'loggedIn' !== $display_for || !is_user_logged_in() || !$this->current_user ) {
            return false;
        }
        $display_users = $this->data['displayUsers'] ?? [];
        $display_except = $this->data['displayExcept'] ?? [];
        $display_everyone = filter_var( $this->data['displayEveryone'] ?? false, FILTER_VALIDATE_BOOLEAN );
        $user_id = $this->current_user->ID;
        $user_roles = $this->current_user->roles;
        // Separate roles from IDs
        $allowed_roles = array_filter( $display_users, 'is_string' );
        $except_roles = array_filter( $display_except, 'is_string' );
        /*
         * 4. Display for everyone except specific users / roles
         */
        if ( $display_everyone ) {
            // Excluded by user ID
            if ( in_array( $user_id, $display_except, true ) ) {
                return false;
            }
            // Excluded by role
            if ( !empty( array_intersect( $user_roles, $except_roles ) ) ) {
                return false;
            }
            return true;
        }
        /*
         * 5. Explicit allow rules
         */
        $is_allowed = in_array( 'everyone', $allowed_roles, true ) || in_array( $user_id, $display_users, true ) || !empty( array_intersect( $user_roles, $allowed_roles ) );
        /*
         * 6. No restrictions → allow
         */
        if ( empty( $display_users ) && !$display_everyone ) {
            $is_allowed = true;
        }
        if ( !$is_allowed ) {
            return false;
        }
        return true;
    }

    public function enqueue_scripts() {
        do_action( 'igd_shortcode_scripts', $this->data, $this->current_user );
        wp_enqueue_style( 'igd-frontend' );
        wp_enqueue_script( 'igd-frontend' );
    }

    /**
     * Apply module configuration settings.
     *
     * @return void
     */
    public function apply_module_configuration() {
        if ( is_null( $this->current_user ) ) {
            $this->setup_current_user();
        }
        $this->set_permissions();
        $this->get_initial_search_term();
        $this->set_notifications();
        $this->process_files();
        // Filter files if necessary.
        $this->set_filters();
        $this->check_filters();
        $this->set_account();
        // Sheet tables: the rows to show, read from the spreadsheet (cached, refreshed when it changes)
        if ( 'table' === $this->type ) {
            $this->data['table'] = ( class_exists( '\\IGD\\Sheets\\Tables' ) && igd_fs()->can_use_premium_code__premium_only() ? Sheets\Tables::instance()->for_module( $this->data ) : [
                'error'  => __( 'Sheet tables need Integrate Google Drive PRO.', 'integrate-google-drive' ),
                'reason' => 'pro',
            ] );
            // Visitors only get what they need: the table and its display settings
            unset($this->data['accounts']);
        }
    }

    /**
     * @return Shortcode|null
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function view() {
        ?>
        <div id="igd-shortcode-builder"></div>
    <?php 
    }

    /***---- Shortcode Data Methods ----***/
    public static function get_shortcode_data( $shortcode_id, $apply_configuration = false ) {
        $data = [];
        $shortcode = Shortcode::get_shortcode( $shortcode_id );
        if ( !empty( $shortcode ) ) {
            $data = $shortcode['config'];
            $data['id'] = $shortcode['id'];
            // Applying configuration can fetch/create folders: only do so when explicitly requested.
            if ( $apply_configuration ) {
                $instance = new self();
                $instance->type = $data['type'] ?? $shortcode['type'];
                $instance->data = $data;
                $instance->apply_module_configuration();
                $data = $instance->data;
            }
        }
        return $data;
    }

    public static function set_current_shortcode( $shortcode_id ) {
        $shortcode_data = self::get_shortcode_data( $shortcode_id );
        self::$current_shortcode = $shortcode_data;
    }

    public static function set_request_context( $data ) {
        self::$current_shortcode = $data;
    }

    public static function get_current_shortcode() {
        return self::$current_shortcode;
    }

    public static function set_context_post_id( $post_id ) {
        self::$context_post_id = absint( $post_id );
    }

    public static function get_context_post_id() {
        if ( !empty( self::$context_post_id ) ) {
            return self::$context_post_id;
        }
        $post_id = get_the_ID();
        return ( $post_id ? absint( $post_id ) : 0 );
    }

    /** Resolve access and source folders without running a listing or trusting request data. */
    public static function get_authorized_config( $data ) {
        if ( !is_array( $data ) || empty( $data ) || ($data['status'] ?? '') === 'off' ) {
            return false;
        }
        $module = new self();
        $module->fetch_data( [], $data );
        $module->setup_current_user();
        if ( !$module->check_user_has_permission() || Restrictions::instance()->should_password_protected( $data ) ) {
            return false;
        }
        $module->set_permissions();
        if ( !empty( $data['privateFolders'] ) ) {
            $folders = get_user_meta( get_current_user_id(), 'igd_folders', true );
            if ( empty( $folders ) && !empty( $data['createPrivateFolder'] ) && empty( $data['isFormUploader'] ) ) {
                $folders = PrivateFolders::instance()->create_user_folder( get_current_user_id(), $data );
            }
            $module->data['folders'] = ( is_array( $folders ) ? $folders : [] );
            $module->data['allFolders'] = false;
        } elseif ( !empty( $data['acfDynamicFiles'] ) ) {
            $module->data['folders'] = ( !empty( $data['acfFieldKey'] ) ? array_values( $module->get_acf_dynamic_field_files( $data['acfFieldKey'] ) ) : [] );
        } elseif ( 'uploader' === $module->type && !empty( $data['uploadFolderSelection'] ) ) {
            $module->data['folders'] = $data['uploadFolders'] ?? $data['folders'] ?? [];
        }
        $module->set_filters();
        $module->set_notifications();
        return $module->data;
    }

    /** Operation permission only. AJAX must also validate account/file scope with Access. */
    public static function can_do( $action = '', $posted = [], $shortcode_data = false ) {
        $data = ( $shortcode_data ?: self::get_current_shortcode() );
        if ( empty( $data ) ) {
            return false;
        }
        $module = new self();
        $module->fetch_data( [], $data );
        $module->setup_current_user();
        if ( ($data['status'] ?? '') === 'off' || !$module->check_user_has_permission() || Restrictions::instance()->should_password_protected( $data ) ) {
            return false;
        }
        $module->set_permissions();
        $data = $module->data;
        $keys = [
            'delete_files'       => 'canDelete',
            'new_folder'         => 'newFolder',
            'move_copy'          => 'moveCopy',
            'rename'             => 'rename',
            'preview'            => 'preview',
            'download'           => 'download',
            'create_doc'         => 'createDoc',
            'get_file'           => 'details',
            'share'              => 'allowShare',
            'update_description' => 'edit',
            'search_files'       => 'allowSearch',
            'photo_proof'        => 'photoProof',
        ];
        if ( isset( $keys[$action] ) ) {
            return !empty( $data[$keys[$action]] );
        }
        if ( 'upload' === $action ) {
            return in_array( $module->type, ['browser', 'uploader'], true ) && !empty( $data['upload'] );
        }
        if ( in_array( $action, ['get_files', 'switch_account'], true ) ) {
            return in_array( $module->type, [
                'browser',
                'uploader',
                'gallery',
                'media',
                'search',
                'slider',
                'embed',
                'list',
                'review'
            ], true );
        }
        return false;
    }

    // ---- Moved to ModuleStore ----
    /** Moved to ModuleStore::get_shortcode(); kept for add-ons and older custom code. */
    public static function get_shortcode( $id ) {
        return ModuleStore::get_shortcode( $id );
    }

    /** Moved to ModuleStore::get_shortcodes(); kept for add-ons and older custom code. */
    public static function get_shortcodes( $apply_configuration = true ) {
        return ModuleStore::get_shortcodes( $apply_configuration );
    }

    /** Moved to ModuleStore::get_shortcodes_count(); kept for add-ons and older custom code. */
    public static function get_shortcodes_count() {
        return ModuleStore::get_shortcodes_count();
    }

    /** Moved to ModuleStore::update_shortcode(); kept for add-ons and older custom code. */
    public static function update_shortcode( $posted, $force_insert = false ) {
        return ModuleStore::update_shortcode( $posted, $force_insert );
    }

    /** Moved to ModuleStore::duplicate_shortcode(); kept for add-ons and older custom code. */
    public static function duplicate_shortcode( $id ) {
        return ModuleStore::duplicate_shortcode( $id );
    }

    /** Moved to ModuleStore::delete_shortcode(); kept for add-ons and older custom code. */
    public static function delete_shortcode( $id = false ) {
        return ModuleStore::delete_shortcode( $id );
    }

}
