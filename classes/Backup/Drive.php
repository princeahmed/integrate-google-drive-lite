<?php

namespace IGD\Backup;

use IGD\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The few Google Drive calls Backup & Migration needs, made straight over HTTP so big files can move in
 * resumable pieces across many short requests:
 *  - resumable uploads (a session URL that stays valid for a week; we send 8 MB at a time);
 *  - ranged downloads (16 MB at a time, straight to disk);
 *  - small JSON reads and writes for folders and manifests.
 * Failed calls are retried with back-off on rate limits and server errors, and once with a fresh token on 401.
 */
class Drive {

	const API    = 'https://www.googleapis.com/drive/v3/';
	const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';

	const CHUNK = 8388608; // 8 MB (a multiple of 256 KB, as Drive requires)

	protected $account_id;
	protected $token;
	protected $token_expires = 0;

	public function __construct( $account_id ) {
		$this->account_id = $account_id;
	}

	/** Lets tests swap in another storage with the same methods. */
	public static function make( $account_id ) {
		return apply_filters( 'igd_backup_drive', new self( $account_id ), $account_id );
	}

	public function account_id() {
		return $this->account_id;
	}

	/* ------------------------------------------------------------------
	 * Auth
	 * ------------------------------------------------------------------ */

	protected function token( $force = false ) {
		if ( ! $force && $this->token && time() < $this->token_expires - 120 ) {
			return $this->token;
		}

		if ( empty( $this->account_id ) ) {
			throw new \Exception( __( 'No Google account is selected for backups.', 'integrate-google-drive' ) );
		}

		// A new client reads the stored token and refreshes it when it has expired
		$client = ( new Client( $this->account_id ) )->get_client();

		if ( ! $client || $client instanceof \Exception || ! method_exists( $client, 'getAccessToken' ) ) {
			throw new \Exception( __( 'Google Drive could not be reached with the selected account. Reconnect it under Google Drive → Settings → Accounts.', 'integrate-google-drive' ) );
		}

		if ( $force && method_exists( $client, 'getRefreshToken' ) && $client->getRefreshToken() ) {
			try {
				$client->refreshToken( $client->getRefreshToken() );
				( new \IGD\Authorization( $this->account_id ) )->set_access_token( $client->getAccessToken() );
			} catch ( \Exception $e ) {
				throw new \Exception( __( 'The Google account lost its authorization. Reconnect it under Google Drive → Settings → Accounts.', 'integrate-google-drive' ) );
			}
		}

		$raw   = $client->getAccessToken();
		$token = is_string( $raw ) ? json_decode( $raw, true ) : (array) $raw;

		if ( empty( $token['access_token'] ) ) {
			throw new \Exception( __( 'The Google account lost its authorization. Reconnect it under Google Drive → Settings → Accounts.', 'integrate-google-drive' ) );
		}

		$this->token         = $token['access_token'];
		$this->token_expires = ( $token['created'] ?? time() ) + ( $token['expires_in'] ?? 3600 );

		return $this->token;
	}

	/**
	 * @return array{code:int, body:string, headers:array}
	 */
	/** When PHP will stop this request (microtime); set by the job runner. Requests never run past it. */
	public static $deadline = null;

	/** Whether the last failure was a timeout, so the runner can send smaller pieces. */
	public static $timed_out = false;

	/** Seconds a request may take now, or 0 when there is no time left for one. */
	protected static function time_left( $want ) {
		if ( null === self::$deadline ) {
			return $want;
		}
		$left = (int) floor( self::$deadline - microtime( true ) ) - 5;

		return $left < 10 ? 0 : min( $want, $left );
	}

	/* ------------------------------------------------------------------
	 * Fast transfers
	 *
	 * Big uploads and downloads go through one cURL handle that is kept open: the connection to Google is reused
	 * instead of being set up again for every piece, the data is streamed between the disk and the network (so a
	 * piece can be large without using memory), and bigger buffers are used. When cURL is missing, a proxy is
	 * configured, or a streamed transfer fails, the ordinary WordPress HTTP request below does the work instead.
	 * ------------------------------------------------------------------ */

	/** The kept-open cURL handle of this PHP request. */
	protected static $curl = null;

	const STREAM_OFF = 'igd_bk_stream_off';

	/** Whether the last stream() call got as far as sending a request (it may have had no time left to). */
	protected static $stream_tried = false;

	/** Whether pieces are streamed: then they cost no memory and can be much larger. */
	public static function streams() {
		static $ok = null;
		if ( null === $ok ) {
			$ok = function_exists( 'curl_init' ) && function_exists( 'curl_setopt_array' ) && ! ( defined( 'WP_PROXY_HOST' ) && WP_PROXY_HOST )
			      && (int) get_transient( self::STREAM_OFF ) < 3 && apply_filters( 'igd_backup_stream_transfers', true );
		}

		return $ok;
	}

	/** Three streamed transfers in a row that fail turn streaming off for an hour; one that works clears the count. */
	protected static function stream_result( $ok ) {
		if ( ! self::$stream_tried ) {
			return;
		}
		if ( $ok ) {
			if ( get_transient( self::STREAM_OFF ) ) {
				delete_transient( self::STREAM_OFF );
			}
		} else {
			set_transient( self::STREAM_OFF, (int) get_transient( self::STREAM_OFF ) + 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * One streamed request.
	 *
	 * @return array{code:int, body:string, headers:array, bytes:int}|null null when it could not be done this way
	 */
	protected function stream( $url, $headers, $opts, $want ) {
		self::$stream_tried = false;
		$timeout            = self::time_left( $want );
		if ( ! $timeout ) {
			return null;
		}

		try {
			$headers[] = 'Authorization: Bearer ' . $this->token();
		} catch ( \Exception $e ) {
			return null;
		}
		$headers[] = 'Expect:'; // no "100-continue" round trip before the data

		if ( ! self::$curl ) {
			self::$curl = curl_init();
		} else {
			curl_reset( self::$curl ); // options are cleared, the open connection stays
		}
		$ch   = self::$curl;
		$seen = [];

		// Options are applied in order. A download's target file must come after everything else, and
		// "return the transfer" must not be set at all then (either setting replaces the file as the target).
		$set = [
			CURLOPT_URL            => $url,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_TCP_NODELAY    => true,
			CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
			CURLOPT_BUFFERSIZE     => 524288,
			CURLOPT_USERAGENT      => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
			CURLOPT_HEADERFUNCTION => function ( $c, $line ) use ( &$seen ) {
				$at = strpos( $line, ':' );
				if ( $at ) {
					$seen[ strtolower( trim( substr( $line, 0, $at ) ) ) ] = trim( substr( $line, $at + 1 ) );
				}

				return strlen( $line );
			},
		];
		if ( defined( 'CURLOPT_UPLOAD_BUFFERSIZE' ) ) {
			$set[ CURLOPT_UPLOAD_BUFFERSIZE ] = 1048576;
		}
		if ( defined( 'CURLOPT_TCP_KEEPALIVE' ) ) {
			$set[ CURLOPT_TCP_KEEPALIVE ] = 1;
		}
		// The certificates WordPress itself trusts
		$ca = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		if ( is_readable( $ca ) ) {
			$set[ CURLOPT_CAINFO ] = $ca;
		}

		if ( isset( $opts[ CURLOPT_FILE ] ) ) {
			unset( $set[ CURLOPT_RETURNTRANSFER ] );
		}
		foreach ( $opts as $k => $v ) {
			unset( $set[ $k ] );
			$set[ $k ] = $v;
		}

		if ( ! @curl_setopt_array( $ch, $set ) ) {
			return null;
		}

		self::$stream_tried = true;
		$body               = curl_exec( $ch );

		if ( false === $body || curl_errno( $ch ) ) {
			if ( 28 === curl_errno( $ch ) ) {
				self::$timed_out = true;
			}
			// A broken connection must not be reused
			curl_close( $ch );
			self::$curl = null;

			return null;
		}

		return [
			'code'    => (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ),
			'body'    => is_string( $body ) ? $body : '',
			'headers' => $seen,
			'bytes'   => (int) curl_getinfo( $ch, CURLINFO_SIZE_DOWNLOAD ),
		];
	}

	protected function request( $method, $url, $args = [], $retries = 5 ) {
		$auth_retry = false;
		$want       = $args['timeout'] ?? 60;

		for ( $attempt = 0; ; $attempt ++ ) {
			$args['timeout'] = self::time_left( $want );
			if ( ! $args['timeout'] ) {
				self::$timed_out = true;
				throw new \Exception( __( 'Google Drive is slow to answer; carrying on in the next step.', 'integrate-google-drive' ) );
			}
			$args['method']             = $method;
			$args['headers']            = $args['headers'] ?? [];
			$args['headers']['Authorization'] = 'Bearer ' . $this->token( $auth_retry );
			$args['redirection']        = 0;

			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				$pause = min( 16, 2 ** $attempt );
				if ( false !== stripos( $response->get_error_message(), 'timed out' ) || false !== strpos( $response->get_error_message(), 'cURL error 28' ) ) {
					self::$timed_out = true;
				}
				// Retry while this request still has time for a useful attempt
				if ( $attempt < $retries && self::time_left( 999 ) > $pause + 20 ) {
					sleep( $pause );
					continue;
				}
				throw new \Exception( sprintf( __( 'Could not reach Google Drive: %s', 'integrate-google-drive' ), $response->get_error_message() ) );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( 401 === $code && ! $auth_retry ) {
				$auth_retry = true;
				continue;
			}

			$body = wp_remote_retrieve_body( $response );

			if ( ( 429 === $code || $code >= 500 || ( 403 === $code && preg_match( '/rateLimitExceeded|userRateLimitExceeded/', $body ) ) ) && $attempt < $retries
			     && self::time_left( 999 ) > min( 32, 2 ** $attempt ) + 20 ) {
				sleep( min( 32, 2 ** $attempt ) + wp_rand( 0, 1000 ) / 1000 );
				continue;
			}

			return [
				'code'    => $code,
				'body'    => $body,
				'headers' => wp_remote_retrieve_headers( $response ),
			];
		}
	}

	protected function error( $res, $what ) {
		$data    = json_decode( $res['body'], true );
		$message = $data['error']['message'] ?? ( 'HTTP ' . $res['code'] );

		if ( 403 === $res['code'] && preg_match( '/storageQuotaExceeded|quota/i', $res['body'] ) ) {
			$message = __( 'Google Drive is full. Free up space or choose another account.', 'integrate-google-drive' );
		}

		// Gone for good (deleted or in the bin): retrying won't help
		if ( 404 === $res['code'] ) {
			return new Missing( sprintf( '%s: %s', $what, $message ) );
		}

		return new \Exception( sprintf( '%s: %s', $what, $message ) );
	}

	protected function json( $method, $path, $query = [], $body = null ) {
		$url  = self::API . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$args = [];
		if ( null !== $body ) {
			$args['headers'] = [ 'Content-Type' => 'application/json; charset=UTF-8' ];
			$args['body']    = wp_json_encode( $body );
		}
		$res = $this->request( $method, $url, $args );
		if ( $res['code'] >= 300 ) {
			throw $this->error( $res, __( 'Google Drive', 'integrate-google-drive' ) );
		}

		return json_decode( $res['body'], true ) ?: [];
	}

	/* ------------------------------------------------------------------
	 * Files and folders
	 * ------------------------------------------------------------------ */

	public function get( $id, $fields = 'id,name,size,md5Checksum,mimeType,parents,trashed,appProperties,createdTime' ) {
		return $this->json( 'GET', 'files/' . rawurlencode( $id ), [ 'fields' => $fields, 'supportsAllDrives' => 'true' ] );
	}

	public function find( $q, $fields = 'files(id,name,size,md5Checksum,mimeType,parents,appProperties,createdTime,modifiedTime)', $limit = 1000 ) {
		$files = [];
		$token = '';
		do {
			$query = [
				'q'                         => $q,
				'fields'                    => 'nextPageToken,' . $fields,
				'pageSize'                  => min( 1000, $limit ),
				'supportsAllDrives'         => 'true',
				'includeItemsFromAllDrives' => 'true',
				'corpora'                   => 'allDrives',
			];
			if ( $token ) {
				$query['pageToken'] = $token;
			}
			$res   = $this->json( 'GET', 'files', $query );
			$files = array_merge( $files, $res['files'] ?? [] );
			$token = $res['nextPageToken'] ?? '';
		} while ( $token && count( $files ) < $limit );

		return $files;
	}

	public static function q( $value ) {
		return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value ) . "'";
	}

	public function create_folder( $name, $parent = 'root', $props = [] ) {
		$body = [ 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [ $parent ] ];
		if ( $props ) {
			$body['appProperties'] = $props;
		}

		return $this->json( 'POST', 'files', [ 'supportsAllDrives' => 'true', 'fields' => 'id,name' ], $body );
	}

	/** A folder by name in a parent, made when missing. */
	public function ensure_folder( $name, $parent = 'root', $props = [] ) {
		$q = sprintf( "name = %s and %s in parents and mimeType = 'application/vnd.google-apps.folder' and trashed = false", self::q( $name ), self::q( $parent ) );
		$found = $this->find( $q, 'files(id,name)', 1 );
		if ( $found ) {
			return $found[0];
		}

		return $this->create_folder( $name, $parent, $props );
	}

	/** Small files (manifests) in one request. */
	public function put_small( $name, $parent, $content, $mime = 'application/json', $props = [], $file_id = '' ) {
		$boundary = 'igd' . wp_generate_password( 16, false );
		$meta     = $file_id ? [] : [ 'name' => $name, 'parents' => [ $parent ] ];
		if ( $props ) {
			$meta['appProperties'] = $props;
		}
		$body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . wp_json_encode( (object) $meta ) . "\r\n"
		        . "--$boundary\r\nContent-Type: $mime\r\n\r\n" . $content . "\r\n--$boundary--";

		$url = $file_id ? self::UPLOAD . '/' . rawurlencode( $file_id ) : self::UPLOAD;
		$res = $this->request( $file_id ? 'PATCH' : 'POST', $url . '?uploadType=multipart&supportsAllDrives=true&fields=id,name,size,md5Checksum', [
			'headers' => [ 'Content-Type' => "multipart/related; boundary=$boundary" ],
			'body'    => $body,
		] );
		if ( $res['code'] >= 300 ) {
			throw $this->error( $res, __( 'Saving to Google Drive', 'integrate-google-drive' ) );
		}

		return json_decode( $res['body'], true );
	}

	public function get_content( $id ) {
		$res = $this->request( 'GET', self::API . 'files/' . rawurlencode( $id ) . '?alt=media&supportsAllDrives=true' );
		if ( $res['code'] >= 300 ) {
			throw $this->error( $res, __( 'Reading from Google Drive', 'integrate-google-drive' ) );
		}

		return $res['body'];
	}

	/** Moves to the Drive bin (emptied by Google after 30 days). */
	public function trash( $id ) {
		try {
			$this->json( 'PATCH', 'files/' . rawurlencode( $id ), [ 'supportsAllDrives' => 'true', 'fields' => 'id' ], [ 'trashed' => true ] );
		} catch ( \Exception $e ) {
			// Already gone from Drive: nothing left to remove
			if ( ! ( $e instanceof Missing ) && false === stripos( $e->getMessage(), 'not found' ) ) {
				throw $e;
			}
		}
	}

	public function about() {
		return $this->json( 'GET', 'about', [ 'fields' => 'storageQuota,user(emailAddress,displayName)' ] );
	}

	/* ------------------------------------------------------------------
	 * Resumable upload
	 * ------------------------------------------------------------------ */

	public function start_upload( $name, $parent, $size, $mime = 'application/octet-stream', $props = [] ) {
		$meta = [ 'name' => $name, 'parents' => [ $parent ] ];
		if ( $props ) {
			$meta['appProperties'] = $props;
		}
		$res = $this->request( 'POST', self::UPLOAD . '?uploadType=resumable&supportsAllDrives=true&fields=id,name,size,md5Checksum', [
			'headers' => [
				'Content-Type'            => 'application/json; charset=UTF-8',
				'X-Upload-Content-Type'   => $mime,
				'X-Upload-Content-Length' => (string) $size,
			],
			'body'    => wp_json_encode( $meta ),
		] );

		$location = $res['headers']['location'] ?? '';
		if ( $res['code'] >= 300 || ! $location ) {
			throw $this->error( $res, __( 'Starting the upload', 'integrate-google-drive' ) );
		}

		return is_array( $location ) ? reset( $location ) : $location;
	}

	/**
	 * Send the next piece of a file.
	 *
	 * @return array{offset:int, file:array|null} the next byte to send, and the Drive file once complete
	 */
	public function upload_chunk( $session, $path, $offset, $total, $size = self::CHUNK ) {
		if ( 0 === $total ) {
			$res = $this->request( 'PUT', $session, [ 'headers' => [ 'Content-Range' => 'bytes */0', 'Content-Length' => '0' ], 'body' => '', 'timeout' => 60 ], 3 );

			return $this->upload_result( $res, $session, 0, 0 );
		}

		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			throw new \Exception( sprintf( __( 'Could not read %s', 'integrate-google-drive' ), basename( $path ) ) );
		}
		$size = max( 262144, (int) ( floor( $size / 262144 ) * 262144 ) ); // Drive wants multiples of 256 KB

		// Straight from the disk to Google, over the kept-open connection
		if ( self::streams() ) {
			$len = (int) min( $size, $total - $offset );
			$end = $offset + $len - 1;
			fseek( $fh, $offset );
			$res = $this->stream( $session, [ "Content-Range: bytes $offset-$end/$total", 'Content-Type: application/octet-stream' ], [
				CURLOPT_UPLOAD     => true,
				CURLOPT_INFILE     => $fh,
				CURLOPT_INFILESIZE => $len,
			], max( 180, (int) ceil( $len / 262144 ) ) );
			$ok  = $res && in_array( $res['code'], [ 200, 201, 308 ], true );
			self::stream_result( $ok );

			if ( $ok ) {
				fclose( $fh );

				return $this->upload_result( $res, $session, $offset + $len, $total );
			}

			// It did not go through. Google may still have part of it: ask, and carry on from there
			$at = $this->upload_status( $session, $total );
			if ( $at['file'] || $at['offset'] !== $offset ) {
				fclose( $fh );

				return $at;
			}
			$size = min( $size, self::CHUNK ); // the ordinary request holds the piece in memory
		}

		fseek( $fh, $offset );
		$data = fread( $fh, $size );
		fclose( $fh );

		$len = strlen( $data );
		$end = $offset + $len - 1;

		$res = $this->request( 'PUT', $session, [
			'headers' => [ 'Content-Range' => "bytes $offset-$end/$total", 'Content-Type' => 'application/octet-stream' ],
			'body'    => $data,
			'timeout' => 180,
		], 3 );

		return $this->upload_result( $res, $session, $offset + $len, $total );
	}

	/** Where an interrupted upload stands, so it can carry on from there. */
	public function upload_status( $session, $total ) {
		$res = $this->request( 'PUT', $session, [ 'headers' => [ 'Content-Range' => "bytes */$total", 'Content-Length' => '0' ], 'body' => '' ], 3 );

		return $this->upload_result( $res, $session, null, $total );
	}

	protected function upload_result( $res, $session, $sent_to, $total ) {
		if ( 200 === $res['code'] || 201 === $res['code'] ) {
			return [ 'offset' => $total, 'file' => json_decode( $res['body'], true ) ];
		}

		if ( 308 === $res['code'] ) {
			$range = $res['headers']['range'] ?? '';
			$range = is_array( $range ) ? reset( $range ) : $range;
			$next  = preg_match( '/bytes=0-(\d+)/', (string) $range, $m ) ? (int) $m[1] + 1 : 0;

			return [ 'offset' => $next, 'file' => null ];
		}

		if ( 404 === $res['code'] || 410 === $res['code'] ) {
			throw new UploadExpired( __( 'The upload session expired', 'integrate-google-drive' ) );
		}

		throw $this->error( $res, __( 'Uploading to Google Drive', 'integrate-google-drive' ) );
	}

	/* ------------------------------------------------------------------
	 * Ranged download
	 * ------------------------------------------------------------------ */

	/**
	 * Append bytes [start, end] of a Drive file to a local file.
	 *
	 * @return int bytes written
	 */
	public function download_range( $id, $start, $end, $path ) {
		$url = self::API . 'files/' . rawurlencode( $id ) . '?alt=media&supportsAllDrives=true&acknowledgeAbuse=true';

		// Straight from Google into the file, over the kept-open connection (no temporary copy)
		if ( self::streams() ) {
			clearstatcache( true, $path );
			$before = file_exists( $path ) ? filesize( $path ) : 0;
			$out    = fopen( $path, 'ab' );
			if ( $out ) {
				$res = $this->stream( $url, [ "Range: bytes=$start-$end" ], [ CURLOPT_FILE => $out ], max( 300, (int) ceil( ( $end - $start + 1 ) / 262144 ) ) );
				fclose( $out );
				clearstatcache( true, $path );
				$got = filesize( $path ) - $before;
				$ok  = $res && 206 === $res['code'] && $got === $end - $start + 1;
				self::stream_result( $ok );

				if ( $ok ) {
					return $got;
				}

				// Anything else (an error page, half a range): take it out again and fetch it the ordinary way
				$fix = fopen( $path, 'r+b' );
				if ( $fix ) {
					ftruncate( $fix, $before );
					fclose( $fix );
				}
				if ( $end - $start + 1 > 33554432 ) {
					$end = $start + 33554432 - 1; // the ordinary way keeps a temporary copy: stay moderate
				}
			}
		}

		$tmp = $path . '.part';
		$res = $this->request( 'GET', $url, [
			'headers'  => [ 'Range' => "bytes=$start-$end" ],
			'timeout'  => 300,
			'stream'   => true,
			'filename' => $tmp,
		] );

		if ( 206 !== $res['code'] && 200 !== $res['code'] ) {
			$body = file_exists( $tmp ) ? (string) file_get_contents( $tmp, false, null, 0, 4096 ) : '';
			@unlink( $tmp );
			throw $this->error( [ 'code' => $res['code'], 'body' => $body ], __( 'Downloading from Google Drive', 'integrate-google-drive' ) );
		}

		$written = 0;
		$in      = fopen( $tmp, 'rb' );
		$out     = fopen( $path, 'ab' );
		if ( 200 === $res['code'] && $start > 0 ) {
			fseek( $in, $start ); // server ignored the range
		}
		while ( ! feof( $in ) ) {
			$buf = fread( $in, 1048576 );
			if ( 200 === $res['code'] && $written + strlen( $buf ) > $end - $start + 1 ) {
				$buf = substr( $buf, 0, $end - $start + 1 - $written );
			}
			$written += fwrite( $out, $buf );
			if ( 200 === $res['code'] && $written >= $end - $start + 1 ) {
				break;
			}
		}
		fclose( $in );
		fclose( $out );
		@unlink( $tmp );

		return $written;
	}
}

/** A Drive file or folder no longer exists. */
class Missing extends \Exception {
}

class UploadExpired extends \Exception {
}
