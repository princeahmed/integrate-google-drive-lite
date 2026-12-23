<?php

namespace IGD\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * The emails Backup & Restore sends: an HTML message built from tables and inline styles (what mail apps
 * understand), with small images from the plugin. Mail apps that block images still show every word.
 */
class Email {

	/** Email about a backup or restore that just ended. */
	public static function job( $job, $settings ) {
		$ok      = 'done' === $job['status'];
		$backup  = 'backup' === $job['kind'];
		$site    = wp_parse_url( home_url(), PHP_URL_HOST );
		$page    = admin_url( 'admin.php?page=' . \IGD\Admin::page_slug( 'backup' ) );
		$account = \IGD\Account::instance()->get_accounts( $job['account'] ?? '' );
		$where   = trim( ( $account['email'] ?? '' ) . ' › ' . ( ! empty( $settings['folder']['name'] ) && ( $settings['folder']['accountId'] ?? '' ) === ( $job['account'] ?? '' ) ? $settings['folder']['name'] : __( 'WordPress Backups', 'integrate-google-drive' ) ), ' ›' );
		$type    = Runner::type_name( $job['type'] ?? '' );
		$next    = array_filter( (array) get_option( Store::NEXT, [] ), function ( $t ) {
			return $t > time();
		} );
		$next    = $next ? self::date( min( $next ) ) : '';
		$took    = ! empty( $job['started'] ) ? human_time_diff( $job['started'], time() ) : '';
		$cats    = array_unique( array_merge( $backup ? array_column( (array) ( $job['parts'] ?? [] ), 'cat' ) : (array) ( $job['cats'] ?? [] ) ) );
		$stats   = [];
		$rows    = [];
		$buttons = [ [ $ok && $backup ? __( 'View backups', 'integrate-google-drive' ) : __( 'Open Backup & Restore', 'integrate-google-drive' ), $page, true ] ];

		if ( $backup ) {
			$rows[] = [ 'archive', __( 'Backup', 'integrate-google-drive' ), $job['label'] ?? '' ];
		} else {
			$rows[] = [ 'archive', __( 'Restored from', 'integrate-google-drive' ), $job['label'] ?? '' ];
		}

		if ( $ok && $backup ) {
			$subject = sprintf( /* translators: 1: site address, 2: backup type, 3: size */ __( '[%1$s] Backup complete: %2$s, %3$s', 'integrate-google-drive' ), $site, $type, size_format( $job['size'] ?? 0 ) );
			$title   = __( 'Your backup is complete', 'integrate-google-drive' );
			$lead    = sprintf( /* translators: %s: site address */ __( 'A copy of %s is saved in Google Drive and has been checked.', 'integrate-google-drive' ), '<b>' . esc_html( $site ) . '</b>' );
			$stats   = [
				[ 'size', size_format( $job['size'] ?? 0 ), __( 'Backup size', 'integrate-google-drive' ) ],
				[ 'files', number_format_i18n( (int) ( $job['stats']['files'] ?? 0 ) ), __( 'Files', 'integrate-google-drive' ) ],
				[ 'time', $took, __( 'Time taken', 'integrate-google-drive' ) ],
			];
			if ( $cats ) {
				$rows[] = [ 'globe', __( 'Includes', 'integrate-google-drive' ), implode( ', ', array_map( [ Runner::class, 'cat_name' ], $cats ) ) ];
			}
			$rows[] = [ 'calendar', __( 'Finished', 'integrate-google-drive' ), self::date( time() ) ];
			$rows[] = [ 'cloud', __( 'Saved to', 'integrate-google-drive' ), $where ];
			$rows[] = [ 'shield', __( 'Check', 'integrate-google-drive' ), __( 'Every part verified in Google Drive', 'integrate-google-drive' ), '#067647' ];
			if ( ! empty( $job['folderId'] ) ) {
				$buttons[] = [ __( 'Open in Google Drive', 'integrate-google-drive' ), 'https://drive.google.com/drive/folders/' . rawurlencode( $job['folderId'] ), false ];
			}
			$tip = [ 'restore', __( 'You can restore this backup, or move the site to a new host with it, from Backup & Restore › Restore.', 'integrate-google-drive' ) ];
		} elseif ( $ok ) {
			$subject = sprintf( /* translators: %s: site address */ __( '[%s] Restore complete', 'integrate-google-drive' ), $site );
			$title   = __( 'Your site is restored', 'integrate-google-drive' );
			$lead    = sprintf( /* translators: %s: site address */ __( '%s was restored from a backup in Google Drive.', 'integrate-google-drive' ), '<b>' . esc_html( $site ) . '</b>' );
			$rows[]  = [ 'calendar', __( 'Finished', 'integrate-google-drive' ), self::date( time() ) ];
			if ( $took ) {
				$rows[] = [ 'clock', __( 'Time taken', 'integrate-google-drive' ), $took ];
			}
			$tip = [ 'safe', __( 'Check the site. For 7 days you can undo the restore and put the previous database back.', 'integrate-google-drive' ) ];
		} else {
			$subject = $backup
				? sprintf( /* translators: 1: site address, 2: backup type */ __( '[%1$s] Backup failed: %2$s', 'integrate-google-drive' ), $site, $type )
				: sprintf( /* translators: %s: site address */ __( '[%s] Restore failed', 'integrate-google-drive' ), $site );
			$title   = $backup ? __( 'Your backup did not finish', 'integrate-google-drive' ) : __( 'The restore did not finish', 'integrate-google-drive' );
			$lead    = sprintf( $backup
				/* translators: %s: site address */
				? __( 'The backup of %s stopped before it was finished. Your site was not changed.', 'integrate-google-drive' )
				/* translators: %s: site address */
				: __( 'The restore of %s stopped before it was finished.', 'integrate-google-drive' ), '<b>' . esc_html( $site ) . '</b>' );
			$rows[]  = [ 'calendar', __( 'Stopped', 'integrate-google-drive' ), self::date( time() ) ];
			if ( $backup && $where ) {
				$rows[] = [ 'cloud', __( 'Saving to', 'integrate-google-drive' ), $where ];
			}
			$tip = [ 'safe', $backup ? __( 'Backups that are already in Google Drive are not affected.', 'integrate-google-drive' ) : ( empty( $job['swapped'] ) ? __( 'The live database was not changed.', 'integrate-google-drive' ) : __( 'Open Backup & Restore to undo the restore if the site is not right.', 'integrate-google-drive' ) ) ];
		}

		if ( $backup && $next ) {
			$rows[] = [ 'clock', $ok ? __( 'Next backup', 'integrate-google-drive' ) : __( 'Next try', 'integrate-google-drive' ), $next ];
		}

		return self::send( $settings['emailTo'], $subject, [
			'ok'      => $ok,
			'title'   => $title,
			'lead'    => $lead,
			'stats'   => $stats,
			'problem' => $ok ? '' : (string) ( $job['error'] ?? '' ),
			'rows'    => $rows,
			'buttons' => $buttons,
			'tip'     => $tip,
		] );
	}

	/** Email about a backup whose weekly check found a problem. */
	public static function check_failed( $backup, $problem, $settings ) {
		$site = wp_parse_url( home_url(), PHP_URL_HOST );

		return self::send( $settings['emailTo'], sprintf( /* translators: %s: site address */ __( '[%s] Backup check failed', 'integrate-google-drive' ), $site ), [
			'ok'      => false,
			'title'   => __( 'A backup needs your attention', 'integrate-google-drive' ),
			'lead'    => sprintf( /* translators: %s: site address */ __( 'The weekly check of the newest backup of %s found a problem. Nothing on the site was changed.', 'integrate-google-drive' ), '<b>' . esc_html( $site ) . '</b>' ),
			'stats'   => [],
			'problem' => (string) $problem,
			'rows'    => [
				[ 'archive', __( 'Backup', 'integrate-google-drive' ), $backup['label'] ?? '' ],
				[ 'calendar', __( 'Checked', 'integrate-google-drive' ), self::date( time() ) ],
			],
			'buttons' => [ [ __( 'Open Backup & Restore', 'integrate-google-drive' ), admin_url( 'admin.php?page=' . \IGD\Admin::page_slug( 'backup' ) ), true ] ],
			'tip'     => [ 'safe', __( 'Make a new backup now so you have a copy that can be restored.', 'integrate-google-drive' ) ],
		] );
	}

	protected static function date( $ts ) {
		return wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $ts );
	}

	protected static function img( $name, $w, $h, $alt = '' ) {
		return '<img src="' . esc_url( IGD_ASSETS . '/images/email/' . $name . '.png' ) . '" width="' . (int) $w . '" height="' . (int) $h . '" alt="' . esc_attr( $alt ) . '" style="display:inline-block;border:0;outline:none;vertical-align:middle">';
	}

	/** Send one message as HTML with a plain-text copy for mail apps that prefer it. */
	public static function send( $to, $subject, $data ) {
		if ( ! $to ) {
			return false;
		}

		$html = self::html( $subject, $data );

		// Plain text for the mail apps that ask for it
		$text = [ wp_strip_all_tags( $data['title'] ), '', wp_strip_all_tags( $data['lead'] ), '' ];
		if ( $data['problem'] ) {
			$text[] = __( 'What went wrong:', 'integrate-google-drive' ) . ' ' . $data['problem'];
			$text[] = '';
		}
		foreach ( $data['stats'] as $s ) {
			$text[] = $s[2] . ': ' . $s[1];
		}
		foreach ( $data['rows'] as $r ) {
			$text[] = $r[1] . ': ' . $r[2];
		}
		$text[] = '';
		foreach ( $data['buttons'] as $b ) {
			$text[] = $b[0] . ': ' . $b[1];
		}
		$text = implode( "\n", $text );

		$alt = function ( $mailer ) use ( $text ) {
			$mailer->AltBody = $text;
		};
		add_action( 'phpmailer_init', $alt );
		$sent = wp_mail( $to, $subject, $html, [ 'Content-Type: text/html; charset=UTF-8' ] );
		remove_action( 'phpmailer_init', $alt );

		return $sent;
	}

	public static function html( $subject, $data ) {
		$font  = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
		$ok    = ! empty( $data['ok'] );
		$site  = wp_parse_url( home_url(), PHP_URL_HOST );
		$page  = admin_url( 'admin.php?page=' . \IGD\Admin::page_slug( 'backup' ) );
		$logo  = '<img src="' . esc_url( IGD_ASSETS . '/images/integrate-google-drive-logo.png' ) . '" width="28" height="28" alt="" style="display:inline-block;border:0;vertical-align:middle">';

		ob_start();
		?>
<!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $subject ); ?></title>
</head>
<body style="margin:0;padding:0;background:#F6F7F9;<?php echo $font; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>color:#101828">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6F7F9"><tr><td align="center" style="padding:28px 12px 32px">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#FFFFFF;border:1px solid #E4E7EC;border-radius:16px">

<tr><td style="padding:18px 28px;border-bottom:1px solid #F2F4F7">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
		<td style="<?php echo $font; // phpcs:ignore ?>font-size:15px;color:#101828"><?php echo $logo; // phpcs:ignore ?>&nbsp;&nbsp;Integrate Google Drive</td>
		<td align="right" style="<?php echo $font; // phpcs:ignore ?>font-size:13px;color:#667085"><?php esc_html_e( 'Backup & Restore', 'integrate-google-drive' ); ?></td>
	</tr></table>
</td></tr>

<tr><td align="center" style="padding:24px 28px 8px">
	<?php echo self::img( $ok ? 'hero-ok' : 'hero-failed', 240, 188, $ok ? __( 'Done', 'integrate-google-drive' ) : __( 'Problem', 'integrate-google-drive' ) ); // phpcs:ignore ?>
	<h1 style="margin:12px 0 6px;<?php echo $font; // phpcs:ignore ?>font-size:22px;line-height:1.3;font-weight:600;color:#101828"><?php echo esc_html( $data['title'] ); ?></h1>
	<p style="margin:0 auto;max-width:440px;<?php echo $font; // phpcs:ignore ?>font-size:15px;line-height:1.55;color:#475467"><?php echo wp_kses( $data['lead'], [ 'b' => [] ] ); ?></p>
</td></tr>

<tr><td style="padding:20px 28px 4px">
	<?php if ( $data['stats'] ) : ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:18px;table-layout:fixed"><tr>
		<?php foreach ( array_values( $data['stats'] ) as $i => $s ) : ?>
			<?php if ( $i ) : ?><td width="14" style="font-size:0;line-height:0">&nbsp;</td><?php endif; ?>
			<td align="center" style="padding:16px 8px 14px;border:1px solid #EAECF0;border-radius:12px;background:#FCFCFD">
				<?php echo self::img( 'stat-' . $s[0], 36, 36 ); // phpcs:ignore ?>
				<div style="margin-top:10px;<?php echo $font; // phpcs:ignore ?>font-size:20px;line-height:1.2;color:#101828"><?php echo esc_html( $s[1] ); ?></div>
				<div style="margin-top:3px;<?php echo $font; // phpcs:ignore ?>font-size:12.5px;color:#667085"><?php echo esc_html( $s[2] ); ?></div>
			</td>
		<?php endforeach; ?>
	</tr></table>
	<?php endif; ?>

	<?php if ( $data['problem'] ) : ?>
	<div style="margin:0 0 20px;padding:14px 16px;border:1px solid #FECDCA;border-radius:12px;background:#FFFBFA">
		<div style="<?php echo $font; // phpcs:ignore ?>font-size:13px;color:#B42318;margin-bottom:4px"><?php esc_html_e( 'What went wrong', 'integrate-google-drive' ); ?></div>
		<div style="<?php echo $font; // phpcs:ignore ?>font-size:14px;line-height:1.55;color:#101828"><?php echo esc_html( $data['problem'] ); ?></div>
	</div>
	<?php endif; ?>

	<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
		<?php
		$last = count( $data['rows'] ) - 1;
		foreach ( array_values( $data['rows'] ) as $i => $r ) :
			$line = $i < $last ? 'border-bottom:1px solid #F2F4F7;' : '';
			?>
			<tr>
				<td width="28" style="<?php echo $line; // phpcs:ignore ?>padding:11px 0;vertical-align:middle"><?php echo self::img( 'row-' . $r[0], 16, 16 ); // phpcs:ignore ?></td>
				<td style="<?php echo $line . $font; // phpcs:ignore ?>padding:11px 12px 11px 0;font-size:14px;color:#475467;white-space:nowrap"><?php echo esc_html( $r[1] ); ?></td>
				<td align="right" style="<?php echo $line . $font; // phpcs:ignore ?>padding:11px 0;font-size:14px;color:<?php echo esc_attr( $r[3] ?? '#101828' ); ?>"><?php echo esc_html( $r[2] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</table>
</td></tr>

<tr><td align="center" style="padding:22px 28px 8px">
	<?php foreach ( $data['buttons'] as $b ) : ?>
		<a href="<?php echo esc_url( $b[1] ); ?>" style="display:inline-block;margin:0 4px 8px;padding:12px 20px;border-radius:10px;<?php echo $font; // phpcs:ignore ?>font-size:15px;line-height:20px;text-decoration:none;<?php echo $b[2] ? 'background:#2563EB;border:1px solid #2563EB;color:#FFFFFF;font-weight:500' : 'background:#FFFFFF;border:1px solid #D0D5DD;color:#344054'; ?>"><?php echo self::img( $b[2] ? 'btn-archive' : 'btn-external', 16, 16 ); // phpcs:ignore ?>&nbsp;&nbsp;<?php echo esc_html( $b[0] ); ?></a>
	<?php endforeach; ?>
</td></tr>

<?php if ( ! empty( $data['tip'] ) ) : ?>
<tr><td style="padding:6px 28px 24px">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F9FAFB;border-radius:10px"><tr>
		<td width="32" style="padding:12px 0 12px 14px;vertical-align:middle"><?php echo self::img( 'tip-' . $data['tip'][0], 32, 32 ); // phpcs:ignore ?></td>
		<td style="padding:12px 14px 12px 12px;<?php echo $font; // phpcs:ignore ?>font-size:13.5px;line-height:1.5;color:#475467"><?php echo esc_html( $data['tip'][1] ); ?></td>
	</tr></table>
</td></tr>
<?php endif; ?>

<tr><td align="center" style="padding:16px 28px 20px;border-top:1px solid #F2F4F7;<?php echo $font; // phpcs:ignore ?>font-size:12.5px;line-height:1.6;color:#667085">
	<?php
	/* translators: %s: site address (a link) */
	echo wp_kses( sprintf( __( 'You get this email because backup emails are on for %s.', 'integrate-google-drive' ), '<a href="' . esc_url( home_url() ) . '" style="color:#2563EB">' . esc_html( $site ) . '</a>' ), [ 'a' => [ 'href' => [], 'style' => [] ] ] );
	?>
	<br><a href="<?php echo esc_url( $page . '#settings' ); ?>" style="color:#2563EB"><?php esc_html_e( 'Change email settings', 'integrate-google-drive' ); ?></a> · <?php esc_html_e( 'Sent by the Integrate Google Drive plugin', 'integrate-google-drive' ); ?>
</td></tr>

</table>
</td></tr></table>
</body>
</html>
		<?php
		return ob_get_clean();
	}
}
