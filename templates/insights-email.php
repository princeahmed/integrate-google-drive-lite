<?php
/**
 * Insights email report.
 *
 * @var array $report From Insights::report_data().
 */

defined( 'ABSPATH' ) || exit;

$report  = isset( $report ) && is_array( $report ) ? $report : [];
$include = (array) ( $report['include'] ?? [] );
$cur     = $report['totals']['cur'] ?? [];
$prev    = $report['totals']['prev'] ?? [];

$titles = [
	'daily'   => __( 'Here’s how your files did yesterday', 'integrate-google-drive' ),
	'weekly'  => __( 'Here’s how your files did this week', 'integrate-google-drive' ),
	'monthly' => __( 'Here’s how your files did this month', 'integrate-google-drive' ),
];
$title = $titles[ $report['frequency'] ?? 'weekly' ] ?? $titles['weekly'];

$metrics = [
	'views'     => [ __( 'Views', 'integrate-google-drive' ), '#444CE7' ],
	'downloads' => [ __( 'Downloads', 'integrate-google-drive' ), '#079455' ],
	'plays'     => [ __( 'Plays', 'integrate-google-drive' ), '#DD2590' ],
	'uploads'   => [ __( 'Uploads', 'integrate-google-drive' ), '#0BA5EC' ],
	'searches'  => [ __( 'Searches', 'integrate-google-drive' ), '#DC6803' ],
	'shares'    => [ __( 'Shares', 'integrate-google-drive' ), '#7A5AF8' ],
];

$delta = static function ( $now, $before ) {
	if ( ! $before ) {
		return $now ? [ __( 'new', 'integrate-google-drive' ), '#067647' ] : [ '–', '#667085' ];
	}
	$pct = round( ( $now - $before ) / $before * 100 );

	return [ ( $pct > 0 ? '+' : '' ) . $pct . '%', $pct > 0 ? '#067647' : ( $pct < 0 ? '#B42318' : '#667085' ) ];
};

$card  = 'background:#ffffff;border:1px solid #EAECF0;border-radius:12px;padding:18px 20px;margin:0 0 14px;';
$h3    = 'margin:0 0 10px;font-size:15px;font-weight:600;color:#101828;';
$row   = 'padding:7px 0;border-top:1px solid #F2F4F7;font-size:14px;color:#344054;';
$muted = 'color:#667085;';
?>
<!doctype html>
<html>
<body style="margin:0;padding:0;background:#F9FAFB;">
<div style="background:#F9FAFB;padding:28px 16px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#101828;">
	<div style="max-width:600px;margin:0 auto;">

		<p style="margin:0 0 4px;font-size:13px;<?php echo $muted; ?>"><?php echo esc_html( get_bloginfo( 'name' ) ); ?> · <?php echo esc_html( $report['label'] ?? '' ); ?></p>
		<h1 style="margin:0 0 18px;font-size:22px;font-weight:600;color:#101828;"><?php echo esc_html( $title ); ?></h1>

		<?php if ( in_array( 'kpis', $include, true ) ) : ?>
			<div style="<?php echo $card; ?>">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border-spacing:8px;margin:-8px;">
					<tr>
						<?php
						$i = 0;
						foreach ( $metrics as $key => $m ) :
							if ( $i && 0 === $i % 3 ) {
								echo '</tr><tr>';
							}
							$i ++;
							[ $d, $c ] = $delta( (int) ( $cur[ $key ] ?? 0 ), (int) ( $prev[ $key ] ?? 0 ) );
							?>
							<td width="33%" style="background:#F9FAFB;border-radius:10px;padding:12px;vertical-align:top;">
								<div style="font-size:12px;<?php echo $muted; ?>"><?php echo esc_html( $m[0] ); ?></div>
								<div style="font-size:22px;font-weight:600;color:#101828;margin:2px 0;"><?php echo esc_html( number_format_i18n( (int) ( $cur[ $key ] ?? 0 ) ) ); ?></div>
								<div style="font-size:12px;font-weight:600;color:<?php echo esc_attr( $c ); ?>;"><?php echo esc_html( $d ); ?></div>
							</td>
						<?php endforeach; ?>
					</tr>
				</table>
			</div>
		<?php endif; ?>

		<?php if ( in_array( 'files', $include, true ) && ! empty( $report['top']['views'] ) ) : ?>
			<div style="<?php echo $card; ?>">
				<h3 style="<?php echo $h3; ?>"><?php esc_html_e( 'Top files', 'integrate-google-drive' ); ?></h3>
				<?php foreach ( $report['top']['views'] as $n => $file ) : ?>
					<div style="<?php echo $row . ( $n ? '' : 'border-top:0;' ); ?>">
						<span style="<?php echo $muted; ?>"><?php echo (int) $n + 1; ?>.</span>
						<?php echo esc_html( $file['name'] ); ?>
						<span style="float:right;font-weight:600;color:#101828;"><?php echo esc_html( number_format_i18n( $file['n'] ) ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( in_array( 'people', $include, true ) && ! empty( $report['people'] ) ) : ?>
			<div style="<?php echo $card; ?>">
				<h3 style="<?php echo $h3; ?>"><?php esc_html_e( 'Most active people', 'integrate-google-drive' ); ?></h3>
				<?php foreach ( $report['people'] as $n => $person ) : ?>
					<div style="<?php echo $row . ( $n ? '' : 'border-top:0;' ); ?>">
						<?php echo esc_html( $person['name'] ); ?>
						<span style="float:right;font-weight:600;color:#101828;"><?php echo esc_html( number_format_i18n( $person['n'] ) ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( in_array( 'pages', $include, true ) && ! empty( $report['pages'] ) ) : ?>
			<div style="<?php echo $card; ?>">
				<h3 style="<?php echo $h3; ?>"><?php esc_html_e( 'Top pages', 'integrate-google-drive' ); ?></h3>
				<?php foreach ( $report['pages'] as $n => $page ) : ?>
					<div style="<?php echo $row . ( $n ? '' : 'border-top:0;' ); ?>">
						<?php echo esc_html( $page['title'] ); ?>
						<span style="float:right;font-weight:600;color:#101828;"><?php echo esc_html( number_format_i18n( $page['n'] ) ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( in_array( 'searches', $include, true ) && ! empty( $report['searches']['misses'] ) ) : ?>
			<div style="<?php echo $card; ?>">
				<h3 style="<?php echo $h3; ?>"><?php esc_html_e( 'Searches that found nothing', 'integrate-google-drive' ); ?></h3>
				<p style="margin:0;font-size:14px;color:#344054;line-height:1.6;">
					<?php
					echo esc_html( implode( ', ', array_map( static function ( $t ) {
						return '“' . $t['term'] . '” (' . $t['n'] . ')';
					}, array_slice( $report['searches']['misses'], 0, 6 ) ) ) );
					?>
				</p>
				<p style="margin:8px 0 0;font-size:13px;<?php echo $muted; ?>"><?php esc_html_e( 'People may be looking for files they can’t find. Add them, or rename files so they match.', 'integrate-google-drive' ); ?></p>
			</div>
		<?php endif; ?>

		<p style="margin:18px 0 0;">
			<a href="<?php echo esc_url( $report['url'] ?? admin_url() ); ?>" style="display:inline-block;background:#2563EB;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:10px 16px;border-radius:10px;"><?php esc_html_e( 'Open Analytics', 'integrate-google-drive' ); ?></a>
		</p>

		<p style="margin:22px 0 0;font-size:12px;color:#98A2B3;line-height:1.5;">
			<?php esc_html_e( 'You get this email because the analytics report is turned on in Integrate Google Drive. Change or stop it in Analytics → Settings.', 'integrate-google-drive' ); ?>
		</p>
	</div>
</div>
</body>
</html>
