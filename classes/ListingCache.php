<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Change-validated cache of folder listings.
 *
 * Opening a folder used to list it from Google Drive on every request (1–2 s). This keeps the
 * raw Drive responses of a listing (the folder, its ancestors and its children) and serves them
 * again only while Google Drive's changes feed shows nothing in that set has changed.
 *
 * One change journal per account and drive is shared by every visitor and module, and is
 * refreshed from the changes feed at most every few seconds. A listing records the journal
 * generation it was built at; it is valid while no ID it depends on changed after that.
 *
 * Only listings use this. Previews, downloads and every other action still read live metadata.
 */
class ListingCache {

	/** Most items a listing may hold to be cached. */
	const MAX_ITEMS = 2000;

	/** Most changed IDs a journal remembers before it starts over. */
	const MAX_JOURNAL = 20000;

	/** Listing hits served in this request, keyed account:folder. */
	public static $hits = [];

	/** Local edit counters taken when a listing started. */
	private static $begin_local = [];

	/** Edits made through the plugin: these invalidate the account's cached listings right away. */
	const WRITES = [ 'upload', 'create', 'folder', 'move', 'rename', 'description', 'copy', 'delete', 'shared' ];

	public static function init() {
		add_action( 'igd_insert_log', [ __CLASS__, 'on_write' ], 5 );
	}

	public static function on_write( $data ) {
		if ( is_array( $data ) && in_array( $data['type'] ?? '', self::WRITES, true ) ) {
			self::touch( (string) ( $data['account_id'] ?? $data['account'] ?? '' ) );
		}
	}

	/** Bump the local edit counter of an account ('' = every account). */
	public static function touch( $account = '' ) {
		$local             = (array) get_option( 'igd_lst_local', [] );
		$key               = '' !== $account ? $account : '*';
		$local[ $key ]     = (int) ( $local[ $key ] ?? 0 ) + 1;
		update_option( 'igd_lst_local', $local, true );
	}

	private static function local( $account ) {
		$local = (array) get_option( 'igd_lst_local', [] );

		return (int) ( $local[ $account ] ?? 0 ) . '.' . (int) ( $local['*'] ?? 0 );
	}

	public static function enabled() {
		return (bool) apply_filters( 'igd_listing_cache_enabled', true );
	}

	/** Seconds between two checks of the changes feed (per account and drive). */
	public static function check_interval() {
		return max( 0, (int) apply_filters( 'igd_change_check_interval', 15 ) );
	}

	private static function journal_key( $account, $drive ) {
		return 'igd_chj_' . md5( $account . '|' . $drive );
	}

	private static function entry_key( $account, $folder_id ) {
		return 'igd_lst_' . md5( $account . '|' . $folder_id );
	}

	private static function special( $folder_id ) {
		return in_array( $folder_id, [ '', 'shared', 'starred', 'computers', 'shared-drives' ], true );
	}

	/* ------------------------------------------------------------------
	 * Change journal
	 * ------------------------------------------------------------------ */

	/**
	 * The journal for an account and drive, brought up to date when it is older than the check interval.
	 *
	 * @return array|null [token, gen, floor, changed, checked] or null when the feed can't be read.
	 */
	public static function journal( $account, $drive = '', $force = false ) {
		$key     = self::journal_key( $account, $drive );
		$journal = get_transient( $key );

		if ( ! is_array( $journal ) || empty( $journal['token'] ) ) {
			$token = self::start_token( $account, $drive );
			if ( ! $token ) {
				return null;
			}

			$journal = [ 'token' => $token, 'gen' => 1, 'floor' => 1, 'changed' => [], 'checked' => time() ];
			set_transient( $key, $journal, WEEK_IN_SECONDS );

			return $journal;
		}

		if ( ! $force && time() - (int) $journal['checked'] < self::check_interval() ) {
			return $journal;
		}

		$changes = self::read_changes( $account, $drive, $journal['token'] );

		if ( null === $changes ) {
			// Feed unreadable or too far behind: start over, every older listing becomes invalid.
			$token = self::start_token( $account, $drive );
			if ( ! $token ) {
				return null;
			}
			$journal = [ 'token' => $token, 'gen' => $journal['gen'] + 1, 'floor' => $journal['gen'] + 1, 'changed' => [], 'checked' => time() ];
		} else {
			if ( $changes['ids'] ) {
				$journal['gen'] ++;
				foreach ( $changes['ids'] as $id ) {
					$journal['changed'][ $id ] = $journal['gen'];
				}
				if ( count( $journal['changed'] ) > self::MAX_JOURNAL ) {
					$journal['floor']   = $journal['gen'] + 1;
					$journal['changed'] = [];
				}
			}
			$journal['token']   = $changes['token'];
			$journal['checked'] = time();
		}

		set_transient( $key, $journal, WEEK_IN_SECONDS );

		return $journal;
	}

	private static function start_token( $account, $drive ) {
		try {
			$params = [ 'supportsAllDrives' => true ];
			if ( $drive ) {
				$params['driveId'] = $drive;
			}

			$service = App::instance( $account )->service;
			if ( ! isset( $service->changes ) ) {
				return '';
			}

			return (string) $service->changes->getStartPageToken( $params )->getStartPageToken();
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Changed IDs since a token: each changed item and the folders it is (now) in.
	 *
	 * @return array|null ['ids' => [], 'token' => newToken] or null when the feed can't be followed.
	 */
	public static function read_changes( $account, $drive, $token ) {
		$params = [
			'pageSize'                  => 1000,
			'includeRemoved'            => true,
			'supportsAllDrives'         => true,
			'includeItemsFromAllDrives' => true,
			'fields'                    => 'nextPageToken,newStartPageToken,changes(fileId,removed,file(parents))',
		];
		if ( $drive ) {
			$params['driveId'] = $drive;
		}

		$ids = [];

		try {
			for ( $page = 0; $page < 10; $page ++ ) {
				$response = App::instance( $account )->service->changes->listChanges( $token, $params );

				foreach ( (array) $response->getChanges() as $change ) {
					$id = (string) $change->getFileId();
					if ( '' !== $id ) {
						$ids[ $id ] = true;
					}

					$file = $change->getFile();
					if ( $file ) {
						foreach ( (array) $file->getParents() as $parent ) {
							$ids[ (string) $parent ] = true;
						}
					}
				}

				if ( $response->getNewStartPageToken() ) {
					return [ 'ids' => array_keys( $ids ), 'token' => (string) $response->getNewStartPageToken() ];
				}

				$token = (string) $response->getNextPageToken();
				if ( '' === $token ) {
					return null;
				}
			}
		} catch ( \Throwable $e ) {
			Helpers::debug_log( 'Listing cache: changes feed failed - ' . $e->getMessage() );
		}

		return null;
	}

	/* ------------------------------------------------------------------
	 * Listings
	 * ------------------------------------------------------------------ */

	/**
	 * A still-valid cached listing, or null.
	 */
	public static function get( $account, $folder_id ) {
		if ( ! self::enabled() || self::special( $folder_id ) ) {
			return null;
		}

		$entry = get_transient( self::entry_key( $account, $folder_id ) );
		if ( ! is_array( $entry ) || empty( $entry['ids'] ) || ( $entry['local'] ?? '' ) !== self::local( $account ) ) {
			return null;
		}

		$journal = self::journal( $account, $entry['drive'] ?? '' );
		if ( ! $journal || (int) $entry['gen'] < (int) $journal['floor'] ) {
			return null;
		}

		foreach ( $entry['ids'] as $id ) {
			if ( isset( $journal['changed'][ $id ] ) && $journal['changed'][ $id ] > (int) $entry['gen'] ) {
				return null;
			}
		}

		return $entry;
	}

	/**
	 * The journal generation to stamp a listing built from now on.
	 */
	public static function begin( $account, $drive ) {
		if ( ! self::enabled() ) {
			return 0;
		}

		// Counters are taken before listing, so edits made meanwhile invalidate this listing
		self::$begin_local[ $account ] = self::local( $account );

		$journal = self::journal( $account, $drive );

		return $journal ? (int) $journal['gen'] : 0;
	}

	/**
	 * Save a listing: the raw Drive responses for the folder, its ancestors and its children.
	 *
	 * @param array $meta     Folder and ancestors: id => SDK object.
	 * @param array $children Children SDK objects as listed.
	 */
	public static function save( $account, $folder_id, $drive, $gen, array $meta, array $children, $listed = '' ) {
		if ( ! $gen || self::special( $folder_id ) || count( $children ) > self::MAX_ITEMS ) {
			return;
		}

		$simple = static function ( $item ) {
			return is_object( $item ) && method_exists( $item, 'toSimpleObject' ) ? json_decode( wp_json_encode( $item->toSimpleObject() ), true ) : null;
		};

		$entry = [ 'gen' => (int) $gen, 'drive' => (string) $drive, 'listed' => (string) ( $listed ?: $folder_id ), 'local' => self::$begin_local[ $account ] ?? self::local( $account ), 'meta' => [], 'children' => [], 'ids' => [ (string) $folder_id, (string) ( $listed ?: $folder_id ) ] ];

		foreach ( $meta as $id => $item ) {
			$data = $simple( $item );
			if ( $data && ! empty( $data['id'] ) ) {
				$entry['meta'][ (string) $data['id'] ] = $data;
				$entry['ids'][]                        = (string) $data['id'];
			}
		}

		foreach ( $children as $item ) {
			$data = $simple( $item );
			if ( $data && ! empty( $data['id'] ) ) {
				$entry['children'][] = $data;
				$entry['ids'][]      = (string) $data['id'];
			}
		}

		$entry['ids'] = array_values( array_unique( $entry['ids'] ) );

		set_transient( self::entry_key( $account, $folder_id ), $entry, DAY_IN_SECONDS );
	}

	/* ------------------------------------------------------------------
	 * Single items (permission checks walk a file's parent folders)
	 * ------------------------------------------------------------------ */

	/** Most single items remembered per account before older ones are simply left to expire. */
	const ITEM_TTL = DAY_IN_SECONDS;

	private static function item_key( $account, $id ) {
		return 'igd_itm_' . md5( $account . '|' . $id );
	}

	/** The journal generation to stamp an item read from Drive from now on (0 = don't cache). */
	public static function item_begin( $account ) {
		if ( ! self::enabled() ) {
			return 0;
		}

		self::$begin_local[ $account ] = self::local( $account );
		$journal = self::journal( $account, '' );

		return $journal ? (int) $journal['gen'] : 0;
	}

	/**
	 * A Drive item read earlier, while the changes feed shows it hasn't changed since. Only My Drive items:
	 * shared drives keep their own change feeds.
	 */
	public static function item_get( $account, $id ) {
		if ( ! self::enabled() ) {
			return null;
		}

		$entry = get_transient( self::item_key( $account, $id ) );
		if ( ! is_array( $entry ) || empty( $entry['data'] ) || ( $entry['local'] ?? '' ) !== self::local( $account ) ) {
			return null;
		}

		$journal = self::journal( $account, '' );
		if ( ! $journal || (int) $entry['gen'] < (int) $journal['floor'] ) {
			return null;
		}

		if ( isset( $journal['changed'][ $id ] ) && $journal['changed'][ $id ] > (int) $entry['gen'] ) {
			return null;
		}

		$rows = self::objects( [ $entry['data'] ], $account );

		return $rows ? $rows[0] : null;
	}

	public static function item_set( $account, $id, $item, $gen ) {
		if ( ! $gen || ! is_object( $item ) || ! method_exists( $item, 'toSimpleObject' ) || (string) $item->getId() !== (string) $id ) {
			return;
		}

		if ( method_exists( $item, 'getDriveId' ) && $item->getDriveId() ) {
			return;
		}

		set_transient( self::item_key( $account, $id ), [
			'gen'   => (int) $gen,
			'local' => self::$begin_local[ $account ] ?? self::local( $account ),
			'data'  => json_decode( wp_json_encode( $item->toSimpleObject() ), true ),
		], self::ITEM_TTL );
	}

	public static function forget( $account, $folder_id ) {
		delete_transient( self::entry_key( $account, $folder_id ) );
	}

	/** Rebuild SDK objects from cached arrays (loads the Drive SDK through App first). */
	public static function objects( array $rows, $account = '' ) {
		if ( ! class_exists( '\IGDGoogle_Service_Drive_DriveFile' ) ) {
			App::instance( $account ?: null );
		}
		if ( ! class_exists( '\IGDGoogle_Service_Drive_DriveFile' ) ) {
			return [];
		}

		$out = [];
		foreach ( $rows as $row ) {
			$out[] = new \IGDGoogle_Service_Drive_DriveFile( $row );
		}

		return $out;
	}

	/**
	 * Remove every cached listing and journal (Clear cache, account removed, etc.).
	 */
	public static function flush() {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_igd\\_lst\\_%' OR option_name LIKE '\\_transient\\_timeout\\_igd\\_lst\\_%' OR option_name LIKE '\\_transient\\_igd\\_chj\\_%' OR option_name LIKE '\\_transient\\_timeout\\_igd\\_chj\\_%' OR option_name LIKE '\\_transient\\_igd\\_itm\\_%' OR option_name LIKE '\\_transient\\_timeout\\_igd\\_itm\\_%'" );

		if ( wp_using_ext_object_cache() && function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
		}
	}
}
