<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Import Google Drive files into the WordPress media library: the file is copied to the site's uploads
 * and becomes an ordinary media library item.
 *
 * The file is looked up on Google Drive by its ID (nothing the browser sends about it is trusted), saved
 * straight to a temporary file without passing through memory, and handed to WordPress the same way an
 * upload is: allowed file types only, a unique file name, image sizes generated.
 */
class Importer {

	/** Long enough for large files on slow connections. */
	const TIMEOUT = 600;

	protected static $instance = null;

	public function __construct() {
		add_action( 'wp_ajax_igd_import_media', array( $this, 'import' ) );
		add_action( 'wp_ajax_igd_cancel_import', array( $this, 'cancel_import' ) );
	}

	/**
	 * The file to work on, from the request: {id, accountId} (or file_id, account_id).
	 *
	 * @return array [file ID, account ID]
	 */
	private function requested_file() {
		$posted = isset( $_POST['file'] ) && is_array( $_POST['file'] ) ? wp_unslash( $_POST['file'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification -- checked by the callers

		$id      = $posted['id'] ?? ( $_POST['file_id'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$account = $posted['accountId'] ?? ( $_POST['account_id'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification

		$id      = is_scalar( $id ) ? sanitize_text_field( (string) $id ) : '';
		$account = is_scalar( $account ) ? sanitize_text_field( (string) $account ) : '';

		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ) {
			$id = '';
		}

		return [ $id, $account ];
	}

	private function check_request() {
		check_ajax_referer( 'igd', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to import files.', 'integrate-google-drive' ) ], 403 );
		}
	}

	public function import() {
		$this->check_request();

		list( $file_id, $account_id ) = $this->requested_file();

		if ( ! $file_id || ! $account_id ) {
			wp_send_json_error( [ 'message' => __( 'No file to import.', 'integrate-google-drive' ) ], 400 );
		}

		delete_transient( $this->cancel_key( $file_id ) );

		$result = $this->import_file( $file_id, $account_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
		}

		wp_send_json_success( [
			'attachment_id' => $result,
			'title'         => get_the_title( $result ),
			'url'           => wp_get_attachment_url( $result ),
		] );
	}

	/**
	 * Stop an import that is running: the downloaded file is thrown away instead of being added.
	 * (Nothing already in the media library is touched.)
	 */
	public function cancel_import() {
		$this->check_request();

		list( $file_id ) = $this->requested_file();

		if ( ! $file_id ) {
			wp_send_json_error( [ 'message' => __( 'No file specified.', 'integrate-google-drive' ) ], 400 );
		}

		set_transient( $this->cancel_key( $file_id ), 1, 10 * MINUTE_IN_SECONDS );

		wp_send_json_success();
	}

	private function cancel_key( $file_id ) {
		return 'igd_import_cancel_' . md5( get_current_user_id() . '|' . $file_id );
	}

	/**
	 * Copy a Drive file into the media library.
	 *
	 * @return int|\WP_Error The new attachment ID.
	 */
	public function import_file( $file_id, $account_id ) {

		try {
			$file = App::instance( $account_id )->get_file_by_id( $file_id );

			if ( ! empty( $file ) && Helpers::is_shortcut( $file['type'] ?? '' ) ) {
				$file = App::instance( $account_id )->get_file_by_id( $file['shortcutDetails']['targetId'] );
			}
		} catch ( \Exception $e ) {
			$file = null;
		}

		if ( empty( $file['id'] ) ) {
			return new \WP_Error( 'igd_import_missing', __( 'The file could not be found on Google Drive.', 'integrate-google-drive' ) );
		}

		if ( Helpers::is_dir( $file ) ) {
			return new \WP_Error( 'igd_import_folder', __( 'Folders can\'t be imported. Open the folder and import its files.', 'integrate-google-drive' ) );
		}

		list( $url, $name ) = $this->source( $file );

		// Same rule as uploads: only file types this user may add to the media library
		$check = wp_check_filetype( $name );
		if ( empty( $check['type'] ) ) {
			return new \WP_Error( 'igd_import_type', sprintf(
			/* translators: %s: file name */
				__( '%s: this file type isn\'t allowed in the media library.', 'integrate-google-drive' ),
				$name
			) );
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$tmp = wp_tempnam( $name );

		if ( ! $tmp ) {
			return new \WP_Error( 'igd_import_tmp', __( 'The site could not create a temporary file.', 'integrate-google-drive' ) );
		}

		$downloaded = $this->download( $url, $file, $account_id, $tmp );

		if ( is_wp_error( $downloaded ) ) {
			wp_delete_file( $tmp );

			return $downloaded;
		}

		if ( get_transient( $this->cancel_key( $file['id'] ) ) ) {
			delete_transient( $this->cancel_key( $file['id'] ) );
			wp_delete_file( $tmp );

			return new \WP_Error( 'igd_import_cancelled', __( 'Import cancelled.', 'integrate-google-drive' ) );
		}

		$title = preg_replace( '/\.[^.]+$/', '', $name );

		// Like an upload: unique file name, file type checks, attachment and image sizes
		$attachment_id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0, null, [
			'post_title'   => $title,
			'post_content' => (string) ( $file['description'] ?? '' ),
		] );

		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $tmp );

			return $attachment_id;
		}

		update_post_meta( $attachment_id, '_igd_imported_from', [
			'id'        => $file['id'],
			'accountId' => $account_id,
		] );

		do_action( 'igd_media_imported', $attachment_id, $file );

		return $attachment_id;
	}

	/**
	 * Where to download the file from, and the file name to give it. Google Docs, Sheets and Slides
	 * are exported (as PDF where they can be).
	 *
	 * @return array [download URL, file name]
	 */
	private function source( $file ) {
		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) ) ?: 'google-drive-file';
		$type = (string) ( $file['type'] ?? '' );

		if ( 0 === strpos( $type, 'application/vnd.google-apps.' ) ) {
			$formats = Embeds::get_export_as( $type );
			$format  = [];

			foreach ( (array) $formats as $candidate ) {
				if ( 'application/pdf' === ( $candidate['mimetype'] ?? '' ) ) {
					$format = $candidate;
					break;
				}
			}

			if ( ! $format && $formats ) {
				$format = reset( $formats );
			}

			if ( ! empty( $format['mimetype'] ) ) {
				return [
					'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file['id'] ) . '/export?mimeType=' . rawurlencode( $format['mimetype'] ),
					$name . '.' . $format['extension'],
				];
			}
		}

		// Keep the file's own extension; add one from the file type when the name has none
		if ( '' === pathinfo( $name, PATHINFO_EXTENSION ) ) {
			$extension = function_exists( 'wp_get_default_extension_for_mime_type' ) ? wp_get_default_extension_for_mime_type( $type ) : '';

			if ( ! $extension ) {
				$extension = MimeTypes::mime_to_ext( $type );
			}

			if ( $extension ) {
				$name .= '.' . $extension;
			}
		}

		return [ 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file['id'] ) . '?alt=media', $name ];
	}

	/**
	 * Save the file to $path, streamed from Google Drive.
	 *
	 * @return true|\WP_Error
	 */
	private function download( $url, $file, $account_id, $path ) {
		try {
			$client = Client::instance( $account_id )->get_client();
			$token  = json_decode( (string) $client->getAccessToken(), true );
		} catch ( \Exception $e ) {
			$token = [];
		}

		if ( empty( $token['access_token'] ) ) {
			return new \WP_Error( 'igd_import_auth', __( 'The Google account needs to be connected again.', 'integrate-google-drive' ) );
		}

		$headers = [ 'Authorization' => 'Bearer ' . $token['access_token'] ];

		if ( ! empty( $file['resourceKey'] ) ) {
			$headers['X-Goog-Drive-Resource-Keys'] = $file['id'] . '/' . $file['resourceKey'];
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::TIMEOUT + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$response = wp_safe_remote_get( $url, [
			'timeout'  => self::TIMEOUT,
			'headers'  => $headers,
			'stream'   => true,
			'filename' => $path,
		] );

		if ( is_wp_error( $response ) ) {
			error_log( 'IGD import: ' . $response->get_error_message() );

			return new \WP_Error( 'igd_import_download', __( 'The file could not be downloaded from Google Drive.', 'integrate-google-drive' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			error_log( 'IGD import: Google Drive answered HTTP ' . $code );

			return new \WP_Error( 'igd_import_download', 403 === $code
				? __( 'Google Drive did not allow downloading this file.', 'integrate-google-drive' )
				: __( 'The file could not be downloaded from Google Drive.', 'integrate-google-drive' ) );
		}

		if ( ! file_exists( $path ) || ( ! filesize( $path ) && ! empty( $file['size'] ) ) ) {
			return new \WP_Error( 'igd_import_download', __( 'The file could not be downloaded from Google Drive.', 'integrate-google-drive' ) );
		}

		return true;
	}

	/** @deprecated Kept for add-ons and older custom code; use import_file(). */
	public function download_and_store_file_in_chunks( $file ) {
		$result = $this->import_file( $file['id'] ?? '', $file['accountId'] ?? '' );

		return is_wp_error( $result ) ? false : $result;
	}

	/**
	 * @return Importer|null
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

}
