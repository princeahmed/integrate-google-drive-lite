<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Thumbnails served through the site ("?igd_preview_image=1&id=…").
 *
 * This class only needs WordPress core, so plugin.php can call serve_saved() as soon as the plugin file is read:
 * a thumbnail that is already saved is answered before the other plugins, the theme and "init" run.
 * Looking a file up and fetching a new thumbnail from Google stays in Hooks::preview_image().
 */
class PreviewImage {

    /**
     * Read the request.
     *
     * @return array|false [ id, account_id, attributes, thumbnail_path, miss_path ], or false when the file ID is not valid.
     */
    public static function request() {
        $id         = sanitize_text_field( wp_unslash( $_GET['id'] ?? '' ) );
        $account_id = sanitize_text_field( wp_unslash( $_GET['account_id'] ?? $_GET['accountId'] ?? '' ) );
        $size       = sanitize_key( $_GET['size'] ?? 'medium' );
        $w          = isset( $_GET['width'] ) ? min( 4096, max( 1, intval( $_GET['width'] ) ) ) : 300;
        $h          = isset( $_GET['height'] ) ? min( 4096, max( 1, intval( $_GET['height'] ) ) ) : 300;

        // Drive IDs are letters, digits, "-" and "_". Anything else is not a file (and never a file name on disk).
        if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_-]{1,120}$/D', $id ) ) {
            return false;
        }

        // Determine thumbnail size suffix
        $suffix_map = [
                'custom'  => "=w{$w}-h{$h}",
                'small'   => '=w300-h300',
                'medium'  => '=h600-nu',
                'large'   => '=w1024-h768-p-k-nu',
                'full'    => '=s0',
                'default' => '=w200-h190-p-k-nu-iv1',
        ];
        $attributes = $suffix_map[ $size ] ?? $suffix_map['default'];

        $upload    = wp_upload_dir( null, false );
        $cache_dir = trailingslashit( $upload['basedir'] ) . 'integrate-google-drive-thumbnails';

        return [
                'id'             => $id,
                'account_id'     => $account_id,
                'attributes'     => $attributes,
                'cache_dir'      => $cache_dir,
                'thumbnail_path' => $cache_dir . '/' . $id . $attributes . '.png',
                'miss_path'      => $cache_dir . '/' . $id . '.miss',
        ];
    }

    /**
     * Answer from what is already saved on disk, without the database or Google:
     * a thumbnail checked against Drive within the last day, or a file that could not be found a moment ago.
     * Returns when neither applies, so the full lookup can run later in the request.
     */
    public static function serve_saved() {
        if ( empty( $_GET['igd_preview_image'] ) || headers_sent() ) {
            return;
        }

        $request = self::request();

        if ( ! $request ) {
            self::error( 400, 'File ID is required.', DAY_IN_SECONDS );
        }

        $thumbnail_path = $request['thumbnail_path'];
        $miss_path      = $request['miss_path'];

        // 1. Saved thumbnail, checked against Drive within the last day.
        //    (Its modified time is the file's own; its change time is when it was saved here.)
        if ( is_file( $thumbnail_path ) && filesize( $thumbnail_path ) > 0 && ( time() - (int) filectime( $thumbnail_path ) ) < DAY_IN_SECONDS ) {
            self::send( $thumbnail_path );
        }

        // 2. A file that could not be found a moment ago is not looked up again yet.
        //    The marker holds the status to repeat and the time it stops counting.
        if ( is_file( $miss_path ) ) {
            $miss = explode( ':', (string) @file_get_contents( $miss_path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

            if ( 2 === count( $miss ) && (int) $miss[1] > time() ) {
                $status = 503 === (int) $miss[0] ? 503 : 404;
                self::error( $status, 404 === $status ? 'File not found.' : 'Google Drive is busy. Please try again shortly.', min( 600, (int) $miss[1] - time() ) );
            }
        }
    }

    /** Drop whatever other code has buffered so far. Stops at a buffer that cannot be removed instead of looping on it. */
    private static function clean_buffers() {
        $levels = ob_get_level();

        while ( $levels-- > 0 && ob_get_level() ) {
            if ( ! @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                break;
            }
        }
    }

    /**
     * End the request with a short text answer that browsers and CDNs may keep for a while,
     * so a missing picture is not asked for again on every page view.
     */
    public static function error( $status, $message, $max_age ) {
        self::clean_buffers();

        status_header( $status );
        header( 'Content-Type: text/plain; charset=utf-8' );
        header( 'Cache-Control: public, max-age=' . max( 0, (int) $max_age ) );
        header( 'X-Robots-Tag: noindex' );

        if ( 503 === (int) $status ) {
            header( 'Retry-After: ' . max( 1, (int) $max_age ) );
        }

        echo esc_html( $message );
        exit;
    }

    /** Send a saved thumbnail (by path), or image bytes held in memory, with caching headers; answers 304 when unchanged. */
    public static function send( $path, $body = '', $content_type = '', $last_modified = 0 ) {
        if ( '' !== $path ) {
            $info          = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            $content_type  = ! empty( $info['mime'] ) ? $info['mime'] : '';
            $last_modified = (int) filemtime( $path );
            $length        = (int) filesize( $path );

            if ( ! $content_type ) {
                // Not a picture after all: drop it so the next request starts clean
                @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                self::error( 404, 'File not found.', 120 );
            }
        } else {
            $length = strlen( $body );
        }

        $etag = '"' . md5( $last_modified . ':' . $length ) . '"';

        self::clean_buffers();

        header( 'Cache-Control: public, max-age=' . DAY_IN_SECONDS . ', stale-while-revalidate=' . WEEK_IN_SECONDS );
        header( 'Etag: ' . $etag );
        header( 'X-Robots-Tag: noindex' );

        if ( $last_modified ) {
            header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $last_modified ) . ' GMT' );
        }

        $none_match     = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
        $modified_since = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? strtotime( (string) wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) : false;

        if ( ( '' !== $none_match && $none_match === $etag ) || ( '' === $none_match && $last_modified && $modified_since === $last_modified ) ) {
            status_header( 304 );
            exit;
        }

        status_header( 200 );
        header( 'Content-Type: ' . ( $content_type ?: 'image/jpeg' ) );
        header( 'Content-Length: ' . $length );

        if ( '' !== $path ) {
            readfile( $path );
        } else {
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- image bytes
        }

        exit;
    }
}
