<?php

namespace IGD;

use ZipStream\Option\Archive;
use ZipStream\Option\File;
use ZipStream\Option\Method;
use ZipStream\ZipStream;

defined( 'ABSPATH' ) || exit();

class Zip {
	/**
	 * @var null
	 */
	protected static $instance = null;

	/**
	 * Google API Client
	 *
	 * @var \Exception|false|\IGDGoogle_Client|mixed
	 */
	private $client;

	/**
	 * Download files
	 *
	 * @var
	 */
	private $files;
	private $zip_handler;
	private $file_name;

	private $request_id;
	private $account_id;
	private $ignore_limit;
	private $action;
	private $status;
	private $downloaded = 0;
	private $total = 0;

	public function __construct( $files, $request_id, $account_id = '', $ignore_limit = false ) {
		$this->files        = $files;
		$this->request_id   = $request_id;
		$this->ignore_limit = $ignore_limit;

		$this->account_id = $account_id ?: ( ! empty( $files[0]['accountId'] ) ? $files[0]['accountId'] : Account::instance()->get_active_account_id() );

		$this->client = Client::instance( $this->account_id )->get_client();

		if ( ! class_exists( 'ZipStream' ) ) {
			require_once IGD_PATH . '/vendor/ZipStream/vendor/autoload.php';
		}
	}

	/**
	 * Start ZIP Download Proces
	 */
	public function do_zip() {
		$this->start();
		$this->create_zip_handler();
		$this->list_files();
		$this->end();

		exit();
	}

	public function start() {

		$file_ids = array_filter( wp_list_pluck( $this->files, 'id' ) );
		do_action( 'igd_before_download_zip_init', $this->files[0]['id'] ?? '', $this->account_id, $file_ids, $this->ignore_limit );

		ignore_user_abort( false );
		@set_time_limit( 0 );
		@ini_set( 'max_execution_time', 0 );
		@ini_set( 'default_socket_timeout', 0 );
		@ini_set( 'zlib.output_compression', 'Off' );
		@session_write_close();

		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', 1 );
		}

		$this->file_name = "drive-download-" . time() . ".zip";

		$this->status = esc_html__( 'Preparing Files...', 'integrate-google-drive' );
		$this->set_progress();

		// Stop WP from buffering
		wp_ob_end_flush_all();
	}

	public function create_zip_handler() {

		$options = new Archive();
		$options->setSendHttpHeaders( true );
		$options->setFlushOutput( true );
		$options->setZeroHeader( true );
		$options->setStatFiles( false );
		$options->setLargeFileMethod( Method::STORE() );
		$options->setContentType( 'application/octet-stream' );
		header( 'X-Accel-Buffering: no' );

		// create a new zip-stream object
		$this->zip_handler = new ZipStream( $this->file_name, $options );

		$this->action = 'indexing';
		$this->set_progress();
	}

	public function list_files() {
		$files   = [];
		$folders = [];

		if ( ! empty( $this->files ) ) {
			foreach ( $this->files as $file ) {
				$list = Helpers::get_files_recursive( $file );

				$files       = array_merge( $files, $list['files'] );
				$folders     = array_merge( $folders, $list['folders'] );
				$this->total += $list['size'];
			}
		}

		// Add folders
		$this->add_folders( $folders );

		// Add files
		$this->add_files( $files );
	}

	public function add_folders( $folders ) {
		if ( ! empty( $folders ) ) {
			foreach ( $folders as $folder ) {
				$this->zip_handler->addFile( $folder, '' );
			}
		}
	}

	public function add_files( $files ) {

		if ( ! empty( $files ) ) {
			foreach ( $files as $key => $file ) {
				$this->add_file_to_zip( $file );

				$this->action = 'downloading';
				$this->status = esc_html__( 'Downloading Files...', 'integrate-google-drive' );
				$this->set_progress();
			}
		}
	}

	public function add_file_to_zip( $file ) {
		@set_time_limit( 0 );

		$fileOptions = new File();
		$fileOptions->setMethod( Method::STORE() );

		if ( ! empty( $file['size'] ) ) {
			$fileOptions->setSize( (int) $file['size'] );
		}

		if ( ! empty( $file['updated'] ) ) {
			$date = new \DateTime();
			$date->setTimestamp( strtotime( $file['updated'] ) );
			$fileOptions->setTime( $date );
		}

		if ( ! empty( $file['description'] ) ) {
			$fileOptions->setComment( (string) $file['description'] );
		}

		$zip_path = $this->get_zip_path( $file );

		$download_stream = $this->open_download_stream( $file );

		if ( false === $download_stream ) {
			$this->add_file_to_zip_buffered( $file, $zip_path, $fileOptions );

			return;
		}

		try {
			$this->zip_handler->addFileFromPsr7Stream( $zip_path, $download_stream, $fileOptions );
			$this->downloaded += (int) ( $file['size'] ?? $download_stream->getBytesRead() );
		} catch ( \Exception $exception ) {
			$download_stream->close();
			error_log( 'Integrate Google Drive - Error: ' . sprintf( 'Error streaming ZIP file %s: %s', __LINE__, $exception->getMessage() ) );

			$this->action = 'failed';
			$this->status = esc_html__( 'Error creating ZIP file', 'integrate-google-drive' );
			$this->set_progress();

			exit();
		}

		$download_stream->close();

		Helpers::server_throttle();
	}

	private function get_zip_path( $file ) {
		$zip_path = trim( $file['path'], '/' );

		// check if path contains extension
		if ( ! preg_match( '/\.[a-zA-Z0-9]+$/', $zip_path ) ) {
			if ( ! empty( $file['extension'] ) ) {
				$zip_path .= '.' . $file['extension'];
			} elseif ( ! empty( $file['type'] ) ) {
				$extension = MimeTypes::mime_to_ext( $file['type'] );
				$zip_path  .= '.' . $extension;
			}
		}

		return $zip_path;
	}

	private function open_download_stream( $file ) {
		$token_data   = json_decode( $this->client->getAccessToken(), true );
		$access_token = $token_data['access_token'] ?? '';

		if ( empty( $access_token ) || ! filter_var( ini_get( 'allow_url_fopen' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return false;
		}

		$headers = [
			'Authorization: Bearer ' . $access_token,
			'Accept: */*',
		];

		$context = stream_context_create( [
			'http' => [
				'method'        => 'GET',
				'header'        => implode( "\r\n", $headers ),
				'ignore_errors' => true,
			],
		] );

		$stream = @fopen( esc_url_raw( $file['downloadLink'] ), 'rb', false, $context );

		if ( ! is_resource( $stream ) ) {
			return false;
		}

		$response_headers = $http_response_header ?? [];
		$response         = $this->parse_response_headers( $response_headers );

		if (
			$response['code'] >= 400
			|| ( ! empty( $file['size'] ) && false !== stripos( $response['content_type'], 'text/html' ) )
		) {
			fclose( $stream );
			error_log( 'Integrate Google Drive - Error: ' . sprintf(
				'Failed opening %s for ZIP streaming. HTTP code: %d, content type: %s',
				$file['name'] ?? $file['id'],
				$response['code'],
				$response['content_type']
			) );

			return false;
		}

		return new class( $stream, (int) ( $file['size'] ?? 0 ), $file['name'] ?? $file['id'] ) extends \ZipStream\Stream {
			private $expected_size;
			private $bytes_read = 0;
			private $name;

			public function __construct( $stream, $expected_size = 0, $name = '' ) {
				parent::__construct( $stream );

				$this->expected_size = (int) $expected_size;
				$this->name          = $name;
			}

			public function read( int $length ): string {
				$data = parent::read( $length );

				$this->bytes_read += strlen( $data );

				return $data;
			}

			public function eof(): bool {
				$is_eof = parent::eof();

				if ( $is_eof && $this->expected_size > 0 && $this->bytes_read < $this->expected_size ) {
					throw new \RuntimeException( sprintf(
						'Incomplete download for %s. Expected %d bytes, received %d bytes.',
						$this->name,
						$this->expected_size,
						$this->bytes_read
					) );
				}

				return $is_eof;
			}

			public function getSize(): ?int {
				return $this->expected_size > 0 ? $this->expected_size : null;
			}

			public function getBytesRead(): int {
				return $this->bytes_read;
			}
		};
	}

	private function parse_response_headers( $headers ) {
		$response = [
			'code'         => 0,
			'content_type' => '',
		];

		foreach ( (array) $headers as $header ) {
			if ( preg_match( '/^HTTP\/\S+\s+(\d+)/i', $header, $matches ) ) {
				$response['code'] = (int) $matches[1];
				continue;
			}

			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$response['content_type'] = trim( substr( $header, strlen( 'content-type:' ) ) );
			}
		}

		return $response;
	}

	private function add_file_to_zip_buffered( $file, $zip_path, $fileOptions ) {
		$download_stream = fopen( 'php://temp/maxmemory:' . ( 5 * 1024 * 1024 ), 'r+' );

		$request = new \IGDGoogle_Http_Request( $file['downloadLink'], 'GET' );

		$this->client->getIo()->setOptions( [
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FILE           => $download_stream,
			CURLOPT_HEADER         => false,
			CURLOPT_CONNECTTIMEOUT => 900,
			CURLOPT_TIMEOUT        => 0,
		] );

		try {
			$response = $this->client->getAuth()->authenticatedRequest( $request );
			// Freed automatically since PHP 8.0; the call is deprecated in PHP 8.5
			if ( PHP_VERSION_ID < 80000 ) {
				curl_close( $this->client->getIo()->getHandler() );
			}
		} catch ( \Exception $exception ) {
			fclose( $download_stream );
			error_log( 'Integrate Google Drive - Error: ' . sprintf( 'API Error on line %s: %s', __LINE__, $exception->getMessage() ) );

			return;
		}

		$downloaded_size = ftell( $download_stream );
		$content_type    = $response->getResponseHeaders()['content-type'] ?? '';
		$content_type    = is_array( $content_type ) ? implode( ' ', $content_type ) : $content_type;

		if (
			$response->getResponseHttpCode() >= 400
			|| ( ! empty( $file['size'] ) && $downloaded_size < (int) $file['size'] )
		) {
			fclose( $download_stream );
			error_log( 'Integrate Google Drive - Error: ' . sprintf(
				'Failed adding %s to ZIP. HTTP code: %d, expected size: %d, downloaded size: %d, content type: %s',
				$file['name'] ?? $file['id'],
				$response->getResponseHttpCode(),
				(int) ( $file['size'] ?? 0 ),
				$downloaded_size,
				$content_type
			) );

			return;
		}

		rewind( $download_stream );

		try {
			$this->zip_handler->addFileFromStream( $zip_path, $download_stream, $fileOptions );
			$this->downloaded += (int) ( $file['size'] ?? $downloaded_size );

		} catch ( \Exception $exception ) {
			error_log( 'Integrate Google Drive - Error: ' . sprintf( 'Error creating ZIP file %s: %s', __LINE__, $exception->getMessage() ) );

			$this->action = 'failed';
			$this->status = esc_html__( 'Error creating ZIP file', 'integrate-google-drive' );
			$this->set_progress();

			exit();
		}

		fclose( $download_stream );

		Helpers::server_throttle();
	}

	public function end() {
		$this->zip_handler->finish();

		delete_transient( 'igd_download_status_' . $this->request_id );
	}

	public function set_progress() {
		$status = [
			'downloaded' => $this->downloaded,
			'total'      => $this->total,
			'status'     => $this->status,
			'action'     => $this->action,
		];

		// Update progress
		return set_transient( 'igd_download_status_' . $this->request_id, $status, HOUR_IN_SECONDS );
	}

	/**
	 * @return Zip|null
	 */
	public static function instance( $files, $request_id, $account_id = '', $ignore_limit = false ) {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self( $files, $request_id, $account_id, $ignore_limit );
		}

		return self::$instance;
	}

}
