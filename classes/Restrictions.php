<?php

namespace IGD;

class Restrictions {

	private static $instance = null;
	private $limits_type = 'global';
	private $limits_data;
	private $uuid_created = false;

	public function __construct() {
		add_action( 'igd_before_stream_init', [ $this, 'check_stream_limit' ], 10, 3 );
		add_action( 'igd_before_download_init', [ $this, 'check_download_limit' ], 10, 3 );
		add_action( 'igd_before_download_zip_init', [ $this, 'check_download_zip_limit' ], 10, 4 );
	}

	public function check_stream_limit( $file_id, $account_id, $ignore_limit ) {

		if ( ! $ignore_limit && ( $limit_message = $this->has_reached_download_limit( $file_id, 'stream', $account_id ) ) ) {
			self::display_error( $limit_message );
		}

	}

	public function check_download_limit( $file_id, $account_id, $ignore_limit ) {

		if ( ! $ignore_limit && ( $limit_message = $this->has_reached_download_limit( $file_id, 'download', $account_id ) ) ) {
			self::display_error( $limit_message );
		}

	}

	public function check_download_zip_limit( $file_id, $account_id = '', $file_ids = [], $ignore_limit = false ) {

		if ( ! $ignore_limit && ( $limit_message = $this->has_reached_download_limit( $file_id, 'download_zip', $account_id, $file_ids ) ) ) {
			self::display_error( $limit_message );
		}

	}

	public function has_reached_download_limit( $file_id = null, $limit_name = 'download', $account_id = '', $file_ids = [] ) {

		// Set user UUID
		$this->set_user_uuid();

		$limits_sets = [];
		$global_data = $this->get_gloabal_limits_data();

		if ( ! empty( $global_data['enableDownloadLimits'] ) ) {
			$limits_sets['global'] = $global_data;
		}

		if ( ! empty( $shortcode_data = Shortcode::get_current_shortcode() ) && ! empty( $shortcode_data['enableDownloadLimits'] ) ) {
			$limits_sets[ $shortcode_data['id'] ?? 'module' ] = [
				'enableDownloadLimits'     => true,
				'restrictionPeriod'        => $shortcode_data['restrictionPeriod'] ?? $global_data['restrictionPeriod'] ?? 'day',
				'downloadLimits'           => $shortcode_data['downloadLimits'] ?? 0,
				'downloadsPerFile'         => $shortcode_data['downloadsPerFile'] ?? 0,
				'zipDownloadLimits'        => $shortcode_data['zipDownloadLimits'] ?? 0,
				'bandwidthLimits'          => $shortcode_data['bandwidthLimits'] ?? 0,
				'limitExcludedUsers'       => $shortcode_data['limitExcludedUsers'] ?? $global_data['limitExcludedUsers'] ?? [ 'administrator' ],
				'limitExcludeAllUsers'     => $shortcode_data['limitExcludeAllUsers'] ?? $global_data['limitExcludeAllUsers'] ?? false,
				'limitExcludedExceptUsers' => $shortcode_data['limitExcludedExceptUsers'] ?? $global_data['limitExcludedExceptUsers'] ?? [],
			];
		}

		if ( empty( $limits_sets ) ) {
			return false;
		}

		foreach ( $limits_sets as $limits_type => $limits_data ) {
			$limit_message = $this->process_download_limit( $file_id, $limit_name, $limits_type, $limits_data, $account_id, false, $file_ids );

			if ( $limit_message ) {
				return $limit_message;
			}
		}

		foreach ( $limits_sets as $limits_type => $limits_data ) {
			$this->process_download_limit( $file_id, $limit_name, $limits_type, $limits_data, $account_id, true, $file_ids );
		}

		return false;
	}

	private function process_download_limit( $file_id, $limit_name, $limits_type, $limits_data, $account_id = '', $update_usage = true, $file_ids = [] ) {
		$this->limits_type = $limits_type;
		$this->limits_data = $limits_data;

		if ( $this->check_limit_excluded() ) {
			return false;
		}


		// Default values for usage limits
		$default_current_usage = [
			'downloadLimits'    => 0,
			'downloadsPerFile'  => [],
			'zipDownloadLimits' => 0,
			'bandwidthLimits'   => 0,
		];

		// Load the current limits for the user.
		$guest_key = '';
		$user_id   = null;
		if ( is_user_logged_in() ) {
			$user_id       = get_current_user_id();
			$current_usage = get_user_meta( $user_id, 'igd_usage_limits', true );
		} else {
			$guest_key = $this->guest_key();

			if ( '' === $guest_key ) {
				return esc_html__( 'Log in to this site or enable cookies in your browser to download content. Then reload this page.', 'integrate-google-drive' );
			}

			$current_usage = get_transient( 'igd_usage_limits_' . $guest_key );
		}

		// Days follow the site's time zone, so "today" ends at the site's midnight
		$day_key          = current_time( 'Ymd' );
		$restriction_period = $this->limits_data['restrictionPeriod'] ?? 'day';
		$start_period_key = $this->get_start_period_key( $restriction_period );

		// Remove usage outside the selected restriction period.
		if ( is_array( $current_usage ) ) {
			foreach ( $current_usage as $date => $value ) {
				if ( (string) $date < $start_period_key ) {
					unset( $current_usage[ $date ] );
				}
			}
		} else {
			$current_usage = [];
		}

		if ( empty( $current_usage ) || ! isset( $current_usage[ $day_key ] ) || ! isset( $current_usage[ $day_key ][ $this->limits_type ] ) ) {
			$current_usage[ $day_key ][ $this->limits_type ] = $default_current_usage;
		}

		// 0: Make totals of all limits in the set usage period
		$totals = [
			'downloadLimits'    => 0,
			'downloadsPerFile'  => [],
			'zipDownloadLimits' => 0,
			'bandwidthLimits'   => 0,
		];

		foreach ( $current_usage as $date => $usage ) {
			if ( ! isset( $usage[ $this->limits_type ] ) ) {
				continue;
			}

			if ( $date >= $start_period_key ) {
				$totals['downloadLimits']    += $usage[ $this->limits_type ]['downloadLimits'] ?? 0;
				$totals['zipDownloadLimits'] += $usage[ $this->limits_type ]['zipDownloadLimits'] ?? 0;
				$totals['bandwidthLimits']   += $usage[ $this->limits_type ]['bandwidthLimits'] ?? 0;

				foreach ( $usage[ $this->limits_type ]['downloadsPerFile'] ?? [] as $usage_file_id => $count ) {
					if ( ! isset( $totals['downloadsPerFile'][ $usage_file_id ] ) ) {
						$totals['downloadsPerFile'][ $usage_file_id ] = 0;
					}
					$totals['downloadsPerFile'][ $usage_file_id ] += $count;
				}
			}
		}

		$bandwidth_limit = ! empty( $this->limits_data['bandwidthLimits'] ) ? Helpers::return_bytes( $this->limits_data['bandwidthLimits'] . 'MB' ) : 0;

		// Sizes are only needed for a bandwidth limit (a ZIP size means listing every folder inside it)
		$file_size = 0;
		if ( $bandwidth_limit > 0 ) {
			// A stream is counted once, on the request that starts playback, not on every chunk or seek
			$counts_bandwidth = 'stream' !== $limit_name || Stream::is_first_request();
			$file_size        = ! $counts_bandwidth ? 0 : ( 'download_zip' === $limit_name ? $this->get_zip_size( $file_ids, $account_id ) : $this->get_file_size( $file_id, $account_id ) );
		}

		$period_name = $this->period_name( $restriction_period );

		// 1. Check if the number of downloads is reached.
		if ( 'download' === $limit_name && ! empty( $this->limits_data['downloadLimits'] )
		     && $totals['downloadLimits'] >= $this->limits_data['downloadLimits']
		) {
			$error_msg = sprintf( esc_html__( 'You have reached the number of downloads allowed %s. You will be able to download more content later.', 'integrate-google-drive' ), $period_name );

			$this->do_limit_reached_events( $file_id, $user_id, 'downloadLimits', $error_msg );

			return $error_msg;
		}

		// 2. Check if the number of downloads per file is reached.
		if ( 'download' === $limit_name && ! empty( $file_id ) && ! empty( $this->limits_data['downloadsPerFile'] ) ) {
			if (
				isset( $totals['downloadsPerFile'][ $file_id ] )
				&& $totals['downloadsPerFile'][ $file_id ] >= $this->limits_data['downloadsPerFile']
			) {
				$error_msg = sprintf( esc_html__( 'You have reached the number of downloads allowed for this file %s. You will be able to download it again later.', 'integrate-google-drive' ), $period_name );
				$this->do_limit_reached_events( $file_id, $user_id, 'downloadsPerFile', $error_msg );

				return $error_msg;
			}
		}

		// 3. Check if the bandwidth limit is reached
		if ( in_array( $limit_name, [ 'download', 'stream', 'download_zip' ], true )
		     && $bandwidth_limit > 0
		     && ( $totals['bandwidthLimits'] + $file_size ) > $bandwidth_limit
		) {
			$error_msg = sprintf( esc_html__( 'You have reached the bandwidth limit allowed %s. You will be able to download more content later.', 'integrate-google-drive' ), $period_name );
			$this->do_limit_reached_events( $file_id, $user_id, 'bandwidthLimits', $error_msg );

			return $error_msg;
		}

		// 4. Check if the number of ZIP downloads is reached.
		if ( 'download_zip' === $limit_name
		     && ! empty( $this->limits_data['zipDownloadLimits'] )
		     && ( $totals['zipDownloadLimits'] >= $this->limits_data['zipDownloadLimits'] )
		) {
			$error_msg = sprintf( esc_html__( 'You have reached the number of ZIP downloads allowed %s. You will be able to download new ZIP files later.', 'integrate-google-drive' ), $period_name );
			$this->do_limit_reached_events( $file_id, $user_id, 'zipDownloadLimits', $error_msg );

			return $error_msg;
		}

		if ( ! $update_usage ) {
			return false;
		}

		// Limit is not reached, update current usage
		if ( 'download_zip' === $limit_name ) {
			++ $current_usage[ $day_key ][ $this->limits_type ]['zipDownloadLimits'];

			if ( $bandwidth_limit > 0 ) {
				$current_usage[ $day_key ][ $this->limits_type ]['bandwidthLimits'] += $file_size;
			}
		} elseif ( 'download' === $limit_name ) {
			++ $current_usage[ $day_key ][ $this->limits_type ]['downloadLimits'];

			if ( ! empty( $file_id ) ) {
				if ( ! isset( $current_usage[ $day_key ][ $this->limits_type ]['downloadsPerFile'][ $file_id ] ) ) {
					$current_usage[ $day_key ][ $this->limits_type ]['downloadsPerFile'][ $file_id ] = 0;
				}

				++ $current_usage[ $day_key ][ $this->limits_type ]['downloadsPerFile'][ $file_id ];

				if ( $bandwidth_limit > 0 ) {
					$current_usage[ $day_key ][ $this->limits_type ]['bandwidthLimits'] += $file_size;
				}
			}
		} elseif ( 'stream' === $limit_name && $bandwidth_limit > 0 && $file_size > 0 ) {
			$current_usage[ $day_key ][ $this->limits_type ]['bandwidthLimits'] += $file_size;
		}

		// Save the current usage for the user
		if ( is_user_logged_in() ) {
			update_user_meta( $user_id, 'igd_usage_limits', $current_usage );
		} elseif ( '' !== $guest_key ) {
			set_transient( 'igd_usage_limits_' . $guest_key, $current_usage, $this->get_limit_expiration( $restriction_period ) );
		}

		return false;
	}

	private function period_name( $restriction_period ) {
		switch ( $restriction_period ) {
			case 'week':
				return __( 'this week', 'integrate-google-drive' );
			case 'month':
				return __( 'this month', 'integrate-google-drive' );
			default:
				return __( 'today', 'integrate-google-drive' );
		}
	}

	/**
	 * Who a visitor's usage is counted against.
	 *
	 * The visitor cookie when the browser sent it. Without it (cookies off or blocked) every request would
	 * otherwise start from zero, so: blocked when "Block visitors who can't be tracked" is on, else counted by IP.
	 */
	private function guest_key() {
		$uuid = $this->browser_uuid();
		if ( $uuid ) {
			return $uuid;
		}

		if ( Helpers::get_settings( 'blockUntraceableUsers' ) ) {
			return '';
		}

		$ip = Request::get_user_ip();

		return $ip ? 'ip_' . md5( wp_salt( 'nonce' ) . $ip ) : '';
	}

	/** The visitor ID the browser itself sent (not one created during this request). */
	private function browser_uuid() {
		$uuid = isset( $_COOKIE['IGD_UUID'] ) && is_string( $_COOKIE['IGD_UUID'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['IGD_UUID'] ) ) : '';

		return ( '' !== $uuid && wp_is_uuid( $uuid ) && empty( $this->uuid_created ) ) ? $uuid : '';
	}

	/**
	 * Reset everyone's usage counters (Settings > Usage limit > Reset usage).
	 */
	public static function reset_usage() {
		global $wpdb;

		delete_metadata( 'user', 0, 'igd_usage_limits', '', true );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_igd\\_usage\\_limits\\_%' OR option_name LIKE '\\_transient\\_timeout\\_igd\\_usage\\_limits\\_%'" );

		if ( wp_using_ext_object_cache() && function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
		}
	}

	private function get_start_period_key( $restriction_period ) {
		$now = current_time( 'timestamp' );

		switch ( $restriction_period ) {
			case 'week':
				return gmdate( 'Ymd', strtotime( '-6 days', $now ) );
			case 'month':
				return gmdate( 'Ymd', strtotime( '-1 month +1 day', $now ) );
			case 'day':
			default:
				return gmdate( 'Ymd', $now );
		}
	}

	private function get_limit_expiration( $restriction_period ) {
		switch ( $restriction_period ) {
			case 'week':
				return WEEK_IN_SECONDS;
			case 'month':
				return MONTH_IN_SECONDS;
			case 'day':
			default:
				return DAY_IN_SECONDS;
		}
	}

	private $sizes = [];

	private function get_file_size( $file_id, $account_id = '' ) {
		if ( empty( $file_id ) ) {
			return 0;
		}

		$memo = 'f:' . $account_id . ':' . $file_id;
		if ( isset( $this->sizes[ $memo ] ) ) {
			return $this->sizes[ $memo ];
		}

		return $this->sizes[ $memo ] = $this->read_file_size( $file_id, $account_id );
	}

	private function read_file_size( $file_id, $account_id = '' ) {
		try {
			$file = App::instance( $account_id )->get_file_by_id( $file_id );

			return ! empty( $file['size'] ) ? (int) $file['size'] : 0;
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	private function get_zip_size( $file_ids, $account_id = '' ) {
		if ( empty( $file_ids ) ) {
			return 0;
		}

		// Checked and then counted for every limit set: work the size out once
		$memo = 'z:' . $account_id . ':' . md5( wp_json_encode( array_values( (array) $file_ids ) ) );
		if ( isset( $this->sizes[ $memo ] ) ) {
			return $this->sizes[ $memo ];
		}

		return $this->sizes[ $memo ] = $this->read_zip_size( $file_ids, $account_id );
	}

	private function read_zip_size( $file_ids, $account_id = '' ) {
		$total = 0;
		$app   = App::instance( $account_id );

		foreach ( (array) $file_ids as $file_id ) {
			try {
				$file = $app->get_file_by_id( $file_id );

				if ( empty( $file ) ) {
					continue;
				}

				$list = Helpers::get_files_recursive( $file );
				$total += (int) ( $list['size'] ?? 0 );
			} catch ( \Exception $e ) {
				continue;
			}
		}

		return $total;
	}

	/**
	 * Check if the module login form should display
	 *
	 * @param $shortcode_data
	 *
	 * @return false|void
	 */
	public function should_password_protected( $shortcode_data ) {

		if ( empty( $shortcode_data['enablePasswordProtection'] ) || empty( $shortcode_data['password'] ) ) {
			return false;
		}

		if ( ! empty( $_REQUEST['module_pass'] ) ) {
			if ( is_string( $_REQUEST['module_pass'] ) && hash_equals( (string) $shortcode_data['password'], $_REQUEST['module_pass'] ) ) {
				return false;
			}
		}

		return ! get_transient( 'igd_module_password_' . $shortcode_data['id'] . '_' . $this->get_user_uuid() );
	}

	public function set_module_password( $shortcode_id ) {

		if ( ! $this->get_user_uuid() ) {
			return;
		}

		set_transient( 'igd_module_password_' . $shortcode_id . '_' . $this->get_user_uuid(), true, DAY_IN_SECONDS );
	}

	public function get_gloabal_limits_data() {
		return [
			'enableDownloadLimits'     => Helpers::get_settings( 'enableDownloadLimits', false ),
			'restrictionPeriod'        => Helpers::get_settings( 'restrictionPeriod', 'day' ),
			'downloadLimits'           => Helpers::get_settings( 'downloadLimits', 0 ),
			'downloadsPerFile'         => Helpers::get_settings( 'downloadsPerFile', 0 ),
			'zipDownloadLimits'        => Helpers::get_settings( 'zipDownloadLimits', 0 ),
			'bandwidthLimits'          => Helpers::get_settings( 'bandwidthLimits', 0 ),
			'limitExcludedUsers'       => Helpers::get_settings( 'limitExcludedUsers', [ 'administrator' ] ),
			'limitExcludeAllUsers'     => Helpers::get_settings( 'limitExcludeAllUsers', false ),
			'limitExcludedExceptUsers' => Helpers::get_settings( 'limitExcludedExceptUsers', [] ),
		];
	}

	public function check_limit_excluded() {

		$excluded_users  = $this->limits_data['limitExcludedUsers'] ?? [ 'administrator' ];
		$excluded_all    = filter_var( $this->limits_data['limitExcludeAllUsers'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$excluded_except = $this->limits_data['limitExcludedExceptUsers'] ?? [];

		$excluded_user_roles = array_filter( $excluded_users, function ( $user ) {
			return is_string( $user ) && ! is_numeric( $user );
		} );
		$except_user_roles   = array_filter( $excluded_except, function ( $user ) {
			return is_string( $user ) && ! is_numeric( $user );
		} );
		$excluded_user_ids   = array_map( 'intval', array_filter( $excluded_users, 'is_numeric' ) );
		$except_user_ids     = array_map( 'intval', array_filter( $excluded_except, 'is_numeric' ) );


		$current_user = wp_get_current_user();

		// if excluded is enabled and user is not in the exception list
		if ( $excluded_all && ! in_array( (int) $current_user->ID, $except_user_ids, true ) && empty( array_intersect( $current_user->roles, $except_user_roles ) ) ) {
			return true;
		}

		// if the excluded users list contains 'everyone' or the user's role or the user's ID
		if ( in_array( 'everyone', $excluded_user_roles, true ) || ! empty( array_intersect( $current_user->roles, $excluded_user_roles ) ) || in_array( (int) $current_user->ID, $excluded_user_ids, true ) ) {
			return true;
		}

		// if no users specified and either excluded_all is true with no exceptions or excluded_all is false
		if ( $excluded_all && empty( $excluded_except ) ) {
			return true;
		}

		return false;
	}

	private function do_limit_reached_events( $file_id, $user_id, $limit_type, $error_message ) {
		do_action( 'igd_usage_limits_reached', $file_id, $user_id, $limit_type, $error_message );

		// The "Email me" switch turns this on; the recipients field only says who gets it
		if ( Helpers::get_settings( 'limitsEmailNotification' ) && ! empty( $user_id ) ) {
			$this->send_notification( $user_id, $limit_type, $error_message );
		}
	}

	private function send_notification( $user_id, $limit_type, $error_message ) {
		$has_send_email = get_transient( "igd_limits_notification_{$user_id}_$limit_type" );

		if ( ! empty( $has_send_email ) ) {
			return;
		}

		$user = get_user_by( 'id', $user_id );

		if ( empty( $user ) ) {
			return;
		}

		$headers = [
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . get_option( 'blogname' ) . ' <' . get_option( 'admin_email' ) . '>',
		];

		$admin_subject = get_bloginfo() . ' | ' . sprintf( esc_html__( 'User %s has reached the download limitation', 'integrate-google-drive' ), $user->display_name );
		$user_subject  = get_bloginfo() . ' | ' . esc_html__( 'You have reached the download limitation', 'integrate-google-drive' );

		$recipients = Helpers::get_settings( 'limitsNotificationEmail' ) ?: '%admin_email%';
		$recipients = array_filter( array_map( 'trim', explode( ',', (string) $recipients ) ) );

		if ( ! empty( $recipients ) ) {

			foreach ( $recipients as $recipient ) {
				$is_user_recipient = $recipient == '%user_email%';
				$subject           = $is_user_recipient ? $user_subject : $admin_subject;

				$recipient = str_replace(
					[ '%admin_email%', '%user_email%' ],
					[ get_option( 'admin_email' ), $user->user_email ],
					$recipient );

				ob_start();
				include trailingslashit( IGD_PATH ) . 'templates/limits-email.php';
				$content = ob_get_clean();

				wp_mail( $recipient, $subject, $content, $headers );
			}
		}

		set_transient( "igd_limits_notification_{$user_id}_$limit_type", true, DAY_IN_SECONDS );

	}

	public function set_user_uuid() {

		// don't need to set the cookie if the user is logged in
		if ( is_user_logged_in() ) {
			return;
		}

		$cookie_name = 'IGD_UUID';

		if ( ! isset( $_COOKIE[ $cookie_name ] ) || ! wp_is_uuid( (string) $_COOKIE[ $cookie_name ] ) ) {
			$uuid = wp_generate_uuid4();
			if ( ! headers_sent() ) {
				setcookie( $cookie_name, $uuid, [ 'expires' => time() + YEAR_IN_SECONDS, 'path' => COOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => false, 'samesite' => 'Lax' ] );
			}
			$_COOKIE[ $cookie_name ] = $uuid;
			// Made during this request: it says nothing about this visitor until the browser sends it back
			$this->uuid_created = true;
		}

	}

	public function get_user_uuid() {

		if ( is_user_logged_in() ) {
			return get_current_user_id();
		}

		if ( ! isset( $_COOKIE['IGD_UUID'] ) ) {
			$this->set_user_uuid();
		}

		return ! empty( $_COOKIE['IGD_UUID'] ) ? sanitize_text_field( $_COOKIE['IGD_UUID'] ) : null;
	}

	public static function display_error( $limit_message ) {
		// Define the error message components
		$image_url   = IGD_ASSETS . '/images/access-denied.png';
		$image_tag   = '<img width="100" src="' . esc_url( $image_url ) . '" style="display: block; margin: 0 auto 20px;" >';
		$title       = '<h3 class="placeholder-title" style="color: #d9534f; text-align: center; font-size: 24px; margin-bottom: 10px;">' . __( 'Usage Limit Reached', 'integrate-google-drive' ) . '</h3>';
		$description = '<p class="placeholder-description" style="text-align: center; font-size: 16px; color: #555;">' . $limit_message . '</p>';

		// Combine the components into the final error message
		$error_message = '<div class="igd-usage-limit-message" style="max-width: 500px; margin: 50px auto; padding: 20px; border: 1px solid #ddd; border-radius: 8px; box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);">' . $image_tag . $title . $description . '</div>';

		// Display the error message and terminate the script
		die( $error_message );
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

}

Restrictions::instance();
