<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Records file activity (views, downloads, uploads, searches, shares, changes) for Insights.
 *
 * Replaces the logging half of the old Statistics class. Reading, exporting and clearing the
 * log is done by Insights, behind its own permission checks.
 */
class ActivityLog {

	private static $instance = null;

	/** Event types a browser may report itself (everything else is recorded by the server). */
	const BROWSER_TYPES = [ 'preview' ];

	public function __construct() {
		add_action( 'igd_insert_log', [ $this, 'insert_log' ] );

		// Previews opened in the lightbox are reported by the browser
		add_action( 'wp_ajax_igd_log', [ $this, 'handle_log' ] );
		add_action( 'wp_ajax_nopriv_igd_log', [ $this, 'handle_log' ] );
	}

	/**
	 * A preview reported by the browser. Only files the visitor's module actually shows are recorded,
	 * with the name and type Drive reports (never what the request claims).
	 */
	public function handle_log() {
		Ajax::instance()->check_nonce();

		$type = sanitize_key( $_POST['type'] ?? 'preview' );
		if ( ! in_array( $type, self::BROWSER_TYPES, true ) ) {
			wp_send_json_error( null, 400 );
		}

		$file_id    = sanitize_text_field( wp_unslash( $_POST['file_id'] ?? '' ) );
		$account_id = sanitize_text_field( wp_unslash( $_POST['account_id'] ?? '' ) );

		if ( '' === $file_id ) {
			wp_send_json_error( null, 400 );
		}

		try {
			$access     = Access::authorize( 'preview', true );
			$account_id = $access->account( $account_id );
			$file       = $access->file( $file_id, $account_id );
		} catch ( \RuntimeException $e ) {
			wp_send_json_error( null, 403 );
		}

		$this->insert_log( [
			'type'       => $type,
			'file_id'    => $file['id'] ?? $file_id,
			'file_name'  => $file['name'] ?? '',
			'file_type'  => $file['type'] ?? '',
			'account_id' => $account_id,
		] );

		wp_send_json_success();
	}

	public function insert_log( $data = [] ) {

		if ( empty( $data ) || ! is_array( $data ) ) {
			return;
		}

		$file_id = (string) ( $data['file_id'] ?? '' );
		$type    = (string) ( $data['type'] ?? 'preview' );

		// Insights: only what the site owner chose to record
		if ( class_exists( '\\IGD\\Insights' ) && ! Insights::should_track( $type ) ) {
			return;
		}

		$account_id = $data['account_id'] ?? '';
		$created_at = $data['created_at'] ?? current_time( 'mysql' );
		$user_id    = $data['user_id'] ?? get_current_user_id();
		$referer    = wp_get_referer() ?: '';

		if ( 'search' === $type ) {
			// For searches file_id holds the search term
			$file_name = '';
			$file_type = '';
		} else {
			$file_name = $data['file_name'] ?? null;
			$file_type = $data['file_type'] ?? null;

			if ( is_null( $file_name ) || is_null( $file_type ) ) {
				$file = App::instance( $account_id )->get_file_by_id( $file_id );

				if ( ! $file ) {
					return;
				}

				$file_name = $file['name'];
				$file_type = $file['type'];
			}
		}

		$shortcode_data = Shortcode::get_current_shortcode();
		$shortcode_id   = $shortcode_data['id'] ?? 0;

		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'integrate_google_drive_logs',
			[
				'shortcode_id' => $shortcode_id,
				'page'         => substr( (string) $referer, 0, 2000 ),
				'type'         => substr( $type, 0, 50 ),
				'user_id'      => $user_id,
				'file_id'      => substr( $file_id, 0, 255 ),
				'file_name'    => substr( (string) $file_name, 0, 255 ),
				'file_type'    => substr( (string) $file_type, 0, 255 ),
				'account_id'   => $account_id,
				'created_at'   => $created_at,
				'visitor'      => class_exists( '\\IGD\\Insights' ) ? Insights::visitor_id() : null,
				'meta'         => isset( $data['meta'] ) && is_scalar( $data['meta'] ) ? substr( (string) $data['meta'], 0, 190 ) : null,
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
