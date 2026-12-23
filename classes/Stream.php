<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

class Stream {

	protected static $instance = null;
	private $file;

	public function __construct( $file_id, $account_id, $ignore_limit = false ) {

		do_action( 'igd_before_stream_init', $file_id, $account_id, $ignore_limit );

		$app  = App::instance( $account_id );
		$file = $app->get_file_by_id( $file_id );

		if ( ! empty( $file['type'] ) && Helpers::is_shortcut( $file['type'] ) ) {
			$file = $app->get_file_by_id( $file['shortcutDetails']['targetId'] );
		}

		$this->file = $file;
		wp_using_ext_object_cache( false );
	}

	public function stream_content() {
		$referrer     = wp_get_raw_referer();
		$is_tutor_lms = strpos( $referrer, '/courses/' ) !== false;

		if ( Helpers::get_settings( 'secureVideoPlayback' ) && empty( $referrer ) ) {
			wp_die( 'Unauthorized access' );
		}

		if ( empty( $this->file['id'] ) || empty( $this->file['size'] ) ) {
			status_header( 404 );
			wp_die( 'File not found' );
		}

		// A player fetches one file in many range requests: count a play once, on its first request
		if ( self::is_first_request() ) do_action( 'igd_insert_log', [
			'type'       => 'stream',
			'file_id'    => $this->file['id'],
			'file_name'  => $this->file['name'],
			'file_type'  => $this->file['type'],
			'account_id' => $this->file['accountId'],
		] );

		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', 1 );
		}

		@ini_set( 'zlib.output_compression', 'Off' );
		@session_write_close();

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$chunk_size = $this->get_chunk_size( $is_tutor_lms ? 'high' : '' );
		$size       = $this->file['size'] ?? 0;
		$length     = $size;
		$start      = 0;
		$end        = $size - 1;

		header( 'Accept-Ranges: bytes' );
		header( 'Content-Type: ' . $this->file['type'] );
		header( 'X-Accel-Buffering: no' );
		header( 'Content-Disposition: inline; filename="' . sanitize_file_name( basename( $this->file['name'] ) ) . '"' );

		// Only the visitor's own browser may keep this: it passed a permission check, a shared cache or CDN must not reuse it
		$seconds_to_cache = 60 * 60 * 24;
		header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + $seconds_to_cache ) . ' GMT' );
		header( "Cache-Control: private, max-age={$seconds_to_cache}" );

		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$c_end = $end;
			list( , $range ) = explode( '=', $_SERVER['HTTP_RANGE'], 2 );

			if ( false !== strpos( $range, ',' ) ) {
				header( 'HTTP/1.1 416 Requested Range Not Satisfiable' );
				header( "Content-Range: bytes {$start}-{$end}/{$size}" );
				exit;
			}

			if ( '-' == $range ) {
				$c_start = $size - substr( $range, 1 );
			} else {
				$range   = explode( '-', $range );
				$c_start = (int) $range[0];
				$c_end   = isset( $range[1] ) && is_numeric( $range[1] ) ? (int) $range[1] : $size;
				$c_end   = min( $c_start + $chunk_size, $c_end );
			}

			$c_end = min( $c_end, $end );

			if ( $c_start > $c_end || $c_start > $size - 1 || $c_end >= $size ) {
				header( 'HTTP/1.1 416 Requested Range Not Satisfiable' );
				header( "Content-Range: bytes {$start}-{$end}/{$size}" );
				exit;
			}

			$start  = $c_start;
			$end    = $c_end;
			$length = $end - $start + 1;
			header( 'HTTP/1.1 206 Partial Content' );
		}

		header( "Content-Range: bytes {$start}-{$end}/{$size}" );
		header( 'Content-Length: ' . $length );

		@ini_set( 'max_execution_time', 0 );

		$chunk_start = $start;

		while ( $chunk_start <= $end ) {
			if ( connection_aborted() ) {
				break;
			}

			$chunk_end = min( $chunk_start + $chunk_size - 1, $end );
			$this->stream_get_chunk( $chunk_start, $chunk_end );
			$chunk_start = $chunk_end + 1;

			Helpers::server_throttle( $is_tutor_lms ? 'high' : '' );
		}

		exit;

	}

	private function stream_get_chunk( $start, $end, $chunked = true ) {
		$headers = $chunked ? [ 'Range' => 'bytes=' . $start . '-' . $end ] : [];

		if ( ! empty( $this->file['resourceKey'] ) ) {
			$headers['X-Goog-Drive-Resource-Keys'] = $this->file['id'] . '/' . $this->file['resourceKey'];
		}

		$request = new \IGDGoogle_Http_Request( $this->get_api_url(), 'GET', $headers );
		$request->disableGzip();

		$account_id = $this->file['accountId'] ?? '';
		$client     = App::instance( $account_id )->client;
		$client->getIo()->setOptions( [
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HEADER         => false,
			CURLOPT_WRITEFUNCTION  => [ $this, 'stream_chunk_to_output' ],
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT        => 30,
		] );

		try {
			$client->getAuth()->authenticatedRequest( $request );
		} catch ( \Exception $e ) {
			sleep( 1 );
			$client->getAuth()->authenticatedRequest( $request );
		}
	}

	/**
	 * True for the request that starts playback (no Range, or a range from byte 0), false for seeks and later chunks.
	 */
	public static function is_first_request() {
		if ( empty( $_SERVER['HTTP_RANGE'] ) ) {
			return true;
		}

		$range = trim( (string) $_SERVER['HTTP_RANGE'] );

		// Safari first probes with bytes=0-1, then asks for the file: count the real request only
		return 0 === strpos( $range, 'bytes=0-' ) && 'bytes=0-1' !== $range;
	}

	public function stream_chunk_to_output( $ch, $str ) {
		echo $str;

		flush();

		return strlen( $str );
	}

	private function get_chunk_size( $value = '' ) {
		$value = $value ?: Helpers::get_settings( 'serverThrottle', 'off' );

		switch ( $value ) {
			case 'high':
				$chunk_size = 1024 * 1024 * 2;
				break;
			case 'medium':
				$chunk_size = 1024 * 1024 * 10;
				break;
			case 'low':
				$chunk_size = 1024 * 1024 * 20;
				break;
			case 'off':
			default:
				$chunk_size = 1024 * 1024 * 50;
				break;
		}

		$free_mem = Helpers::get_free_memory_available();

		return $free_mem > 0 ? min( $free_mem - ( 1024 * 1024 * 5 ), $chunk_size ) : $chunk_size;
	}

	public function get_api_url() {
		return 'https://www.googleapis.com/drive/v3/files/' . $this->file['id'] . '?alt=media';
	}

	public static function instance( $file_id, $account_id, $ignore_limit = false ) {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self( $file_id, $account_id, $ignore_limit );
		}

		return self::$instance;
	}
}
