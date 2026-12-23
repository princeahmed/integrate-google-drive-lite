<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Shared handling for the upload field in form plugins (Contact Form 7, WPForms, Gravity Forms,
 * Ninja Forms, Fluent Forms, Formidable, Elementor and MetForm).
 *
 * Each integration only reads its own submission format; renaming the uploaded files, moving them
 * into an entry folder and building the module list for the field settings happen here.
 *
 * Only files the visitor actually uploaded through the module are processed. A submitted value is
 * just text, so without this check anyone could put the ID of any file in the site's Drive into the
 * field and have the plugin rename or move it.
 */
class FormUploads {

	/** How long an upload can be attached to a form submission. */
	const UPLOAD_TTL = DAY_IN_SECONDS;

	const DEFAULT_FILE_NAME = '%file_name%%file_extension%';

	/* ---------------------------------------------------------
	 * Uploads made by this visitor
	 * --------------------------------------------------------- */

	/** One record per visitor and file, so uploads finishing at the same time never overwrite each other. */
	private static function record_key( $file_id, $owner = null ) {
		$owner = null === $owner ? UploadReceipt::owner_key() : $owner;

		return $owner ? 'igd_fu_' . hash( 'sha256', $owner . '|' . $file_id ) : '';
	}

	/**
	 * Who the submitting visitor may be. Usually one key; a logged-in visitor whose form plugin submits
	 * without WordPress's login nonce (Contact Form 7) looks logged out, so their login cookie is checked too.
	 */
	private static function owner_keys() {
		return array_values( array_filter( array_unique( [ UploadReceipt::owner_key(), UploadReceipt::cookie_owner_key() ] ) ) );
	}

	/**
	 * Remember a confirmed upload, so the form submission that follows can use it.
	 * Hooked on igd_upload_post_process.
	 */
	public static function remember( $file, $account_id = '' ) {
		$id  = is_array( $file ) ? (string) ( $file['id'] ?? '' ) : '';
		$key = '' !== $id ? self::record_key( $id ) : '';

		if ( ! $key ) {
			return;
		}

		$current = Shortcode::get_current_shortcode();

		set_transient( $key, [
			'account' => (string) ( $account_id ?: ( $file['accountId'] ?? '' ) ),
			'module'  => (int) ( $current['id'] ?? 0 ),
		], self::UPLOAD_TTL );
	}

	/**
	 * File IDs in a submitted field value. Accepts the formats the integrations store:
	 * a list of file arrays, JSON (optionally after a "type-" prefix), or text with Drive links.
	 */
	public static function ids_from_value( $value ) {

		if ( empty( $value ) ) {
			return [];
		}

		if ( is_string( $value ) ) {
			$json = preg_replace( '/^[a-z0-9_-]+-(?=[\[{])/i', '', trim( $value ) );

			$decoded = json_decode( wp_unslash( $json ), true );
			if ( ! is_array( $decoded ) ) {
				$decoded = json_decode( $json, true );
			}

			if ( is_array( $decoded ) ) {
				$value = $decoded;
			} else {
				preg_match_all( '#/file/d/([A-Za-z0-9_-]+)/view#', $value, $matches );

				return array_values( array_unique( $matches[1] ?? [] ) );
			}
		}

		if ( ! is_array( $value ) ) {
			return [];
		}

		// A single file
		if ( isset( $value['id'] ) && ! is_array( $value['id'] ) ) {
			$value = [ $value ];
		}

		$ids = [];
		foreach ( $value as $item ) {
			$id = is_array( $item ) ? ( $item['id'] ?? '' ) : $item;

			if ( is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]{10,}$/', $id ) ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The files in a submitted value that this visitor uploaded through the module, fresh from Drive.
	 * Anything else in the value is ignored.
	 */
	public static function claim( $value, $module_id ) {
		$module_id = (int) $module_id;
		$files     = [];

		$owners = self::owner_keys();

		foreach ( self::ids_from_value( $value ) as $id ) {
			$upload = false;

			foreach ( $owners as $owner ) {
				$upload = get_transient( self::record_key( $id, $owner ) );

				if ( is_array( $upload ) ) {
					break;
				}
			}

			if ( ! is_array( $upload ) ) {
				continue;
			}

			// Uploaded through another module
			if ( $module_id && ! empty( $upload['module'] ) && (int) $upload['module'] !== $module_id ) {
				continue;
			}

			$file = App::instance( $upload['account'] ?? '' )->get_file_by_id( $id );

			if ( ! empty( $file['id'] ) ) {
				$files[] = $file;
			}
		}

		return $files;
	}

	/* ---------------------------------------------------------
	 * After the form is submitted
	 * --------------------------------------------------------- */

	/**
	 * Rename the uploaded files and move them into an entry folder, as the module is set up to do.
	 *
	 * @param array $files     From claim().
	 * @param int   $module_id The module chosen in the field settings.
	 * @param array $args {
	 *     @type string     $form_title
	 *     @type int|string $form_id
	 *     @type int|string $entry_id     Empty when the form plugin keeps no entries.
	 *     @type array      $fields       Submitted values, keyed the way the form's name tags refer to them.
	 *     @type string     $tag_prefix   'field_' (%field_name%) or 'field_id_' (%field_id_3%).
	 *     @type string     $folder_name  Entry folder name when the module sets none.
	 *     @type int|null   $user_id      Defaults to the logged-in user (also when the form skipped the login nonce).
	 *     @type bool       $refresh      Re-read the files from Drive afterwards (for integrations that store them).
	 * }
	 *
	 * @return array The files; with $refresh, as they are in Drive afterwards.
	 */
	public static function process( $files, $module_id, $args = [] ) {

		if ( empty( $files ) ) {
			return [];
		}

		$args = wp_parse_args( $args, [
			'form_title'  => '',
			'form_id'     => '',
			'entry_id'    => '',
			'fields'      => [],
			'tag_prefix'  => 'field_',
			'folder_name' => 'Entry (%entry_id%) - %form_title%',
			'user_id'     => null,
			'refresh'     => false,
		] );

		$module = Shortcode::get_shortcode_data( $module_id, true );
		if ( empty( $module ) ) {
			return $files;
		}

		$tag_data = [
			'form' => [
				'form_title' => $args['form_title'],
				'form_id'    => $args['form_id'],
				'entry_id'   => $args['entry_id'],
			],
		];

		// Rename files when their names use form or field values (other tags were filled in on upload)
		$file_template = ! empty( $module['uploadFileName'] ) ? $module['uploadFileName'] : self::DEFAULT_FILE_NAME;

		if ( NameTemplates::contains_tags( 'field', $file_template ) || NameTemplates::contains_tags( 'form', $file_template ) ) {
			$extra_tags = self::field_tags( $file_template, $args['fields'], $args['tag_prefix'] );

			$renames = [];
			foreach ( $files as $file ) {
				$tag_data['name'] = $file['name'];

				$renames[] = [
					'id'   => $file['id'],
					'name' => NameTemplates::replace_template_tags( $tag_data, $extra_tags ),
				];
			}

			Uploader::rename_form_files( $renames, $files );
		}

		// Entry folder
		if ( empty( $module['createEntryFolders'] ) && empty( $module['createPrivateFolder'] ) ) {
			return $args['refresh'] ? self::refresh( $files ) : $files;
		}

		$folder_template = ! empty( $module['entryFolderNameTemplate'] ) ? $module['entryFolderNameTemplate'] : $args['folder_name'];

		if ( NameTemplates::contains_tags( 'user', $folder_template ) ) {
			$user_id = null !== $args['user_id'] ? (int) $args['user_id'] : ( get_current_user_id() ?: UploadReceipt::cookie_user_id() );

			if ( $user_id ) {
				$tag_data['user'] = get_userdata( $user_id );
			}
		}

		if ( NameTemplates::contains_tags( 'post', $folder_template ) ) {
			$post_id = url_to_postid( (string) wp_get_referer() );

			if ( $post_id ) {
				$tag_data['post'] = get_post( $post_id );

				if ( $tag_data['post'] && 'product' === $tag_data['post']->post_type && function_exists( 'wc_get_product' ) ) {
					$tag_data['wc_product'] = wc_get_product( $post_id );
				}
			}
		}

		$tag_data['name'] = $folder_template;
		$folder_name      = NameTemplates::replace_template_tags( $tag_data, self::field_tags( $folder_template, $args['fields'], $args['tag_prefix'] ) );

		Uploader::instance()->create_entry_folder_and_move( $files, $folder_name, $module );

		return $args['refresh'] ? self::refresh( $files ) : $files;
	}

	/** The files' current names and folders in Drive. */
	private static function refresh( $files ) {
		foreach ( $files as &$file ) {
			$updated = App::instance( $file['accountId'] ?? '' )->get_file_by_id( $file['id'], true );

			if ( $updated ) {
				$file = array_merge( $file, $updated );
			}
		}
		unset( $file );

		return $files;
	}

	/**
	 * Values for the %field_…% tags a name template uses.
	 *
	 * @param string $template
	 * @param array  $fields   key => submitted value
	 * @param string $prefix   'field_' or 'field_id_'
	 */
	public static function field_tags( $template, $fields, $prefix = 'field_' ) {
		preg_match_all( '/%' . preg_quote( $prefix, '/' ) . '([^%]+)%/', (string) $template, $matches );

		// Any field tag this form can't fill (a field it doesn't have, or the other tag style)
		// becomes empty, instead of staying in the name as literal text
		preg_match_all( '/%field_[^%]+%/', (string) $template, $all );
		$tags = array_fill_keys( array_unique( $all[0] ?? [] ), '' );

		foreach ( array_unique( $matches[1] ?? [] ) as $key ) {
			if ( ! array_key_exists( $key, (array) $fields ) ) {
				continue;
			}

			$value = $fields[ $key ];

			// Checkboxes and other multi-value fields
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( function ( $item ) {
					return is_scalar( $item ) ? (string) $item : '';
				}, $value ) ) );
			}

			$tags[ '%' . $prefix . $key . '%' ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		}

		return $tags;
	}

	/* ---------------------------------------------------------
	 * Field settings and validation
	 * --------------------------------------------------------- */

	/** Modules that can be used in a form field: id => title. */
	public static function module_options() {
		$options = [];

		foreach ( ModuleStore::get_shortcodes( false ) as $module ) {
			if ( in_array( $module['type'] ?? '', [ 'browser', 'uploader' ], true ) ) {
				$options[ $module['id'] ] = $module['title'];
			}
		}

		return $options;
	}

	/** The same list as <option> tags, with "Select Module" first. */
	public static function module_options_html( $selected = '' ) {
		$html = '<option value="">' . esc_html__( 'Select Module', 'integrate-google-drive' ) . '</option>';

		foreach ( self::module_options() as $id => $title ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $id ), selected( (string) $selected, (string) $id, false ), esc_html( $title ) );
		}

		return $html;
	}

	/** The error to show when fewer files were uploaded than the module requires, or null. */
	public static function min_files_error( $module_id, $count ) {
		$module = Shortcode::get_shortcode_data( $module_id );
		$min    = isset( $module['minFiles'] ) ? (int) $module['minFiles'] : 0;

		if ( $min <= 0 || (int) $count >= $min ) {
			return null;
		}

		/* translators: %d: minimum number of files */
		return sprintf( _n( 'Please upload at least %d file.', 'Please upload at least %d files.', $min, 'integrate-google-drive' ), $min );
	}
}
