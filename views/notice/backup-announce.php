<?php
/**
 * Announcement: Backup & Restore (2.1). Shown on every admin page until dismissed.
 *
 * @var string $backup_url
 * @var string $video_url
 * @var string $logo_url
 * @var string $nonce
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="notice igd-admin-notice igd-bk-announce" role="region" aria-label="<?php esc_attr_e( 'Integrate Google Drive: Backup & Restore', 'integrate-google-drive' ); ?>">
	<style>
		.igd-bk-announce.notice{position:relative;display:flex;align-items:center;gap:20px;margin:16px 20px 8px 2px;padding:20px 52px 20px 22px;border:1px solid #DCE3FB;border-left-width:1px;border-radius:16px;background:linear-gradient(120deg,#EEF2FF 0%,#F6F8FF 45%,#E9FAF1 100%);box-shadow:0 6px 18px rgba(30,36,90,.06);overflow:hidden;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}
		body.igd-admin-page .igd-bk-announce.notice{margin:16px 20px}
		.igd-bk-announce *{box-sizing:border-box}
		.igd-bk-announce .igd-bka-shape{position:absolute;pointer-events:none}
		.igd-bk-announce span.igd-bka-bg{color:#444CE7;opacity:.09;line-height:1}
		.igd-bk-announce .igd-bka-logo{position:relative;flex:none;display:flex;align-items:center;justify-content:center;width:64px;height:64px;border-radius:18px;background:#fff;box-shadow:0 8px 20px rgba(30,36,90,.12)}
		.igd-bk-announce .igd-bka-logo img{width:46px;height:46px}
		.igd-bk-announce .igd-bka-text{position:relative;flex:1 1 320px;min-width:0}
		.igd-bk-announce .igd-bka-badge{display:inline-flex;align-items:center;gap:5px;margin-bottom:6px;padding:3px 9px;border-radius:999px;background:#444CE7;color:#fff;font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;line-height:1.5}
		.igd-bk-announce h3{margin:0;padding:0;font-size:19px;line-height:1.3;font-weight:700;color:#161A35;letter-spacing:-.01em}
		.igd-bk-announce p{margin:4px 0 0;padding:0;font-size:14px;line-height:1.5;color:#4A5170;max-width:640px}
		.igd-bk-announce .igd-bka-actions{position:relative;flex:none;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
		.igd-bk-announce .igd-bka-btn{display:inline-flex;align-items:center;gap:8px;min-height:42px;padding:0 18px;border-radius:11px;font-size:14px;font-weight:600;text-decoration:none;white-space:nowrap;transition:background .15s,box-shadow .15s,border-color .15s}
		.igd-bk-announce .igd-bka-btn svg{flex:none}
		.igd-bk-announce .igd-bka-primary{background:#444CE7;color:#fff;box-shadow:0 8px 18px rgba(68,76,231,.28)}
		.igd-bk-announce .igd-bka-primary:hover,.igd-bk-announce .igd-bka-primary:focus{background:#3538CD;color:#fff}
		.igd-bk-announce .igd-bka-ghost{background:#fff;color:#161A35;border:1px solid #D5DAF0}
		.igd-bk-announce .igd-bka-ghost:hover,.igd-bk-announce .igd-bka-ghost:focus{border-color:#444CE7;color:#3538CD}
		.igd-bk-announce .igd-bka-close{position:absolute;top:10px;right:10px;display:flex;align-items:center;justify-content:center;width:32px;height:32px;padding:0;border:0;border-radius:9px;background:transparent;color:#6B7290;cursor:pointer}
		.igd-bk-announce .igd-bka-close:hover,.igd-bk-announce .igd-bka-close:focus{background:rgba(22,26,53,.07);color:#161A35}
		@media (max-width:960px){.igd-bk-announce.notice{flex-wrap:wrap;gap:14px;margin-right:10px}.igd-bk-announce .igd-bka-actions{flex-basis:100%;padding-left:84px}}
		@media (max-width:600px){.igd-bk-announce .igd-bka-logo{width:48px;height:48px;border-radius:14px}.igd-bk-announce .igd-bka-logo img{width:34px;height:34px}.igd-bk-announce .igd-bka-actions{padding-left:0}.igd-bk-announce h3{font-size:17px}}
	</style>

	<svg class="igd-bka-shape" style="right:-40px;top:-70px" width="260" height="260" viewBox="0 0 260 260" aria-hidden="true"><circle cx="130" cy="130" r="128" fill="none" stroke="#444CE7" stroke-opacity=".12" stroke-width="2" stroke-dasharray="3 9"/><circle cx="130" cy="130" r="88" fill="#12A15F" fill-opacity=".07"/></svg>
	<span class="igd-bka-shape igd-bka-bg dashicons dashicons-wordpress" aria-hidden="true" style="left:31%;top:-12px;width:46px;height:46px;font-size:46px;transform:rotate(-12deg)"></span>
	<img class="igd-bka-shape igd-bka-bg" src="<?php echo esc_url( IGD_ASSETS . '/images/drive.png' ); ?>" alt="" aria-hidden="true" style="left:44%;bottom:-8px;width:40px;height:40px;opacity:.16;transform:rotate(10deg)">
	<span class="igd-bka-shape igd-bka-bg dashicons dashicons-google" aria-hidden="true" style="left:53%;top:8px;width:36px;height:36px;font-size:36px;transform:rotate(8deg)"></span>
	<span class="igd-bka-shape igd-bka-bg dashicons dashicons-backup" aria-hidden="true" style="left:61%;bottom:-10px;width:44px;height:44px;font-size:44px;transform:rotate(-14deg)"></span>
	<span class="igd-bka-shape igd-bka-bg dashicons dashicons-cloud-saved" aria-hidden="true" style="left:68%;top:-6px;width:42px;height:42px;font-size:42px;transform:rotate(6deg)"></span>
	<span class="igd-bka-shape igd-bka-bg dashicons dashicons-shield" aria-hidden="true" style="left:15%;bottom:-14px;width:40px;height:40px;font-size:40px;transform:rotate(12deg)"></span>
	<span class="igd-bka-shape igd-bka-bg dashicons dashicons-database" aria-hidden="true" style="right:60px;bottom:-12px;width:40px;height:40px;font-size:40px;transform:rotate(-10deg)"></span>
	<svg class="igd-bka-shape" style="left:-30px;bottom:-50px" width="130" height="130" viewBox="0 0 130 130" aria-hidden="true"><circle cx="65" cy="65" r="64" fill="#444CE7" fill-opacity=".06"/></svg>

	<span class="igd-bka-logo"><img src="<?php echo esc_url( $logo_url ); ?>" alt=""></span>

	<div class="igd-bka-text">
		<span class="igd-bka-badge"><svg width="12" height="12" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2.5l2.9 6.1 6.6.9-4.8 4.6 1.2 6.6L12 17.5l-5.9 3.2 1.2-6.6L2.5 9.5l6.6-.9z" fill="#FDB022"/></svg><?php esc_html_e( 'New in 2.1', 'integrate-google-drive' ); ?></span>
		<h3><?php esc_html_e( 'No more extra backup plugins.', 'integrate-google-drive' ); ?></h3>
		<p><?php esc_html_e( 'Back up, restore and move your whole site with the Integrate Google Drive plugin. Everything goes straight to your own Google Drive.', 'integrate-google-drive' ); ?></p>
	</div>

	<div class="igd-bka-actions">
		<a class="igd-bka-btn igd-bka-primary" href="<?php echo esc_url( $backup_url ); ?>">
			<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="m9 12 2 2 4-4"/></svg>
			<?php esc_html_e( 'Set up backups', 'integrate-google-drive' ); ?>
		</a>
		<a class="igd-bka-btn igd-bka-ghost" href="<?php echo esc_url( $video_url ); ?>" target="_blank" rel="noopener noreferrer">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 4v16l13-8z"/></svg>
			<?php esc_html_e( 'Watch the video', 'integrate-google-drive' ); ?>
		</a>
	</div>

	<button type="button" class="igd-bka-close" aria-label="<?php esc_attr_e( 'Dismiss this notice', 'integrate-google-drive' ); ?>">
		<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
	</button>

	<script>
		(function () {
			var box = document.currentScript.parentNode;
			function dismiss() {
				var data = new FormData();
				data.append('action', 'igd_dismiss_backup_notice');
				data.append('nonce', <?php echo wp_json_encode( $nonce ); ?>);
				if (window.fetch) { fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {method: 'POST', body: data, credentials: 'same-origin', keepalive: true}); }
			}
			box.querySelector('.igd-bka-close').addEventListener('click', function () { box.style.display = 'none'; dismiss(); });
			// Opening Backup & Restore from the notice is enough: don't show it again.
			box.querySelector('.igd-bka-primary').addEventListener('click', dismiss);
		})();
	</script>
</div>
