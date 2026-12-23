<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/** Request authorization. Nonces are CSRF protection, never Drive access grants. */
class Access {
    private $config = [];
    private $roots = [];
    private $admin = false;

    /** Granted only through the media library: limited to the user's media library folders (see MediaFolders). */
    private $media_only = false;
    private $metadata = [];

    /** Drive metadata shared by the modules tried for one direct link (same file, same answer). */
    private static $shared_metadata = [];
    private static $keep_shared = false;
    private $expanded = [];
    private $trusted = [];
    private $operation = '';
    private $mapping = [];
    private $context = '';
    public static $current = null;
    private static $throw_errors = false;

    public static function deny( $message = '' ) {
        if ( self::$throw_errors ) { throw new \RuntimeException( 'Drive access denied.' ); }
        wp_send_json_error( $message ? $message : __( 'You do not have permission to perform this action.', 'integrate-google-drive' ), 403 );
    }

    public static function id( $value ) {
        if ( ! is_scalar( $value ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', (string) $value ) ) {
            self::deny();
        }
        return (string) $value;
    }

    /** Inline integrations receive an opaque reference to server-rendered configuration. */
    public static function issue_context( $config ) {
        if ( ! empty( $config['wcItemId'] ) && function_exists( 'WC' ) && WC()->session && ! WC()->session->has_session() ) {
            WC()->session->set_customer_session_cookie( true );
        }
        $token = bin2hex( random_bytes( 24 ) );
        $saved = ! empty( $config['id'] ) && ctype_digit( (string) $config['id'] ) ? Shortcode::get_shortcode_data( $config['id'] ) : [];
        set_transient( 'igd_context_' . $token, [
            'config' => $config,
            'user' => get_current_user_id(),
            'saved' => $saved ? hash( 'sha256', serialize( $saved ) ) : '',
            'wc_session' => ! empty( $config['wcItemId'] ) ? self::wc_session() : '',
        ], DAY_IN_SECONDS );
        return 'ctx_' . $token;
    }

    private static function wc_session() {
        return function_exists( 'WC' ) && WC()->session ? (string) WC()->session->get_customer_id() : '';
    }

    public static function authorize( $operation, $throw_errors = false ) {
        self::$throw_errors = $throw_errors;
        // Each authorization starts from fresh Drive reads, except while a direct link is matched against modules
        if ( ! self::$keep_shared ) {
            self::$shared_metadata = [];
        }
        $access = new self();
        self::$current = null;
        foreach ( ['accountId', 'account_id', 'id', 'parent_id', 'folder_id'] as $key ) {
            if ( isset( $_REQUEST[$key] ) && ! is_scalar( $_REQUEST[$key] ) ) { self::deny(); }
        }
        $context = $_REQUEST['shortcodeId'] ?? '';
        if ( ! is_scalar( $context ) ) {
            self::deny();
        }
        foreach ( ['data', 'file', 'folder'] as $key ) {
            if ( isset( $_POST[$key] ) && ! is_array( $_POST[$key] ) ) { self::deny(); }
            foreach ( ['accountId', 'folderId', 'id'] as $field ) {
                if ( isset( $_POST[$key][$field] ) && ! is_scalar( $_POST[$key][$field] ) ) { self::deny(); }
            }
        }
        // Scripts with no module build URLs like `shortcodeId=undefined`; treat those as no module
        if ( in_array( $context, [ 'undefined', 'null' ], true ) ) {
            $context = '';
        }
        $access->context = (string) $context;
        $access->operation = (string) $operation;
        if ( preg_match( '/^ctx_([a-f0-9]{48})$/D', $access->context, $matches ) ) {
            $record = get_transient( 'igd_context_' . $matches[1] );
            if ( ! $record || $record['user'] !== get_current_user_id() ) {
                self::deny();
            }
            $config = $record['config'];
            if ( $record['saved'] && ! hash_equals( $record['saved'], hash( 'sha256', serialize( Shortcode::get_shortcode_data( $config['id'] ) ) ) ) ) {
                self::deny();
            }
            if ( ! empty( $config['wcItemId'] ) && ( ! $record['wc_session'] || ! hash_equals( $record['wc_session'], self::wc_session() ) ) ) {
                self::deny();
            }
        } elseif ( ctype_digit( $access->context ) && (int) $context > 0 ) {
            $config = Shortcode::get_shortcode_data( $context );
            if ( empty( $config ) ) {
                self::deny();
            }
        } elseif ( '' === $access->context || '0' === $access->context || 'false' === $access->context ) {
            $read = in_array( $operation, [ 'get_files', 'search_files', 'get_file', 'preview', 'download' ], true );
            $full = current_user_can( 'manage_options' ) || Helpers::user_can_access( 'file_browser' )
                || ( $read && Helpers::user_can_access( 'shortcode_builder' ) );
            // Media library users browse, open and upload in their media library folders, nothing more
            $access->media_only = ! $full && current_user_can( 'upload_files' ) && Helpers::user_can_access( 'media_library' );
            if ( $access->media_only && ! $read && 'upload' !== $operation ) {
                self::deny();
            }
            $access->admin = $full || $access->media_only;
            if ( ! $access->admin ) {
                self::deny();
            }
            $config = [];
        } else {
            self::deny();
        }
        if ( ! $access->admin ) {
            if ( ! Shortcode::can_do( $operation, [], $config ) ) { self::deny(); }
            $access->config = Shortcode::get_authorized_config( $config );
            if ( ! $access->config ) {
                self::deny();
            }
            $config = $access->config;

            // An upload box only uploads. Its folder holds other visitors' uploads, so it never lists,
            // searches or opens it; a WooCommerce box may download the customer's own uploads (see file()).
            if ( 'uploader' === ( $config['type'] ?? '' ) && ! in_array( $operation, [ 'upload', 'download' ], true ) ) {
                self::deny();
            }
        }
        if ( $access->media_only ) {
            $access->roots = MediaFolders::roots();
        } elseif ( $access->admin && ! current_user_can( 'manage_options' ) && Helpers::get_settings( 'privateFoldersInAdminDashboard', false ) ) {
            // Dashboard access granted through private-folder assignment must remain scoped.
            foreach ( (array) get_user_meta( get_current_user_id(), 'igd_folders', true ) as $folder ) {
                if ( ! empty( $folder['id'] ) && ! empty( $folder['accountId'] ) ) {
                    $access->roots[(string) $folder['accountId']][] = (string) $folder['id'];
                }
            }
        } elseif ( $access->admin || ! empty( $config['allFolders'] ) ) {
            // Explicit all-folders modules expose the site's accounts, not arbitrary users' accounts.
            $accounts = ( new Account( 'admin' ) )->get_accounts();
            foreach ( $accounts as $id => $account ) {
                $access->roots[ (string) $id ] = null;
            }
        } else {
            foreach ( $config['folders'] ?? [] as $folder ) {
                if ( ! empty( $folder['id'] ) && ! empty( $folder['accountId'] ) ) {
                    $access->roots[ (string) $folder['accountId'] ][] = (string) $folder['id'];
                }
            }

            // An upload box with no folder picked saves into the main folder of the site's active account
            // (My Drive, or the app folder), as upload boxes always have. It still only uploads.
            if ( ! $access->roots && 'uploader' === ( $config['type'] ?? '' ) && in_array( $operation, [ 'upload', 'download' ], true )
                 && empty( $config['privateFolders'] ) && empty( $config['uploadFolderSelection'] ) && empty( $config['noDefaultFolder'] ) ) {
                $default = Account::instance()->get_active_account();
                $site    = ( new Account( 'admin' ) )->get_accounts();

                if ( ! empty( $default['id'] ) && ! empty( $default['root_id'] ) && isset( $site[ $default['id'] ] ) ) {
                    $access->roots[ (string) $default['id'] ] = [ (string) $default['root_id'] ];
                }
            }
        }
        if ( ! $access->roots ) {
            // An upload module saved without a folder: say what is missing instead of "no permission"
            if ( 'upload' === $operation && ! $access->admin && empty( $config['privateFolders'] ) ) {
                self::deny( __( 'This upload field has no destination folder yet. Please ask the site owner to pick one in the module settings.', 'integrate-google-drive' ) );
            }
            self::deny();
        }
        self::$current = $access;
        Shortcode::set_request_context( $access->config );
        $access->check_woocommerce();
        return $access;
    }

    /**
     * Whether the current user's dashboard access reaches this folder: any folder in the site's accounts
     * for administrators, the user's media library folders (and what's inside them) for media library users.
     * For server code acting on a folder named in a request it doesn't otherwise authorize.
     *
     * @return array|false The folder, or false.
     */
    public static function reachable_folder( $folder_id, $account_id, $operation = 'get_files' ) {
        if ( ! is_scalar( $folder_id ) || ! is_scalar( $account_id ) || '' === (string) $folder_id || '' === (string) $account_id ) {
            return false;
        }

        $request = $_REQUEST;
        $post    = $_POST;
        $current = self::$current;
        $_REQUEST = $_POST = [];

        try {
            $access = self::authorize( $operation, true );
            return $access->folder( (string) $folder_id, (string) $account_id );
        } catch ( \RuntimeException $e ) {
            return false;
        } finally {
            self::$throw_errors = false;
            $_REQUEST = $request;
            $_POST = $post;
            self::$current = $current;
            Shortcode::set_request_context( $current ? $current->config : [] );
        }
    }

    /** Internal entry point for a validated server-issued download grant. */
    public static function for_download( $id, $account ) {
        self::$throw_errors = false;
        $access = new self();
        $id = self::id( $id );
        $account = self::id( $account );
        if ( ! ( new Account( 'admin' ) )->get_accounts( $account ) ) { self::deny(); }
        $access->roots[$account] = [ $id ];
        $access->config = [ 'type' => 'browser', 'download' => true, 'folders' => [ [ 'id' => $id, 'accountId' => $account ] ] ];
        self::$current = $access;
        Shortcode::set_request_context( $access->config );
        return $access;
    }

    /** Resolve historical published URLs using current saved-module authorization. */
    public static function legacy_download( array $request ) {
        $account = $request['accountId'] ?? '';
        if ( ! is_string( $account ) ) { self::deny(); }
        if ( ! empty( $request['file_ids'] ) ) {
            if ( ! is_string( $request['file_ids'] ) ) { self::deny(); }
            $decoded = base64_decode( $request['file_ids'], true );
            $ids = false === $decoded ? null : json_decode( $decoded, true );
            if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 100
                || array_keys( $ids ) !== range( 0, count( $ids ) - 1 ) ) { self::deny(); }
        } else {
            $ids = [ $request['id'] ?? '' ];
        }
        foreach ( $ids as $id ) { self::id( $id ); }
        $context = $request['shortcodeId'] ?? '';
        if ( ! is_scalar( $context ) ) { self::deny(); }
        if ( '' !== (string) $context && '0' !== (string) $context && 'false' !== (string) $context ) {
            if ( ! ctype_digit( (string) $context ) || (int) $context < 1 ) { self::deny(); }
            $candidates = [ [ 'id' => $context ] ];
        } else {
            // ShareModal/ACF URLs omitted context. Never use unrestricted account access.
            $candidates = ModuleStore::get_shortcodes( false ) ?: [];

            // Try the module that allowed this link for this user last time first (it is still fully checked)
            $remembered = get_transient( self::legacy_memo_key( $request, $ids ) );
            if ( $remembered ) {
                usort( $candidates, static function ( $a, $b ) use ( $remembered ) {
                    return (int) ( (string) ( $b['id'] ?? '' ) === (string) $remembered ) - (int) ( (string) ( $a['id'] ?? '' ) === (string) $remembered );
                } );
            }
        }
        $original_request = $_REQUEST;
        $original_post = $_POST;
        self::$shared_metadata = [];
        self::$keep_shared = true;
        try {
            foreach ( $candidates as $candidate ) {
                $_REQUEST = [ 'shortcodeId' => $candidate['id'] ];
                $_POST = [];
                try {
                    $access = self::authorize( 'download', true );
                    if ( ! empty( $access->config['isWooCommerceUploader'] ) ) { continue; }
                    $resolved_account = $access->account( $account );
                    foreach ( $ids as $id ) {
                        $file = $access->file( $id, $resolved_account );
                        if ( Helpers::is_dir( $file ) && empty( $access->config['folderDownload'] ) ) { self::deny(); }
                        if ( ! Helpers::is_dir( $file ) && empty( $file['permissions']['canDownload'] ) ) { self::deny(); }
                    }
                    $mimetype = $request['mimetype'] ?? '';
                    if ( $mimetype && ( ! is_string( $mimetype ) || count( $ids ) !== 1
                        || ! in_array( $mimetype, array_column( $file['exportAs'] ?? [], 'mimetype' ), true ) ) ) { self::deny(); }
                    if ( count( $candidates ) > 1 ) {
                        set_transient( self::legacy_memo_key( $request, $ids ), (string) $candidate['id'], HOUR_IN_SECONDS );
                    }
                    return [
                        'shortcodeId' => $candidate['id'], 'accountId' => $resolved_account,
                        'id' => empty( $request['file_ids'] ) ? $ids[0] : '',
                        'file_ids' => empty( $request['file_ids'] ) ? '' : base64_encode( wp_json_encode( array_values( $ids ) ) ),
                        'mimetype' => $mimetype,
                    ];
                } catch ( \RuntimeException $e ) {
                    // A module must authorize every requested target.
                }
            }
        } finally {
            self::$keep_shared = false;
            $_REQUEST = $original_request;
            $_POST = $original_post;
            self::$throw_errors = false;
            self::$current = null;
            Shortcode::set_request_context( [] );
        }
        self::deny();
    }

    private static function legacy_memo_key( array $request, array $ids ) {
        return 'igd_legacy_' . md5( get_current_user_id() . '|' . ( is_string( $request['accountId'] ?? '' ) ? $request['accountId'] : '' ) . '|' . implode( ',', array_map( 'strval', $ids ) ) );
    }

    public function config() { return $this->config; }
    /** Unrestricted dashboard access (not a media library user, who only browses, opens and uploads). */
    public function is_admin() { return $this->admin && ! $this->media_only; }
    public function is_media_library() { return $this->media_only; }
    public function context() { return $this->context; }
    public function unrestricted( $account ) { return array_key_exists( $account, $this->roots ) && null === $this->roots[$account]; }

    public function account( $requested = '' ) {
        if ( ! is_scalar( $requested ) && null !== $requested ) {
            self::deny();
        }
        if ( '' === (string) $requested ) {
            if ( count( $this->roots ) !== 1 && ! $this->admin ) {
                self::deny();
            }
            $requested = count( $this->roots ) === 1 ? array_key_first( $this->roots ) : Account::instance()->get_active_account_id();
        }
        $id = self::id( $requested );
        if ( ! array_key_exists( $id, $this->roots ) || ! Account::instance()->get_accounts( $id ) ) {
            self::deny();
        }
        return $id;
    }

    public function default_folder( $account ) {
        return null === $this->roots[$account] ? Account::instance()->get_root_id( $account ) : ( $this->roots[$account][0] ?? '' );
    }

    /** Reuse only SDK list responses fetched in this request, never persisted/posted file maps. */
    public function remember_server_file( $item, $account ) {
        $account = $this->account( $account );
        $id = self::id( $item->getId() );
        $this->metadata[$account . ':' . $id] = $item;
    }

    /**
     * Reuse Drive responses from a cached listing that ListingCache re-validated against the
     * Drive changes feed in this request. Only folder listings are primed this way.
     */
    public function remember_validated_file( $item, $account ) {
        $this->remember_server_file( $item, $account );
    }

    /** Drive responses read in this request for one account (to cache a listing). */
    public function metadata_for( $account ) {
        $out = [];
        $prefix = $account . ':';
        foreach ( $this->metadata as $key => $item ) {
            if ( $item && 0 === strpos( $key, $prefix ) ) {
                $out[ substr( $key, strlen( $prefix ) ) ] = $item;
            }
        }
        return $out;
    }

    /** Always use server metadata, never the unscoped file cache or posted parents. */
    public function metadata( $id, $account ) {
        $id = self::id( $id );
        $account = $this->account( $account );
        $key = $account . ':' . $id;
        if ( ! array_key_exists( $key, $this->metadata ) && is_array( self::$shared_metadata ) && array_key_exists( $key, self::$shared_metadata ) ) {
            $this->metadata[$key] = self::$shared_metadata[$key];
        }
        if ( ! array_key_exists( $key, $this->metadata ) ) {
            $cache_key = $this->search_folder_cache_key( $id, $account );
            $cached = $cache_key ? get_transient( $cache_key ) : false;
            // App loads the Drive SDK classes the cached record is rebuilt into.
            if ( is_array( $cached ) && (string) ( $cached['id'] ?? '' ) === $id && App::instance( $account ) && class_exists( '\IGDGoogle_Service_Drive_DriveFile' ) ) {
                $this->metadata[$key] = new \IGDGoogle_Service_Drive_DriveFile( $cached );
                return $this->metadata[$key];
            }
            // Read before (and still valid after) any change Drive reported: no API call
            $remembered = ListingCache::item_get( $account, $id );
            if ( $remembered ) {
                $this->metadata[$key] = $remembered;
                if ( is_array( self::$shared_metadata ) ) {
                    self::$shared_metadata[$key] = $remembered;
                }
                return $remembered;
            }
            try {
                $gen = ListingCache::item_begin( $account );
                $this->metadata[$key] = App::instance( $account )->service->files->get( $id, [
                    'fields' => App::instance( $account )->file_fields . ',appProperties',
                    'supportsAllDrives' => true,
                ] );
                $item = $this->metadata[$key];
                ListingCache::item_set( $account, $id, $item, $gen );
                if ( $cache_key && is_object( $item ) && method_exists( $item, 'toSimpleObject' ) && (string) $item->getId() === $id ) {
                    set_transient( $cache_key, json_decode( wp_json_encode( $item->toSimpleObject() ), true ), $this->search_folder_cache_ttl() );
                }
            } catch ( \Exception $e ) {
                $this->metadata[$key] = false;
            }
            if ( is_array( self::$shared_metadata ) ) {
                self::$shared_metadata[$key] = $this->metadata[$key];
            }
        }
        return $this->metadata[$key];
    }

    /** Metadata straight from Drive, skipping every cache: for values an upload has just changed (an overwritten file keeps its ID). */
    public function fresh_metadata( $id, $account ) {
        $id = self::id( $id );
        $account = $this->account( $account );
        $key = $account . ':' . $id;
        try {
            $gen = ListingCache::item_begin( $account );
            $item = App::instance( $account )->service->files->get( $id, [
                'fields' => App::instance( $account )->file_fields . ',appProperties',
                'supportsAllDrives' => true,
            ] );
            ListingCache::item_set( $account, $id, $item, $gen );
        } catch ( \Exception $e ) {
            $item = false;
        }
        $this->metadata[$key] = $item;
        if ( is_array( self::$shared_metadata ) ) {
            self::$shared_metadata[$key] = $item;
        }
        return $item;
    }

    private function search_folder_cache_ttl() {
        return (int) apply_filters( 'igd_search_root_cache_ttl', 30 );
    }

    /**
     * Search requests may reuse a searched folder's metadata for a few seconds, so a
     * visitor refining a search does not wait for the same lookup again. Only the
     * module's own folders (any folder for unrestricted access) qualify; every other
     * operation and every other item always reads live metadata.
     */
    private function search_folder_cache_key( $id, $account ) {
        if ( 'search_files' !== $this->operation || $this->search_folder_cache_ttl() <= 0 ) {
            return '';
        }
        $roots = $this->roots[$account] ?? null;
        if ( null !== $roots && ! in_array( $id, $roots, true ) ) {
            return '';
        }
        return 'igd_search_root_' . md5( $account . '|' . $id . '|' . (int) get_option( 'igd_search_tree_gen', 0 ) );
    }

    /**
     * Mark folders as inside an authorized root for the rest of this request.
     *
     * The IDs must come from a Drive listing of the root's sub-tree taken in this request,
     * or from a cached listing that was re-validated against the Drive changes feed.
     * Trust is only granted when the root itself passes the normal containment check.
     */
    public function trust_descendants( $account, $root, array $ids ) {
        $account = $this->account( $account );
        if ( null === $this->roots[$account] || ! $this->contains( $root, $account ) ) {
            return;
        }
        foreach ( $ids as $id ) {
            if ( is_string( $id ) && preg_match( '/^[a-zA-Z0-9_-]+$/D', $id ) ) {
                $this->trusted[$account][$id] = true;
            }
        }
    }

    public function contains( $id, $account, $visited = [] ) {
        $id = self::id( $id );
        $account = $this->account( $account );
        if ( isset( $visited[$id] ) || count( $visited ) >= 100 ) {
            return false;
        }
        $visited[$id] = true;
        if ( isset( $this->trusted[$account][$id] ) ) {
            return true;
        }
        if ( ! isset( $this->expanded[$account] ) && null !== $this->roots[$account] ) {
            $this->expanded[$account] = true;
            foreach ( $this->roots[$account] as $root ) {
                $source = $this->metadata( $root, $account );
                $shortcut = $source ? $source->getShortcutDetails() : null;
                if ( $shortcut ) { $this->roots[$account][] = self::id( $shortcut->getTargetId() ); }
            }
        }
        $file = $this->metadata( $id, $account );
        if ( ! $file || ! $file->getId() || $file->getTrashed() ) {
            return false;
        }
        if ( null === $this->roots[$account] || in_array( (string) $file->getId(), $this->roots[$account], true ) ) {
            return true;
        }
        foreach ( $file->getParents() ?: [] as $parent ) {
            // Trusted IDs are folders proven to sit under a root: no metadata request needed.
            if ( isset( $this->trusted[$account][ (string) $parent ] ) ) {
                return true;
            }
            // Only folders can authorize descendants, never an individually selected file.
            $ancestor = $this->metadata( $parent, $account );
            if ( $ancestor && 'application/vnd.google-apps.folder' === $ancestor->getMimeType() && $this->contains( $parent, $account, $visited ) ) {
                return true;
            }
        }
        return false;
    }

    /** Like contains(), but answers false (instead of stopping the request) for an account or ID this module doesn't have. */
    public function reaches( $id, $account ) {
        if ( ! is_scalar( $id ) || ! is_scalar( $account ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', (string) $id )
             || ! array_key_exists( (string) $account, $this->roots ) || ! Account::instance()->get_accounts( (string) $account ) ) {
            return false;
        }
        return $this->contains( (string) $id, (string) $account );
    }

    public function file( $id, $account, $follow_shortcut = true ) {
        $account = $this->account( $account );
        if ( ! $this->contains( $id, $account ) ) {
            self::deny();
        }
        // Through an upload box, only files this customer uploaded can be downloaded
        if ( ! $this->admin && 'download' === $this->operation && 'uploader' === ( $this->config['type'] ?? '' ) && ! $this->check_woocommerce( $id ) ) {
            self::deny();
        }
        $item = $this->metadata( $id, $account );
        $shortcut = $item->getShortcutDetails();
        if ( $follow_shortcut && $shortcut && ! $this->contains( $shortcut->getTargetId(), $account ) ) {
            self::deny();
        }
        $file = $this->map( $item, $account, $follow_shortcut );
        if ( ! $this->admin && ! Helpers::is_dir( $file ) && ! Helpers::filter_files( [ $file ], $this->config['filters'] ?? [] ) ) {
            self::deny();
        }
        return $file;
    }

    private function map( $item, $account, $follow_shortcut = true ) {
        $key = $account . ':' . $item->getId();
        if ( isset( $this->mapping[$key] ) || count( $this->mapping ) >= 32 ) { self::deny(); }
        $this->mapping[$key] = true;
        try {
            if ( ! $follow_shortcut && $item->getShortcutDetails() ) {
                $item = clone $item;
                $item->setShortcutDetails( null );
            }
            $file = Helpers::file_map( $item, $account );
        } finally {
            unset( $this->mapping[$key] );
        }
        if ( ! $this->unrestricted( $account ) ) {
            $roots = array_values( array_unique( $this->roots[$account] ?? [] ) );
            if ( 1 === count( $roots ) && (string) $item->getId() === (string) $roots[0] ) {
                // A Drive folder cannot be its own ancestor, so no parent of the only root is inside it.
                $file['parents'] = [];
            } else {
                $file['parents'] = array_values( array_filter( $file['parents'] ?? [], function ( $parent ) use ( $account ) {
                    return $this->contains( $parent, $account );
                } ) );
            }
        }
        return $file;
    }

    public function folder( $id, $account ) {
        $account = $this->account( $account );
        if ( null === $this->roots[$account] && in_array( $id, ['shared', 'starred', 'computers', 'shared-drives'], true ) ) {
            return [ 'id' => $id, 'accountId' => $account ];
        }
        $target = (string) ( $id ?: $this->default_folder( $account ) );
        // An upload box whose own saved folder was deleted, or is outside what the Google account can open now:
        // say what to do instead of "no permission"
        if ( ! $this->admin && 'upload' === $this->operation && is_array( $this->roots[$account] )
             && in_array( $target, $this->roots[$account], true ) && preg_match( '/^[a-zA-Z0-9_-]+$/D', $target ) ) {
            $saved = $this->metadata( $target, $account );
            if ( ! $saved || ! $saved->getId() || $saved->getTrashed() ) {
                self::deny( __( 'The destination folder of this upload field can no longer be opened. Please ask the site owner to pick the folder again in the module settings.', 'integrate-google-drive' ) );
            }
        }
        $file = $this->file( $target, $account );
        if ( ! empty( $file['shortcutDetails']['targetId'] ) ) {
            $file = $this->file( $file['shortcutDetails']['targetId'], $account );
        }
        if ( ! Helpers::is_dir( $file ) ) {
            self::deny();
        }
        return $file;
    }

    public function filter_files( $files, $account ) {
        $safe = [];
        foreach ( $files as $file ) {
            $id = $file['id'] ?? '';
            if ( ! $id || ! $this->contains( $id, $account ) ) {
                continue;
            }
            $item = $this->metadata( $id, $account );
            $shortcut = $item->getShortcutDetails();
            if ( $shortcut && ! $this->contains( $shortcut->getTargetId(), $account ) ) {
                continue;
            }
            $safe[] = $this->map( $item, $account );
        }
        return $this->admin ? $safe : Helpers::filter_files( $safe, $this->config['filters'] ?? [] );
    }

    public function validate_upload( $name, $data ) {
        if ( $this->admin ) { return; }
        $size = $data['size'] ?? 0;
        if ( ! is_scalar( $size ) || ! is_numeric( $size ) || (float) $size < 0 ) { self::deny(); }
        $min = (float) ( $this->config['minFileSize'] ?? 0 ) * 1024 * 1024;
        $max = (float) ( $this->config['maxFileSize'] ?? 0 ) * 1024 * 1024;
        if ( ( $min && $size < $min ) || ( $max && $size > $max ) ) { self::deny(); }
        $filters = array_intersect_key( $this->config['filters'] ?? [], array_flip( [
            'allowExtensions', 'allowAllExtensions', 'allowExceptExtensions',
            'allowNames', 'allowAllNames', 'allowExceptNames', 'nameFilterOptions',
        ] ) );
        $candidate = [ 'name' => $name, 'type' => $data['type'] ?? '', 'extension' => strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ];
        if ( ! Helpers::filter_files( [ $candidate ], $filters ) ) { self::deny(); }
    }

    public function search_folders( $requested, $account ) {
        if ( ! is_array( $requested ) ) { self::deny(); }
        if ( ! $requested ) {
            if ( null === $this->roots[$account] ) { return []; }
            $requested = array_map( function ( $id ) { return ['id' => $id]; }, $this->roots[$account] );
        }
        $folders = [];
        foreach ( $requested as $folder ) {
            if ( ! is_array( $folder ) || empty( $folder['id'] ) ) { self::deny(); }
            if ( ! empty( $folder['accountId'] ) && (string) $folder['accountId'] !== $account ) { self::deny(); }
            $folders[] = $this->folder( $folder['id'], $account );
        }
        return $folders;
    }

    /** Bind order/session operations to the context issued by the renderer. */
    public function check_woocommerce( $file_id = '' ) {
        $posted = array_merge( $_POST, is_array( $_POST['data'] ?? null ) ? $_POST['data'] : [] );
        foreach ( ['wcItemId', 'wcOrderId', 'wcProductId'] as $key ) {
            if ( ! empty( $posted[$key] ) && (string) $posted[$key] !== (string) ( $this->config[$key] ?? '' ) ) { self::deny(); }
        }
        if ( ! empty( $posted['isWooCommerceUploader'] ) && 'false' !== $posted['isWooCommerceUploader'] && empty( $this->config['isWooCommerceUploader'] ) ) { self::deny(); }
        if ( empty( $this->config['isWooCommerceUploader'] ) ) { return false; }
        $item_id = $this->config['wcItemId'] ?? 0;
        if ( $item_id ) {
            $item = function_exists( 'wc_get_order_item' ) ? wc_get_order_item( $item_id ) : new \WC_Order_Item_Product( $item_id );
            $order = $item ? wc_get_order( $item->get_order_id() ) : false;
            if ( ! $order || (string) $order->get_id() !== (string) ( $this->config['wcOrderId'] ?? '' ) ) { self::deny(); }
            if ( $order->get_user_id() && (int) $order->get_user_id() !== get_current_user_id() && ! current_user_can( 'manage_woocommerce' ) ) { self::deny(); }
            $files = wc_get_order_item_meta( $item_id, '_igd_files', false );
        } else {
            $files = WC()->session->get( 'igd_product_files_' . ( $this->config['wcProductId'] ?? 0 ), [] );
        }
        foreach ( (array) $files as $file ) {
            if ( ( $file['id'] ?? '' ) === $file_id ) {
                if ( ( $file['approvalStatus'] ?? '' ) === 'approved' ) { self::deny(); }
                return $file;
            }
        }
        return false;
    }
}
