<?php

namespace IGD\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Where Backup & Migration keeps things:
 *  - settings, the list of backups and the activity log in options;
 *  - the running job (backup or restore) in a JSON file in a private work folder, so it survives a database
 *    restore and doesn't bloat the options table;
 *  - files being packed or unpacked in the same work folder (never web-readable).
 */
class Store {

	const SETTINGS = 'igd_backup_settings';
	const INDEX    = 'igd_backup_index';
	const LOG      = 'igd_backup_log';
	const NEXT     = 'igd_backup_next_runs';
	const ROLLBACK = 'igd_backup_rollback';
	const LOCK     = 'igd_backup_lock';
	const LAST     = 'igd_backup_last';
	const LOGIN    = 'igd_backup_login';
	const CHECKED  = 'igd_backup_checked';

	/** Options a restore never overwrites: the Google connection and Backup & Migration's own records. */
	const KEEP_OPTIONS = [ 'igd_accounts', 'igd_tokens', self::SETTINGS, self::INDEX, self::LOG, self::NEXT, self::ROLLBACK, self::LOCK, self::LAST, self::CHECKED ];

	public static function defaults() {
		return [
			'accountId'      => '',
			'folder'         => null, // {id, name, accountId} – a Drive folder chosen by the user; empty = "WordPress Backups" in My Drive
			'schedules'      => [
				[ 'id' => 'full', 'name' => __( 'Full site', 'integrate-google-drive' ), 'parts' => 'full', 'every' => 'daily', 'at' => '03:00', 'day' => 0, 'on' => false ],
				[ 'id' => 'db', 'name' => __( 'Database', 'integrate-google-drive' ), 'parts' => 'database', 'every' => '6h', 'at' => '00:00', 'day' => 0, 'on' => false ],
			],
			'keepMode'       => 'latest', // 'latest' = keep the newest N of each schedule; 'calendar' = daily/weekly/monthly
			'keepLatest'     => 3,
			'keepDaily'      => 14,
			'keepWeekly'     => 8,
			'keepMonthly'    => 6,
			'spaceLimit'     => 0, // GB, 0 = no limit
			'excludes'       => [ 'wp-content/cache', 'wp-content/upgrade', 'wp-content/upgrade-temp-backup', 'wp-content/updraft', 'wp-content/ai1wm-backups', 'wp-content/backups-dup-lite', 'wp-content/backups-dup-pro', 'wp-content/wpvivid*', 'wp-content/backup-db', 'wp-content/uploads/backwpup*', 'wp-content/uploads/wp-migrate-db', '*.log', 'node_modules', '.git', '.DS_Store' ],
			'skipLarger'     => 0, // MB, 0 = keep every file
			'keepBig'        => [], // big files reviewed and kept: paths relative to the WordPress root
			'partSize'       => 500, // MB per archive part
			'emailWhen'      => 'failure', // all | failure | never
			'emailTo'        => get_option( 'admin_email' ),
			'weeklyCheck'    => true,
		];
	}

	public static function settings() {
		$saved = get_option( self::SETTINGS, [] );

		$settings = array_merge( self::defaults(), is_array( $saved ) ? $saved : [] );

		// One connected Google account: there is nothing to choose, so backups go to it.
		if ( empty( $settings['accountId'] ) ) {
			$accounts = array_values( array_filter( (array) \IGD\Account::instance()->get_accounts(), function ( $a ) {
				return is_array( $a ) && ! empty( $a['id'] ) && empty( $a['lost'] );
			} ) );

			if ( 1 === count( $accounts ) ) {
				$settings['accountId'] = $accounts[0]['id'];
			}
		}

		return $settings;
	}

	public static function save_settings( $settings ) {
		update_option( self::SETTINGS, $settings, false );
	}

	/* ---------- Backups list ---------- */

	public static function index() {
		$list = get_option( self::INDEX, [] );

		return is_array( $list ) ? array_values( $list ) : [];
	}

	public static function save_index( $list ) {
		usort( $list, function ( $a, $b ) {
			return ( $b['created'] ?? 0 ) <=> ( $a['created'] ?? 0 );
		} );
		update_option( self::INDEX, array_values( $list ), false );
	}

	public static function get_backup( $id ) {
		foreach ( self::index() as $b ) {
			if ( $b['id'] === $id ) {
				return $b;
			}
		}

		return null;
	}

	public static function put_backup( $backup ) {
		$list  = self::index();
		$found = false;
		foreach ( $list as $i => $b ) {
			if ( $b['id'] === $backup['id'] ) {
				$list[ $i ] = array_merge( $b, $backup );
				$found      = true;
			}
		}
		if ( ! $found ) {
			$list[] = $backup;
		}
		self::save_index( $list );
	}

	public static function remove_backup( $id ) {
		self::save_index( array_filter( self::index(), function ( $b ) use ( $id ) {
			return $b['id'] !== $id;
		} ) );
	}

	/* ---------- Activity ---------- */

	public static function log( $level, $message, $context = [] ) {
		$log   = get_option( self::LOG, [] );
		$log   = is_array( $log ) ? $log : [];
		$log[] = array_merge( [ 't' => time(), 'level' => $level, 'msg' => $message ], $context );
		update_option( self::LOG, array_slice( $log, - 200 ), false );
	}

	public static function get_log() {
		$log = get_option( self::LOG, [] );

		return array_reverse( is_array( $log ) ? $log : [] );
	}

	/* ---------- Work folder ---------- */

	public static function work_root() {
		$base = trailingslashit( WP_CONTENT_DIR ) . 'igd-backup-work';

		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
		}

		// Never web-readable
		$guards = [
			'index.php'  => "<?php // Silence is golden.\n",
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
		];
		foreach ( $guards as $name => $body ) {
			if ( ! file_exists( "$base/$name" ) ) {
				@file_put_contents( "$base/$name", $body );
			}
		}

		return $base;
	}

	public static function job_dir( $job_id ) {
		// The folder name can't be guessed (web servers like nginx ignore .htaccess)
		$secret = substr( hash_hmac( 'sha256', $job_id, wp_salt( 'auth' ) ), 0, 24 );
		$dir    = self::work_root() . '/' . preg_replace( '/[^a-z0-9\-]/i', '', $job_id ) . '-' . $secret;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		return $dir;
	}

	/* ---------- Running job ---------- */

	/** A PHP file that exits at once, so the job's secrets can't be read over the web even without .htaccess. */
	public static function job_file() {
		return self::work_root() . '/job.php';
	}

	const JOB_GUARD = "<?php exit; ?>\n";

	public static function job() {
		$file = self::job_file();
		if ( ! file_exists( $file ) ) {
			return null;
		}

		clearstatcache( true, $file );
		$raw = (string) @file_get_contents( $file );
		if ( 0 === strpos( $raw, self::JOB_GUARD ) ) {
			$raw = substr( $raw, strlen( self::JOB_GUARD ) );
		}
		$job = json_decode( $raw, true );

		return is_array( $job ) ? $job : null;
	}

	public static function save_job( $job ) {
		$file = self::job_file();

		if ( null === $job ) {
			@unlink( $file );

			return;
		}

		// A cancel asked for from another request wins over the worker's copy of the job
		if ( 'running' === ( $job['status'] ?? '' ) ) {
			$disk = self::job();
			if ( $disk && ( $disk['id'] ?? '' ) === ( $job['id'] ?? '' ) && 'cancelling' === ( $disk['status'] ?? '' ) ) {
				$job['status'] = 'cancelling';
			}
		}

		$job['updated'] = time();
		$tmp            = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		file_put_contents( $tmp, self::JOB_GUARD . wp_json_encode( $job ) );
		@rename( $tmp, $file ); // atomic replace
	}

	/**
	 * One step at a time: a file lock, so two requests never work on the same job.
	 *
	 * @return resource|false
	 */
	public static function lock() {
		$fp = @fopen( self::work_root() . '/job.lock', 'c' );
		if ( ! $fp ) {
			return false;
		}
		if ( ! flock( $fp, LOCK_EX | LOCK_NB ) ) {
			fclose( $fp );

			return false;
		}

		return $fp;
	}

	public static function unlock( $fp ) {
		if ( $fp ) {
			flock( $fp, LOCK_UN );
			fclose( $fp );
		}
	}

	/** Remove a folder and everything in it (work files only). */
	public static function rrmdir( $dir ) {
		if ( ! $dir || ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( self::work_root() ) ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
		}
		@rmdir( $dir );
	}
}
