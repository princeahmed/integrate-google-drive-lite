<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Facts about the current request: the visitor's IP address and where they came from.
 */
class Request {

	public static function get_user_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';

		$proxies = (array) apply_filters( 'igd_trusted_proxies', [] );
		if ( $ip && $proxies && self::ip_in_list( $ip, $proxies ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			// Walk the chain from the nearest hop; the first address that isn't a trusted proxy is the visitor
			$chain = array_reverse( array_map( 'trim', explode( ',', (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) );
			foreach ( $chain as $hop ) {
				if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) {
					break;
				}
				$ip = $hop;
				if ( ! self::ip_in_list( $hop, $proxies ) ) {
					break;
				}
			}
		}

		return (string) apply_filters( 'igd_client_ip', $ip );
	}

	public static function ip_in_list( $ip, array $list ) {
		foreach ( $list as $entry ) {
			$entry = trim( (string) $entry );
			if ( $entry === $ip ) {
				return true;
			}
			if ( false !== strpos( $entry, '/' ) && filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				list( $subnet, $bits ) = explode( '/', $entry, 2 );
				$bits = (int) $bits;
				if ( filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && $bits >= 0 && $bits <= 32 ) {
					$mask = $bits ? ( -1 << ( 32 - $bits ) ) & 0xFFFFFFFF : 0;
					if ( ( ip2long( $ip ) & $mask ) === ( ip2long( $subnet ) & $mask ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	public static function get_referrer() {
		$url = '';

		if ( isset( $_REQUEST['page_url'] ) ) {
			$url = filter_var( $_REQUEST['page_url'], FILTER_SANITIZE_URL );
		} elseif ( isset( $_SERVER['HTTP_REFERER'] ) ) {
			$url = $_SERVER['HTTP_REFERER'];
		}

		$sanitizedUrl = preg_replace( '/[^\P{C}\n\t ]+/u', '', $url ); // Remove non-printable chars
		$sanitizedUrl = str_replace( [ "\r", "\n" ], [ '\r', '\n' ], $sanitizedUrl ); // Escape newlines

		return esc_url( $sanitizedUrl, null, 'db' );
	}
}
