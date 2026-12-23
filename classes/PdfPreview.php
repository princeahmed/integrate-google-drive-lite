<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Signed, account-scoped PDF links for email recipients without Google accounts.
 */
class PdfPreview {

	/**
	 * The link is a bearer credential: anyone holding it can view this PDF until expiry.
	 * Returns an empty string for folders and non-PDF files.
	 */
	public static function get_link( array $file ): string {
		$type = $file['type'] ?? $file['mimeType'] ?? '';
		if ( 'application/vnd.google-apps.shortcut' === $type ) {
			$type = $file['shortcutDetails']['targetMimeType'] ?? '';
		}

		$id      = $file['id'] ?? '';
		$account = $file['accountId'] ?? $file['account_id'] ?? '';
		if ( 'application/pdf' !== $type || empty( $id ) || empty( $account ) ) {
			return '';
		}

		/** Filter the lifetime, in seconds, of newly generated PDF email links. */
		$ttl     = max( 1, (int) apply_filters( 'igd_pdf_preview_link_ttl', 30 * DAY_IN_SECONDS, $file ) );
		$expires = time() + $ttl;

		return add_query_arg( [
			'igd_preview' => 1,
			'id'          => $id,
			'accountId'   => $account,
			'expires'     => $expires,
			'signature'   => self::signature( (string) $id, (string) $account, $expires ),
		], home_url( '/' ) );
	}

	private static function signature( string $id, string $account, int $expires ): string {
		return hash_hmac( 'sha256', wp_json_encode( [ 'igd-pdf-preview-v1', $id, $account, $expires ] ), wp_salt( 'auth' ) );
	}

	public static function handle_request() {
		if ( ! get_query_var( 'igd_preview' ) ) {
			return;
		}

		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );

		$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			header( 'Allow: GET, HEAD' );
			self::fail( 405, __( 'This PDF link only supports GET and HEAD requests.', 'integrate-google-drive' ) );
		}

		foreach ( [ 'id', 'accountId', 'expires', 'signature' ] as $key ) {
			if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) || '' === $_GET[ $key ] ) {
				self::fail( 403, __( 'This PDF link is invalid or has expired.', 'integrate-google-drive' ) );
			}
		}

		$id        = wp_unslash( $_GET['id'] );
		$account   = wp_unslash( $_GET['accountId'] );
		$expires   = $_GET['expires'];
		$signature = $_GET['signature'];
		if ( ! ctype_digit( $expires ) || (int) $expires <= time() ||
		     ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) ||
		     ! hash_equals( self::signature( $id, $account, (int) $expires ), $signature ) ) {
			self::fail( 403, __( 'This PDF link is invalid or has expired.', 'integrate-google-drive' ) );
		}

		// Never fall back to a different connected account for a signed link.
		if ( ! Account::instance()->get_accounts( $account ) ) {
			self::fail( 404, __( 'This PDF is no longer available.', 'integrate-google-drive' ) );
		}

		try {
			$app  = App::instance( $account );
			$file = $app->get_file_by_id( $id, true );
			if ( ! empty( $file['shortcutDetails']['targetId'] ) && 'application/vnd.google-apps.shortcut' === ( $file['type'] ?? '' ) ) {
				$file = $app->get_file_by_id( $file['shortcutDetails']['targetId'], true );
			}
		} catch ( \Exception $e ) {
			self::fail( 404, __( 'This PDF is no longer available.', 'integrate-google-drive' ) );
		}

		if ( empty( $file['id'] ) || 'application/pdf' !== ( $file['type'] ?? $file['mimeType'] ?? '' ) ) {
			self::fail( 404, __( 'This PDF is no longer available.', 'integrate-google-drive' ) );
		}

		do_action( 'igd_before_stream_init', $file['id'], $account, false );
		self::output( $file, $account, $method );
	}

	private static function output( array $file, string $account, string $method ) {
		$range = $_SERVER['HTTP_RANGE'] ?? '';
		if ( '' !== $range && ! preg_match( '/^bytes=(?:[0-9]+-[0-9]*|-[0-9]+)$/D', $range ) ) {
			self::range_error( $file );
		}

		try {
			$client = Client::instance( $account )->get_client();
			if ( $client instanceof \Exception ) {
				throw $client;
			}
			$token = json_decode( $client->getAccessToken(), true );
		} catch ( \Exception $e ) {
			self::fail( 502, __( 'Unable to retrieve this PDF. Please try again later.', 'integrate-google-drive' ) );
		}
		if ( empty( $token['access_token'] ) ) {
			self::fail( 502, __( 'Unable to retrieve this PDF. Please try again later.', 'integrate-google-drive' ) );
		}

		$headers = [ 'Authorization' => 'Bearer ' . $token['access_token'] ];
		if ( '' !== $range && 'GET' === $method ) {
			$headers['Range'] = $range;
		}
		if ( ! empty( $file['resourceKey'] ) ) {
			$headers['X-Goog-Drive-Resource-Keys'] = $file['id'] . '/' . $file['resourceKey'];
		}

		// Spool to a temporary file so large PDFs do not consume PHP's memory limit.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$temp = wp_tempnam( 'igd-pdf-preview' );
		if ( ! $temp ) {
			self::fail( 500, __( 'Unable to prepare this PDF.', 'integrate-google-drive' ) );
		}
		// PDF viewers may cancel requests while seeking; also clean up on disconnect/timeouts.
		register_shutdown_function( static function () use ( $temp ) {
			if ( is_file( $temp ) ) {
				unlink( $temp );
			}
		} );
		@set_time_limit( 0 );

		$error = null;
		try {
			$response = wp_remote_request( 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file['id'] ) . '?alt=media', [
				'method'      => $method,
				'headers'     => $headers,
				'timeout'     => 120,
				'redirection' => 0,
				'stream'      => true,
				'filename'    => $temp,
			] );
			$status = is_wp_error( $response ) ? 502 : wp_remote_retrieve_response_code( $response );
			if ( ! in_array( $status, [ 200, 206 ], true ) ) {
				$error = 416 === $status ? 416 : ( in_array( $status, [ 403, 404 ], true ) ? 404 : 502 );
			} else {
				$content_range = wp_remote_retrieve_header( $response, 'content-range' );
				if ( 206 === $status && ! preg_match( '/^bytes [0-9]+-[0-9]+\/[0-9]+$/D', (string) $content_range ) ) {
					$error = 502;
				} else {
					while ( ob_get_level() ) {
						ob_end_clean();
					}
					@ini_set( 'zlib.output_compression', 'Off' );
					@session_write_close();
					status_header( $status );
					header( 'Content-Type: application/pdf' );
					$name = sanitize_file_name( $file['name'] ?? 'document.pdf' );
					header( 'Content-Disposition: inline; filename="' . rawurlencode( $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
					header( 'Accept-Ranges: bytes' );
					if ( 206 === $status ) {
						header( 'Content-Range: ' . $content_range );
					}
					clearstatcache( true, $temp );
					$length = 'HEAD' === $method ? wp_remote_retrieve_header( $response, 'content-length' ) : filesize( $temp );
					if ( is_numeric( $length ) && $length >= 0 ) {
						header( 'Content-Length: ' . (int) $length );
					}
					if ( 'GET' === $method ) {
						readfile( $temp );
					}
				}
			}
		} finally {
			unlink( $temp );
		}

		if ( 416 === $error ) {
			self::range_error( $file );
		} elseif ( $error ) {
			self::fail( $error, __( 'Unable to retrieve this PDF. Please try again later.', 'integrate-google-drive' ) );
		}
		exit;
	}

	private static function range_error( array $file ) {
		if ( isset( $file['size'] ) ) {
			header( 'Content-Range: bytes */' . (int) $file['size'] );
		}
		self::fail( 416, __( 'The requested PDF byte range is not available.', 'integrate-google-drive' ) );
	}

	private static function fail( int $status, string $message ) {
		wp_die( esc_html( $message ), '', [ 'response' => $status ] );
	}
}
