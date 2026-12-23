<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's settings (the igd_settings option), read and written in one place.
 *
 * - Writes merge the changed keys into the stored settings, so pages that save different
 *   settings never undo each other's changes.
 * - Keys owned by the Insights, User Folders and Client Reviews pages are saved only by those
 *   pages; the Settings page sends its whole copy back on every change and would otherwise
 *   restore values that were changed elsewhere since it was opened.
 * - Values that end up inside the page's HTML are cleaned before they are stored.
 */
class Settings {

	const OPTION = 'igd_settings';

	/** Settings that only people who can open the settings page may see in the browser. */
	const SECRET = [ 'clientID', 'clientSecret', 'emailReportRecipients', 'proofNotifyRecipients', 'limitsNotificationEmail', 'notificationEmail' ];

	/** Stored by the User Folders page alongside its own keys. */
	const DERIVED_PAGE_KEYS = [ 'deleteAutoPrivateFolders' ];

	/* ---------------------------------------------------------
	 * Reading
	 * --------------------------------------------------------- */

	/** All stored settings. WordPress keeps options in memory, so this is cheap and always current. */
	public static function all() {
		$settings = get_option( self::OPTION, [] );

		return is_array( $settings ) ? $settings : [];
	}

	/**
	 * One setting, or $default when it is not stored.
	 * As before, $default is also returned for any key while nothing has been saved yet.
	 */
	public static function get( $key, $default = null ) {
		$settings = self::all();

		if ( empty( $settings ) && ! empty( $default ) ) {
			return $default;
		}

		return $settings[ $key ] ?? $default;
	}

	/** Settings safe to print into a page for the current user. */
	public static function for_browser() {
		$settings = self::all();

		if ( ! isset( $settings['emailReportRecipients'] ) ) {
			$settings['emailReportRecipients'] = get_option( 'admin_email' );
		}

		if ( ! Helpers::user_can_access( 'settings' ) ) {
			$settings = array_diff_key( $settings, array_flip( self::SECRET ) );
		}

		return $settings;
	}

	/* ---------------------------------------------------------
	 * Writing
	 * --------------------------------------------------------- */

	/**
	 * Merge changed settings into the stored ones and save.
	 *
	 * @param array $changes key => new value; a null value removes the key.
	 *
	 * @return array The settings as stored now.
	 */
	public static function update( $changes ) {
		$old      = self::all();
		$settings = $old;

		foreach ( (array) $changes as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}

			if ( null === $value ) {
				unset( $settings[ $key ] );
			} else {
				$settings[ $key ] = $value;
			}
		}

		$settings = self::clean( $settings );

		if ( $settings !== $old ) {
			update_option( self::OPTION, $settings );

			do_action( 'igd_settings_updated', $settings, $old );
		}

		return $settings;
	}

	/**
	 * Save what changed between two copies of the settings: for code that edits a full copy.
	 * Only the keys it actually changed are written, so changes saved meanwhile elsewhere stay.
	 */
	public static function update_from( $before, $after ) {
		$changes = [];

		foreach ( (array) $after as $key => $value ) {
			if ( ! array_key_exists( $key, (array) $before ) || $before[ $key ] !== $value ) {
				$changes[ $key ] = $value;
			}
		}

		foreach ( (array) $before as $key => $value ) {
			if ( ! array_key_exists( $key, (array) $after ) ) {
				$changes[ $key ] = null;
			}
		}

		return $changes ? self::update( $changes ) : self::all();
	}

	/** Save one setting. */
	public static function set( $key, $value ) {
		return self::update( [ $key => $value ] );
	}

	/**
	 * Replace all settings (a reset, or an import from a backup).
	 *
	 * @return array The settings as stored now.
	 */
	public static function replace( $settings ) {
		$old      = self::all();
		$settings = self::clean( is_array( $settings ) ? $settings : [] );

		update_option( self::OPTION, $settings );

		do_action( 'igd_settings_updated', $settings, $old );

		return $settings;
	}

	/**
	 * Keys that the Insights, User Folders and Client Reviews pages save themselves.
	 * The Settings page shows none of them, so its copies are never newer than what is stored.
	 */
	public static function page_keys() {
		$keys = self::DERIVED_PAGE_KEYS;

		foreach ( [ Insights::class, UserFolders::class, ClientReviews::class ] as $class ) {
			if ( class_exists( $class ) && method_exists( $class, 'defaults' ) ) {
				$keys = array_merge( $keys, array_keys( $class::defaults() ) );
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Changes sent by the Settings page: everything except the keys other pages own.
	 */
	public static function from_settings_page( $posted ) {
		if ( ! is_array( $posted ) ) {
			return [];
		}

		return array_diff_key( $posted, array_flip( self::page_keys() ) );
	}

	/* ---------------------------------------------------------
	 * Cleaning
	 * --------------------------------------------------------- */

	/** Make stored values safe where they are printed into pages. */
	public static function clean( $settings ) {

		// Only plain values and lists (never objects)
		$settings = array_filter( $settings, function ( $value ) {
			return is_scalar( $value ) || is_array( $value ) || null === $value;
		} );

		// Printed inside a <style> tag on every page with a module
		if ( isset( $settings['customCss'] ) ) {
			$settings['customCss'] = self::clean_css( $settings['customCss'] );
		}

		if ( isset( $settings['primaryColor'] ) && ! self::is_color( $settings['primaryColor'] ) ) {
			unset( $settings['primaryColor'] );
		}

		return $settings;
	}

	/** Custom CSS without anything that could close the <style> tag it is printed in. */
	public static function clean_css( $css ) {
		if ( ! is_string( $css ) ) {
			return '';
		}

		$css = wp_strip_all_tags( $css );

		// A stray "</" (for example "</style" without the closing bracket) is never valid CSS
		return str_replace( '</', '<\/', $css );
	}

	/** #abc, #aabbcc, #aabbccdd, rgb(…) or rgba(…). */
	public static function is_color( $value ) {
		return is_string( $value ) && (bool) preg_match( '/^(#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|rgba?\(\s*[\d.\s,%]+\))$/i', trim( $value ) );
	}
}
