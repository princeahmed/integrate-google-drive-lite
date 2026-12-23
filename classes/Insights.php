<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Insights (was "Statistics"): what people do with your Drive files on this site.
 *
 * Reads the activity log written by ActivityLog::insert_log() and serves the Insights admin page.
 */
class Insights {

	private static $instance = null;

	/** Event groups shown in the UI => log types stored in the table. */
	const GROUPS = [
		'views'     => [ 'preview' ],
		'downloads' => [ 'download' ],
		'plays'     => [ 'stream' ],
		'uploads'   => [ 'upload' ],
		'searches'  => [ 'search' ],
		'shares'    => [ 'shared' ],
		'changes'   => [ 'create', 'folder', 'move', 'rename', 'description', 'copy', 'delete' ],
	];

	const DB_VERSION = 2;

	private $table;

	private function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'integrate_google_drive_logs';

		add_filter( 'igd_admin_menu_pages', [ $this, 'menu' ], 9 );
		add_filter( 'igd_localize_data', [ $this, 'localize' ], 20, 2 );
		add_action( 'admin_init', [ $this, 'maybe_upgrade' ] );

		// Daily clean-up of old activity
		add_action( 'igd_insights_cleanup', [ $this, 'cleanup' ] );
		add_action( 'admin_init', [ $this, 'schedule_cleanup' ] );

		foreach ( [ 'overview', 'files', 'file', 'people', 'person', 'activity', 'usage', 'save_settings', 'clear', 'test_email', 'preview_email' ] as $action ) {
			add_action( 'wp_ajax_igd_in_' . $action, [ $this, 'ajax_' . $action ] );
		}

		add_action( 'wp_ajax_igd_in_export', [ $this, 'export' ] );

		// Scheduled email report
		add_filter( 'cron_schedules', [ $this, 'cron_schedules' ] );
		add_action( 'admin_init', [ $this, 'schedule_report' ] );
		foreach ( self::REPORT_FREQUENCIES as $frequency ) {
			add_action( "igd_{$frequency}_report", [ $this, 'run_scheduled_report' ] );
		}
	}

	const REPORT_FREQUENCIES = [ 'daily', 'weekly', 'monthly' ];

	public function cron_schedules( $schedules ) {
		if ( empty( $schedules['monthly'] ) ) {
			$schedules['monthly'] = [
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => __( 'Once Monthly', 'integrate-google-drive' ),
			];
		}

		return $schedules;
	}

	private static function report_enabled() {
		return self::is_pro() && self::setting( 'enableStatistics' ) && self::setting( 'emailReport' );
	}

	/**
	 * Keep exactly one report event scheduled: the chosen frequency, next at 9:00 site time.
	 */
	public function schedule_report() {
		$frequency = self::report_enabled() ? self::setting( 'emailReportFrequency' ) : '';
		$frequency = in_array( $frequency, self::REPORT_FREQUENCIES, true ) ? $frequency : ( self::report_enabled() ? 'weekly' : '' );

		foreach ( self::REPORT_FREQUENCIES as $other ) {
			if ( $other !== $frequency && wp_next_scheduled( "igd_{$other}_report" ) ) {
				wp_clear_scheduled_hook( "igd_{$other}_report" );
			}
		}

		if ( ! $frequency || wp_next_scheduled( "igd_{$frequency}_report" ) ) {
			return;
		}

		$now  = current_time( 'timestamp' );
		$next = [
			'daily'   => strtotime( 'tomorrow 9AM', $now ),
			'weekly'  => strtotime( 'next monday 9AM', $now ),
			'monthly' => strtotime( 'first day of next month 9AM', $now ),
		][ $frequency ];

		// current_time() is site time; cron runs on UTC timestamps
		$next -= (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );

		wp_schedule_event( $next, $frequency, "igd_{$frequency}_report" );
	}

	public function run_scheduled_report() {
		if ( ! self::report_enabled() ) {
			foreach ( self::REPORT_FREQUENCIES as $frequency ) {
				wp_clear_scheduled_hook( "igd_{$frequency}_report" );
			}

			return;
		}

		$this->send_report( self::setting( 'emailReportFrequency' ) );
	}

	/* ------------------------------------------------------------------
	 * Setup
	 * ------------------------------------------------------------------ */

	public function menu( $pages ) {
		$pages['statistics'] = [
			'view'          => [ __CLASS__, 'view' ],
			'title'         => __( 'Analytics - Integrate Google Drive', 'integrate-google-drive' ),
			'submenu_title' => __( 'Analytics', 'integrate-google-drive' ),
		];

		return $pages;
	}

	public static function view() {
		echo '<div id="igd-statistics" class="igd-statistics"></div>';
	}

	public static function is_pro() {
		return function_exists( 'igd_fs' ) && igd_fs()->can_use_premium_code();
	}

	/**
	 * Add the visitor id and search result columns, plus indexes for the range queries.
	 */
	public function maybe_upgrade() {
		if ( (int) get_option( 'igd_logs_db', 1 ) >= self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table ) ) !== $this->table ) {
			return;
		}

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$this->table}`", 0 );

		if ( ! in_array( 'visitor', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE `{$this->table}` ADD `visitor` VARCHAR(40) NULL DEFAULT NULL" );
		}
		if ( ! in_array( 'meta', $columns, true ) ) {
			$wpdb->query( "ALTER TABLE `{$this->table}` ADD `meta` VARCHAR(191) NULL DEFAULT NULL" );
		}

		$indexes = wp_list_pluck( (array) $wpdb->get_results( "SHOW INDEX FROM `{$this->table}`", ARRAY_A ), 'Key_name' );
		if ( ! in_array( 'igd_created', $indexes, true ) ) {
			$wpdb->query( "ALTER TABLE `{$this->table}` ADD INDEX `igd_created` (`created_at`)" );
		}
		if ( ! in_array( 'igd_type_created', $indexes, true ) ) {
			$wpdb->query( "ALTER TABLE `{$this->table}` ADD INDEX `igd_type_created` (`type`(32), `created_at`)" );
		}

		update_option( 'igd_logs_db', self::DB_VERSION );
	}

	public function schedule_cleanup() {
		$days = (int) self::setting( 'statsRetention' );

		if ( $days > 0 && self::is_pro() ) {
			if ( ! wp_next_scheduled( 'igd_insights_cleanup' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'igd_insights_cleanup' );
			}
		} elseif ( wp_next_scheduled( 'igd_insights_cleanup' ) ) {
			wp_clear_scheduled_hook( 'igd_insights_cleanup' );
		}
	}

	public function cleanup() {
		$days = (int) self::setting( 'statsRetention' );
		if ( $days <= 0 ) {
			return;
		}

		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS );

		// Delete in batches to keep each query short
		do {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$this->table}` WHERE created_at < %s LIMIT 5000", $before ) );
		} while ( $deleted >= 5000 );
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function defaults() {
		return [
			'enableStatistics'      => false,
			'trackEvents'           => array_keys( self::GROUPS ),
			'trackIgnoreAdmins'     => false,
			'trackGuests'           => 'one',
			'statsRetention'        => 0,
			'emailReport'           => false,
			'emailReportFrequency'  => 'weekly',
			'emailReportRecipients' => '%admin_email%',
			'emailReportInclude'    => [ 'kpis', 'files', 'people', 'searches' ],
		];
	}

	public static function setting( $key ) {
		$settings = Settings::all();
		$defaults = self::defaults();

		return array_key_exists( $key, $settings ) ? $settings[ $key ] : ( $defaults[ $key ] ?? null );
	}

	public static function settings() {
		$out = [];
		foreach ( array_keys( self::defaults() ) as $key ) {
			$out[ $key ] = self::setting( $key );
		}
		$out['enableStatistics']  = (bool) $out['enableStatistics'];
		$out['emailReport']       = (bool) $out['emailReport'];
		$out['trackIgnoreAdmins'] = (bool) $out['trackIgnoreAdmins'];
		$out['trackEvents']       = array_values( (array) $out['trackEvents'] );
		$out['emailReportInclude'] = array_values( (array) $out['emailReportInclude'] );
		$out['statsRetention']    = (int) $out['statsRetention'];

		return $out;
	}

	/** Which UI group a stored log type belongs to. */
	public static function group_of( $type ) {
		foreach ( self::GROUPS as $group => $types ) {
			if ( in_array( $type, $types, true ) ) {
				return $group;
			}
		}

		return '';
	}

	/**
	 * Should this event be recorded? Used by ActivityLog::insert_log().
	 */
	public static function should_track( $type ) {
		$group = self::group_of( $type );
		$track = self::setting( 'trackEvents' );

		if ( $group && is_array( $track ) && ! in_array( $group, $track, true ) ) {
			return false;
		}

		if ( self::setting( 'trackIgnoreAdmins' ) && 'changes' !== $group && current_user_can( 'manage_options' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Anonymous id for a visitor without an account (only when "tell visitors apart" is on).
	 * A random id kept in a first-party cookie: no IP address or personal data.
	 */
	public static function visitor_id() {
		if ( is_user_logged_in() || 'each' !== self::setting( 'trackGuests' ) ) {
			return null;
		}

		$id = isset( $_COOKIE['igd_vid'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) $_COOKIE['igd_vid'] ) : '';

		if ( strlen( $id ) !== 32 ) {
			$id = bin2hex( random_bytes( 16 ) );

			if ( ! headers_sent() ) {
				setcookie( 'igd_vid', $id, [
					'expires'  => time() + YEAR_IN_SECONDS,
					'path'     => COOKIEPATH ?: '/',
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				] );
			}
			$_COOKIE['igd_vid'] = $id;
		}

		return $id;
	}

	public function ajax_save_settings() {
		$this->guard( false );

		$posted   = json_decode( wp_unslash( $_POST['settings'] ?? '' ), true );
		$settings = Settings::all();
		$before   = $settings;

		if ( ! is_array( $posted ) ) {
			wp_send_json_error( __( 'Nothing to save.', 'integrate-google-drive' ) );
		}

		foreach ( $posted as $key => $value ) {
			switch ( $key ) {
				case 'enableStatistics':
				case 'emailReport':
				case 'trackIgnoreAdmins':
					$settings[ $key ] = (bool) $value;
					break;
				case 'trackEvents':
					$settings[ $key ] = array_values( array_intersect( array_keys( self::GROUPS ), (array) $value ) );
					break;
				case 'emailReportInclude':
					$settings[ $key ] = array_values( array_intersect( [ 'kpis', 'files', 'people', 'searches', 'pages' ], (array) $value ) );
					break;
				case 'trackGuests':
					$settings[ $key ] = 'each' === $value ? 'each' : 'one';
					break;
				case 'statsRetention':
					$settings[ $key ] = in_array( (int) $value, [ 0, 30, 90, 180, 365 ], true ) ? (int) $value : 0;
					break;
				case 'emailReportFrequency':
					$settings[ $key ] = in_array( $value, [ 'daily', 'weekly', 'monthly' ], true ) ? $value : 'weekly';
					break;
				case 'emailReportRecipients':
					$settings[ $key ] = sanitize_text_field( $value );
					break;
			}
		}

		// Re-plan the report when its schedule changes
		if ( isset( $posted['emailReportFrequency'] ) || isset( $posted['emailReport'] ) || isset( $posted['enableStatistics'] ) ) {
			wp_clear_scheduled_hook( 'igd_daily_report' );
			wp_clear_scheduled_hook( 'igd_weekly_report' );
			wp_clear_scheduled_hook( 'igd_monthly_report' );
		}

		Settings::update_from( $before, $settings );

		wp_send_json_success( self::settings() );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * @param bool $needs_pro Reading data needs PRO; settings can be saved either way.
	 */
	protected function guard( $needs_pro = true ) {
		Ajax::instance()->check_nonce();

		if ( ! Helpers::user_can_access( 'statistics' ) ) {
			wp_send_json_error( __( 'You do not have permission to view analytics.', 'integrate-google-drive' ) );
		}

		if ( $needs_pro && ! self::is_pro() ) {
			wp_send_json_error( __( 'Analytics is a PRO feature.', 'integrate-google-drive' ) );
		}
	}

	/**
	 * Requested range in site time, plus the period before it.
	 */
	protected function range() {
		$tz    = wp_timezone();
		$today = new \DateTimeImmutable( 'today', $tz );

		$start = sanitize_text_field( $_REQUEST['start'] ?? '' );
		$end   = sanitize_text_field( $_REQUEST['end'] ?? '' );

		$s = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start, $tz ) ?: $today->modify( '-29 days' );
		$e = \DateTimeImmutable::createFromFormat( '!Y-m-d', $end, $tz ) ?: $today;

		if ( $e < $s ) {
			[ $s, $e ] = [ $e, $s ];
		}

		$days = (int) $s->diff( $e )->days + 1;
		$ps   = $s->modify( '-' . $days . ' days' );
		$pe   = $s->modify( '-1 day' );

		return [
			'start'     => $s->format( 'Y-m-d 00:00:00' ),
			'end'       => $e->format( 'Y-m-d 23:59:59' ),
			'prevStart' => $ps->format( 'Y-m-d 00:00:00' ),
			'prevEnd'   => $pe->format( 'Y-m-d 23:59:59' ),
			'days'      => $days,
			's'         => $s,
			'e'         => $e,
			'ps'        => $ps,
		];
	}

	protected static function in_list( $values ) {
		global $wpdb;

		return implode( ',', array_map( static function ( $v ) use ( $wpdb ) {
			return $wpdb->prepare( '%s', $v );
		}, $values ) );
	}

	/** SQL list of every non-admin-change log type. */
	protected static function usage_types() {
		$types = [];
		foreach ( self::GROUPS as $group => $list ) {
			if ( 'changes' !== $group ) {
				$types = array_merge( $types, $list );
			}
		}

		return self::in_list( $types );
	}

	protected static function file_kind( $mime, $name = '' ) {
		$mime = (string) $mime;
		$ext  = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );

		if ( false !== strpos( $mime, 'pdf' ) || 'pdf' === $ext ) {
			return 'pdf';
		}
		if ( 0 === strpos( $mime, 'image/' ) ) {
			return 'image';
		}
		if ( 0 === strpos( $mime, 'video/' ) ) {
			return 'video';
		}
		if ( 0 === strpos( $mime, 'audio/' ) ) {
			return 'audio';
		}
		if ( preg_match( '/spreadsheet|excel|csv/', $mime ) || in_array( $ext, [ 'xls', 'xlsx', 'csv', 'ods' ], true ) ) {
			return 'sheet';
		}
		if ( preg_match( '/presentation|powerpoint/', $mime ) || in_array( $ext, [ 'ppt', 'pptx', 'key' ], true ) ) {
			return 'slides';
		}
		if ( preg_match( '/zip|compressed|rar|tar|7z/', $mime ) || in_array( $ext, [ 'zip', 'rar', '7z', 'gz', 'tar' ], true ) ) {
			return 'archive';
		}
		if ( preg_match( '/document|msword|text|rtf/', $mime ) || in_array( $ext, [ 'doc', 'docx', 'txt', 'rtf', 'odt' ], true ) ) {
			return 'doc';
		}
		if ( false !== strpos( $mime, 'folder' ) ) {
			return 'folder';
		}

		return 'other';
	}

	/** SQL condition for a file kind filter. */
	protected static function kind_sql( $kind ) {
		$map = [
			'pdf'     => "(file_type LIKE '%pdf%' OR file_name LIKE '%.pdf')",
			'image'   => "file_type LIKE 'image/%'",
			'video'   => "file_type LIKE 'video/%'",
			'audio'   => "file_type LIKE 'audio/%'",
			'doc'     => "(file_type LIKE '%document%' OR file_type LIKE '%msword%' OR file_type LIKE 'text/%')",
			'sheet'   => "(file_type LIKE '%spreadsheet%' OR file_type LIKE '%excel%' OR file_type LIKE '%csv%')",
			'archive' => "(file_type LIKE '%zip%' OR file_type LIKE '%compressed%' OR file_type LIKE '%rar%')",
		];

		return $map[ $kind ] ?? '';
	}

	protected static $users = [];

	protected static function person( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return [ 'id' => 0, 'name' => __( 'Guests', 'integrate-google-drive' ), 'email' => '', 'role' => '', 'guest' => true, 'avatar' => '' ];
		}

		if ( ! isset( self::$users[ $user_id ] ) ) {
			$user = get_userdata( $user_id );

			if ( ! $user ) {
				self::$users[ $user_id ] = [ 'id' => $user_id, 'name' => __( 'Deleted user', 'integrate-google-drive' ), 'email' => '', 'role' => '', 'guest' => false, 'avatar' => '' ];
			} else {
				global $wp_roles;
				$role      = $user->roles[0] ?? '';
				$role_name = $role && isset( $wp_roles->role_names[ $role ] ) ? translate_user_role( $wp_roles->role_names[ $role ] ) : '';

				self::$users[ $user_id ] = [
					'id'     => $user_id,
					'name'   => $user->display_name ?: $user->user_login,
					'email'  => $user->user_email,
					'role'   => $role_name,
					'guest'  => false,
					'avatar' => get_avatar_url( $user_id, [ 'size' => 64, 'default' => '404' ] ),
					'edit'   => get_edit_user_link( $user_id ),
				];
			}
		}

		return self::$users[ $user_id ];
	}

	protected static $pages = [];

	/** A readable page name for a logged referer URL. */
	protected static function page_info( $url ) {
		$url = (string) $url;

		if ( '' === $url ) {
			return [ 'key' => '', 'title' => __( 'Unknown page', 'integrate-google-drive' ), 'url' => '' ];
		}

		$parts = wp_parse_url( $url );
		$path  = $parts['path'] ?? '/';
		$query = [];
		parse_str( $parts['query'] ?? '', $query );

		// Admin screens
		if ( false !== strpos( $path, '/wp-admin' ) ) {
			$page = isset( $query['page'] ) ? sanitize_key( $query['page'] ) : '';
			$key  = 'admin:' . ( $page ?: basename( $path ) );

			if ( ! isset( self::$pages[ $key ] ) ) {
				$labels = [
					'integrate-google-drive'                  => __( 'File Browser (admin)', 'integrate-google-drive' ),
					'integrate-google-drive-shortcode-builder' => __( 'Module Builder (admin)', 'integrate-google-drive' ),
					'integrate-google-drive-modules'           => __( 'Module Builder (admin)', 'integrate-google-drive' ),
					'integrate-google-drive-private-files'    => __( 'User Folders (admin)', 'integrate-google-drive' ),
					'integrate-google-drive-user-folders'      => __( 'User Folders (admin)', 'integrate-google-drive' ),
				];
				self::$pages[ $key ] = [ 'key' => $key, 'title' => $labels[ $page ] ?? __( 'WordPress admin', 'integrate-google-drive' ), 'url' => admin_url( $page ? 'admin.php?page=' . $page : '' ) ];
			}

			return self::$pages[ $key ];
		}

		$key = untrailingslashit( $path ) ?: '/';
		if ( isset( $query['p'] ) || isset( $query['page_id'] ) ) {
			$key .= '?id=' . (int) ( $query['p'] ?? $query['page_id'] );
		}

		if ( ! isset( self::$pages[ $key ] ) ) {
			$post_id = url_to_postid( $url );
			$title   = $post_id ? get_the_title( $post_id ) : '';

			if ( ! $title ) {
				$title = '/' === $key ? __( 'Home', 'integrate-google-drive' ) : $key;
			}

			self::$pages[ $key ] = [ 'key' => $key, 'title' => wp_strip_all_tags( $title ), 'url' => $post_id ? get_permalink( $post_id ) : $url ];
		}

		return self::$pages[ $key ];
	}

	protected static $modules = [];

	protected static function module( $id ) {
		$id = (int) $id;

		if ( ! $id ) {
			return null;
		}

		if ( ! array_key_exists( $id, self::$modules ) ) {
			$shortcode = ModuleStore::get_shortcode( $id );
			$types     = [
				'browser'    => __( 'File browser', 'integrate-google-drive' ),
				'uploader'   => __( 'File uploader', 'integrate-google-drive' ),
				'gallery'    => __( 'Gallery', 'integrate-google-drive' ),
				'media'      => __( 'Audio & video player', 'integrate-google-drive' ),
				'search'     => __( 'Drive search', 'integrate-google-drive' ),
				'embed'      => __( 'Embed documents', 'integrate-google-drive' ),
				'slider'     => __( 'Carousel', 'integrate-google-drive' ),
				'list'       => __( 'File List', 'integrate-google-drive' ),
				'review'     => __( 'Client Review', 'integrate-google-drive' ),
				'download'   => __( 'Download links', 'integrate-google-drive' ),
				'view'       => __( 'View links', 'integrate-google-drive' ),
			];

			self::$modules[ $id ] = $shortcode ? [
				'id'    => $id,
				'title' => $shortcode['title'] ?: sprintf( __( 'Module #%d', 'integrate-google-drive' ), $id ),
				'type'  => $types[ $shortcode['type'] ?? '' ] ?? ucfirst( (string) ( $shortcode['type'] ?? '' ) ),
				'edit'  => admin_url( 'admin.php?page=integrate-google-drive-modules&id=' . $id ),
			] : [
				'id'    => $id,
				'title' => sprintf( __( 'Module #%d (deleted)', 'integrate-google-drive' ), $id ),
				'type'  => '',
				'edit'  => '',
			];
		}

		return self::$modules[ $id ];
	}

	/** Bucket size for a range: day, week or month. */
	protected static function unit( $days ) {
		return $days <= 31 ? 'day' : ( $days <= 120 ? 'week' : 'month' );
	}

	/**
	 * Daily counts → series of buckets.
	 *
	 * @param array             $daily ['Y-m-d' => n]
	 * @param \DateTimeImmutable $start
	 * @param int               $days
	 */
	protected static function series( $daily, $start, $days, $unit ) {
		$out  = [];
		$keys = [];

		for ( $i = 0; $i < $days; $i ++ ) {
			$d = $start->modify( "+{$i} days" );

			if ( 'day' === $unit ) {
				$k = $d->format( 'Y-m-d' );
			} elseif ( 'week' === $unit ) {
				$k = $d->modify( '-' . ( (int) $d->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' );
			} else {
				$k = $d->format( 'Y-m-01' );
			}

			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = 0;
				$keys[]    = $k;
			}

			$out[ $k ] += (int) ( $daily[ $d->format( 'Y-m-d' ) ] ?? 0 );
		}

		return array_map( static function ( $k ) use ( $out ) {
			return [ 'date' => $k, 'n' => $out[ $k ] ];
		}, $keys );
	}

	protected static function ago( $mysql ) {
		if ( ! $mysql ) {
			return '';
		}

		$time = strtotime( $mysql );
		$now  = current_time( 'timestamp' );
		$diff = $now - $time;

		if ( $diff < 60 ) {
			return __( 'Just now', 'integrate-google-drive' );
		}
		if ( $diff < DAY_IN_SECONDS ) {
			return sprintf( __( '%s ago', 'integrate-google-drive' ), human_time_diff( $time, $now ) );
		}
		if ( $diff < 2 * DAY_IN_SECONDS ) {
			return __( 'Yesterday', 'integrate-google-drive' );
		}
		if ( $diff < 7 * DAY_IN_SECONDS ) {
			return sprintf( __( '%s ago', 'integrate-google-drive' ), human_time_diff( $time, $now ) );
		}

		return date_i18n( get_option( 'date_format' ), $time );
	}

	/* ------------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------------ */

	/**
	 * Everything the Overview tab and the email report need.
	 */
	public function overview_data( $r, $limit = 5 ) {
		global $wpdb;
		$t     = $this->table;
		$usage = self::usage_types();
		$unit  = self::unit( $r['days'] );

		// Totals now and before
		$totals = [];
		foreach ( [ 'cur' => [ $r['start'], $r['end'] ], 'prev' => [ $r['prevStart'], $r['prevEnd'] ] ] as $key => $span ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, COUNT(*) n FROM `$t` WHERE created_at BETWEEN %s AND %s GROUP BY type", $span[0], $span[1] ), ARRAY_A );
			foreach ( self::GROUPS as $g => $_ ) {
				$totals[ $key ][ $g ] = 0;
			}
			foreach ( $rows as $row ) {
				$g = self::group_of( $row['type'] );
				if ( $g ) {
					$totals[ $key ][ $g ] += (int) $row['n'];
				}
			}
		}

		// Series per group, now and before
		$daily = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(created_at) d, type, COUNT(*) n FROM `$t` WHERE created_at BETWEEN %s AND %s GROUP BY d, type", $r['prevStart'], $r['end'] ), ARRAY_A );
		$byDay = [];
		foreach ( $daily as $row ) {
			$g = self::group_of( $row['type'] );
			if ( $g ) {
				$byDay[ $g ][ $row['d'] ] = ( $byDay[ $g ][ $row['d'] ] ?? 0 ) + (int) $row['n'];
			}
		}

		$series = [];
		foreach ( self::GROUPS as $g => $_ ) {
			$cur  = self::series( $byDay[ $g ] ?? [], $r['s'], $r['days'], $unit );
			$prev = self::series( $byDay[ $g ] ?? [], $r['ps'], $r['days'], $unit );

			$series[ $g ] = [
				'dates' => wp_list_pluck( $cur, 'date' ),
				'cur'   => wp_list_pluck( $cur, 'n' ),
				'prev'  => wp_list_pluck( $prev, 'n' ),
			];
		}

		// Top files by views, downloads and plays
		$top = [];
		foreach ( [ 'views', 'downloads', 'plays' ] as $g ) {
			$types = self::in_list( self::GROUPS[ $g ] );
			$rows  = $wpdb->get_results( $wpdb->prepare(
				"SELECT file_id id, MAX(file_name) name, MAX(file_type) mime, MAX(account_id) account, COUNT(*) n, MAX(created_at) last
				FROM `$t` WHERE type IN ($types) AND created_at BETWEEN %s AND %s AND file_id <> ''
				GROUP BY file_id ORDER BY n DESC LIMIT %d", $r['start'], $r['end'], $limit ), ARRAY_A );

			$top[ $g ] = array_map( static function ( $row ) {
				return [
					'id'      => $row['id'],
					'name'    => $row['name'] ?: $row['id'],
					'kind'    => self::file_kind( $row['mime'], $row['name'] ),
					'account' => $row['account'],
					'n'       => (int) $row['n'],
					'last'    => self::ago( $row['last'] ),
				];
			}, $rows );
		}

		// Most active people
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT IFNULL(user_id, 0) uid, COUNT(*) n, COUNT(DISTINCT visitor) v FROM `$t`
			WHERE type IN ($usage) AND created_at BETWEEN %s AND %s GROUP BY uid ORDER BY n DESC LIMIT %d", $r['start'], $r['end'], $limit + 1 ), ARRAY_A );
		$people = array_map( static function ( $row ) {
			$p      = self::person( $row['uid'] );
			$p['n'] = (int) $row['n'];
			if ( $p['guest'] ) {
				$p['visitors'] = (int) $row['v'];
			}

			return $p;
		}, $rows );

		// Pages (normalised: one row per page, whatever the query string)
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT page, COUNT(*) n FROM `$t` WHERE type IN ($usage) AND created_at BETWEEN %s AND %s GROUP BY page ORDER BY n DESC LIMIT 200", $r['start'], $r['end'] ), ARRAY_A );
		$pages = [];
		foreach ( $rows as $row ) {
			$info = self::page_info( $row['page'] );
			if ( '' === $info['key'] ) {
				continue;
			}
			if ( ! isset( $pages[ $info['key'] ] ) ) {
				$pages[ $info['key'] ] = $info + [ 'n' => 0 ];
			}
			$pages[ $info['key'] ]['n'] += (int) $row['n'];
		}
		usort( $pages, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
		$pages = array_slice( array_values( $pages ), 0, $limit );

		// Modules
		$rows    = $wpdb->get_results( $wpdb->prepare(
			"SELECT shortcode_id id, COUNT(*) n FROM `$t` WHERE type IN ($usage) AND shortcode_id > 0 AND created_at BETWEEN %s AND %s GROUP BY shortcode_id ORDER BY n DESC LIMIT %d", $r['start'], $r['end'], $limit ), ARRAY_A );
		$modules = array_values( array_filter( array_map( static function ( $row ) {
			$m = self::module( $row['id'] );

			return $m ? $m + [ 'n' => (int) $row['n'] ] : null;
		}, $rows ) ) );

		// File types
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT file_type mime, MAX(file_name) name, COUNT(*) n FROM `$t` WHERE type IN ('preview','download','stream','shared','upload') AND created_at BETWEEN %s AND %s GROUP BY file_type", $r['start'], $r['end'] ), ARRAY_A );
		$kinds = [];
		foreach ( $rows as $row ) {
			$k           = self::file_kind( $row['mime'], $row['name'] );
			$kinds[ $k ] = ( $kinds[ $k ] ?? 0 ) + (int) $row['n'];
		}
		arsort( $kinds );
		$types = [];
		foreach ( $kinds as $k => $n ) {
			$types[] = [ 'kind' => $k, 'n' => $n ];
		}

		// Busiest times: Mon..Sun x 0..23
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT WEEKDAY(created_at) dw, HOUR(created_at) h, COUNT(*) n FROM `$t` WHERE type IN ($usage) AND created_at BETWEEN %s AND %s GROUP BY dw, h", $r['start'], $r['end'] ), ARRAY_A );
		$heat = array_fill( 0, 7, array_fill( 0, 24, 0 ) );
		foreach ( $rows as $row ) {
			$heat[ (int) $row['dw'] ][ (int) $row['h'] ] = (int) $row['n'];
		}

		// Searches
		$terms  = $wpdb->get_results( $wpdb->prepare(
			"SELECT file_id term, COUNT(*) n FROM `$t` WHERE type = 'search' AND file_id <> '' AND created_at BETWEEN %s AND %s GROUP BY file_id ORDER BY n DESC LIMIT 8", $r['start'], $r['end'] ), ARRAY_A );
		$misses = $wpdb->get_results( $wpdb->prepare(
			"SELECT file_id term, COUNT(*) n FROM `$t` WHERE type = 'search' AND meta = '0' AND file_id <> '' AND created_at BETWEEN %s AND %s GROUP BY file_id ORDER BY n DESC LIMIT 8", $r['start'], $r['end'] ), ARRAY_A );
		$missTotal = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$t` WHERE type = 'search' AND meta = '0' AND created_at BETWEEN %s AND %s", $r['start'], $r['end'] ) );
		$counted   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$t` WHERE type = 'search' AND meta IS NOT NULL AND created_at BETWEEN %s AND %s", $r['start'], $r['end'] ) );

		$cast = static fn( $rows ) => array_map( static fn( $row ) => [ 'term' => $row['term'], 'n' => (int) $row['n'] ], $rows );

		return [
			'unit'     => $unit,
			'days'     => $r['days'],
			'totals'   => $totals,
			'series'   => $series,
			'top'      => $top,
			'people'   => array_slice( $people, 0, $limit ),
			'pages'    => $pages,
			'modules'  => $modules,
			'types'    => $types,
			'heat'     => $heat,
			'searches' => [
				'terms'        => $cast( $terms ),
				'misses'       => $cast( $misses ),
				'missTotal'    => $missTotal,
				'countsMisses' => $counted > 0, // older searches did not record result counts
			],
		];
	}

	public function ajax_overview() {
		$this->guard();
		wp_send_json_success( $this->overview_data( $this->range() ) );
	}

	/** Files table. */
	public function ajax_files() {
		$this->guard();
		global $wpdb;

		$r      = $this->range();
		$t      = $this->table;
		$sort   = sanitize_key( $_POST['sort'] ?? 'views' );
		$sort   = in_array( $sort, [ 'views', 'downloads', 'plays', 'shares', 'uploads', 'last' ], true ) ? $sort : 'views';
		$kind   = sanitize_key( $_POST['kind'] ?? 'all' );
		$search = trim( sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) ) );
		$page   = max( 1, (int) ( $_POST['page'] ?? 1 ) );
		$per    = 25;

		$where = $wpdb->prepare( "type IN ('preview','download','stream','shared','upload') AND file_id <> '' AND created_at BETWEEN %s AND %s", $r['start'], $r['end'] );
		if ( 'all' !== $kind && self::kind_sql( $kind ) ) {
			$where .= ' AND ' . self::kind_sql( $kind );
		}
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND file_name LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		}

		$order = 'last' === $sort ? 'last' : $sort;
		$limit = sprintf( 'LIMIT %d OFFSET %d', $per, ( $page - 1 ) * $per );
		$rows  = $wpdb->get_results(
			"SELECT file_id id, MAX(file_name) name, MAX(file_type) mime, MAX(account_id) account, MAX(shortcode_id) module,
				SUM(type = 'preview') views, SUM(type = 'download') downloads, SUM(type = 'stream') plays, SUM(type = 'shared') shares, SUM(type = 'upload') uploads, MAX(created_at) last
			FROM `$t` WHERE $where GROUP BY file_id ORDER BY $order DESC, last DESC $limit", ARRAY_A );

		$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT file_id) FROM `$t` WHERE $where" );

		wp_send_json_success( [
			'total' => $total,
			'per'   => $per,
			'page'  => $page,
			'rows'  => array_map( static function ( $row ) {
				$m = self::module( $row['module'] );

				return [
					'id'        => $row['id'],
					'name'      => $row['name'] ?: $row['id'],
					'kind'      => self::file_kind( $row['mime'], $row['name'] ),
					'account'   => $row['account'],
					'module'    => $m['title'] ?? '',
					'views'     => (int) $row['views'],
					'downloads' => (int) $row['downloads'],
					'plays'     => (int) $row['plays'],
					'shares'    => (int) $row['shares'],
					'uploads'   => (int) $row['uploads'],
					'last'      => self::ago( $row['last'] ),
				];
			}, $rows ),
		] );
	}

	/** One file: totals, last-30 bars, who, where and recent events. */
	public function ajax_file() {
		$this->guard();
		global $wpdb;

		$r  = $this->range();
		$t  = $this->table;
		$id = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) );

		if ( '' === $id ) {
			wp_send_json_error( __( 'File not found.', 'integrate-google-drive' ) );
		}

		$base = $wpdb->prepare( 'file_id = %s AND created_at BETWEEN %s AND %s', $id, $r['start'], $r['end'] );

		$info = $wpdb->get_row( $wpdb->prepare( "SELECT MAX(file_name) name, MAX(file_type) mime, MAX(account_id) account, MAX(shortcode_id) module, MAX(created_at) last FROM `$t` WHERE file_id = %s", $id ), ARRAY_A );
		$byType = $wpdb->get_results( "SELECT type, COUNT(*) n FROM `$t` WHERE $base GROUP BY type", ARRAY_A );
		$counts = [ 'views' => 0, 'downloads' => 0, 'plays' => 0, 'shares' => 0, 'uploads' => 0 ];
		foreach ( $byType as $row ) {
			$g = self::group_of( $row['type'] );
			if ( isset( $counts[ $g ] ) ) {
				$counts[ $g ] += (int) $row['n'];
			}
		}

		$daily = $wpdb->get_results( "SELECT DATE(created_at) d, COUNT(*) n FROM `$t` WHERE $base GROUP BY d", ARRAY_A );
		$bars  = self::series( wp_list_pluck( $daily, 'n', 'd' ), $r['s'], $r['days'], self::unit( $r['days'] ) );

		$who = array_map( static function ( $row ) {
			return self::person( $row['uid'] ) + [ 'n' => (int) $row['n'] ];
		}, $wpdb->get_results( "SELECT IFNULL(user_id, 0) uid, COUNT(*) n FROM `$t` WHERE $base GROUP BY uid ORDER BY n DESC LIMIT 5", ARRAY_A ) );

		$where = [];
		$total = 0;
		foreach ( $wpdb->get_results( "SELECT page, COUNT(*) n FROM `$t` WHERE $base GROUP BY page ORDER BY n DESC LIMIT 50", ARRAY_A ) as $row ) {
			$p = self::page_info( $row['page'] );
			if ( '' === $p['key'] ) {
				continue;
			}
			$where[ $p['key'] ] = ( $where[ $p['key'] ] ?? ( $p + [ 'n' => 0 ] ) );
			$where[ $p['key'] ]['n'] += (int) $row['n'];
			$total += (int) $row['n'];
		}
		usort( $where, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
		$where = array_map( static function ( $p ) use ( $total ) {
			$p['pct'] = $total ? round( $p['n'] / $total * 100 ) : 0;

			return $p;
		}, array_slice( $where, 0, 4 ) );

		$recent = array_map( [ $this, 'event' ], $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$t` WHERE file_id = %s ORDER BY created_at DESC LIMIT 6", $id ), ARRAY_A ) );
		$m      = self::module( $info['module'] ?? 0 );

		wp_send_json_success( [
			'id'      => $id,
			'name'    => $info['name'] ?: $id,
			'kind'    => self::file_kind( $info['mime'] ?? '', $info['name'] ?? '' ),
			'module'  => $m['title'] ?? '',
			'last'    => self::ago( $info['last'] ?? '' ),
			'link'    => 'https://drive.google.com/file/d/' . rawurlencode( $id ) . '/view',
			'counts'  => $counts,
			'bars'    => wp_list_pluck( $bars, 'n' ),
			'who'     => $who,
			'where'   => $where,
			'recent'  => $recent,
		] );
	}

	/** People table. */
	public function ajax_people() {
		$this->guard();
		global $wpdb;

		$r      = $this->range();
		$t      = $this->table;
		$usage  = self::usage_types();
		$search = trim( sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) ) );
		$page   = max( 1, (int) ( $_POST['page'] ?? 1 ) );
		$per    = 25;

		$where = $wpdb->prepare( "type IN ($usage) AND created_at BETWEEN %s AND %s", $r['start'], $r['end'] );

		if ( '' !== $search ) {
			$ids   = get_users( [ 'search' => '*' . $search . '*', 'search_columns' => [ 'user_login', 'user_email', 'display_name' ], 'fields' => 'ID', 'number' => 200 ] );
			$where .= $ids ? ' AND user_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' : ' AND 1 = 0';
		}

		$limit = sprintf( 'LIMIT %d OFFSET %d', $per, ( $page - 1 ) * $per );
		$rows  = $wpdb->get_results(
			"SELECT IFNULL(user_id, 0) uid, COUNT(*) total, SUM(type = 'preview') views, SUM(type = 'download') downloads, SUM(type = 'upload') uploads, SUM(type = 'stream') plays,
				COUNT(DISTINCT visitor) visitors, MAX(created_at) last
			FROM `$t` WHERE $where GROUP BY uid ORDER BY total DESC $limit", ARRAY_A );
		$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT IFNULL(user_id, 0)) FROM `$t` WHERE $where" );

		wp_send_json_success( [
			'total' => $total,
			'per'   => $per,
			'page'  => $page,
			'rows'  => array_map( static function ( $row ) {
				return self::person( $row['uid'] ) + [
					'total'     => (int) $row['total'],
					'views'     => (int) $row['views'],
					'downloads' => (int) $row['downloads'],
					'uploads'   => (int) $row['uploads'],
					'plays'     => (int) $row['plays'],
					'visitors'  => (int) $row['visitors'],
					'last'      => self::ago( $row['last'] ),
				];
			}, $rows ),
		] );
	}

	/** One person. */
	public function ajax_person() {
		$this->guard();
		global $wpdb;

		$r     = $this->range();
		$t     = $this->table;
		$uid   = (int) ( $_POST['id'] ?? 0 );
		$usage = self::usage_types();
		$base  = $wpdb->prepare( "IFNULL(user_id, 0) = %d AND type IN ($usage) AND created_at BETWEEN %s AND %s", $uid, $r['start'], $r['end'] );

		$counts = [ 'views' => 0, 'downloads' => 0, 'uploads' => 0, 'plays' => 0, 'searches' => 0, 'shares' => 0 ];
		foreach ( $wpdb->get_results( "SELECT type, COUNT(*) n FROM `$t` WHERE $base GROUP BY type", ARRAY_A ) as $row ) {
			$g = self::group_of( $row['type'] );
			if ( isset( $counts[ $g ] ) ) {
				$counts[ $g ] += (int) $row['n'];
			}
		}

		$daily = $wpdb->get_results( "SELECT DATE(created_at) d, COUNT(*) n FROM `$t` WHERE $base GROUP BY d", ARRAY_A );
		$bars  = self::series( wp_list_pluck( $daily, 'n', 'd' ), $r['s'], $r['days'], self::unit( $r['days'] ) );
		$files = $wpdb->get_results( "SELECT file_id id, MAX(file_name) name, MAX(file_type) mime, COUNT(*) n FROM `$t` WHERE $base AND type <> 'search' AND file_id <> '' GROUP BY file_id ORDER BY n DESC LIMIT 5", ARRAY_A );

		wp_send_json_success( self::person( $uid ) + [
			'counts' => $counts,
			'total'  => array_sum( $counts ),
			'bars'   => wp_list_pluck( $bars, 'n' ),
			'files'  => array_map( static fn( $f ) => [ 'id' => $f['id'], 'name' => $f['name'] ?: $f['id'], 'kind' => self::file_kind( $f['mime'], $f['name'] ), 'n' => (int) $f['n'] ], $files ),
		] );
	}

	/** One log row in the shape the Activity tab uses. */
	public function event( $row ) {
		$group  = self::group_of( $row['type'] );
		$person = self::person( $row['user_id'] ?? 0 );
		$page   = self::page_info( $row['page'] ?? '' );
		$module = self::module( $row['shortcode_id'] ?? 0 );
		$time   = strtotime( $row['created_at'] );

		$verbs = [
			'preview'     => __( 'viewed', 'integrate-google-drive' ),
			'download'    => __( 'downloaded', 'integrate-google-drive' ),
			'stream'      => __( 'played', 'integrate-google-drive' ),
			'upload'      => __( 'uploaded', 'integrate-google-drive' ),
			'search'      => __( 'searched for', 'integrate-google-drive' ),
			'shared'      => __( 'shared', 'integrate-google-drive' ),
			'create'      => __( 'created', 'integrate-google-drive' ),
			'folder'      => __( 'created folder', 'integrate-google-drive' ),
			'move'        => __( 'moved', 'integrate-google-drive' ),
			'rename'      => __( 'renamed', 'integrate-google-drive' ),
			'description' => __( 'edited the description of', 'integrate-google-drive' ),
			'copy'        => __( 'copied', 'integrate-google-drive' ),
			'delete'      => __( 'deleted', 'integrate-google-drive' ),
		];

		$what = 'search' === $row['type'] ? '“' . $row['file_id'] . '”' : ( $row['file_name'] ?: $row['file_id'] );
		if ( $person['guest'] && ! empty( $row['visitor'] ) ) {
			$person['name'] = sprintf( __( 'Visitor %s', 'integrate-google-drive' ), strtoupper( substr( $row['visitor'], 0, 4 ) ) );
		} elseif ( $person['guest'] ) {
			$person['name'] = __( 'A guest', 'integrate-google-drive' );
		}

		return [
			'id'      => (int) $row['id'],
			'group'   => $group,
			'type'    => $row['type'],
			'verb'    => $verbs[ $row['type'] ] ?? $row['type'],
			'who'     => $person['name'],
			'userId'  => (int) ( $row['user_id'] ?? 0 ),
			'what'    => $what,
			'fileId'  => 'search' === $row['type'] ? '' : $row['file_id'],
			'miss'    => 'search' === $row['type'] && '0' === (string) ( $row['meta'] ?? '' ),
			'page'    => $page['title'],
			'pageUrl' => $page['url'],
			'module'  => $module['title'] ?? '',
			'day'     => date_i18n( 'Y-m-d', $time ),
			'time'    => date_i18n( get_option( 'time_format' ), $time ),
		];
	}

	/** Activity log. */
	public function ajax_activity() {
		$this->guard();
		global $wpdb;

		$r      = $this->range();
		$t      = $this->table;
		$group  = sanitize_key( $_POST['group'] ?? 'all' );
		$user   = isset( $_POST['user'] ) && '' !== $_POST['user'] ? (int) $_POST['user'] : null;
		$module = (int) ( $_POST['module'] ?? 0 );
		$search = trim( sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) ) );
		$offset = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
		$per    = 40;

		$where = $wpdb->prepare( 'created_at BETWEEN %s AND %s', $r['start'], $r['end'] );
		if ( null !== $user ) {
			$where .= $wpdb->prepare( ' AND IFNULL(user_id, 0) = %d', $user );
		}
		if ( $module ) {
			$where .= $wpdb->prepare( ' AND shortcode_id = %d', $module );
		}
		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= $wpdb->prepare( ' AND (file_name LIKE %s OR (type = %s AND file_id LIKE %s))', $like, 'search', $like );
		}

		// Counts per group (before the group filter)
		$counts = [ 'all' => 0 ];
		foreach ( $wpdb->get_results( "SELECT type, COUNT(*) n FROM `$t` WHERE $where GROUP BY type", ARRAY_A ) as $row ) {
			$g = self::group_of( $row['type'] );
			if ( $g ) {
				$counts[ $g ] = ( $counts[ $g ] ?? 0 ) + (int) $row['n'];
				$counts['all'] += (int) $row['n'];
			}
		}

		if ( isset( self::GROUPS[ $group ] ) ) {
			$where .= ' AND type IN (' . self::in_list( self::GROUPS[ $group ] ) . ')';
		}

		$rows = $wpdb->get_results( "SELECT * FROM `$t` WHERE $where ORDER BY created_at DESC, id DESC " . sprintf( 'LIMIT %d OFFSET %d', $per + 1, $offset ), ARRAY_A );

		// People and modules for the filters (first page only)
		$filters = null;
		if ( ! $offset ) {
			$uids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT IFNULL(user_id, 0) FROM `$t` WHERE created_at BETWEEN %s AND %s LIMIT 200", $r['start'], $r['end'] ) );
			$mids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT shortcode_id FROM `$t` WHERE shortcode_id > 0 AND created_at BETWEEN %s AND %s LIMIT 200", $r['start'], $r['end'] ) );
			$filters = [
				'people'  => array_map( static fn( $id ) => array_intersect_key( self::person( $id ), array_flip( [ 'id', 'name' ] ) ), $uids ),
				'modules' => array_values( array_filter( array_map( static fn( $id ) => ( $m = self::module( $id ) ) ? [ 'id' => $m['id'], 'title' => $m['title'] ] : null, $mids ) ) ),
			];
		}

		wp_send_json_success( [
			'counts'  => $counts,
			'events'  => array_map( [ $this, 'event' ], array_slice( $rows, 0, $per ) ),
			'more'    => count( $rows ) > $per,
			'next'    => $offset + $per,
			'filters' => $filters,
			'today'   => date_i18n( 'Y-m-d' ),
			'yesterday' => date_i18n( 'Y-m-d', current_time( 'timestamp' ) - DAY_IN_SECONDS ),
		] );
	}

	/** Size of the stored activity. */
	public function ajax_usage() {
		$this->guard( false );
		global $wpdb;

		$count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table}`" );
		$oldest = $wpdb->get_var( "SELECT MIN(created_at) FROM `{$this->table}`" );
		$size   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT data_length + index_length FROM information_schema.TABLES WHERE table_schema = %s AND table_name = %s', DB_NAME, $this->table ) );

		wp_send_json_success( [
			'events' => $count,
			'size'   => size_format( $size, 1 ) ?: '0 B',
			'oldest' => $oldest ? date_i18n( get_option( 'date_format' ), strtotime( $oldest ) ) : '',
		] );
	}

	public function ajax_clear() {
		$this->guard( false );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Only administrators can delete activity.', 'integrate-google-drive' ) );
		}

		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE `{$this->table}`" );

		wp_send_json_success();
	}

	/**
	 * CSV export (GET, for a direct download). Range optional: everything when "all=1".
	 */
	public function export() {
		Ajax::instance()->check_nonce();

		if ( ! Helpers::user_can_access( 'statistics' ) || ! self::is_pro() ) {
			wp_die( esc_html__( 'You do not have permission to export analytics.', 'integrate-google-drive' ) );
		}

		global $wpdb;
		$t = $this->table;

		$where = '1 = 1';
		if ( empty( $_GET['all'] ) ) {
			$r     = $this->range();
			$where = $wpdb->prepare( 'created_at BETWEEN %s AND %s', $r['start'], $r['end'] );
		}

		$group = sanitize_key( $_GET['group'] ?? 'all' );
		if ( isset( self::GROUPS[ $group ] ) ) {
			$where .= ' AND type IN (' . self::in_list( self::GROUPS[ $group ] ) . ')';
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=insights-' . date_i18n( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, [
			__( 'Date', 'integrate-google-drive' ),
			__( 'Event', 'integrate-google-drive' ),
			__( 'Person', 'integrate-google-drive' ),
			__( 'Email', 'integrate-google-drive' ),
			__( 'File or search', 'integrate-google-drive' ),
			__( 'File ID', 'integrate-google-drive' ),
			__( 'Page', 'integrate-google-drive' ),
			__( 'Module', 'integrate-google-drive' ),
		] );

		$offset = 0;
		do {
			$rows = $wpdb->get_results( "SELECT * FROM `$t` WHERE $where ORDER BY created_at DESC LIMIT 2000 OFFSET " . (int) $offset, ARRAY_A );
			foreach ( $rows as $row ) {
				$e = $this->event( $row );
				$p = self::person( $row['user_id'] ?? 0 );
				fputcsv( $out, array_map( [ __CLASS__, 'csv_safe' ], [ $row['created_at'], $row['type'], $e['who'], $p['email'], $e['what'], $e['fileId'], $row['page'], $e['module'] ] ) );
			}
			$offset += 2000;
		} while ( count( $rows ) === 2000 );

		fclose( $out );
		exit;
	}

	/** Stop spreadsheet formula injection. */
	public static function csv_safe( $value ) {
		$value = (string) $value;

		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/* ------------------------------------------------------------------
	 * Email report
	 * ------------------------------------------------------------------ */

	/**
	 * Data for the report email for the period that just ended.
	 */
	public function report_data( $frequency = null ) {
		$frequency = $frequency ?: self::setting( 'emailReportFrequency' );
		$days      = 'daily' === $frequency ? 1 : ( 'monthly' === $frequency ? 30 : 7 );

		$tz  = wp_timezone();
		$end = ( new \DateTimeImmutable( 'today', $tz ) )->modify( '-1 day' );
		$_REQUEST['start'] = $end->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
		$_REQUEST['end']   = $end->format( 'Y-m-d' );

		$r    = $this->range();
		$data = $this->overview_data( $r, 5 );

		$data['frequency'] = $frequency;
		$data['label']     = date_i18n( 'M j', $r['s']->getTimestamp() ) . ( $days > 1 ? ' – ' . date_i18n( 'M j', $r['e']->getTimestamp() ) : '' );
		$data['include']   = (array) self::setting( 'emailReportInclude' );
		$data['url']       = Admin::page_url( 'statistics' );

		return $data;
	}

	public function report_html( $frequency = null ) {
		$report = $this->report_data( $frequency );

		ob_start();
		include IGD_PATH . 'templates/insights-email.php';

		return ob_get_clean();
	}

	public static function report_recipients() {
		$raw = str_replace( '%admin_email%', get_option( 'admin_email' ), (string) self::setting( 'emailReportRecipients' ) );

		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'is_email' ) );
	}

	public static function report_subject( $frequency ) {
		$titles = [
			'daily'   => __( 'Your daily analytics report', 'integrate-google-drive' ),
			'weekly'  => __( 'Your weekly analytics report', 'integrate-google-drive' ),
			'monthly' => __( 'Your monthly analytics report', 'integrate-google-drive' ),
		];

		return sprintf( '%s – %s', $titles[ $frequency ] ?? $titles['weekly'], wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	public function send_report( $frequency = null ) {
		$frequency  = $frequency ?: self::setting( 'emailReportFrequency' );
		$recipients = apply_filters( 'igd_email_report_recipients', implode( ',', self::report_recipients() ) );

		if ( empty( $recipients ) ) {
			return false;
		}

		return wp_mail( $recipients, self::report_subject( $frequency ), $this->report_html( $frequency ), [
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) . ' <' . get_option( 'admin_email' ) . '>',
		] );
	}

	public function ajax_preview_email() {
		$this->guard();
		wp_send_json_success( [
			'subject' => self::report_subject( self::setting( 'emailReportFrequency' ) ),
			'html'    => $this->report_html(),
		] );
	}

	public function ajax_test_email() {
		$this->guard();

		if ( ! self::report_recipients() ) {
			wp_send_json_error( __( 'Add at least one valid email address first.', 'integrate-google-drive' ) );
		}

		if ( ! $this->send_report() ) {
			wp_send_json_error( __( 'The email could not be sent. Check that your site can send email.', 'integrate-google-drive' ) );
		}

		wp_send_json_success( implode( ', ', self::report_recipients() ) );
	}

	/* ------------------------------------------------------------------
	 * Page data
	 * ------------------------------------------------------------------ */

	public function localize( $data, $hook = '' ) {
		$pages = class_exists( '\\IGD\\Admin' ) ? Admin::instance()->get_pages() : [];

		if ( empty( $pages['statistics_page'] ) || $pages['statistics_page'] !== $hook ) {
			return $data;
		}

		$data['insights'] = [
			'settings' => self::settings(),
			'isPro'    => self::is_pro(),
			'exportUrl' => admin_url( 'admin-ajax.php?action=igd_in_export' ),
			'today'    => current_time( 'Y-m-d' ),
			'canClear' => current_user_can( 'manage_options' ),
			'adminEmail' => get_option( 'admin_email' ),
		];

		return $data;
	}

	/**
	 * @return Insights
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
