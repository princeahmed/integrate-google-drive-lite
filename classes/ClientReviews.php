<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Client Reviews (formerly “Proofing Submissions”): the admin inbox API, statuses,
 * private notes, history, change tracking, emails and settings.
 *
 * Rows live in {prefix}integrate_google_drive_selections.
 * status: 0 = New, 1 = In progress, 2 = Done.
 */
class ClientReviews {

	const DB_VERSION = 1;

	const STATUS = [ 'new' => 0, 'review' => 1, 'done' => 2 ];

	protected static $instance = null;

	private $table;

	private function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'integrate_google_drive_selections';

		add_action( 'admin_init', [ $this, 'maybe_upgrade' ] );
		add_filter( 'igd_localize_data', [ $this, 'localize' ], 20, 2 );

		$actions = [
			'igd_rv_list'          => 'ajax_list',
			'igd_rv_get'           => 'ajax_get',
			'igd_rv_status'        => 'ajax_status',
			'igd_rv_note'          => 'ajax_note',
			'igd_rv_delete'        => 'ajax_delete',
			'igd_rv_copy'          => 'ajax_copy',
			'igd_rv_save_settings' => 'ajax_save_settings',
		];

		foreach ( $actions as $action => $method ) {
			add_action( "wp_ajax_{$action}", [ $this, $method ] );
		}
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function defaults() {
		return [
			'reviewEnableTags'       => true,
			'reviewTags'             => self::default_tags(),
			'photoProofBtnText'      => __( 'Send my picks', 'integrate-google-drive' ),
			'photoProofMaxSelection' => '',
			'proofRequireEmail'      => true,
			'proofAllowChanges'      => true,
			'proofShowSummary'       => true,
			'proofRequireLabel'      => false,
			'proofNotifyAdmin'       => true,
			'proofNotifyRecipients'  => '%admin_email%',
			'proofSendClientCopy'    => true,
		];
	}

	public static function default_tags() {
		return [
			[ 'label' => __( 'Approved', 'integrate-google-drive' ), 'value' => 'approved', 'color' => '#079455' ],
			[ 'label' => __( 'Changes', 'integrate-google-drive' ), 'value' => 'changes', 'color' => '#DC6803' ],
			[ 'label' => __( 'Rejected', 'integrate-google-drive' ), 'value' => 'rejected', 'color' => '#D92D20' ],
		];
	}

	public static function setting( $key ) {
		$settings = Settings::all();
		$defaults = self::defaults();

		if ( array_key_exists( $key, $settings ) && '' !== $settings[ $key ] && null !== $settings[ $key ] ) {
			return $settings[ $key ];
		}

		return $defaults[ $key ] ?? null;
	}

	public static function settings() {
		$out = [];
		foreach ( array_keys( self::defaults() ) as $key ) {
			$out[ $key ] = self::setting( $key );
		}

		// An empty max is a real value ("no limit")
		$settings = Settings::all();
		$out['photoProofMaxSelection'] = $settings['photoProofMaxSelection'] ?? '';

		return $out;
	}

	/* ------------------------------------------------------------------
	 * Table upgrade: private note + history
	 * ------------------------------------------------------------------ */

	public function maybe_upgrade() {
		if ( (int) get_option( 'igd_reviews_db' ) >= self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table ) ) !== $this->table ) {
			return;
		}

		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$this->table}" );

		if ( ! in_array( 'note', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE {$this->table} ADD COLUMN note TEXT NULL" );
		}

		if ( ! in_array( 'history', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE {$this->table} ADD COLUMN history MEDIUMTEXT NULL" );
		}

		update_option( 'igd_reviews_db', self::DB_VERSION, false );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	protected function guard() {
		Ajax::instance()->check_nonce();

		if ( ! Proofing::can_manage() ) {
			wp_send_json_error( __( 'You do not have permission to manage client reviews.', 'integrate-google-drive' ) );
		}
	}

	protected static function id( $value ) {
		$id = intval( $value );
		if ( $id < 1 ) {
			wp_send_json_error( __( 'Review not found.', 'integrate-google-drive' ) );
		}

		return $id;
	}

	protected function row( $id ) {
		$rows = Proofing::instance()->get_selections( [ 'id' => $id ] );

		return $rows ? $rows[0] : null;
	}

	protected static function status_key( $value ) {
		$flip = array_flip( self::STATUS );

		return $flip[ (int) $value ] ?? 'new';
	}

	public static function history( $row ) {
		$history = maybe_unserialize( $row['history'] ?? '' );

		return is_array( $history ) ? $history : [];
	}

	protected static function ago( $time ) {
		if ( ! $time ) {
			return '';
		}

		$diff = time() - $time;

		if ( $diff < 60 ) {
			return __( 'Just now', 'integrate-google-drive' );
		}

		if ( $diff < DAY_IN_SECONDS ) {
			return sprintf( __( '%s ago', 'integrate-google-drive' ), human_time_diff( $time, time() ) );
		}

		if ( $diff < 2 * DAY_IN_SECONDS ) {
			return __( 'Yesterday', 'integrate-google-drive' );
		}

		return date_i18n( 'M j', $time );
	}

	protected static function ts( $mysql ) {
		return $mysql ? (int) get_date_from_gmt( get_gmt_from_date( $mysql ), 'U' ) : 0;
	}

	/**
	 * Count picked files per label value.
	 */
	public static function label_counts( $files ) {
		$counts = [];

		foreach ( (array) $files as $file ) {
			$tag   = is_array( $file['reviewTag'] ?? null ) ? $file['reviewTag'] : [];
			$value = $tag['value'] ?? '';
			$key   = '' === $value ? '_none' : $value;

			if ( ! isset( $counts[ $key ] ) ) {
				$counts[ $key ] = [
					'value' => $value,
					'label' => '' === $value ? __( 'No label', 'integrate-google-drive' ) : ( $tag['label'] ?? $value ),
					'color' => '' === $value ? '#98A2B3' : ( $tag['color'] ?? '#98A2B3' ),
					'n'     => 0,
				];
			}

			$counts[ $key ]['n'] ++;
		}

		// Follow the order of the labels in settings, unlabelled last
		$order = array_column( (array) self::setting( 'reviewTags' ), 'value' );
		uasort( $counts, static function ( $a, $b ) use ( $order ) {
			$ia = '' === $a['value'] ? 999 : ( array_search( $a['value'], $order, true ) === false ? 500 : array_search( $a['value'], $order, true ) );
			$ib = '' === $b['value'] ? 999 : ( array_search( $b['value'], $order, true ) === false ? 500 : array_search( $b['value'], $order, true ) );

			return $ia <=> $ib;
		} );

		return array_values( $counts );
	}

	protected function summary( $row ) {
		$user    = $row['user'] ?? [];
		$guest   = empty( $user['id'] );
		$name    = ! $guest && ! empty( $user['name'] ) ? $user['name'] : ( $user['email'] ?? $row['email'] );
		$history = self::history( $row );
		$created = self::ts( $row['created_at'] );
		$updated = self::ts( $row['updated_at'] );
		$changes = array_values( array_filter( $history, static fn( $h ) => 'changed' === ( $h['t'] ?? '' ) ) );
		$last    = $changes ? end( $changes ) : null;

		return [
			'id'        => (int) $row['id'],
			'name'      => $name,
			'email'     => $user['email'] ?? $row['email'],
			'guest'     => $guest,
			'userId'    => (int) ( $user['id'] ?? 0 ),
			'module'    => [
				'id'    => (int) ( $row['module']['id'] ?? 0 ),
				'title' => $row['module']['title'] ?: __( '(deleted module)', 'integrate-google-drive' ),
				'type'  => $row['module']['type'] ?? '',
			],
			'page'      => $row['page'] ?? '',
			'status'    => self::status_key( $row['status'] ?? 0 ),
			'counts'    => self::label_counts( $row['files'] ?? [] ),
			'total'     => count( (array) ( $row['files'] ?? [] ) ),
			'message'   => (string) ( $row['message'] ?? '' ),
			'changed'   => $last ? [ 'added' => (int) ( $last['added'] ?? 0 ), 'removed' => (int) ( $last['removed'] ?? 0 ) ] : null,
			'created'   => $created,
			'updated'   => $updated,
			'time'      => self::ago( max( $created, $updated ) ),
			'date'      => date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), max( $created, $updated ) ),
		];
	}

	/* ------------------------------------------------------------------
	 * Ajax
	 * ------------------------------------------------------------------ */

	public function ajax_list() {
		$this->guard();

		$status = sanitize_key( $_POST['status'] ?? 'all' );
		$search = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) ) ) );
		$module = intval( $_POST['module'] ?? 0 );
		$period = sanitize_key( $_POST['period'] ?? 'any' );
		$sort   = sanitize_key( $_POST['sort'] ?? 'newest' );

		$since = [ 'today' => DAY_IN_SECONDS, 'week' => WEEK_IN_SECONDS, 'month' => MONTH_IN_SECONDS ][ $period ] ?? 0;

		// Module and period are filtered in the database; search and status need each review's details
		$args = [ 'limit' => (int) apply_filters( 'igd_client_reviews_list_limit', 1000 ) ];
		if ( $module ) {
			$args['shortcode_id'] = $module;
		}
		if ( $since ) {
			// A day of slack for database/site time zone differences; the exact cut is made below
			$args['since'] = gmdate( 'Y-m-d H:i:s', time() - $since - DAY_IN_SECONDS );
		}

		$rows  = Proofing::instance()->get_selections( $args );
		$items = array_map( [ $this, 'summary' ], $rows );

		$counts  = [ 'all' => 0, 'new' => 0, 'review' => 0, 'done' => 0 ];
		$modules = $this->module_titles();

		$filtered = [];
		foreach ( $items as $item ) {
			if ( $module && $item['module']['id'] !== $module ) {
				continue;
			}
			if ( $since && max( $item['created'], $item['updated'] ) < time() - $since ) {
				continue;
			}
			if ( $search && false === strpos( strtolower( $item['name'] . ' ' . $item['email'] . ' ' . $item['module']['title'] . ' ' . $item['message'] ), $search ) ) {
				continue;
			}

			$counts['all'] ++;
			$counts[ $item['status'] ] ++;

			if ( 'all' === $status || $item['status'] === $status ) {
				$filtered[] = $item;
			}
		}

		usort( $filtered, static function ( $a, $b ) use ( $sort ) {
			$ta = max( $a['created'], $a['updated'] );
			$tb = max( $b['created'], $b['updated'] );

			if ( 'oldest' === $sort ) {
				return $ta <=> $tb;
			}
			if ( 'most' === $sort ) {
				return $b['total'] <=> $a['total'];
			}

			return $tb <=> $ta;
		} );

		$module_list = [];
		foreach ( $modules as $id => $title ) {
			$module_list[] = [ 'id' => $id, 'title' => $title ];
		}

		wp_send_json_success( [
			'items'   => $filtered,
			'counts'  => $counts,
			'modules' => $module_list,
		] );
	}

	/**
	 * Every module that has reviews (for the module filter), without loading the reviews.
	 */
	private function module_titles() {
		global $wpdb;

		$ids     = $wpdb->get_col( "SELECT DISTINCT shortcode_id FROM {$this->table} WHERE shortcode_id IS NOT NULL AND shortcode_id > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$modules = [];

		foreach ( $ids as $id ) {
			$data = ModuleStore::get_shortcode( (int) $id );
			if ( $data ) {
				$modules[ (int) $id ] = $data['title'] ?? sprintf( __( 'Module #%d', 'integrate-google-drive' ), $id );
			}
		}

		return $modules;
	}

	public function ajax_get() {
		$this->guard();

		$row = $this->row( self::id( $_POST['id'] ?? 0 ) );
		if ( ! $row ) {
			wp_send_json_error( __( 'Review not found.', 'integrate-google-drive' ) );
		}

		// Opening a new review means you are on it
		if ( 0 === (int) $row['status'] && ! empty( $_POST['open'] ) ) {
			$this->set_status( $row, 'review', true );
			$row = $this->row( (int) $row['id'] );
		}

		$data            = $this->summary( $row );
		$data['note']    = (string) ( $row['note'] ?? '' );
		$data['files']   = array_values( array_map( static function ( $file ) {
			return [
				'id'            => $file['id'] ?? '',
				'accountId'     => $file['accountId'] ?? '',
				'name'          => $file['name'] ?? '',
				'type'          => $file['type'] ?? '',
				'size'          => $file['size'] ?? '',
				'thumbnailLink' => $file['thumbnailLink'] ?? '',
				'iconLink'      => $file['iconLink'] ?? '',
				'webViewLink'   => $file['webViewLink'] ?? '',
				'description'   => $file['description'] ?? '',
				'reviewTag'     => is_array( $file['reviewTag'] ?? null ) ? $file['reviewTag'] : null,
			];
		}, (array) $row['files'] ) );
		$data['history'] = array_map( static function ( $h ) {
			$h['when'] = self::ago( (int) ( $h['at'] ?? 0 ) );

			return $h;
		}, array_reverse( self::history( $row ) ) );
		$data['editModule'] = $data['module']['id'] ? admin_url( 'admin.php?page=integrate-google-drive-modules&id=' . $data['module']['id'] ) : '';
		$data['editUser']   = $data['userId'] ? admin_url( 'user-edit.php?user_id=' . $data['userId'] ) : '';

		wp_send_json_success( $data );
	}

	protected function set_status( $row, $status, $auto = false ) {
		global $wpdb;

		$history   = self::history( $row );
		$history[] = [ 't' => 'status', 'to' => $status, 'at' => time(), 'auto' => $auto, 'by' => get_current_user_id() ];

		$wpdb->update( $this->table, [
			'status'     => self::STATUS[ $status ],
			'history'    => maybe_serialize( $history ),
			'updated_at' => $row['updated_at'], // keep the client's time
		], [ 'id' => (int) $row['id'] ], [ '%d', '%s', '%s' ], [ '%d' ] );
	}

	public function ajax_status() {
		$this->guard();

		$ids    = array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? [ $_POST['id'] ?? 0 ] ) ) );
		$status = sanitize_key( $_POST['status'] ?? '' );

		if ( ! $ids || ! isset( self::STATUS[ $status ] ) ) {
			wp_send_json_error( __( 'Nothing to change.', 'integrate-google-drive' ) );
		}

		foreach ( $ids as $id ) {
			$row = $this->row( $id );
			if ( $row && self::status_key( $row['status'] ) !== $status ) {
				$this->set_status( $row, $status );
			}
		}

		wp_send_json_success();
	}

	public function ajax_note() {
		$this->guard();

		global $wpdb;
		$id   = self::id( $_POST['id'] ?? 0 );
		$note = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );
		$row  = $this->row( $id );

		if ( ! $row ) {
			wp_send_json_error( __( 'Review not found.', 'integrate-google-drive' ) );
		}

		$wpdb->update( $this->table, [ 'note' => $note, 'updated_at' => $row['updated_at'] ], [ 'id' => $id ], [ '%s', '%s' ], [ '%d' ] );

		wp_send_json_success();
	}

	public function ajax_delete() {
		$this->guard();

		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? [] ) ) );

		if ( ! $ids ) {
			wp_send_json_error( __( 'Nothing to delete.', 'integrate-google-drive' ) );
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table} WHERE id IN ({$placeholders})", ...$ids ) );

		wp_send_json_success();
	}

	/**
	 * Copy the picked files (optionally one label only) into a new Drive folder.
	 */
	public function ajax_copy() {
		$this->guard();

		$row   = $this->row( self::id( $_POST['id'] ?? 0 ) );
		$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );

		if ( ! $row ) {
			wp_send_json_error( __( 'Review not found.', 'integrate-google-drive' ) );
		}

		$files = array_values( array_filter( (array) $row['files'], static function ( $file ) use ( $label ) {
			if ( '' === $label || 'all' === $label ) {
				return true;
			}
			$value = $file['reviewTag']['value'] ?? '';

			return '_none' === $label ? '' === $value : $value === $label;
		} ) );

		if ( ! $files ) {
			wp_send_json_error( __( 'There are no files to copy.', 'integrate-google-drive' ) );
		}

		$account_id = $files[0]['accountId'] ?? '';
		$summary    = $this->summary( $row );

		try {
			$app    = App::instance( $account_id );
			$first  = $app->get_file_by_id( $files[0]['id'], true );
			$parent = ! empty( $first['parents'][0] ) && ! in_array( $first['parents'][0], [ 'shared-drives' ], true ) ? $first['parents'][0] : Account::instance()->get_root_id( $account_id );

			$name = sprintf(
				/* translators: 1: client, 2: module, 3: date */
				__( '%1$s – %2$s picks (%3$s)', 'integrate-google-drive' ),
				$summary['name'], $summary['module']['title'], date_i18n( 'Y-m-d' )
			);

			$folder = $app->new_folder( $name, $parent );

			if ( empty( $folder['id'] ) ) {
				throw new \Exception( __( 'The folder could not be created.', 'integrate-google-drive' ) );
			}

			$copied = 0;
			foreach ( $files as $file ) {
				if ( ( $file['accountId'] ?? '' ) !== $account_id ) {
					continue;
				}

				$copy = new \IGDGoogle_Service_Drive_DriveFile();
				$copy->setName( $file['name'] );
				$copy->setParents( [ $folder['id'] ] );

				try {
					$app->getService()->files->copy( $file['id'], $copy, [ 'supportsAllDrives' => true ] );
					$copied ++;
				} catch ( \Exception $e ) {
					error_log( 'IGD review copy: ' . $e->getMessage() );
				}
			}
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}

		$history   = self::history( $row );
		$history[] = [ 't' => 'copied', 'n' => $copied, 'folder' => $folder['name'] ?? $name, 'at' => time(), 'by' => get_current_user_id() ];

		global $wpdb;
		$wpdb->update( $this->table, [ 'history' => maybe_serialize( $history ), 'updated_at' => $row['updated_at'] ], [ 'id' => (int) $row['id'] ], [ '%s', '%s' ], [ '%d' ] );

		wp_send_json_success( [
			'copied' => $copied,
			'name'   => $folder['name'] ?? $name,
			'url'    => 'https://drive.google.com/drive/folders/' . $folder['id'],
		] );
	}

	public function ajax_save_settings() {
		Ajax::instance()->check_nonce();

		if ( ! Helpers::user_can_access( 'settings' ) && ! Proofing::can_manage() ) {
			wp_send_json_error( __( 'You do not have permission to change these settings.', 'integrate-google-drive' ) );
		}

		$posted   = json_decode( wp_unslash( $_POST['settings'] ?? '' ), true );
		$settings = Settings::all();
		$before   = $settings;

		if ( ! is_array( $posted ) ) {
			wp_send_json_error( __( 'Nothing to save.', 'integrate-google-drive' ) );
		}

		$bool = [ 'reviewEnableTags', 'proofRequireEmail', 'proofAllowChanges', 'proofShowSummary', 'proofRequireLabel', 'proofNotifyAdmin', 'proofSendClientCopy' ];

		foreach ( $posted as $key => $value ) {
			if ( ! array_key_exists( $key, self::defaults() ) ) {
				continue;
			}

			if ( in_array( $key, $bool, true ) ) {
				$settings[ $key ] = (bool) $value;
			} elseif ( 'reviewTags' === $key ) {
				$tags = [];
				$seen = [];
				foreach ( (array) $value as $tag ) {
					$label = sanitize_text_field( $tag['label'] ?? '' );
					if ( '' === $label ) {
						continue;
					}
					$slug = sanitize_key( $tag['value'] ?? '' ) ?: sanitize_key( str_replace( ' ', '_', strtolower( $label ) ) );
					$slug = $slug ?: 'label';
					while ( isset( $seen[ $slug ] ) ) {
						$slug .= '_2';
					}
					$seen[ $slug ] = true;
					$color         = sanitize_hex_color( $tag['color'] ?? '' ) ?: '#667085';
					$tags[]        = [ 'label' => $label, 'value' => $slug, 'color' => $color ];
				}
				$settings[ $key ] = $tags;
			} elseif ( 'photoProofMaxSelection' === $key ) {
				$settings[ $key ] = '' === $value || null === $value ? '' : max( 0, (int) $value );
			} elseif ( 'photoProofBtnText' === $key ) {
				$settings[ $key ] = sanitize_text_field( $value );
			} elseif ( 'proofNotifyRecipients' === $key ) {
				$settings[ $key ] = sanitize_text_field( $value );
			}
		}

		Settings::update_from( $before, $settings );

		wp_send_json_success( self::settings() );
	}

	/* ------------------------------------------------------------------
	 * Called by Proofing when a client sends or changes picks
	 * ------------------------------------------------------------------ */

	/**
	 * @param int        $id       Selection id.
	 * @param array|null $previous The selection before the change (null for a new one).
	 */
	public static function after_save( $id, $previous = null ) {
		global $wpdb;
		$table = $wpdb->prefix . 'integrate_google_drive_selections';
		$rows  = Proofing::instance()->get_selections( [ 'id' => (int) $id ] );

		if ( ! $rows ) {
			return;
		}

		$row     = $rows[0];
		$history = self::history( $row );

		if ( $previous ) {
			$before    = array_column( (array) $previous['files'], 'id' );
			$after     = array_column( (array) $row['files'], 'id' );
			$relabel   = 0;
			$old_tags  = [];
			foreach ( (array) $previous['files'] as $f ) {
				$old_tags[ $f['id'] ] = $f['reviewTag']['value'] ?? '';
			}
			foreach ( (array) $row['files'] as $f ) {
				if ( isset( $old_tags[ $f['id'] ] ) && $old_tags[ $f['id'] ] !== ( $f['reviewTag']['value'] ?? '' ) ) {
					$relabel ++;
				}
			}
			$history[] = [
				't'       => 'changed',
				'added'   => count( array_diff( $after, $before ) ),
				'removed' => count( array_diff( $before, $after ) ),
				'relabel' => $relabel,
				'at'      => time(),
			];

			// A change needs another look
			$wpdb->update( $table, [ 'status' => 0 ], [ 'id' => (int) $id ], [ '%d' ], [ '%d' ] );
		} elseif ( ! $history ) {
			$history[] = [ 't' => 'sent', 'at' => time() ];
		}

		$wpdb->update( $table, [ 'history' => maybe_serialize( $history ) ], [ 'id' => (int) $id ], [ '%s' ], [ '%d' ] );
	}

	/**
	 * Receipt for the client: their picks by label and a link back.
	 */
	public static function send_client_copy( $user, $module_title, $files, $message, $page, $is_update ) {
		if ( ! self::setting( 'proofSendClientCopy' ) || empty( $user['email'] ) || ! is_email( $user['email'] ) ) {
			return;
		}

		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$counts = self::label_counts( $files );
		$total  = count( $files );

		$subject = $is_update
			? sprintf( __( 'Your updated picks for “%s”', 'integrate-google-drive' ), $module_title )
			: sprintf( __( 'Your picks for “%s”', 'integrate-google-drive' ), $module_title );

		$chips = '';
		foreach ( $counts as $c ) {
			$chips .= sprintf(
				'<span style="display:inline-block;margin:0 6px 6px 0;padding:3px 10px;border-radius:999px;background:%1$s1A;color:%1$s;font-weight:600;font-size:13px">%2$d %3$s</span>',
				esc_attr( $c['color'] ), (int) $c['n'], esc_html( $c['label'] )
			);
		}

		$list = '';
		foreach ( $counts as $c ) {
			$names = [];
			foreach ( $files as $f ) {
				if ( ( $f['reviewTag']['value'] ?? '' ) === $c['value'] ) {
					$names[] = esc_html( $f['name'] );
				}
			}
			$list .= '<p style="margin:12px 0 4px;font-weight:600;color:' . esc_attr( $c['color'] ) . '">' . esc_html( $c['label'] ) . '</p>';
			$list .= '<p style="margin:0;color:#475467;font-size:13px;line-height:1.6">' . implode( ', ', $names ) . '</p>';
		}

		$name = ! empty( $user['name'] ) ? $user['name'] : '';
		$body = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;max-width:560px;margin:0 auto;color:#101828">';
		$body .= '<h2 style="font-size:20px;margin:0 0 8px">' . esc_html( $name ? sprintf( __( 'Thanks, %s!', 'integrate-google-drive' ), $name ) : __( 'Thanks!', 'integrate-google-drive' ) ) . '</h2>';
		$body .= '<p style="margin:0 0 14px;color:#475467">' . esc_html( sprintf( _n( 'We received %1$d picked file for “%2$s”.', 'We received %1$d picked files for “%2$s”.', $total, 'integrate-google-drive' ), $total, $module_title ) ) . '</p>';
		$body .= '<div>' . $chips . '</div>';
		if ( $message ) {
			$body .= '<blockquote style="margin:14px 0;padding:10px 14px;border-left:3px solid #EAECF0;color:#344054">' . nl2br( esc_html( $message ) ) . '</blockquote>';
		}
		$body .= $list;
		if ( $page && self::setting( 'proofAllowChanges' ) ) {
			$body .= '<p style="margin:20px 0"><a href="' . esc_url( $page ) . '" style="display:inline-block;padding:10px 16px;border-radius:10px;background:#DD2590;color:#fff;text-decoration:none;font-weight:600">' . esc_html__( 'Change my picks', 'integrate-google-drive' ) . '</a></p>';
		}
		$body .= '<p style="color:#98A2B3;font-size:12px">— ' . esc_html( $site ) . '</p></div>';

		wp_mail( $user['email'], $subject, $body, [
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . sprintf( '%s <%s>', $site, get_bloginfo( 'admin_email' ) ),
		] );
	}

	/**
	 * Admin recipients when the module itself has no proofing email set up.
	 */
	public static function admin_recipients() {
		if ( ! self::setting( 'proofNotifyAdmin' ) ) {
			return [];
		}

		$raw = str_replace( '%admin_email%', get_bloginfo( 'admin_email' ), (string) self::setting( 'proofNotifyRecipients' ) );

		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'is_email' ) );
	}

	/* ------------------------------------------------------------------
	 * Page data
	 * ------------------------------------------------------------------ */

	public function localize( $data, $hook = '' ) {
		$pages = class_exists( '\\IGD\\Admin' ) ? Admin::instance()->get_pages() : [];

		if ( empty( $pages['proofing_submissions_page'] ) || $pages['proofing_submissions_page'] !== $hook ) {
			return $data;
		}

		unset( $data['selections'] ); // the inbox loads these itself

		$data['clientReviews'] = [
			'settings'    => self::settings(),
			'reviewTypes' => [ 'review', 'gallery' ],
			'newModule'   => admin_url( 'admin.php?page=integrate-google-drive-modules' ),
		];

		return $data;
	}

	/**
	 * @return ClientReviews|null
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
