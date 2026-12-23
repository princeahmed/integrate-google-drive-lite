<?php

namespace IGD;

defined( 'ABSPATH' ) || exit();

/**
 * User Folders: the admin page API, automatic folder triggers, rules and
 * background checks for the folders linked to each WordPress user.
 *
 * Linked folders live in the `igd_folders` user meta (array of Drive files).
 * Extra per-folder flags kept in that array:
 * - igdShared  bool  the folder was shared with the user's email from here
 * Missing folders found by the daily check are kept in `igd_folders_missing` (ids).
 */
class UserFolders {

	const META         = 'igd_folders';
	const META_MISSING = 'igd_folders_missing';
	const META_BYTES   = 'igd_uploaded_bytes';
	const WOO_ENDPOINT = 'igd-my-files';

	protected static $instance = null;

	public function __construct() {

		$actions = [
			'igd_uf_list'          => 'ajax_list',
			'igd_uf_user'          => 'ajax_user',
			'igd_uf_create'        => 'ajax_create',
			'igd_uf_set_folders'   => 'ajax_set_folders',
			'igd_uf_share'         => 'ajax_share',
			'igd_uf_check'         => 'ajax_check',
			'igd_uf_missing_ids'   => 'ajax_missing_ids',
			'igd_uf_save_settings' => 'ajax_save_settings',
			'igd_uf_export'        => 'ajax_export',
			'igd_uf_import'        => 'ajax_import',
			'igd_uf_create_page'   => 'ajax_create_page',
		];

		foreach ( $actions as $action => $method ) {
			add_action( "wp_ajax_{$action}", [ $this, $method ] );
		}

		add_filter( 'igd_localize_data', [ $this, 'localize' ], 10, 2 );

		if ( ! self::is_pro() ) {
			return;
		}

		// Automatic folders
		add_action( 'user_register', [ $this, 'on_register' ], 20 );
		add_action( 'gform_user_registered', [ $this, 'on_register' ], 20 );
		add_action( 'wp_login', [ $this, 'on_login' ], 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'on_order' ], 20 );
		add_action( 'woocommerce_order_status_processing', [ $this, 'on_order' ], 20 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'on_order' ], 20 );

		// User deleted
		add_action( 'delete_user', [ $this, 'on_delete_user' ] );

		// Storage limit
		add_filter( 'igd_upload_url_check', [ $this, 'check_storage_limit' ], 10, 3 );
		add_action( 'igd_upload_post_process', [ $this, 'count_upload' ], 10, 2 );

		// Background checks
		add_action( 'init', [ $this, 'schedule' ] );
		add_action( 'igd_uf_daily_check', [ $this, 'cron_check_folders' ] );
		add_action( 'igd_uf_notify', [ $this, 'cron_notify' ] );

		// WooCommerce "My files" tab
		if ( self::setting( 'privateFolderWooTab' ) ) {
			add_action( 'init', [ $this, 'woo_endpoint' ] );
			add_filter( 'woocommerce_account_menu_items', [ $this, 'woo_menu' ] );
			add_action( 'woocommerce_account_' . self::WOO_ENDPOINT . '_endpoint', [ $this, 'woo_content' ] );
			add_filter( 'woocommerce_get_query_vars', [ $this, 'woo_query_vars' ] );
		}
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	public static function is_pro() {
		return function_exists( 'igd_fs' ) && igd_fs()->can_use_premium_code__premium_only();
	}

	public static function setting( $key, $default = null ) {
		$settings = Settings::all();

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}

		$defaults = self::defaults();

		return array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $default;
	}

	/**
	 * Defaults for the settings this page owns, including values migrated from older options.
	 */
	public static function defaults() {
		$settings = Settings::all();

		return [
			'autoPrivateFolders'             => false,
			'privateFolderTriggers'          => [ 'register' ],
			'privateFolderRoles'             => [ 'editor', 'contributor', 'author' ],
			'nameTemplate'                   => '%user_login% (%user_email%)',
			'parentFolder'                   => null,
			'templateFolder'                 => null,
			'mergeFolders'                   => true,
			'sharePrivateFolder'             => false,
			'privateFoldersInAdminDashboard' => false,
			'privateFolderOnDelete'          => ! empty( $settings['deleteAutoPrivateFolders'] ) ? 'delete' : 'keep',
			'privateFolderArchive'           => null,
			'privateFolderNotify'            => false,
			'privateFolderStorageLimit'      => '',
			'privateFolderCheck'             => true,
			'privateFolderWooTab'            => false,
		];
	}

	public static function settings() {
		$out = [];
		foreach ( self::defaults() as $key => $default ) {
			$out[ $key ] = self::setting( $key, $default );
		}

		return $out;
	}

	protected function guard( $needs_pro = false ) {
		Ajax::instance()->check_nonce();

		if ( ! Helpers::user_can_access( 'private_files' ) ) {
			wp_send_json_error( __( 'You do not have permission to manage user folders.', 'integrate-google-drive' ) );
		}

		if ( $needs_pro && ! self::is_pro() ) {
			wp_send_json_error( __( 'Linking folders to users is a PRO feature.', 'integrate-google-drive' ) );
		}
	}

	public static function get_folders( $user_id ) {
		return array_values( array_filter(
			(array) get_user_meta( $user_id, self::META, true ),
			static fn( $f ) => is_array( $f ) && ! empty( $f['id'] )
		) );
	}

	public static function set_folders( $user_id, $folders ) {
		$clean = [];
		$seen  = [];

		foreach ( (array) $folders as $folder ) {
			if ( ! is_array( $folder ) || empty( $folder['id'] ) || isset( $seen[ $folder['id'] ] ) ) {
				continue;
			}
			$seen[ $folder['id'] ] = true;
			$clean[]               = $folder;
		}

		if ( empty( $clean ) ) {
			delete_user_meta( $user_id, self::META );
		} else {
			update_user_meta( $user_id, self::META, $clean );
		}

		// Missing ids only for folders that are still linked
		$missing = array_values( array_intersect( (array) get_user_meta( $user_id, self::META_MISSING, true ), array_keys( $seen ) ) );
		if ( empty( $missing ) ) {
			delete_user_meta( $user_id, self::META_MISSING );
		} else {
			update_user_meta( $user_id, self::META_MISSING, $missing );
		}

		return $clean;
	}

	/**
	 * Does the user have one of the roles allowed to get a folder automatically?
	 */
	public static function role_allowed( $user ) {
		$roles = (array) self::setting( 'privateFolderRoles' );

		if ( in_array( 'all', $roles, true ) ) {
			return true;
		}

		return ! empty( array_intersect( (array) $user->roles, $roles ) );
	}

	protected static function role_labels( $user ) {
		$wp_roles = wp_roles();
		$labels   = [];

		foreach ( (array) $user->roles as $role ) {
			if ( isset( $wp_roles->role_names[ $role ] ) ) {
				$labels[] = translate_user_role( $wp_roles->role_names[ $role ] );
			}
		}

		return $labels ? implode( ', ', $labels ) : _x( 'None', 'No user roles', 'integrate-google-drive' );
	}

	protected static function logs_table() {
		global $wpdb;

		return $wpdb->prefix . 'integrate_google_drive_logs';
	}

	protected static function last_activity( $user ) {
		global $wpdb;

		$table = self::logs_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT type, file_name, created_at FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user->ID ) );

		if ( $row ) {
			$verbs = [
				'upload'   => __( 'Uploaded %s', 'integrate-google-drive' ),
				'download' => __( 'Downloaded %s', 'integrate-google-drive' ),
				'preview'  => __( 'Viewed %s', 'integrate-google-drive' ),
				'stream'   => __( 'Played %s', 'integrate-google-drive' ),
				'delete'   => __( 'Deleted %s', 'integrate-google-drive' ),
				'rename'   => __( 'Renamed %s', 'integrate-google-drive' ),
				'move'     => __( 'Moved %s', 'integrate-google-drive' ),
				'folder'   => __( 'Created folder %s', 'integrate-google-drive' ),
			];
			$verb = $verbs[ $row->type ] ?? __( 'Used %s', 'integrate-google-drive' );

			return [
				'label' => sprintf( $verb, wp_html_excerpt( (string) $row->file_name, 28, '…' ) ),
				'when'  => self::ago( strtotime( $row->created_at ) ),
				'time'  => strtotime( $row->created_at ),
			];
		}

		$last_login = (int) get_user_meta( $user->ID, 'igd_last_login', true );

		if ( $last_login ) {
			return [ 'label' => __( 'Signed in', 'integrate-google-drive' ), 'when' => self::ago( $last_login ), 'time' => $last_login ];
		}

		return [
			'label' => __( 'No activity yet', 'integrate-google-drive' ),
			'when'  => sprintf( __( 'Joined %s', 'integrate-google-drive' ), self::ago( strtotime( $user->user_registered ) ) ),
			'time'  => 0,
		];
	}

	protected static function ago( $time ) {
		if ( ! $time ) {
			return '';
		}

		$diff = time() - $time;

		if ( $diff < DAY_IN_SECONDS * 7 ) {
			return sprintf( __( '%s ago', 'integrate-google-drive' ), human_time_diff( $time, time() ) );
		}

		return date_i18n( get_option( 'date_format' ), $time );
	}

	protected static function format_user( $user ) {
		$folders = self::get_folders( $user->ID );
		$missing = (array) get_user_meta( $user->ID, self::META_MISSING, true );

		foreach ( $folders as &$folder ) {
			$folder['missing'] = in_array( $folder['id'], $missing, true );
			$folder['shared']  = ! empty( $folder['igdShared'] );
		}

		return [
			'id'       => (int) $user->ID,
			'name'     => $user->display_name ?: $user->user_login,
			'username' => $user->user_login,
			'email'    => $user->user_email,
			'avatar'   => get_avatar_url( $user->ID, [ 'size' => 72, 'default' => '404' ] ),
			'hasAvatar' => self::has_gravatar( $user ),
			'role'     => self::role_labels( $user ),
			'roles'    => array_values( (array) $user->roles ),
			'folders'  => $folders,
			'problem'  => ! empty( array_filter( $folders, static fn( $f ) => $f['missing'] ) ),
			'activity' => self::last_activity( $user ),
			'joined'   => date_i18n( 'M Y', strtotime( $user->user_registered ) ),
		];
	}

	/**
	 * Only real custom avatars are shown; everybody else gets initials.
	 */
	protected static function has_gravatar( $user ) {
		$data = get_avatar_data( $user->ID, [ 'default' => '404' ] );

		return ! empty( $data['found_avatar'] ) && false === strpos( (string) ( $data['url'] ?? '' ), 'gravatar.com' );
	}

	/**
	 * Meta query for the list filters.
	 */
	protected static function filter_meta_query( $filter ) {
		$has_folder = [
			'relation' => 'AND',
			[ 'key' => self::META, 'compare' => 'EXISTS' ],
			[ 'key' => self::META, 'value' => 'a:0:{}', 'compare' => '!=' ],
			[ 'key' => self::META, 'value' => '', 'compare' => '!=' ],
		];

		switch ( $filter ) {
			case 'with':
				return $has_folder;
			case 'none':
				return [
					'relation' => 'OR',
					[ 'key' => self::META, 'compare' => 'NOT EXISTS' ],
					[ 'key' => self::META, 'value' => 'a:0:{}' ],
					[ 'key' => self::META, 'value' => '' ],
				];
			case 'problem':
				return [
					'relation' => 'AND',
					[ 'key' => self::META_MISSING, 'compare' => 'EXISTS' ],
					[ 'key' => self::META_MISSING, 'value' => 'a:0:{}', 'compare' => '!=' ],
				];
		}

		return [];
	}

	protected static function count_users( $filter, $role = '', $search = '' ) {
		$args = [
			'number'      => 1,
			'fields'      => 'ID',
			'count_total' => true,
			'meta_query'  => self::filter_meta_query( $filter ),
		];

		if ( $role ) {
			$args['role'] = $role;
		}

		if ( $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = [ 'user_login', 'user_email', 'display_name', 'user_nicename' ];
		}

		return (int) ( new \WP_User_Query( $args ) )->get_total();
	}

	/**
	 * Start-up data for the User Folders page.
	 */
	public function localize( $data, $hook = '' ) {
		$pages = class_exists( '\IGD\Admin' ) ? Admin::instance()->get_pages() : [];

		if ( empty( $pages['private_files_page'] ) || $pages['private_files_page'] !== $hook ) {
			return $data;
		}

		$me       = wp_get_current_user();
		$wp_roles = wp_roles();
		$counts   = count_users();
		$roles    = [];

		foreach ( $wp_roles->role_names as $key => $label ) {
			$roles[] = [ 'key' => $key, 'label' => translate_user_role( $label ), 'count' => (int) ( $counts['avail_roles'][ $key ] ?? 0 ) ];
		}

		$data['userFolders'] = [
			'settings' => self::settings(),
			'woo'      => class_exists( 'WooCommerce' ),
			'roles'    => $roles,
			'places'   => self::places(),
			'wooTabUrl' => function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::WOO_ENDPOINT ) : '',
			'sample'   => [
				'%user_login%'   => $me->user_login,
				'%user_email%'   => $me->user_email,
				'%first_name%'   => $me->first_name ?: 'Jane',
				'%last_name%'    => $me->last_name ?: 'Cooper',
				'%display_name%' => $me->display_name,
				'%user_id%'      => (string) $me->ID,
				'%user_role%'    => implode( ', ', (array) $me->roles ),
				'%date%'         => current_time( 'Y-m-d' ),
				'%time%'         => current_time( 'H:i:s' ),
			],
		];

		return $data;
	}

	/* ------------------------------------------------------------------
	 * Ajax: list + details
	 * ------------------------------------------------------------------ */

	public function ajax_list() {
		$this->guard();

		$search   = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );
		$role     = sanitize_key( $_POST['role'] ?? '' );
		$filter   = sanitize_key( $_POST['filter'] ?? 'all' );
		$page     = max( 1, intval( $_POST['page'] ?? 1 ) );
		$per_page = min( 100, max( 5, intval( $_POST['perPage'] ?? 10 ) ) );

		$args = [
			'number'      => $per_page,
			'offset'      => ( $page - 1 ) * $per_page,
			'orderby'     => 'registered',
			'order'       => 'DESC',
			'count_total' => true,
			'meta_query'  => self::filter_meta_query( $filter ),
		];

		if ( $role && 'all' !== $role ) {
			$args['role'] = $role;
		}

		if ( $search ) {
			// Folder names are searched too.
			$by_folder = get_users( [
				'fields'     => 'ID',
				'number'     => 200,
				'meta_query' => [ [ 'key' => self::META, 'value' => $search, 'compare' => 'LIKE' ] ],
			] );

			$by_user = get_users( [
				'fields'         => 'ID',
				'number'         => 500,
				'search'         => '*' . $search . '*',
				'search_columns' => [ 'user_login', 'user_email', 'display_name', 'user_nicename' ],
			] );

			$ids             = array_unique( array_merge( $by_user, $by_folder ) );
			$args['include'] = $ids ?: [ 0 ];
		}

		$query = new \WP_User_Query( $args );
		$users = array_map( [ __CLASS__, 'format_user' ], $query->get_results() );

		$role_filter = $role && 'all' !== $role ? $role : '';

		// Role list with counts
		$counts   = count_users();
		$wp_roles = wp_roles();
		$roles    = [];
		foreach ( $wp_roles->role_names as $key => $label ) {
			$roles[] = [
				'key'   => $key,
				'label' => translate_user_role( $label ),
				'count' => (int) ( $counts['avail_roles'][ $key ] ?? 0 ),
			];
		}

		wp_send_json_success( [
			'users' => $users,
			'total' => (int) $query->get_total(),
			'stats' => [
				'all'     => self::count_users( 'all', $role_filter ),
				'with'    => self::count_users( 'with', $role_filter ),
				'none'    => self::count_users( 'none', $role_filter ),
				'problem' => self::count_users( 'problem', $role_filter ),
			],
			'roles' => $roles,
		] );
	}

	public function ajax_user() {
		$this->guard();

		$user = get_userdata( intval( $_POST['id'] ?? 0 ) );
		if ( ! $user ) {
			wp_send_json_error( __( 'User not found.', 'integrate-google-drive' ) );
		}

		global $wpdb;
		$table = self::logs_table();
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT type, COUNT(*) AS c FROM {$table} WHERE user_id = %d AND created_at >= %s GROUP BY type",
			$user->ID, $since
		), OBJECT_K );

		$data = self::format_user( $user );

		// Account email for each folder
		$accounts = Account::instance()->get_accounts();
		foreach ( $data['folders'] as &$folder ) {
			$folder['accountEmail'] = $accounts[ $folder['accountId'] ?? '' ]['email'] ?? '';
		}
		unset( $folder );

		$data['stats'] = [
			'uploads'   => (int) ( $rows['upload']->c ?? 0 ),
			'downloads' => (int) ( $rows['download']->c ?? 0 ),
			'views'     => (int) ( ( $rows['preview']->c ?? 0 ) + ( $rows['stream']->c ?? 0 ) ),
			'uploaded'  => ( $bytes = (int) get_user_meta( $user->ID, self::META_BYTES, true ) ) ? size_format( $bytes, 1 ) : '0 MB',
		];

		$data['places'] = self::places();

		wp_send_json_success( $data );
	}

	/**
	 * Modules that show each user's folder, with where they are placed.
	 */
	public static function places() {
		$out = [];

		if ( ! class_exists( '\IGD\Shortcode' ) ) {
			return $out;
		}

		foreach ( (array) ModuleStore::get_shortcodes( false ) as $module ) {
			$config = is_array( $module['config'] ?? null ) ? $module['config'] : maybe_unserialize( $module['config'] ?? '' );

			if ( empty( $config['privateFolders'] ) ) {
				continue;
			}

			$locations = ModuleStore::locations( $module['locations'] ?? '' );
			$first     = is_array( $locations ) && $locations ? reset( $locations ) : null;

			$out[] = [
				'id'       => (int) $module['id'],
				'title'    => $module['title'] ?: sprintf( __( 'Module #%d', 'integrate-google-drive' ), $module['id'] ),
				'type'     => $module['type'],
				'where'    => $first ? ( $first['title'] ?? '' ) : '',
				'count'    => is_array( $locations ) ? count( $locations ) : 0,
				'edit'     => admin_url( 'admin.php?page=integrate-google-drive-modules&id=' . (int) $module['id'] ),
			];
		}

		if ( self::setting( 'privateFolderWooTab' ) && class_exists( 'WooCommerce' ) ) {
			$out[] = [
				'id'    => 0,
				'title' => __( 'My files', 'integrate-google-drive' ),
				'type'  => 'woo',
				'where' => __( 'WooCommerce My Account', 'integrate-google-drive' ),
				'count' => 1,
				'edit'  => function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::WOO_ENDPOINT ) : '',
			];
		}

		return $out;
	}

	/* ------------------------------------------------------------------
	 * Ajax: changes
	 * ------------------------------------------------------------------ */

	public function ajax_create() {
		$this->guard( true );

		$user = get_userdata( intval( $_POST['id'] ?? 0 ) );
		if ( ! $user ) {
			wp_send_json_error( __( 'User not found.', 'integrate-google-drive' ) );
		}

		$folder = self::create_for( $user->ID );

		if ( empty( $folder ) ) {
			wp_send_json_error( sprintf( __( 'Could not create a folder for %s. Check that the Google account is connected and the parent folder still exists.', 'integrate-google-drive' ), $user->display_name ) );
		}

		wp_send_json_success( self::format_user( get_userdata( $user->ID ) ) );
	}

	public function ajax_set_folders() {
		$this->guard( true );

		$user_id = intval( $_POST['id'] ?? 0 );
		if ( ! get_userdata( $user_id ) ) {
			wp_send_json_error( __( 'User not found.', 'integrate-google-drive' ) );
		}

		$folders = isset( $_POST['folders'] ) && is_array( $_POST['folders'] ) ? Helpers::sanitize_array( wp_unslash( $_POST['folders'] ) ) : [];

		// Keep flags the browser doesn't send back
		$old = [];
		foreach ( self::get_folders( $user_id ) as $f ) {
			$old[ $f['id'] ] = $f;
		}

		foreach ( $folders as &$folder ) {
			unset( $folder['missing'], $folder['shared'] );
			if ( isset( $old[ $folder['id'] ?? '' ]['igdShared'] ) ) {
				$folder['igdShared'] = true;
			}
		}
		unset( $folder );

		self::set_folders( $user_id, $folders );

		wp_send_json_success( self::format_user( get_userdata( $user_id ) ) );
	}

	public function ajax_share() {
		$this->guard( true );

		$user = get_userdata( intval( $_POST['id'] ?? 0 ) );
		if ( ! $user ) {
			wp_send_json_error( __( 'User not found.', 'integrate-google-drive' ) );
		}

		$shared = self::share_with( $user );

		wp_send_json_success( [ 'shared' => $shared, 'user' => self::format_user( get_userdata( $user->ID ) ) ] );
	}

	public function ajax_check() {
		$this->guard();

		$user_id = intval( $_POST['id'] ?? 0 );
		if ( ! get_userdata( $user_id ) ) {
			wp_send_json_error( __( 'User not found.', 'integrate-google-drive' ) );
		}

		self::check_user( $user_id );

		wp_send_json_success( self::format_user( get_userdata( $user_id ) ) );
	}

	/**
	 * Users who should have a folder but don't (role filter from the automatic settings).
	 */
	public function ajax_missing_ids() {
		$this->guard();

		$args = [
			'fields'     => 'ID',
			'number'     => 2000,
			'meta_query' => self::filter_meta_query( 'none' ),
		];

		$roles = (array) self::setting( 'privateFolderRoles' );
		if ( ! in_array( 'all', $roles, true ) && ! empty( $_POST['useRoles'] ) ) {
			$args['role__in'] = $roles ?: [ '__none__' ];
		}

		wp_send_json_success( array_map( 'intval', get_users( $args ) ) );
	}

	public function ajax_save_settings() {
		$this->guard( true );

		$posted   = json_decode( wp_unslash( $_POST['settings'] ?? '' ), true );
		$settings = Settings::all();
		$original = $settings;
		$had_tab  = ! empty( $settings['privateFolderWooTab'] );

		if ( ! is_array( $posted ) ) {
			wp_send_json_error( __( 'Nothing to save.', 'integrate-google-drive' ) );
		}

		$bool    = [ 'autoPrivateFolders', 'mergeFolders', 'sharePrivateFolder', 'privateFoldersInAdminDashboard', 'privateFolderNotify', 'privateFolderCheck', 'privateFolderWooTab' ];
		$folders = [ 'parentFolder', 'templateFolder', 'privateFolderArchive' ];

		foreach ( $posted as $key => $value ) {
			if ( ! array_key_exists( $key, self::defaults() ) ) {
				continue;
			}

			if ( in_array( $key, $bool, true ) ) {
				$settings[ $key ] = (bool) $value;
			} elseif ( in_array( $key, $folders, true ) ) {
				$settings[ $key ] = is_array( $value ) && ! empty( $value['id'] ) ? Helpers::sanitize_array( $value ) : null;
			} elseif ( 'privateFolderRoles' === $key ) {
				$settings[ $key ] = array_values( array_map( 'sanitize_key', (array) $value ) );
			} elseif ( 'privateFolderTriggers' === $key ) {
				$settings[ $key ] = array_values( array_intersect( (array) $value, [ 'register', 'login', 'order' ] ) );
			} elseif ( 'privateFolderOnDelete' === $key ) {
				$settings[ $key ] = in_array( $value, [ 'keep', 'archive', 'delete' ], true ) ? $value : 'keep';
			} elseif ( 'privateFolderStorageLimit' === $key ) {
				$settings[ $key ] = '' === $value || null === $value ? '' : max( 0, (int) $value );
			} elseif ( 'nameTemplate' === $key ) {
				$settings[ $key ] = sanitize_text_field( $value ) ?: '%user_login% (%user_email%)';
			}
		}

		// Keep the old switch in sync for anything still reading it
		$settings['deleteAutoPrivateFolders'] = 'delete' === ( $settings['privateFolderOnDelete'] ?? 'keep' );

		Settings::update_from( $original, $settings );

		if ( $had_tab !== ! empty( $settings['privateFolderWooTab'] ) ) {
			update_option( 'igd_uf_flush_rewrite', 1 );
		}

		wp_send_json_success( self::settings() );
	}

	public function ajax_export() {
		$this->guard();

		$users = get_users( [
			'number'     => 5000,
			'meta_query' => self::filter_meta_query( 'with' ),
		] );

		$rows = [ [ 'user_id', 'username', 'email', 'name', 'folder_name', 'folder_id', 'folder_link', 'account_id' ] ];

		foreach ( $users as $user ) {
			foreach ( self::get_folders( $user->ID ) as $folder ) {
				$rows[] = [
					$user->ID, $user->user_login, $user->user_email, $user->display_name,
					$folder['name'] ?? '', $folder['id'], 'https://drive.google.com/drive/folders/' . $folder['id'], $folder['accountId'] ?? '',
				];
			}
		}

		wp_send_json_success( $rows );
	}

	/**
	 * Import rows of [email or username, folder link or id].
	 */
	public function ajax_import() {
		$this->guard( true );

		$rows   = json_decode( wp_unslash( $_POST['rows'] ?? '' ), true );
		$result = [ 'linked' => 0, 'skipped' => [] ];

		if ( ! is_array( $rows ) ) {
			wp_send_json_error( __( 'The file could not be read.', 'integrate-google-drive' ) );
		}

		$accounts = array_keys( (array) Account::instance()->get_accounts() );

		foreach ( array_slice( $rows, 0, 500 ) as $i => $row ) {
			$who  = trim( (string) ( $row[0] ?? '' ) );
			$link = trim( (string) ( $row[1] ?? '' ) );
			$line = $i + 1;

			if ( '' === $who || '' === $link ) {
				continue;
			}

			$user = is_email( $who ) ? get_user_by( 'email', $who ) : get_user_by( 'login', $who );
			if ( ! $user ) {
				$result['skipped'][] = sprintf( __( 'Row %1$d: no user “%2$s”', 'integrate-google-drive' ), $line, $who );
				continue;
			}

			$id = self::parse_drive_id( $link );
			if ( ! $id ) {
				$result['skipped'][] = sprintf( __( 'Row %1$d: “%2$s” is not a Drive link or ID', 'integrate-google-drive' ), $line, $link );
				continue;
			}

			$file = null;
			foreach ( $accounts as $account_id ) {
				try {
					$file = App::instance( $account_id )->get_file_by_id( $id, true );
				} catch ( \Exception $e ) {
					$file = null;
				}
				if ( $file ) {
					break;
				}
			}

			if ( ! $file ) {
				$result['skipped'][] = sprintf( __( 'Row %1$d: folder not found in any connected account', 'integrate-google-drive' ), $line );
				continue;
			}

			$folders   = self::get_folders( $user->ID );
			$folders[] = $file;
			self::set_folders( $user->ID, $folders );
			$result['linked'] ++;
		}

		wp_send_json_success( $result );
	}

	public static function parse_drive_id( $value ) {
		if ( preg_match( '~/folders/([A-Za-z0-9_-]{10,})~', $value, $m ) || preg_match( '~/d/([A-Za-z0-9_-]{10,})~', $value, $m ) || preg_match( '~[?&]id=([A-Za-z0-9_-]{10,})~', $value, $m ) ) {
			return $m[1];
		}

		return preg_match( '~^[A-Za-z0-9_-]{10,}$~', $value ) ? $value : '';
	}

	/**
	 * One click: a File Browser module set to "Each user's folder" and a page that shows it.
	 */
	public function ajax_create_page() {
		$this->guard( true );

		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_send_json_error( __( 'You do not have permission to create pages.', 'integrate-google-drive' ) );
		}

		$config = [
			'type'                => 'browser',
			'title'               => __( 'My Files', 'integrate-google-drive' ),
			'status'              => 'on',
			'privateFolders'      => true,
			'createPrivateFolder' => true,
			'displayFor'          => 'loggedIn',
			'displayLogin'        => true,
			'view'                => 'grid',
			'showHeader'          => true,
			'upload'              => true,
			'download'            => true,
			'preview'             => true,
			'search'              => true,
			'folders'             => [],
		];

		$module_id = ModuleStore::update_shortcode( [ 'title' => $config['title'], 'type' => 'browser', 'status' => 'on', 'config' => $config ], true );

		if ( ! $module_id ) {
			wp_send_json_error( __( 'Could not create the module.', 'integrate-google-drive' ) );
		}

		$config['id'] = (int) $module_id;
		ModuleStore::update_shortcode( [ 'id' => $module_id, 'title' => $config['title'], 'type' => 'browser', 'status' => 'on', 'config' => $config ] );

		$page_id = wp_insert_post( [
			'post_title'   => __( 'My Files', 'integrate-google-drive' ),
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_content' => '<!-- wp:shortcode -->[integrate_google_drive id="' . (int) $module_id . '"]<!-- /wp:shortcode -->',
		] );

		if ( is_wp_error( $page_id ) ) {
			wp_send_json_error( $page_id->get_error_message() );
		}

		wp_send_json_success( [
			'moduleId' => (int) $module_id,
			'pageId'   => (int) $page_id,
			'editUrl'  => get_edit_post_link( $page_id, 'raw' ),
			'places'   => self::places(),
		] );
	}

	/* ------------------------------------------------------------------
	 * Create / share / check
	 * ------------------------------------------------------------------ */

	/**
	 * Create a folder for the user from the automatic settings and link it.
	 */
	public static function create_for( $user_id, $context = [] ) {
		if ( ! class_exists( '\IGD\PrivateFolders' ) ) {
			return [];
		}

		$folders = PrivateFolders::instance()->create_user_folder( $user_id, $context );

		return ! empty( $folders ) ? $folders[0] : [];
	}

	public static function share_with( $user ) {
		$folders = self::get_folders( $user->ID );
		$count   = 0;

		foreach ( $folders as &$folder ) {
			if ( ! empty( $folder['igdShared'] ) ) {
				$count ++;
				continue;
			}

			if ( Permissions::share_file( $folder, [ 'id' => $user->ID, 'name' => $user->display_name, 'email' => $user->user_email ] ) ) {
				$folder['igdShared'] = true;
				$count ++;
			}
		}
		unset( $folder );

		self::set_folders( $user->ID, $folders );

		return $count;
	}

	/**
	 * Look every linked folder up in Drive and remember the ones that are gone.
	 */
	public static function check_user( $user_id ) {
		$missing = [];

		foreach ( self::get_folders( $user_id ) as $folder ) {
			if ( empty( $folder['accountId'] ) ) {
				continue;
			}

			try {
				$file = App::instance( $folder['accountId'] )->get_file_by_id( $folder['id'], true );
			} catch ( \Exception $e ) {
				continue; // network or auth trouble: don't flag
			}

			if ( empty( $file ) ) {
				$missing[] = $folder['id'];
			}
		}

		if ( $missing ) {
			update_user_meta( $user_id, self::META_MISSING, $missing );
		} else {
			delete_user_meta( $user_id, self::META_MISSING );
		}

		return $missing;
	}

	/* ------------------------------------------------------------------
	 * Automatic folders
	 * ------------------------------------------------------------------ */

	protected static function auto_enabled_for( $trigger ) {
		return self::setting( 'autoPrivateFolders' ) && in_array( $trigger, (array) self::setting( 'privateFolderTriggers' ), true );
	}

	public function on_register( $user_id ) {
		if ( ! self::auto_enabled_for( 'register' ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( $user && self::role_allowed( $user ) && ! self::get_folders( $user_id ) ) {
			self::create_for( $user_id );
		}
	}

	public function on_login( $login, $user ) {
		update_user_meta( $user->ID, 'igd_last_login', time() );

		if ( ! self::auto_enabled_for( 'login' ) || ! self::role_allowed( $user ) || self::get_folders( $user->ID ) ) {
			return;
		}

		self::create_for( $user->ID );
	}

	public function on_order( $order_id ) {
		if ( ! self::auto_enabled_for( 'order' ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_user_id() ) {
			return;
		}

		$user = get_userdata( $order->get_user_id() );
		if ( ! $user || ! self::role_allowed( $user ) || self::get_folders( $user->ID ) ) {
			return;
		}

		$context = [ 'wc_order' => $order ];
		foreach ( $order->get_items() as $item ) {
			if ( is_callable( [ $item, 'get_product' ] ) && $item->get_product() ) {
				$context['wc_product'] = $item->get_product();
				break;
			}
		}

		self::create_for( $user->ID, $context );
	}

	public function on_delete_user( $user_id ) {
		$mode    = self::setting( 'privateFolderOnDelete' );
		$folders = self::get_folders( $user_id );

		if ( empty( $folders ) || 'keep' === $mode ) {
			return;
		}

		$by_account = [];
		foreach ( $folders as $folder ) {
			if ( ! empty( $folder['accountId'] ) ) {
				$by_account[ $folder['accountId'] ][] = $folder['id'];
			}
		}

		$archive = self::setting( 'privateFolderArchive' );

		foreach ( $by_account as $account_id => $ids ) {
			try {
				$app = App::instance( $account_id );

				if ( 'archive' === $mode ) {
					if ( empty( $archive['id'] ) || ( $archive['accountId'] ?? '' ) !== $account_id ) {
						continue; // no archive folder in this account: keep them where they are
					}
					$app->move_file( $ids, $archive['id'] );
				} elseif ( 'delete' === $mode ) {
					$app->delete( $ids );
				}
			} catch ( \Exception $e ) {
				error_log( 'IGD user folders: ' . $e->getMessage() );
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Storage limit
	 * ------------------------------------------------------------------ */

	/**
	 * @param null|string $error
	 */
	public function check_storage_limit( $error, $data, $config ) {
		$limit_mb = (int) self::setting( 'privateFolderStorageLimit' );

		if ( $error || ! $limit_mb || ! is_user_logged_in() || empty( $config['privateFolders'] ) ) {
			return $error;
		}

		$used = (int) get_user_meta( get_current_user_id(), self::META_BYTES, true );
		$size = (int) ( $data['size'] ?? 0 );

		if ( $used + $size > $limit_mb * MB_IN_BYTES ) {
			return sprintf(
				__( 'Upload limit reached. You can upload up to %1$s and have used %2$s.', 'integrate-google-drive' ),
				size_format( $limit_mb * MB_IN_BYTES ),
				size_format( $used, 1 )
			);
		}

		return $error;
	}

	public function count_upload( $file, $account_id ) {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! self::get_folders( $user_id ) ) {
			return;
		}

		$used = (int) get_user_meta( $user_id, self::META_BYTES, true );
		update_user_meta( $user_id, self::META_BYTES, $used + (int) ( $file['size'] ?? 0 ) );
	}

	/* ------------------------------------------------------------------
	 * Background jobs
	 * ------------------------------------------------------------------ */

	public function schedule() {
		if ( get_option( 'igd_uf_flush_rewrite' ) ) {
			delete_option( 'igd_uf_flush_rewrite' );
			add_action( 'wp_loaded', 'flush_rewrite_rules' );
		}

		$jobs = [
			'igd_uf_daily_check' => [ 'daily', self::setting( 'privateFolderCheck' ) ],
			'igd_uf_notify'      => [ 'hourly', self::setting( 'privateFolderNotify' ) ],
		];

		foreach ( $jobs as $hook => [ $recurrence, $enabled ] ) {
			$next = wp_next_scheduled( $hook );

			if ( $enabled && ! $next ) {
				wp_schedule_event( time() + 300, $recurrence, $hook );
			} elseif ( ! $enabled && $next ) {
				wp_clear_scheduled_hook( $hook );
			}
		}
	}

	/**
	 * Check a batch of users per run so big sites stay fast.
	 */
	public function cron_check_folders() {
		$offset = (int) get_option( 'igd_uf_check_offset', 0 );
		$ids    = get_users( [ 'fields' => 'ID', 'number' => 100, 'offset' => $offset, 'orderby' => 'ID', 'meta_query' => self::filter_meta_query( 'with' ) ] );

		foreach ( $ids as $id ) {
			self::check_user( (int) $id );
		}

		update_option( 'igd_uf_check_offset', count( $ids ) < 100 ? 0 : $offset + 100, false );
	}

	/**
	 * Email users about files added to their folders since the last run.
	 */
	public function cron_notify() {
		$last = (int) get_option( 'igd_uf_notify_last', 0 );
		$now  = time();

		update_option( 'igd_uf_notify_last', $now, false );

		if ( ! $last ) {
			return; // first run only sets the starting point
		}

		$since = gmdate( 'Y-m-d\TH:i:s', $last );
		$users = get_users( [ 'number' => 200, 'meta_query' => self::filter_meta_query( 'with' ) ] );

		foreach ( $users as $user ) {
			$new = [];

			foreach ( self::get_folders( $user->ID ) as $folder ) {
				if ( empty( $folder['accountId'] ) ) {
					continue;
				}

				try {
					$app  = App::instance( $folder['accountId'] );
					$list = $app->getService()->files->listFiles( [
						'q'                         => sprintf( "'%s' in parents and trashed = false and createdTime > '%s'", $folder['id'], $since ),
						'fields'                    => 'files(id,name,lastModifyingUser(emailAddress))',
						'pageSize'                  => 20,
						'supportsAllDrives'         => true,
						'includeItemsFromAllDrives' => true,
					] );

					foreach ( $list->getFiles() as $file ) {
						$by = $file->getLastModifyingUser();
						if ( $by && strtolower( (string) $by->getEmailAddress() ) === strtolower( $user->user_email ) ) {
							continue; // the user added it themselves
						}
						$new[] = $file->getName();
					}
				} catch ( \Exception $e ) {
					continue;
				}
			}

			$new = self::without_own_uploads( $user->ID, $new );

			if ( $new ) {
				self::send_new_files_email( $user, $new );
			}
		}
	}

	protected static function without_own_uploads( $user_id, $names ) {
		if ( ! $names ) {
			return $names;
		}

		global $wpdb;
		$table = self::logs_table();
		$own   = $wpdb->get_col( $wpdb->prepare( "SELECT file_name FROM {$table} WHERE user_id = %d AND type = 'upload' AND created_at >= %s", $user_id, gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) );

		return array_values( array_diff( $names, $own ) );
	}

	public static function send_new_files_email( $user, $names ) {
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$count = count( $names );

		$subject = sprintf( _n( '%d new file in your folder', '%d new files in your folder', $count, 'integrate-google-drive' ), $count );

		$list = implode( ', ', array_slice( $names, 0, 3 ) );
		if ( $count > 3 ) {
			$list .= ' ' . sprintf( _n( 'and %d more file', 'and %d more files', $count - 3, 'integrate-google-drive' ), $count - 3 );
		}

		$link = '';
		if ( self::setting( 'privateFolderWooTab' ) && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$link = wc_get_account_endpoint_url( self::WOO_ENDPOINT );
		} else {
			$places = self::places();
			foreach ( $places as $place ) {
				if ( ! empty( $place['where'] ) ) {
					$link = home_url( '/' );
					break;
				}
			}
		}

		$body = sprintf( __( "Hi %1\$s,\n\nWe've added %2\$s to your folder.", 'integrate-google-drive' ), $user->first_name ?: $user->display_name, $list );
		if ( $link ) {
			$body .= "\n\n" . sprintf( __( 'View your files: %s', 'integrate-google-drive' ), $link );
		}
		$body .= "\n\n— " . $site;

		$subject = apply_filters( 'igd_user_folder_email_subject', $subject, $user, $names );
		$body    = apply_filters( 'igd_user_folder_email_body', $body, $user, $names );

		wp_mail( $user->user_email, $subject, $body );
	}

	/* ------------------------------------------------------------------
	 * WooCommerce "My files"
	 * ------------------------------------------------------------------ */

	public function woo_endpoint() {
		add_rewrite_endpoint( self::WOO_ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public function woo_query_vars( $vars ) {
		$vars[ self::WOO_ENDPOINT ] = self::WOO_ENDPOINT;

		return $vars;
	}

	public function woo_menu( $items ) {
		$label = apply_filters( 'igd_user_folders_woo_tab_label', __( 'My files', 'integrate-google-drive' ) );
		$out   = [];

		foreach ( $items as $key => $item ) {
			$out[ $key ] = $item;
			if ( 'downloads' === $key || ( 'orders' === $key && ! isset( $items['downloads'] ) ) ) {
				$out[ self::WOO_ENDPOINT ] = $label;
			}
		}

		if ( ! isset( $out[ self::WOO_ENDPOINT ] ) ) {
			$out = array_slice( $out, 0, 1, true ) + [ self::WOO_ENDPOINT => $label ] + array_slice( $out, 1, null, true );
		}

		return $out;
	}

	public function woo_content() {
		$data = apply_filters( 'igd_user_folders_woo_module', [
			'id'                  => 0,
			'type'                => 'browser',
			'status'              => 'on',
			'privateFolders'      => true,
			'createPrivateFolder' => in_array( 'order', (array) self::setting( 'privateFolderTriggers' ), true ) || self::setting( 'autoPrivateFolders' ),
			'view'                => 'grid',
			'showHeader'          => true,
			'showBreadcrumbs'     => true,
			'upload'              => true,
			'download'            => true,
			'preview'             => true,
			'search'              => true,
			'folders'             => [],
		] );

		echo '<div class="igd-woo-my-files">';
		echo Shortcode::instance()->render_shortcode( [], $data ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div>';
	}

	/**
	 * @return UserFolders|null
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
