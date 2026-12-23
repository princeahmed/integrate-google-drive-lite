<?php

namespace IGD\Backup;

use IGD\Account;
use IGD\Ajax;
use IGD\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Backup & Migration: the admin page, its AJAX actions, schedules, retention, e-mails and what keeps a
 * running job moving (loopback requests, WP-Cron and the open admin page, whichever gets there first).
 */
class Manager {

	const CRON     = 'igd_backup_cron';
	const RUN_HOOK = 'igd_backup_run';
	/** One event per schedule, at its next time (args: [ schedule id ]). Tools like WP Crontrol list and run it. */
	const SCHEDULE_HOOK = 'igd_backup_scheduled';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_filter( 'igd_admin_menu_pages', [ $this, 'menu' ], 8 );
		add_filter( 'igd_localize_data', [ $this, 'localize' ], 20, 2 );

		foreach ( [ 'status', 'start', 'cancel', 'restore', 'delete', 'lock', 'check', 'save', 'browse', 'rollback', 'discard', 'clear_log', 'note', 'sizes' ] as $action ) {
			add_action( 'wp_ajax_igd_bk_' . $action, [ $this, 'ajax_' . $action ] );
		}

		// Reachable without a login: the loopback runner (secret job key) and progress/login after a restore (watch token)
		foreach ( [ 'run', 'progress', 'login' ] as $action ) {
			add_action( 'wp_ajax_igd_bk_' . $action, [ $this, 'ajax_' . $action ] );
			add_action( 'wp_ajax_nopriv_igd_bk_' . $action, [ $this, 'ajax_' . $action ] );
		}

		add_filter( 'cron_schedules', [ $this, 'cron_schedules' ] );
		add_action( 'init', [ $this, 'schedule_cron' ] );
		add_action( self::CRON, [ $this, 'cron' ] );
		add_action( self::RUN_HOOK, [ $this, 'run_from_cron' ] );
		add_action( self::SCHEDULE_HOOK, [ $this, 'run_schedule' ] );
		add_action( 'igd_backup_job_closed', [ $this, 'job_closed' ] );

		// After a restore, rebuild permalinks once with the restored site's plugins loaded
		add_action( 'admin_init', [ $this, 'after_restore' ] );
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	/** On a multisite network a backup holds every site, so only network admins on the main site may use it. */
	/**
	 * Free: manual backups and restoring this site's own backups.
	 * PRO: schedules, retention rules, and restoring another site's backup (moving a site).
	 */
	public static function pro() {
		return function_exists( 'igd_fs' ) && igd_fs()->can_use_premium_code__premium_only();
	}

	public static function allowed_here() {
		return ! is_multisite() || ( is_main_site() && is_super_admin() );
	}

	public function menu( $pages ) {
		if ( ! self::allowed_here() ) {
			return $pages;
		}

		$pages['backup'] = [
			'view'          => [ __CLASS__, 'view' ],
			'title'         => __( 'Backup & Restore - Integrate Google Drive', 'integrate-google-drive' ),
			'submenu_title' => __( 'Backup & Restore', 'integrate-google-drive' ),
		];

		return $pages;
	}

	public static function view() {
		echo '<div id="igd-backup"></div>';
	}

	public function localize( $data, $hook = '' ) {
		if ( ! is_admin() ) {
			return $data;
		}

		$pages = class_exists( '\\IGD\\Admin' ) ? \IGD\Admin::instance()->get_pages() : [];
		if ( empty( $pages['backup_page'] ) || $pages['backup_page'] !== $hook ) {
			return $data;
		}

		$data['backup'] = $this->page_data();

		return $data;
	}

	public function page_data() {
		global $wpdb;

		$accounts = [];
		foreach ( (array) Account::instance()->get_accounts() as $a ) {
			$accounts[] = [ 'id' => $a['id'], 'name' => $a['name'] ?? '', 'email' => $a['email'] ?? '', 'photo' => $a['photo'] ?? '', 'lost' => ! empty( $a['lost'] ) ];
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false;

		return array_merge( $this->status(), [
			'settings'  => Store::settings(),
			'defaults'  => [ 'excludes' => Store::defaults()['excludes'] ],
			'accounts'  => $accounts,
			'site'      => [
				'home'      => home_url(),
				'host'      => wp_parse_url( home_url(), PHP_URL_HOST ),
				'multisite' => is_multisite(),
				'dbSize'    => Database::size(),
				'diskFree'  => false === $free ? null : (float) $free,
				'php'       => PHP_VERSION,
				'maxTime'   => (int) ini_get( 'max_execution_time' ),
				'cronOff'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'timezone'  => wp_timezone_string(),
				'canRestore'=> current_user_can( 'manage_options' ),
				'tar'       => true,
				'pro'       => self::pro(),
			],
		] );
	}

	/** What the page refreshes. */
	public function status() {
		$job  = Store::job();
		$next = [];
		foreach ( (array) get_option( Store::NEXT, [] ) as $id => $t ) {
			$next[ $id ] = (int) $t;
		}

		return [
			'job'      => $job ? self::public_job( $job ) : null,
			'last'     => get_option( Store::LAST ) ?: null,
			'backups'  => Store::index(),
			'log'      => array_slice( Store::get_log(), 0, 100 ),
			'rollback' => get_option( Store::ROLLBACK ) ?: null,
			'next'     => $next,
			'now'      => time(),
		];
	}

	public static function public_job( $job ) {
		return [
			'id'        => $job['id'],
			'kind'      => $job['kind'],
			'status'    => $job['status'],
			'label'     => $job['label'] ?? '',
			'type'      => $job['type'] ?? '',
			'cats'      => $job['cats'] ?? ( $job['want'] ?? [] ),
			'trigger'   => $job['trigger'] ?? 'manual',
			'started'   => $job['started'],
			'updated'   => $job['updated'] ?? $job['started'],
			'finished'  => $job['finished'] ?? null,
			'progress'  => $job['progress'],
			'stats'     => $job['stats'],
			'log'       => array_slice( $job['log'], - 40 ),
			'error'     => $job['error'] ?? '',
			'swapped'   => ! empty( $job['swapped'] ),
			'moving'    => ! empty( $job['moving'] ),
			'maintenance' => ! empty( $job['maintenance'] ),
			'from'      => $job['manifest']['site']['home'] ?? '',
			'retryAt'   => $job['retryAt'] ?? null,
			'parts'     => count( $job['parts'] ?? [] ) + count( $job['queue'] ?? [] ),
			'partCat'   => 'part' === ( $job['tasks'][ $job['task'] ?? 0 ][0] ?? '' ) ? ( $job['parts'][ $job['tasks'][ $job['task'] ][1] ]['cat'] ?? '' ) : '',
		];
	}

	/* ------------------------------------------------------------------
	 * Keeping jobs moving
	 * ------------------------------------------------------------------ */

	/** Start the next slice in a separate request that we don't wait for. */
	public static function kick() {
		$job = Store::job();
		if ( ! $job ) {
			return;
		}

		// WP-Cron as a safety net in case loopback requests are blocked on this host
		if ( ! wp_next_scheduled( self::RUN_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::RUN_HOOK );
		}

		if ( ( $job['retryAt'] ?? 0 ) > time() ) {
			return;
		}

		wp_remote_post( admin_url( 'admin-ajax.php' ), [
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			'body'      => [ 'action' => 'igd_bk_run', 'key' => $job['key'] ],
			'headers'   => [ 'Cache-Control' => 'no-cache' ],
		] );
	}

	public function ajax_run() {
		$job = Store::job();
		$key = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );

		if ( ! $job || ! $key || ! hash_equals( $job['key'], $key ) ) {
			wp_die( '', '', [ 'response' => 403 ] );
		}

		// Let the request that started us go
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			@fastcgi_finish_request();
		}

		$job = Runner::work();

		// Only the request that did the work hands on; one that found the job busy just stops
		if ( Runner::$worked && $job && in_array( $job['status'], [ 'running', 'cancelling' ], true ) && Store::job() ) {
			self::kick();
		}

		wp_die();
	}

	public function run_from_cron() {
		$job = Store::job();
		if ( ! $job ) {
			return;
		}
		$job = Runner::work();
		if ( Runner::$worked && $job && Store::job() ) {
			self::kick();
		}
	}

	/** The open admin page keeps a stalled job moving (loopback and cron both blocked). */
	protected function nudge() {
		$job = Store::job();
		if ( ! $job || ! in_array( $job['status'], [ 'running', 'cancelling' ], true ) ) {
			return;
		}
		if ( ( $job['retryAt'] ?? 0 ) > time() ) {
			return;
		}
		if ( time() - ( $job['updated'] ?? 0 ) > 30 || 'cancelling' === $job['status'] ) {
			Runner::work( 12 );
			if ( Runner::$worked && Store::job() ) {
				self::kick();
			}
		}
	}

	/* ------------------------------------------------------------------
	 * AJAX: the admin page
	 * ------------------------------------------------------------------ */

	private function check( $restore = false ) {
		Ajax::instance()->check_nonce();

		if ( ! self::allowed_here() || ! Helpers::user_can_access( 'backup' ) || ( $restore && ! current_user_can( 'manage_options' ) ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do that.', 'integrate-google-drive' ) ], 403 );
		}
	}

	private function fail( \Exception $e ) {
		wp_send_json_error( [ 'message' => $e->getMessage() ] );
	}

	/**
	 * Sizes for the "Back up now" window: what each part would add to a backup.
	 * Counting a big site takes a while, so the result is kept for ten minutes and a slow count is returned as partial.
	 */
	public function ajax_sizes() {
		$this->check();

		$settings = Store::settings();
		$key      = 'igd_bk_sizes2_' . md5( wp_json_encode( [ $settings['excludes'], $settings['skipLarger'] ] ) );
		$sizes    = empty( $_POST['fresh'] ) ? get_transient( $key ) : false;

		if ( ! is_array( $sizes ) ) {
			$tables = Database::rows( "SHOW TABLE STATUS LIKE '" . Database::like( Database::prefix() ) . "'" );
			$sizes  = [ 'database' => [ 'bytes' => Database::size(), 'items' => count( (array) $tables ), 'files' => 0, 'partial' => false, 'big' => [] ] ];
			$until  = microtime( true ) + 12;
			$whole  = true;

			foreach ( [ 'plugins', 'themes', 'uploads', 'others' ] as $cat ) {
				$sizes[ $cat ] = Runner::measure( $cat, $settings, $until );
				$whole         = $whole && ! $sizes[ $cat ]['partial'];
			}

			if ( $whole ) {
				set_transient( $key, $sizes, 10 * MINUTE_IN_SECONDS );
			}
		}

		wp_send_json_success( [ 'sizes' => $sizes, 'bigFile' => Runner::BIG_FILE ] );
	}

	public function ajax_status() {
		$this->check();
		$this->nudge();
		wp_send_json_success( $this->status() );
	}

	public function ajax_start() {
		$this->check();
		try {
			$parts = array_map( 'sanitize_key', (array) json_decode( wp_unslash( $_POST['parts'] ?? '[]' ), true ) );
			$job   = Runner::start_backup( [
				'parts'  => $parts,
				'note'   => wp_unslash( $_POST['note'] ?? '' ),
				'locked' => ! empty( $_POST['locked'] ),
			] );
			self::kick();
			wp_send_json_success( array_merge( $this->status(), [ 'watch' => $job['watch'] ] ) );
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
	}

	public function ajax_cancel() {
		$this->check();
		try {
			Runner::cancel();
			Runner::work( 10 );
			wp_send_json_success( $this->status() );
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
	}

	public function ajax_restore() {
		$this->check( true );

		try {
			$id    = sanitize_text_field( wp_unslash( $_POST['backupId'] ?? '' ) );
			$parts = array_map( 'sanitize_key', (array) json_decode( wp_unslash( $_POST['parts'] ?? '[]' ), true ) );

			$confirm = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ?? '' ) ), " \n\r\t\v\0" ) );
			if ( $confirm !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
				throw new \Exception( __( 'Type this site’s address to confirm the restore.', 'integrate-google-drive' ) );
			}

			if ( $id && ( $b = Store::get_backup( $id ) ) ) {
				if ( 'complete' !== $b['status'] || empty( $b['manifestId'] ) ) {
					throw new \Exception( __( 'This backup is not complete, so it can’t be restored.', 'integrate-google-drive' ) );
				}
				$source = [ 'accountId' => $b['accountId'], 'folderId' => $b['folderId'], 'manifestId' => $b['manifestId'], 'backupId' => $b['id'], 'label' => $b['label'] ];
			} else {
				// From the Drive list (another site's backup, or one this site no longer lists)
				$account  = sanitize_text_field( wp_unslash( $_POST['accountId'] ?? '' ) );
				$manifest = sanitize_text_field( wp_unslash( $_POST['manifestId'] ?? '' ) );
				if ( ! $account || ! $manifest || ! Account::instance()->get_accounts( $account ) ) {
					throw new \Exception( __( 'Choose a backup to restore.', 'integrate-google-drive' ) );
				}
				$source = [ 'accountId' => $account, 'manifestId' => $manifest, 'folderId' => sanitize_text_field( wp_unslash( $_POST['folderId'] ?? '' ) ), 'backupId' => sanitize_text_field( wp_unslash( $_POST['remoteId'] ?? '' ) ), 'label' => sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ) ];
			}

			$job = Runner::start_restore( $source, [ 'parts' => $parts, 'maintenance' => ! empty( $_POST['maintenance'] ) ] );
			self::kick();
			wp_send_json_success( array_merge( $this->status(), [ 'watch' => $job['watch'] ] ) );
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
	}

	public function ajax_delete() {
		$this->check( true );
		$b = Store::get_backup( sanitize_text_field( wp_unslash( $_POST['backupId'] ?? '' ) ) );
		if ( ! $b ) {
			wp_send_json_error( [ 'message' => __( 'Backup not found.', 'integrate-google-drive' ) ] );
		}
		$job = Store::job();
		if ( $job && $job['id'] === $b['id'] ) {
			wp_send_json_error( [ 'message' => __( 'This backup is still running. Cancel it instead.', 'integrate-google-drive' ) ] );
		}
		try {
			if ( ! empty( $b['folderId'] ) ) {
				Drive::make( $b['accountId'] )->trash( $b['folderId'] );
			}
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
		Store::remove_backup( $b['id'] );
		Store::log( 'info', sprintf( __( 'Deleted “%s” (moved to the Google Drive bin).', 'integrate-google-drive' ), $b['label'] ) );
		wp_send_json_success( $this->status() );
	}

	public function ajax_lock() {
		$this->check();
		$b = Store::get_backup( sanitize_text_field( wp_unslash( $_POST['backupId'] ?? '' ) ) );
		if ( $b ) {
			Store::put_backup( [ 'id' => $b['id'], 'locked' => ! empty( $_POST['locked'] ) ] );
		}
		wp_send_json_success( $this->status() );
	}

	public function ajax_note() {
		$this->check();
		$b = Store::get_backup( sanitize_text_field( wp_unslash( $_POST['backupId'] ?? '' ) ) );
		if ( $b ) {
			Store::put_backup( [ 'id' => $b['id'], 'note' => sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ) ] );
		}
		wp_send_json_success( $this->status() );
	}

	public function ajax_check() {
		$this->check();
		$b = Store::get_backup( sanitize_text_field( wp_unslash( $_POST['backupId'] ?? '' ) ) );
		if ( ! $b || empty( $b['manifestId'] ) ) {
			wp_send_json_error( [ 'message' => __( 'Backup not found.', 'integrate-google-drive' ) ] );
		}
		try {
			$ok = self::check_backup( $b );
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
		wp_send_json_success( array_merge( $this->status(), [ 'ok' => true === $ok, 'message' => true === $ok ? __( 'Every part is in Google Drive and matches its checksum.', 'integrate-google-drive' ) : $ok ] ) );
	}

	/** @return true|string */
	public static function check_backup( $b ) {
		$manifest = json_decode( Drive::make( $b['accountId'] )->get_content( $b['manifestId'] ), true );
		$ok       = empty( $manifest['parts'] ) ? __( 'The manifest could not be read.', 'integrate-google-drive' ) : Runner::check_parts( $b['accountId'], $manifest['parts'] );
		Store::put_backup( [ 'id' => $b['id'], 'verified' => true === $ok, 'checkedAt' => time(), 'problem' => true === $ok ? '' : $ok ] );
		Store::log( true === $ok ? 'success' : 'error', true === $ok
			? sprintf( __( 'Checked “%s”: every part matches.', 'integrate-google-drive' ), $b['label'] )
			: sprintf( __( 'Check of “%1$s” failed: %2$s', 'integrate-google-drive' ), $b['label'], $ok ) );

		return $ok;
	}

	/** Backups in a Google account, from any site (to migrate, or to bring back a lost list). */
	public function ajax_browse() {
		$this->check( true );
		$account = sanitize_text_field( wp_unslash( $_POST['accountId'] ?? '' ) );
		if ( ! $account || ! Account::instance()->get_accounts( $account ) ) {
			wp_send_json_error( [ 'message' => __( 'Choose a Google account.', 'integrate-google-drive' ) ] );
		}

		try {
			$drive = Drive::make( $account );
			$files = $drive->find( "appProperties has { key='igdBackupManifest' and value='1' } and trashed = false", 'files(id,name,parents,createdTime,appProperties)', 200 );
			usort( $files, function ( $a, $b ) {
				return strcmp( $b['createdTime'] ?? '', $a['createdTime'] ?? '' );
			} );

			$list = [];
			foreach ( array_slice( $files, 0, 60 ) as $f ) {
				$m = json_decode( $drive->get_content( $f['id'] ), true );
				if ( empty( $m['parts'] ) ) {
					continue;
				}
				$list[] = [
					'manifestId' => $f['id'],
					'folderId'   => $f['parents'][0] ?? '',
					'accountId'  => $account,
					'id'         => $m['id'],
					'label'      => $m['label'],
					'note'       => sanitize_text_field( $m['note'] ?? '' ),
					'created'    => $m['created'],
					'type'       => $m['type'],
					'cats'       => $m['cats'],
					'size'       => $m['size'],
					'site'       => $m['site']['home'],
					'name'       => $m['site']['name'] ?? '',
					'wp'         => $m['site']['wp'] ?? '',
					'multisite'  => ! empty( $m['site']['multisite'] ),
					'thisSite'   => untrailingslashit( $m['site']['home'] ) === untrailingslashit( home_url() ),
					'parts'      => count( $m['parts'] ),
					'files'      => $m['stats']['files'] ?? 0,
				];
			}
			wp_send_json_success( [ 'backups' => $list ] );
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
	}

	public function ajax_rollback() {
		$this->check( true );
		try {
			$login = wp_get_current_user()->user_login;
			Runner::rollback();
			Store::log( 'success', __( 'Undid the last restore: the previous database is back.', 'integrate-google-drive' ) );

			// The database we went back to has its own logins: keep this admin signed in
			clean_user_cache( get_current_user_id() );
			$user = get_user_by( 'login', $login );
			if ( $user && user_can( $user, 'manage_options' ) ) {
				wp_set_current_user( $user->ID );
				wp_set_auth_cookie( $user->ID, false );
			}
			wp_send_json_success( [ 'reload' => true ] );
		} catch ( \Exception $e ) {
			$this->fail( $e );
		}
	}

	public function ajax_discard() {
		$this->check( true );
		Runner::discard_rollback();
		Store::log( 'info', __( 'Removed the copy of the database from before the restore.', 'integrate-google-drive' ) );
		wp_send_json_success( $this->status() );
	}

	public function ajax_clear_log() {
		$this->check();
		delete_option( Store::LOG );
		wp_send_json_success( $this->status() );
	}

	public function ajax_save() {
		$this->check( true );
		$input = json_decode( wp_unslash( $_POST['settings'] ?? '' ), true );
		if ( ! is_array( $input ) ) {
			wp_send_json_error( [ 'message' => __( 'Nothing to save.', 'integrate-google-drive' ) ] );
		}

		$s = array_merge( Store::settings(), self::sanitize( $input ) );
		if ( ! self::pro() ) {
			// Schedules are PRO: they can be set up, but not turned on
			$s['schedules'] = array_map( function ( $sc ) {
				return array_merge( $sc, [ 'on' => false ] );
			}, (array) $s['schedules'] );
		}
		Store::save_settings( $s );
		self::plan( true );
		self::sync_events();

		wp_send_json_success( array_merge( $this->status(), [ 'settings' => $s ] ) );
	}

	public static function sanitize( $in ) {
		$out = [];

		if ( isset( $in['accountId'] ) ) {
			$out['accountId'] = sanitize_text_field( $in['accountId'] );
		}
		if ( array_key_exists( 'folder', $in ) ) {
			$f             = $in['folder'];
			$out['folder'] = is_array( $f ) && ! empty( $f['id'] ) ? [ 'id' => sanitize_text_field( $f['id'] ), 'name' => sanitize_text_field( $f['name'] ?? '' ), 'accountId' => sanitize_text_field( $f['accountId'] ?? '' ) ] : null;
		}
		if ( isset( $in['schedules'] ) && is_array( $in['schedules'] ) ) {
			$out['schedules'] = [];
			foreach ( array_slice( $in['schedules'], 0, 10 ) as $sc ) {
				$out['schedules'][] = [
					'id'    => sanitize_key( $sc['id'] ?? wp_generate_password( 6, false ) ),
					'name'  => sanitize_text_field( $sc['name'] ?? '' ),
					'parts' => in_array( $sc['parts'] ?? '', [ 'full', 'database', 'files' ], true ) ? $sc['parts'] : 'full',
					'every' => in_array( $sc['every'] ?? '', [ 'hourly', '6h', '12h', 'daily', 'weekly', 'monthly' ], true ) ? $sc['every'] : 'daily',
					'at'    => preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $sc['at'] ?? '' ) ? $sc['at'] : '03:00',
					'day'   => max( 0, min( 28, (int) ( $sc['day'] ?? 0 ) ) ),
					'on'    => ! empty( $sc['on'] ),
				];
			}
		}
		if ( isset( $in['keepMode'] ) ) {
			$out['keepMode'] = 'calendar' === $in['keepMode'] ? 'calendar' : 'latest';
		}
		foreach ( [ 'keepLatest' => [ 1, 999 ], 'keepDaily' => [ 0, 365 ], 'keepWeekly' => [ 0, 104 ], 'keepMonthly' => [ 0, 120 ], 'spaceLimit' => [ 0, 100000 ], 'skipLarger' => [ 0, 1048576 ], 'partSize' => [ 50, 4096 ] ] as $k => [ $min, $max ] ) {
			if ( isset( $in[ $k ] ) ) {
				$out[ $k ] = max( $min, min( $max, (int) $in[ $k ] ) );
			}
		}
		if ( isset( $in['excludes'] ) && is_array( $in['excludes'] ) ) {
			$out['excludes'] = array_values( array_unique( array_filter( array_map( function ( $e ) {
				return trim( str_replace( [ '\\', '..' ], [ '/', '' ], sanitize_text_field( $e ) ), '/ ' );
			}, array_slice( $in['excludes'], 0, 200 ) ) ) ) );
		}
		// Big files the user chose to keep in backups: they are no longer listed as files to review
		if ( isset( $in['keepBig'] ) && is_array( $in['keepBig'] ) ) {
			$out['keepBig'] = array_values( array_unique( array_filter( array_map( function ( $e ) {
				return trim( str_replace( [ '\\', '..' ], [ '/', '' ], sanitize_text_field( $e ) ), '/ ' );
			}, array_slice( $in['keepBig'], 0, 200 ) ) ) ) );
		}
		if ( isset( $in['emailWhen'] ) ) {
			$out['emailWhen'] = in_array( $in['emailWhen'], [ 'all', 'failure', 'never' ], true ) ? $in['emailWhen'] : 'failure';
		}
		if ( isset( $in['emailTo'] ) ) {
			$out['emailTo'] = implode( ', ', array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $in['emailTo'] ) ) ) ) );
		}
		if ( isset( $in['weeklyCheck'] ) ) {
			$out['weeklyCheck'] = ! empty( $in['weeklyCheck'] );
		}

		return $out;
	}

	/* ------------------------------------------------------------------
	 * AJAX: during and right after a restore (the login may change)
	 * ------------------------------------------------------------------ */

	private static function watch_ok( $token ) {
		$job = Store::job();
		if ( $job && $token && hash_equals( $job['watch'], $token ) ) {
			return $job;
		}
		$last = get_option( Store::LAST );
		if ( $last && $token && ! empty( $last['watchHash'] ) && hash_equals( $last['watchHash'], wp_hash( $token ) ) ) {
			return $last;
		}

		return null;
	}

	public function ajax_progress() {
		$token = sanitize_text_field( wp_unslash( $_POST['watch'] ?? '' ) );
		$job   = self::watch_ok( $token );
		if ( ! $job ) {
			wp_send_json_error( [ 'message' => 'gone' ], 404 );
		}

		if ( isset( $job['key'] ) ) {
			// Still running: keep it moving if nothing else is
			if ( time() - ( $job['updated'] ?? 0 ) > 30 && ( $job['retryAt'] ?? 0 ) <= time() ) {
				Runner::work( 12 );
				if ( Runner::$worked && Store::job() ) {
					self::kick();
				}
				$job = Store::job() ?: get_option( Store::LAST );
			}
		}

		wp_send_json_success( [ 'job' => isset( $job['key'] ) ? self::public_job( $job ) : $job, 'loggedIn' => is_user_logged_in() ] );
	}

	/** Right after a restore, sign the person who started it back in (the restored database has its own sessions). */
	public function ajax_login() {
		$token = sanitize_text_field( wp_unslash( $_POST['watch'] ?? '' ) );
		$login = get_option( Store::LOGIN );

		if ( ! $login || ! $token || ! hash_equals( $login['hash'], wp_hash( $token ) ) || time() > $login['expires'] ) {
			wp_send_json_error( [ 'message' => __( 'Please log in again.', 'integrate-google-drive' ) ] );
		}

		delete_option( Store::LOGIN );

		$user = get_user_by( 'login', $login['login'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Your user is not in the restored site. Log in with an administrator account from the backup.', 'integrate-google-drive' ) ] );
		}

		wp_set_auth_cookie( $user->ID, false );
		wp_send_json_success( [ 'user' => $user->user_login ] );
	}

	/* ------------------------------------------------------------------
	 * When a job ends
	 * ------------------------------------------------------------------ */

	public function job_closed( $job ) {
		$summary = self::public_job( $job );
		$summary['watchHash'] = wp_hash( $job['watch'] );
		update_option( Store::LAST, $summary, false );

		$settings = Store::settings();
		$kind     = 'backup' === $job['kind'] ? __( 'Backup', 'integrate-google-drive' ) : __( 'Restore', 'integrate-google-drive' );

		if ( 'done' === $job['status'] ) {
			if ( 'backup' === $job['kind'] ) {
				$files = (int) $job['stats']['files'];
				Store::log( 'success', sprintf( _n( 'Backup “%1$s” complete (%2$s, %3$s file, checked in Google Drive).', 'Backup “%1$s” complete (%2$s, %3$s files, checked in Google Drive).', $files, 'integrate-google-drive' ), $job['label'], size_format( $job['size'] ?? 0 ), number_format_i18n( $files ) ), [ 'backup' => $job['id'] ] );
				self::retention();
			} else {
				Store::log( 'success', sprintf( __( 'Restored “%s”.', 'integrate-google-drive' ), $job['label'] ) );
				update_option( Store::LOGIN, [ 'hash' => wp_hash( $job['watch'] ), 'login' => $job['login'], 'expires' => time() + 1800 ], false );
				update_option( 'igd_backup_flush', 1, false );
				// The restored cron list is the backup's; this site's schedules are kept, so line the events up again
				if ( ! empty( $job['swapped'] ) ) {
					wp_clear_scheduled_hook( self::CRON );
					wp_schedule_event( time() + 300, 'igd_five_minutes', self::CRON );
				}
				self::sync_events();
			}
		} elseif ( 'failed' === $job['status'] ) {
			Store::log( 'error', sprintf( __( '%1$s failed: %2$s', 'integrate-google-drive' ), $kind, $job['error'] ?? '' ), [ 'backup' => $job['id'] ] );
		} elseif ( 'cancelled' === $job['status'] ) {
			Store::log( 'info', sprintf( __( '%s cancelled.', 'integrate-google-drive' ), $kind ) );
		}

		// E-mail
		$send = 'all' === $settings['emailWhen'] ? in_array( $job['status'], [ 'done', 'failed' ], true ) : ( 'failure' === $settings['emailWhen'] && 'failed' === $job['status'] );
		if ( $send && $settings['emailTo'] ) {
			Email::job( $job, $settings );
		}
	}

	public function after_restore() {
		if ( get_option( 'igd_backup_flush' ) && current_user_can( 'manage_options' ) ) {
			delete_option( 'igd_backup_flush' );
			flush_rewrite_rules( true );
		}
	}

	/**
	 * Keep the newest automatic backup of each of the last N days, weeks and months, and stay under the
	 * space limit. Manual and locked backups are never removed. A backup is only removed after a newer one
	 * completed and was checked.
	 */
	/**
	 * Remove old scheduled backups. Each schedule is counted on its own, so a frequent database
	 * schedule never pushes out the full-site backups. Manual and kept-forever backups stay.
	 * Removed backups go to the Google Drive bin (Google empties it after 30 days).
	 */
	public static function retention() {
		if ( ! self::pro() ) {
			return;
		}

		$s    = Store::settings();
		$all  = Store::index();
		$auto = array_values( array_filter( $all, function ( $b ) {
			return 'complete' === $b['status'] && 0 === strpos( $b['trigger'] ?? '', 'schedule' ) && empty( $b['locked'] );
		} ) );

		usort( $auto, function ( $a, $b ) {
			return $b['created'] <=> $a['created'];
		} );

		// Newest first, per schedule
		$groups = [];
		foreach ( $auto as $b ) {
			$groups[ $b['trigger'] ][] = $b;
		}

		$keep = [];
		foreach ( $groups as $list ) {
			$keep[ $list[0]['id'] ] = true; // the newest of each schedule always stays

			if ( 'calendar' === ( $s['keepMode'] ?? 'latest' ) ) {
				foreach ( [ [ 'Y-m-d', (int) $s['keepDaily'] ], [ 'o-W', (int) $s['keepWeekly'] ], [ 'Y-m', (int) $s['keepMonthly'] ] ] as [ $fmt, $limit ] ) {
					$seen = [];
					foreach ( $list as $b ) {
						$k = wp_date( $fmt, $b['created'] );
						if ( isset( $seen[ $k ] ) ) {
							continue;
						}
						if ( count( $seen ) >= $limit ) {
							break;
						}
						$seen[ $k ]       = true;
						$keep[ $b['id'] ] = true;
					}
				}
			} else {
				foreach ( array_slice( $list, 0, max( 1, (int) ( $s['keepLatest'] ?? 3 ) ) ) as $b ) {
					$keep[ $b['id'] ] = true;
				}
			}
		}

		$remove = array_values( array_filter( $auto, function ( $b ) use ( $keep ) {
			return empty( $keep[ $b['id'] ] );
		} ) );

		// Space limit over all backups in the list: drop the oldest scheduled ones first
		if ( (int) $s['spaceLimit'] > 0 ) {
			$limit   = (int) $s['spaceLimit'] * 1073741824;
			$gone    = array_column( $remove, 'id' );
			$total   = array_sum( array_column( array_filter( $all, function ( $b ) use ( $gone ) {
				return ! in_array( $b['id'], $gone, true );
			} ), 'size' ) );
			$newest  = array_map( function ( $list ) {
				return $list[0]['id'];
			}, $groups );
			foreach ( array_reverse( $auto ) as $b ) {
				if ( $total <= $limit ) {
					break;
				}
				if ( in_array( $b['id'], $newest, true ) || in_array( $b['id'], $gone, true ) ) {
					continue;
				}
				$remove[] = $b;
				$gone[]   = $b['id'];
				$total   -= $b['size'];
			}
		}

		foreach ( $remove as $b ) {
			try {
				if ( ! empty( $b['folderId'] ) ) {
					Drive::make( $b['accountId'] )->trash( $b['folderId'] );
				}
				Store::remove_backup( $b['id'] );
				Store::log( 'info', sprintf( __( 'Moved old backup “%s” to the Google Drive bin (retention rules).', 'integrate-google-drive' ), $b['label'] ) );
			} catch ( \Exception $e ) {
				Store::log( 'warning', sprintf( __( 'Could not remove old backup “%1$s”: %2$s', 'integrate-google-drive' ), $b['label'], $e->getMessage() ) );
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Schedules
	 * ------------------------------------------------------------------ */

	public function cron_schedules( $schedules ) {
		$schedules['igd_five_minutes'] = [ 'interval' => 300, 'display' => __( 'Every 5 minutes', 'integrate-google-drive' ) ];

		return $schedules;
	}

	public function schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 60, 'igd_five_minutes', self::CRON );
		}
	}

	/** Next run of a schedule after $from, in the site's time zone. */
	public static function next_run( $sc, $from ) {
		$tz = wp_timezone();
		[ $h, $m ] = array_map( 'intval', explode( ':', $sc['at'] ) );
		$now = ( new \DateTimeImmutable( '@' . $from ) )->setTimezone( $tz );

		$hours = [ 'hourly' => 1, '6h' => 6, '12h' => 12 ];
		if ( isset( $hours[ $sc['every'] ] ) ) {
			$step = $hours[ $sc['every'] ];
			$t    = $now->setTime( 'hourly' === $sc['every'] ? 0 : $h, $m )->modify( '-1 day' );
			while ( $t->getTimestamp() <= $from ) {
				$t = $t->modify( "+$step hours" );
			}

			return $t->getTimestamp();
		}

		$t = $now->setTime( $h, $m );
		if ( 'weekly' === $sc['every'] ) {
			$t = $t->modify( '-' . ( ( (int) $t->format( 'w' ) - (int) $sc['day'] + 7 ) % 7 ) . ' days' );
			while ( $t->getTimestamp() <= $from ) {
				$t = $t->modify( '+7 days' );
			}
		} elseif ( 'monthly' === $sc['every'] ) {
			$day = max( 1, (int) $sc['day'] );
			$t   = $t->setDate( (int) $t->format( 'Y' ), (int) $t->format( 'm' ), $day );
			while ( $t->getTimestamp() <= $from ) {
				$t = $t->setDate( (int) $t->format( 'Y' ), (int) $t->format( 'm' ) + 1, $day );
			}
		} else {
			while ( $t->getTimestamp() <= $from ) {
				$t = $t->modify( '+1 day' );
			}
		}

		return $t->getTimestamp();
	}

	/** Work out when each schedule runs next. */
	public static function plan( $reset = false ) {
		$next = $reset ? [] : (array) get_option( Store::NEXT, [] );
		$out  = [];
		foreach ( Store::settings()['schedules'] as $sc ) {
			if ( empty( $sc['on'] ) || ! self::pro() ) {
				continue;
			}
			$out[ $sc['id'] ] = ! empty( $next[ $sc['id'] ] ) ? (int) $next[ $sc['id'] ] : self::next_run( $sc, time() );
		}
		update_option( Store::NEXT, $out, false );

		return $out;
	}

	/** Keep one cron event per active schedule, at its next run time; remove the rest. */
	public static function sync_events() {
		$next = self::plan();

		// Events of schedules that are off or gone, or at an old time
		foreach ( (array) _get_cron_array() as $ts => $hooks ) {
			foreach ( $hooks[ self::SCHEDULE_HOOK ] ?? [] as $event ) {
				$id = $event['args'][0] ?? '';
				if ( ! isset( $next[ $id ] ) || (int) $ts !== (int) $next[ $id ] ) {
					wp_unschedule_event( $ts, self::SCHEDULE_HOOK, $event['args'] );
				}
			}
		}

		foreach ( $next as $id => $ts ) {
			if ( ! wp_next_scheduled( self::SCHEDULE_HOOK, [ $id ] ) ) {
				wp_schedule_single_event( max( time() + 1, (int) $ts ), self::SCHEDULE_HOOK, [ $id ] );
			}
		}
	}

	/** A schedule's event fired (on time, or run by hand from a cron tool). */
	public function run_schedule( $id = '' ) {
		$sc = null;
		foreach ( Store::settings()['schedules'] as $s ) {
			if ( $s['id'] === $id ) {
				$sc = $s;
			}
		}
		if ( ! $sc || empty( $sc['on'] ) || ! self::pro() ) {
			self::sync_events();

			return;
		}

		// Already started for this run (by the safety net in the same cron pass)
		$job = Store::job();
		if ( $job && ( $job['trigger'] ?? '' ) === 'schedule:' . $sc['id'] ) {
			return;
		}

		self::start_schedule( $sc );
	}

	/** Start a schedule's backup and move it to its next time. */
	protected static function start_schedule( $sc ) {
		$next              = self::plan();
		$next[ $sc['id'] ] = self::next_run( $sc, time() );
		update_option( Store::NEXT, $next, false );

		if ( Store::job() ) {
			// Another backup or restore is running: this run is skipped, not doubled
			Store::log( 'warning', sprintf( __( 'Scheduled backup “%s” skipped: another backup or restore was running.', 'integrate-google-drive' ), $sc['name'] ) );
		} else {
			$parts = 'database' === $sc['parts'] ? [ 'database' ] : ( 'files' === $sc['parts'] ? [ 'plugins', 'themes', 'uploads', 'others' ] : Runner::CATS );
			try {
				Runner::start_backup( [ 'parts' => $parts, 'trigger' => 'schedule:' . $sc['id'] ] );
				self::kick();
			} catch ( \Exception $e ) {
				Store::log( 'error', sprintf( __( 'Scheduled backup “%1$s” could not start: %2$s', 'integrate-google-drive' ), $sc['name'], $e->getMessage() ) );
			}
		}

		self::sync_events();
	}

	public function cron() {
		// A stalled job first
		if ( Store::job() ) {
			$this->run_from_cron();

			return;
		}

		$settings = Store::settings();
		$next     = self::plan();

		// Safety net: a schedule whose own event was missed (cron off for a while, events lost)
		foreach ( $settings['schedules'] as $sc ) {
			if ( empty( $sc['on'] ) || empty( $next[ $sc['id'] ] ) || $next[ $sc['id'] ] > time() - 60 ) {
				continue;
			}

			self::start_schedule( $sc );

			return; // one at a time
		}

		self::sync_events();

		// Weekly check of the newest backup
		if ( ! empty( $settings['weeklyCheck'] ) && time() - (int) get_option( Store::CHECKED, 0 ) > WEEK_IN_SECONDS ) {
			update_option( Store::CHECKED, time(), false );
			foreach ( Store::index() as $b ) {
				if ( 'complete' === $b['status'] && ! empty( $b['manifestId'] ) ) {
					try {
						$ok = self::check_backup( $b );
						if ( true !== $ok && $settings['emailTo'] && 'never' !== $settings['emailWhen'] ) {
							Email::check_failed( $b, $ok, $settings );
						}
					} catch ( \Exception $e ) {
						Store::log( 'warning', sprintf( __( 'Weekly check could not run: %s', 'integrate-google-drive' ), $e->getMessage() ) );
					}
					break;
				}
			}
		}

		// The pre-restore copy of the database is removed after a week
		$rb = get_option( Store::ROLLBACK );
		if ( $rb && time() - (int) $rb['created'] > WEEK_IN_SECONDS ) {
			Runner::discard_rollback();
			Store::log( 'info', __( 'Removed the copy of the database from before the last restore (kept for a week).', 'integrate-google-drive' ) );
		}
	}
}
