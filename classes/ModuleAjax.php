<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Module requests: saving and listing modules, pages to place them on, embed content, and the password and login screens in front of a module.
 *
 * Nonce and module helpers stay in Ajax; these handlers use Ajax::instance() for them.
 */
class ModuleAjax {

	private static $instance = null;

	public function __construct() {
		add_action( 'wp_ajax_igd_get_shortcodes', [ $this, 'get_shortcodes' ] );
		add_action( 'wp_ajax_igd_update_shortcode', [ $this, 'update_shortcode' ] );
		add_action( 'wp_ajax_igd_duplicate_shortcode', [ $this, 'duplicate_shortcode' ] );
		add_action( 'wp_ajax_igd_delete_shortcode', [ $this, 'delete_shortcode' ] );
		add_action( 'wp_ajax_igd_reset_module_defaults', [ $this, 'reset_module_defaults' ] );
		add_action( 'wp_ajax_igd_get_embed_content', [ $this, 'get_embed_content' ] );
		add_action( 'wp_ajax_igd_get_pages', [ $this, 'get_pages' ] );
		add_action( 'wp_ajax_igd_create_page', [ $this, 'create_page' ] );
		add_action( 'wp_ajax_igd_get_shortcode_content', [ $this, 'get_shortcode_content' ] );
		add_action( 'wp_ajax_nopriv_igd_get_shortcode_content', [ $this, 'get_shortcode_content' ] );
		add_action( 'wp_ajax_igd_check_module_password', [ $this, 'handle_password_protected' ] );
		add_action( 'wp_ajax_nopriv_igd_check_module_password', [ $this, 'handle_password_protected' ] );
		add_action( 'wp_ajax_igd_handle_module_login', [ $this, 'handle_module_login' ] );
		add_action( 'wp_ajax_nopriv_igd_handle_module_login', [ $this, 'handle_module_login' ] );
	}

	/**
	 * Create a new page on embed shortcode in a new page
	 *
	 * @return void
	 */
	public function create_page() {

		Ajax::instance()->check_nonce();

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

		Ajax::instance()->check_nonce();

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
		Ajax::instance()->check_nonce();

		// Check user permission.
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page.', 'integrate-google-drive' ) );
		}

		// Fetch shortcodes.
		$shortcodes = ModuleStore::get_shortcodes( false );

		wp_send_json_success( [
			'shortcodes' => $shortcodes,
			'total'      => ModuleStore::get_shortcodes_count(),
		] );
	}

	public function duplicate_shortcode() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$ids = ! empty( $_POST['ids'] ) ? Helpers::sanitize_array( $_POST['ids'] ) : [];

		$data = [];
		if ( ! empty( $ids ) ) {

			foreach ( $ids as $id ) {
				$data[] = ModuleStore::duplicate_shortcode( $id );
			}
		}

		wp_send_json_success( $data );
	}

	public function update_shortcode() {

		// Check nonce
		Ajax::instance()->check_nonce();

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

		$id = ModuleStore::update_shortcode( $data );

		$data = [
			'id'         => $id,
			'config'     => $data,
			'title'      => $data['title'],
			'status'     => $data['status'] ?? 'on',
			'type'       => $data['type'],
			'created_at' => $data['created_at'] ?? current_time( 'Y-m-d H:i:s' ),
			'updated_at' => current_time( 'mysql' ),
		];

		$response = ModuleStore::add_iso_times( $data );

		// "Set these options as Default": the ticked steps' options become the defaults for new modules of this type
		if ( ! empty( $_POST['defaults'] ) ) {
			$steps = json_decode( base64_decode( wp_unslash( $_POST['defaults'] ) ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in ModuleStore::save_defaults()

			if ( is_array( $steps ) ) {
				$response['moduleDefaults'] = (object) ModuleStore::save_defaults( $data['type'], $steps );
			}
		}

		wp_send_json_success( $response );
	}

	/**
	 * Clears the saved defaults of one builder step of a module type.
	 */
	public function reset_module_defaults() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$type = sanitize_key( $_POST['type'] ?? '' );
		$step = sanitize_key( $_POST['step'] ?? '' );

		if ( ! $type || ! $step ) {
			wp_send_json_error( __( 'Something went wrong.', 'integrate-google-drive' ) );
		}

		wp_send_json_success( [
			'moduleDefaults' => (object) ModuleStore::reset_defaults( $type, $step ),
		] );
	}

	public function delete_shortcode() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to access this page', 'integrate-google-drive' ) );
		}

		$id = ! empty( $_POST['id'] ) ? intval( $_POST['id'] ) : '';

		ModuleStore::delete_shortcode( $id );

		wp_send_json_success();
	}

	public function get_embed_content() {

		// Check nonce
		Ajax::instance()->check_nonce();

		// Check permission
		if ( ! Helpers::user_can_access( 'shortcode_builder' ) ) {
			wp_send_json_error( __( 'You do not have permission to perform this action.', 'integrate-google-drive' ) );
		}

		$data = ! empty( $_POST['data'] ) ? Helpers::sanitize_array( $_POST['data'] ) : [];

		$content = Embeds::get_embed_content( $data );
		wp_send_json_success( $content );
	}

	public function get_shortcode_content() {

		// Check nonce
		Ajax::instance()->check_nonce();

		$id = ! empty( $_POST['id'] ) ? sanitize_text_field( $_POST['id'] ) : [];
		$post_id = ! empty( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : $this->get_preview_post_id();

		if ( $post_id ) {
			Shortcode::set_context_post_id( $post_id );
		}

		$html = Shortcode::instance()->render_shortcode( [ 'id' => $id ] );

		wp_send_json_success( $html );
	}

	private function get_preview_post_id() {

		$referrer = wp_get_raw_referer();

		if ( empty( $referrer ) ) {
			return 0;
		}

		$query = [];
		parse_str( (string) wp_parse_url( $referrer, PHP_URL_QUERY ), $query );

		foreach ( [ 'post', 'post_id', 'p', 'page_id' ] as $key ) {
			if ( ! empty( $query[ $key ] ) ) {
				return absint( $query[ $key ] );
			}
		}

		return absint( url_to_postid( $referrer ) );
	}

	public function handle_module_login() {

		// Verify AJAX nonce
		Ajax::instance()->check_nonce( true );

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
		Ajax::instance()->check_nonce( true );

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

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
