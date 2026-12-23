<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/** Per-upload bearer secret, additionally bound to the WP login session and module. */
class UploadReceipt {
    private static function owner( $create = false ) {
        if ( is_user_logged_in() ) { return hash( 'sha256', get_current_user_id() . ':' . wp_get_session_token() ); }
        $session = $_COOKIE['igd_upload_session'] ?? '';
        if ( ! is_string( $session ) || ! preg_match( '/^[a-f0-9]{64}$/D', $session ) ) {
            if ( ! $create ) { return ''; }
            $session = bin2hex( random_bytes( 32 ) );
            setcookie( 'igd_upload_session', $session, [
                'expires' => time() + DAY_IN_SECONDS, 'path' => COOKIEPATH ?: '/',
                'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
            ] );
            $_COOKIE['igd_upload_session'] = $session;
        }
        return hash( 'sha256', 'guest:' . $session );
    }

    /** Identifies the visitor (login session, or the guest upload cookie); empty when there is none yet. */
    public static function owner_key() { return self::owner(); }

    /**
     * The logged-in user behind a request WordPress treated as logged out: a REST call sent without the
     * login nonce (Contact Form 7 submits this way) still carries a valid login cookie. 0 when there is none.
     */
    public static function cookie_user_id() {
        if ( is_user_logged_in() ) { return 0; }
        return (int) wp_validate_auth_cookie( '', 'logged_in' );
    }

    /** owner_key() for that user, so their form submission can use the files they uploaded; empty when there is none. */
    public static function cookie_owner_key() {
        $user_id = self::cookie_user_id();
        if ( ! $user_id ) { return ''; }
        $cookie = wp_parse_auth_cookie( '', 'logged_in' );
        return ! empty( $cookie['token'] ) ? hash( 'sha256', $user_id . ':' . $cookie['token'] ) : '';
    }

    public static function issue( $account, $folder, $cleanup = true ) {
        $token = bin2hex( random_bytes( 32 ) );
        set_transient( 'igd_upload_' . hash( 'sha256', $token ), [
            'owner' => self::owner( true ), 'context' => Access::$current->context(),
            'account' => $account, 'folder' => $folder, 'cleanup' => $cleanup, 'file' => '', 'expires' => time() + DAY_IN_SECONDS,
        ], DAY_IN_SECONDS );
        return $token;
    }

    public static function verify( $token, $id, $account, $cleanup = false ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { Access::deny(); }
        $key = 'igd_upload_' . hash( 'sha256', $token );
        $record = get_transient( $key );
        if ( ! $record || $record['expires'] <= time() || ! hash_equals( $record['owner'], self::owner() )
             || $record['context'] !== Access::$current->context() || $record['account'] !== $account
             || ( $cleanup && ! $record['cleanup'] ) || ( $record['file'] && $record['file'] !== $id ) ) { Access::deny(); }
        // Read the file again from Drive: when an upload replaced an existing file, the copy remembered
        // a moment ago (while checking the file to replace) still has the old receipt.
        Access::$current->fresh_metadata( $id, $account );
        $file = Access::$current->file( $id, $account, false );
        $item = Access::$current->metadata( $id, $account );
        $properties = $item->getAppProperties() ?: [];
        if ( ! hash_equals( hash( 'sha256', $token ), $properties['igdUploadReceipt'] ?? '' )
             || ! in_array( $record['folder'], $file['parents'] ?? [], true ) ) { Access::deny(); }
        $record['file'] = $id;
        set_transient( $key, $record, max( 1, $record['expires'] - time() ) );
        return $file;
    }

    public static function consume( $token ) {
        if ( is_string( $token ) ) { delete_transient( 'igd_upload_' . hash( 'sha256', $token ) ); }
    }
}
