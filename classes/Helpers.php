<?php

namespace IGD;

defined( 'ABSPATH' ) || exit();

class Helpers {

	/**
	 * Get breadcrumb navigation for a folder.
	 *
	 * @param array $folder The folder data.
	 *
	 * @return array Array of breadcrumb items (id => name).
	 */
	public static function get_breadcrumb( $folder ) {

		if ( empty( $folder['id'] ) || empty( $folder['accountId'] ) ) {
			return [];
		}

		$account_id = $folder['accountId'];
		$items      = [];

		$current = $folder;

		while ( $current ) {

			if ( empty( $current['id'] ) ) {
				break;
			}

			$id   = $current['id'];
			$name = $current['name'] ?? '';

			$items[ $id ] = $name;

			// Stop conditions
			if ( in_array( $id, [
				Account::instance()->get_root_id( $account_id ),
				'shared',
				'shared-drives',
				'computers',
				'starred'
			], true ) ) {
				break;
			}

			$parents = $current['parents'] ?? [];

			if ( empty( $parents ) ) {
				break;
			}

			$parent_id = $parents[0];
			if ( Access::$current && ! Access::$current->contains( $parent_id, $account_id ) ) { break; }
			$current = Access::$current ? Access::$current->file( $parent_id, $account_id ) : App::instance( $account_id )->get_file_by_id( $parent_id );

			if ( ! $current ) {
				break;
			}
		}

		return array_reverse( $items, true );
	}

	/**
	 * Check if file is a directory.
	 *
	 * @param array $file File data to check.
	 *
	 * @return bool True if file is a directory, false otherwise.
	 */
	public static function is_dir( $file ) {

		if ( ! isset( $file['type'] ) || ! is_string( $file['type'] ) ) {
			return false;
		}

		$folder_mime = 'application/vnd.google-apps.folder';

		// Check if file is a folder
		if ( $file['type'] === $folder_mime ) {
			return true;
		}

		// Check if shortcut targets a folder
		if ( ! empty( $file['shortcutDetails']['targetMimeType'] ) ) {
			return $file['shortcutDetails']['targetMimeType'] === $folder_mime;
		}

		return false;
	}

	/**
	 * Check if file is a shortcut.
	 *
	 * @param string $type File MIME type.
	 *
	 * @return bool True if file is a shortcut, false otherwise.
	 */
	public static function is_shortcut( $type ) {
		return 'application/vnd.google-apps.shortcut' === $type;
	}

	/**
	 * Get files recursively from a folder.
	 *
	 * @param array $file File or folder data.
	 * @param string $current_path Current path for file listing.
	 * @param array $list Reference array to accumulate results.
	 *
	 * @return array Files list with folders, files, and total size.
	 */
	public static function get_files_recursive(
		$file,
		$current_path = '',
		&$list = [
			'folders' => [],
			'files'   => [],
			'size'    => 0,
		]
	) {
		// Validate input
		if ( ! is_array( $file ) || empty( $file['id'] ) ) {
			return $list;
		}

		if ( Helpers::is_dir( $file ) ) {
			// Process folder
			$folder_path       = $current_path . ( $file['name'] ?? 'Folder' ) . '/';
			$list['folders'][] = $folder_path;

			$account_id = $file['accountId'] ?? Account::instance()->get_active_account()['id'];

			// Fetch child files
			$data = App::instance( $account_id )->get_files( [ 'folder' => $file ] );

			if ( ! empty( $data['files'] ) && is_array( $data['files'] ) ) {
				foreach ( $data['files'] as $child_file ) {
					Helpers::get_files_recursive( $child_file, $folder_path, $list );
				}
			}
		} else {
			// Process file
			$file_path = $current_path . ( $file['name'] ?? 'File' );

			if ( empty( $file['webContentLink'] ) ) {
				$export_formats = Helpers::get_export_as( $file['type'] ?? '' );

				if ( ! empty( $export_formats ) ) {
					$format        = reset( $export_formats );
					$download_link = add_query_arg(
						[
							'mimeType' => $format['mimetype'],
							'alt'      => 'media',
						],
						'https://www.googleapis.com/drive/v3/files/' . esc_attr( $file['id'] ) . '/export'
					);
					$file_path     .= '.' . sanitize_file_name( $format['extension'] );
				} else {
					return $list;
				}
			} else {
				$download_link = add_query_arg(
					[
						'alt' => 'media',
					],
					'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file['id'] )
				);
			}

			$file['downloadLink'] = $download_link;
			$file['path']         = $file_path;
			$list['files'][]      = $file;
			$list['size']         += intval( $file['size'] ?? 0 );
		}

		return $list;
	}

	/**
	 * Map Google Drive file object to array format.
	 *
	 * Transforms Google Drive API file response into standardized array
	 * with permissions, metadata, and capabilities.
	 *
	 * @param object $item Google Drive file object.
	 * @param string $account_id Account ID for this file.
	 *
	 * @return array Formatted file data.
	 */
	public static function file_map( $item, $account_id = null ) {
		// Validate input object
		if ( ! is_object( $item ) || ! method_exists( $item, 'getId' ) ) {
			return [];
		}

		// Get active account if not provided
		if ( empty( $account_id ) ) {
			$active_account = Account::instance()->get_active_account();
			$account_id     = $active_account['id'] ?? '';
		}

		// Build basic file data
		$file = [
			'id'                           => $item->getId(),
			'driveId'                      => $item->getDriveId() ?? '',
			'name'                         => $item->getName() ?? '',
			'type'                         => $item->getMimeType() ?? '',
			// Google Docs, Sheets and Slides have no real file size (Drive reports a placeholder)
			'size'                         => 0 === strpos( (string) $item->getMimeType(), 'application/vnd.google-apps.' ) ? 0 : ( $item->getSize() ?? 0 ),
			'iconLink'                     => $item->getIconLink() ?? '',
			'thumbnailLink'                => $item->getThumbnailLink() ?? '',
			'webViewLink'                  => $item->getWebViewLink() ?? '',
			'webContentLink'               => $item->getWebContentLink() ?? '',
			'created'                      => $item->getCreatedTime() ?? '',
			'updated'                      => $item->getModifiedTime() ?? '',
			'description'                  => $item->getDescription() ?? '',
			'shared'                       => $item->getShared() ?? false,
			'sharedWithMeTime'             => $item->getSharedWithMeTime() ?? '',
			'extension'                    => $item->getFileExtension() ?? '',
			'resourceKey'                  => $item->getResourceKey() ?? '',
			'copyRequiresWriterPermission' => $item->getCopyRequiresWriterPermission() ?? false,
			'starred'                      => $item->getStarred() ?? false,
			'exportLinks'                  => $item->getExportLinks() ?? [],
			'accountId'                    => $account_id,
		];

		// Process parent folders
		$parents = $item->getParents() ?? [];

		$file['parents'] = $parents;

		// Set permissions and capabilities
		$file['permissions'] = Helpers::get_file_permissions( $item );

		// Set owner information
		$owners = $item->getOwners() ?? [];
		if ( ! empty( $owners ) && is_array( $owners ) && ! empty( $owners[0]['displayName'] ) ) {
			$file['owner'] = $owners[0]['displayName'];
		}

		// Get export formats
		$file['exportAs'] = Helpers::get_export_as( $file['type'] );

		// Handle shortcut details
		$shortcut_details = $item->getShortcutDetails();
		if ( ! empty( $shortcut_details ) ) {
            if ( Access::$current && ! Access::$current->contains( $shortcut_details->getTargetId(), $account_id ) ) { return []; }
			$file['shortcutDetails'] = [
				'targetId'       => $shortcut_details->getTargetId() ?? '',
				'targetMimeType' => $shortcut_details->getTargetMimeType() ?? '',
			];

			// Fetch and merge original file metadata
			$original_file = App::instance( $account_id )->get_file_by_id( $file['shortcutDetails']['targetId'] );
			if ( ! empty( $original_file ) && is_array( $original_file ) ) {
				$file['thumbnailLink'] = $original_file['thumbnailLink'] ?? $file['thumbnailLink'];
				$file['iconLink']      = $original_file['iconLink'] ?? $file['iconLink'];
				$file['extension']     = $original_file['extension'] ?? $file['extension'];
				$file['exportAs']      = $original_file['exportAs'] ?? $file['exportAs'];
			}
		}

		// Add media metadata for images and videos
		$image_metadata = $item->getImageMediaMetadata();
		$video_metadata = $item->getVideoMediaMetadata();

		if ( ! empty( $image_metadata ) ) {
			$file['metaData'] = [
				'width'  => $image_metadata->getWidth() ?? 0,
				'height' => $image_metadata->getHeight() ?? 0,
			];
		} elseif ( ! empty( $video_metadata ) ) {
			$file['metaData'] = [
				'width'    => $video_metadata->getWidth() ?? 0,
				'height'   => $video_metadata->getHeight() ?? 0,
				'duration' => $video_metadata->getDurationMillis() ?? 0,
			];
		}

		return $file;
	}

	/**
	 * Get file permissions and capabilities.
	 *
	 * @param object $item Google Drive file object.
	 *
	 * @return array Permissions array.
	 */
	public static function get_file_permissions( $item ) {
		// Default permissions
		$permissions = [
			'canPreview'                            => true,
			'canDownload'                           => ! empty( $item->getWebContentLink() ) || ! empty( $item->getExportLinks() ),
			'canEdit'                               => false,
			'canDelete'                             => $item->getOwnedByMe() ?? false,
			'canTrash'                              => $item->getOwnedByMe() ?? false,
			'canMove'                               => $item->getOwnedByMe() ?? false,
			'canRename'                             => $item->getOwnedByMe() ?? false,
			'canShare'                              => false,
			'copyRequiresWriterPermission'          => $item->getCopyRequiresWriterPermission() ?? false,
			'canChangeCopyRequiresWriterPermission' => true,
			'users'                                 => [],
		];

		// Get capabilities from API
		$capabilities = $item->getCapabilities();

		if ( ! empty( $capabilities ) ) {
			$permissions['canEdit']                               = $capabilities->getCanEdit() && Helpers::is_editable( $item->getMimeType() ?? '' );
			$permissions['canShare']                              = $capabilities->getCanShare() ?? false;
			$permissions['canRename']                             = $capabilities->getCanRename() ?? false;
			$permissions['canDelete']                             = $capabilities->getCanDelete() ?? false;
			$permissions['canTrash']                              = $capabilities->getCanTrash() ?? false;
			$permissions['canMove']                               = $capabilities->getCanMoveItemWithinDrive() ?? false;
			$permissions['canChangeCopyRequiresWriterPermission'] = $capabilities->getCanChangeCopyRequiresWriterPermission() ?? true;
		}

		// Get permission users
		$permissions_list = $item->getPermissions() ?? [];
		if ( ! empty( $permissions_list ) && is_array( $permissions_list ) ) {
			foreach ( $permissions_list as $permission ) {
				if ( method_exists( $permission, 'getId' ) ) {
					$permissions['users'][ $permission->getId() ] = [
						'type'   => $permission->getType() ?? '',
						'role'   => $permission->getRole() ?? '',
						'domain' => $permission->getDomain() ?? '',
					];
				}
			}
		}

		return $permissions;
	}

	/**
	 * Map Google Shared Drive to file array format.
	 *
	 * @param object $drive Shared Drive object from API.
	 * @param string $account_id Account ID.
	 *
	 * @return array Formatted drive data.
	 */
	public static function drive_map( $drive, $account_id ) {

		// Validate inputs
		if ( ! is_object( $drive ) ) {
			return [];
		}

		if ( empty( $account_id ) ) {
			$active_account = Account::instance()->get_active_account();
			$account_id     = $active_account['id'] ?? '';
		}

		// Convert to simple object
		$drive = method_exists( $drive, 'toSimpleObject' ) ? $drive->toSimpleObject() : $drive;

		$file = [
			'id'            => $drive->id ?? '',
			'driveId'       => $drive->id ?? '',
			'name'          => $drive->name ?? '',
			'iconLink'      => $drive->backgroundImageLink ?? '',
			'thumbnailLink' => $drive->backgroundImageLink ?? '',
			'created'       => $drive->createdTime ?? '',
			'updated'       => $drive->createdTime ?? '',
			'hidden'        => $drive->hidden ?? false,
			'shared-drives' => true,
			'accountId'     => $account_id,
			'type'          => 'application/vnd.google-apps.folder',
			'parents'       => [ 'shared-drives' ],
			'permissions'   => $drive->capabilities ?? [],
		];

		return $file;
	}

	/**
	 * Check if folder is cached.
	 *
	 * @param string $folder_id Folder ID.
	 * @param string $account_id Account ID (optional).
	 *
	 * @return bool True if folder is cached, false otherwise.
	 */
	public static function is_cached_folder( $folder_id, $account_id = null ) {
		$folder_id      = sanitize_text_field( $folder_id );
		$account_id     = sanitize_text_field( $account_id );
		$cached_folders = get_option( 'igd_cached_folders', [] );
		$cache_key      = self::get_cached_folder_key( $folder_id, $account_id );

		if ( isset( $cached_folders[ $cache_key ] ) ) {
			return empty( $account_id ) || ( $cached_folders[ $cache_key ]['accountId'] ?? '' ) === $account_id;
		}

		// Backward compatibility for markers created before account-scoped cache keys.
		if ( isset( $cached_folders[ $folder_id ] ) ) {
			return empty( $account_id ) || ( $cached_folders[ $folder_id ]['accountId'] ?? '' ) === $account_id;
		}

		return false;
	}

	/**
	 * Update cached folders list.
	 *
	 * @param string $folder_id Folder ID.
	 * @param string $account_id Account ID.
	 */
	public static function update_cached_folders( $folder_id, $account_id ) {
		$folder_id  = sanitize_text_field( $folder_id );
		$account_id = sanitize_text_field( $account_id );

		$cached_folders = get_option( 'igd_cached_folders', [] );
		$cache_key      = self::get_cached_folder_key( $folder_id, $account_id );

		$cached_folders[ $cache_key ] = [
			'id'        => $folder_id,
			'accountId' => $account_id,
		];

		// Remove legacy unscoped marker for this folder/account as entries are refreshed.
		if ( isset( $cached_folders[ $folder_id ] ) && ( $cached_folders[ $folder_id ]['accountId'] ?? '' ) === $account_id ) {
			unset( $cached_folders[ $folder_id ] );
		}

		update_option( 'igd_cached_folders', $cached_folders, false );
	}

	public static function delete_cached_folder_marker( $folder_id, $account_id = null ) {
		$folder_id      = sanitize_text_field( $folder_id );
		$account_id     = sanitize_text_field( $account_id );
		$cached_folders = get_option( 'igd_cached_folders', [] );

		foreach ( $cached_folders as $key => $folder ) {
			if ( ( $folder['id'] ?? $key ) !== $folder_id ) {
				continue;
			}

			if ( ! empty( $account_id ) && ( $folder['accountId'] ?? '' ) !== $account_id ) {
				continue;
			}

			unset( $cached_folders[ $key ] );
		}

		update_option( 'igd_cached_folders', $cached_folders, false );
	}

	private static function get_cached_folder_key( $folder_id, $account_id = null ) {
		$folder_id  = sanitize_text_field( $folder_id );
		$account_id = sanitize_text_field( $account_id );

		return ! empty( $account_id ) ? "{$account_id}:{$folder_id}" : $folder_id;
	}

	/**
	 * Get child items of a folder [files and folders].
	 *
	 * @param $folder
	 *
	 * @return array|mixed
	 */
	public static function get_child_items( $folder ) {
        if ( Access::$current ) { $folder = Access::$current->folder( $folder['id'] ?? '', $folder['accountId'] ?? '' ); }

		$args = [
			'folder' => $folder,
		];

		$data = App::instance( $folder['accountId'] )->get_files( $args );

		if ( ! empty( $data['error'] ) ) {
			error_log( 'Integrate Google Drive - Error: ' . $data['error'] );

			return [];
		}

		return Access::$current ? Access::$current->filter_files( $data['files'] ?? [], $folder['accountId'] ) : ( $data['files'] ?? [] );
	}

	/**
	 * Get all child folders within a folder and its subfolders.
	 *
	 * @param $folder
	 *
	 * @return array
	 */
	public static function get_all_child_folders( $folder, array &$visited = [] ) {
        $key = ( $folder['accountId'] ?? '' ) . ':' . ( $folder['shortcutDetails']['targetId'] ?? $folder['id'] ?? '' );
        if ( isset( $visited[$key] ) ) { return []; }
        $visited[$key] = true;

		$folders = array_filter( Helpers::get_child_items( $folder ), function ( $file ) {
			return Helpers::is_dir( $file );
		} );

		$list = [];

		if ( ! empty( $folders ) ) {
			foreach ( $folders as $folder_item ) {
				$list[]        = $folder_item;
				$child_folders = Helpers::get_all_child_folders( $folder_item, $visited );
				$list          = array_merge( $list, $child_folders );
			}
		}

		return $list;
	}

	/**
	 * Get all child files within a folder and its subfolders.
	 *
	 * @param $folder
	 *
	 * @return array
	 */
	public static function get_all_child_files( $folder, array &$visited = [] ) {
        $key = ( $folder['accountId'] ?? '' ) . ':' . ( $folder['shortcutDetails']['targetId'] ?? $folder['id'] ?? '' );
        if ( isset( $visited[$key] ) ) { return []; }
        $visited[$key] = true;

		$items = Helpers::get_child_items( $folder );

		$list = [];

		if ( ! empty( $items ) ) {
			foreach ( $items as $item ) {

				if ( Helpers::is_dir( $item ) ) {
					$child_files = Helpers::get_all_child_files( $item, $visited );
					$list        = array_merge( $list, $child_files );
					continue;
				}

				$list[] = $item;
			}
		}

		return $list;
	}

	public static function download_zip( $file_ids, $request_id = '', $account_id = '', $ignore_limit = false ) {

		$files = [];

		if ( ! empty( $file_ids ) ) {
			$app = App::instance( $account_id );

			foreach ( $file_ids as $file_id ) {
				$file = $app->get_file_by_id( $file_id );

				do_action( 'igd_insert_log', [
					'type'       => 'download',
					'file_id'    => $file_id,
					'account_id' => $account_id,
					'file_name'  => $file['name'],
					'file_type'  => $file['type'],
				] );

				$files[] = $file;
			}
		}

		Zip::instance( $files, $request_id, $account_id, $ignore_limit )->do_zip();
		exit();
	}

	public static function get_free_memory_available() {
		$memory_limit = Helpers::return_bytes( ini_get( 'memory_limit' ) );

		if ( $memory_limit < 0 ) {
			if ( defined( 'WP_MEMORY_LIMIT' ) ) {
				$memory_limit = Helpers::return_bytes( WP_MEMORY_LIMIT );
			} else {
				$memory_limit = 1024 * 1024 * 92; // Return 92MB if we can't get any reading on memory limits
			}
		}

		$memory_usage = memory_get_usage( true );

		$free_memory = $memory_limit - $memory_usage;

		if ( $free_memory < ( 1024 * 1024 * 10 ) ) {
			// Return a minimum of 10MB available
			return 1024 * 1024 * 10;
		}

		return $free_memory;
	}

	public static function return_bytes( $size_str ) {
		if ( empty( $size_str ) ) {
			return $size_str;
		}

		$unit = substr( $size_str, - 1 );
		if ( ( 'B' === $unit || 'b' === $unit ) && ( ! ctype_digit( substr( $size_str, - 2 ) ) ) ) {
			$unit = substr( $size_str, - 2, 1 );
		}

		switch ( $unit ) {
			case 'M':
			case 'm':
				return (int) $size_str * 1048576;

			case 'K':
			case 'k':
				return (int) $size_str * 1024;

			case 'G':
			case 'g':
				return (int) $size_str * 1073741824;

			default:
				return $size_str;
		}
	}

	public static function get_settings( $key = null, $default = null ) {
		// Server-side reads always get the real value (cron jobs and visitors' requests need them too).
		// What reaches the browser is filtered in public_settings().
		if ( ! empty( $key ) ) {
			return Settings::get( $key, $default );
		}

		$settings = Settings::all();

		if ( ! isset( $settings['emailReportRecipients'] ) ) {
			$settings['emailReportRecipients'] = get_option( 'admin_email' );
		}

		return $settings;
	}

	/** Settings that only people who can open the settings page may see in the browser. */
	const SECRET_SETTINGS = Settings::SECRET;

	/**
	 * Settings safe to print into a page for the current user.
	 */
	public static function public_settings() {
		return Settings::for_browser();
	}

	public static function is_public_file( $file ) {
		if ( isset( $file['permissions'] ) &&
		     isset( $file['permissions']['users'] ) &&
		     isset( $file['permissions']['users']['anyoneWithLink'] ) ) {
			$role = $file['permissions']['users']['anyoneWithLink']['role'];

			return $role === 'reader' || $role === 'writer';
		}

		return false;
	}

	public static function get_thumbnail_url( $file, $size, $custom_size = [] ) {

		$id            = $file['id'];
		$iconLink      = $file['iconLink'] ?? '';
		$thumbnailLink = $file['thumbnailLink'] ?? '';
		$account_id    = $file['accountId'] ?? '';

		$w = ! empty( $custom_size['width'] ) ? $custom_size['width'] : 256;
		$h = ! empty( $custom_size['height'] ) ? $custom_size['height'] : 256;

		if ( 'full' === $size && igd_fs()->can_use_premium_code__premium_only() ) {
			$watermark_url = \IGD\Watermark\WatermarkService::instance()->get_url( $file, [
				'context' => 'file_browser',
				'size'    => $size,
				'width'   => $w,
				'height'  => $h,
			] );

			if ( $watermark_url ) {
				return $watermark_url;
			}
		}

		$thumb = str_replace( '/16/', "/$w/", $iconLink );

		if ( $thumbnailLink ) {
			if ( Helpers::is_public_file( $file ) ) {
				switch ( $size ) {
					case 'small':
					case 'custom':
						$thumb = "https://drive.google.com/thumbnail?id=$id&sz=w$w-h$h";
						break;
					case 'medium':
						$thumb = "https://drive.google.com/thumbnail?id=$id&sz=w600-h400";
						break;
					case 'large':
						$thumb = "https://drive.google.com/thumbnail?id=$id&sz=w1024-h768";
						break;
					case 'full':
						$thumb = "https://drive.google.com/thumbnail?id=$id&sz=w2048";
						break;
					default:
						$thumb = "https://drive.google.com/thumbnail?id=$id&sz=w300-h300";
				}
			} else {

				// get new thumbnail link for non-public files
				if ( false !== strpos( $thumbnailLink, 'google.com' ) ) {

					$thumb_data = [
						'igd_preview_image' => 1,
						'id'                => $id,
						'size'              => $size,
						'account_id'        => $account_id
					];

					if ( ! empty( $custom_size ) ) {
						$thumb_data['width']  = $w;
						$thumb_data['height'] = $h;
					}

					$thumb = add_query_arg( $thumb_data, home_url() );

				} else {

					switch ( $size ) {
						case 'custom':
							$thumb = str_replace( '=s220', "={$w}-h{$h}", $thumbnailLink );
							break;
						case 'small':
							$thumb = str_replace( '=s220', '=w300-h300', $thumbnailLink );
							break;
						case 'medium':
							$thumb = str_replace( '=s220', '=h600-nu', $thumbnailLink );
							break;
						case 'large':
							$thumb = str_replace( '=s220', '=w1024-h768-p-k-nu', $thumbnailLink );
							break;
						case 'full':
							$thumb = str_replace( '=s220', '', $thumbnailLink );
							break;
						default:
							$thumb = str_replace( '=s220', '=w200-h190-p-k-nu', $thumbnailLink );
					}

				}
			}
		}

		return $thumb;
	}

	public static function should_allow( $item, $filters = [] ) {
		$is_dir = Helpers::is_dir( $item );

		if ( ! $is_dir && isset( $filters['showFiles'] ) && empty( $filters['showFiles'] ) ) {
			return false;
		}

		if ( $is_dir && isset( $filters['showFolders'] ) && empty( $filters['showFolders'] ) ) {
			return false;
		}

		$extension = ! empty( $item['extension'] ) ? $item['extension'] : '';
		$name      = ! empty( $item['name'] ) ? $item['name'] : '';

		// Extensions
		if ( ! $is_dir ) {
			if ( ! empty( $filters['allowAllExtensions'] ) ) {
				if ( ! empty( $filters['allowExceptExtensions'] ) ) {
					$exceptExtensions = array_map( 'trim', explode( ',', $filters['allowExceptExtensions'] ) );

					if ( in_array( $extension, $exceptExtensions ) ) {
						return false;
					}
				}
			} else {
				if ( ! empty( $filters['allowExtensions'] ) ) {
					$allowedExtensions = array_map( 'trim', explode( ',', $filters['allowExtensions'] ) );

					if ( ! in_array( $extension, $allowedExtensions ) ) {
						return false;
					}
				}
			}
		}

		// Names
		if ( ! empty( $filters['nameFilterOptions'] ) ) {
			$nameFilterOptions = $filters['nameFilterOptions'];

			if ( in_array( 'files', $nameFilterOptions ) && ! in_array( 'folders', $nameFilterOptions ) && $is_dir ) {
				return true;
			}

			if ( in_array( 'folders', $nameFilterOptions ) && ! in_array( 'files', $nameFilterOptions ) && ! $is_dir ) {
				return true;
			}
		}

		if ( ! empty( $filters['allowAllNames'] ) ) {
			if ( ! empty( $filters['allowExceptNames'] ) ) {
				$exceptPatterns = array_map( 'trim', explode( ',', $filters['allowExceptNames'] ) );

				$match = false;
				foreach ( $exceptPatterns as $pattern ) {
					if ( fnmatch( strtolower( $pattern ), strtolower( $name ) ) ) {
						$match = true;
						break;
					}
				}

				if ( $match ) {
					return false;
				}
			}
		} else {
			if ( ! empty( $filters['allowNames'] ) ) {
				$allowedPatterns = array_map( 'trim', explode( ',', $filters['allowNames'] ) );

				foreach ( $allowedPatterns as $pattern ) {
					if ( ! fnmatch( strtolower( $pattern ), strtolower( $name ) ) ) {
						return false;
					}
				}
			}
		}


		if ( ! empty( $filters['isMedia'] ) ) {
			return $is_dir || preg_match( '/^(audio|video)\//', $item['type'] );
		}


		if ( ! empty( $filters['isGallery'] ) ) {
			return $is_dir || preg_match( '/^(image|video)\//', $item['type'] );
		}

		if ( ! empty( $filters['onlyFolders'] ) ) {
			return $is_dir;
		}

		if ( ! empty( $filters['onlyVideo'] ) ) {
			return $is_dir || preg_match( '/^video\//', $item['type'] );
		}

		if ( ! empty( $filters['onlyTables'] ) ) {
			$table_types = [
				// Sheet tables read Google Sheets only (the Sheets API can't open Excel or OpenDocument files)
				'application/vnd.google-apps.spreadsheet',
			];

			return $is_dir || in_array( $item['type'], $table_types );
		}

		return true;

	}

	public static function delete_cache( $folder_ids = [], $account_id = false ) {

		// Invalidate cached search folder trees (works with persistent object caches too).
		update_option( 'igd_search_tree_gen', (int) get_option( 'igd_search_tree_gen', 0 ) + 1, false );

		// Check if running on cron (legacy: the sync cron now calls sync_changes())
		if ( defined( 'DOING_CRON' ) && DOING_CRON && empty( $folder_ids ) && empty( $account_id ) ) {
			$interval = Helpers::get_settings( 'syncInterval', '3600' );

			if ( 'never' != $interval ) {
				$syncType   = Helpers::get_settings( 'syncType', 'all' );
				$folder_ids = [];

				if ( $syncType == 'selected' ) {
					$folders    = Helpers::get_settings( 'syncFolders', [] );
					$folder_ids = array_column( $folders, 'id' );
				}
			}
		}

		if ( ! empty( $folder_ids ) ) {
			$cached_folders    = get_option( 'igd_cached_folders', [] );
			$folders_to_delete = [];

			foreach ( $folder_ids as $folder_id ) {
				$folder_id = sanitize_text_field( $folder_id );

				foreach ( $cached_folders as $key => $folder ) {
					if ( ( $folder['id'] ?? $key ) !== $folder_id ) {
						continue;
					}

					if ( ! empty( $account_id ) && ( $folder['accountId'] ?? '' ) !== $account_id ) {
						continue;
					}

					unset( $cached_folders[ $key ] );
					$folders_to_delete[] = $folder_id;
				}
			}

			// Update the option after the loop
			update_option( 'igd_cached_folders', $cached_folders, false );

			// Delete files of all folders in a single operation
			if ( ! empty( $folders_to_delete ) ) {
				Files::delete_folder_files( array_unique( $folders_to_delete ), $account_id );
			}
		} else {
			delete_option( 'igd_cached_folders' );
			Files::delete_account_files( $account_id );
			Helpers::delete_thumbnail_cache();
			ListingCache::flush();
		}

	}

	/**
	 * Automatic sync: refresh only what changed in Google Drive since the last run, using the
	 * Drive changes feed. Falls back to clearing the cache when the feed can't be followed.
	 */
	public static function sync_changes() {
		$accounts = ( new Account( 'admin' ) )->get_accounts();
		$state    = (array) get_option( 'igd_sync_state', [] );
		$selected = 'selected' === self::get_settings( 'syncType', 'all' )
			? array_column( (array) self::get_settings( 'syncFolders', [] ), 'id' ) : null;

		foreach ( array_keys( (array) $accounts ) as $account_id ) {
			$journal = ListingCache::journal( $account_id, '', true );

			if ( ! $journal ) {
				continue;
			}

			$last = (int) ( $state[ $account_id ] ?? 0 );

			if ( ! $last || $last < (int) $journal['floor'] ) {
				// First run, or the journal started over: nothing to compare with yet
				if ( $last ) {
					self::delete_cache( $selected ?: [], $account_id );
				}
			} else {
				$ids = [];
				foreach ( $journal['changed'] as $id => $gen ) {
					if ( $gen > $last ) {
						$ids[] = (string) $id;
					}
				}

				if ( null !== $selected ) {
					$ids = array_values( array_intersect( $ids, $selected ) );
				}

				if ( $ids ) {
					// Changed items and the folders they sit in
					self::delete_cache( $ids, $account_id );
					foreach ( array_chunk( $ids, 200 ) as $chunk ) {
						Files::delete_ids( $chunk, $account_id );
					}

					// A changed file gets a fresh thumbnail
					self::delete_thumbnails( $ids );
				}
			}

			$state[ $account_id ] = (int) $journal['gen'];
		}

		update_option( 'igd_sync_state', $state, false );
	}

	public static function color_brightness( $hex, $steps ) {

		// return if not hex color
		if ( ! preg_match( '/^#([a-f0-9]{3}){1,2}$/i', $hex ) ) {
			return $hex;
		}

		// Steps should be between -255 and 255. Negative = darker, positive = lighter
		$steps = max( - 255, min( 255, $steps ) );

		// Normalize into a six character long hex string
		$hex = str_replace( '#', '', $hex );
		if ( strlen( $hex ) == 3 ) {
			$hex = str_repeat( substr( $hex, 0, 1 ), 2 ) . str_repeat( substr( $hex, 1, 1 ), 2 ) . str_repeat( substr( $hex, 2, 1 ), 2 );
		}

		// Split into three parts: R, G and B
		$color_parts = str_split( $hex, 2 );
		$return      = '#';

		foreach ( $color_parts as $color ) {
			$color  = hexdec( $color ); // Convert to decimal
			$color  = max( 0, min( 255, $color + $steps ) ); // Adjust color
			$return .= str_pad( dechex( $color ), 2, '0', STR_PAD_LEFT ); // Make two char hex code
		}

		return $return;
	}

	public static function hex2rgba( $color, $opacity = false ) {

		$default = 'rgb(0,0,0)';

		//Return default if no color provided
		if ( empty( $color ) ) {
			return $default;
		}

		//Sanitize $color if "#" is provided
		if ( $color[0] == '#' ) {
			$color = substr( $color, 1 );
		}

		//Check if color has 6 or 3 characters and get values
		if ( strlen( $color ) == 6 ) {
			$hex = array( $color[0] . $color[1], $color[2] . $color[3], $color[4] . $color[5] );
		} elseif ( strlen( $color ) == 3 ) {
			$hex = array( $color[0] . $color[0], $color[1] . $color[1], $color[2] . $color[2] );
		} else {
			return $default;
		}

		//Convert hexadec to rgb
		$rgb = array_map( 'hexdec', $hex );

		//Check if opacity is set(rgba or rgb)
		if ( $opacity ) {
			if ( abs( $opacity ) > 1 ) {
				$opacity = 1.0;
			}
			$output = 'rgba(' . implode( ",", $rgb ) . ',' . $opacity . ')';
		} else {
			$output = 'rgb(' . implode( ",", $rgb ) . ')';
		}

		//Return rgb(a) color string
		return $output;
	}

	public static function get_user_gravatar( $user_id, $size = 32 ) {

		$user = get_user_by( 'id', $user_id );

		if ( ! $user ) {
			return '';
		}

		if ( function_exists( 'get_wp_user_avatar' ) ) {
			$gravatar = get_wp_user_avatar( $user->user_email, $size );
		} else {
			$gravatar = get_avatar( $user->user_email, $size );
		}

		if ( empty( $gravatar ) ) {
			$gravatar = sprintf( '<img src="%s/images/user-icon.png" height="%s" />', IGD_ASSETS, $size );
		}

		return $gravatar;
	}

	/**
	 * The visitor's IP address.
	 *
	 * Uses the address the connection came from. Forwarded-for headers can be written by anyone, so
	 * they are only believed when the connection comes from a proxy the site trusts: list them with
	 * the `igd_trusted_proxies` filter (IPs or IPv4 CIDR ranges, e.g. your load balancer or CDN).
	 */
	/**
	 * Log a message that only helps while debugging (expected API answers such as "file not found").
	 * Written only when WP_DEBUG is on, so production logs keep real failures only.
	 */
	public static function debug_log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[IGD] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	public static function sanitize_array( $array ) {

		if ( ! is_array( $array ) ) {
			return $array;
		}

		foreach ( $array as $key => &$value ) {
			if ( is_array( $value ) ) {
				$value = Helpers::sanitize_array( $value );
			} else {
				if ( in_array( $value, [ 'true', 'false' ] ) ) {
					$value = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				} elseif ( is_numeric( $value ) ) {
					if ( strpos( $value, '.' ) !== false ) {
						$value = floatval( $value );
					} elseif ( filter_var( $value, FILTER_VALIDATE_INT ) !== false && $value <= PHP_INT_MAX ) {
						$value = intval( $value );
					} else {
						// Keep large integers or non-integer values as string
						$value = $value;
					}
				} else {
					$value = wp_kses_post( $value );
				}
			}
		}

		return $array;
	}

	public static function should_filter_files( $filters ) {

		return ( ! empty( $filters['allowExtensions'] ) && empty( $filters['allowAllExtensions'] ) )
		       || ( ! empty( $filters['allowExceptExtensions'] ) && ! empty( $filters['allowAllExtensions'] ) )
		       || ( ! empty( $filters['nameFilterOptions'] ) && ( ! empty( $filters['allowNames'] ) && empty( $filters['allowAllNames'] ) ) || ( ! empty( $filters['allowExceptNames'] ) && ! empty( $filters['allowAllNames'] ) ) )
		       || ( isset( $filters['showFiles'] ) && empty( $filters['showFiles'] ) )
		       || ( isset( $filters['fileNumbers'] ) && $filters['fileNumbers'] > 0 )
		       || ( isset( $filters['showFolders'] ) && empty( $filters['showFolders'] ) )
		       || ! empty( $filters['isGallery'] )
		       || ! empty( $filters['onlyFolders'] )
		       || ! empty( $filters['onlyTables'] )
		       || ! empty( $filters['isMedia'] );
	}

	public static function filter_files( $items, $filters ) {

		if ( ! Helpers::should_filter_files( $filters ) ) {
			return $items;
		}

		// Apply file number limit first if set, before other filters
		if ( isset( $filters['fileNumbers'] ) && $filters['fileNumbers'] > 0 ) {
			$items = array_slice( $items, 0, $filters['fileNumbers'] );
		}

		$filtered_items = [];

		foreach ( $items as $item ) {
			if ( Helpers::should_allow( $item, $filters ) ) {
				$filtered_items[] = $item;
			}
		}

		return $filtered_items;
	}

	/**
	 * The function checks if the current user has the required role or if the user is in the list of users with access
	 * The access rights are defined in the settings page
	 *
	 * @param $access_right
	 *
	 * @return bool
	 */
	public static function user_can_access( $access_right ) {

		if ( ! function_exists( 'wp_get_current_user' ) ) {
			include_once( ABSPATH . "wp-includes/pluggable.php" );
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		$current_user = wp_get_current_user();

		if ( ! is_object( $current_user ) ) {
			return false;
		}

		$settings = Settings::all();
		$key      = "access" . str_replace( ' ', '', ucwords( str_replace( '_', ' ', $access_right ) ) ) . "Users";

		// The Dashboard replaced Get Started: keep the roles chosen for it before
		if ( 'accessDashboardUsers' === $key && ! isset( $settings[ $key ] ) && isset( $settings['accessGettingStartedUsers'] ) ) {
			$key = 'accessGettingStartedUsers';
		}

		$access_users = $settings[ $key ] ?? [ 'administrator' ];

		$access_users = (array) $access_users;
		$access_ids   = array_map( 'intval', array_filter( $access_users, 'is_numeric' ) );
		$can_access   = ! empty( array_intersect( $current_user->roles, $access_users ) ) || in_array( (int) $current_user->ID, $access_ids, true ) || ( is_multisite() && is_super_admin() );

		// Check if privateFoldersInAdminDashboard is enabled
		if ( 'file_browser' == $access_right ) {
			$private_folders_in_admin_dashboard = Helpers::get_settings( 'privateFoldersInAdminDashboard', false );

			if ( $private_folders_in_admin_dashboard ) {
				$folders = get_user_meta( get_current_user_id(), 'igd_folders', true );

				$can_access = $can_access || ! empty( $folders );
			}
		}

		// Check if media library integration is enabled
		if ( $can_access && 'media_library' == $access_right ) {
			$can_access = Integrations::instance()->is_active( 'media-library' );
		}

		return apply_filters( 'igd_can_access', $can_access, $access_right );
	}

	public static function get_user_access_data() {
		$access_users = Helpers::get_settings( "accessFileBrowserUsers", [] );
		$data         = [];

		if ( in_array( 'administrator', $access_users ) ) {
			$key = array_search( 'administrator', $access_users );
			unset( $access_users[ $key ] );
		}

		if ( ! empty( $access_users ) ) {

			if ( ! function_exists( 'wp_get_current_user' ) ) {
				include_once( ABSPATH . "wp-includes/pluggable.php" );
			}

			$current_user = wp_get_current_user();

			// Get assigned folders for current user
			if ( $current_user ) {
				$user_folders = Helpers::get_settings( 'userFolders', [] );

				if ( in_array( (int) $current_user->ID, array_map( 'intval', array_filter( (array) $access_users, 'is_numeric' ) ), true ) && isset( $user_folders[ $current_user->ID ] ) ) {
					$folders = $user_folders[ $current_user->ID ];
				} elseif ( ! empty( array_intersect( $current_user->roles, $access_users ) ) ) {
					$folders = [];
					foreach ( $access_users as $role ) {
						if ( in_array( $role, $current_user->roles ) ) {
							$u_folders = ! empty( $user_folders[ $role ] ) ? $user_folders[ $role ] : [];
							$folders   = array_merge( $folders, $u_folders );
						}
					}
				}
			}
		}


		// Check if privateFoldersInAdminDashboard is enabled
		if ( ! current_user_can( 'administrator' ) ) {
			$private_folders_in_admin_dashboard = Helpers::get_settings( 'privateFoldersInAdminDashboard', false );

			if ( $private_folders_in_admin_dashboard ) {
				$private_folders = get_user_meta( get_current_user_id(), 'igd_folders', true );

				// if not empty $private_folders, merge private folders with assigned folders
				if ( ! empty( $private_folders ) ) {
					$folders = ! empty( $folders ) ? array_merge( $folders, $private_folders ) : $private_folders;
				}
			}
		}


		if ( ! empty( $folders ) ) {

			$is_single_folder = count( array_unique( wp_list_pluck( $folders, 'id' ) ) ) == 1;

			// Get files from the single folder
			if ( $is_single_folder ) {

				$folder    = $folders[0];
				$folder_id = $folder['id'];

				$data['initParentFolder'] = $folder;

				$args = [
					'folder'      => $folder,
					'from_server' => true,
					'limit'       => 100,
				];

				$transient = get_transient( 'igd_latest_fetch_' . $folder_id );
				if ( $transient ) {
					$args['from_server'] = false;
				} else {
					set_transient( 'igd_latest_fetch_' . $folder_id, true, 2 * HOUR_IN_SECONDS );
				}

				// Fetch files
				$account_id = ! empty( $folder['accountId'] ) ? $folder['accountId'] : '';
				$files_data = App::instance( $account_id )->get_files( $args );

				if ( isset( $files_data['files'] ) ) {
					$data['initFolders'] = array_values( $files_data['files'] );
				}

				// Update the arguments for the next iteration
				$pageNumber                             = ! empty( $files_data['nextPageNumber'] ) ? $files_data['nextPageNumber'] : 0;
				$data['initParentFolder']['pageNumber'] = $pageNumber;

			} else {
				$data['initFolders'] = array_values( $folders );
			}
		}

		return ! empty( $data ) ? $data : false;
	}

	public static function server_throttle( $value = '' ) {
		$value = $value ?: Helpers::get_settings( 'serverThrottle', 'off' );

		if ( $value === 'off' ) {
			return;
		}

		$throttle_times = [
			'low'    => 50 * 1000,
			'medium' => 200 * 1000,
			'high'   => 1000 * 1000,
		];

		usleep( $throttle_times[ $value ] ?? 0 );
	}

	public static function get_grouped_parent_folders( $file, &$groupedFolders = [] ) {

		if ( empty( $file ) ) {
			return $groupedFolders;
		}

		$app = App::instance( $file['accountId'] );

		// Check if file has parents
		if ( ! empty( $file['parents'] ) ) {
			foreach ( $file['parents'] as $parent_id ) {
				if ( Access::$current && ! Access::$current->contains( $parent_id, $file['accountId'] ) ) { continue; }
                $parent_folder = Access::$current ? Access::$current->file( $parent_id, $file['accountId'] ) : $app->get_file_by_id( $parent_id );

				// Check if retrieved parent folder is indeed a directory
				if ( Helpers::is_dir( $parent_folder ) ) {

					// Each parent once: shared ancestors (or a loop in the tree) are not listed again
					if ( isset( $groupedFolders[ $parent_id ]['folder'] ) || count( $groupedFolders ) >= 100 ) {
						continue;
					}

					// The parent and its sub-folders
					$groupedFolders[ $parent_id ] = [
						'folder'   => $parent_folder,
						'children' => array_values( array_filter( (array) Helpers::get_child_items( $parent_folder ), function ( $item ) {
							return Helpers::is_dir( $item );
						} ) ),
					];

					// Recursively get parents of the parent folder
					Helpers::get_grouped_parent_folders( $parent_folder, $groupedFolders );

				}
			}
		}

		return $groupedFolders;
	}

	/**
	 * Delete the cached thumbnails (every size) and "missing" markers of the given files.
	 *
	 * @param string[] $ids Drive file IDs.
	 */
	public static function delete_thumbnails( $ids ) {
		$dir = self::get_cache_dir();

		if ( ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) $ids as $id ) {
			if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $id ) ) {
				continue;
			}

			foreach ( (array) glob( $dir . '/' . $id . '[=.]*' ) as $path ) {
				if ( is_file( $path ) ) {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		}
	}

	public static function delete_thumbnail_cache() {

		if ( is_dir( Helpers::get_cache_dir() ) ) {
			array_map( 'unlink', glob( Helpers::get_cache_dir() . "/*.*" ) );
		}
	}

	public static function sort_files( $files, $sort = [] ) {
		if ( empty( $files ) || ! is_array( $files ) ) {
			return [];
		}

		// Default sort settings
		$sort = wp_parse_args( $sort, [
			'sortBy'        => 'name',
			'sortDirection' => 'desc',
		] );

		$sort_by        = $sort['sortBy'];
		$sort_direction = strtolower( $sort['sortDirection'] ) === 'asc' ? SORT_ASC : SORT_DESC;
		$is_random      = ( $sort_by === 'random' );

		// Random sort (simple and fast)
		if ( $is_random ) {
			shuffle( $files );

			return $files;
		}

		// Values to compare, kept apart from the files so their own dates and sizes stay as they are
		foreach ( $files as &$file ) {
			$file['isFolder'] = Helpers::is_dir( $file );

			$value = $file[ $sort_by ] ?? '';

			if ( in_array( $sort_by, [ 'created', 'updated' ], true ) ) {
				$value = is_numeric( $value ) ? (int) $value : (int) strtotime( (string) $value );
			} elseif ( 'size' === $sort_by ) {
				$value = (int) $value;
			} else {
				$value = (string) $value;
			}

			$file['__igd_sort'] = $value;
		}
		unset( $file );

		$is_numeric_sort = in_array( $sort_by, [ 'created', 'updated', 'size' ], true );

		// Folders always come before files
		usort( $files, function ( $a, $b ) use ( $is_numeric_sort, $sort_direction ) {
			if ( $a['isFolder'] && ! $b['isFolder'] ) {
				return - 1;
			}
			if ( ! $a['isFolder'] && $b['isFolder'] ) {
				return 1;
			}

			$result = $is_numeric_sort
				? $a['__igd_sort'] <=> $b['__igd_sort']
				: strnatcasecmp( $a['__igd_sort'], $b['__igd_sort'] ); // natural, case-insensitive

			return $sort_direction === SORT_ASC ? $result : - $result;
		} );

		foreach ( $files as &$file ) {
			unset( $file['__igd_sort'] );
		}
		unset( $file );

		return array_values( $files );
	}

	public static function get_module_types( $type = '' ) {
		$types = [
			'browser' => [
				'title'       => __( 'File Browser', 'integrate-google-drive' ),
				'description' => __( 'Allow users to browse selected Google Drive files and folders directly on your site.', 'integrate-google-drive' ),
				'isPro'       => true,
			],

			'gallery' => [
				'title'       => __( 'Gallery', 'integrate-google-drive' ),
				'description' => __( 'Showcase images and videos in a responsive masonry grid with lightbox previews.', 'integrate-google-drive' ),
			],

			'review' => [
				'title'       => __( 'Client Review', 'integrate-google-drive' ),
				'description' => __( 'Allow users to review, select, and confirm their Google Drive file choices.', 'integrate-google-drive' ),
				'isPro'       => true,
			],

			'uploader' => [
				'title'       => __( 'File Uploader', 'integrate-google-drive' ),
				'description' => __( 'Let users upload files directly to a specific Google Drive folder.', 'integrate-google-drive' ),
				'isPro'       => true,
			],

			'media' => [
				'title'       => __( 'Audio & Video Player', 'integrate-google-drive' ),
				'description' => __( 'Stream audio and video files from Google Drive using a built-in media player.', 'integrate-google-drive' ),
				'isPro'       => true,
			],

			'search' => [
				'title'       => __( 'Drive Search', 'integrate-google-drive' ),
				'description' => __( 'Enable users to quickly search files and folders within your connected Google Drive.', 'integrate-google-drive' ),
				'isPro'       => true,
			],

			'embed' => [
				'title'       => __( 'Document Embed', 'integrate-google-drive' ),
				'description' => __( 'Easily embed Google Drive documents into your content.', 'integrate-google-drive' ),
			],

			'list' => [
				'title'       => __( 'File List', 'integrate-google-drive' ),
				'description' => __( 'List the Google Drive files with view and download options', 'integrate-google-drive' ),
			],

			'slider' => [
				'title'       => __( 'Carousel', 'integrate-google-drive' ),
				'description' => __( 'Display images, videos, and documents in a smooth, touch-friendly carousel slider.', 'integrate-google-drive' ),
				'isPro'       => true,
			],

			'table' => [
				'title'       => __( 'Sheet Table', 'integrate-google-drive' ),
				'description' => __( 'Show a Google Sheet as a searchable, sortable table that stays in sync with the sheet.', 'integrate-google-drive' ),
				'isPro'       => true,
			],
		];

		if ( $type ) {
			return isset( $types[ $type ] ) ? $types[ $type ] : [];
		}

		return $types;
	}

	public static function get_user_data( $args = [] ) {

		$defaults = [
			'number'  => 999,
			'offset'  => 0,
			'role'    => '',
			'search'  => '',
			'order'   => 'ASC',
			'orderby' => 'ID',
			'fields'  => 'all_with_meta',
		];

		$args        = wp_parse_args( $args, $defaults );
		$user_query  = new \WP_User_Query( $args );
		$users       = $user_query->get_results();
		$wp_roles    = wp_roles();
		$count_users = count_users();

		/**
		 * ------------------------------------------------------------------
		 * Build users list
		 * ------------------------------------------------------------------
		 */
		$user_data = array_map(
			function ( $user ) use ( $wp_roles ) {

				$roles = [];

				foreach ( (array) $user->roles as $role ) {
					if ( isset( $wp_roles->role_names[ $role ] ) ) {
						$roles[] = translate_user_role( $wp_roles->role_names[ $role ] );
					}
				}

				if ( empty( $roles ) ) {
					$roles[] = _x( 'None', 'No user roles', 'integrate-google-drive' );
				}

				$roles = apply_filters( 'igd_user_roles', $roles, $user );

				$folders = array_values(
					array_filter(
						(array) get_user_meta( $user->ID, 'igd_folders', true ),
						static fn( $folder ) => is_array( $folder ) && ! empty( $folder['id'] )
					)
				);

				return [
					'id'       => (int) $user->ID,
					'avatar'   => Helpers::get_user_gravatar( $user->ID ),
					'username' => $user->user_login,
					'name'     => $user->display_name,
					'email'    => $user->user_email,
					'role'     => implode( ', ', $roles ),
					'folders'  => $folders,
				];
			},
			$users
		);

		/**
		 * ------------------------------------------------------------------
		 * Build role list with counts (ALL registered roles)
		 * ------------------------------------------------------------------
		 */
		$role_counts = [];

		foreach ( $wp_roles->roles as $role_key => $role_data ) {
			$role_counts[ $role_key ] = isset( $count_users['avail_roles'][ $role_key ] )
				? (int) $count_users['avail_roles'][ $role_key ]
				: 0;
		}

		/**
		 * Allow filtering role counts
		 */
		$role_counts = apply_filters( 'igd_user_role_counts', $role_counts );

		return [
			'roles' => $role_counts,
			'total' => (int) $user_query->get_total(),
			'users' => array_values( $user_data ),
		];
	}

	public static function is_divi_builder() {
		return function_exists( 'et_fb_is_enabled' ) && et_fb_is_enabled();
	}

	public static function is_elementor_editor() {
		return isset( $_GET['elementor-preview'] );
	}

	public static function is_block_editor() {
		if ( function_exists( 'get_current_screen' ) ) {
			$current_screen = get_current_screen();

			return ! empty( $current_screen->is_block_editor );
		}

		return false;
	}

	public static function get_scopes_by_access_level( $access_level = false ) {

		if ( $access_level == 'app_folder' ) {
			return [
				'https://www.googleapis.com/auth/drive.file',
			];
		}

//	if ( $access_level == 'specific_folders'  ) {
//		return [
//			'https://www.googleapis.com/auth/drive',
//		];
//	}

		return [
			'https://www.googleapis.com/auth/drive',
		];
	}

	/**
	 * Cache directory for thumbnails.
	 *
	 * Created dynamically to avoid early wp_upload_dir() calls.
	 */
	public static function get_cache_dir(): string {
		$upload = wp_upload_dir();

		return trailingslashit( $upload['basedir'] ) . 'integrate-google-drive-thumbnails';
	}

	public static function get_all_parent_folders( $file, &$visited = [] ) {
		$list = [];

		if ( empty( $file['accountId'] ) || empty( $file['parents'] ) ) {
			return $list;
		}

		$app = App::instance( $file['accountId'] );

		foreach ( (array) $file['parents'] as $parent_id ) {
			// Each folder once, and never deeper than 100 levels (shared ancestors, loops)
			if ( isset( $visited[ $parent_id ] ) || count( $visited ) >= 100 ) {
				continue;
			}
			$visited[ $parent_id ] = true;

			$parent_folder = $app->get_file_by_id( $parent_id );

			if ( Helpers::is_dir( $parent_folder ) ) {
				$list[] = $parent_folder;
				$list   = array_merge( $list, Helpers::get_all_parent_folders( $parent_folder, $visited ) );
			}
		}

		return $list;
	}

	public static function get_image_size( $url, $referer = '' ) {
		// Set headers
		$headers = array( 'Range: bytes=0-131072' );
		if ( ! empty( $referer ) ) {
			array_push( $headers, 'Referer: ' . $referer );
		}

		// Get remote image
		$ch = curl_init();
		curl_setopt( $ch, CURLOPT_URL, $url );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, 1 );
		curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, 1 );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers );
		curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 5 );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 15 );
		$data        = curl_exec( $ch );
		$http_status = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		// Freed automatically since PHP 8.0; the call is deprecated in PHP 8.5
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch );
		}
		// 206 = the partial response the Range header asks for
		if ( ! in_array( $http_status, [ 200, 206 ], true ) || ! is_string( $data ) || '' === $data ) {
			return array( 0, 0 );
		}

		// The first bytes are usually enough to read the size from the header
		$info = @getimagesizefromstring( $data );
		if ( ! empty( $info[0] ) && ! empty( $info[1] ) ) {
			return array( (int) $info[0], (int) $info[1] );
		}

		$image = @imagecreatefromstring( $data );
		if ( ! $image ) {
			return array( 0, 0 );
		}

		$dims = array( imagesx( $image ), imagesy( $image ) );
		// Freed automatically since PHP 8.0; the call is deprecated in PHP 8.5
		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $image );
		}
		return $dims;
	}

	/**
	 * Checks if the current admin screen is related to WooCommerce (products, orders.)
	 *
	 * @return bool True if it's a WooCommerce screen, false otherwise.
	 */
	public static function is_woocommerce_screen() {
		if ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) {
			return true;
		}

		if ( function_exists( 'is_admin' ) && is_admin() ) {

			$current_screen = get_current_screen();


			if ( $current_screen && $current_screen->id === 'product' ) {
				return true;
			}
		}

		return false;
	}

	// ---- Moved to NameTemplates ----
	/** Moved to NameTemplates::contains_tags(); kept for add-ons and older custom code. */
	public static function contains_tags( $type = '', $template = '' ) {
		return NameTemplates::contains_tags( $type, $template );
	}

	/** Moved to NameTemplates::replace_template_tags(); kept for add-ons and older custom code. */
	public static function replace_template_tags( $data, $extra_tag_values = [] ) {
		return NameTemplates::replace_template_tags( $data, $extra_tag_values );
	}

	// ---- Moved to MimeTypes ----
	/** Moved to MimeTypes::mime_to_ext(); kept for add-ons and older custom code. */
	public static function mime_to_ext( $mime ) {
		return MimeTypes::mime_to_ext( $mime );
	}

	/** Moved to MimeTypes::get_mime_type(); kept for add-ons and older custom code. */
	public static function get_mime_type( $mime, $returnGroup = false ) {
		return MimeTypes::get_mime_type( $mime, $returnGroup );
	}

	/** Moved to MimeTypes::get_mime_icon(); kept for add-ons and older custom code. */
	public static function get_mime_icon( $mime ) {
		return MimeTypes::get_mime_icon( $mime );
	}

	// ---- Moved to Embeds ----
	/** Moved to Embeds::is_editable(); kept for add-ons and older custom code. */
	public static function is_editable( $type ) {
		return Embeds::is_editable( $type );
	}

	/** Moved to Embeds::get_export_as(); kept for add-ons and older custom code. */
	public static function get_export_as( $type ) {
		return Embeds::get_export_as( $type );
	}

	/** Moved to Embeds::get_embed_content(); kept for add-ons and older custom code. */
	public static function get_embed_content( $data ) {
		return Embeds::get_embed_content( $data );
	}

	/** Moved to Embeds::render_direct_media(); kept for add-ons and older custom code. */
	public static function render_direct_media( $url, $name, $width, $height, $is_image, $is_video, $is_audio, $file ) {
		return Embeds::render_direct_media( $url, $name, $width, $height, $is_image, $is_video, $is_audio, $file );
	}

	/** Moved to Embeds::get_preview_iframe_sandbox(); kept for add-ons and older custom code. */
	public static function get_preview_iframe_sandbox( $allow_popout = true, $allow_download = true ) {
		return Embeds::get_preview_iframe_sandbox( $allow_popout, $allow_download );
	}

	/** Moved to Embeds::render_iframe_embed(); kept for add-ons and older custom code. */
	public static function render_iframe_embed( $url, $width, $height, $allow_popout, $embed_type, $allow_download = true ) {
		return Embeds::render_iframe_embed( $url, $width, $height, $allow_popout, $embed_type, $allow_download );
	}

	/** Moved to Embeds::get_embed_url(); kept for add-ons and older custom code. */
	public static function get_embed_url( $file, $embed_type = 'readOnly', $direct_image = false, $is_preview = false, $popout = false, $download = true ) {
		return Embeds::get_embed_url( $file, $embed_type, $direct_image, $is_preview, $popout, $download );
	}

	// ---- Moved to Request ----
	/** Moved to Request::get_user_ip(); kept for add-ons and older custom code. */
	public static function get_user_ip() {
		return Request::get_user_ip();
	}

	/** Moved to Request::get_referrer(); kept for add-ons and older custom code. */
	public static function get_referrer() {
		return Request::get_referrer();
	}
}
