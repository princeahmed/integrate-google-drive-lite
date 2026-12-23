<?php

namespace IGD;


defined( 'ABSPATH' ) || exit;

class Ajax {

	private static $instance = null;

	public function __construct() {

		// Module requests
		ModuleAjax::instance();

		// Admin requests
		AdminAjax::instance();

		/*--- Admin Actions ---*/

		// Handle Ajax
		add_action( 'wp_ajax_igd_get_parent_folders', array( $this, 'get_parent_folders' ) );

		/*--- Frontend Actions ---*/

		// Search Files
		add_action( 'wp_ajax_igd_search_files', [ $this, 'search_files' ] );
		add_action( 'wp_ajax_nopriv_igd_search_files', [ $this, 'search_files' ] );

		// Get child folders
		add_action( 'wp_ajax_igd_get_child_files', [ $this, 'get_child_files' ] );
		add_action( 'wp_ajax_nopriv_igd_get_child_files', [ $this, 'get_child_files' ] );

		// Get File
		add_action( 'wp_ajax_igd_get_file', [ $this, 'get_file' ] );
		add_action( 'wp_ajax_nopriv_igd_get_file', [ $this, 'get_file' ] );

		// Delete Files
		add_action( 'wp_ajax_igd_delete_files', [ $this, 'delete_files' ] );
		add_action( 'wp_ajax_nopriv_igd_delete_files', [ $this, 'delete_files' ] );

		// Preview Content
		add_action( 'wp_ajax_igd_preview', [ $this, 'preview' ] );
		add_action( 'wp_ajax_nopriv_igd_preview', [ $this, 'preview' ] );

		// Download file
		add_action( 'wp_ajax_igd_download', [ $this, 'download' ] );
		add_action( 'wp_ajax_nopriv_igd_download', [ $this, 'download' ] );
		add_action( 'wp_ajax_igd_create_download_link', [ $this, 'create_download_link' ] );
		add_action( 'wp_ajax_nopriv_igd_create_download_link', [ $this, 'create_download_link' ] );

		// Get download status
		add_action( 'wp_ajax_igd_download_status', [ $this, 'get_download_status' ] );
		add_action( 'wp_ajax_nopriv_igd_download_status', [ $this, 'get_download_status' ] );

		// Get upload direct url
		add_action( 'wp_ajax_igd_get_upload_url', [ $this, 'get_upload_url' ] );
		add_action( 'wp_ajax_nopriv_igd_get_upload_url', [ $this, 'get_upload_url' ] );

		// Stream
		add_action( 'wp_ajax_igd_stream', [ $this, 'stream_content' ] );
		add_action( 'wp_ajax_nopriv_igd_stream', [ $this, 'stream_content' ] );

		// Get Files
		add_action( 'wp_ajax_igd_get_files', [ $this, 'get_files' ] );
		add_action( 'wp_ajax_nopriv_igd_get_files', [ $this, 'get_files' ] );

		// Remove uploaded files
		add_action( 'wp_ajax_igd_upload_remove_file', [ $this, 'remove_upload_file' ] );
		add_action( 'wp_ajax_nopriv_igd_upload_remove_file', [ $this, 'remove_upload_file' ] );

		// Upload post process
		add_action( 'wp_ajax_igd_file_uploaded', [ $this, 'upload_post_process' ] );
		add_action( 'wp_ajax_nopriv_igd_file_uploaded', [ $this, 'upload_post_process' ] );

		// Move File
		add_action( 'wp_ajax_igd_move_file', [ $this, 'move_file' ] );
		add_action( 'wp_ajax_nopriv_igd_move_file', [ $this, 'move_file' ] );

		// Rename File
		add_action( 'wp_ajax_igd_rename_file', [ $this, 'rename_file' ] );
		add_action( 'wp_ajax_nopriv_igd_rename_file', [ $this, 'rename_file' ] );

		// Copy Files
		add_action( 'wp_ajax_igd_copy_file', [ $this, 'copy_file' ] );
		add_action( 'wp_ajax_nopriv_igd_copy_file', [ $this, 'copy_file' ] );

		// New Folder
		add_action( 'wp_ajax_igd_new_folder', [ $this, 'new_folder' ] );
		add_action( 'wp_ajax_nopriv_igd_new_folder', [ $this, 'new_folder' ] );

		// Switch Account
		add_action( 'wp_ajax_igd_switch_account', [ $this, 'switch_account' ] );
		add_action( 'wp_ajax_nopriv_igd_switch_account', [ $this, 'switch_account' ] );

		// Create Doc
		add_action( 'wp_ajax_igd_create_doc', [ $this, 'create_doc' ] );
		add_action( 'wp_ajax_nopriv_igd_create_doc', [ $this, 'create_doc' ] );

		// Update Description
		add_action( 'wp_ajax_igd_update_description', [ $this, 'update_description' ] );
		add_action( 'wp_ajax_nopriv_igd_update_description', [ $this, 'update_description' ] );

	}

	/**
	 * Get the Google Drive files and folders
	 *
	 * @return void
	 */
	public function get_files() {
		$this->check_nonce();
		$access = Access::authorize( 'get_files' );
		$posted = $_POST['data'] ?? [];
		if ( ! is_array( $posted ) || ( isset( $posted['folder'] ) && ! is_array( $posted['folder'] ) ) ) { Access::deny(); }
		$account = $access->account( $posted['folder']['accountId'] ?? '' );

		// Folder listings: reuse a cached listing while the Drive changes feed shows nothing in it changed.
		$requested = is_scalar( $posted['folder']['id'] ?? '' ) ? (string) ( $posted['folder']['id'] ?? '' ) : '';
		$list_key  = '' !== $requested ? $requested : (string) $access->default_folder( $account );
		$refresh   = ! empty( $posted['refresh'] );
		$hit       = $refresh ? null : ListingCache::get( $account, $list_key );
		if ( $refresh ) {
			ListingCache::forget( $account, $list_key );
		}
		if ( $hit ) {
			foreach ( ListingCache::objects( array_values( $hit['meta'] ), $account ) as $item ) {
				$access->remember_validated_file( $item, $account );
			}
			$children = ListingCache::objects( $hit['children'], $account );
			foreach ( $children as $item ) {
				$access->remember_validated_file( $item, $account );
			}
			ListingCache::$hits[ $account . ':' . ( $hit['listed'] ?? $list_key ) ] = $children;
		}

		$folder = $access->folder( $posted['folder']['id'] ?? '', $account );
		$listed = ! empty( $folder['shortcutDetails']['targetId'] ) ? (string) $folder['shortcutDetails']['targetId'] : (string) $folder['id'];
		$drive  = (string) ( $folder['driveId'] ?? '' );
		$gen    = $hit ? 0 : ListingCache::begin( $account, $drive );

		$args = [
			'folder' => $folder, 'from_server' => $refresh,
			'sort' => is_array( $posted['sort'] ?? null ) ? Helpers::sanitize_array( $posted['sort'] ) : [ 'sortBy' => 'name', 'sortDirection' => 'asc' ],
			'filters' => $access->is_admin() ? ( $posted['filters'] ?? [] ) : ( $access->config()['filters'] ?? [] ),
		];
		// Request q, shortcutDetails and parents must never redefine the authorized scope.
		try {
			$data = App::instance( $account )->get_files( $args );
			if ( 'shared-drives' !== $folder['id'] ) { $data['files'] = $access->filter_files( $data['files'] ?? [], $account ); }
			if ( empty( $posted['skipBreadcrumbs'] ) ) { $data['breadcrumbs'] = Helpers::get_breadcrumb( $folder ); }

			// Keep this listing for the next request (folder, ancestors and children as Google returned them)
			if ( $gen && isset( App::$listed[ $account . ':' . $listed ] ) ) {
				$children = App::$listed[ $account . ':' . $listed ];
				$meta     = array_diff_key( $access->metadata_for( $account ), array_flip( array_map( static function ( $item ) { return (string) $item->getId(); }, $children ) ) );
				ListingCache::save( $account, $list_key, $drive, $gen, $meta, $children, $listed );
			}
		} catch ( \Exception $e ) {
			wp_send_json_error( __( 'Unable to retrieve files from Google Drive.', 'integrate-google-drive' ), 502 );
		}
		wp_send_json_success( $data );
	}

	public function search_files() {
		$this->check_nonce();
		$access = Access::authorize( 'search_files' );
		$account = $access->account( $_POST['accountId'] ?? '' );
		$posted = Helpers::sanitize_array( $_POST );
		$posted['folders'] = $access->search_folders( $posted['folders'] ?? [], $account );
		$posted['filters'] = $access->is_admin() ? ( $posted['filters'] ?? [] ) : ( $access->config()['filters'] ?? [] );
		try {
			// Warm-up only: prepare the search folder tree so the first real search is fast.
			if ( ! empty( $posted['warmOnly'] ) ) {
				wp_send_json_success( [ 'folders' => Search::instance( $account )->warm( $posted['folders'] ) ] );
			}

			$files = Search::instance( $account )->get_files( $posted );
			$files = $access->filter_files( $files, $account );
		} catch ( \Exception $e ) {
			wp_send_json_error( __( 'Unable to search Google Drive.', 'integrate-google-drive' ), 502 );
		}
		wp_send_json_success( $files );
	}

	public function get_child_files() {
		$this->check_nonce();
		$access = Access::authorize( 'get_files' );
		$folder = $_POST['folder'] ?? [];
		if ( ! is_array( $folder ) ) { Access::deny(); }
		$account = $access->account( $folder['accountId'] ?? '' );
		$folder = $access->folder( $folder['id'] ?? '', $account );
		try { $files = Helpers::get_all_child_folders( $folder ); }
		catch ( \Exception $e ) { wp_send_json_error( __( 'Unable to retrieve folders.', 'integrate-google-drive' ), 502 ); }
		wp_send_json_success( $files );
	}

	public function get_file() {
		$this->check_nonce();
		$access = Access::authorize( 'get_file' );
		$account = $access->account( $_POST['accountId'] ?? '' );
		wp_send_json_success( $access->file( $_POST['id'] ?? '', $account ) );
	}

	public function get_parent_folders() {

		$this->check_nonce();

		if ( empty( $_POST['folder'] ) ) {
			return;
		}

		$access = Access::authorize( 'get_files' );
		$posted = $_POST['folder'];
		if ( ! is_array( $posted ) ) { Access::deny(); }
		$account = $access->account( $posted['accountId'] ?? '' );
		$folder = $access->folder( $posted['id'] ?? '', $account );

		$folders = Helpers::get_grouped_parent_folders( $folder );

		wp_send_json_success( $folders );
	}

	public function delete_files() {
		$this->check_nonce();
		$access = Access::authorize( 'delete_files' );
		$account = $access->account( $_POST['account_id'] ?? '' );
		$ids = $_POST['file_ids'] ?? [];
		if ( ! is_array( $ids ) || ! $ids ) { Access::deny(); }
        $files = [];
		foreach ( $ids as $id ) { $files[] = $access->file( $id, $account, false ); }
		$result = App::instance( $account )->delete( $ids );
		if ( is_wp_error( $result ) ) { wp_send_json_error( [ 'message' => $result->get_error_message(), 'result' => $result->get_error_data() ], 502 ); }
        Notifications::record_deletions( $access, $files );
		wp_send_json_success( $result );
	}

	public function new_folder() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		$access = Access::authorize( 'new_folder' );

		$folder_name = ! empty( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : '';
		$parent_id   = ! empty( $_POST['parent_id'] ) ? sanitize_text_field( $_POST['parent_id'] ) : '';
		$account_id  = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';

		$account_id = $access->account( $account_id );
		$parent_id = $access->folder( $parent_id, $account_id )['id'];
		$new_folder = App::instance( $account_id )->new_folder( $folder_name, $parent_id );

		$this->send_drive_result( $new_folder );
	}

	public function create_doc() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		$access = Access::authorize( 'create_doc' );

		$name       = ! empty( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : 'Untitled';
		$type       = ! empty( $_POST['type'] ) ? sanitize_text_field( $_POST['type'] ) : 'doc';
		$account_id = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';
		$folder_id  = ! empty( $_POST['folder_id'] ) ? sanitize_text_field( $_POST['folder_id'] ) : Account::instance()->get_root_id( $account_id );

		$account_id = $access->account( $account_id );
		$folder_id = $access->folder( $_POST['folder_id'] ?? '', $account_id )['id'];
		$mime_type = 'application/vnd.google-apps.document';
		if ( $type == 'sheet' ) {
			$mime_type = 'application/vnd.google-apps.spreadsheet';
		} elseif ( $type == 'slide' ) {
			$mime_type = 'application/vnd.google-apps.presentation';
		}

		try {
			$item = App::instance( $account_id )->getService()->files->create(
				new \IGDGoogle_Service_Drive_DriveFile( [
					'name'     => $name,
					'mimeType' => $mime_type,
					'parents'  => [ $folder_id ],
				] ), [
				'fields'            => '*',
				'supportsAllDrives' => true,
			] );

			// add new folder to cache
			$file = Helpers::file_map( $item, $account_id );

			// Insert log
			do_action( 'igd_insert_log', [
				'type'       => 'create',
				'file_id'    => $file['id'],
				'account_id' => $account_id,
				'file_name'  => $file['name'],
				'file_type'  => $file['type'],
			] );

			wp_send_json_success( $file );

		} catch ( \Exception $e ) {
			wp_send_json_error( array( 'error' => $e->getMessage() ) );
		}

	}

	public function copy_file() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		$access = Access::authorize( 'move_copy' );

		$files      = ! empty( $_POST['files'] ) ? Helpers::sanitize_array( $_POST['files'] ) : [];
		$folder_id  = ! empty( $_POST['folder_id'] ) ? sanitize_text_field( $_POST['folder_id'] ) : '';
		$account_id = ! empty( $files[0]['accountId'] ) ? sanitize_text_field( $files[0]['accountId'] ) : '';

		$account_id = $access->account( $account_id );
		if ( ! is_array( $files ) || ! $files ) { Access::deny(); }
		foreach ( $files as &$file ) {
			if ( ! is_array( $file ) || ( ! empty( $file['accountId'] ) && (string) $file['accountId'] !== $account_id ) ) { Access::deny(); }
			$file = $access->file( $file['id'] ?? '', $account_id );
		}
		unset( $file );
		$folder_id = $access->folder( $folder_id, $account_id )['id'];
		$copied_files = App::instance( $account_id )->copy( $files, $folder_id );

		$this->send_drive_result( $copied_files );
	}

	public function move_file() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		$access = Access::authorize( 'move_copy' );

		$file_ids   = ! empty( $_POST['file_ids'] ) ? Helpers::sanitize_array( $_POST['file_ids'] ) : '';
		$folder_id  = ! empty( $_POST['folder_id'] ) ? sanitize_text_field( $_POST['folder_id'] ) : '';
		$account_id = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';

		$account_id = $access->account( $account_id );
		if ( ! is_array( $file_ids ) || ! $file_ids ) { Access::deny(); }
		foreach ( $file_ids as $id ) { $access->file( $id, $account_id ); }
		$folder_id = $access->folder( $folder_id, $account_id )['id'];
		$this->send_drive_result( App::instance( $account_id )->move_file( $file_ids, $folder_id ) );
	}

	public function rename_file() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		$access = Access::authorize( 'rename' );

		$name       = ! empty( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : '';
		$file_id    = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		$account_id = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';

		$account_id = $access->account( $account_id );
		$access->file( $file_id, $account_id, false );
		$this->send_drive_result( App::instance( $account_id )->rename( $name, $file_id ) );
	}

	public function switch_account() {

		// Check nonce
		$this->check_nonce();

		// set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		$access = Access::authorize( 'switch_account' );

		$id = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		Account::instance()->set_active_account_id( $access->account( $id ) );

		wp_send_json_success();
	}

	public function preview() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$file_id    = sanitize_text_field( $_REQUEST['file_id'] );
		$account_id = sanitize_text_field( $_REQUEST['account_id'] );

		$popout = true;
		if ( isset( $_REQUEST['popout'] ) ) {
			$popout = filter_var( $_REQUEST['popout'], FILTER_VALIDATE_BOOLEAN );
		}

		if ( ! empty( $_REQUEST['direct_link'] ) ) {
			$popout = false;
		}

		$download = true;
		if ( isset( $_REQUEST['download'] ) ) {
			$download = filter_var( $_REQUEST['download'], FILTER_VALIDATE_BOOLEAN );
		}

		$access = Access::authorize( 'preview' );
		$account_id = $access->account( $account_id );
		$file = $access->file( $file_id, $account_id );

		$preview_url = Embeds::get_embed_url( $file, false, false, true, $popout, $download );

		if ( ! $preview_url ) {
			wp_send_json_error( 'Something went wrong! Preview is not available' );
		}

		wp_redirect( $preview_url );

		exit();
	}

	public function remove_upload_file() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$id         = ! empty( $_POST['id'] ) ? $_POST['id'] : '';
		$account_id = ! empty( $_POST['account_id'] ) ? $_POST['account_id'] : '';

		$is_woocommerce = ! empty( $_POST['isWooCommerceUploader'] ) ? filter_var( $_POST['isWooCommerceUploader'], FILTER_VALIDATE_BOOLEAN ) : false;
		$product_id     = ! empty( $_POST['wcProductId'] ) ? sanitize_text_field( $_POST['wcProductId'] ) : 0;
		$item_id        = ! empty( $_POST['wcItemId'] ) ? intval( $_POST['wcItemId'] ) : 0;

		$access = Access::authorize( 'upload' );
		$account_id = $access->account( $account_id );
		$id = Access::id( $id );
		$owned = $access->check_woocommerce( $id );
		if ( $owned ) {
			if ( ( $owned['accountId'] ?? '' ) !== $account_id ) { Access::deny(); }
			$access->file( $id, $account_id, false );
		} else {
			UploadReceipt::verify( $_POST['uploadReceipt'] ?? '', $id, $account_id, true );
		}
		$result = App::instance( $account_id )->delete( [ $id ] );
		if ( is_wp_error( $result ) ) { wp_send_json_error( $result->get_error_message(), 502 ); }
		UploadReceipt::consume( $_POST['uploadReceipt'] ?? '' );

		// Remove uploaded files from woocommerce order meta-data
		if ( $is_woocommerce ) {

			if ( $item_id ) {
				$files = array_filter( wc_get_order_item_meta( $item_id, '_igd_files', false ) );

				if ( ! empty( $files ) ) {
					foreach ( $files as $key => $file ) {
						if ( $file['id'] === $id ) {

							unset( $files[ $key ] );
						}
					}

					wc_update_order_item_meta( $item_id, '_igd_files', $files );
				}
			} else {

				//Remove uploaded files from wc session
				$files = WC()->session->get( 'igd_product_files_' . $product_id, [] );
				if ( ! empty( $files ) ) {

					foreach ( $files as $key => $file ) {
						if ( $file['id'] === $id ) {
							unset( $files[ $key ] );
						}
					}

					WC()->session->set( 'igd_product_files_' . $product_id, $files );

				}
			}
		}

		wp_send_json_success( [
			'success' => true,
		] );
	}

	public function upload_post_process() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		if ( ! is_array( $_POST['file'] ?? null ) ) { Access::deny(); }
		$file = Helpers::sanitize_array( $_POST['file'] );
		$account_id = ! empty( $file['accountId'] ) ? sanitize_text_field( $file['accountId'] ) : '';

		$access = Access::authorize( 'upload' );
		$account_id = $access->account( $account_id );
		$id = Access::id( $file['id'] ?? '' );
		$formatted_file = $access->is_admin() && empty( $_POST['uploadReceipt'] )
			? $access->file( $id, $account_id, false )
			: UploadReceipt::verify( $_POST['uploadReceipt'] ?? '', $id, $account_id );
		$file = $formatted_file;
		Files::add_file( $file );

		// Save uploaded files in the order meta-data for order-received page and my-account page
		$item_id    = ! empty( $_POST['wcItemId'] ) ? intval( $_POST['wcItemId'] ) : false;
		$product_id = ! empty( $_POST['wcProductId'] ) ? intval( $_POST['wcProductId'] ) : false;

		if ( $item_id ) {
			if ( function_exists( 'wc_add_order_item_meta' ) ) {
				wc_add_order_item_meta( $item_id, '_igd_files', $file );
			}
		} elseif ( $product_id ) {
			// Save uploaded files in the session for checkout page
			if ( function_exists( 'WC' ) ) {

				if ( ! WC()->session->has_session() ) {
					WC()->session->set_customer_session_cookie( true );
				}

				$files = WC()->session->get( 'igd_product_files_' . $product_id, [] );

				$files[] = $file;

				WC()->session->set( 'igd_product_files_' . $product_id, $files );

			}
		}

		do_action( 'igd_insert_log', [
			'type'       => 'upload',
			'file_id'    => $formatted_file['id'],
			'account_id' => $account_id,
			'file_name'  => $formatted_file['name'],
			'file_type'  => $formatted_file['type'],
		] );

		do_action( 'igd_upload_post_process', $formatted_file, $account_id );

		wp_send_json_success( $formatted_file );

	}

	public function get_upload_url() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		if ( isset( $_POST['data'] ) && ! is_array( $_POST['data'] ) ) { Access::deny(); }
		$data       = ! empty( $_POST['data'] ) ? Helpers::sanitize_array( $_POST['data'] ) : [];
		// Drive descriptions are plain text, not HTML; preserve ampersands and line breaks.
		$data['description'] = isset( $_POST['data']['description'] ) && is_string( $_POST['data']['description'] )
			? sanitize_textarea_field( wp_unslash( $_POST['data']['description'] ) ) : '';
		$account_id = ! empty( $data['accountId'] ) ? sanitize_text_field( $data['accountId'] ) : '';

		$access = Access::authorize( 'upload' );
		$account_id = $access->account( $account_id );
		$data['folderId'] = $access->folder( $data['folderId'] ?? '', $account_id )['id'];
		if ( ! $access->is_admin() ) {
			$config = $access->config();
			if ( ! empty( $data['overwrite'] ) && filter_var( $data['overwrite'], FILTER_VALIDATE_BOOLEAN ) ) {
				// The module's own "Overwrite files" option decides. It does not also need the Delete permission:
				// a portal where clients upload but only admins delete must keep working.
				if ( empty( $config['overwrite'] ) ) { Access::deny(); }
			}
			foreach ( ['uploadFileName', 'folderNameTemplate'] as $key ) { $data[$key] = $config[$key] ?? ''; }
			if ( ! empty( $data['path'] ) && empty( $config['enableFolderUpload'] ) ) { Access::deny(); }
		}
		// Let rules such as the per-user storage limit stop the upload first
		$limit_error = apply_filters( 'igd_upload_url_check', null, $data, $access->is_admin() ? [] : $access->config() );
		if ( ! empty( $limit_error ) ) {
			wp_send_json_error( [ 'error' => $limit_error ] );
		}

		$url = Uploader::instance( $account_id )->get_resume_url( $data );

		if ( isset( $url['error'] ) ) {
			error_log( $url['error'] );

			wp_send_json_error( $url );
		}

		wp_send_json_success( $url );
	}

	public function create_download_link() {
		$this->check_nonce();
		if ( ! is_user_logged_in() ) { Access::deny(); }
		$this->set_current_shortcode_data();
		$access = Access::authorize( 'download' );
		$config = $access->config();
		if ( ! $access->is_admin() && empty( $config['allowShare'] ) && empty( $config['copyLink'] ) ) { Access::deny(); }
		$account = $access->account( $_POST['accountId'] ?? '' );
		$file = $access->file( $_POST['id'] ?? '', $account );
		if ( Helpers::is_dir( $file ) ) {
			if ( ! $access->is_admin() && empty( $config['folderDownload'] ) ) { Access::deny(); }
		} elseif ( empty( $file['permissions']['canDownload'] ) ) {
			Access::deny();
		}
		$file['accountId'] = $account;
		$url = DownloadGrant::link( $file, 0, true );
		if ( ! $url ) { wp_send_json_error( __( 'Unable to create a download link.', 'integrate-google-drive' ) ); }
		wp_send_json_success( [ 'url' => $url ] );
	}

	public function download() {

        if ( isset( $_REQUEST['download_grant'] ) ) {
            $grant = DownloadGrant::resolve( $_REQUEST['download_grant'] );
            // Discard all request-controlled targets and options for this bearer link.
            $_REQUEST = [ 'id' => $grant['folder'] ? '' : $grant['id'],
                'file_ids' => $grant['folder'] ? base64_encode( wp_json_encode( [ $grant['id'] ] ) ) : '',
                'accountId' => $grant['account'] ];
            $_POST = [];
        } elseif ( ( get_query_var( 'igd_download' ) || ( isset( $_REQUEST['action'] ) && 'igd_download' === $_REQUEST['action'] ) )
            && ( $acf_grant = DownloadGrant::acf_legacy( $_REQUEST ) ) ) {
            $grant = $acf_grant;
            $_REQUEST = [ 'id' => $grant['id'], 'accountId' => $grant['account'] ];
            $_POST = [];
        } elseif ( ( get_query_var( 'igd_download' ) || ( isset( $_REQUEST['action'] ) && 'igd_download' === $_REQUEST['action'] ) )
            && ! check_ajax_referer( is_user_logged_in() ? 'igd' : 'igd-shortcode-nonce', 'nonce', false ) ) {
            // Historical published URLs have absent or creator/session-bound nonces.
            $_REQUEST = Access::legacy_download( $_REQUEST );
            $_POST = [];
        } else {
            $this->check_nonce();
        }

		// Set current shortcode data
		if ( ! isset( $grant ) ) { $this->set_current_shortcode_data(); }

		$file_id = ! empty( $_REQUEST['id'] ) ? sanitize_text_field( $_REQUEST['id'] ) : '';

		$file_ids   = ! empty( $_REQUEST['file_ids'] ) ? json_decode( base64_decode( sanitize_text_field( $_REQUEST['file_ids'] ) ) ) : [];
		$request_id = ! empty( $_REQUEST['request_id'] ) ? sanitize_text_field( $_REQUEST['request_id'] ) : '';

		$account_id = ! empty( $_REQUEST['accountId'] ) ? sanitize_text_field( $_REQUEST['accountId'] ) : '';
		$mimetype   = ! empty( $_REQUEST['mimetype'] ) ? sanitize_text_field( $_REQUEST['mimetype'] ) : false;

		$access = isset( $grant ) ? Access::$current : Access::authorize( 'download' );
		$account_id = $access->account( $account_id );
		if ( $file_ids && ! is_array( $file_ids ) ) { Access::deny(); }
		foreach ( $file_ids ?: [ $file_id ] as $id ) { $access->file( $id, $account_id ); }
		if ( ! empty( $file_ids ) ) {
			Helpers::download_zip( $file_ids, $request_id, $account_id );
		} elseif ( ! empty( $file_id ) ) {
			if ( empty( $mimetype ) && igd_fs()->can_use_premium_code__premium_only() ) {
				$file = App::instance( $account_id )->get_file_by_id( $file_id );
				if ( $file && \IGD\Watermark\WatermarkService::instance()->should_apply( $file, 'download' ) ) {
					\IGD\Watermark\WatermarkService::instance()->output(
						$file_id,
						$account_id,
						[
							'context'  => 'download',
							'size'     => 'full',
							'download' => true,
						]
					);
				}
			}

			Download::instance( $file_id, $account_id, $mimetype )->start_download();
		} else {
			wp_send_json_error( __( 'File not found', 'integrate-google-drive' ) );
		}

		exit();

	}

	public function get_download_status() {
		// Check nonce
		$this->check_nonce();

		$id     = ! empty( $_REQUEST['id'] ) ? sanitize_text_field( $_REQUEST['id'] ) : '';
		$status = get_transient( 'igd_download_status_' . $id );

		wp_send_json_success( $status );
	}

	public function update_description() {

		$this->check_nonce();

		$id          = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		$account_id  = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';
		$description = ! empty( $_POST['description'] ) ? sanitize_text_field( $_POST['description'] ) : '';
		$item_id     = ! empty( $_POST['wcItemId'] ) ? intval( $_POST['wcItemId'] ) : false;
		$product_id  = ! empty( $_POST['wcProductId'] ) ? intval( $_POST['wcProductId'] ) : false;

		$upload_description = ! empty( $_POST['uploadReceipt'] ) || ! empty( $_POST['wcItemId'] ) || ! empty( $_POST['wcProductId'] );
		$access = Access::authorize( $upload_description ? 'upload' : 'update_description' );
		$account_id = $access->account( $account_id );
		$owned = $access->check_woocommerce( $id );
		if ( $upload_description && empty( $_POST['uploadReceipt'] ) && ( ! $owned || ( $owned['accountId'] ?? '' ) !== $account_id ) ) { Access::deny(); }
		if ( ! empty( $_POST['uploadReceipt'] ) ) { UploadReceipt::verify( $_POST['uploadReceipt'], $id, $account_id ); }
		else { $access->file( $id, $account_id, false ); }
		$updated_file = App::instance( $account_id )->update_description( $id, $description );
		if ( ! is_array( $updated_file ) ) { wp_send_json_error( __( 'Unable to update the file.', 'integrate-google-drive' ), 502 ); }

		if ( $item_id ) {
			if ( function_exists( 'wc_add_order_item_meta' ) ) {
				wc_add_order_item_meta( $item_id, '_igd_files', $updated_file );
			}
		} elseif ( $product_id ) {
			// Save uploaded files in the session for checkout page
			if ( function_exists( 'WC' ) ) {

				$files = WC()->session->get( 'igd_product_files_' . $product_id, [] );

				foreach ( $files as $key => $file ) {
					if ( $file['id'] === $id ) {
						$files[ $key ] = $updated_file;
					}
				}

				WC()->session->set( 'igd_product_files_' . $product_id, $files );

			}
		}

		wp_send_json_success( $updated_file );

	}

	public function stream_content() {

		$legacy = get_query_var( 'igd_stream' )
			&& ! check_ajax_referer( is_user_logged_in() ? 'igd' : 'igd-shortcode-nonce', 'nonce', false );
		if ( $legacy ) {
			$request = $_REQUEST;
			$request['accountId'] = $request['account_id'] ?? '';
			$_REQUEST = Access::legacy_download( $request );
			$_REQUEST['account_id'] = $_REQUEST['accountId'];
			$_POST = [];
		} else {
			$this->check_nonce();
		}

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Get posted data
		$file_id      = ! empty( $_REQUEST['id'] ) ? sanitize_text_field( $_REQUEST['id'] ) : '';
		$account_id   = ! empty( $_REQUEST['account_id'] ) ? sanitize_text_field( $_REQUEST['account_id'] ) : '';
		$ignore_limit = ! empty( $_REQUEST['ignore_limit'] );

		$access = Access::authorize( $legacy ? 'download' : 'preview' );
		$account_id = $access->account( $account_id );
		$access->file( $file_id, $account_id );
		Stream::instance( $file_id, $account_id, $ignore_limit )->stream_content();

		exit();
	}

	private function send_drive_result( $result ) {
		if ( is_wp_error( $result ) || is_string( $result ) || false === $result ) {
			wp_send_json_error( __( 'The Google Drive operation failed.', 'integrate-google-drive' ), 502 );
		}
		wp_send_json_success( $result );
	}

	public function check_nonce( $flexible = false ) {

		// Check cross-site request forgery
		$enabled_cross_domain_verification = Helpers::get_settings( 'crossDomainVerification' );

		if ( $enabled_cross_domain_verification ) {
			$refer = Request::get_referrer();

			if ( ! empty( $refer ) ) {
				$refer_host  = parse_url( $refer, PHP_URL_HOST );
				$origin_host = parse_url( get_site_url(), PHP_URL_HOST );

				if ( ! empty( $refer_host ) && 0 !== strcasecmp( $refer_host, $origin_host ) ) {
					wp_send_json_error( __( 'Cross-site request forgery detected', 'integrate-google-drive' ) );

					exit;
				}
			}
		}

		// Check if nonce verification is enabled
		$enabled_nonce_verification = Helpers::get_settings( 'nonceVerification', true );
		$nonce_action               = $flexible || is_user_logged_in() ? 'igd' : 'igd-shortcode-nonce';

		if ( $enabled_nonce_verification && ! check_ajax_referer( $nonce_action, 'nonce', false ) ) {
			wp_send_json_error( __( 'Invalid nonce', 'integrate-google-drive' ) );
		}

	}

	public function set_current_shortcode_data() {
		if ( ! empty( $_REQUEST['shortcodeId'] ) ) {
			$shortcode_id = sanitize_text_field( $_REQUEST['shortcodeId'] );
			Shortcode::set_current_shortcode( $shortcode_id );
		}
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;
	}

	// ---- Moved to AdminAjax ----
	/** Moved to AdminAjax::clear_setting_migration(); kept for add-ons and older custom code. */
	public function clear_setting_migration() {
		return AdminAjax::instance()->clear_setting_migration();
	}

	/** Moved to AdminAjax::run_151_migration_batch(); kept for add-ons and older custom code. */
	public function run_151_migration_batch() {
		return AdminAjax::instance()->run_151_migration_batch();
	}

	/** Moved to AdminAjax::get_migration_status(); kept for add-ons and older custom code. */
	public function get_migration_status() {
		return AdminAjax::instance()->get_migration_status();
	}

	/** Moved to AdminAjax::hide_review_notice(); kept for add-ons and older custom code. */
	public function hide_review_notice() {
		return AdminAjax::instance()->hide_review_notice();
	}

	/** Moved to AdminAjax::handle_review_feedback(); kept for add-ons and older custom code. */
	public function handle_review_feedback() {
		return AdminAjax::instance()->handle_review_feedback();
	}

	/** Moved to AdminAjax::get_users_data(); kept for add-ons and older custom code. */
	public function get_users_data() {
		return AdminAjax::instance()->get_users_data();
	}

	/** Moved to AdminAjax::reset_usage_limits(); kept for add-ons and older custom code. */
	public function reset_usage_limits() {
		return AdminAjax::instance()->reset_usage_limits();
	}

	/** Moved to AdminAjax::clear_cache(); kept for add-ons and older custom code. */
	public function clear_cache() {
		return AdminAjax::instance()->clear_cache();
	}

	/** Moved to AdminAjax::get_account_storage(); kept for add-ons and older custom code. */
	public function get_account_storage() {
		return AdminAjax::instance()->get_account_storage();
	}

	/** Moved to AdminAjax::get_export_data(); kept for add-ons and older custom code. */
	public function get_export_data() {
		return AdminAjax::instance()->get_export_data();
	}

	/** Moved to AdminAjax::import_data(); kept for add-ons and older custom code. */
	public function import_data() {
		return AdminAjax::instance()->import_data();
	}

	/** Moved to AdminAjax::save_settings(); kept for add-ons and older custom code. */
	public function save_settings() {
		return AdminAjax::instance()->save_settings();
	}

	/** Moved to AdminAjax::delete_account(); kept for add-ons and older custom code. */
	public function delete_account() {
		return AdminAjax::instance()->delete_account();
	}

	/** Moved to AdminAjax::get_access_token(); kept for add-ons and older custom code. */
	public function get_access_token() {
		return AdminAjax::instance()->get_access_token();
	}

	/** Moved to AdminAjax::remove_specific_folders(); kept for add-ons and older custom code. */
	public function remove_specific_folders() {
		return AdminAjax::instance()->remove_specific_folders();
	}

	/** Moved to AdminAjax::save_specific_folders(); kept for add-ons and older custom code. */
	public function save_specific_folders() {
		return AdminAjax::instance()->save_specific_folders();
	}

	/** Moved to AdminAjax::get_auth_url_for_scope(); kept for add-ons and older custom code. */
	public function get_auth_url_for_scope() {
		return AdminAjax::instance()->get_auth_url_for_scope();
	}

	// ---- Moved to ModuleAjax ----
	/** Moved to ModuleAjax::create_page(); kept for add-ons and older custom code. */
	public function create_page() {
		return ModuleAjax::instance()->create_page();
	}

	/** Moved to ModuleAjax::get_pages(); kept for add-ons and older custom code. */
	public function get_pages() {
		return ModuleAjax::instance()->get_pages();
	}

	/** Moved to ModuleAjax::get_shortcodes(); kept for add-ons and older custom code. */
	public function get_shortcodes() {
		return ModuleAjax::instance()->get_shortcodes();
	}

	/** Moved to ModuleAjax::duplicate_shortcode(); kept for add-ons and older custom code. */
	public function duplicate_shortcode() {
		return ModuleAjax::instance()->duplicate_shortcode();
	}

	/** Moved to ModuleAjax::update_shortcode(); kept for add-ons and older custom code. */
	public function update_shortcode() {
		return ModuleAjax::instance()->update_shortcode();
	}

	/** Moved to ModuleAjax::delete_shortcode(); kept for add-ons and older custom code. */
	public function delete_shortcode() {
		return ModuleAjax::instance()->delete_shortcode();
	}

	/** Moved to ModuleAjax::get_embed_content(); kept for add-ons and older custom code. */
	public function get_embed_content() {
		return ModuleAjax::instance()->get_embed_content();
	}

	/** Moved to ModuleAjax::get_shortcode_content(); kept for add-ons and older custom code. */
	public function get_shortcode_content() {
		return ModuleAjax::instance()->get_shortcode_content();
	}

	/** Moved to ModuleAjax::handle_module_login(); kept for add-ons and older custom code. */
	public function handle_module_login() {
		return ModuleAjax::instance()->handle_module_login();
	}

	/** Moved to ModuleAjax::handle_password_protected(); kept for add-ons and older custom code. */
	public function handle_password_protected() {
		return ModuleAjax::instance()->handle_password_protected();
	}
}
