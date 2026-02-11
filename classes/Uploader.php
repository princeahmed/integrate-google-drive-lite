<?php

namespace IGD;


defined( 'ABSPATH' ) || exit();

class Uploader {

	protected static $instance = null;

	public $client;
	public $app;
	public $account_id;

	public function __construct( $account_id = null ) {

		if ( ! $account_id ) {
			$account_id = Account::instance()->get_active_account_id();
		}

		$this->account_id = $account_id;
		$this->client     = Client::instance( $account_id )->get_client();
		$this->app        = App::instance( $account_id );
	}

	public function get_resume_url( $data ) {

		$data_fields = [
			'name',
			'description',
			'path',
			'size',
			'type',
			'folderId',
			'uploadFileName',
			'folderNameTemplate',
			'wcProductId',
			'wcOrderId',
			'queueIndex'
		];

		foreach ( $data_fields as $field ) {
			$data[ $field ] = ! empty( $data[ $field ] ) ? $data[ $field ] : '';
		}

		$data['overwrite']               = isset( $data['overwrite'] ) && filter_var( $data['overwrite'], FILTER_VALIDATE_BOOLEAN );
		$data['isWooCommerceUploader']   = ! empty( $data['isWooCommerceUploader'] );
		$data['wcUploadFolderSelection'] = ! empty( $data['wcUploadFolderSelection'] );

		$data['folderId'] = ! empty( $data['folderId'] ) ? $data['folderId'] : Account::instance()->get_root_id( $this->account_id );

		if ( ! empty( $data['path'] ) ) {
			$last_folders = $this->create_folder_structure( $data['path'], $data['folderId'] );

			$path_key         = trim( $data['path'], '/' );
			$data['folderId'] = ! empty( $last_folders[ $path_key ] ) ? $last_folders[ $path_key ] : $data['folderId'];
		}

		// Handle name template
		$name_template = ! empty( $data['uploadFileName'] ) ? $data['uploadFileName'] : '%file_name%%file_extension%';

		$tag_args = [
			'name' => $name_template,
			'file' => [
				'file_name'      => pathinfo( $data['name'], PATHINFO_FILENAME ),
				'file_extension' => ! empty( pathinfo( $data['name'], PATHINFO_EXTENSION ) ) ? '.' . pathinfo( $data['name'], PATHINFO_EXTENSION ) : '',
				'queue_index'    => $data['queueIndex'],
			]
		];

		if ( ! empty( $data['isWooCommerceUploader'] ) ) {
			$order_id   = $data['wcOrderId'] ? intval( $data['wcOrderId'] ) : null;
			$product_id = $data['wcProductId'] ? intval( $data['wcProductId'] ) : null;

			$order   = ! empty( $order_id ) ? wc_get_order( $order_id ) : null;
			$product = ! empty( $product_id ) ? wc_get_product( $product_id ) : null;

			$tag_args['wc_order']   = $order;
			$tag_args['wc_product'] = $product;

			// Check if WC() is exists
			if ( function_exists( 'WC' ) ) {
				WC()->session->get( 'igd_wc_upload_data_' . $product_id, $data );
			}

			// Get upload folder from product settings
			$data['folderId'] = apply_filters( 'igd_woocommerce_upload_folder_id', $data['folderId'], $data, $product, $order );
		}

		// Rename file
		if ( Helpers::contains_tags( 'user', $name_template ) ) {
			if ( is_user_logged_in() ) {
				$tag_args['user'] = get_userdata( get_current_user_id() );
			}
		}

		if ( Helpers::contains_tags( 'post', $name_template ) ) {
			$referrer = wp_get_referer();

			if ( ! empty( $referrer ) ) {
				$post_id = url_to_postid( $referrer );
				if ( ! empty( $post_id ) ) {
					$tag_args['post'] = get_post( $post_id );
					if ( $tag_args['post']->post_type == 'product' ) {
						$tag_args['wc_product'] = wc_get_product( $post_id );
					}
				}
			}
		}

		$name = Helpers::replace_template_tags( $tag_args );

		// Overwrite flag
		$file_exist = $data['overwrite'] ? $this->app->get_file_by_name( $name, $data['folderId'], current_user_can( 'manage_options' ) ) : false;

		try {

			$file = new \IGDGoogle_Service_Drive_DriveFile();
			$file->setName( $name );
			$file->setMimeType( $data['type'] );
			$file->setDescription( $data['description'] );

			$this->client->setDefer( true );

			if ( $file_exist ) {
				$request = $this->app->getService()->files->update( $file_exist['id'], $file, [
					'fields'            => $this->app->file_fields,
					'supportsAllDrives' => true
				] );
			} else {
				$file->setParents( [ $data['folderId'] ] );

				$request = $this->app->getService()->files->create( $file, [
					'fields'            => $this->app->file_fields,
					'supportsAllDrives' => true
				] );
			}

			$request_headers = $request->getRequestHeaders();

			if ( ! empty( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) ) {
				$request_headers['Origin'] = wp_unslash( $_SERVER['HTTP_ORIGIN'] );
			}

			$request->setRequestHeaders( $request_headers );

			$chunkSizeBytes = 50 * 1024 * 1024;
			$media          = new \IGDGoogle_Http_MediaFileUpload( $this->client, $request, $data['type'], null, true, $chunkSizeBytes );
			$media->setFileSize( $data['size'] );

			$url = $media->getResumeUri();

			$this->client->setDefer( false );

			return $url;

		} catch ( \Exception $exception ) {
			return [ 'error' => $exception->getMessage() ];
		}
	}

	public function upload_post_process( $file ) {

		// Format file data
		$file['accountId'] = $this->account_id;
		$file['type']      = $file['mimeType'];
		$file['created']   = $file['createdTime'];
		$file['updated']   = $file['modifiedTime'];

		// Permission users
		$users       = [];
		$permissions = ! empty( $file['permissions'] ) ? $file['permissions'] : [];

		if ( count( $permissions ) > 0 ) {
			foreach ( $permissions as $permission ) {
				$users[ $permission['id'] ] = [
					'type'   => $permission['type'],
					'role'   => $permission['role'],
					'domain' => ! empty( $permission['domain'] ) ? $permission['domain'] : null,
				];
			}
		}

		$file['permissions'] = array_merge( $file['capabilities'] ?? [], [ 'users' => $users ] );

		$file['permissions']['canDownload'] = ! empty( $file['webContentLink'] ) || ! empty( $file['exportLinks'] );

		//exportAs
		$file['exportAs'] = Helpers::get_export_as( $file['mimeType'] );

		Files::add_file( $file, $file['parents'][0] );

		return $file;

	}

	public function create_folder_structure( $path, $parent_folder ) {

		$folders = array_filter( explode( '/', $path ) );

		$last_folders = [];

		$app = App::instance( $this->account_id );

		foreach ( $folders as $key => $name ) {

			// current folder path
			$folder_path = implode( '/', array_slice( $folders, 0, $key + 1 ) );

			$last_folder = array_slice( $last_folders, 0, $key );
			$last_folder = ! empty( $last_folder ) ? end( $last_folder ) : $parent_folder;

			// Check if folder is already exists
			$folder_exists = $app->get_file_by_name( $name, $last_folder, current_user_can( 'manage_options' ) );

			if ( $folder_exists ) {
				$last_folders[ $folder_path ] = $folder_exists['id'];

				continue;
			}

			// Create folder if not exists
			try {

				// add last folder id to the array
				$new_folder                   = $app->new_folder( $name, $last_folder );
				$last_folders[ $folder_path ] = $new_folder['id'];

			} catch ( \Exception $ex ) {

				error_log( 'Integrate Google Drive - Message: ' . sprintf( 'Failed to create new folders: %s', $ex->getMessage() ) );
			}

		}

		return $last_folders;

	}

	/**
	 * @param $files
	 * @param $folder_name
	 * @param $upload_folder
	 * @param $merge_folders
	 * @param $create_folder - if false no folder will be created and $upload_folder will be used as folder
	 *
	 * @return array|mixed
	 */
	public function create_entry_folder_and_move( $files = [], $folder_name = '', $shortcode_data = [] ) {

		$file_ids = [];

		foreach ( $files as $file ) {
			if ( empty( $file['path'] ) ) {
				$file_ids[] = $file['id'];
			} else {
				$folders = array_filter( explode( '/', $file['path'] ) );

				if ( ! empty( $folders ) ) {
					$file_ids[] = $file['parents'][0];
				}

			}
		}

		// Get upload folder from the first file
		$first_file    = reset( $files );
		$upload_folder = App::instance( $first_file['accountId'] )->get_file_by_id( $first_file['parents'][0] );

		// Create Entry Folder
		$create_entry_folder   = ! empty( $shortcode_data['createEntryFolders'] );
		$create_private_folder = ! empty( $shortcode_data['createPrivateFolder'] );

		// Check Private Folders
		$private_folders = ! empty( $shortcode_data['privateFolders'] );
		if ( $private_folders && is_user_logged_in() ) {
			$folders = get_user_meta( get_current_user_id(), 'igd_folders', true );

			if ( ! empty( $folders ) ) {
				$folders = array_values( array_filter( (array) $folders, function ( $item ) {
					return Helpers::is_dir( $item );
				} ) );
			} elseif ( $create_private_folder ) {
				$folders = PrivateFolders::instance()->create_user_folder( get_current_user_id(), $shortcode_data );
			}

			if ( ! empty( $folders ) ) {
				$upload_folder = reset( $folders );
			}

		}

		if ( $create_entry_folder ) {

			// Check if folder is already exists
			$merge_folders = isset( $shortcode_data['mergeFolders'] ) && filter_var( $shortcode_data['mergeFolders'], FILTER_VALIDATE_BOOLEAN );

			if ( $merge_folders ) {
				$folder_exist = $this->app->get_file_by_name( $folder_name, $upload_folder['id'], current_user_can( 'manage_options' ) );
			}

			if ( ! empty( $folder_exist ) ) {
				$upload_folder = $folder_exist;
			} else {
				$upload_folder = $this->app->new_folder( $folder_name, $upload_folder['id'] );
			}

		}

		$this->app->move_file( $file_ids, $upload_folder['id'] );

		return $upload_folder;

	}

	public static function instance( $account_id = null ) {
		if ( is_null( self::$instance ) || self::$instance->account_id != $account_id ) {
			self::$instance = new self( $account_id );
		}

		return self::$instance;
	}

}