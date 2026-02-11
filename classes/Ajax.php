<?php

namespace IGD;

use IGD\Updates\Migration_1_5_1;

defined( 'ABSPATH' ) || exit;

class Ajax {

	private static $instance = null;

	public function __construct() {

		/*--- Admin Actions ---*/

		// Get Shortcodes
		add_action( 'wp_ajax_igd_get_shortcodes', [ $this, 'get_shortcodes' ] );

		// Update Shortcode
		add_action( 'wp_ajax_igd_update_shortcode', [ $this, 'update_shortcode' ] );

		// Duplicate Shortcode
		add_action( 'wp_ajax_igd_duplicate_shortcode', [ $this, 'duplicate_shortcode' ] );

		// Delete Shortcode
		add_action( 'wp_ajax_igd_delete_shortcode', [ $this, 'delete_shortcode' ] );

		// Get Embed Content
		add_action( 'wp_ajax_igd_get_embed_content', [ $this, 'get_embed_content' ] );

		// Clear cache files
		add_action( 'wp_ajax_igd_clear_cache', [ $this, 'clear_cache' ] );

		// Save Settings
		add_action( 'wp_ajax_igd_save_settings', [ $this, 'save_settings' ] );

		// Get Users Data
		add_action( 'wp_ajax_igd_get_users_data', [ $this, 'get_users_data' ] );

		// Get Export Data
		add_action( 'wp_ajax_igd_get_export_data', [ $this, 'get_export_data' ] );

		// Import Data
		add_action( 'wp_ajax_igd_import_data', [ $this, 'import_data' ] );

		// Handle admin  notice
		add_action( 'wp_ajax_igd_hide_review_notice', [ $this, 'hide_review_notice' ] );

		add_action( 'wp_ajax_igd_review_feedback', [ $this, 'handle_review_feedback' ] );

		// Delete Account
		add_action( 'wp_ajax_igd_delete_account', [ $this, 'delete_account' ] );

		// get account storage usage
		add_action( 'wp_ajax_igd_get_storage', [ $this, 'get_account_storage' ] );

		// Handle Ajax
		add_action( 'wp_ajax_igd_get_parent_folders', array( $this, 'get_parent_folders' ) );

		// igd_hide_setup
		add_action( 'wp_ajax_igd_hide_setup', array( $this, 'hide_get_started_setup' ) );

		// Get auth url by scope
		add_action( 'wp_ajax_igd_get_auth_url', [ $this, 'get_auth_url_for_scope' ] );

		// Update User Folders
		add_action( 'wp_ajax_igd_update_user_folders', [ $this, 'update_user_folders' ] );

		// Get access token
		add_action( 'wp_ajax_igd_get_access_token', [ $this, 'get_access_token' ] );

		// save specific folders
		add_action( 'wp_ajax_igd_save_specific_folders', [ $this, 'save_specific_folders' ] );

		// remove specific folders
		add_action( 'wp_ajax_igd_remove_specific_folders', [ $this, 'remove_specific_folders' ] );


		/*--- Frontend Actions ---*/

		// Search Files
		add_action( 'wp_ajax_igd_search_files', [ $this, 'search_files' ] );
		add_action( 'wp_ajax_nopriv_igd_search_files', [ $this, 'search_files' ] );

		// Get child folders
		add_action( 'wp_ajax_igd_get_child_files', [ $this, 'get_child_files' ] );
		add_action( 'wp_ajax_nopriv_igd_get_child_files', [ $this, 'get_child_files' ] );

		// Get File
		add_action( 'wp_ajax_igd_get_file', [ $this, 'get_file' ] );
		add_action( 'wp_ajax_nopriv_igd_get_file', [ $this, 'get_file' ] );

		// Delete Files
		add_action( 'wp_ajax_igd_delete_files', [ $this, 'delete_files' ] );
		add_action( 'wp_ajax_nopriv_igd_delete_files', [ $this, 'delete_files' ] );

		// Preview Content
		add_action( 'wp_ajax_igd_preview', [ $this, 'preview' ] );
		add_action( 'wp_ajax_nopriv_igd_preview', [ $this, 'preview' ] );

		// Download file
		add_action( 'wp_ajax_igd_download', [ $this, 'download' ] );
		add_action( 'wp_ajax_nopriv_igd_download', [ $this, 'download' ] );

		// Get download status
		add_action( 'wp_ajax_igd_download_status', [ $this, 'get_download_status' ] );
		add_action( 'wp_ajax_nopriv_igd_download_status', [ $this, 'get_download_status' ] );

		// Get upload direct url
		add_action( 'wp_ajax_igd_get_upload_url', [ $this, 'get_upload_url' ] );
		add_action( 'wp_ajax_nopriv_igd_get_upload_url', [ $this, 'get_upload_url' ] );

		// Stream
		add_action( 'wp_ajax_igd_stream', [ $this, 'stream_content' ] );
		add_action( 'wp_ajax_nopriv_igd_stream', [ $this, 'stream_content' ] );

		// Get Files
		add_action( 'wp_ajax_igd_get_files', [ $this, 'get_files' ] );
		add_action( 'wp_ajax_nopriv_igd_get_files', [ $this, 'get_files' ] );

		// Remove uploaded files
		add_action( 'wp_ajax_igd_upload_remove_file', [ $this, 'remove_upload_file' ] );
		add_action( 'wp_ajax_nopriv_igd_upload_remove_file', [ $this, 'remove_upload_file' ] );

		// Upload post process
		add_action( 'wp_ajax_igd_file_uploaded', [ $this, 'upload_post_process' ] );
		add_action( 'wp_ajax_nopriv_igd_file_uploaded', [ $this, 'upload_post_process' ] );

		// Move File
		add_action( 'wp_ajax_igd_move_file', [ $this, 'move_file' ] );
		add_action( 'wp_ajax_nopriv_igd_move_file', [ $this, 'move_file' ] );

		// Rename File
		add_action( 'wp_ajax_igd_rename_file', [ $this, 'rename_file' ] );
		add_action( 'wp_ajax_nopriv_igd_rename_file', [ $this, 'rename_file' ] );

		// Copy Files
		add_action( 'wp_ajax_igd_copy_file', [ $this, 'copy_file' ] );
		add_action( 'wp_ajax_nopriv_igd_copy_file', [ $this, 'copy_file' ] );

		// New Folder
		add_action( 'wp_ajax_igd_new_folder', [ $this, 'new_folder' ] );
		add_action( 'wp_ajax_nopriv_igd_new_folder', [ $this, 'new_folder' ] );

		// Switch Account
		add_action( 'wp_ajax_igd_switch_account', [ $this, 'switch_account' ] );
		add_action( 'wp_ajax_nopriv_igd_switch_account', [ $this, 'switch_account' ] );

		// Create Doc
		add_action( 'wp_ajax_igd_create_doc', [ $this, 'create_doc' ] );
		add_action( 'wp_ajax_nopriv_igd_create_doc', [ $this, 'create_doc' ] );

		// Update Description
		add_action( 'wp_ajax_igd_update_description', [ $this, 'update_description' ] );
		add_action( 'wp_ajax_nopriv_igd_update_description', [ $this, 'update_description' ] );

		// Get Pages
		add_action( 'wp_ajax_igd_get_pages', [ $this, 'get_pages' ] );

		// Create Page
		add_action( 'wp_ajax_igd_create_page', [ $this, 'create_page' ] );

		// Handle migration for version 1.5.1
		add_action( 'wp_ajax_igd_run_151_migration_batch', [ $this, 'run_151_migration_batch' ] );

		add_action( 'wp_ajax_igd_get_migration_status', [ $this, 'get_migration_status' ] );
		add_action( 'wp_ajax_igd_clear_setting_migration', [ $this, 'clear_setting_migration' ] );

		// Get Shortcode Content
		add_action( 'wp_ajax_igd_get_shortcode_content', [ $this, 'get_shortcode_content' ] );
		add_action( 'wp_ajax_nopriv_igd_get_shortcode_content', [ $this, 'get_shortcode_content' ] );

		// Module Password Protected
		add_action( 'wp_ajax_igd_check_module_password', [ $this, 'handle_password_protected' ] );
		add_action( 'wp_ajax_nopriv_igd_check_module_password', [ $this, 'handle_password_protected' ] );

		// Module login
		add_action( 'wp_ajax_igd_handle_module_login', [ $this, 'handle_module_login' ] );
		add_action( 'wp_ajax_nopriv_igd_handle_module_login', [ $this, 'handle_module_login' ] );

	}

	public function handle_module_login() {

		// Verify AJAX nonce
		$this->check_nonce( true );

		// Sanitize and extract credentials
		$username = isset( $_POST['username'] ) ? sanitize_user( $_POST['username'] ) : '';
		$password = isset( $_POST['password'] ) ? $_POST['password'] : '';
		$remember = ! empty( $_POST['remember'] );

		// Validate required fields
		if ( empty( $username ) || empty( $password ) ) {
			wp_send_json_error( [ 'message' => __( 'Username and password are required.', 'integrate-google-drive' ) ] );
		}

		// Attempt login
		$user = wp_signon( [
			'user_login'    => $username,
			'user_password' => $password,
			'remember'      => $remember,
		], is_ssl() );

		if ( is_wp_error( $user ) ) {
			error_log( 'IGD Login Failed: ' . $user->get_error_message() );

			wp_send_json_error( [
				'message' => $user->get_error_message(),
			] );
		}

		// Set session cookies and user context
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, $remember );

		wp_send_json_success();

	}

	public function handle_password_protected() {

		// Check nonce
		$this->check_nonce( true );

		$shortcode_id = ! empty( $_POST['shortcodeId'] ) ? sanitize_text_field( $_POST['shortcodeId'] ) : '';
		$password     = ! empty( $_POST['password'] ) ? sanitize_text_field( $_POST['password'] ) : '';

		$shortcode_data = Shortcode::get_shortcode_data( $shortcode_id );

		if ( empty( $shortcode_data ) ) {
			wp_send_json_error( 'Invalid shortcode' );
		}

		$shortcode_password = $shortcode_data['password'] ?? '';

		if ( $password != $shortcode_password ) {
			wp_send_json_error( 'Invalid password' );
		}

		// Set module check cookie
		Restrictions::instance()->set_module_password( $shortcode_id );

		$shortcode_content = Shortcode::instance()->render_shortcode( [], $shortcode_data );

		wp_send_json_success( $shortcode_content );

	}

	public function update_user_folders() {

		// Check nonce
		$this->check_nonce();

		// Check performance
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$user_id = ! empty( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
		$folders = ! empty( $_POST['folders'] ) ? Helpers::sanitize_array( $_POST['folders'] ) : [];

		update_user_meta( $user_id, 'igd_folders', $folders );

		wp_send_json_success();
	}

	public function get_access_token() {

		$this->check_nonce();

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

		$this->check_nonce();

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

		$this->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'You do not have permission to access this page' );
		}

		$account_id = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';
		$folders    = ! empty( $_POST['folders'] ) ? Helpers::sanitize_array( $_POST['folders'] ) : [];

		if ( empty( $account_id ) ) {
			wp_send_json_error( 'Invalid account id' );
		}

		$accounts = Account::instance()->get_accounts();

		$previous_folders = $accounts[ $account_id ]['specific_folders'] ?? [];

		$merged_folder    = array_merge( $previous_folders, $folders );
		$specific_folders = array_column( $merged_folder, null, 'id' );

		$accounts[ $account_id ]['specific_folders'] = array_values( $specific_folders );

		update_option( 'igd_accounts', $accounts );

		wp_send_json_success();
	}

	public function get_auth_url_for_scope() {

		$this->check_nonce();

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

			// Add scope to state
			$state = apply_filters( 'igd_auth_state', admin_url( 'admin.php?page=integrate-google-drive&action=authorization&scope=' . urlencode( $scope ) ) );
			$client->setState( base64_encode( sanitize_url( $state ) ) );

			wp_send_json_success( $client->createAuthUrl() );

		} catch ( \Exception $e ) {
			wp_send_json_error( __( 'Failed to generate authorization URL.', 'integrate-google-drive' ) );
		}
	}

	public function clear_setting_migration() {

		$this->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'integrate-google-drive' ) );
		}

		$settings = get_option( 'igd_settings', [] );

		$settings['shouldMigrate'] = false;

		update_option( 'igd_settings', $settings );

		wp_send_json_success( __( 'Migration status cleared successfully.', 'integrate-google-drive' ) );
	}

	public function hide_get_started_setup() {

		$this->check_nonce();

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied', 'integrate-google-drive' ) );
		}

		delete_option( 'igd_show_setup' );

		wp_send_json_success( __( 'Setup hidden successfully.', 'integrate-google-drive' ) );
	}

	public function run_151_migration_batch() {

		$this->check_nonce();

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

		$this->check_nonce();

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
	 * Create a new page on embed shortcode in a new page
	 *
	 * @return void
	 */
	public function create_page() {

		$this->check_nonce();

		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'integrate-google-drive' ) );
		}

		$title        = sanitize_text_field( $_POST['title'] ?? '' );
		$shortcode_id = sanitize_text_field( $_POST['id'] ?? '' );

		$post_type = 'page';

		// Check if block editor is enabled for this post-type
		if ( function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( $post_type ) ) {
			$content = sprintf( '<!-- wp:igd/shortcodes {"id":%d} /-->', $shortcode_id );
		} else {
			$content = sprintf( '[integrate_google_drive id="%d"]', $shortcode_id );
		}

		$page_id = wp_insert_post( [
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => 'draft',
			'post_type'    => $post_type,
		] );

		if ( is_wp_error( $page_id ) ) {
			wp_send_json_error( $page_id->get_error_message() );
		}

		wp_send_json_success( [
			'id'    => $page_id,
			'title' => $title,
		] );
	}

	public function get_pages() {

		$this->check_nonce();

		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'integrate-google-drive' ) );
		}

		$pages = get_posts( [
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => 999,
			'fields'         => [ 'ID', 'post_title' ],
		] );

		if ( empty( $pages ) ) {
			wp_send_json_success( [] );
		}

		$formatted = array_map( function ( $page ) {
			return [
				'id'    => $page->ID,
				'title' => esc_html( $page->post_title ),
			];
		}, $pages );

		wp_send_json_success( $formatted );
	}

	public function get_shortcodes() {

		// Verify nonce for security.
		$this->check_nonce();

		// Check user permission.
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page.', 'integrate-google-drive' ) );
		}

		// Fetch shortcodes.
		$shortcodes = Shortcode::get_shortcodes();

		wp_send_json_success( [
			'shortcodes' => $shortcodes,
			'total'      => Shortcode::get_shortcodes_count(),
		] );
	}

	public function duplicate_shortcode() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$ids = ! empty( $_POST['ids'] ) ? Helpers::sanitize_array( $_POST['ids'] ) : [];

		$data = [];
		if ( ! empty( $ids ) ) {

			foreach ( $ids as $id ) {
				$data[] = Shortcode::duplicate_shortcode( $id );
			}
		}

		wp_send_json_success( $data );
	}

	public function update_shortcode() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$data = ! empty( $_POST['data'] ) ? json_decode( base64_decode( $_POST['data'] ), true ) : [];

		if ( empty( $data['type'] ) ) {
			$data['type'] = 'browser';
		}

		// If title is empty, set default title
		if ( empty( $data['title'] ) ) {
			$data['title'] = Helpers::get_module_types( $data['type'] )['title'];
		}

		$id = Shortcode::update_shortcode( $data );

		$data = [
			'id'         => $id,
			'config'     => $data,
			'title'      => $data['title'],
			'status'     => $data['status'] ?? 'on',
			'type'       => $data['type'],
			'created_at' => $data['created_at'] ?? current_time( 'Y-m-d H:i:s' ),
		];

		wp_send_json_success( $data );
	}

	public function delete_shortcode() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$id = ! empty( $_POST['id'] ) ? intval( $_POST['id'] ) : '';

		Shortcode::delete_shortcode( $id );

		wp_send_json_success();
	}

	public function get_embed_content() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action.', 'integrate-google-drive' ) );
		}

		$data = ! empty( $_POST['data'] ) ? Helpers::sanitize_array( $_POST['data'] ) : [];

		$content = Helpers::get_embed_content( $data );
		wp_send_json_success( $content );
	}

	public function get_shortcode_content() {

		// Check nonce
		$this->check_nonce();

		$id = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : [];

		$html = Shortcode::instance()->render_shortcode( [ 'id' => $id ] );

		wp_send_json_success( $html );
	}

	public function hide_review_notice() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		update_option( 'igd_rating_notice', 'off' );

		wp_send_json_success();
	}

	public function handle_review_feedback() {

		// Check nonce
		$this->check_nonce();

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
		$this->check_nonce();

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

	public function clear_cache() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		Helpers::delete_cache();

		wp_send_json_success();
	}

	public function get_account_storage() {

		// Check nonce
		$this->check_nonce();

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
		$this->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$type = ! empty( $_POST['$type'] ) ? sanitize_text_field( $_POST['$type'] ) : 'all';

		$export_data = array();

		// Settings
		if ( 'all' == $type || 'settings' == $type ) {
			$export_data['settings'] = Helpers::get_settings();
		}

		// Shortcodes
		if ( 'all' == $type || 'shortcodes' == $type ) {
			$export_data['shortcodes'] = Shortcode::get_shortcodes();
		}


		// User Private Files
		if ( 'all' == $type || 'user_files' == $type ) {
			$user_files = array();
			$users      = get_users();
			foreach ( $users as $user ) {
				$folders                 = get_user_meta( $user->ID, 'igd_folders', true );
				$user_files[ $user->ID ] = ! empty( $folders ) ? $folders : array();
			}
			$export_data['user_files'] = $user_files;
		}

		wp_send_json_success( $export_data );
	}

	public function import_data() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$json_string  = ! empty( $_POST['data'] ) ? stripslashes( $_POST['data'] ) : [];
		$json_decoded = json_decode( $json_string, 1 );

		$return_data = [];

		foreach ( $json_decoded as $key => $data ) {

			if ( empty( $data ) ) {
				continue;
			}

			if ( 'settings' == $key ) {
				update_option( 'igd_settings', $data );

				$return_data['settings'] = $data;
			}

			if ( 'shortcodes' == $key ) {
				foreach ( $data as $shortcode ) {
					Shortcode::update_shortcode( $shortcode, true );
				}
			}

			if ( 'user_files' == $key ) {
				foreach ( $data as $user_id => $files ) {
					update_user_meta( $user_id, 'igd_folders', $files );
				}
			}

			do_action( 'igd_import_data', $key, $data );

		}

		wp_send_json_success( $return_data );

	}

	public function save_settings() {

		// Check nonce
		$this->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'settings' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$settings = ! empty( $_POST['settings'] ) ? json_decode( base64_decode( ( $_POST['settings'] ) ), true ) : [];

		update_option( 'igd_settings', $settings );

		wp_send_json_success();
	}

	public function delete_account() {
		// Check nonce
		$this->check_nonce();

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

	/**
	 * Get the Google Drive files and folders
	 *
	 * @return void
	 */
	public function get_files() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$posted = ! empty( $_POST['data'] ) ? Helpers::sanitize_array( $_POST['data'] ) : [];

		$active_account_id = Account::instance()->get_active_account_id();
		if ( empty( $active_account_id ) ) {
			wp_send_json_error( __( 'No active account found', 'integrate-google-drive' ) );
		}

		$args = [
			'folder'      => [
				'id'        => Account::instance()->get_root_id( $active_account_id ),
				'accountId' => $active_account_id,
			],
			'sort'        => [
				'sortBy'        => 'name',
				'sortDirection' => 'asc'
			],
			'from_server' => false,
			'filters'     => [],
		];

		// Merge request params
		$args = wp_parse_args( $posted, $args );

		$folder     = $args['folder'];
		$account_id = ! empty( $folder['accountId'] ) ? $folder['accountId'] : $active_account_id;

		$refresh = ! empty( $args['refresh'] );

		// Check if shortcut folder
		if ( ! empty( $folder['shortcutDetails'] ) ) {
			$args['folder']['id'] = $folder['shortcutDetails']['targetId'];
		}

//		$transient = get_transient( 'igd_latest_fetch_' . $folder['id'] );

		// Reset cache and get new files
		if ( $refresh /* || ! $transient */ ) {
			$args['from_server'] = true;
			Helpers::delete_cache( [ $folder['id'] ] );

//			$refresh_args = $args;
//			$refresh_args['from_server'] = true;
//			$data = App::instance( $account_id )->get_files( $refresh_args );
//			if ( ! $transient ) {
//				set_transient( 'igd_latest_fetch_' . $folder['id'], true, 2 * HOUR_IN_SECONDS );
//			}

		}

		$data = App::instance( $account_id )->get_files( $args );

		if ( ! empty( $data['error'] ) ) {
			wp_send_json_success( $data );
		}

		// Get breadcrumbs
		if ( empty( $posted['skipBreadcrumbs'] ) ) {
			$data['breadcrumbs'] = Helpers::get_breadcrumb( $folder );
		}

		wp_send_json_success( $data );

	}

	public function search_files() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$posted = ! empty( $_POST ) ? Helpers::sanitize_array( $_POST ) : [];

		$account_id = ! empty( $posted['accountId'] ) ? sanitize_text_field( $posted['accountId'] ) : '';

		$files = Search::instance( $account_id )->get_files( $posted );

		wp_send_json_success( $files );
	}

	public function get_child_files() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$posted = ! empty( $_POST ) ? Helpers::sanitize_array( $_POST ) : [];
		$folder = ! empty( $posted['folder'] ) ? $posted['folder'] : [];

		$files = Helpers::get_all_child_folders( $folder );

		wp_send_json_success( $files );
	}

	public function get_file() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$file_id    = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		$account_id = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';

		$file = App::instance( $account_id )->get_file_by_id( $file_id );

		wp_send_json_success( $file );
	}

	public function get_parent_folders() {

		$this->check_nonce();

		if ( empty( $_POST['folder'] ) ) {
			return;
		}

		$folder = Helpers::sanitize_array( $_POST['folder'] );

		$folders = Helpers::get_grouped_parent_folders( $folder );

		wp_send_json_success( $folders );
	}

	public function delete_files() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Shortcode::can_do( 'delete_files' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$file_ids   = ! empty( $_POST['file_ids'] ) ? Helpers::sanitize_array( $_POST['file_ids'] ) : [];
		$account_id = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';

		wp_send_json_success( App::instance( $account_id )->delete( $file_ids ) );
	}

	public function new_folder() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Shortcode::can_do( 'new_folder' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$folder_name = ! empty( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : '';
		$parent_id   = ! empty( $_POST['parent_id'] ) ? sanitize_text_field( $_POST['parent_id'] ) : '';
		$account_id  = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';

		$new_folder = App::instance( $account_id )->new_folder( $folder_name, $parent_id );

		wp_send_json_success( $new_folder );
	}

	public function create_doc() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Shortcode::can_do( 'create_doc' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$name       = ! empty( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : 'Untitled';
		$type       = ! empty( $_POST['type'] ) ? sanitize_text_field( $_POST['type'] ) : 'doc';
		$account_id = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';
		$folder_id  = ! empty( $_POST['folder_id'] ) ? sanitize_text_field( $_POST['folder_id'] ) : Account::instance()->get_root_id( $account_id );


		$mime_type = 'application/vnd.google-apps.document';
		if ( $type == 'sheet' ) {
			$mime_type = 'application/vnd.google-apps.spreadsheet';
		} elseif ( $type == 'slide' ) {
			$mime_type = 'application/vnd.google-apps.presentation';
		}

		try {
			$item = App::instance( $account_id )->getService()->files->create(
				new \IGDGoogle_Service_Drive_DriveFile( [
					'name'     => $name,
					'mimeType' => $mime_type,
					'parents'  => [ $folder_id ],
				] ), [
				'fields'            => '*',
				'supportsAllDrives' => true,
			] );

			// add new folder to cache
			$file = Helpers::file_map( $item, $account_id );

			// Insert log
			do_action( 'igd_insert_log', [
				'type'       => 'create',
				'file_id'    => $file['id'],
				'account_id' => $account_id,
				'file_name'  => $file['name'],
				'file_type'  => $file['type'],
			] );

			wp_send_json_success( $file );

		} catch ( \Exception $e ) {
			wp_send_json_error( array( 'error' => $e->getMessage() ) );
		}


	}

	public function copy_file() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Shortcode::can_do( 'move_copy' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$files      = ! empty( $_POST['files'] ) ? Helpers::sanitize_array( $_POST['files'] ) : [];
		$folder_id  = ! empty( $_POST['folder_id'] ) ? sanitize_text_field( $_POST['folder_id'] ) : '';
		$account_id = ! empty( $files[0]['accountId'] ) ? sanitize_text_field( $files[0]['accountId'] ) : '';

		$copied_files = App::instance( $account_id )->copy( $files, $folder_id );

		wp_send_json_success( $copied_files );
	}

	public function move_file() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Shortcode::can_do( 'move_copy' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$file_ids   = ! empty( $_POST['file_ids'] ) ? Helpers::sanitize_array( $_POST['file_ids'] ) : '';
		$folder_id  = ! empty( $_POST['folder_id'] ) ? sanitize_text_field( $_POST['folder_id'] ) : '';
		$account_id = ! empty( $_POST['account_id'] ) ? sanitize_text_field( $_POST['account_id'] ) : '';

		wp_send_json_success( App::instance( $account_id )->move_file( $file_ids, $folder_id ) );
	}

	public function rename_file() {

		// Check nonce
		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Shortcode::can_do( 'rename' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action', 'integrate-google-drive' ) );
		}

		$name       = ! empty( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : '';
		$file_id    = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		$account_id = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';

		wp_send_json_success( App::instance( $account_id )->rename( $name, $file_id ) );
	}

	public function switch_account() {

		// Check nonce
		$this->check_nonce();

		// set current shortcode data
		$this->set_current_shortcode_data();

		// Check permission
		if ( ! Helpers::user_can_access( 'file_browser' ) && ! Shortcode::can_do( 'switch_account' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$id = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		Account::instance()->set_active_account_id( $id );

		wp_send_json_success();
	}

	public function preview() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$file_id    = sanitize_text_field( $_REQUEST['file_id'] );
		$account_id = sanitize_text_field( $_REQUEST['account_id'] );

		$popout = true;
		if ( isset( $_REQUEST['popout'] ) ) {
			$popout = filter_var( $_REQUEST['popout'], FILTER_VALIDATE_BOOLEAN );
		}

		if ( ! empty( $_REQUEST['direct_link'] ) ) {
			$popout = false;
		}

		$download = true;
		if ( isset( $_REQUEST['download'] ) ) {
			$download = filter_var( $_REQUEST['download'], FILTER_VALIDATE_BOOLEAN );
		}

		$app  = App::instance( $account_id );
		$file = $app->get_file_by_id( $file_id );

		$preview_url = Helpers::get_embed_url( $file, false, false, true, $popout, $download );

		if ( ! $preview_url ) {
			wp_send_json_error( 'Something went wrong! Preview is not available' );
		}

		wp_redirect( $preview_url );

		exit();
	}

	public function remove_upload_file() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$id         = ! empty( $_POST['id'] ) ? $_POST['id'] : '';
		$account_id = ! empty( $_POST['account_id'] ) ? $_POST['account_id'] : '';

		$is_woocommerce = ! empty( $_POST['isWooCommerceUploader'] ) ? filter_var( $_POST['isWooCommerceUploader'], FILTER_VALIDATE_BOOLEAN ) : false;
		$product_id     = ! empty( $_POST['wcProductId'] ) ? sanitize_text_field( $_POST['wcProductId'] ) : 0;
		$item_id        = ! empty( $_POST['wcItemId'] ) ? intval( $_POST['wcItemId'] ) : 0;

		// Remove uploaded files from Google Drive
		App::instance( $account_id )->delete( [ $id ] );

		// Remove uploaded files from woocommerce order meta-data
		if ( $is_woocommerce ) {

			if ( $item_id ) {
				$files = array_filter( wc_get_order_item_meta( $item_id, '_igd_files', false ) );

				if ( ! empty( $files ) ) {
					foreach ( $files as $key => $file ) {
						if ( $file['id'] === $id ) {
							unset( $files[ $key ] );
						}
					}

					wc_update_order_item_meta( $item_id, '_igd_files', $files );
				}
			} else {

				//Remove uploaded files from wc session
				$files = WC()->session->get( 'igd_product_files_' . $product_id, [] );
				if ( ! empty( $files ) ) {

					foreach ( $files as $key => $file ) {
						if ( $file['id'] === $id ) {
							unset( $files[ $key ] );
						}
					}

					WC()->session->set( 'igd_product_files_' . $product_id, $files );

				}
			}
		}

		wp_send_json_success( [
			'success' => true,
		] );
	}

	public function upload_post_process() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$file       = ! empty( $_POST['file'] ) ? Helpers::sanitize_array( $_POST['file'] ) : [];
		$account_id = ! empty( $file['accountId'] ) ? sanitize_text_field( $file['accountId'] ) : '';

		$formatted_file = Uploader::instance( $account_id )->upload_post_process( $file );

		// Save uploaded files in the order meta-data for order-received page and my-account page
		$item_id    = ! empty( $_POST['wcItemId'] ) ? intval( $_POST['wcItemId'] ) : false;
		$product_id = ! empty( $_POST['wcProductId'] ) ? intval( $_POST['wcProductId'] ) : false;

		if ( $item_id ) {
			if ( function_exists( 'wc_add_order_item_meta' ) ) {
				wc_add_order_item_meta( $item_id, '_igd_files', $file );
			}
		} elseif ( $product_id ) {
			// Save uploaded files in the session for checkout page
			if ( function_exists( 'WC' ) ) {

				if ( ! WC()->session->has_session() ) {
					WC()->session->set_customer_session_cookie( true );
				}

				$files = WC()->session->get( 'igd_product_files_' . $product_id, [] );

				$files[] = $file;

				WC()->session->set( 'igd_product_files_' . $product_id, $files );

			}
		}

		do_action( 'igd_insert_log', [
			'type'       => 'upload',
			'file_id'    => $formatted_file['id'],
			'account_id' => $account_id,
			'file_name'  => $formatted_file['name'],
			'file_type'  => $formatted_file['type'],
		] );

		do_action( 'igd_upload_post_process', $formatted_file, $account_id );

		wp_send_json_success( $formatted_file );

	}

	public function get_upload_url() {

		// Only check the global igd nonce
		if ( ! check_ajax_referer( 'igd', 'nonce' ) ) {
			wp_send_json_error( __( 'Invalid nonce', 'integrate-google-drive' ) );
		}

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$data       = ! empty( $_POST['data'] ) ? Helpers::sanitize_array( $_POST['data'] ) : [];
		$account_id = ! empty( $data['accountId'] ) ? sanitize_text_field( $data['accountId'] ) : '';

		$url = Uploader::instance( $account_id )->get_resume_url( $data );

		if ( isset( $url['error'] ) ) {
			error_log( $url['error'] );

			wp_send_json_error( $url );
		}

		wp_send_json_success( $url );
	}

	public function download() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		$file_id = ! empty( $_REQUEST['id'] ) ? sanitize_text_field( $_REQUEST['id'] ) : '';

		$file_ids   = ! empty( $_REQUEST['file_ids'] ) ? json_decode( base64_decode( sanitize_text_field( $_REQUEST['file_ids'] ) ) ) : [];
		$request_id = ! empty( $_REQUEST['request_id'] ) ? sanitize_text_field( $_REQUEST['request_id'] ) : '';

		$account_id = ! empty( $_REQUEST['accountId'] ) ? sanitize_text_field( $_REQUEST['accountId'] ) : '';
		$mimetype   = ! empty( $_REQUEST['mimetype'] ) ? sanitize_text_field( $_REQUEST['mimetype'] ) : false;

		if ( ! empty( $file_ids ) ) {
			Helpers::download_zip( $file_ids, $request_id, $account_id );
		} elseif ( ! empty( $file_id ) ) {
			Download::instance( $file_id, $account_id, $mimetype )->start_download();
		} else {
			wp_send_json_error( __( 'File not found', 'integrate-google-drive' ) );
		}

		exit();

	}

	public function get_download_status() {
		// Check nonce
		$this->check_nonce();

		$id     = ! empty( $_REQUEST['id'] ) ? sanitize_text_field( $_REQUEST['id'] ) : '';
		$status = get_transient( 'igd_download_status_' . $id );

		wp_send_json_success( $status );
	}

	public function update_description() {

		$this->check_nonce();

		$id          = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : '';
		$account_id  = ! empty( $_POST['accountId'] ) ? sanitize_text_field( $_POST['accountId'] ) : '';
		$description = ! empty( $_POST['description'] ) ? sanitize_text_field( $_POST['description'] ) : '';
		$item_id     = ! empty( $_POST['wcItemId'] ) ? intval( $_POST['wcItemId'] ) : false;
		$product_id  = ! empty( $_POST['wcProductId'] ) ? intval( $_POST['wcProductId'] ) : false;

		$updated_file = App::instance( $account_id )->update_description( $id, $description );

		if ( $item_id ) {
			if ( function_exists( 'wc_add_order_item_meta' ) ) {
				wc_add_order_item_meta( $item_id, '_igd_files', $updated_file );
			}
		} elseif ( $product_id ) {
			// Save uploaded files in the session for checkout page
			if ( function_exists( 'WC' ) ) {

				$files = WC()->session->get( 'igd_product_files_' . $product_id, [] );

				foreach ( $files as $key => $file ) {
					if ( $file['id'] === $id ) {
						$files[ $key ] = $updated_file;
					}
				}

				WC()->session->set( 'igd_product_files_' . $product_id, $files );

			}
		}

		wp_send_json_success( $updated_file );

	}

	public function stream_content() {

		$this->check_nonce();

		// Set current shortcode data
		$this->set_current_shortcode_data();

		// Get posted data
		$file_id      = ! empty( $_REQUEST['id'] ) ? sanitize_text_field( $_REQUEST['id'] ) : '';
		$account_id   = ! empty( $_REQUEST['account_id'] ) ? sanitize_text_field( $_REQUEST['account_id'] ) : '';
		$ignore_limit = ! empty( $_REQUEST['ignore_limit'] );

		Stream::instance( $file_id, $account_id, $ignore_limit )->stream_content();

		exit();
	}

	public function check_nonce( $flexible = false ) {

		// Check cross-site request forgery
		$enabled_cross_domain_verification = Helpers::get_settings( 'crossDomainVerification' );

		if ( $enabled_cross_domain_verification ) {
			$refer = Helpers::get_referrer();

			if ( ! empty( $refer ) ) {
				$refer_host  = parse_url( $refer, PHP_URL_HOST );
				$origin_host = parse_url( get_site_url(), PHP_URL_HOST );

				if ( ! empty( $refer_host ) && 0 !== strcasecmp( $refer_host, $origin_host ) ) {
					wp_send_json_error( __( 'Cross-site request forgery detected', 'integrate-google-drive' ) );

					exit;
				}
			}
		}

		// Check if nonce verification is enabled
		$enabled_nonce_verification = Helpers::get_settings( 'nonceVerification', true );
		$nonce_action               = $flexible || is_user_logged_in() ? 'igd' : 'igd-shortcode-nonce';

		if ( $enabled_nonce_verification && ! check_ajax_referer( $nonce_action, 'nonce', false ) ) {
			wp_send_json_error( __( 'Invalid nonce', 'integrate-google-drive' ) );
		}

	}

	public function set_current_shortcode_data() {
		if ( ! empty( $_REQUEST['shortcodeId'] ) ) {
			$shortcode_id = sanitize_text_field( $_REQUEST['shortcodeId'] );
			Shortcode::set_current_shortcode( $shortcode_id );
		}
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self;
		}

		return self::$instance;
	}

}