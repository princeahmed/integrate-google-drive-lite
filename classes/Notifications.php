<?php

namespace IGD;

class Notifications {

    private static $instance = null;

    private $files;
    private $type;
    private $notifications;

    public function __construct() {
        add_action( 'wp_ajax_igd_notification', [ $this, 'process_notification' ] );
        add_action( 'wp_ajax_nopriv_igd_notification', [ $this, 'process_notification' ] );

        // handle view and download notification
        add_action( 'wp_ajax_igd_send_view_download_notification', [ $this, 'process_view_download_notification' ] );
        add_action( 'wp_ajax_nopriv_igd_send_view_download_notification', [
                $this,
                'process_view_download_notification'
        ] );
    }

    public function process_view_download_notification() {
        // Normalize the legacy single-file entry point before the shared guard.
        $_POST['files'] = [ [ 'id' => $_POST['id'] ?? '', 'accountId' => $_POST['accountId'] ?? '' ] ];
        $this->process_notification();
    }

    public function process_notification() {
        Ajax::instance()->check_nonce();
        $this->sanitize_inputs();
        if ( $this->is_duplicate_request() ) {
            wp_send_json_success( [ 'message' => 'Duplicate prevented.' ] );
        }
        if ( empty( $this->files ) || empty( $this->notifications ) ) { Access::deny(); }
        $recipients = self::get_recipients( $this->notifications, $this->files );
        $primary_recipient = $recipients[0] ?? get_bloginfo( 'admin_email' );
        $headers = [ 'Content-Type: text/html; charset=UTF-8',
            'From: ' . sprintf( '%s <%s>', get_bloginfo( 'name' ), get_bloginfo( 'admin_email' ) ) ];
        if ( count( $recipients ) > 1 ) { $headers[] = 'Bcc: ' . implode( ',', array_slice( $recipients, 1 ) ); }
        $subject = sprintf( '%s | %s', get_bloginfo(), $this->construct_subject() );
        if ( $this->send_email( $primary_recipient, $subject, $this->prepare_message(), $headers ) ) {
            wp_send_json_success( [ 'message' => 'Notification sent successfully.' ] );
        }
        wp_send_json_error( [ 'message' => 'Failed to send notification.' ] );
    }

    private static function deletion_key( $access, $id, $account ) {
        return 'igd_deleted_notice_' . hash( 'sha256', wp_json_encode( [ get_current_user_id(), $access->context(), $account, $id ] ) );
    }

    /** Keep trusted pre-deletion metadata for the browser's subsequent notification request. */
    public static function record_deletions( $access, $files ) {
        foreach ( $files as $file ) {
            set_transient( self::deletion_key( $access, $file['id'], $file['accountId'] ), $file, 5 * MINUTE_IN_SECONDS );
        }
    }

    private function is_duplicate_request() {

        $file_ids = array_map(function($file) {
            return $file['id'] ?? '';
        }, $this->files);

        $key = 'igd_notify_' . md5( wp_json_encode([
                        $file_ids,
                        $this->type,
                        get_current_user_id()
                ]) );

        // Use object cache if available (atomic)
        if ( wp_cache_get( $key, 'igd' ) ) {
            return true;
        }

        wp_cache_set( $key, 1, 'igd', 30 );

        return false;
    }

    private function sanitize_inputs() {
        $type = $_POST['type'] ?? '';
        $operations = [ 'upload' => 'upload', 'delete' => 'delete_files', 'search' => 'search_files',
            'play' => 'preview', 'view' => 'preview', 'download' => 'download' ];
        if ( ! is_string( $type ) || ! isset( $operations[$type] ) ) { Access::deny(); }
        $access = Access::authorize( $operations[$type] );
        $config = $access->config();
        $notifications = $config['notifications'] ?? [];
        if ( empty( $notifications[$type . 'Notification'] ) ) { Access::deny(); }
        $posted = $_POST['files'] ?? [];
        if ( ! is_array( $posted ) || ! $posted ) { Access::deny(); }
        $files = [];
        foreach ( $posted as $file ) {
            if ( ! is_array( $file ) ) { Access::deny(); }
            $account = $access->account( $file['accountId'] ?? '' );
            $id = Access::id( $file['id'] ?? '' );
            if ( 'delete' === $type ) {
                $key = self::deletion_key( $access, $id, $account );
                $trusted = get_transient( $key );
                if ( ! $trusted ) { Access::deny(); }
                delete_transient( $key );
                $files[] = $trusted;
            } else {
                $files[] = $access->file( $id, $account );
            }
        }
        $this->files = $files;
        $this->type = $type;
        $this->notifications = $notifications;
    }

    public static function get_recipients( $notifications, $files = [] ) {

        if ( empty( $notifications['notificationEmail'] ) ) {
            return [];
        }

        $recipient_str = $notifications['notificationEmail'];
        $recipient_arr = array_map( 'trim', explode( ',', $recipient_str ) );

        // Replace placeholders
        $recipient_arr = self::replace_email_placeholders( $recipient_arr, $files );

        // Optionally skip current user
        if ( ! empty( $notifications['skipCurrentUserNotification'] ) ) {
            $user_id = get_current_user_id();
            if ( $user_id ) {
                $user_email    = get_user_by( 'id', $user_id )->user_email ?? '';
                $recipient_arr = array_diff( $recipient_arr, [ $user_email ] );
            }
        }

        return array_unique( $recipient_arr );
    }

    private static function replace_email_placeholders( $recipient_arr, $files = [] ) {
        $user_id = get_current_user_id();

        // Replace %admin_email%
        if ( ( $key = array_search( '%admin_email%', $recipient_arr ) ) !== false ) {
            unset( $recipient_arr[ $key ] );
            $recipient_arr[] = get_option( 'admin_email' );
        }

        // Replace %user_email%
        if ( ( $key = array_search( '%user_email%', $recipient_arr ) ) !== false ) {
            unset( $recipient_arr[ $key ] );
            if ( $user_id ) {
                $recipient_arr[] = get_user_by( 'id', $user_id )->user_email ?? '';
            }
        }

        // Replace %linked_user_email%
        if ( ( $key = array_search( '%linked_user_email%', $recipient_arr ) ) !== false ) {
            unset( $recipient_arr[ $key ] );
            $recipient_arr = array_merge( $recipient_arr, self::get_linked_user_emails( $files ) );
        }

        return $recipient_arr;
    }

    public static function get_linked_user_emails( $files ) {
        $linked_emails = [];
        $targets = [];
        foreach ( $files as $file ) {
            if ( empty( $file['id'] ) || empty( $file['accountId'] ) ) { continue; }
            $account = (string) $file['accountId'];
            $targets[$account] = ( $targets[$account] ?? [] ) + self::notification_folder_ids( $file );
        }
        if ( ! $targets ) { return []; }
        $linked_users = get_users( [ 'meta_key' => 'igd_folders', 'meta_compare' => 'EXISTS' ] );
        foreach ( $linked_users as $linked_user ) {
            $folders = maybe_unserialize( get_user_meta( $linked_user->ID, 'igd_folders', true ) );
            foreach ( is_array( $folders ) ? $folders : [] as $folder ) {
                if ( ! is_array( $folder ) || ! is_scalar( $folder['id'] ?? null )
                     || ! is_scalar( $folder['accountId'] ?? null ) ) { continue; }
                if ( isset( $targets[(string) $folder['accountId']][(string) $folder['id']] ) ) {
                    $linked_emails[] = $linked_user->user_email;
                    break;
                }
            }
        }
        return array_values( array_unique( $linked_emails ) );
    }

    /** Internal recipient lookup for trusted files; never expands the request's authorized roots. */
    private static function notification_folder_ids( $file ) {
        $account = (string) $file['accountId'];
        $ids = [ (string) $file['id'] => true ];
        $parents = $file['parents'] ?? [];
        $access = Access::$current;
        if ( $access ) {
            // Browser-facing metadata hides ancestors above module roots. Notifications
            // must still match saved assignments there, using server metadata only.
            $item = $access->metadata( $file['id'], $account );
            if ( $item ) { $parents = $item->getParents() ?: $parents; }
        }
        $visited = $ids;
        for ( $reads = 0; $parents && $reads < 100; ) {
            $id = array_pop( $parents );
            if ( ! is_string( $id ) || isset( $visited[$id] ) ) { continue; }
            $visited[$id] = true;
            ++$reads;
            if ( $access ) {
                $parent = $access->metadata( $id, $account );
                if ( ! $parent || $parent->getTrashed()
                     || 'application/vnd.google-apps.folder' !== $parent->getMimeType() ) { continue; }
                $next = $parent->getParents() ?: [];
            } else {
                $parent = App::instance( $account )->get_file_by_id( $id );
                if ( ! $parent || ! Helpers::is_dir( $parent ) ) { continue; }
                $next = $parent['parents'] ?? [];
            }
            $ids[$id] = true;
            $parents = array_merge( $parents, $next );
        }
        return $ids;
    }

    private function get_user_name() {
        $user_id = get_current_user_id();

        return $user_id ? get_user_by( 'id', $user_id )->user_login : __( 'An anonymous user', 'integrate-google-drive' );
    }

    private function get_file_name() {
        return ( count( $this->files ) == 1 ) ? $this->files[0]['name'] : __( 'file', 'integrate-google-drive' );
    }

    private function construct_subject() {
        // get username
        $user_name = $this->get_user_name();

        $ext = $this->get_file_name();

        switch ( $this->type ) {

            case 'upload':
                $upload_folder_id   = ! empty( $this->files[0]['parents'] ) ? $this->files[0]['parents'][0] : '';
                $account_id         = $this->files[0]['accountId'];
                $upload_folder_name = ! empty( $upload_folder_id ) ? App::instance( $account_id )->get_file_by_id( $upload_folder_id )['name'] : '';

                if ( count( $this->files ) > 1 ) {
                    /* translators: %1$s: number of files, %2$s: folder name */
                    $ext = sprintf( __( '%1$s files to %2$s.', 'integrate-google-drive' ), count( $this->files ), $upload_folder_name );
                } else {
                    /* translators: %1$s: file name, %2$s: folder name */
                    $ext = sprintf( __( '%1$s file to %2$s.', 'integrate-google-drive' ), $this->get_file_name(), $upload_folder_name );
                }

                /* translators: %1$s: user name, %2$s: file name */

                return sprintf( __( 'User %1$s uploaded %2$s', 'integrate-google-drive' ), $user_name, $ext );

            case 'delete':

                if ( count( $this->files ) > 1 ) {
                    /* translators: %1$s: number of files */
                    $ext = sprintf( __( '(%1$s) file(s)', 'integrate-google-drive' ), count( $this->files ) );
                }

                /* translators: %1$s: user name, %2$s: file name */

                return sprintf( __( 'User %1$s deleted %2$s', 'integrate-google-drive' ), $user_name, $ext );

            case 'search':
                $ext = sanitize_text_field( $_POST['keyword'] );

                /* translators: %1$s: user name, %2$s: file name */

                return sprintf( __( 'User %1$s searched for %2$s', 'integrate-google-drive' ), $user_name, $ext );

            case 'play':

                /* translators: %1$s: user name, %2$s: file name */
                return sprintf( __( 'User %1$s played %2$s', 'integrate-google-drive' ), $user_name, $ext );

            case 'view':

                /* translators: %1$s: user name, %2$s: file name */
                return sprintf( __( 'User %1$s viewed %2$s', 'integrate-google-drive' ), $user_name, $ext );

            default:
                if ( count( $this->files ) > 1 ) {
                    /* translators: %1$s: number of files */
                    $ext = sprintf( __( '(%1$s) file(s)', 'integrate-google-drive' ), count( $this->files ) );
                }

                /* translators: %1$s: user name, %2$s: file name */

                return sprintf( __( 'User %1$s downloaded %2$s', 'integrate-google-drive' ), $user_name, $ext );
        }
    }

    private function prepare_message() {
        ob_start();

        $subject   = get_bloginfo() . ' | ' . $this->construct_subject();
        $user_name = $this->get_user_name();
        $type      = $this->type;
        $files     = $this->files;

        include_once trailingslashit( IGD_PATH ) . 'templates/notification-email.php';

        return ob_get_clean();
    }

    private function send_email( $to, $subject, $message, $headers ) {
        if ( ! empty( $to ) ) {
            return wp_mail( $to, $subject, $message, $headers );
        }

        return false;
    }

    public static function view() { ?>
        <div id="igd-notifications" class="igd-notifications"></div>
    <?php }

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self;
        }

        return self::$instance;
    }

}
