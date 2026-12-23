<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

class Search {

	/**
	 * Singleton instance
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Account ID
	 *
	 * @var string
	 */
	private $account_id;

	/**
	 * Account data
	 *
	 * @var array
	 */
	private $account;

	/**
	 * App instance
	 *
	 * @var App
	 */
	private $app;

	/**
	 * Current root folder
	 *
	 * @var array|null
	 */
	private $folder = null;

	/**
	 * Constructor
	 *
	 * @param string|null $account_id
	 */
	private function __construct( $account_id = null ) {

		$this->account_id = $account_id ?: Account::instance()->get_active_account_id();
		$this->account    = Account::instance()->get_accounts( $this->account_id );
		$this->app        = App::instance( $this->account_id );
	}

	/**
	 * Search files
	 *
	 * @param array $posted
	 *
	 * @return array
	 */
	public function get_files( array $posted = [] ): array {

		$folders          = $posted['folders'] ?? [];
		$filters          = $posted['filters'] ?? [];
		$sort             = $posted['sort'] ?? [ 'sortBy' => 'name', 'sortDirection' => 'asc' ];
		$keyword          = ! empty( $posted['keyword'] ) && is_scalar( $posted['keyword'] ) ? trim( sanitize_text_field( wp_unslash( $posted['keyword'] ) ) ) : '';
		$full_text_search = filter_var( $posted['fullTextSearch'] ?? true, FILTER_VALIDATE_BOOLEAN );

		// Drive splits names into tokens and matches each token as a prefix, so "J100" also
		// finds "J069 Parker 100". Keep only names that really contain every typed word.
		$name_filter = $this->name_filter( $keyword );

		if ( ! empty( $folders ) ) {
			$this->folder = $folders[0];
		}

		$parent_ids = $this->get_search_folder_ids( $folders );
		$args       = $this->build_base_query_args();

		$files = [];

		// Very broad keywords can match thousands of files; stop paging once enough are found.
		$limit = max( 0, (int) apply_filters( 'igd_search_max_results', 500 ) );

		if ( ! empty( $parent_ids ) ) {
			foreach ( array_chunk( $parent_ids, 99 ) as $parents ) {
				$files = array_merge( $files, $this->search_parents( $args, $keyword, $parents, $full_text_search, $name_filter, $limit ? $limit - count( $files ) : 0 ) );

				if ( $limit && count( $files ) >= $limit ) {
					break;
				}
			}
		} else {
			$files = $this->search_parents( $args, $keyword, [], $full_text_search, $name_filter, $limit );
		}

		// Full-text results can repeat a file across pages: keep one entry per file.
		$unique = [];
		foreach ( $files as $file ) {
			$unique[ (string) $file['id'] ] = $file;
		}

		$result = $this->app->apply_filters_and_sorting( array_values( $unique ), $filters, $sort );

		// Log with the number of results, so Insights can show searches that found nothing
		$this->log_search( $keyword, count( $result ) );

		return $result;
	}

	/* -------------------------------------------------------------------------
	 * Query helpers
	 * ---------------------------------------------------------------------- */

	/**
	 * Base query arguments
	 *
	 * @return array
	 */
	private function build_base_query_args( $folder = null ): array {

		$folder   = $folder ?: $this->folder;
		$drive_id = ! empty( $folder ) ? $this->app->resolve_folder_drive_id( $folder ) : '';

		$args = [
			'fields'                    => $this->app->list_fields,
			'pageSize'                  => 500,
			'supportsAllDrives'         => true,
			'includeItemsFromAllDrives' => ! empty( $drive_id ),
			'corpora'                   => empty( $drive_id ) ? 'user' : 'drive',
		];

		if ( ! empty( $drive_id ) ) {
			$args['driveId'] = $drive_id;
		}

		if ( ! empty( $this->account['scope'] ) && 'app_folder' === $this->account['scope'] ) {
			$args['spaces'] = 'appDataFolder';
		}

		return $args;
	}

	/**
	 * Run the name search, and the full-text search when enabled, for one set of parent folders.
	 *
	 * @param array $args
	 * @param string $keyword Raw (unescaped) keyword.
	 * @param array $parents
	 * @param bool $full_text
	 * @param callable|null $name_filter
	 * @param int $limit
	 *
	 * @return array
	 */
	private function search_parents( array $args, string $keyword, array $parents, bool $full_text, $name_filter, int $limit ): array {

		$args['q'] = $this->build_query( "name contains '" . $this->escape( $keyword ) . "'", $parents );
		$files     = $this->fetch_files( $args, $limit, $name_filter );

		// Full text: the keyword as an exact phrase, in the content or the name. These results are kept as Google returns them.
		$phrase = trim( preg_replace( '/\s+/u', ' ', str_replace( '"', ' ', $keyword ) ) );

		if ( $full_text && '' !== $phrase && ( ! $limit || count( $files ) < $limit ) ) {
			$args['q'] = $this->build_query( "fullText contains '\"" . $this->escape( $phrase ) . "\"'", $parents );
			$files     = array_merge( $files, $this->fetch_files( $args, $limit ? $limit - count( $files ) : 0 ) );
		}

		return $files;
	}

	/**
	 * Escape a value for a single-quoted Drive query string.
	 *
	 * @param string $value
	 *
	 * @return string
	 */
	private function escape( string $value ): string {
		return str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value );
	}

	/**
	 * Literal name filter: every word of the keyword must appear in the name (case-insensitive).
	 *
	 * @param string $keyword
	 *
	 * @return callable|null Null when there is nothing to filter on.
	 */
	private function name_filter( string $keyword ) {

		$words = preg_split( '/\s+/u', $keyword, - 1, PREG_SPLIT_NO_EMPTY );

		if ( empty( $words ) ) {
			return null;
		}

		return static function ( string $name ) use ( $words ): bool {
			foreach ( $words as $word ) {
				if ( false === mb_stripos( $name, $word, 0, 'UTF-8' ) ) {
					return false;
				}
			}

			return true;
		};
	}

	/**
	 * Build Drive search query
	 *
	 * @param string $match The keyword condition.
	 * @param array $parents
	 *
	 * @return string
	 */
	private function build_query( string $match, array $parents ): string {

		$conditions = [ $match ];

		if ( ! empty( $parents ) ) {
			if ( 1 === count( $parents ) ) {
				$conditions[] = "'{$parents[0]}' in parents";
			} else {
				$conditions[] = "('" . implode( "' in parents or '", $parents ) . "' in parents)";
			}
		}

		$conditions[] = 'trashed = false';

		return implode( ' and ', $conditions );
	}

	/**
	 * Fetch paginated files from Drive
	 *
	 * @param array $args
	 * @param int $limit Stop after this many files (0 = no limit).
	 * @param callable|null $name_filter Keep only files whose name passes this check.
	 *
	 * @return array
	 */
	private function fetch_files( array $args, int $limit = 0, $name_filter = null ): array {

		$files      = [];
		$page_token = '';

		do {
			try {
				if ( $page_token ) {
					$args['pageToken'] = $page_token;
				}

				$response   = $this->app->service->files->listFiles( $args );
				$page_token = $response->getNextPageToken() ?: '';

				foreach ( (array) $response->getFiles() as $item ) {
					if ( $name_filter && ! $name_filter( (string) $item->getName() ) ) {
						continue;
					}

                    if ( Access::$current ) { Access::$current->remember_server_file( $item, $this->account_id ); }
					$mapped = Helpers::file_map( $item, $this->account_id );
                    if ( ! empty( $mapped['id'] ) ) { $files[] = $mapped; }
				}

			} catch ( \Exception $e ) {
				error_log( 'IGD Search Error: ' . $e->getMessage() );
                throw $e;
			}

		} while ( $page_token && ( ! $limit || count( $files ) < $limit ) );

		return $limit ? array_slice( $files, 0, $limit ) : $files;
	}

	/* -------------------------------------------------------------------------
	 * Folder helpers
	 * ---------------------------------------------------------------------- */

	/**
	 * Resolve valid folder IDs for searching
	 *
	 * @param array $folders
	 *
	 * @return array
	 */
	private function get_search_folder_ids( array $folders ): array {

		$roots = [];

		foreach ( $folders as $folder ) {

			if ( $this->is_invalid_search_folder( $folder ) ) {
				continue;
			}

			if ( ! empty( $folder['shortcutDetails']['targetId'] ) ) {
				$folder = $this->app->get_file_by_id( $folder['shortcutDetails']['targetId'] );
			}

			if ( empty( $folder['id'] ) ) {
				continue;
			}

			$roots[ (string) $folder['id'] ] = $folder;
		}

		if ( empty( $roots ) ) {
			return [];
		}

		$trees = $this->get_descendant_folder_trees( $roots );
		$ids   = [];

		foreach ( array_keys( $roots ) as $root_id ) {
			$ids[] = (string) $root_id;
			$ids   = array_merge( $ids, $trees[ (string) $root_id ] ?? [] );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Prepare the folder-tree cache for the given folders without running a search.
	 *
	 * Called when a search module loads (or a search box gets focus) so the first
	 * real search does not pay for the folder discovery.
	 *
	 * @param array $folders
	 *
	 * @return int Number of folders that will be searched.
	 */
	public function warm( array $folders ): int {

		if ( ! empty( $folders ) ) {
			$this->folder = $folders[0];
		}

		return count( $this->get_search_folder_ids( $folders ) );
	}

	/**
	 * Get the IDs of every folder below each root folder.
	 *
	 * Folder trees are cached. A cached tree is reused after one Drive "changes" request
	 * confirms that no folder inside it was added, moved, trashed or removed since it was
	 * built (trees sharing a change token are validated together). Trees that are missing
	 * or stale are discovered together, one tree level per round of requests.
	 *
	 * @param array $roots Root folders keyed by ID.
	 *
	 * @return array Descendant folder IDs keyed by root ID.
	 */
	private function get_descendant_folder_trees( array $roots ): array {

		$unrestricted  = ! Access::$current || Access::$current->unrestricted( $this->account_id );
		$ttl           = (int) apply_filters( 'igd_search_tree_cache_ttl', 86400 );
		$recheck_after = (int) apply_filters( 'igd_search_tree_recheck_interval', 30 );
		$generation    = (int) get_option( 'igd_search_tree_gen', 0 );

		$trees    = [];
		$entries  = [];
		$to_check = [];
		$to_build = [];

		foreach ( $roots as $root_id => $folder ) {
			$root_id  = (string) $root_id;
			$drive_id = (string) $this->app->resolve_folder_drive_id( $folder );
			$key      = 'igd_search_tree_' . md5( implode( '|', [ $this->account_id, $root_id, $drive_id, (int) $unrestricted, $generation ] ) );
			$cached   = $ttl > 0 ? get_transient( $key ) : false;

			$entries[ $root_id ] = [ 'key' => $key, 'cached' => $cached ];

			if ( is_array( $cached ) && isset( $cached['ids'], $cached['token'], $cached['built'] ) && ( time() - (int) $cached['built'] ) < $ttl ) {

				// Validated moments ago (e.g. the visitor is refining a search): reuse as is.
				if ( ! empty( $cached['checked'] ) && ( time() - (int) $cached['checked'] ) < $recheck_after ) {
					$trees[ $root_id ] = $cached['ids'];
				} else {
					$to_check[ $drive_id . '|' . $cached['token'] ][] = $root_id;
				}
			} else {
				$to_build[ $drive_id ][ $root_id ] = $folder;
			}
		}

		// One changes request per change token validates every cached tree that shares it.
		foreach ( $to_check as $group => $root_ids ) {
			list( $drive_id, $token ) = explode( '|', $group, 2 );

			$tree_ids = [];
			foreach ( $root_ids as $root_id ) {
				$tree_ids[] = $root_id;
				$tree_ids   = array_merge( $tree_ids, $entries[ $root_id ]['cached']['ids'] );
			}

			$new_token = $this->get_unchanged_token( $token, $drive_id, $tree_ids );

			foreach ( $root_ids as $root_id ) {
				if ( $new_token ) {
					$cached            = $entries[ $root_id ]['cached'];
					$cached['token']   = $new_token;
					$cached['checked'] = time();
					set_transient( $entries[ $root_id ]['key'], $cached, $ttl );

					$trees[ $root_id ] = $cached['ids'];
				} else {
					$to_build[ $drive_id ][ $root_id ] = $roots[ $root_id ];
				}
			}
		}

		foreach ( $to_build as $drive_id => $root_folders ) {
			// Take the change token before listing, so changes made while listing are seen next time.
			$token = $ttl > 0 ? $this->get_start_page_token( (string) $drive_id ) : '';

			foreach ( $this->fetch_descendant_folder_trees( $root_folders, $unrestricted ) as $root_id => $ids ) {
				$trees[ (string) $root_id ] = $ids;

				if ( $token ) {
					set_transient( $entries[ (string) $root_id ]['key'], [ 'ids' => $ids, 'token' => $token, 'built' => time(), 'checked' => time() ], $ttl );
				}
			}
		}

		if ( Access::$current ) {
			foreach ( $trees as $root_id => $ids ) {
				Access::$current->trust_descendants( $this->account_id, (string) $root_id, $ids );
			}
		}

		return $trees;
	}

	/**
	 * List every folder below a set of root folders of the same drive.
	 *
	 * Each Drive request asks for the sub-folders of up to 50 parents at once and only
	 * returns IDs and parents, so the number of requests depends on the depth of the
	 * trees rather than on the number of folders. A folder below several roots (nested
	 * module folders) is attributed to each of them.
	 *
	 * @param array $root_folders Root folders keyed by ID.
	 * @param bool $follow_shortcuts Follow shortcuts to folders (unrestricted access only,
	 *                               matching the previous recursive behaviour).
	 *
	 * @return array Descendant folder IDs keyed by root ID.
	 */
	private function fetch_descendant_folder_trees( array $root_folders, bool $follow_shortcuts ): array {

		$folder_mime   = 'application/vnd.google-apps.folder';
		$shortcut_mime = 'application/vnd.google-apps.shortcut';

		$args             = $this->build_base_query_args( reset( $root_folders ) );
		$args['fields']   = 'nextPageToken,files(id,parents,shortcutDetails(targetId,targetMimeType))';
		$args['pageSize'] = 1000;

		$types = $follow_shortcuts
			? "(mimeType = '{$folder_mime}' or mimeType = '{$shortcut_mime}')"
			: "mimeType = '{$folder_mime}'";

		$owners = []; // folder ID => [ root ID => true ]
		$trees  = []; // root ID => [ folder ID => true ]

		foreach ( array_keys( $root_folders ) as $root_id ) {
			$root_id                       = (string) $root_id;
			$owners[ $root_id ][ $root_id ] = true;
			$trees[ $root_id ]             = [];
		}

		$level = array_keys( $trees );
		$depth = 0;

		// Drive folders can be nested at most 100 levels deep.
		while ( $level && $depth ++ < 100 ) {
			$next = [];

			foreach ( array_chunk( $level, 50 ) as $parents ) {
				$args['q'] = "('" . implode( "' in parents or '", $parents ) . "' in parents) and trashed = false and {$types}";
				unset( $args['pageToken'] );

				do {
					$response = $this->app->service->files->listFiles( $args );

					foreach ( (array) $response->getFiles() as $item ) {
						$id       = (string) $item->getId();
						$shortcut = $item->getShortcutDetails();

						if ( $shortcut ) {
							if ( $folder_mime !== $shortcut->getTargetMimeType() ) {
								continue;
							}

							$id = (string) $shortcut->getTargetId();
						}

						if ( '' === $id ) {
							continue;
						}

						foreach ( (array) $item->getParents() as $parent ) {
							foreach ( array_keys( $owners[ (string) $parent ] ?? [] ) as $root_id ) {
								$root_id = (string) $root_id;

								if ( $id === $root_id || isset( $trees[ $root_id ][ $id ] ) ) {
									continue;
								}

								$trees[ $root_id ][ $id ] = true;
								$owners[ $id ][ $root_id ] = true;
								$next[ $id ]               = true;
							}
						}
					}

					$args['pageToken'] = $response->getNextPageToken();
				} while ( ! empty( $args['pageToken'] ) );
			}

			$level = array_map( 'strval', array_keys( $next ) );
		}

		return array_map( function ( $tree ) {
			return array_map( 'strval', array_keys( $tree ) );
		}, $trees );
	}

	/**
	 * Current Drive change token.
	 *
	 * @param string $drive_id
	 *
	 * @return string
	 */
	private function get_start_page_token( string $drive_id ): string {

		try {
			$params = [ 'supportsAllDrives' => true ];

			if ( $drive_id ) {
				$params['driveId'] = $drive_id;
			}

			return (string) $this->app->service->changes->getStartPageToken( $params )->getStartPageToken();
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Check whether a cached folder tree is still valid.
	 *
	 * @param string $token Change token stored with the tree.
	 * @param string $drive_id
	 * @param array $tree_ids Root and descendant folder IDs.
	 *
	 * @return string|false The newest change token if no folder of the tree changed, false otherwise.
	 */
	private function get_unchanged_token( string $token, string $drive_id, array $tree_ids ) {

		$tree   = array_fill_keys( $tree_ids, true );
		$params = [
			'pageSize'                  => 1000,
			'includeRemoved'            => true,
			'supportsAllDrives'         => true,
			'includeItemsFromAllDrives' => true,
			'fields'                    => 'nextPageToken,newStartPageToken,changes(fileId,removed,file(mimeType,parents,shortcutDetails(targetMimeType)))',
		];

		if ( $drive_id ) {
			$params['driveId'] = $drive_id;
		}

		try {
			// A busy drive may have many unrelated changes; give up after a few pages and rebuild.
			for ( $page = 0; $page < 5; $page ++ ) {
				$response = $this->app->service->changes->listChanges( $token, $params );

				foreach ( (array) $response->getChanges() as $change ) {

					// A folder of the tree was renamed, moved, trashed or removed.
					if ( isset( $tree[ $change->getFileId() ] ) ) {
						return false;
					}

					$file = $change->getFile();

					if ( ! $file || $change->getRemoved() ) {
						continue;
					}

					$shortcut  = $file->getShortcutDetails();
					$is_folder = 'application/vnd.google-apps.folder' === $file->getMimeType()
					             || ( $shortcut && 'application/vnd.google-apps.folder' === $shortcut->getTargetMimeType() );

					if ( ! $is_folder ) {
						continue;
					}

					// A folder was created in, or moved into, the tree.
					foreach ( (array) $file->getParents() as $parent ) {
						if ( isset( $tree[ $parent ] ) ) {
							return false;
						}
					}
				}

				if ( $response->getNewStartPageToken() ) {
					return (string) $response->getNewStartPageToken();
				}

				$token = (string) $response->getNextPageToken();

				if ( ! $token ) {
					return false;
				}
			}
		} catch ( \Throwable $e ) {
			Helpers::debug_log( 'Search tree cache check failed: ' . $e->getMessage() );
		}

		return false;
	}

	/**
	 * Check if folder is invalid for searching
	 *
	 * @param array $folder
	 *
	 * @return bool
	 */
	private function is_invalid_search_folder( array $folder ): bool {

		if ( empty( $folder['id'] ) || ! Helpers::is_dir( $folder ) ) {
			return true;
		}

		if ( Access::$current && ! Access::$current->unrestricted( $this->account_id ) ) { return false; }

		$invalid_ids = [ 'root', 'computers', 'shared-drives', 'shared', 'starred' ];

		if ( 'entire_drive' === ( $this->account['scope'] ?? '' ) ) {
			$invalid_ids[] = $this->account['root_id'];
		}

		return in_array( $folder['id'], $invalid_ids, true );
	}

	/* -------------------------------------------------------------------------
	 * Utilities
	 * ---------------------------------------------------------------------- */

	/**
	 * Log search action
	 *
	 * @param string $keyword
	 */
	private function log_search( string $keyword, int $found = -1 ): void {
		do_action(
			'igd_insert_log',
			[
				'type'    => 'search',
				'file_id' => $keyword,
				'account' => $this->account_id,
				'meta'    => $found >= 0 ? $found : null,
			]
		);
	}

	/**
	 * Singleton accessor
	 *
	 * @param string|null $account_id
	 *
	 * @return self
	 */
	public static function instance( $account_id = null ): self {
		if ( null === self::$instance || self::$instance->account_id !== ( $account_id ?: Account::instance()->get_active_account_id() ) ) {
			self::$instance = new self( $account_id );
		}

		return self::$instance;
	}
}
