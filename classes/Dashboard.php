<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard page: setup progress, summary numbers, recent modules, changelog and help.
 */
class Dashboard {

	/**
	 * @var null|Dashboard
	 */
	protected static $instance = null;

	public function __construct() {
		add_action( 'wp_ajax_igd_hide_setup', [ $this, 'hide_setup' ] );
	}

	/**
	 * Page markup. The React app mounts here.
	 */
	public function render() { ?>
		<div id="igd-dashboard" class="igd-dashboard-root"></div>
	<?php }

	/**
	 * Admin URL of a plugin page by its access key, or '' when the page isn't registered for this user.
	 */
	private function page_url( $key ) {
		$pages = Admin::instance()->get_pages();

		if ( empty( $pages[ $key . '_page' ] ) ) {
			return '';
		}

		if ( 'file_browser' === $key ) {
			return admin_url( 'admin.php?page=integrate-google-drive' );
		}

		return Admin::page_url( $key );
	}

	/**
	 * Everything the dashboard shows.
	 */
	public function get_data() {

		$is_pro = igd_fs()->can_use_premium_code__premium_only();

		// Accounts
		$accounts = [];
		$active   = Account::instance()->get_active_account();

		foreach ( Account::instance()->get_accounts() as $account ) {
			$accounts[] = [
				'id'      => $account['id'] ?? '',
				'name'    => $account['name'] ?? '',
				'email'   => $account['email'] ?? '',
				'photo'   => $account['photo'] ?? '',
				'scope'   => $account['scope'] ?? '',
				'lost'    => ! empty( $account['lost'] ) || ! empty( $account['is_lost'] ),
				'active'  => ! empty( $active['id'] ) && ! empty( $account['id'] ) && $active['id'] === $account['id'],
				'usage'   => isset( $account['storage']['usage'] ) ? (float) $account['storage']['usage'] : null,
				'limit'   => isset( $account['storage']['limit'] ) ? (float) $account['storage']['limit'] : null,
			];
		}

		// Modules
		global $wpdb;

		$table   = $wpdb->prefix . 'integrate_google_drive_shortcodes';
		$modules = [
			'total'  => 0,
			'placed' => 0,
			'types'  => [],
			'recent' => [],
		];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT id, title, status, type, locations, created_at, updated_at FROM $table ORDER BY COALESCE(updated_at, created_at) DESC, id DESC", ARRAY_A );

		foreach ( (array) $rows as $i => $row ) {
			$modules['total'] ++;

			$type = $row['type'] ?: 'browser';

			$modules['types'][ $type ] = ( $modules['types'][ $type ] ?? 0 ) + 1;

			$locations = ModuleStore::locations( $row['locations'] ?? '' );

			if ( ! empty( $locations ) ) {
				$modules['placed'] ++;
			}

			if ( $i < 5 ) {
				$time = ! empty( $row['updated_at'] ) ? $row['updated_at'] : $row['created_at'];

				$modules['recent'][] = [
					'id'        => (int) $row['id'],
					'title'     => $row['title'],
					'type'      => $type,
					'status'    => $row['status'],
					'pages'     => is_array( $locations ) ? count( $locations ) : 0,
					// Stored in the site's time zone
					'timestamp' => $time ? (int) date_create( $time, wp_timezone() )->getTimestamp() : 0,
				];
			}
		}

		// Private folders: users with at least one linked folder
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$private_users = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value NOT IN ('', 'a:0:{}')",
			'igd_folders'
		) );

		// Statistics for the last 7 days
		$statistics = null;

		if ( $is_pro && Helpers::get_settings( 'enableStatistics' ) ) {
			$logs  = $wpdb->prefix . 'integrate_google_drive_logs';
			$start = gmdate( 'Y-m-d 00:00:00', strtotime( '-6 days', current_time( 'timestamp' ) ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$stat_rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT DATE(created_at) AS day, type, COUNT(*) AS total FROM $logs WHERE created_at >= %s GROUP BY day, type",
				$start
			), ARRAY_A );

			$days = [];

			for ( $d = 6; $d >= 0; $d -- ) {
				$days[ gmdate( 'Y-m-d', strtotime( "-{$d} days", current_time( 'timestamp' ) ) ) ] = 0;
			}

			$totals = [ 'download' => 0, 'upload' => 0, 'preview' => 0, 'stream' => 0 ];

			foreach ( (array) $stat_rows as $row ) {
				if ( isset( $totals[ $row['type'] ] ) ) {
					$totals[ $row['type'] ] += (int) $row['total'];
				}

				if ( 'download' === $row['type'] && isset( $days[ $row['day'] ] ) ) {
					$days[ $row['day'] ] += (int) $row['total'];
				}
			}

			$statistics = [
				'downloads' => $totals['download'],
				'uploads'   => $totals['upload'],
				'views'     => $totals['preview'] + $totals['stream'],
				'daily'     => array_values( $days ),
			];
		}

		$settings_url = admin_url( 'admin.php?page=integrate-google-drive-settings' );

		return [
			'version'       => IGD_VERSION,
			'isPro'         => $is_pro,
			'userName'      => wp_get_current_user()->display_name,
			'showSetup'     => (bool) get_option( 'igd_show_setup' ),
			'canManage'     => current_user_can( 'manage_options' ),
			'accounts'      => $accounts,
			'modules'       => $modules,
			'privateUsers'  => $private_users,
			'autoPrivate'   => (bool) Helpers::get_settings( 'autoPrivateFolders' ),
			'statistics'    => $statistics,
			'statsEnabled'  => (bool) Helpers::get_settings( 'enableStatistics' ),
			'changelog'     => $this->get_changelog(),
			'upgradeUrl'    => $is_pro ? '' : 'https://softlabbd.com/integrate-google-drive-pricing',
			'urls'          => [
				'fileBrowser'   => $this->page_url( 'file_browser' ),
				'moduleBuilder' => $this->page_url( 'shortcode_builder' ),
				'privateFiles'  => $this->page_url( 'private_files' ),
				'proofing'      => $this->page_url( 'proofing_submissions' ),
				'statistics'    => $this->page_url( 'statistics' ),
				'settings'      => $this->page_url( 'settings' ) ? $settings_url : '',
			],
		];
	}

	/**
	 * Changelog entries, newest first.
	 */
	public function get_changelog() {
		$file = trailingslashit( IGD_PATH ) . 'views/dashboard/changelog.php';

		if ( ! file_exists( $file ) ) {
			return [];
		}

		$logs = include $file;

		if ( ! is_array( $logs ) ) {
			return [];
		}

		$list = [];

		foreach ( $logs as $version => $log ) {
			$list[] = [
				'version'     => ltrim( (string) $version, 'v.' ),
				'date'        => $log['date'] ?? '',
				'new'         => array_values( (array) ( $log['new'] ?? [] ) ),
				'enhancement' => array_values( (array) ( $log['enhancement'] ?? [] ) ),
				'fix'         => array_values( (array) ( $log['fix'] ?? [] ) ),
				'remove'      => array_values( (array) ( $log['remove'] ?? [] ) ),
				// Short lines for the Dashboard card, grouped: new / improved / fix
				'highlights'  => array_map( function ( $list ) {
					return array_values( array_map( 'wp_strip_all_tags', (array) $list ) );
				}, (array) ( $log['highlights'] ?? [] ) ),
				'article'     => $log['article'] ?? '',
				'video'       => $log['video'] ?? '',
			];
		}

		return $list;
	}

	/**
	 * Hide the setup guide.
	 */
	public function hide_setup() {

		check_ajax_referer( 'igd', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'integrate-google-drive' ) );
		}

		delete_option( 'igd_show_setup' );

		wp_send_json_success( __( 'Setup guide hidden.', 'integrate-google-drive' ) );
	}

	/**
	 * @return Dashboard
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
