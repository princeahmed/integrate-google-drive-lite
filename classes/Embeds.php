<?php

namespace IGD;

defined( 'ABSPATH' ) || exit;

/**
 * Showing Drive files inside a page: embed URLs, export formats and the embed / media markup.
 */
class Embeds {

	/**
	 * Check if file type is editable.
	 *
	 * @param string $type File MIME type.
	 *
	 * @return bool True if file type can be edited.
	 */
	public static function is_editable( $type ) {
		$editable_types = [
			'application/msword',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'application/vnd.google-apps.document',
			'application/vnd.ms-excel',
			'application/vnd.ms-excel.sheet.macroenabled.12',
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'application/vnd.google-apps.spreadsheet',
			'application/vnd.ms-powerpoint',
			'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
			'application/vnd.google-apps.presentation',
			'application/vnd.google-apps.drawing',
		];

		return in_array( $type, $editable_types, true );
	}

	/**
	 * Get export formats for a file type.
	 *
	 * @param string $type File MIME type.
	 *
	 * @return array Export formats with mimetype and extension.
	 */
	public static function get_export_as( $type ) {
		// Sanitize input
		$type = sanitize_text_field( $type );

		if ( 'application/vnd.google-apps.document' === $type ) {
			return [
				'MS Word document'     => [
					'mimetype'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
					'extension' => 'docx',
				],
				'HTML'                 => [
					'mimetype'  => 'text/html',
					'extension' => 'html',
				],
				'Text'                 => [
					'mimetype'  => 'text/plain',
					'extension' => 'txt',
				],
				'Open Office document' => [
					'mimetype'  => 'application/vnd.oasis.opendocument.text',
					'extension' => 'odt',
				],
				'PDF'                  => [
					'mimetype'  => 'application/pdf',
					'extension' => 'pdf',
				],
				'ZIP'                  => [
					'mimetype'  => 'application/zip',
					'extension' => 'zip',
				],
			];
		} elseif ( 'application/vnd.google-apps.spreadsheet' === $type ) {
			return [
				'MS Excel document'      => [
					'mimetype'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
					'extension' => 'xlsx',
				],
				'Open Office sheet'      => [
					'mimetype'  => 'application/x-vnd.oasis.opendocument.spreadsheet',
					'extension' => 'ods',
				],
				'PDF'                    => [
					'mimetype'  => 'application/pdf',
					'extension' => 'pdf',
				],
				'CSV (first sheet only)' => [
					'mimetype'  => 'text/csv',
					'extension' => 'csv',
				],
				'ZIP'                    => [
					'mimetype'  => 'application/zip',
					'extension' => 'zip',
				],
			];
		} elseif ( 'application/vnd.google-apps.drawing' === $type ) {
			return [
				'JPEG' => [ 'mimetype' => 'image/jpeg', 'extension' => 'jpeg' ],
				'PNG'  => [ 'mimetype' => 'image/png', 'extension' => 'png' ],
				'SVG'  => [ 'mimetype' => 'image/svg+xml', 'extension' => 'svg' ],
				'PDF'  => [ 'mimetype' => 'application/pdf', 'extension' => 'pdf' ],
			];
		} elseif ( 'application/vnd.google-apps.presentation' === $type ) {
			return [
				'MS PowerPoint document' => [
					'mimetype'  => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
					'extension' => 'pptx',
				],
				'PDF'                    => [
					'mimetype'  => 'application/pdf',
					'extension' => 'pdf',
				],
				'Text'                   => [
					'mimetype'  => 'text/plain',
					'extension' => 'txt',
				],
			];
		} elseif ( 'application/vnd.google-apps.script' === $type ) {
			return [
				'JSON' => [
					'mimetype'  => 'application/vnd.google-apps.script+json',
					'extension' => 'json',
				],
			];
		} elseif ( 'application/vnd.google-apps.form' === $type ) {
			return [
				'ZIP' => [ 'mimetype' => 'application/zip', 'extension' => 'zip' ],
			];
		}

		return [];
	}

	/**
	 * Generate embed content HTML for files.
	 *
	 * Creates embeds for images, videos, audio, and documents
	 * with proper security escaping and sandbox attributes.
	 *
	 * @param array $data Shortcode/embed configuration data.
	 *
	 * @return string HTML content for embedding files.
	 */
	public static function get_embed_content( $data ) {
		// Validate and extract data
		$items          = $data['folders'] ?? [];
		$embed_type     = $data['embedType'] ?? 'readOnly';
		$embed_width    = $data['embedWidth'] ?? '100%';
		$embed_height   = $data['embedHeight'] ?? 'auto';
		$show_file_name = filter_var( $data['showFileName'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$direct_image   = filter_var( $data['directImage'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$allow_popout   = ! isset( $data['allowPreviewPopout'] ) || filter_var( $data['allowPreviewPopout'], FILTER_VALIDATE_BOOLEAN );
		$allow_download = ! isset( $data['download'] ) || filter_var( $data['download'], FILTER_VALIDATE_BOOLEAN );

		// Validate dimensions
		$embed_width  = sanitize_text_field( $embed_width );
		$embed_height = sanitize_text_field( $embed_height );

		$files = [];

		// Extract files from items
		foreach ( $items as $item ) {

			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}

			if ( ! Helpers::is_dir( $item ) ) {
				$files[] = $item;
			}

		}

		$files = Helpers::filter_files( $files, $data['filters'] );

		ob_start();

		$shortcode_id = $data['ajaxContext'] ?? $data['id'] ?? '';
		$nonce        = wp_create_nonce( is_user_logged_in() ? 'igd' : 'igd-shortcode-nonce' );

		// Generate embed HTML for each file
		if ( ! empty( $files ) ) {
			foreach ( $files as $file ) {
				$type = $file['type'] ?? '';
				$name = $file['name'] ?? '';

				// Detect file type
				$is_image = 0 === strpos( $type, 'image/' );
				$is_video = 0 === strpos( $type, 'video/' );
				$is_audio = 0 === strpos( $type, 'audio/' );

				$file_embed_type = $embed_type;

				// Force read-only for images, and without edit permission
				if ( $is_image || empty( $file['permissions']['canEdit'] ) ) {
					$file_embed_type = 'readOnly';
				}

				// Get embed URL
				$url = Embeds::get_embed_url( $file, $file_embed_type, $direct_image );
				if ( $direct_image && ( $is_audio || $is_video ) ) {
					$url = add_query_arg( [ 'shortcodeId' => $shortcode_id, 'nonce' => $nonce ], $url );
				}

				if ( empty( $url ) ) {
					continue;
				}

				$is_direct = $direct_image && ( $is_image || $is_audio || $is_video );
				$kind      = $is_direct ? ( $is_image ? 'image' : ( $is_video ? 'video' : 'audio' ) ) : 'document';

				// Actions above the file: open in Google Drive, download, full screen
				$actions = [];

				if ( $allow_popout && ! empty( $file['webViewLink'] ) ) {
					$actions[] = sprintf(
						'<a class="igd-embed-action" href="%1$s" target="_blank" rel="noopener noreferrer" title="%2$s" aria-label="%2$s">%3$s</a>',
						esc_url( $file['webViewLink'] ),
						esc_attr__( 'Open in Google Drive', 'integrate-google-drive' ),
						self::embed_icon( 'open' )
					);
				}

				if ( $allow_download && ( ! isset( $file['permissions']['canDownload'] ) || ! empty( $file['permissions']['canDownload'] ) ) && $shortcode_id ) {
					$actions[] = sprintf(
						'<a class="igd-embed-action" href="%1$s" rel="nofollow" title="%2$s" aria-label="%2$s">%3$s</a>',
						esc_url( add_query_arg( [
							'action'      => 'igd_download',
							'id'          => $file['id'],
							'accountId'   => $file['accountId'] ?? '',
							'shortcodeId' => $shortcode_id,
							'nonce'       => $nonce,
						], admin_url( 'admin-ajax.php' ) ) ),
						esc_attr__( 'Download', 'integrate-google-drive' ),
						self::embed_icon( 'download' )
					);
				}

				if ( 'document' === $kind || $is_video ) {
					$actions[] = sprintf(
						'<button type="button" class="igd-embed-action" data-igd-embed-fullscreen title="%1$s" aria-label="%1$s">%2$s</button>',
						esc_attr__( 'Full screen', 'integrate-google-drive' ),
						self::embed_icon( 'expand' )
					);
				}

				printf( '<figure class="igd-embed-item is-%s">', esc_attr( $kind ) );

				if ( $show_file_name || $actions ) {
					printf( '<figcaption class="igd-embed-head %s">', $show_file_name ? 'has-name' : 'is-compact' );

					if ( $show_file_name ) {
						if ( ! empty( $file['iconLink'] ) ) {
							printf( '<img class="igd-embed-icon" src="%s" alt="" width="16" height="16" referrerpolicy="no-referrer" />', esc_url( $file['iconLink'] ) );
						}

						printf( '<span class="igd-embed-name" title="%1$s">%1$s</span>', esc_html( $name ) );
					}

					if ( $actions ) {
						echo '<span class="igd-embed-actions">' . implode( '', $actions ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above
					}

					echo '</figcaption>';
				}

				echo '<div class="igd-embed-frame">';

				// Render direct media or embedded
				if ( $is_direct ) {
					Embeds::render_direct_media( $url, $name, $embed_width, $embed_height, $is_image, $is_video, $is_audio, $file );
				} else {
					Embeds::render_iframe_embed( $url, $embed_width, $embed_height, $allow_popout, $file_embed_type, $allow_download );
				}

				echo '</div></figure>';
			}
		}

		$content = ob_get_clean();

		return sprintf( '<div class="igd-embed-wrap">%s</div>', $content );
	}

	/** Small line icons for the embed toolbar. */
	private static function embed_icon( $name ) {
		$paths = [
			'open'     => 'M14 4h6v6M20 4l-9 9M18 14v4a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4',
			'download' => 'M12 4v11M7 10l5 5 5-5M5 20h14',
			'expand'   => 'M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5',
		];

		return sprintf(
			'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="%s"/></svg>',
			esc_attr( $paths[ $name ] ?? '' )
		);
	}

	/**
	 * Render direct media (image, video, or audio).
	 *
	 * @param string $url Media URL.
	 * @param string $name Media name/title.
	 * @param string $width Width dimension.
	 * @param string $height Height dimension.
	 * @param bool $is_image Whether media is an image.
	 * @param bool $is_video Whether media is a video.
	 * @param bool $is_audio Whether media is audio.
	 * @param array $file File data for poster image.
	 */
	public static function render_direct_media( $url, $name, $width, $height, $is_image, $is_video, $is_audio, $file ) {
		$url    = esc_url( $url );
		$name   = esc_attr( $name );
		$width  = esc_attr( $width );
		$height = esc_attr( $height );

		if ( $is_image ) {
			printf( '<img src="%s" alt="%s" width="%s" height="%s" loading="lazy" decoding="async" />', $url, $name, $width, $height );
		} elseif ( $is_video ) {
			$poster = ! empty( $file['thumbnailLink'] ) ? esc_url( $file['thumbnailLink'] ) : '';
			wp_video_shortcode( [
				'src'    => $url,
				'poster' => $poster,
			] );
		} elseif ( $is_audio ) {
			wp_audio_shortcode( [ 'src' => $url ] );
		}
	}

	/**
	 * Get the sandbox policy shared by document embeds and lightbox previews.
	 *
	 * @param bool $allow_popout Whether links may open unsandboxed tabs.
	 * @param bool $allow_download Whether downloads may start inside the iframe.
	 * @return string Space-separated sandbox tokens.
	 */
	public static function get_preview_iframe_sandbox( $allow_popout = true, $allow_download = true ) {
		$flags = [ 'allow-same-origin', 'allow-scripts', 'allow-forms', 'allow-presentation' ];

		if ( $allow_download ) {
			$flags[] = 'allow-downloads';
		}

		if ( $allow_popout ) {
			// Linked documents should not inherit the preview's sandbox restrictions.
			$flags[] = 'allow-popups';
			$flags[] = 'allow-popups-to-escape-sandbox';
		}

		/**
		 * Filter sandbox tokens for PHP embeds and JavaScript lightbox previews.
		 *
		 * @param string[] $flags Sandbox tokens. Return an empty array for a fully restricted sandbox.
		 * @param bool $allow_popout Whether popouts are enabled.
		 * @param bool $allow_download Whether downloads inside the iframe are enabled.
		 */
		$flags = apply_filters( 'igd_preview_iframe_sandbox', $flags, $allow_popout, $allow_download );
		$flags = array_filter( (array) $flags, static function ( $flag ) {
			return is_string( $flag ) && preg_match( '/^allow-[a-z-]+$/D', $flag );
		} );

		return implode( ' ', array_unique( $flags ) );
	}

	/**
	 * Render a secure iframe embed for Google Drive files.
	 *
	 * @param string $url The iframe source URL.
	 * @param string|int $width The iframe width.
	 * @param string|int $height The iframe height.
	 * @param bool $allow_popout Whether to allow popouts.
	 * @param string $embed_type The embed type (e.g., 'readOnly').
	 * @param bool $allow_download Whether downloads inside the iframe are enabled.
	 */
	public static function render_iframe_embed( $url, $width, $height, $allow_popout, $embed_type, $allow_download = true ) {
		// Sanitize input parameters.
		$url          = esc_url_raw( $url );
		$width        = preg_replace( '/[^0-9.%]/', '', (string) $width );
		$height       = preg_replace( '/[^0-9.%]/', '', (string) $height );
		$allow_popout = (bool) $allow_popout;
		$embed_type   = sanitize_key( $embed_type );

		// Editable embeds retain their existing ability to open popups.
		$allow_popout = $allow_popout || 'readonly' !== $embed_type;

		// Build final sandbox attribute string safely.
		$sandbox_attr_string = sprintf(
			'sandbox="%s"',
			esc_attr( self::get_preview_iframe_sandbox( $allow_popout, (bool) $allow_download ) )
		);

		// Output iframe with proper escaping.
		printf(
			'<iframe class="igd-embed" src="%1$s" frameborder="0" width="%2$s" height="%3$s" loading="lazy" referrerpolicy="no-referrer" allow="autoplay; fullscreen" allowfullscreen %4$s></iframe>',
			esc_url( $url ),
			esc_attr( $width ),
			esc_attr( $height ),
			$sandbox_attr_string
		);
	}

	public static function get_embed_url( $file, $embed_type = 'readOnly', $direct_image = false, $is_preview = false, $popout = false, $download = true ) {
		$id         = $file['id'];
		$account_id = $file['accountId'] ?? '';
		$type       = $file['type'] ?? '';

		$is_editable        = in_array( $embed_type, [ 'editable', 'fullEditable' ] );
		$editable_arguments = $is_editable && $embed_type === 'fullEditable' ? 'edit?usp=drivesdk&rm=embedded&embedded=true' : 'edit?usp=drivesdk&rm=minimal&embedded=true';

		$permissions = Permissions::instance( $account_id );

		if ( ! $permissions->has_permission( $file ) ) {
			$permissions->set_permission( $file );
		}

		if ( $is_preview || $popout ) {
			$url = "https://drive.google.com/file/d/{$id}/preview?rm=minimal";
		} else {
			$doc_types = [
				'doc'          => [
					'application/msword',
					'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
					'application/vnd.google-apps.document'
				],
				'sheet'        => [
					'application/vnd.ms-excel',
					'application/vnd.ms-excel.sheet.macroenabled.12',
					'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
					'application/vnd.google-apps.spreadsheet'
				],
				'presentation' => [
					'application/vnd.ms-powerpoint',
					'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
					'application/vnd.google-apps.presentation'
				],
				'drawing'      => [ 'application/vnd.google-apps.drawing' ],
				'form'         => [ 'application/vnd.google-apps.form' ],
			];

			$type_to_path = [
				'doc'          => 'document',
				'sheet'        => 'spreadsheets',
				'presentation' => 'presentation',
				'drawing'      => 'drawings',
				'form'         => 'forms'
			];

			$found = false;
			foreach ( $doc_types as $doc_type => $types ) {
				if ( in_array( $type, $types ) ) {
					$found = true;

					// Set the correct arguments based on type
					if ( $doc_type === 'form' ) {
						$arguments = 'viewform';
					} else {
						$arguments = $is_editable ? $editable_arguments : 'preview?rm=minimal';
					}

					$url = "https://docs.google.com/{$type_to_path[$doc_type]}/d/{$id}/{$arguments}";

					if ( $doc_type === 'doc' || $doc_type === 'sheet' || $doc_type === 'presentation' ) {
						if ( ! $is_editable ) {
							$url = "https://drive.google.com/file/d/{$id}/preview?rm=minimal";
						}
					}

					break;
				}
			}

			if ( ! $found ) {
				$is_media = strpos( $type, 'image/' ) === 0 || preg_match( '/^(audio|video)\//', $type );

				if ( $type === 'application/vnd.google-apps.folder' ) {
					$url = "https://drive.google.com/open?id={$id}";
				} elseif ( $direct_image && $is_media ) {
					if ( strpos( $type, 'image/' ) === 0 ) {
						$url = Helpers::get_thumbnail_url( $file, 'full' );
					} elseif ( preg_match( '/^(audio|video)\//', $type ) ) {
						$ext = strpos( $type, 'audio/' ) === 0 ? '.mp3' : '.mp4';
						$url = home_url( "?igd_stream=1&id={$id}&account_id={$account_id}&ext={$ext}" );
					}
				} else {
					$arguments = $is_editable ? $editable_arguments : 'preview?rm=minimal';
					$url       = "https://drive.google.com/file/d/$id/$arguments";
				}
			}
		}

		if ( ! empty( $file['resourceKey'] ) ) {
			$url .= "&resourcekey={$file['resourceKey']}";
		}

		return $url;
	}
}
