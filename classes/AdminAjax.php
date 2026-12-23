<?php

namespace IGD;

use IGD\Updates\Migration_1_5_1;

defined( 'ABSPATH' ) || exit;

/**
 * Admin requests: settings, backups (export / import), accounts, migration, cache and usage limits.
 *
 * Nonce and module helpers stay in Ajax; these handlers use Ajax::instance() for them.
 */
class AdminAjax {

	private static $instance = null;

	public function __construct() {
		add_action( 'wp_ajax_igd_clear_cache', [ $this, 'clear_cache' ] );
		add_action( 'wp_ajax_igd_save_settings', [ $this, 'save_settings' ] );
		add_action( 'wp_ajax_igd_get_users_data', [ $this, 'get_users_data' ] );
		add_action( 'wp_ajax_igd_reset_usage_limits', [ $this, 'reset_usage_limits' ] );
		add_action( 'wp_ajax_igd_get_export_data', [ $this, 'get_export_data' ] );
		add_action( 'wp_ajax_igd_import_data', [ $this, 'import_data' ] );
		add_action( 'wp_ajax_igd_hide_review_notice', [ $this, 'hide_review_notice' ] );
		add_action( 'wp_ajax_igd_dismiss_backup_notice', [ $this, 'dismiss_backup_notice' ] );
		add_action( 'wp_ajax_igd_review_feedback', [ $this, 'handle_review_feedback' ] );
		add_action( 'wp_ajax_igd_delete_account', [ $this, 'delete_account' ] );
		add_action( 'wp_ajax_igd_get_storage', [ $this, 'get_account_storage' ] );
		add_action( 'wp_ajax_igd_get_auth_url', [ $this, 'get_auth_url_for_scope' ] );
		add_action( 'wp_ajax_igd_get_access_token', [ $this, 'get_access_token' ] );
		add_action( 'wp_ajax_igd_save_specific_folders', [ $this, 'save_specific_folders' ] );
		add_action( 'wp_ajax_igd_remove_specific_folders', [ $this, 'remove_specific_folders' ] );
		add_action( 'wp_ajax_igd_run_151_migration_batch', [ $this, 'run_151_migration_batch' ] );
		add_action( 'wp_ajax_igd_get_migration_status', [ $this, 'get_migration_status' ] );
		add_action( 'wp_ajax_igd_clear_setting_migration', [ $this, 'clear_setting_migration' ] );
	}

	public function clear_setting_migration() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'integrate-google-drive' ) );
		}

		Settings::set( 'shouldMigrate', false );

		wp_send_json_success( __( 'Migration status cleared successfully.', 'integrate-google-drive' ) );
	}

	public function run_151_migration_batch() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'integrate-google-drive' ) );
		}

		$result = Migration_1_5_1::instance()->run_batch();

		// You may also want to set a transient or option to no longer show admin notice
		if ( $result['completed'] ) {
			delete_option( 'igd_migration_1_5_1_state' );
		}

		wp_send_json_success( $result );
	}

	public function get_migration_status() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$status = get_option( 'igd_migration_1_5_1_status' );
		$state  = get_option( 'igd_migration_1_5_1_state', [] );

		$current_step   = $state['step'] ?? null;
		$current_offset = $state['offset'] ?? 0;

		if ( $status === 'run' || $status === 'running' ) {
			$message = sprintf(
				__( 'Migration is running. Step: %s, Offset: %d', 'integrate-google-drive' ),
				$current_step ?: 'N/A',
				$current_offset
			);
		} else {
			delete_option( 'igd_migration_1_5_1_state' );
			delete_option( 'igd_migration_1_5_1_status' );

			$status  = 'completed';
			$message = __( 'Migration completed successfully.', 'integrate-google-drive' );
		}

		wp_send_json_success( [
			'status'  => $status,
			'message' => $message,
			'step'    => $current_step,
			'offset'  => $current_offset,
		] );
	}

	/**
	 * Hide the Backup & Restore announcement for the current user.
	 */
	public function dismiss_backup_notice() {

		check_ajax_referer( 'igd_backup_notice', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ), 403 );
		}

		update_user_meta( get_current_user_id(), 'igd_backup_notice_dismissed', IGD_VERSION );

		wp_send_json_success();
	}

	public function hide_review_notice() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		update_option( 'igd_rating_notice', 'off' );

		wp_send_json_success();
	}

	public function handle_review_feedback() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$feedback = ! empty( $_POST['feedback'] ) ? sanitize_textarea_field( $_POST['feedback'] ) : '';

		if ( ! empty( $feedback ) ) {
			$feedback    = sanitize_textarea_field( $feedback );
			$website_url = get_bloginfo( 'url' );

			/* translators: %s: User feedback */
			$feedback = sprintf( __( 'Feedback: %s', 'integrate-google-drive' ), $feedback );
			$feedback .= '<br>';

			/* translators: %s: Website URL */
			$feedback .= sprintf( __( 'Website URL: %s', 'integrate-google-drive' ), $website_url );

			/* translators: %s: Plugin name */
			$subject = sprintf( __( 'Feedback for %s', 'integrate-google-drive' ), 'Integrate Google Drive' );

			$to = 'israilahmed5@gmail.com';

			$headers = [
				'Content-Type: text/html; charset=UTF-8',
				'From: ' . get_bloginfo( 'name' ) . ' <' . get_bloginfo( 'admin_email' ) . '>',
			];

			wp_mail( $to, $subject, $feedback, $headers );

			update_option( 'igd_rating_notice', 'off' );

			wp_send_json_success();

		} else {
			wp_send_json_error();
		}


	}

	public function get_users_data() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$search = ! empty( $_POST['search'] ) ? sanitize_text_field( $_POST['search'] ) : '';
		$role   = ! empty( $_POST['role'] ) ? sanitize_text_field( $_POST['role'] ) : '';
		$page   = ! empty( $_POST['page'] ) ? intval( $_POST['page'] ) : 1;
		$number = ! empty( $_POST['number'] ) ? intval( $_POST['number'] ) : 999;

		$offset = 10 * ( $page - 1 );

		$args = [
			'number' => $number,
			'role'   => 'all' != $role ? $role : '',
			'offset' => $offset,
			'search' => ! empty( $search ) ? "*$search*" : '',
		];

		$user_data = Helpers::get_user_data( $args );

		wp_send_json_success( $user_data );
	}

	/**
	 * Settings > Usage limit > Reset usage: set every user's and visitor's counters back to zero.
	 */
	public function reset_usage_limits() {
		Ajax::instance()->check_nonce();

		if ( ! Helpers::user_can_access( 'settings' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		Restrictions::reset_usage();

		wp_send_json_success();
	}

	public function clear_cache() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		Helpers::delete_cache();

		wp_send_json_success();
	}

	public function get_account_storage() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'settings' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$accounts = ! empty( $_POST['accounts'] ) ? Helpers::sanitize_array( $_POST['accounts'] ) : [];

		$usage = [];

		foreach ( $accounts as $account_id ) {
			$usage[ $account_id ] = Account::instance()->get_storage_usage( $account_id );
		}

		wp_send_json_success( $usage );
	}

	public function get_export_data() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$type = sanitize_key( $_POST['type'] ?? 'all' );
		$type = in_array( $type, [ 'all', 'settings', 'shortcodes', 'user_files', 'events' ], true ) ? $type : 'all';

		$export_data = array();

		// Settings
		if ( 'all' == $type || 'settings' == $type ) {
			$export_data['settings'] = Helpers::get_settings();
		}

		// Modules, as saved (resolving them would read Drive and can create user folders)
		if ( 'all' == $type || 'shortcodes' == $type ) {
			$export_data['shortcodes'] = ModuleStore::get_shortcodes( false );
		}

		// Module defaults ("Set these options as Default"), with the settings
		if ( 'all' == $type || 'settings' == $type ) {
			$module_defaults = ModuleStore::get_defaults();
			if ( ! empty( $module_defaults ) ) {
				$export_data['module_defaults'] = $module_defaults;
			}
		}

		// User folders: only users who have some
		if ( 'all' == $type || 'user_files' == $type ) {
			$user_files = array();
			foreach ( get_users( [ 'meta_key' => 'igd_folders', 'fields' => 'ID' ] ) as $user_id ) {
				$folders = get_user_meta( $user_id, 'igd_folders', true );
				if ( ! empty( $folders ) ) {
					$user_files[ $user_id ] = $folders;
				}
			}
			$export_data['user_files'] = $user_files;
		}

		// Activity log (Insights), newest first
		if ( 'events' == $type ) {
			global $wpdb;
			$export_data['events'] = $wpdb->get_results(
				"SELECT shortcode_id, type, user_id, file_id, file_type, file_name, page, account_id, visitor, meta, created_at FROM {$wpdb->prefix}integrate_google_drive_logs ORDER BY id DESC LIMIT 100000",
				ARRAY_A
			);
		}

		wp_send_json_success( $export_data );
	}

	public function import_data() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$json_string  = ! empty( $_POST['data'] ) ? stripslashes( $_POST['data'] ) : '';
		$json_decoded = json_decode( (string) $json_string, true );

		if ( ! is_array( $json_decoded ) ) {
			wp_send_json_error( __( 'This file is not an Integrate Google Drive export.', 'integrate-google-drive' ) );
		}

		$return_data = [];

		foreach ( $json_decoded as $key => $data ) {

			if ( empty( $data ) ) {
				continue;
			}

			if ( 'settings' == $key && is_array( $data ) ) {
				$return_data['settings'] = Settings::replace( $data );
			}

			if ( 'shortcodes' == $key && is_array( $data ) ) {
				foreach ( $data as $shortcode ) {
					ModuleStore::update_shortcode( $shortcode, true );
				}
			}

			if ( 'module_defaults' == $key && is_array( $data ) ) {
				$return_data['module_defaults'] = ModuleStore::store_defaults( $data );
			}

			if ( 'user_files' == $key && is_array( $data ) ) {
				foreach ( $data as $user_id => $files ) {
					if ( get_userdata( (int) $user_id ) ) {
						update_user_meta( (int) $user_id, 'igd_folders', $files );
					}
				}
			}

			if ( 'events' == $key && is_array( $data ) ) {
				global $wpdb;
				$columns = [ 'shortcode_id', 'type', 'user_id', 'file_id', 'file_type', 'file_name', 'page', 'account_id', 'visitor', 'meta', 'created_at' ];
				foreach ( array_reverse( $data ) as $row ) {
					if ( is_array( $row ) && ! empty( $row['type'] ) && ! empty( $row['created_at'] ) ) {
						$wpdb->insert( $wpdb->prefix . 'integrate_google_drive_logs', array_intersect_key( $row, array_flip( $columns ) ) );
					}
				}
			}

			do_action( 'igd_import_data', $key, $data );

		}

		wp_send_json_success( $return_data );

	}

	public function save_settings() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'settings' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$old_settings = Settings::all();
		$posted       = ! empty( $_POST['settings'] ) ? json_decode( base64_decode( wp_unslash( $_POST['settings'] ) ), true ) : null;

		if ( ! is_array( $posted ) ) {
			wp_send_json_error( __( 'Nothing to save.', 'integrate-google-drive' ) );
		}

		if ( isset( $posted['watermark'] ) ) {
			$posted['watermark'] = igd_fs()->can_use_premium_code__premium_only()
				? \IGD\Watermark\Settings::sanitize( $posted['watermark'] )
				: array_merge( (array) $posted['watermark'], [ 'enabled' => false ] );
		}

		// "Reset settings" sends nothing; otherwise merge in what the page manages
		$settings = [] === $posted
			? Settings::replace( [] )
			: Settings::update( Settings::from_settings_page( $posted ) );

		if (
			isset( $settings['watermark'] ) &&
			igd_fs()->can_use_premium_code__premium_only() &&
			\IGD\Watermark\Settings::settings_hash( \IGD\Watermark\Settings::sanitize( $old_settings['watermark'] ?? [] ) ) !== \IGD\Watermark\Settings::settings_hash( $settings['watermark'] )
		) {
			\IGD\Watermark\WatermarkService::instance()->clear_cache();
		}

		wp_send_json_success();
	}

	public function delete_account() {
		// Check nonce
		Ajax::instance()->check_nonce();

		$referrer = wp_get_referer();

		$is_dokan_dashboard = strpos( $referrer, '/settings/google-drive/' ) !== false;

		// Check permission
		if ( ! is_user_logged_in() || ( ! Helpers::user_can_access( 'shortcode_builder' ) && ! $is_dokan_dashboard ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$id = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		Account::instance()->delete_account( $id );
		wp_send_json_success();
	}

	public function get_access_token() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'You do not have permission to access this page' );
		}

		$account_id = ! empty( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		$authorization       = new Authorization( $account_id );
		$access_token_string = $authorization->get_access_token();
		$access_token_obj    = json_decode( $access_token_string, true );

		$access_token = $access_token_obj['access_token'];

		wp_send_json_success( $access_token );

	}

	public function remove_specific_folders() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'You do not have permission to access this page' );
		}

		$account_id = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';
		$folder_id  = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : [];

		if ( empty( $account_id ) ) {
			wp_send_json_error( 'Invalid account id' );
		}

		$accounts = Account::instance()->get_accounts();

		$specific_folders = $accounts[ $account_id ]['specific_folders'];

		$specific_folders = array_filter( $specific_folders, function ( $folder ) use ( $folder_id ) {
			return $folder['id'] != $folder_id;
		} );

		$accounts[ $account_id ]['specific_folders'] = array_values( $specific_folders );
		update_option( 'igd_accounts', $accounts );

		wp_send_json_success();

	}

	public function save_specific_folders() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'You do not have permission to access this page' );
		}

		$account_id = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';
		$folders    = ! empty( $_POST['folders'] ) ? Helpers::sanitize_array( $_POST['folders'] ) : [];

		if ( empty( $account_id ) ) {
			wp_send_json_error( 'Invalid account id' );
		}

		$accounts = Account::instance()->get_accounts();

		foreach ( $folders as &$folder ) {
			if ( empty( $folder['id'] ) || ! empty( $folder['driveId'] ) ) {
				continue;
			}

			$server_folder = App::instance( $account_id )->get_file_by_id( $folder['id'], true );

			if ( ! empty( $server_folder ) ) {
				$folder = array_merge( $folder, $server_folder );
			}
		}
		unset( $folder );

		$previous_folders = $accounts[ $account_id ]['specific_folders'] ?? [];

		$merged_folder    = array_merge( $previous_folders, $folders );
		$specific_folders = array_column( $merged_folder, null, 'id' );

		$accounts[ $account_id ]['specific_folders'] = array_values( $specific_folders );

		update_option( 'igd_accounts', $accounts );

		wp_send_json_success();
	}

	public function get_auth_url_for_scope() {

		Ajax::instance()->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'integrate-google-drive' ) );
		}

		$scope = sanitize_text_field( $_POST['scope'] ?? '' );

		$scopes = Helpers::get_scopes_by_access_level( $scope );

		try {
			$client = Client::instance()->get_client();

			if ( is_wp_error( $client ) ) {
				wp_send_json_error( $client->get_error_message() );
			}

			$client->setScopes( $scopes );

			// Pre-select the Google account when reconnecting or changing an account's access.
			$login_hint = ! empty( $_POST['login_hint'] ) ? sanitize_email( wp_unslash( $_POST['login_hint'] ) ) : '';
			if ( $login_hint ) {
				$client->setLoginHint( $login_hint );
			}

			// Add scope to state
			$state = apply_filters( 'igd_auth_state', admin_url( 'admin.php?page=integrate-google-drive&action=authorization&scope=' . urlencode( $scope ) ) );
			$client->setState( base64_encode( sanitize_url( $state ) ) );

			wp_send_json_success( $client->createAuthUrl() );

		} catch ( \Exception $e ) {
			wp_send_json_error( __( 'Failed to generate authorization URL.', 'integrate-google-drive' ) );
		}
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
