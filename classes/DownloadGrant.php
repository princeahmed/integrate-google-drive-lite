<?php
namespace IGD;

defined( 'ABSPATH' ) || exit;

/** Bearer links issued only by trusted server-side download integrations. */
class DownloadGrant {
    /** Published ACF selections are public download targets, independent of modules. */
    public static function acf_legacy( array $request ) {
        if ( ! function_exists( 'acf_get_field' ) ) { return false; }
        $id = $request['id'] ?? '';
        $account = $request['accountId'] ?? '';
        if ( ! is_string( $id ) || ! is_string( $account )
            || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $id ) || ! $account ) { return false; }
        // Never trust shortcodeId, nonce, or an ACF marker supplied in the URL.
        // Verify an exact saved selection and its real ACF field definition.
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
             INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE p.post_status = 'publish' AND m.meta_value LIKE %s",
            '%' . $wpdb->esc_like( $id ) . '%'
        ), ARRAY_A );
        foreach ( $rows ?: [] as $row ) {
            $reference = get_post_meta( $row['post_id'], '_' . $row['meta_key'], true );
            $field = is_string( $reference ) ? acf_get_field( $reference ) : false;
            if ( ! $field || ( $field['type'] ?? '' ) !== 'integrate_google_drive_field' ) { continue; }
            $files = json_decode( $row['meta_value'], true );
            if ( ! is_array( $files ) ) { continue; }
            foreach ( $files as $file ) {
                if ( ! is_array( $file ) || ( $file['id'] ?? '' ) !== $id
                    || ( $file['accountId'] ?? $file['account_id'] ?? '' ) !== $account ) { continue; }
                if ( Helpers::is_dir( $file ) ) { continue; }
                $access = Access::for_download( $id, $account );
                $access->file( $id, $account );
                return [ 'id' => $id, 'account' => $account, 'folder' => false, 'expires' => 0 ];
            }
        }
        return false;
    }

    /** A zero TTL creates a durable, non-expiring grant; positive TTLs stay temporary. */
    public static function link( array $file, $ttl = 86400, $ajax = false ) {
        $id = $file['id'] ?? '';
        $account = $file['accountId'] ?? $file['account_id'] ?? '';
        if ( ! is_string( $id ) || ! is_string( $account ) || ! $id || ! $account ) { return ''; }
        $token = bin2hex( random_bytes( 32 ) );
        $folder = Helpers::is_dir( $file );
        $key = 'igd_download_grant_' . hash( 'sha256', $token );
        $permanent = 0 === $ttl;
        $grant = [
            'id' => $id, 'account' => $account, 'folder' => $folder,
            'expires' => $permanent ? 0 : time() + max( 1, (int) $ttl ),
        ];
        // Options survive transient/object-cache cleanup and are never autoloaded.
        $stored = $permanent
            ? add_option( $key, $grant, '', false )
            : set_transient( $key, $grant, max( 1, (int) $ttl ) );
        if ( ! $stored ) { return ''; }
        return $ajax
            ? add_query_arg( [ 'action' => 'igd_download', 'download_grant' => $token ], admin_url( 'admin-ajax.php' ) )
            : add_query_arg( [ 'igd_download' => 1, 'download_grant' => $token ], home_url( '/' ) );
    }

    /** Resolve only for the download endpoint; caller-supplied targets cannot widen the grant. */
    public static function resolve( $token ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { Access::deny(); }
        $key = 'igd_download_grant_' . hash( 'sha256', $token );
        $grant = get_option( $key, false );
        if ( ! $grant ) {
            $grant = get_transient( $key );
            // Also preserves records held only in an external object cache. Keep the
            // original expiry: old commerce/email grants must not become permanent.
            if ( $grant && ! add_option( $key, $grant, '', false ) ) {
                error_log( '[IGD] Unable to preserve a legacy download grant.' );
            }
        }
        if ( ! $grant || ( $grant['expires'] !== 0 && $grant['expires'] <= time() ) ) { Access::deny(); }
        $access = Access::for_download( $grant['id'], $grant['account'] );
        $access->file( $grant['id'], $grant['account'] );
        return $grant;
    }
}
