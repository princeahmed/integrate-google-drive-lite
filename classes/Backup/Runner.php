<?php

namespace IGD\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one backup or restore job in short slices (about 20 seconds each), so it works on any host:
 * every slice saves where it got to, and the next one (started by a loopback request, WP-Cron or the open
 * admin page) carries on from there. Big files are split across slices; nothing needs to fit in memory.
 *
 * Backup:  database → archive parts → upload each part as soon as it is full (then delete it locally,
 *          so the server never needs room for the whole site) → manifest → check every part's checksum
 *          on Drive → apply the retention rules.
 * Restore: manifest → download each part in pieces and check its checksum → import the database into
 *          new tables beside the live ones → replace the old address if the site moved → put the files
 *          back → switch to the new tables in one step. The old tables are kept for an undo.
 */
class Runner {

	const CATS = [ 'database', 'plugins', 'themes', 'uploads', 'others' ];

	/** Files in the WordPress root we take along (never wp-config.php or core files). */
	/** A single file this big gets a warning in the Back up now window. */
	const BIG_FILE = 300 * 1048576;

	const ROOT_SKIP = [ 'wp-config.php', 'wp-config-sample.php', '.user.ini', 'php.ini', 'error_log', '.maintenance', 'index.php', 'license.txt', 'readme.html', 'xmlrpc.php' ];

	/* ------------------------------------------------------------------
	 * Starting jobs
	 * ------------------------------------------------------------------ */

	public static function new_id() {
		return gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false ) );
	}

	protected static function base_job( $kind, $extra ) {
		return array_merge( [
			'id'       => self::new_id(),
			'kind'     => $kind,
			'status'   => 'running',
			'key'      => wp_generate_password( 40, false ),
			'watch'    => wp_generate_password( 40, false ),
			'started'  => time(),
			'updated'  => time(),
			'user'     => get_current_user_id(),
			'login'    => wp_get_current_user()->user_login ?? '',
			'tasks'    => [],
			'task'     => 0,
			'queue'    => [],
			'parts'    => [],
			'log'      => [],
			'errors'   => 0,
			'progress' => [ 'pct' => 0, 'text' => '' ],
			'stats'    => [ 'files' => 0, 'bytes' => 0, 'skipped' => 0, 'uploaded' => 0, 'rows' => 0, 'tables' => 0 ],
		], $extra );
	}

	/**
	 * @param array $opts ['parts' => [...cats], 'trigger' => 'manual'|'schedule:<id>', 'label' => '', 'note' => '']
	 */
	public static function start_backup( $opts ) {
		if ( Store::job() ) {
			throw new \Exception( __( 'Another backup or restore is running. Wait for it to finish or cancel it.', 'integrate-google-drive' ) );
		}

		$settings = Store::settings();
		$account  = $opts['accountId'] ?? $settings['accountId'];
		if ( ! $account ) {
			throw new \Exception( __( 'Choose a Google account for backups first (Settings tab).', 'integrate-google-drive' ) );
		}

		$parts = array_values( array_intersect( self::CATS, (array) ( $opts['parts'] ?? self::CATS ) ) );
		if ( ! $parts ) {
			throw new \Exception( __( 'Choose at least one thing to back up.', 'integrate-google-drive' ) );
		}

		$tasks = [ [ 'prepare' ] ];
		if ( in_array( 'database', $parts, true ) ) {
			$tasks[] = [ 'db_export' ];
			$tasks[] = [ 'archive', 'database' ];
		}
		foreach ( [ 'plugins', 'themes', 'uploads', 'others' ] as $cat ) {
			if ( in_array( $cat, $parts, true ) ) {
				$tasks[] = [ 'scan', $cat ];
				$tasks[] = [ 'archive', $cat ];
			}
		}
		$tasks[] = [ 'drain' ];
		$tasks[] = [ 'manifest' ];
		$tasks[] = [ 'verify' ];
		$tasks[] = [ 'finish' ];

		$type = self::type_of( $parts );

		$job = self::base_job( 'backup', [
			'tasks'     => $tasks,
			'cats'      => $parts,
			'type'      => $type,
			'trigger'   => $opts['trigger'] ?? 'manual',
			'note'      => sanitize_text_field( $opts['note'] ?? '' ),
			'account'   => $account,
			'partSize'  => max( 50, min( 4096, (int) $settings['partSize'] ) ) * 1048576,
			'excludes'  => (array) $settings['excludes'],
			'skipLarger'=> (int) $settings['skipLarger'] * 1048576,
		] );

		$job['label'] = self::label( $type, $job['started'] );

		Store::put_backup( [
			'id'        => $job['id'],
			'label'     => $job['label'],
			'created'   => $job['started'],
			'type'      => $type,
			'cats'      => $parts,
			'trigger'   => $job['trigger'],
			'note'      => $job['note'],
			'status'    => 'running',
			'size'      => 0,
			'accountId' => $account,
			'site'      => home_url(),
			'locked'    => ! empty( $opts['locked'] ),
		] );

		self::say( $job, 'info', sprintf( __( 'Backup started (%s).', 'integrate-google-drive' ), self::type_name( $type ) ) );
		Store::save_job( $job );
		Store::log( 'info', sprintf( __( '%s backup started.', 'integrate-google-drive' ), self::type_name( $type ) ), [ 'backup' => $job['id'] ] );

		return $job;
	}

	/**
	 * @param array $source ['accountId', 'folderId', 'manifestId', 'backupId']
	 * @param array $opts   ['parts' => [...], 'maintenance' => bool]
	 */
	public static function start_restore( $source, $opts ) {
		if ( Store::job() ) {
			throw new \Exception( __( 'Another backup or restore is running. Wait for it to finish or cancel it.', 'integrate-google-drive' ) );
		}

		$job = self::base_job( 'restore', [
			'tasks'       => [ [ 'fetch_manifest' ] ],
			'source'      => $source,
			'account'     => $source['accountId'],
			'want'        => array_values( array_intersect( self::CATS, (array) ( $opts['parts'] ?? self::CATS ) ) ),
			'maintenance' => ! empty( $opts['maintenance'] ),
			'tmp'         => 'igdtmp' . strtolower( wp_generate_password( 4, false, false ) ) . '_',
			'imported'    => [],
			'label'       => $source['label'] ?? '',
		] );

		self::say( $job, 'info', __( 'Restore started.', 'integrate-google-drive' ) );
		Store::save_job( $job );
		Store::log( 'info', sprintf( __( 'Restore of “%s” started.', 'integrate-google-drive' ), $job['label'] ), [ 'backup' => $source['backupId'] ?? '' ] );

		return $job;
	}

	public static function type_of( $parts ) {
		if ( count( $parts ) === count( self::CATS ) ) {
			return 'full';
		}
		if ( [ 'database' ] === $parts ) {
			return 'database';
		}
		if ( ! in_array( 'database', $parts, true ) && 4 === count( $parts ) ) {
			return 'files';
		}

		return 'custom';
	}

	public static function type_name( $type ) {
		$names = [
			'full'     => __( 'Full site', 'integrate-google-drive' ),
			'database' => __( 'Database', 'integrate-google-drive' ),
			'files'    => __( 'Files', 'integrate-google-drive' ),
			'custom'   => __( 'Custom', 'integrate-google-drive' ),
		];

		return $names[ $type ] ?? $type;
	}

	protected static function label( $type, $time ) {
		return wp_date( 'Y-m-d H.i', $time ) . ' · ' . self::type_name( $type );
	}

	/* ------------------------------------------------------------------
	 * The loop
	 * ------------------------------------------------------------------ */

	public static function budget() {
		$max = (int) ini_get( 'max_execution_time' );
		$b   = $max > 0 ? max( 8, min( 25, $max - 10 ) ) : 25;

		return (float) apply_filters( 'igd_backup_slice_seconds', $b );
	}

	/**
	 * Work on the running job for one slice.
	 *
	 * @return array|null the job after the slice
	 */
	/** Whether the last call to work() actually ran a slice (and so should hand on to the next one). */
	public static $worked = false;

	public static function work( $seconds = null ) {
		self::$worked = false;

		$lock = Store::lock();
		if ( ! $lock ) {
			return Store::job(); // another request is on it: it will start the next slice itself
		}

		$job = Store::job();
		if ( ! $job || 'running' !== $job['status'] && 'cancelling' !== $job['status'] || ( 'running' === $job['status'] && ( $job['retryAt'] ?? 0 ) > time() ) ) {
			Store::unlock( $lock );

			return $job;
		}

		self::$worked = true;
		@ignore_user_abort( true );
		$seconds = $seconds ?: self::budget();
		$limit   = (int) $seconds + 60;
		if ( ! function_exists( 'set_time_limit' ) || false === @set_time_limit( $limit ) ) {
			// The host keeps its own limit: count from the start of this request
			$max   = (int) ini_get( 'max_execution_time' );
			$spent = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0;
			$limit = $max > 0 ? max( 15, (int) ( $max - $spent ) ) : 0;
		}
		Drive::$deadline  = $limit > 0 ? microtime( true ) + $limit : null;
		Drive::$timed_out = false;
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$until = microtime( true ) + $seconds;

		try {
			if ( 'cancelling' === $job['status'] ) {
				$job = self::cancel_now( $job );
			} else {
				while ( microtime( true ) < $until && 'running' === $job['status'] ) {
					$job           = self::tick( $job, $until );
					$job['errors'] = 0; // it moved on: earlier trouble has passed
					Store::save_job( $job ); // save after every unit of work (picks up a cancel)
				}
				if ( 'cancelling' === $job['status'] ) {
					$job = self::cancel_now( $job );
				}
			}
		} catch ( \Throwable $e ) {
			$job['errors'] = ( $job['errors'] ?? 0 ) + 1;
			$msg           = $e->getMessage();

			// A slow connection: send and fetch smaller pieces from now on
			if ( Drive::$timed_out ) {
				$job['chunk'] = max( 1048576, (int) ( ( $job['chunk'] ?? 16777216 ) / 4 ) );
			}

			// A file of the backup was deleted in Google Drive: say so at once instead of retrying
			if ( $e instanceof Missing ) {
				$e   = new Fatal( $msg );

				// Flag it in the list so nobody tries it again
				$listed = 'restore' === $job['kind'] && ! empty( $job['source']['backupId'] )
					&& in_array( $job['source']['backupId'], array_column( Store::index(), 'id' ), true );
				if ( $listed ) {
					Store::put_backup( [
						'id'       => $job['source']['backupId'],
						'verified' => false,
						'problem'  => __( 'Some files of this backup are no longer in Google Drive.', 'integrate-google-drive' ),
					] );
				}
				$msg = 'restore' === $job['kind']
					? __( 'Part of this backup is no longer in Google Drive (it was deleted or moved to the bin), so the restore stopped. The database was not changed.', 'integrate-google-drive' )
					: __( 'The backup folder was removed from Google Drive while the backup was running. Start the backup again.', 'integrate-google-drive' );
			}

			// Network trouble and rate limits pass: try again in the next slice, a few times
			if ( $job['errors'] < 10 && ! ( $e instanceof Fatal ) ) {
				self::say( $job, 'warning', sprintf( __( 'Retrying after a problem: %s', 'integrate-google-drive' ), $msg ) );
				$job['retryAt'] = time() + min( 300, 15 * $job['errors'] );
			} else {
				$job = self::fail( $job, $msg );
			}
		}

		Store::save_job( $job );
		Store::unlock( $lock );

		if ( in_array( $job['status'], [ 'done', 'failed', 'cancelled' ], true ) ) {
			$job = self::close( $job );
		}

		return $job;
	}

	protected static function tick( $job, $until ) {
		// Finished parts go up before more are made, so the server keeps at most one part at a time
		if ( 'backup' === $job['kind'] && ! empty( $job['queue'] ) ) {
			return self::upload( $job, $until );
		}

		$task = $job['tasks'][ $job['task'] ] ?? null;
		if ( ! $task ) {
			$job['status'] = 'done';

			return $job;
		}

		$method = 'task_' . $task[0];
		$job    = self::$method( $job, $until, $task[1] ?? null );
		$job    = self::progress( $job );

		return $job;
	}

	protected static function next( $job ) {
		$job['task'] ++;
		$job['state'] = null;

		// Replace the finished task's line so the text matches the new step
		$job['progress']['text'] = self::task_label( $job, $job['tasks'][ $job['task'] ] ?? [ 'finish' ] );

		return $job;
	}

	/** Short line shown when a task begins, until the task writes its own. */
	protected static function task_label( $job, $task ) {
		$arg = $task[1] ?? '';

		switch ( $task[0] ) {
			case 'db_export':
				return __( 'Exporting the database…', 'integrate-google-drive' );
			case 'scan':
				return sprintf( __( 'Listing %s…', 'integrate-google-drive' ), self::cat_name( $arg ) );
			case 'archive':
				return sprintf( __( 'Packing %s…', 'integrate-google-drive' ), self::cat_name( $arg ) );
			case 'drain':
				return __( 'Uploading the last parts…', 'integrate-google-drive' );
			case 'manifest':
				return __( 'Writing the backup index…', 'integrate-google-drive' );
			case 'verify':
				return __( 'Checking every part in Google Drive…', 'integrate-google-drive' );
			case 'part':
				return sprintf( __( 'Downloading %s', 'integrate-google-drive' ), $job['parts'][ $arg ]['name'] ?? '' );
			case 'db_import':
				return __( 'Importing the database…', 'integrate-google-drive' );
			case 'replace':
				return __( 'Updating addresses…', 'integrate-google-drive' );
			case 'fixups':
				return __( 'Finishing the database…', 'integrate-google-drive' );
			case 'swap':
				return __( 'Switching over…', 'integrate-google-drive' );
			default:
				return __( 'Finishing…', 'integrate-google-drive' );
		}
	}

	public static function say( &$job, $level, $text ) {
		$job['log'][] = [ 't' => time(), 'level' => $level, 'msg' => $text ];
		$job['log']   = array_slice( $job['log'], - 80 );
	}

	protected static function fail( $job, $message ) {
		$job['status'] = 'failed';
		$job['error']  = $message;
		self::say( $job, 'error', $message );

		return $job;
	}

	/** Cancel from the UI: stop at the next safe point. */
	public static function cancel() {
		$job = Store::job();
		if ( ! $job ) {
			return null;
		}
		if ( 'restore' === $job['kind'] && ! empty( $job['swapped'] ) ) {
			throw new \Exception( __( 'The restore is finishing and can no longer be cancelled.', 'integrate-google-drive' ) );
		}
		$job['status'] = 'cancelling';
		Store::save_job( $job );

		return $job;
	}

	protected static function cancel_now( $job ) {
		if ( 'backup' === $job['kind'] ) {
			if ( ! empty( $job['folderId'] ) ) {
				try {
					Drive::make( $job['account'] )->trash( $job['folderId'] );
				} catch ( \Exception $e ) {
				}
			}
			Store::remove_backup( $job['id'] );
		} else {
			Database::drop_tables( $job['tmp'] );
		}
		$job['status'] = 'cancelled';
		self::say( $job, 'info', __( 'Cancelled.', 'integrate-google-drive' ) );

		return $job;
	}

	/** After the job ends: tidy up, record it, tell the owner. */
	protected static function close( $job ) {
		Store::rrmdir( Store::job_dir( $job['id'] ) );

		if ( 'restore' === $job['kind'] ) {
			self::maintenance( false );
		}
		if ( 'restore' === $job['kind'] && empty( $job['swapped'] ) && ! empty( $job['tmp'] ) ) {
			Database::drop_tables( $job['tmp'] );
		}
		if ( 'backup' === $job['kind'] && 'failed' === $job['status'] ) {
			// A half-made backup can't be restored: don't leave it taking space in Drive
			if ( ! empty( $job['folderId'] ) ) {
				try {
					Drive::make( $job['account'] )->trash( $job['folderId'] );
				} catch ( \Exception $e ) {
				}
			}
			Store::put_backup( [ 'id' => $job['id'], 'status' => 'failed', 'error' => $job['error'] ?? '', 'finished' => time(), 'folderId' => '' ] );
		}

		do_action( 'igd_backup_job_closed', $job );

		Store::save_job( null );

		return $job;
	}

	protected static function progress( $job ) {
		$total = max( 1, count( $job['tasks'] ) );
		$pct   = (int) floor( $job['task'] / $total * 100 );
		$task  = $job['tasks'][ $job['task'] ] ?? [ 'finish' ];

		// Within long tasks, move by their own measure
		if ( 'archive' === $task[0] && ! empty( $job['state']['listSize'] ) ) {
			$pct += (int) ( ( $job['state']['pos'] / $job['state']['listSize'] ) * ( 100 / $total ) );
		}
		if ( 'part' === $task[0] && ! empty( $job['parts'][ $task[1] ]['size'] ) ) {
			$p    = $job['parts'][ $task[1] ];
			$dl   = empty( $p['raw'] ) ? 0.5 : 0.98; // a stored-as-is file has nothing to unpack
			$f    = 'download' === ( $job['state']['phase'] ?? '' ) ? $dl * ( ( $job['state']['got'] ?? 0 ) / max( 1, $p['size'] ) ) : ( 'extract' === ( $job['state']['phase'] ?? '' ) ? ( empty( $p['raw'] ) ? 0.5 + 0.5 * ( ( $job['state']['tar']['pos'] ?? 0 ) / max( 1, $p['size'] ) ) : 0.99 ) : 0 );
			$pct += (int) ( $f * ( 100 / $total ) );
		}

		// Restores spend nearly all their time on parts: move by bytes so a big download doesn't look stuck
		if ( 'restore' === $job['kind'] && ! empty( $job['parts'] ) ) {
			$sizes = [];
			foreach ( $job['tasks'] as $i => $t ) {
				if ( 'part' === $t[0] ) {
					$sizes[ $i ] = (float) ( $job['parts'][ $t[1] ]['size'] ?? 0 );
				}
			}
			$all = max( 1, array_sum( $sizes ) );
			$done = 0;
			foreach ( $sizes as $i => $size ) {
				if ( $i < $job['task'] ) {
					$done += $size;
				} elseif ( $i === $job['task'] ) {
					$done += $size * ( $f ?? 0 );
				}
			}
			$last = $sizes ? max( array_keys( $sizes ) ) : 0;
			$pct  = $job['task'] > $last ? 96 : 3 + (int) ( 92 * $done / $all );
		}

		$job['progress']['pct'] = min( 99, max( $job['progress']['pct'] ?? 0, $pct ) );
		$job['progress']['step'] = $task[0];
		$job['progress']['cat']  = $task[1] ?? '';

		return $job;
	}

	/* ------------------------------------------------------------------
	 * Backup tasks
	 * ------------------------------------------------------------------ */

	protected static function drive( $job ) {
		return Drive::make( $job['account'] );
	}

	protected static function task_prepare( $job, $until ) {
		$drive    = self::drive( $job );
		$settings = Store::settings();

		// Root: a folder the user picked, or "WordPress Backups" in My Drive
		$root = ! empty( $settings['folder']['id'] ) && ( $settings['folder']['accountId'] ?? '' ) === $job['account']
			? $settings['folder']['id']
			: $drive->ensure_folder( 'WordPress Backups', 'root', [ 'igdBackupRoot' => '1' ] )['id'];

		$host = wp_parse_url( home_url(), PHP_URL_HOST ) . untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$site = $drive->ensure_folder( str_replace( '/', '_', $host ), $root, [ 'igdBackupSite' => '1' ] );

		$folder = $drive->create_folder( $job['label'], $site['id'], [ 'igdBackup' => '1', 'igdBackupId' => $job['id'] ] );

		$job['rootId']   = $root;
		$job['siteId']   = $site['id'];
		$job['folderId'] = $folder['id'];

		Store::put_backup( [ 'id' => $job['id'], 'folderId' => $folder['id'] ] );

		// Room to work: one part plus the database files at most
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Store::work_root() ) : false;
		if ( false !== $free && $free < 100 * 1048576 ) {
			throw new Fatal( sprintf( __( 'The server has only %s of free disk space. Backups need at least 100 MB to work in.', 'integrate-google-drive' ), size_format( $free ) ) );
		}
		if ( false !== $free && $free < $job['partSize'] * 1.5 ) {
			$job['partSize'] = max( 50 * 1048576, (int) ( $free / 3 ) );
			self::say( $job, 'warning', sprintf( __( 'Low disk space: using smaller parts of %s.', 'integrate-google-drive' ), size_format( $job['partSize'] ) ) );
		}

		self::say( $job, 'info', __( 'Backup folder ready in Google Drive.', 'integrate-google-drive' ) );

		return self::next( $job );
	}

	protected static function task_db_export( $job, $until ) {
		$dir = Store::job_dir( $job['id'] ) . '/db';
		if ( empty( $job['state'] ) ) {
			wp_mkdir_p( $dir );
			$job['state'] = Database::export_start( $dir );
			$job['stats']['tables'] = count( $job['state']['tables'] );
			self::say( $job, 'info', sprintf( _n( 'Exporting %d table…', 'Exporting %d tables…', count( $job['state']['tables'] ), 'integrate-google-drive' ), count( $job['state']['tables'] ) ) );
		}

		$job['state'] = Database::export_step( $job['state'], $until );
		$job['stats']['rows'] = $job['state']['rows'];
		$t = $job['state']['tables'][ $job['state']['t'] ]['name'] ?? '';
		$job['progress']['text'] = $t ? sprintf( __( 'Database: %s', 'integrate-google-drive' ), $t ) : '';

		if ( ! empty( $job['state']['done'] ) ) {
			// The list the archiver reads: the compressed SQL files
			$list = Store::job_dir( $job['id'] ) . '/list-database.txt';
			$out  = '';
			foreach ( $job['state']['files'] as $f ) {
				$out .= 'database/' . $f . "\t" . $dir . '/' . $f . "\n";
			}
			file_put_contents( $list, $out );
			self::say( $job, 'info', sprintf( __( 'Database exported: %1$d tables, %2$s rows.', 'integrate-google-drive' ), $job['stats']['tables'], number_format_i18n( $job['stats']['rows'] ) ) );

			return self::next( $job );
		}

		return $job;
	}

	/** Roots of each file group on this site. */
	public static function roots() {
		$uploads = wp_upload_dir( null, false );

		return [
			'plugins' => wp_normalize_path( WP_PLUGIN_DIR ),
			'themes'  => wp_normalize_path( get_theme_root() ),
			'uploads' => wp_normalize_path( $uploads['basedir'] ),
			'others'  => wp_normalize_path( WP_CONTENT_DIR ),
			'root'    => wp_normalize_path( untrailingslashit( ABSPATH ) ),
		];
	}

	protected static function task_scan( $job, $until, $cat ) {
		$roots = self::roots();
		$list  = Store::job_dir( $job['id'] ) . '/list-' . $cat . '.txt';

		if ( empty( $job['state'] ) ) {
			@unlink( $list );
			$job['state'] = [ 'stack' => [ $roots[ $cat ] ], 'count' => 0, 'bytes' => 0, 'skipped' => 0 ];
			if ( 'others' === $cat ) {
				$job['state']['root'] = true; // WordPress root files too
			}
			$job['progress']['text'] = sprintf( __( 'Listing %s…', 'integrate-google-drive' ), self::cat_name( $cat ) );
		}

		$s     = $job['state'];
		$skip  = self::skip_dirs( $cat, $roots );
		$abs   = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$lines = '';

		if ( ! empty( $s['root'] ) ) {
			foreach ( (array) @scandir( $roots['root'] ) as $name ) {
				$p = $roots['root'] . '/' . $name;
				if ( '.' === $name || '..' === $name || ! is_file( $p ) || is_link( $p ) || in_array( strtolower( $name ), self::ROOT_SKIP, true ) || 0 === strpos( $name, 'wp-' ) ) {
					continue;
				}
				if ( self::excluded( $name, $name, $job['excludes'] ) ) {
					continue;
				}
				$size = (int) @filesize( $p );
				if ( $job['skipLarger'] > 0 && $size > $job['skipLarger'] ) {
					$s['skipped'] ++;
					self::say( $job, 'warning', sprintf( __( 'Left out a large file (%1$s): %2$s', 'integrate-google-drive' ), size_format( $size ), $name ) );
					continue;
				}
				if ( ! is_readable( $p ) ) {
					$s['skipped'] ++;
					self::say( $job, 'warning', sprintf( __( 'Skipped a file that could not be read: %s', 'integrate-google-drive' ), $name ) );
					continue;
				}
				$lines .= 'root/' . $name . "\t" . $p . "\n";
				$s['count'] ++;
				$s['bytes'] += $size;
			}
			$s['root'] = false;
		}

		while ( $s['stack'] && microtime( true ) < $until ) {
			$dir     = array_pop( $s['stack'] );
			$entries = @scandir( $dir );
			if ( false === $entries ) {
				self::say( $job, 'warning', sprintf( __( 'Skipped a folder that could not be read: %s', 'integrate-google-drive' ), str_replace( $abs, '', $dir ) ) );
				continue;
			}

			foreach ( $entries as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$path = $dir . '/' . $name;
				$rel  = self::rel( $path, $abs );

				if ( is_link( $path ) ) {
					continue; // never follow links: they can loop or point outside the site
				}

				if ( is_dir( $path ) ) {
					if ( in_array( $path, $skip, true ) || self::excluded( $rel, $name, $job['excludes'] ) ) {
						continue;
					}
					$s['stack'][] = $path;
					continue;
				}

				if ( self::excluded( $rel, $name, $job['excludes'] ) ) {
					continue;
				}

				$size = (int) @filesize( $path );

				if ( $job['skipLarger'] > 0 && $size > $job['skipLarger'] ) {
					$s['skipped'] ++;
					self::say( $job, 'warning', sprintf( __( 'Left out a large file (%1$s): %2$s', 'integrate-google-drive' ), size_format( $size ), $rel ) );
					continue;
				}
				if ( ! is_readable( $path ) ) {
					$s['skipped'] ++;
					self::say( $job, 'warning', sprintf( __( 'Skipped a file that could not be read: %s', 'integrate-google-drive' ), $rel ) );
					continue;
				}

				$name_in = $cat . '/' . ltrim( substr( $path, strlen( $roots[ $cat ] ) ), '/' );
				$lines  .= $name_in . "\t" . $path . "\n";
				$s['count'] ++;
				$s['bytes'] += $size;

				if ( strlen( $lines ) > 262144 ) {
					file_put_contents( $list, $lines, FILE_APPEND );
					$lines = '';
				}
			}
		}

		if ( '' !== $lines ) {
			file_put_contents( $list, $lines, FILE_APPEND );
		}
		if ( ! file_exists( $list ) ) {
			touch( $list );
		}

		$job['state'] = $s;
		$job['progress']['text'] = sprintf( __( 'Listing %1$s: %2$s files', 'integrate-google-drive' ), self::cat_name( $cat ), number_format_i18n( $s['count'] ) );

		if ( ! $s['stack'] ) {
			$job['stats']['skipped'] += $s['skipped'];
			self::say( $job, 'info', sprintf( __( '%1$s: %2$s files, %3$s.', 'integrate-google-drive' ), self::cat_name( $cat ), number_format_i18n( $s['count'] ), size_format( $s['bytes'] ) ) );

			return self::next( $job );
		}

		return $job;
	}

	/**
	 * How much a file group would put in a backup right now: files, bytes, and for plugins and themes how many there are.
	 * Follows the same rules as the backup itself (exclusions, large-file limit, no links). Stops at $until and says so.
	 *
	 * @return array ['files' => int, 'bytes' => int, 'items' => int|null, 'partial' => bool]
	 */
	public static function measure( $cat, $settings, $until ) {
		$roots    = self::roots();
		$skip     = self::skip_dirs( $cat, $roots );
		$abs      = wp_normalize_path( untrailingslashit( ABSPATH ) );
		$excludes = (array) ( $settings['excludes'] ?? [] );
		$limit    = max( 0, (int) ( $settings['skipLarger'] ?? 0 ) ) * MB_IN_BYTES;
		$out      = [ 'files' => 0, 'bytes' => 0, 'items' => null, 'partial' => false, 'big' => [] ];

		// The same numbers as the Plugins and Themes screens
		if ( 'plugins' === $cat ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$out['items'] = count( get_plugins() );
		} elseif ( 'themes' === $cat ) {
			$out['items'] = count( wp_get_themes() );
		}

		if ( 'others' === $cat ) {
			foreach ( (array) @scandir( $roots['root'] ) as $name ) {
				$p = $roots['root'] . '/' . $name;
				if ( '.' === $name || '..' === $name || ! is_file( $p ) || is_link( $p ) || in_array( strtolower( $name ), self::ROOT_SKIP, true ) || 0 === strpos( $name, 'wp-' ) || self::excluded( $name, $name, $excludes ) ) {
					continue;
				}
				$size = (int) @filesize( $p );
				if ( ( $limit > 0 && $size > $limit ) || ! is_readable( $p ) ) {
					continue;
				}
				$out['files'] ++;
				$out['bytes'] += $size;
				if ( $size >= self::BIG_FILE ) {
					$out['big'][] = [ 'path' => $name, 'bytes' => $size ];
				}
			}
		}

		$stack = [ $roots[ $cat ] ];
		while ( $stack ) {
			if ( microtime( true ) >= $until ) {
				$out['partial'] = true;
				break;
			}

			$dir = array_pop( $stack );
			foreach ( (array) @scandir( $dir ) as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$path = $dir . '/' . $name;
				if ( is_link( $path ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					if ( ! in_array( $path, $skip, true ) && ! self::excluded( self::rel( $path, $abs ), $name, $excludes ) ) {
						$stack[] = $path;
					}
					continue;
				}
				if ( self::excluded( self::rel( $path, $abs ), $name, $excludes ) ) {
					continue;
				}
				$size = (int) @filesize( $path );
				if ( ( $limit > 0 && $size > $limit ) || ! is_readable( $path ) ) {
					continue;
				}
				$out['files'] ++;
				$out['bytes'] += $size;
				if ( $size >= self::BIG_FILE ) {
					// The path is what an exclusion needs: relative to the WordPress root
					$out['big'][] = [ 'path' => self::rel( $path, $abs ), 'bytes' => $size ];
				}
			}
		}

		usort( $out['big'], function ( $a, $b ) {
			return $b['bytes'] <=> $a['bytes'];
		} );
		$out['big'] = array_slice( $out['big'], 0, 50 );

		return $out;
	}

	/** A path as the exclusion patterns see it: relative to the WordPress root (wp-content/… for content). */
	protected static function rel( $path, $abs ) {
		if ( 0 === strpos( $path, $abs . '/' ) ) {
			return substr( $path, strlen( $abs ) + 1 );
		}
		$content = wp_normalize_path( WP_CONTENT_DIR );
		if ( 0 === strpos( $path, $content . '/' ) ) {
			return 'wp-content/' . substr( $path, strlen( $content ) + 1 );
		}

		return ltrim( $path, '/' );
	}

	/** Folders a group never descends into (other groups' roots, our work folder). */
	protected static function skip_dirs( $cat, $roots ) {
		$skip = [ wp_normalize_path( Store::work_root() ) ];
		if ( 'others' === $cat ) {
			$skip[] = $roots['plugins'];
			$skip[] = $roots['themes'];
			$skip[] = $roots['uploads'];
		}
		if ( 'uploads' === $cat || 'others' === $cat ) {
			// Plugins and themes stored inside uploads or content belong to their own group
			$skip[] = $roots['plugins'];
			$skip[] = $roots['themes'];
		}

		return array_unique( $skip );
	}

	public static function excluded( $rel, $name, $patterns ) {
		foreach ( (array) $patterns as $p ) {
			$p = trim( str_replace( '\\', '/', $p ), '/ ' );
			if ( '' === $p ) {
				continue;
			}
			if ( false !== strpos( $p, '/' ) ) {
				if ( $rel === $p || 0 === strpos( $rel, $p . '/' ) || fnmatch( $p, $rel ) ) {
					return true;
				}
			} elseif ( fnmatch( $p, $name ) ) {
				return true;
			}
		}

		return false;
	}

	public static function cat_name( $cat ) {
		$names = [
			'database' => __( 'Database', 'integrate-google-drive' ),
			'plugins'  => __( 'Plugins', 'integrate-google-drive' ),
			'themes'   => __( 'Themes', 'integrate-google-drive' ),
			'uploads'  => __( 'Media uploads', 'integrate-google-drive' ),
			'others'   => __( 'Other files', 'integrate-google-drive' ),
		];

		return $names[ $cat ] ?? $cat;
	}

	protected static function part_path( $job, $cat, $n ) {
		return Store::job_dir( $job['id'] ) . '/' . sprintf( '%s-%03d.tar', $cat, $n );
	}

	protected static function task_archive( $job, $until, $cat ) {
		$list = Store::job_dir( $job['id'] ) . '/list-' . $cat . '.txt';

		if ( empty( $job['state'] ) ) {
			$job['state'] = [ 'pos' => 0, 'entry' => null, 'line' => null, 'n' => 1, 'inPart' => 0, 'listSize' => (int) @filesize( $list ) ];
		}
		$s = $job['state'];

		$fh = fopen( $list, 'rb' );
		fseek( $fh, $s['pos'] );

		while ( microtime( true ) < $until ) {
			if ( null === $s['line'] ) {
				$line = fgets( $fh );
				if ( false === $line ) {
					break;
				}
				$s['line'] = rtrim( $line, "\n" );
				$s['next'] = $s['pos'] + strlen( $line );
			}

			[ $name, $path ] = array_pad( explode( "\t", $s['line'] ), 2, '' );
			$part = self::part_path( $job, $cat, $s['n'] );

			if ( null === $s['entry'] && ! file_exists( $path ) ) {
				// Deleted since it was listed
				$s['line'] = null;
				$s['pos']  = $s['next'];
				continue;
			}

			// A file bigger than a part goes up as it is, without a copy on disk
			if ( null === $s['entry'] ) {
				clearstatcache( true, $path );
				$fsize = (int) @filesize( $path );
				if ( $fsize > max( $job['partSize'], 104857600 ) ) {
					if ( $s['inPart'] > 0 ) {
						$job = self::close_part( $job, $cat, $s );
						$s['n'] ++;
						$s['inPart'] = 0;
					}
					$job['queue'][] = [
						'name'  => sprintf( '%s-%03d-%s', $cat, $s['n'], substr( sanitize_file_name( basename( $path ) ), 0, 80 ) ),
						'cat'   => $cat,
						'path'  => $path,
						'size'  => $fsize,
						'md5'   => '',
						'files' => 1,
						'raw'   => $name,
					];
					$s['n'] ++;
					$job['stats']['files'] ++;
					$job['stats']['bytes'] += $fsize;
					$s['line'] = null;
					$s['pos']  = $s['next'];
					break; // upload it before going on
				}
			}

			$left_secs = $until - microtime( true );
			$max       = (int) max( 1048576, min( 268435456, $left_secs * 30 * 1048576 ) );
			$s['entry'] = Tar::write_file( $part, $path, $name, $s['entry'] ?: [], $max );

			if ( empty( $s['entry']['complete'] ) ) {
				break; // a big file, carried on next slice
			}

			$job['stats']['files'] ++;
			$job['stats']['bytes'] += $s['entry']['size'];
			$s['inPart'] ++;
			$s['entry'] = null;
			$s['line']  = null;
			$s['pos']   = $s['next'];

			clearstatcache( true, $part );
			if ( filesize( $part ) >= $job['partSize'] ) {
				$job = self::close_part( $job, $cat, $s );
				$s['n'] ++;
				$s['inPart'] = 0;
				break; // upload it before making more
			}
		}

		fclose( $fh );

		$job['progress']['text'] = sprintf( __( 'Packing %1$s: %2$s files', 'integrate-google-drive' ), self::cat_name( $cat ), number_format_i18n( $job['stats']['files'] ) );

		if ( null === $s['entry'] && null === $s['line'] && $s['pos'] >= $s['listSize'] ) {
			if ( $s['inPart'] > 0 ) {
				$job = self::close_part( $job, $cat, $s );
			}
			$job['state'] = $s;

			return self::next( $job );
		}

		$job['state'] = $s;

		return $job;
	}

	protected static function close_part( $job, $cat, $s ) {
		$part = self::part_path( $job, $cat, $s['n'] );
		if ( ! file_exists( $part ) ) {
			touch( $part );
		}
		Tar::finish( $part );
		clearstatcache( true, $part );

		$job['queue'][] = [
			'name'  => basename( $part ),
			'cat'   => $cat,
			'path'  => $part,
			'size'  => filesize( $part ),
			'md5'   => md5_file( $part ),
			'files' => $s['inPart'],
		];

		return $job;
	}

	protected static function upload( $job, $until ) {
		$drive = self::drive( $job );
		$item  = &$job['queue'][0];

		if ( empty( $item['session'] ) ) {
			$item['session'] = $drive->start_upload( $job['label'] . ' · ' . $item['name'], $job['folderId'], $item['size'], 'application/x-tar', [ 'igdBackupId' => $job['id'], 'igdPart' => $item['name'] ] );
			$item['offset']  = 0;
		}

		$job['progress']['text'] = sprintf( __( 'Uploading %1$s: %2$s of %3$s', 'integrate-google-drive' ), $item['name'], size_format( $item['offset'] ?? 0, 1 ), size_format( $item['size'], 1 ) );

		try {
			// After a failed request the server may have more (or less) than we think: ask it
			if ( ! empty( $item['resync'] ) ) {
				$r = $drive->upload_status( $item['session'], $item['size'] );
			} else {
				$item['resync'] = true;
				Store::save_job( $job );
				$chunk = (int) ( $job['chunk'] ?? ( Drive::streams() ? 2 * Drive::CHUNK : Drive::CHUNK ) );
				$t0    = microtime( true );
				$r     = $drive->upload_chunk( $item['session'], $item['path'], $item['offset'], $item['size'], $chunk );
				$job['chunk'] = self::tune( $chunk, microtime( true ) - $t0, $r['offset'] - $item['offset'] );
			}
			$item['resync'] = false;
			$job['stats']['uploaded'] += max( 0, $r['offset'] - $item['offset'] );
			$item['offset'] = $r['offset'];

			if ( $r['file'] ) {
				$file = $r['file'];
				if ( ! empty( $item['raw'] ) ) {
					// Sent straight from the site: the size must match, and Drive's checksum is the reference from now on
					if ( (int) ( $file['size'] ?? $item['size'] ) !== (int) $item['size'] ) {
						$drive->trash( $file['id'] );
						throw new Fatal( sprintf( __( '%s changed while it was being uploaded. Try again when it is not being written to.', 'integrate-google-drive' ), $item['raw'] ) );
					}
					$item['md5'] = $file['md5Checksum'] ?? '';
				} elseif ( ! empty( $file['md5Checksum'] ) && $file['md5Checksum'] !== $item['md5'] ) {
					$drive->trash( $file['id'] );
					$item['session'] = null;
					$item['tries']   = ( $item['tries'] ?? 0 ) + 1;
					if ( $item['tries'] > 2 ) {
						throw new Fatal( sprintf( __( '%s arrived damaged in Google Drive twice. Check the connection and try again.', 'integrate-google-drive' ), $item['name'] ) );
					}
					self::say( $job, 'warning', sprintf( __( '%s arrived damaged; uploading it again.', 'integrate-google-drive' ), $item['name'] ) );
					unset( $item );

					return $job;
				}

				$job['parts'][] = [
					'name'   => $item['name'],
					'cat'    => $item['cat'],
					'size'   => $item['size'],
					'md5'    => $item['md5'],
					'files'  => $item['files'],
					'fileId' => $file['id'],
					'raw'    => $item['raw'] ?? '',
				];
				if ( empty( $item['raw'] ) ) {
					@unlink( $item['path'] );
				}
				self::say( $job, 'info', sprintf( __( 'Uploaded %1$s (%2$s).', 'integrate-google-drive' ), $item['name'], size_format( $item['size'] ) ) );
				unset( $item );
				array_shift( $job['queue'] );

				return $job;
			}
		} catch ( UploadExpired $e ) {
			$item['session'] = null; // start that part again
			$item['resync']  = false;
		}

		unset( $item );

		return $job;
	}

	/**
	 * Size the next request so each takes about 8 seconds: slow connections stay well inside PHP and proxy
	 * time limits, fast ones aren't held back.
	 */
	protected static function tune( $size, $secs, $moved ) {
		if ( $moved < $size * 0.9 ) {
			return $size; // the last piece of a file says nothing about speed
		}
		$step = 262144;
		// Streamed pieces use no memory and reuse the connection, so they can be longer and larger: fewer requests,
		// less waiting between them. Pieces held in memory stay at 8 seconds and 64 MB.
		$fast = Drive::streams();
		$aim  = $fast ? 15 : 8;
		$top  = ( $fast ? 256 : 64 ) * 1048576;
		$next = $secs > 0.05 ? $size * ( $aim / $secs ) : $size * 2;
		$next = max( $size / 2, min( $size * 2, $next ) );

		return (int) max( 4 * $step, min( $top, floor( $next / $step ) * $step ) );
	}

	/** Wait for the last uploads. */
	protected static function task_drain( $job, $until ) {
		return empty( $job['queue'] ) ? self::next( $job ) : $job;
	}

	public static function manifest( $job ) {
		global $wp_version, $wpdb;

		return [
			'format'    => 1,
			'plugin'    => defined( 'IGD_VERSION' ) ? IGD_VERSION : '',
			'id'        => $job['id'],
			'label'     => $job['label'],
			'created'   => $job['started'],
			'finished'  => time(),
			'type'      => $job['type'],
			'cats'      => $job['cats'],
			'trigger'   => $job['trigger'],
			'note'      => $job['note'],
			'site'      => [
				'home'      => home_url(),
				'siteurl'   => site_url(),
				'path'      => wp_normalize_path( untrailingslashit( ABSPATH ) ),
				'content'   => wp_normalize_path( WP_CONTENT_DIR ),
				'name'      => get_bloginfo( 'name' ),
				'prefix'    => $wpdb->base_prefix,
				'multisite' => is_multisite(),
				'wp'        => $wp_version,
				'php'       => PHP_VERSION,
				'mysql'     => $wpdb->db_version(),
				'charset'   => $wpdb->charset,
			],
			'stats'     => $job['stats'],
			'parts'     => $job['parts'],
			'size'      => array_sum( array_column( $job['parts'], 'size' ) ),
		];
	}

	protected static function task_manifest( $job, $until ) {
		$manifest = self::manifest( $job );
		$file     = self::drive( $job )->put_small( 'manifest.json', $job['folderId'], wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), 'application/json', [
			'igdBackupManifest' => '1',
			'igdBackupId'       => $job['id'],
			'igdSite'           => substr( home_url(), 0, 100 ),
		] );

		$job['manifestId'] = $file['id'];
		$job['size']       = $manifest['size'];

		return self::next( $job );
	}

	/** Read every part back from Drive and compare size and checksum. */
	protected static function task_verify( $job, $until ) {
		$result = self::check_parts( $job['account'], $job['parts'] );
		if ( true !== $result ) {
			throw new Fatal( $result );
		}
		$job['verified'] = true;
		self::say( $job, 'success', sprintf( _n( 'Checked %d part in Google Drive: checksum matches.', 'Checked %d parts in Google Drive: all checksums match.', count( $job['parts'] ), 'integrate-google-drive' ), count( $job['parts'] ) ) );

		return self::next( $job );
	}

	/** @return true|string */
	public static function check_parts( $account, $parts ) {
		$drive = Drive::make( $account );
		foreach ( $parts as $p ) {
			try {
				$f = $drive->get( $p['fileId'] );
			} catch ( \Exception $e ) {
				return sprintf( __( '%s is missing from Google Drive.', 'integrate-google-drive' ), $p['name'] );
			}
			if ( ! empty( $f['trashed'] ) ) {
				return sprintf( __( '%s is in the Google Drive bin.', 'integrate-google-drive' ), $p['name'] );
			}
			if ( (int) ( $f['size'] ?? - 1 ) !== (int) $p['size'] || ( ! empty( $f['md5Checksum'] ) && $f['md5Checksum'] !== $p['md5'] ) ) {
				return sprintf( __( '%s in Google Drive does not match what was uploaded.', 'integrate-google-drive' ), $p['name'] );
			}
		}

		return true;
	}

	protected static function task_finish( $job, $until ) {
		if ( 'backup' === $job['kind'] ) {
			Store::put_backup( [
				'id'         => $job['id'],
				'status'     => 'complete',
				'finished'   => time(),
				'size'       => $job['size'] ?? 0,
				'verified'   => ! empty( $job['verified'] ),
				'checkedAt'  => time(),
				'manifestId' => $job['manifestId'] ?? '',
				'folderId'   => $job['folderId'],
				'parts'      => count( $job['parts'] ),
				'files'      => $job['stats']['files'],
				'tables'     => $job['stats']['tables'],
				'skipped'    => $job['stats']['skipped'],
			] );
			self::say( $job, 'success', sprintf( __( 'Backup complete: %s in Google Drive.', 'integrate-google-drive' ), size_format( $job['size'] ?? 0 ) ) );
		}

		$job['status']          = 'done';
		$job['progress']['pct'] = 100;
		$job['finished']        = time();

		return $job;
	}

	/* ------------------------------------------------------------------
	 * Restore tasks
	 * ------------------------------------------------------------------ */

	protected static function task_fetch_manifest( $job, $until ) {
		global $wpdb;

		$drive    = self::drive( $job );
		$manifest = json_decode( $drive->get_content( $job['source']['manifestId'] ), true );

		if ( empty( $manifest['parts'] ) || empty( $manifest['site'] ) ) {
			throw new Fatal( __( 'The backup’s manifest could not be read. The backup may be incomplete.', 'integrate-google-drive' ) );
		}

		$moving = untrailingslashit( $manifest['site']['home'] ) !== untrailingslashit( home_url() );

		if ( $moving && ! Manager::pro() ) {
			throw new Fatal( sprintf( __( 'This backup is of %s. Restoring another site’s backup (moving a site) is a PRO feature. The database was not changed.', 'integrate-google-drive' ), $manifest['site']['home'] ) );
		}

		if ( is_multisite() && ( $moving || empty( $manifest['site']['multisite'] ) ) ) {
			throw new Fatal( __( 'On a multisite network, backups can only be restored to the same network address.', 'integrate-google-drive' ) );
		}
		if ( ! is_multisite() && ! empty( $manifest['site']['multisite'] ) ) {
			throw new Fatal( __( 'This backup is of a multisite network and cannot be restored on a single site.', 'integrate-google-drive' ) );
		}

		$want  = $job['want'];
		$parts = array_values( array_filter( $manifest['parts'], function ( $p ) use ( $want ) {
			return in_array( $p['cat'], $want, true );
		} ) );

		if ( ! $parts ) {
			throw new Fatal( __( 'This backup has nothing of what you chose to restore.', 'integrate-google-drive' ) );
		}

		// Database parts first (imported beside the live tables), then files, then the switch
		usort( $parts, function ( $a, $b ) {
			return ( 'database' === $b['cat'] ) <=> ( 'database' === $a['cat'] );
		} );

		$job['manifest'] = $manifest;
		$job['moving']   = $moving;
		$job['parts']    = $parts;
		$job['hasDb']    = (bool) array_filter( $parts, function ( $p ) {
			return 'database' === $p['cat'];
		} );

		$tasks = [ [ 'fetch_manifest' ] ];
		foreach ( $parts as $i => $p ) {
			if ( 'database' !== $p['cat'] && $job['hasDb'] && ! in_array( [ 'db_import' ], $tasks, true ) ) {
				$tasks[] = [ 'db_import' ];
				$tasks[] = [ 'replace' ];
				$tasks[] = [ 'fixups' ];
			}
			$tasks[] = [ 'part', $i ];
		}
		if ( $job['hasDb'] && ! in_array( [ 'db_import' ], $tasks, true ) ) {
			$tasks[] = [ 'db_import' ];
			$tasks[] = [ 'replace' ];
			$tasks[] = [ 'fixups' ];
		}
		if ( $job['hasDb'] ) {
			$tasks[] = [ 'swap' ];
		}
		$tasks[] = [ 'restore_done' ];
		$job['tasks'] = $tasks;

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Store::work_root() ) : false;
		$need = max( array_column( $parts, 'size' ) ) * 1.2;
		if ( false !== $free && $free < $need ) {
			throw new Fatal( sprintf( __( 'Not enough free disk space: the largest part needs %1$s and the server has %2$s.', 'integrate-google-drive' ), size_format( $need ), size_format( $free ) ) );
		}

		self::say( $job, 'info', sprintf( _n( 'Backup from %1$s, made %2$s. %3$d part to restore.', 'Backup from %1$s, made %2$s. %3$d parts to restore.', count( $parts ), 'integrate-google-drive' ), $manifest['site']['home'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $manifest['created'] ), count( $parts ) ) );
		if ( $moving ) {
			self::say( $job, 'info', sprintf( __( 'The site moved: addresses will change from %1$s to %2$s.', 'integrate-google-drive' ), $manifest['site']['home'], home_url() ) );
		}

		return self::next( $job );
	}

	protected static function task_part( $job, $until, $i ) {
		$p    = $job['parts'][ $i ];
		$path = Store::job_dir( $job['id'] ) . '/' . $p['name'];

		if ( ! empty( $p['raw'] ) ) {
			$target = call_user_func( self::target_mapper( $job ), $p['raw'] );
			if ( '' === $target ) {
				return self::next( $job );
			}
			wp_mkdir_p( dirname( $target ) );
			$path = $target . '.igd-restore';
		}

		if ( empty( $job['state'] ) ) {
			@unlink( $path );
			$job['state'] = [ 'phase' => 'download', 'got' => 0, 'tries' => 0 ];

			if ( 'database' !== $p['cat'] && ! empty( $job['maintenance'] ) && empty( $job['inMaintenance'] ) ) {
				$job['inMaintenance'] = self::maintenance( true ); // visitors see WordPress's "briefly unavailable" page while files change
			}
		}
		$s = &$job['state'];

		if ( 'download' === $s['phase'] ) {
			$drive = self::drive( $job );
			$job['progress']['text'] = sprintf( __( 'Downloading %1$s (%2$s)', 'integrate-google-drive' ), $p['name'], size_format( $p['size'] ) );
			if ( $s['got'] < $p['size'] ) {
				// Trim anything a failed request left behind, then fetch the next range
				clearstatcache( true, $path );
				if ( file_exists( $path ) && filesize( $path ) !== $s['got'] ) {
					$fh = fopen( $path, 'r+b' );
					ftruncate( $fh, $s['got'] );
					fclose( $fh );
				}
				$chunk    = (int) ( $job['chunk'] ?? 16777216 );
				$end      = min( $p['size'], $s['got'] + $chunk ) - 1;
				$t0       = microtime( true );
				$got      = $drive->download_range( $p['fileId'], $s['got'], $end, $path );
				$s['got'] += $got;
				$job['chunk'] = self::tune( $chunk, microtime( true ) - $t0, $got );
				$job['progress']['text'] = sprintf( __( 'Downloading %1$s: %2$s of %3$s', 'integrate-google-drive' ), $p['name'], size_format( $s['got'], 1 ), size_format( $p['size'], 1 ) );
			}
			if ( $s['got'] < $p['size'] ) {
				return $job;
			}
			if ( md5_file( $path ) !== $p['md5'] ) {
				@unlink( $path );
				$s['got'] = 0;
				$s['tries'] ++;
				if ( $s['tries'] > 2 ) {
					throw new Fatal( sprintf( __( '%s does not match its checksum. The backup copy in Google Drive is damaged.', 'integrate-google-drive' ), $p['name'] ) );
				}
				self::say( $job, 'warning', sprintf( __( '%s came down damaged; downloading it again.', 'integrate-google-drive' ), $p['name'] ) );

				return $job;
			}
			$s['phase'] = 'extract';
			$s['tar']   = [];
			self::say( $job, 'info', sprintf( __( 'Downloaded %s, checksum matches.', 'integrate-google-drive' ), $p['name'] ) );
		}

		if ( 'extract' === $s['phase'] && ! empty( $p['raw'] ) ) {
			@unlink( $target );
			if ( ! @rename( $path, $target ) ) {
				throw new Fatal( sprintf( __( 'Could not write %s. Check the folder permissions.', 'integrate-google-drive' ), $p['raw'] ) );
			}
			$job['stats']['files'] ++;
			self::say( $job, 'info', sprintf( __( 'Restored %s.', 'integrate-google-drive' ), $p['raw'] ) );
			unset( $s );

			return self::next( $job );
		}

		if ( 'extract' === $s['phase'] ) {
			$job['progress']['text'] = sprintf( __( 'Unpacking %s', 'integrate-google-drive' ), $p['name'] );
			$mapper   = self::target_mapper( $job );
			$s['tar'] = Tar::extract( $path, $s['tar'], $mapper, $until, self::file_fixer( $job ) );
			if ( empty( $s['tar']['eof'] ) ) {
				return $job;
			}
			$job['stats']['files'] += $s['tar']['files'];
			@unlink( $path );
			self::say( $job, 'info', sprintf( _n( 'Restored %1$s (%2$s file).', 'Restored %1$s (%2$s files).', $s['tar']['files'], 'integrate-google-drive' ), $p['name'], number_format_i18n( $s['tar']['files'] ) ) );
			unset( $s );

			return self::next( $job );
		}

		unset( $s );

		return $job;
	}

	/**
	 * On a moved site, generated text files (page builder CSS, SEO sitemap caches, font CSS…) still hold
	 * the old address. Update them as they are written; leave everything else byte for byte.
	 */
	protected static function file_fixer( $job ) {
		if ( empty( $job['manifest']['site'] ) ) {
			return null;
		}

		// Empty when the address and the path are both unchanged
		$pairs = Replacer::pairs( $job['manifest']['site'], [ 'home' => home_url(), 'siteurl' => site_url(), 'path' => untrailingslashit( ABSPATH ) ] );
		if ( ! $pairs ) {
			return null;
		}

		$exts = apply_filters( 'igd_backup_fix_file_types', [ 'css', 'json', 'js', 'xml', 'html', 'htm' ] );

		return function ( $path, $name ) use ( $pairs, $exts ) {
			$parts = explode( '/', $name, 3 );
			$cat   = $parts[0];
			// Media uploads, and cache folders among the other wp-content files
			if ( 'uploads' !== $cat && ! ( 'others' === $cat && isset( $parts[2] ) && false !== stripos( $parts[1], 'cache' ) ) ) {
				return;
			}
			if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), $exts, true ) ) {
				return;
			}
			$size = @filesize( $path );
			if ( ! $size || $size > 5 * 1048576 ) {
				return;
			}
			$text = (string) @file_get_contents( $path );
			$new  = strtr( $text, $pairs );
			if ( $new !== $text ) {
				@file_put_contents( $path, $new );
			}
		};
	}

	/** Where each archived file goes on this site. */
	protected static function target_mapper( $job ) {
		$roots   = self::roots();
		$db_dir  = Store::job_dir( $job['id'] ) . '/db';
		$self    = dirname( plugin_basename( IGD_FILE ) );
		$work    = basename( Store::work_root() );
		$moving  = ! empty( $job['moving'] );

		return function ( $name ) use ( $roots, $db_dir, $self, $work, $moving ) {
			$parts = explode( '/', $name, 2 );
			if ( count( $parts ) < 2 || '' === $parts[1] ) {
				return '';
			}
			[ $cat, $rel ] = $parts;

			if ( 'database' === $cat ) {
				return Tar::safe_join( $db_dir, basename( $rel ) );
			}
			if ( 'plugins' === $cat && ( $rel === $self || 0 === strpos( $rel, $self . '/' ) ) ) {
				return ''; // keep the running copy of this plugin
			}
			if ( 'others' === $cat && ( 0 === strpos( $rel, $work . '/' ) || 0 === strpos( $rel, 'cache/' ) ) ) {
				return '';
			}
			// On a new host, keep its own server files and cache drop-ins
			if ( $moving && ( ( 'root' === $cat && in_array( strtolower( $rel ), [ '.htaccess', 'web.config', '.user.ini', 'php.ini' ], true ) )
			                  || ( 'others' === $cat && in_array( $rel, [ 'object-cache.php', 'advanced-cache.php', 'db.php', 'db-error.php' ], true ) ) ) ) {
				return '';
			}
			if ( 'root' === $cat ) {
				if ( false !== strpos( $rel, '/' ) || in_array( strtolower( $rel ), self::ROOT_SKIP, true ) ) {
					return '';
				}

				return Tar::safe_join( $roots['root'], $rel );
			}
			if ( ! isset( $roots[ $cat ] ) ) {
				return '';
			}

			return Tar::safe_join( $roots[ $cat ], $rel );
		};
	}

	protected static function task_db_import( $job, $until ) {
		$dir = Store::job_dir( $job['id'] ) . '/db';

		if ( empty( $job['state'] ) ) {
			$files = glob( $dir . '/db-*.sql.gz' ) ?: [];
			sort( $files );
			$job['state'] = [ 'files' => array_map( 'basename', $files ), 'f' => 0, 'pos' => 0, 'plain' => null, 'errors' => 0 ];
			Database::drop_tables( $job['tmp'] );
			self::say( $job, 'info', __( 'Importing the database into new tables beside the live ones…', 'integrate-google-drive' ) );
		}
		$s = &$job['state'];

		while ( microtime( true ) < $until ) {
			if ( $s['f'] >= count( $s['files'] ) ) {
				self::say( $job, 'info', sprintf( __( 'Database imported: %d tables.', 'integrate-google-drive' ), count( $job['imported'] ) ) );
				if ( $s['errors'] ) {
					self::say( $job, 'warning', sprintf( _n( '%d row could not be imported.', '%d rows could not be imported.', $s['errors'], 'integrate-google-drive' ), $s['errors'] ) );
				}
				unset( $s );

				return self::next( $job );
			}

			$gz    = $dir . '/' . $s['files'][ $s['f'] ];
			$plain = substr( $gz, 0, - 3 );

			if ( ! $s['plain'] ) {
				$in  = gzopen( $gz, 'rb' );
				$out = fopen( $plain, 'wb' );
				while ( ! gzeof( $in ) ) {
					fwrite( $out, gzread( $in, 1048576 ) );
				}
				gzclose( $in );
				fclose( $out );
				$s['plain'] = $plain;
				$s['pos']   = 0;
			}

			$r = Database::import_step( $plain, $s['pos'], $job['tmp'], $until, $job['manifest']['site']['prefix'] ?? '' );
			$s['pos'] = $r['pos'];
			$job['imported'] = array_values( array_unique( array_merge( $job['imported'], $r['tables'] ) ) );
			if ( $r['errors'] ) {
				$s['errors'] += count( $r['errors'] );
				self::say( $job, 'warning', $r['errors'][0] );
			}
			$job['progress']['text'] = sprintf( __( 'Importing the database (%1$d of %2$d)', 'integrate-google-drive' ), $s['f'] + 1, count( $s['files'] ) );

			if ( $r['eof'] ) {
				@unlink( $plain );
				@unlink( $gz );
				$s['f'] ++;
				$s['plain'] = null;
			}
		}

		unset( $s );

		return $job;
	}

	protected static function task_replace( $job, $until ) {
		if ( empty( $job['moving'] ) && wp_normalize_path( untrailingslashit( ABSPATH ) ) === ( $job['manifest']['site']['path'] ?? '' ) ) {
			return self::next( $job );
		}

		if ( empty( $job['state'] ) ) {
			$pairs        = Replacer::pairs( $job['manifest']['site'], [ 'home' => home_url(), 'siteurl' => site_url(), 'path' => untrailingslashit( ABSPATH ) ] );
			$job['state'] = Replacer::start( $job['imported'], $pairs );
			self::say( $job, 'info', __( 'Updating addresses and paths for this site…', 'integrate-google-drive' ) );
		}

		$job['state'] = Replacer::step( $job['state'], $until );
		$job['progress']['text'] = sprintf( __( 'Updating addresses: %s', 'integrate-google-drive' ), $job['state']['tables'][ $job['state']['t'] ] ?? '' );

		if ( ! empty( $job['state']['done'] ) ) {
			self::say( $job, 'info', sprintf( __( 'Addresses updated in %s rows.', 'integrate-google-drive' ), number_format_i18n( $job['state']['changed'] ) ) );

			return self::next( $job );
		}

		return $job;
	}

	/** Keep this site's Google connection and backup records; fix a changed table prefix; keep this plugin on. */
	protected static function task_fixups( $job, $until ) {
		global $wpdb;

		$tmp  = $job['tmp'];
		$old  = $job['manifest']['site']['prefix'];
		$live = $wpdb->base_prefix;
		$opt  = $tmp . 'options';
		$dbh  = Database::dbh();

		if ( ! in_array( $opt, $job['imported'], true ) || ! in_array( $tmp . 'users', $job['imported'], true ) ) {
			throw new Fatal( __( 'The backup’s database has no WordPress options or users table, so it can’t be restored.', 'integrate-google-drive' ) );
		}

		Database::session();

		$keep = "'" . implode( "','", array_map( function ( $o ) use ( $dbh ) {
			return mysqli_real_escape_string( $dbh, $o );
		}, Store::KEEP_OPTIONS ) ) . "'";
		Database::query( "DELETE FROM `$opt` WHERE option_name IN ($keep)" );
		Database::query( "INSERT INTO `$opt` (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM `{$wpdb->options}` WHERE option_name IN ($keep)" );

		// The restored site keeps this plugin running
		$basename = plugin_basename( IGD_FILE );
		$row      = Database::rows( "SELECT option_value FROM `$opt` WHERE option_name = 'active_plugins'" );
		$active   = $row ? @unserialize( $row[0]['option_value'], [ 'allowed_classes' => false ] ) : [];
		$active   = is_array( $active ) ? $active : [];
		if ( ! in_array( $basename, $active, true ) ) {
			$active[] = $basename;
			$val      = mysqli_real_escape_string( $dbh, serialize( array_values( $active ) ) );
			if ( $row ) {
				Database::query( "UPDATE `$opt` SET option_value = '$val' WHERE option_name = 'active_plugins'" );
			} else {
				Database::query( "INSERT INTO `$opt` (option_name, option_value, autoload) VALUES ('active_plugins', '$val', 'yes')" );
			}
		}

		// A different table prefix: rename the keys WordPress stores with it
		if ( $old && $old !== $live ) {
			$o = mysqli_real_escape_string( $dbh, $old );
			$l = mysqli_real_escape_string( $dbh, $live );
			$like = mysqli_real_escape_string( $dbh, $wpdb->esc_like( $old ) ) . '%';
			Database::query( "UPDATE `$opt` SET option_name = CONCAT('$l', SUBSTRING(option_name, " . ( strlen( $old ) + 1 ) . ")) WHERE option_name LIKE '{$like}user_roles'" );
			if ( in_array( $tmp . 'usermeta', $job['imported'], true ) ) {
				Database::query( "UPDATE `{$tmp}usermeta` SET meta_key = CONCAT('$l', SUBSTRING(meta_key, " . ( strlen( $old ) + 1 ) . ")) WHERE meta_key LIKE '$like'" );
			}
			unset( $o );
		}

		// Clear caches stored in the database that point at the old site
		Database::query( "DELETE FROM `$opt` WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );

		return self::next( $job );
	}

	/** Switch to the imported tables in one statement; keep the old ones for undo. */
	protected static function task_swap( $job, $until ) {
		global $wpdb;

		$tmp  = $job['tmp'];
		$live = $wpdb->base_prefix;
		$old  = 'igdold_';

		Database::drop_tables( $old ); // an earlier undo point
		Database::session();

		$renames = [];
		$moved   = [];
		$added   = [];
		$live_tables = Database::tables( $live );

		foreach ( $job['imported'] as $t ) {
			$suffix = substr( $t, strlen( $tmp ) );
			$target = $live . $suffix;
			if ( strlen( $old . $suffix ) > 64 || strlen( $target ) > 64 ) {
				throw new Fatal( sprintf( __( 'The table name %s is too long to restore.', 'integrate-google-drive' ), $target ) );
			}
			if ( in_array( $target, $live_tables, true ) ) {
				$renames[] = "`$target` TO `$old$suffix`";
				$moved[]   = $suffix;
			} else {
				$added[] = $suffix;
			}
			$renames[] = "`$t` TO `$target`";
		}

		$job['swapped'] = true;
		Store::save_job( $job );

		Database::query( 'RENAME TABLE ' . implode( ', ', $renames ) );

		update_option( Store::ROLLBACK, [
			'prefix'   => $old,
			'tables'   => $moved,
			'added'    => $added,
			'created'  => time(),
			'backupId' => $job['source']['backupId'] ?? '',
			'label'    => $job['label'],
		], false );

		wp_cache_flush();

		self::say( $job, 'success', __( 'Switched to the restored database. The previous database is kept, so you can undo.', 'integrate-google-drive' ) );

		return self::next( $job );
	}

	protected static function task_restore_done( $job, $until ) {
		self::maintenance( false );
		$job['inMaintenance']   = false;
		$job['status']          = 'done';
		$job['progress']['pct'] = 100;
		$job['finished']        = time();
		$job['loginToken']      = $job['watch'];

		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}

		self::say( $job, 'success', __( 'Restore complete.', 'integrate-google-drive' ) );

		return $job;
	}

	/**
	 * WordPress's own maintenance file, read before any plugin loads. Ours only applies to visitors (the
	 * admin, AJAX, cron and logins keep working so the restore can finish) and lapses by itself if the
	 * restore stops updating for 15 minutes.
	 */
	public static function maintenance( $on ) {
		$file   = ABSPATH . '.maintenance';
		$marker = '// igd-backup-restore';

		if ( ! $on ) {
			if ( file_exists( $file ) && false !== strpos( (string) @file_get_contents( $file ), $marker ) ) {
				@unlink( $file );
			}

			return false;
		}

		if ( file_exists( $file ) && false === strpos( (string) @file_get_contents( $file ), $marker ) ) {
			return false; // WordPress is updating something itself
		}

		$job = var_export( wp_normalize_path( Store::job_file() ), true );
		$php = "<?php $marker\n"
		       . "\$igd_uri = isset( \$_SERVER['REQUEST_URI'] ) ? \$_SERVER['REQUEST_URI'] : '';\n"
		       . "if ( ! defined( 'WP_ADMIN' ) && ! defined( 'DOING_AJAX' ) && ! defined( 'DOING_CRON' ) && ! ( defined( 'WP_CLI' ) && WP_CLI )\n"
		       . "\t&& false === strpos( \$igd_uri, 'wp-login.php' ) && false === strpos( \$igd_uri, 'admin-ajax.php' )\n"
		       . "\t&& @file_exists( $job ) && time() - @filemtime( $job ) < 900 ) {\n"
		       . "\t\$upgrading = time();\n"
		       . "}\n";

		return false !== @file_put_contents( $file, $php );
	}

	/* ------------------------------------------------------------------
	 * Undo a restore
	 * ------------------------------------------------------------------ */

	public static function rollback() {
		global $wpdb;

		$rb = get_option( Store::ROLLBACK );
		if ( empty( $rb['tables'] ) ) {
			throw new \Exception( __( 'There is no earlier database to go back to.', 'integrate-google-drive' ) );
		}

		$keep = [];
		foreach ( Store::KEEP_OPTIONS as $o ) {
			$keep[ $o ] = get_option( $o, null );
		}

		$live = $wpdb->base_prefix;
		$swap = 'igdswap_';
		Database::drop_tables( $swap );
		Database::session();

		$renames = [];
		foreach ( $rb['tables'] as $suffix ) {
			$renames[] = "`$live$suffix` TO `$swap$suffix`";
			$renames[] = "`{$rb['prefix']}$suffix` TO `$live$suffix`";
		}
		// Tables the restore brought that weren't there before
		$now = Database::tables( $live );
		foreach ( (array) ( $rb['added'] ?? [] ) as $suffix ) {
			if ( in_array( $live . $suffix, $now, true ) ) {
				$renames[] = "`$live$suffix` TO `$swap$suffix`";
			}
		}
		Database::query( 'RENAME TABLE ' . implode( ', ', $renames ) );
		Database::drop_tables( $swap );
		wp_cache_flush();

		foreach ( $keep as $o => $v ) {
			if ( Store::ROLLBACK === $o ) {
				continue;
			}
			null === $v ? delete_option( $o ) : update_option( $o, $v, false );
		}
		delete_option( Store::ROLLBACK );
	}

	public static function discard_rollback() {
		$rb = get_option( Store::ROLLBACK );
		if ( ! empty( $rb['prefix'] ) ) {
			Database::drop_tables( $rb['prefix'] );
		}
		delete_option( Store::ROLLBACK );
	}
}

/** A problem retrying will not fix. */
class Fatal extends \Exception {
}
