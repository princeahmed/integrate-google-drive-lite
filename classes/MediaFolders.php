<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * The Google Drive folders a user works with in the WordPress Media Library.
 *
 * Site users get the folders chosen in the plugin settings; integrations can give a user their own
 * (a Dokan vendor gets the folders they picked in their dashboard). Users who reach Drive only through
 * the media library are limited to these folders and what is inside them (see Access::authorize()).
 */
class MediaFolders {

	/**
	 * @param int|null $user_id Defaults to the current user.
	 *
	 * @return array[] Folders as {id, accountId, name, ...}.
	 */
	public static function for_user( $user_id = null ) {
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;

		$folders = Helpers::get_settings( 'mediaLibraryFolders', [] );

		/**
		 * The media library folders for a user.
		 *
		 * @param array $folders The folders from the plugin settings.
		 * @param int   $user_id
		 */
		$folders = apply_filters( 'igd_media_library_folders', is_array( $folders ) ? $folders : [], $user_id );

		return array_values( array_filter( (array) $folders, [ __CLASS__, 'is_folder_ref' ] ) );
	}

	/** The same folders as Access roots: account ID => folder IDs. */
	public static function roots( $user_id = null ) {
		$roots = [];

		foreach ( self::for_user( $user_id ) as $folder ) {
			$roots[ (string) $folder['accountId'] ][] = (string) $folder['id'];
		}

		return $roots;
	}

	/** Whether this is one of the user's media library folders itself (not a folder inside one). */
	public static function is_root( $folder_id, $account_id, $user_id = null ) {
		return in_array( (string) $folder_id, self::roots( $user_id )[ (string) $account_id ] ?? [], true );
	}

	/**
	 * Keep only folders in the given Google accounts (for folders a user picked themselves).
	 *
	 * @param array    $folders
	 * @param string[] $account_ids
	 */
	public static function in_accounts( $folders, $account_ids ) {
		$account_ids = array_map( 'strval', (array) $account_ids );

		return array_values( array_filter( (array) $folders, function ( $folder ) use ( $account_ids ) {
			return self::is_folder_ref( $folder ) && in_array( (string) $folder['accountId'], $account_ids, true );
		} ) );
	}

	/**
	 * Clean folders posted by a browser before they are saved: only well-formed folders in the given
	 * accounts, only the fields the media library uses, each folder once.
	 *
	 * @param mixed    $folders
	 * @param string[] $account_ids
	 *
	 * @return array[]
	 */
	public static function sanitize( $folders, $account_ids ) {
		$clean = [];

		foreach ( self::in_accounts( is_array( $folders ) ? $folders : [], $account_ids ) as $folder ) {
			$key = $folder['accountId'] . '/' . $folder['id'];

			if ( isset( $clean[ $key ] ) ) {
				continue;
			}

			$clean[ $key ] = [
				'id'        => (string) $folder['id'],
				'name'      => sanitize_text_field( (string) ( $folder['name'] ?? '' ) ),
				'iconLink'  => esc_url_raw( (string) ( $folder['iconLink'] ?? '' ) ),
				'accountId' => (string) $folder['accountId'],
			];
		}

		return array_values( $clean );
	}

	private static function is_folder_ref( $folder ) {
		return is_array( $folder )
		       && ! empty( $folder['id'] ) && is_scalar( $folder['id'] ) && preg_match( '/^[A-Za-z0-9_-]+$/', (string) $folder['id'] )
		       && ! empty( $folder['accountId'] ) && is_scalar( $folder['accountId'] );
	}
}
