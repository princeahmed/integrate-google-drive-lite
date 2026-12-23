<?php

namespace IGD;

defined( 'ABSPATH' ) || exit();

/**
 * Class App
 *
 * Handles Google Drive API interactions and file operations.
 * Manages file retrieval, search, CRUD operations, and caching.
 *
 * @package IGD
 */
class App {

    /** Raw Drive items of the folders listed in this request (for ListingCache). */
    public static $listed = [];


    /**
     * Singleton instance
     *
     * @var App|null
     */
    public static $instance = null;

    /**
     * Why the last single-file lookup on Drive failed: 404 when the file is gone, another HTTP code when
     * Drive could not answer (rate limit, expired token, network), 0 when it worked.
     *
     * @var int
     */
    public static $last_lookup_error = 0;

    /**
     * Google API client
     *
     * @var object
     */
    public $client;

    /**
     * Google Drive service instance
     *
     * @var \IGDGoogle_Service_Drive
     */
    public $service;

    /**
     * Current account ID
     *
     * @var string|null
     */
    public $account_id = null;

    public $account = [];

    /**
     * Fields to retrieve for single file
     *
     * @var string
     */
    public $file_fields = 'capabilities(canEdit,canRename,canDelete,canShare,canTrash,canMoveItemWithinDrive),shared,starred,sharedWithMeTime,description,fileExtension,iconLink,id,driveId,imageMediaMetadata(height,rotation,width,time),mimeType,createdTime,modifiedTime,name,ownedByMe,parents,size,thumbnailLink,trashed,videoMediaMetadata(height,width,durationMillis),webContentLink,webViewLink,exportLinks,permissions(id,type,role,domain),copyRequiresWriterPermission,shortcutDetails,resourceKey';

    /**
     * Fields to retrieve for file lists
     *
     * @var string
     */
    public $list_fields = 'files(capabilities(canEdit,canRename,canDelete,canShare,canTrash,canMoveItemWithinDrive),shared,starred,sharedWithMeTime,description,fileExtension,iconLink,id,driveId,imageMediaMetadata(height,rotation,width,time),mimeType,createdTime,modifiedTime,name,ownedByMe,parents,size,thumbnailLink,trashed,videoMediaMetadata(height,width,durationMillis),webContentLink,webViewLink,exportLinks,permissions(id,type,role,domain),copyRequiresWriterPermission,shortcutDetails,resourceKey),nextPageToken';

    /**
     * Constructor - Initialize Google Drive service.
     *
     * @param string|null $account_id The account ID to use.
     */
    public function __construct( $account_id = null ) {

        // Get active account if no account ID provided
        if ( empty( $account_id ) ) {
            $account_id = Account::instance()->get_active_account_id();
        }

        $this->account_id = $account_id;
        $this->account    = Account::instance()->get_accounts( $this->account_id );

        // Initialize Google API client
        $this->client = Client::instance( $this->account_id )->get_client();

        // Load Drive service if not already loaded
        if ( ! class_exists( 'IGDGoogle_Service_Drive' ) ) {
            require_once IGD_PATH . '/vendor/Google-sdk/src/Google/Service/Drive.php';
        }

        $this->service = new \IGDGoogle_Service_Drive( $this->client );
    }

    /**
     * Get files from Google Drive folder.
     *
     * @param array $args Arguments for file retrieval (folder, sort, filters, etc).
     *
     * @return array Array containing files data and pagination info.
     */
    public function get_files( $args = [] ) {

        // Parse and validate arguments
        $args = $this->parse_get_files_args( $args );

        // Set default folder if needed
        if ( empty( $args['folder'] ) ) {
            $args['folder'] = $this->get_file_by_id( Account::instance()->get_root_id( $this->account_id ) );
        }

        // Extract arguments
        $folder_id         = ! empty( $args['folder'] ) ? $args['folder']['id'] : '';
        $folder_account_id = ! empty( $args['folder']['accountId'] ) ? $args['folder']['accountId'] : $this->account_id;
        $filters           = ! empty( $args['filters'] ) ? $args['filters'] : [];
        $sort              = $args['sort'];

        $data = [];

        // Handle shortcut resolution
        if ( ! empty( $args['folder']['shortcutDetails'] ) ) {
            $folder_id = $args['folder']['shortcutDetails']['targetId'];
        }

        $is_cached_folder = Helpers::is_cached_folder( $folder_id, $folder_account_id );

        // Fetch or retrieve files from cache
        if ( Access::$current || $args['from_server'] || ! $is_cached_folder ) {

            $files = $this->fetch_files_from_server( $folder_id, $folder_account_id, $args );

            if ( empty( $files ) ) {
                $data['files'] = [];

                return $data;
            }

            // Process and cache files (a validated cached listing is already stored)
            if ( ! isset( ListingCache::$hits[ $folder_account_id . ':' . $folder_id ] ) ) {
                $files = $this->insert_files( $files, $folder_id, $folder_account_id );
            }

            $files = $this->apply_filters_and_sorting( $files, $filters, $sort );

        } else {
            $files = Files::get( $folder_id, $folder_account_id, $filters, $sort );

            if ( empty( $files ) && ! Files::has_folder_files( $folder_id, $folder_account_id ) ) {
                Helpers::delete_cached_folder_marker( $folder_id, $folder_account_id );

                $files = $this->fetch_files_from_server( $folder_id, $folder_account_id, $args );

                if ( ! empty( $files ) ) {
                    $files = $this->insert_files( $files, $folder_id, $folder_account_id );
                    $files = $this->apply_filters_and_sorting( $files, $filters, $sort );
                }
            }
        }

        if ( empty( $files ) ) {
            $data['files'] = [];

            return $data;
        }

        $data['files'] = array_filter( array_values( $files ) );

        return $data;
    }

    /**
     * Parse and validate get_files arguments.
     *
     * @param array $args Raw arguments.
     *
     * @return array Validated arguments.
     */
    private function parse_get_files_args( $args ) {
        $default_args = [
                'folder'      => [],
                'sort'        => [ 'sortBy' => 'name', 'sortDirection' => 'asc' ],
                'from_server' => false,
                'orderBy'     => 'folder,name',
                'filters'     => [],
                'q'           => '',
        ];

        return wp_parse_args( $args, $default_args );
    }

    /**
     * Fetch files from Google Drive server.
     *
     * @param string $folder_id The folder ID to fetch from.
     * @param string $folder_account_id The account ID for the folder.
     * @param array $args Request arguments.
     *
     * @return array Array of files from server.
     */
    public function fetch_files_from_server( $folder_id, $folder_account_id, $args ) {

        // Handle shared drives
        if ( 'shared-drives' === $folder_id ) {
            return $this->get_shared_drives( $folder_account_id );
        }

        // A listing ListingCache validated in this request: no Drive request needed
        $list_key = $folder_account_id . ':' . $folder_id;
        if ( empty( $args['q'] ) && isset( ListingCache::$hits[ $list_key ] ) ) {
            $files = [];
            foreach ( ListingCache::$hits[ $list_key ] as $item ) {
                $mapped = Helpers::file_map( $item, $folder_account_id );
                if ( ! empty( $mapped['id'] ) ) { $files[] = $mapped; }
            }
            return $files;
        }

        $listed = [];

        // Build query parameters
        $params = $this->build_list_params( $folder_id, $args );
        $files  = [];

        // Paginate through all results
        do {
            try {
                $response            = $this->service->files->listFiles( $params );
                $page_token          = ! empty( $response->getNextPageToken() ) ? $response->getNextPageToken() : '';
                $params['pageToken'] = $page_token;

                $items = $response->getFiles();

                if ( ! empty( $items ) ) {
                    foreach ( $items as $item ) {
                        if ( Access::$current ) { Access::$current->remember_server_file( $item, $folder_account_id ); }
                        $listed[] = $item;
                        $mapped = Helpers::file_map( $item, $folder_account_id );
                        if ( ! empty( $mapped['id'] ) ) { $files[] = $mapped; }
                    }
                }

            } catch ( \Exception $e ) {
                error_log( 'IGD: Failed to fetch files from server - ' . $e->getMessage() );
                if ( Access::$current ) { throw $e; }
                return [];
            }
        } while ( ! empty( $page_token ) );

        if ( empty( $args['q'] ) ) {
            self::$listed[ $list_key ] = $listed;
        }

        return $files;
    }

    /**
     * Build parameters for files list API call.
     *
     * @param string $folder_id The folder ID.
     * @param array $args Request arguments.
     *
     * @return array API parameters.
     */
    private function build_list_params( $folder_id, $args ) {

        $folder   = $args['folder'];
        $drive_id = $this->resolve_folder_drive_id( $folder );

        $params = [
                'fields'                    => $this->list_fields,
                'pageSize'                  => 1000,
                'orderBy'                   => ! empty( $args['orderBy'] ) ? $args['orderBy'] : '',
                'pageToken'                 => '',
                'supportsAllDrives'         => true,
                'includeItemsFromAllDrives' => ! empty( $drive_id ),
                'corpora'                   => ! empty( $drive_id ) ? 'drive' : 'user',
        ];

        if ( ! empty( $drive_id ) ) {
            $params['driveId'] = $drive_id;
        }

        if ( ! empty( $this->account['scope'] ) && $this->account['scope'] === 'app_folder' ) {
            $params['spaces'] = 'drive';
        }

        // Build query based on folder ID
        $params['q'] = $this->build_query( $folder_id, $args['q'] );

        return $params;
    }

    /**
     * Resolve the shared drive ID for a folder when older saved folder data is
     * missing driveId.
     *
     * @param array $folder Folder data.
     *
     * @return string
     */
    public function resolve_folder_drive_id( $folder ) {

        if ( ! empty( $folder['driveId'] ) ) {
            return $folder['driveId'];
        }

        if ( empty( $folder['id'] ) ) {
            return '';
        }

        $folder_id   = $folder['id'];
        $special_ids = [ 'root', 'computers', 'shared-drives', 'shared', 'starred' ];

        if ( in_array( $folder_id, $special_ids, true ) || $folder_id === ( $this->account['root_id'] ?? '' ) ) {
            return '';
        }

        $file = $this->get_file_by_id( $folder_id, true );

        return ! empty( $file['driveId'] ) ? $file['driveId'] : '';
    }

    /**
     * Build Google Drive query string.
     *
     * @param string $folder_id The folder ID.
     * @param string $search_q Optional search query.
     *
     * @return string Query string for API.
     */
    private function build_query( $folder_id, $search_q = '' ) {

        if ( ! empty( $search_q ) ) {
            return $search_q;
        }

        // Query mapping for special folders
        $query_map = [
                'computers' => "'me' in owners and mimeType='application/vnd.google-apps.folder' and trashed=false",
                'shared'    => 'sharedWithMe=true and trashed=false',
                'starred'   => 'starred=true and trashed=false',
        ];

        if ( isset( $query_map[ $folder_id ] ) ) {
            return $query_map[ $folder_id ];
        }

        return "trashed=false and '$folder_id' in parents";
    }

    public function apply_filters_and_sorting( $files, $filters, $sort ) {

        // Apply filters
        if ( ! empty( $filters ) ) {
            $files = Helpers::filter_files( $files, $filters );
        }

        // Apply sorting
        if ( ! empty( $sort ) ) {
            $files = Helpers::sort_files( $files, $sort );
        }

        return $files;
    }

    /**
     * Insert and process files for caching.
     *
     * Filters, reformats, and caches files from the server.
     *
     * @param array $files Files to process.
     * @param string $folder_id Parent folder ID.
     * @param string $folder_account_id Account ID for the folder.
     *
     * @return array Processed files.
     */
    public function insert_files( $files, $folder_id, $folder_account_id ) {
        // Filter computers folder files
        $files = $this->filter_computers_folder( $files, $folder_id );

        // Reformat shortcuts
        $files = $this->reformat_shortcuts( $files );

        // Cache files if folder ID exists
        if ( $folder_id ) {
            Files::set( $files, $folder_id );
            Helpers::update_cached_folders( $folder_id, $folder_account_id );
        }

        return $files;
    }

    /**
     * Filter files for computers folder.
     *
     * @param array $files Files to filter.
     * @param string $folder_id Folder ID.
     *
     * @return array Filtered files.
     */
    private function filter_computers_folder( $files, $folder_id ) {
        if ( 'computers' !== $folder_id ) {
            return $files;
        }

        return array_values( array_filter( $files, function ( $file ) {
            return empty( $file['parents'] ) && empty( $file['shared'] );
        } ) );
    }

    /**
     * Reformat shortcuts with metadata from original files.
     *
     * Adds iconLink, thumbnailLink, and metadata to shortcuts
     * from their target files.
     *
     * @param array $files Files to reformat.
     *
     * @return array Reformatted files.
     */
    public function reformat_shortcuts( $files ) {
        array_walk( $files, function ( &$file ) {
            // Skip if not a shortcut or if it's a directory
            if ( empty( $file['shortcutDetails'] ) || Helpers::is_dir( $file ) ) {
                return;
            }

            // Get original file data
            $original_file = $this->get_file_by_id( $file['shortcutDetails']['targetId'] );

            if ( ! $original_file ) {
                return;
            }

            // Copy metadata from original file
            $file['iconLink']      = $original_file['iconLink'] ?? null;
            $file['thumbnailLink'] = $original_file['thumbnailLink'] ?? null;

            if ( ! empty( $original_file['metaData'] ) ) {
                $file['metaData'] = $original_file['metaData'];
            }
        } );

        return $files;
    }

    public function get_shared_drives( $folder_account_id = null ) {

        $params = [
                'fields'    => 'kind,nextPageToken,drives(kind,id,name,capabilities,backgroundImageFile,backgroundImageLink,createdTime,hidden)',
                'pageSize'  => 100,
                'pageToken' => '',
        ];

        // Get all files in folder
        $files = [];

        do {
            try {
                $response            = $this->service->drives->listDrives( $params );
                $items               = $response->getDrives();
                $page_token          = ! empty( $response->getNextPageToken() ) ? $response->getNextPageToken() : '';
                $params['pageToken'] = $page_token;

                if ( ! empty( $items ) ) {
                    foreach ( $items as $drive ) {
                        $file = Helpers::drive_map( $drive, $folder_account_id );

                        $files[] = $file;
                    }
                }

            } catch ( \Exception $ex ) {
                error_log( $ex->getMessage() );

                return [];
            }
        } while ( ! empty( $page_token ) );


        return $files;

    }

    /**
     * Get file by ID from cache or server.
     *
     * @param string $id File ID.
     * @param bool $from_server Force fetching from server.
     *
     * @return array|false File data or false if not found.
     */
    public function get_file_by_id( $id, $from_server = false ) {

        if ( Access::$current ) {
            if ( 'shared-drives' === $id && Access::$current->unrestricted( $this->account_id ) ) {
                return $this->get_shared_drives( $this->account_id );
            }
            return Access::$current->file( $id, $this->account_id );
        }

        if ( 'shared-drives' === $id ) {
            return $this->get_shared_drives( $this->account_id );
        }

        // Get cached file
        if ( ! $from_server ) {
            $file = Files::get_file_by_id( $id );
        }

        // If no cached file or forcing server fetch
        if ( empty( $file ) || $from_server ) {
            $file = $this->fetch_file_from_server( $id );
        }

        return $file;
    }

    /**
     * Fetch a single file from Google Drive server.
     *
     * @param string $id File ID.
     *
     * @return array|false File data or false if error.
     */
    private function fetch_file_from_server( $id ) {
        self::$last_lookup_error = 0;

        try {
            $rest = class_exists( 'IGDGoogle_Http_REST' );

            if ( $rest ) {
                \IGDGoogle_Http_REST::$lastErrorCode = 0;
            }

            $item = $this->service->files->get( $id, [
                    'supportsAllDrives' => true,
                    'fields'            => $this->file_fields,
            ] );

            // Check if file exists and is not trashed
            if ( ! $this->is_valid_file( $item ) ) {
                $code    = $rest ? (int) \IGDGoogle_Http_REST::$lastErrorCode : 0;
                $trashed = is_object( $item ) && method_exists( $item, 'getId' ) && ! empty( $item->getId() ) && ! empty( $item->trashed );

                // Drive answers every failed lookup with an error body. Only "not found" (or a trashed file)
                // means the file is gone; a rate limit or an expired token says nothing about the file.
                if ( 404 === $code || $trashed ) {
                    self::$last_lookup_error = 404;

                    Files::delete( [ 'id' => $id ] );
                    Helpers::delete_thumbnails( [ $id ] );

                    do_action( 'igd_trash_detected', $id, $this->account_id );
                } else {
                    self::$last_lookup_error = $code ?: 500;
                }

                return false;
            }

            // Map and cache file
            $file = Helpers::file_map( $item, $this->account_id );
            Files::add_file( $file );

            return $file;

        } catch ( \Exception $e ) {
            self::$last_lookup_error = (int) $e->getCode() ?: 500;

            Helpers::debug_log( 'Get file by id: ' . $e->getMessage() );

            return false;
        }
    }

    /**
     * Check if file object is valid (exists and not trashed).
     *
     * @param object $item File object from API.
     *
     * @return bool True if file is valid.
     */
    private function is_valid_file( $item ) {
        if ( ! is_object( $item ) || ! method_exists( $item, 'getId' ) ) {
            return false;
        }

        if ( empty( $item->getId() ) ) {
            return false;
        }

        if ( $item->trashed ) {
            return false;
        }

        return true;
    }

    /**
     * Get file by name from cache or server.
     *
     * @param string $name File name.
     * @param string|array $parent_folder Parent folder ID or array.
     * @param bool $from_server Force fetching from server.
     *
     * @return array|false File data or false if not found.
     */
    public function get_file_by_name( $name, $parent_folder = '', $from_server = false ) {
        $folder_id = isset( $parent_folder['id'] ) ? $parent_folder['id'] : $parent_folder;

        $file = ! $from_server ? Files::get_file_by_name( $name, $folder_id ) : null;

        if ( empty( $file ) || $from_server ) {
            $file = $this->fetch_file_by_name_from_server( $name, $folder_id );
        }

        return $file;
    }

    /**
     * Fetch file by name from Google Drive server.
     *
     * @param string $name File name.
     * @param string $folder_id Parent folder ID.
     *
     * @return array|false File data or false if not found.
     */
    private function fetch_file_by_name_from_server( $name, $folder_id ) {
        $args = [
                'fields'            => $this->list_fields,
                'supportsAllDrives' => true,
                'pageSize'          => 1,
                'q'                 => "name = '" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $name ) . "' and trashed = false",
        ];

        if ( ! empty( $folder_id ) ) {
            $args['q'] .= " and '{$folder_id}' in parents";
        }

        try {
            $response = $this->service->files->listFiles( $args );

            if ( ! method_exists( $response, 'getFiles' ) ) {
                return false;
            }

            $files = $response->getFiles();

            if ( empty( $files ) ) {
                return false;
            }

            $item = $files[0];

            // Check if file is in trash
            if ( $item->trashed ) {
                do_action( 'igd_trash_detected', $item->id, $this->account_id );

                return false;
            }

            $file = Helpers::file_map( $item, $this->account_id );
            Files::add_file( $file );

            return $file;

        } catch ( \Exception $e ) {
            Helpers::debug_log( 'Get file by name: ' . $e->getMessage() );

            return false;
        }
    }

    /**
     * Create a new folder in Google Drive.
     *
     * @param string $folder_name Name for the new folder.
     * @param string $parent_id Parent folder ID (defaults to root).
     *
     * @return array|string Newly created folder data or error message.
     */
    public function new_folder( $folder_name, $parent_id ) {

        if ( empty( $parent_id ) ) {
            $parent_id = Account::instance()->get_root_id();
        }

        try {
            $params = [
                    'fields'            => $this->file_fields,
                    'supportsAllDrives' => true,
            ];

            $folder_metadata = new \IGDGoogle_Service_Drive_DriveFile( [
                    'name'     => $folder_name,
                    'parents'  => [ $parent_id ],
                    'mimeType' => 'application/vnd.google-apps.folder',
            ] );

            $response = $this->service->files->create( $folder_metadata, $params );

            // Map and cache new folder
            $item = Helpers::file_map( $response, $this->account_id );
            Files::add_file( $item, $parent_id );

            // Insert log
            do_action( 'igd_insert_log', [
                    'type'      => 'folder',
                    'file_id'   => $item['id'],
                    'file_name' => $item['name'],
                    'file_type' => $item['type'],
                    'account'   => $this->account_id,
            ] );

            return $item;

        } catch ( \Exception $e ) {
            error_log( 'IGD SDK ERROR - NEW FOLDER: ' . $e->getMessage() );

            return sprintf( 'An error occurred: %s', $e->getMessage() );
        }
    }

    /**
     * Move files to a new parent folder.
     *
     * @param array $file_ids Array of file IDs to move.
     * @param string $new_parent_id New parent folder ID (defaults to root).
     *
     * @return string|void Error message or void on success.
     */
    public function move_file( $file_ids, $new_parent_id = null ) {
        if ( empty( $new_parent_id ) ) {
            $new_parent_id = Account::instance()->get_root_id();
        }

        if ( empty( $file_ids ) || ! is_array( $file_ids ) ) {
            return 'No files to move.';
        }

        try {
            $empty_metadata = new \IGDGoogle_Service_Drive_DriveFile();

            foreach ( $file_ids as $file_id ) {
                $this->move_single_file( $file_id, $new_parent_id, $empty_metadata );
            }

        } catch ( \Exception $e ) {
            return sprintf( 'An error occurred: %s', $e->getMessage() );
        }
    }

    /**
     * Move a single file to a new parent folder.
     *
     * @param string $file_id File ID.
     * @param string $new_parent_id New parent folder ID.
     * @param \IGDGoogle_Service_Drive_DriveFile $empty_metadata Empty metadata object.
     */
    private function move_single_file( $file_id, $new_parent_id, $empty_metadata ) {
        // Retrieve the existing parents
        $file = $this->get_file_by_id( $file_id );

        if ( ! $file ) {
            return;
        }

        $previous_parents = join( ',', $file['parents'] );

        // Move the file to the new folder
        $response = $this->service->files->update( $file_id, $empty_metadata, [
                'addParents'        => $new_parent_id,
                'supportsAllDrives' => true,
                'removeParents'     => $previous_parents,
                'fields'            => $this->file_fields,
        ] );

        // Update cached file
        if ( method_exists( $response, 'getId' ) ) {
            Files::update_file(
                    [
                            'parent_id' => $new_parent_id,
                            'data'      => serialize( Helpers::file_map( $response, $this->account_id ) ),
                    ],
                    [ 'id' => $file_id ]
            );

            // Insert log
            do_action( 'igd_insert_log', [
                    'type'      => 'move',
                    'file_id'   => $file_id,
                    'file_name' => $response->getName(),
                    'file_type' => $response->getMimeType(),
                    'account'   => $this->account_id,
            ] );
        }
    }

    /**
     * Rename a file.
     *
     * @param string $name New file name.
     * @param string $file_id File ID to rename.
     *
     * @return \IGDGoogle_Http_Request|\IGDGoogle_Service_Drive_DriveFile|string Updated file or error message.
     */
    public function rename( $name, $file_id ) {
        try {
            $file_metadata = new \IGDGoogle_Service_Drive_DriveFile();
            $file_metadata->setName( $name );

            // Update file name in Google Drive
            $response = $this->service->files->update( $file_id, $file_metadata, [
                    'fields'            => $this->file_fields,
                    'supportsAllDrives' => true,
            ] );

            // Update cached file
            if ( method_exists( $response, 'getId' ) ) {

                Files::update_file( [
                        'name' => $name,
                        'data' => serialize( Helpers::file_map( $response, $this->account_id ) ),
                ], [ 'id' => $file_id ] );

                // Insert log
                do_action( 'igd_insert_log', [
                        'type'      => 'rename',
                        'file_id'   => $file_id,
                        'file_name' => $name,
                        'file_type' => $response->getMimeType(),
                        'account'   => $this->account_id,
                ] );
            }

            return $response;

        } catch ( \Exception $e ) {
            return sprintf( 'An error occurred: %s', $e->getMessage() );
        }
    }

    /**
     * Rename multiple files on form submit
     *
     * @param $files
     *
     * @return array|string
     */
    public function rename_files( $files ) {

        try {
            $this->client->setUseBatch( true );
            $batch = new \IGDGoogle_Http_Batch( $this->client );

            foreach ( $files as $file ) {
                $name    = $file['name'];
                $file_id = $file['id'];


                $file_met_data = new \IGDGoogle_Service_Drive_DriveFile();
                $file_met_data->setName( $name );

                // Move the file to the new folder
                $batch->add( $this->service->files->update( $file_id, $file_met_data, array(
                        'fields'            => $this->file_fields,
                        'supportsAllDrives' => true,
                ) ) );

            }

            $batch_result = $batch->execute();
            $this->client->setUseBatch( false );

            $renamed_files = [];
            foreach ( $batch_result as $file ) {
                if ( method_exists( $file, 'getId' ) ) {
                    $file = Helpers::file_map( $file, $this->account_id );

                    Files::update_file( [
                            'name' => $file['name'],
                            'data' => serialize( $file ),
                    ], [ 'id' => $file['id'] ] );

                    $renamed_files[] = $file;
                }
            }

            return $renamed_files;

        } catch ( \Exception $e ) {
            return "An error occurred: " . $e->getMessage();
        } finally {
            $this->client->setUseBatch( false );
        }

    }

    public function update_description( $file_id, $description ) {
        try {

            $file = new \IGDGoogle_Service_Drive_DriveFile();
            $file->setDescription( $description );

            // Move the file to the new folder
            $update_file = $this->service->files->update( $file_id, $file, array(
                    'fields'            => $this->file_fields,
                    'supportsAllDrives' => true,
            ) );

            // Insert log
            do_action( 'igd_insert_log', [
                    'type'      => 'description',
                    'file_id'   => $file_id,
                    'file_name' => $update_file->getName(),
                    'file_type' => $update_file->getMimeType(),
                    'account'   => $this->account_id,
            ] );

            // Update cached file
            if ( $update_file->getId() ) {
                $update_file = Helpers::file_map( $update_file, $this->account_id );

                Files::update_file( [ 'data' => serialize( $update_file ) ], [ 'id' => $file_id ] );

                return $update_file;
            }

        } catch ( \Exception $e ) {
            return "An error occurred: " . $e->getMessage();
        }
    }

    public function copy( $files, $parent_id = null ) {

        try {
            $this->client->setUseBatch( true );

            $batch          = new \IGDGoogle_Http_Batch( $this->client );
            $file_meta_data = new \IGDGoogle_Service_Drive_DriveFile();

            foreach ( $files as $file ) {

                $file_meta_data->setName( 'Copy of ' . $file['name'] );

                if ( ! empty( $parent_id ) ) {
                    $file_meta_data->setParents( [ $parent_id ] );
                }

                $batch->add( $this->service->files->copy( $file['id'], $file_meta_data, [
                        'fields'            => $this->file_fields,
                        'supportsAllDrives' => true,
                ] ) );
            }

            $batch_result = $batch->execute();
            $this->client->setUseBatch( false );

            $copied_files = [];
            foreach ( $batch_result as $file ) {
                if ( method_exists( $file, 'getId' ) ) {

                    $file = Helpers::file_map( $file, $this->account_id );
                    Files::add_file( $file );

                    $copied_files[] = $file;

                    // Insert log
                    do_action( 'igd_insert_log', [
                            'type'      => 'copy',
                            'file_id'   => $file['id'],
                            'file_name' => $file['name'],
                            'file_type' => $file['type'],
                            'account'   => $this->account_id,
                    ] );

                }
            }

            $this->client->setUseBatch( false );

            return $copied_files;

        } catch ( \Exception $e ) {
            $this->client->setUseBatch( false );

            return "An error occurred: " . $e->getMessage();
        }
    }

    /**
     * Delete files (move to trash).
     *
     * @param array $file_ids Array of file IDs to delete.
     *
     * @return array|\WP_Error Per-file outcomes.
     */
    public function delete( $file_ids ) {
        $deleted = [];
        $failed = [];
        if ( ! is_array( $file_ids ) || empty( $file_ids ) ) {
            return new \WP_Error( 'igd_delete_failed', __( 'No files to delete.', 'integrate-google-drive' ) );
        }
        try {
            // Fetch metadata before enabling SDK batch mode (which defers GET requests too).
            $files = [];
            foreach ( $file_ids as $id ) {
                $files[$id] = Access::$current ? Access::$current->file( $id, $this->account_id, false ) : $this->get_file_by_id( $id, true );
            }
            $this->client->setUseBatch( true );
            $batch = new \IGDGoogle_Http_Batch( $this->client );
            foreach ( $file_ids as $id ) {
                $trashed = new \IGDGoogle_Service_Drive_DriveFile();
                $trashed->setTrashed( true );
                $batch->add( $this->service->files->update( $id, $trashed, [ 'supportsAllDrives' => true, 'fields' => 'id,trashed' ] ), $id );
            }
            $results = $batch->execute();
            foreach ( $file_ids as $id ) {
                $result = $results['response-' . $id] ?? $results[$id] ?? null;
                if ( ! is_object( $result ) || $result instanceof \Exception || ! method_exists( $result, 'getId' ) || (string) $result->getId() !== (string) $id || ! $result->getTrashed() ) {
                    $failed[] = $id;
                    continue;
                }
                $deleted[] = $id;
                Files::delete( [ 'id' => $id ] );
                do_action( 'igd_insert_log', [
                    'type' => 'delete', 'file_id' => $id, 'account' => $this->account_id,
                    'file_name' => $files[$id]['name'] ?? '', 'file_type' => $files[$id]['type'] ?? '',
                ] );
                do_action( 'igd_delete_file', $id, $this->account_id );
            }
        } catch ( \Exception $e ) {
            $failed = array_values( array_diff( $file_ids, $deleted ) );
        } finally {
            $this->client->setUseBatch( false );
        }
        $result = [ 'deleted' => $deleted, 'failed' => $failed ];
        return $failed ? new \WP_Error( 'igd_delete_failed', __( 'Some files could not be deleted.', 'integrate-google-drive' ), $result ) : $result;
    }

    /**
     * Get or create the plugin Application Folder in Google Drive.
     *
     * This folder is used exclusively by the Integrate Google Drive plugin
     * to store and manage files created via the plugin.
     *
     * @return array|false Mapped folder data on success, false on failure.
     */
    public function get_app_folder() {

        /*
         * Step 2: Search Drive for an existing app folder using appProperties
         */
        $params = [
                'q'                         => "appProperties has { key='IGDApp' and value='true' } and mimeType = 'application/vnd.google-apps.folder' and trashed = false",
                'fields'                    => $this->list_fields,
                'pageSize'                  => 1,
                'supportsAllDrives'         => true,
                'includeItemsFromAllDrives' => true,
                'corpora'                   => 'allDrives',
        ];

        try {
            $response = $this->service->files->listFiles( $params );
        } catch ( \Exception $e ) {
            Helpers::debug_log( 'Search app folder: ' . $e->getMessage() );

            return false;
        }

        $items = $response->getFiles();

        /*
         * Step 3: If found, return mapped folder
         */
        if ( ! empty( $items ) ) {
            return Helpers::file_map( reset( $items ), $this->account_id );
        }

        /*
         * Step 4: Create the app folder if it does not exist
         */
        $site_name = get_bloginfo( 'name' );
        $site_url  = get_home_url();

        $folder = new \IGDGoogle_Service_Drive_DriveFile();

        $folder->setName( sprintf( 'Integrate Google Drive – Website Folder (%s)', $site_name ) );

        $folder->setMimeType( 'application/vnd.google-apps.folder' );

        $folder->setDescription( sprintf( "This folder is used by the Integrate Google Drive plugin for WordPress. Only files created or uploaded through the plugin will be accessible. If you need full access to your Google Drive, reconnect your Google account with the appropriate permissions. You may rename or move this folder freely. Created by the website: %s", $site_url ) );

        // Mark folder as plugin-owned
        $folder->setAppProperties( [ 'IGDApp' => 'true', ] );

        // Optional branding color
        $folder->setFolderColorRgb( '#2FB44B' );

        try {
            $created = $this->service->files->create( $folder, [ 'supportsAllDrives' => true ] );
        } catch ( \Exception $e ) {
            error_log( '[IGD] Failed to create app folder: ' . $e->getMessage() );

            return false;
        }

        return Helpers::file_map( $created, $this->account_id );
    }

    /**
     * Get singleton instance of the App class.
     *
     * @param string|null $account_id The account ID to use.
     *
     * @return App The singleton instance.
     */
    public static function instance( $account_id = null ) {
        if ( is_null( self::$instance ) || self::$instance->account_id !== $account_id ) {
            self::$instance = new self( $account_id );
        }

        return self::$instance;
    }

    /**
     * Render the File Browser interface.
     */
    public static function view() { ?>
        <div id="igd-app" class="igd-app"></div>
    <?php }

    /**
     * Get the Google Drive Service instance.
     *
     * @return \IGDGoogle_Service_Drive
     */
    public function getService() {
        return $this->service;
    }


}
