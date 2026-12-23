<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

class Proofing {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	protected static $instance = null;

	/**
	 * DB table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Constructor.
	 */
	private function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'integrate_google_drive_selections';

		// Ajax
		add_action( 'wp_ajax_igd_get_selections', [ $this, 'get_selections_callback' ] );
		add_action( 'wp_ajax_igd_delete_selection', [ $this, 'delete_selection' ] );
		add_action( 'wp_ajax_igd_delete_proof_submissions', [ $this, 'delete_submissions' ] );
		add_action( 'wp_ajax_igd_mark_selection_as_read', [ $this, 'change_submission_status' ] );

		add_action( 'wp_ajax_igd_email_required', [ $this, 'handle_email_required' ] );
		add_action( 'wp_ajax_nopriv_igd_email_required', [ $this, 'handle_email_required' ] );

		add_action( 'wp_ajax_igd_photo_proof', [ $this, 'handle_proof_submission' ] );
		add_action( 'wp_ajax_nopriv_igd_photo_proof', [ $this, 'handle_proof_submission' ] );

		add_action( 'wp_ajax_igd_proof_download', [ $this, 'proof_download' ] );
		add_action( 'wp_ajax_nopriv_igd_proof_download', [ $this, 'proof_download' ] );

		// Add selections to localize data
		// The Client Reviews inbox loads its own list (ClientReviews::ajax_list); nothing is put in the page data here
	}

    public static function can_manage() {
        return current_user_can( 'manage_options' ) || Helpers::user_can_access( 'proofing_submissions' );
    }

    private static function require_management() {
        Ajax::instance()->check_nonce();
        if ( ! self::can_manage() ) { Access::deny(); }
    }

    private static function selection_id( $id ) {
        if ( ! ( is_int( $id ) || is_string( $id ) ) || ! ctype_digit( (string) $id ) || (int) $id < 1 ) { Access::deny(); }
        return (int) $id;
    }

    /** A typed email is a contact address, not authentication to existing selections. */
    private static function guest_key( $module_id, $create = false ) {
        $token = $_COOKIE['igd_proof_session'] ?? '';
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
            if ( ! $create ) { return ''; }
            $token = bin2hex( random_bytes( 32 ) );
            setcookie( 'igd_proof_session', $token, [ 'expires' => time() + 30 * DAY_IN_SECONDS,
                'path' => COOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN,
                'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ] );
            $_COOKIE['igd_proof_session'] = $token;
        }
        return 'igd_proof_owner_' . hash( 'sha256', $module_id . ':' . $token );
    }

    /** Return only a selection owned by this user/browser, or explicitly requested by a manager. */
    public function get_user_selection( $module_id, $requested_id = null ) {
        $module_id = self::selection_id( $module_id );
        $args = [ 'shortcode_id' => $module_id ];
        if ( null !== $requested_id && '' !== $requested_id ) { $args['id'] = self::selection_id( $requested_id ); }
        if ( ! empty( $args['id'] ) && self::can_manage() ) {
            // Explicit manager access; do not expose all submissions in an ordinary public render.
        } elseif ( is_user_logged_in() ) {
            $args['user_id'] = get_current_user_id();
        } else {
            $key = self::guest_key( $module_id );
            $owner = $key ? get_transient( $key ) : false;
            if ( ! $owner || $owner['expires'] <= time() || ( isset( $args['id'] ) && $args['id'] !== $owner['id'] ) ) { return null; }
            $args['id'] = $owner['id'];
            $args['user_id'] = 0;
        }
        $rows = $this->get_selections( $args );
        return $rows ? reset( $rows ) : null;
    }

    /** Opaque email credential, limited to one selection and 30 days. */
    public static function csv_link( $selection_id ) {
        $selection_id = self::selection_id( $selection_id );
        $token = bin2hex( random_bytes( 32 ) );
        set_transient( 'igd_proof_csv_' . hash( 'sha256', $token ), [
            'id' => $selection_id, 'expires' => time() + 30 * DAY_IN_SECONDS,
        ], 30 * DAY_IN_SECONDS );
        return add_query_arg( [ 'action' => 'igd_proof_download', 'selection_id' => $selection_id,
            'proof_grant' => $token ], admin_url( 'admin-ajax.php' ) );
    }

    public function download_selection() {
        $id = self::selection_id( $_REQUEST['selection_id'] ?? null );
        if ( isset( $_REQUEST['proof_grant'] ) ) {
            $token = $_REQUEST['proof_grant'];
            if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { Access::deny(); }
            $grant = get_transient( 'igd_proof_csv_' . hash( 'sha256', $token ) );
            if ( ! $grant || $grant['expires'] <= time() || $grant['id'] !== $id ) { Access::deny(); }
        } else {
            // Preserve old manager links, but a generic nonce never grants public selection access.
            $nonce = $_REQUEST['nonce'] ?? '';
            if ( ! self::can_manage() || ! is_string( $nonce ) ||
                ( ! wp_verify_nonce( $nonce, 'igd_proof_download' ) && ! wp_verify_nonce( $nonce, 'igd_photo_proof_download' ) ) ) { Access::deny(); }
        }
        $rows = $this->get_selections( [ 'id' => $id ] );
        if ( ! $rows ) { wp_send_json_error( __( 'Selection not found', 'integrate-google-drive' ), 404 ); }
        return $rows[0];
    }

	public function localize_data( $data, $hook ) {

		global $current_screen;

		if ( self::can_manage() && is_object( $current_screen ) && in_array( $current_screen->id, [ 'google-drive_page_integrate-google-drive-client-reviews', 'google-drive_page_integrate-google-drive-proofing-submissions' ], true ) ) {
			$data['selections'] = $this->get_selections();
		}

		return $data;

	}

	public function get_selections( array $args = [] ): array {
		global $wpdb;

		$where  = [];
		$values = [];

		$map = [
			'id'           => '%d',
			'shortcode_id' => '%d',
			'user_id'      => '%d',
			'email'        => '%s',
		];

		foreach ( $map as $key => $format ) {
			if ( isset( $args[ $key ] ) ) {
				$where[]  = "{$key} = {$format}";
				$values[] = $args[ $key ];
			}
		}

		// Changed since (created or updated)
		if ( ! empty( $args['since'] ) ) {
			$where[]  = '( created_at >= %s OR updated_at >= %s )';
			$values[] = $args['since'];
			$values[] = $args['since'];
		}

		$sql = "SELECT * FROM {$this->table}";
		if ( $where ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where );
		}

		// Order by newest first
		$sql .= ' ORDER BY id DESC';

		if ( ! empty( $args['limit'] ) ) {
			$sql .= ' LIMIT ' . max( 1, (int) $args['limit'] );
		}

		$rows = $values
			? $wpdb->get_results( $wpdb->prepare( $sql, ...$values ), ARRAY_A )
			: $wpdb->get_results( $sql, ARRAY_A );

		return $this->hydrate_selections( $rows );
	}

	public function get_selections_callback() {
		self::require_management();

		wp_send_json_success( $this->get_selections() );
	}

	private function normalize_files( array $selected ): array {
		$files = [];

		foreach ( $selected as $file ) {
			$files[] = [
				'id'            => $file['id'],
				'accountId'     => $file['accountId'],
				'name'          => $file['name'],
				'description'   => $file['description'] ?? '',
				'size'          => $file['size'] ?? '',
				'type'          => $file['type'],
				'extension'     => $file['extension'] ?? '',
				'thumbnailLink' => $file['thumbnailLink'] ?? '',
				'iconLink'      => $file['iconLink'] ?? '',
				'webViewLink'   => $file['webViewLink'] ?? '',
				'reviewTag'     => $file['reviewTag'] ?? '',
				'permissions'   => $file['permissions'] ?? '',
			];
		}

		return $files;
	}

	private function hydrate_selections( array $rows ): array {

		foreach ( $rows as &$row ) {

			$row['files'] = maybe_unserialize( $row['files'] );

			// User
			if ( ! empty( $row['user_id'] ) && ( $user = get_userdata( $row['user_id'] ) ) ) {
				$row['user'] = [
					'id'    => $user->ID,
					'name'  => $user->display_name,
					'email' => $user->user_email,
				];
			} else {
				$row['user'] = [
					'id'    => '',
					'name'  => '',
					'email' => $row['email'],
				];
			}

			// Module
			$shortcode = Shortcode::get_shortcode_data( $row['shortcode_id'] );

			$row['module'] = [
				'id'    => $row['shortcode_id'],
				'title' => $shortcode['title'] ?? '',
				'type'  => $shortcode['type'] ?? '',
			];
		}

		return $rows;
	}

	/* -------------------------------------------------------------------------
	 * Ajax: Status / Delete
	 * ---------------------------------------------------------------------- */

	public function change_submission_status() {
		self::require_management();

		$id = self::selection_id( $_REQUEST['id'] ?? null );

		global $wpdb;

		$updated = $wpdb->update(
			$this->table,
			[ 'status' => 1 ],
			[ 'id' => $id ],
			[ '%d' ],
			[ '%d' ]
		);

		$updated !== false
			? wp_send_json_success()
			: wp_send_json_error();
	}

	public function delete_selection() {

		self::require_management();

		$id = self::selection_id( $_REQUEST['id'] ?? null );

		global $wpdb;

		$deleted = $wpdb->delete(
			$this->table,
			[ 'id' => $id ],
			[ '%d' ]
		);

		$deleted
			? wp_send_json_success()
			: wp_send_json_error();
	}

	public function delete_submissions() {

		self::require_management();

		$ids = $_REQUEST['ids'] ?? [];
        if ( ! is_array( $ids ) || ! $ids ) { Access::deny(); }
        $ids = array_values( array_unique( array_map( [ self::class, 'selection_id' ], $ids ) ) );

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$deleted      = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table} WHERE id IN ({$placeholders})",
				...$ids
			)
		);

		$deleted !== false
			? wp_send_json_success()
			: wp_send_json_error();

	}

	/* -------------------------------------------------------------------------
	 * Email Required
	 * ---------------------------------------------------------------------- */

	public function handle_email_required() {
		Ajax::instance()->check_nonce();

        $access = Access::authorize( 'photo_proof' );
        $shortcode_data = $access->config();
        $shortcode_id = self::selection_id( $shortcode_data['id'] ?? null );
        $posted_email = $_POST['email'] ?? '';
        if ( ! is_string( $posted_email ) || ! is_email( $email = sanitize_email( $posted_email ) ) ) {
            wp_send_json_error( __( 'Invalid email address.', 'integrate-google-drive' ) );
        }
        self::guest_key( $shortcode_id, true );
        setcookie( 'igd_user_email', $email, [ 'expires' => 0, 'path' => COOKIEPATH ?: '/',
            'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ] );
        $_COOKIE['igd_user_email'] = $email;
        $selection = $this->get_user_selection( $shortcode_id );
        if ( $selection ) { $shortcode_data['selection'] = $selection; }

		$content = Shortcode::instance()->render_shortcode( [], $shortcode_data );
		wp_send_json_success( $content );
	}

	/* -------------------------------------------------------------------------
	 * Proof Submission
	 * ---------------------------------------------------------------------- */

	public function handle_proof_submission() {

		Ajax::instance()->check_nonce();

        $access = Access::authorize( 'photo_proof' );
        $shortcode_data = $access->config();
        $shortcode_id = self::selection_id( $shortcode_data['id'] ?? null );
        $posted_selection = $_POST['selection'] ?? [];
        if ( ! is_array( $posted_selection ) && ! in_array( $posted_selection, [ '', 'false', false, null ], true ) ) { Access::deny(); }
        $requested_id = is_array( $posted_selection ) ? ( $posted_selection['id'] ?? null ) : null;
        $selection = $this->get_user_selection( $shortcode_id, $requested_id );
        if ( null !== $requested_id && ! $selection ) { Access::deny(); }
        // Picks can be locked once they are sent
        if ( $selection && class_exists( '\\IGD\\ClientReviews' ) && ! ClientReviews::setting( 'proofAllowChanges' ) ) {
            wp_send_json_error( [ 'message' => __( 'Your picks were already sent and can no longer be changed.', 'integrate-google-drive' ) ] );
        }
        $posted = $_POST['selected'] ?? [];
        if ( ! is_array( $posted ) || ! $posted ) { Access::deny(); }
        $selected = [];
        foreach ( $posted as $file ) {
            if ( ! is_array( $file ) ) { Access::deny(); }
            $account = $access->account( $file['accountId'] ?? '' );
            $trusted = $access->file( $file['id'] ?? '', $account );
            $tag = $file['reviewTag'] ?? [];
            if ( ! is_array( $tag ) ) { Access::deny(); }
            $trusted['reviewTag'] = [];
            foreach ( [ 'label', 'color', 'value' ] as $key ) {
                if ( isset( $tag[$key] ) ) {
                    if ( ! is_scalar( $tag[$key] ) ) { Access::deny(); }
                    $trusted['reviewTag'][$key] = sanitize_text_field( $tag[$key] );
                }
            }
            $selected[] = $trusted;
        }
        if ( class_exists( '\\IGD\\ClientReviews' ) && ClientReviews::setting( 'proofRequireLabel' ) ) {
            foreach ( $selected as $file ) {
                if ( empty( $file['reviewTag']['value'] ) ) {
                    wp_send_json_error( [ 'message' => __( 'Please give every picked file a label before sending.', 'integrate-google-drive' ) ] );
                }
            }
        }
        if ( isset( $_POST['message'] ) && ! is_string( $_POST['message'] ) ) { Access::deny(); }
        if ( isset( $_REQUEST['page'] ) && ! is_string( $_REQUEST['page'] ) ) { Access::deny(); }
        $message = sanitize_textarea_field( $_POST['message'] ?? '' );
        if ( $selection ) {
            $user = $selection['user'];
        } elseif ( is_user_logged_in() ) {
            $u = wp_get_current_user();
            $user = [ 'id' => $u->ID, 'name' => $u->display_name, 'email' => $u->user_email ];
        } else {
            $email = $_COOKIE['igd_user_email'] ?? '';
            // Without the email screen, guests give their email when they send
            if ( ( ! is_string( $email ) || ! is_email( sanitize_email( $email ) ) ) && class_exists( '\\IGD\\ClientReviews' ) && ! ClientReviews::setting( 'proofRequireEmail' ) ) {
                $email = is_string( $_POST['email'] ?? null ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
                if ( ! is_email( $email ) ) {
                    wp_send_json_error( [ 'message' => __( 'Please enter a valid email address so we know who sent these picks.', 'integrate-google-drive' ) ] );
                }
                setcookie( 'igd_user_email', $email, [ 'expires' => 0, 'path' => COOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ] );
                $_COOKIE['igd_user_email'] = $email;
            }
            if ( ! is_string( $email ) || ! is_email( sanitize_email( $email ) ) ) { Access::deny(); }
            $user = [ 'id' => 0, 'name' => '', 'email' => sanitize_email( $email ) ];
            self::guest_key( $shortcode_id, true );
        }

		$selection_id = $this->insert_selection(
			$shortcode_id,
			$selected,
			$user,
			$message,
			$selection
		);

        if ( ! $selection_id ) { wp_send_json_error( __( 'Unable to save selection.', 'integrate-google-drive' ), 500 ); }
        if ( ! is_user_logged_in() ) {
            set_transient( self::guest_key( $shortcode_id, true ), [ 'id' => $selection_id, 'expires' => time() + 30 * DAY_IN_SECONDS ], 30 * DAY_IN_SECONDS );
        }

		// History, change tracking and the client's receipt
		if ( class_exists( '\\IGD\\ClientReviews' ) ) {
			ClientReviews::after_save( $selection_id, $selection ?: null );

			if ( empty( $_POST['noCopy'] ) ) {
				ClientReviews::send_client_copy( $user, $shortcode_data['title'] ?? '', $this->normalize_files( $selected ), $message, esc_url_raw( $_REQUEST['page'] ?? '' ), (bool) $selection );
			}
		}

		// Send notification email: the module's own recipients, or the Client Reviews default
		$module_notify = ! empty( $shortcode_data['notifications'] ) && ! empty( $shortcode_data['notifications']['proofNotification'] );
		$fallback      = ! $module_notify && class_exists( '\\IGD\\ClientReviews' ) ? ClientReviews::admin_recipients() : [];

		if ( $module_notify || $fallback ) {

			$shortcode_title = $shortcode_data['title'];
			$shortcode_type  = $shortcode_data['type'];

			$recipients        = $module_notify ? Notifications::get_recipients( $shortcode_data['notifications'], $shortcode_data['folders'] ) : $fallback;
			$primary_recipient = $recipients[0] ?? get_bloginfo( 'admin_email' );
			$bcc               = implode( ',', array_slice( $recipients, 1 ) );

			$subject = $selection
				? sprintf( __( 'Client review updated for the "%s" module', 'integrate-google-drive' ), $shortcode_title )
				: sprintf( __( 'New proof selection submitted for the "%s" module', 'integrate-google-drive' ), $shortcode_title );

			ob_start();
			include trailingslashit( IGD_PATH ) . 'templates/photo-proof-email.php';
			$content = ob_get_clean();

			$headers = [
				'Content-Type: text/html; charset=UTF-8',
				'From: ' . sprintf( '%s <%s>', get_bloginfo( 'name' ), get_bloginfo( 'admin_email' ) ),
			];

			if ( ! empty( $user['email'] ) ) {
				$headers[] = 'Reply-To: ' . $user['email'];
			}
			if ( ! empty( $bcc ) ) {
				$headers[] = 'Bcc: ' . $bcc;
			}

			wp_mail( $primary_recipient, $subject, $content, $headers );
		}

		wp_send_json_success( $selection_id );
	}

	/* -------------------------------------------------------------------------
	 * CSV Download
	 * ---------------------------------------------------------------------- */

	public function proof_download() {

        $selection = $this->download_selection();
        $selection_id = (int) $selection['id'];
		$files     = $selection['files'] ?? [];

        nocache_headers();
        header( 'Referrer-Policy: no-referrer' );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( "Content-Disposition: attachment; filename=selection-{$selection_id}.csv" );

		$out = fopen( 'php://output', 'w' );

		self::write_csv_row( $out, [
			'Selection ID',
			'Shortcode ID',
			'User ID',
			'User Name',
			'User Email',
			'Message',
			'Date',
			'File ID',
			'File Name',
			'File Description',
			'Tag',
			'File URL',
		] );

		foreach ( $files as $i => $file ) {
			self::write_csv_row( $out, [
				$i === 0 ? $selection['id'] : '',
				$i === 0 ? $selection['shortcode_id'] : '',
				$i === 0 ? ( $selection['user']['id'] ?? '' ) : '',
				$i === 0 ? ( $selection['user']['name'] ?? '' ) : '',
				$i === 0 ? ( $selection['user']['email'] ?? '' ) : '',
				$i === 0 ? preg_replace( "/\r\n|\n|\r/", ' ', $selection['message'] ?? '' ) : '',
				$i === 0 ? ( $selection['created_at'] ?? '' ) : '',
				$file['id'] ?? '',
				$file['name'] ?? '',
				$file['description'] ?? '',
				$file['reviewTag']['label'] ?? '',
				$file['webViewLink'] ?? '',
			] );
		}

		exit;
	}

	/* -------------------------------------------------------------------------
	 * DB
	 * ---------------------------------------------------------------------- */

    public static function write_csv_row( $stream, array $row ) {
        $row = array_map( function ( $value ) {
            $value = (string) $value;
            return preg_match( '/^[\s]*[=+@-]|^[\t\r\n]/', $value ) ? "'" . $value : $value;
        }, $row );
        fputcsv( $stream, $row, ',', '"', '' );
    }

	public function insert_selection( $shortcode_id, $selected, $user, $message, $selection = false ) {
		global $wpdb;

		$files = $this->normalize_files( $selected );
		$page  = esc_url_raw( $_REQUEST['page'] ?? '' );

		if ( ! empty( $selection['id'] ) ) {
			$result = $wpdb->update(
				$this->table,
				[
					'files'      => maybe_serialize( $files ),
					'message'    => $message,
					'page'       => $page,
					'updated_at' => current_time( 'mysql' ),
				],
				[ 'id' => (int) $selection['id'] ],
				[ '%s', '%s', '%s', '%s' ],
				[ '%d' ]
			);

			return false === $result ? 0 : (int) $selection['id'];
		}

		$result = $wpdb->insert(
			$this->table,
			[
				'shortcode_id' => (int) $shortcode_id,
				'user_id'      => (int) $user['id'],
				'email'        => sanitize_email( $user['email'] ),
				'files'        => maybe_serialize( $files ),
				'message'      => $message,
				'page'         => $page,
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s' ]
		);

		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	public static function view() {
		echo '<div id="proof-selections-view" class="proof-selections-view"></div>';
	}

	/* -------------------------------------------------------------------------
	 * Singleton
	 * ---------------------------------------------------------------------- */

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}