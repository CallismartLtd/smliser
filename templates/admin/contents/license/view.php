<?php
/**
 * Admin license page: what an administrator reads about one license.
 *
 * Laid out like the admin app page (repository/view.php): key figures, the
 * newest log entries with a link to the license's full log, activity by
 * kind, the activated sites, checks, the key, the licensed app and the
 * license's record.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 *
 * @var \SmartLicenseServer\Monetization\License|null $license
 * @var int $license_id
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\HostedApps\AbstractHostedApp|null $licensed_app
 * @var string $licensee
 * @var array $summary See \SmartLicenseServer\Admin\LicenseLogQuery::summary().
 * @var \SmartLicenseServer\Monetization\LicenseActivation[] $activations
 * @var list<array{type: string, message: string}> $alerts
 * @var array<string, string> $links logs, edit, document, public_document, app.
 * @var int $log_days How many days license logs are kept.
 */

use SmartLicenseServer\Admin\LicenseLogQuery;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Utils\Format;

defined( 'SMLISER_ROOT' ) || exit;

$args = $page_handler->get_menu_args( $request );
$this->slot( 'admin.contents.license.view.before-content', $data );

if ( null === $license ) : ?>
	<div class="smliser-admin-page">
		<?php smliser_print_admin_content_header( $args ); ?>
		<?php
		echo smliser_not_found_container(
			sprintf(
				'%1$s <a href="%2$s"><i class="ti ti-arrow-narrow-left" aria-hidden="true"></i> %3$s</a>',
				/* translators: %d: license ID. */
				escHtml( sprintf( smliser__( 'License #%d does not exist or was deleted.' ), $license_id ) ),
				escUrl( $urlmanager->admin_license_page_url()->url() ),
				smliser_esc_html__( 'Back to licenses' )
			)
		);
	?>
	</div>
	<?php
	return;
endif;

/* translators: %d: license ID. */
$args['breadcrumbs'][1]['label'] = sprintf( smliser__( 'License #%d' ), $license_id );

$status       = $license->get_status();
$status_tones = [
	License::STATUS_ACTIVE      => 'success',
	License::STATUS_LIFETIME    => 'success',
	License::STATUS_PENDING     => 'accent',
	License::STATUS_EXPIRED     => 'warning',
	License::STATUS_DEACTIVATED => 'warning',
	License::STATUS_SUSPENDED   => 'danger',
	License::STATUS_REVOKED     => 'danger',
];

/**
 * How long ago a moment was, in words.
 *
 * @param int $timestamp
 * @return string
 */
$ago = static function ( int $timestamp ) : string {
	$diff = time() - $timestamp;

	if ( $diff < 0 ) {
		$diff = -$diff;

		return match ( true ) {
			$diff < 3600  => smliser__( 'within the hour' ),
			/* translators: %s: number of hours. */
			$diff < 86400 => sprintf( smliser_n( 'in %s hour', 'in %s hours', intdiv( $diff, 3600 ) ), Format::number( intdiv( $diff, 3600 ) ) ),
			/* translators: %s: number of days. */
			default       => sprintf( smliser_n( 'in %s day', 'in %s days', (int) ceil( $diff / 86400 ) ), Format::number( (int) ceil( $diff / 86400 ) ) ),
		};
	}

	return match ( true ) {
		$diff < 60    => smliser__( 'just now' ),
		/* translators: %s: number of minutes. */
		$diff < 3600  => sprintf( smliser_n( '%s minute ago', '%s minutes ago', intdiv( $diff, 60 ) ), Format::number( intdiv( $diff, 60 ) ) ),
		/* translators: %s: number of hours. */
		$diff < 86400 => sprintf( smliser_n( '%s hour ago', '%s hours ago', intdiv( $diff, 3600 ) ), Format::number( intdiv( $diff, 3600 ) ) ),
		/* translators: %s: number of days. */
		default       => sprintf( smliser_n( '%s day ago', '%s days ago', intdiv( $diff, 86400 ) ), Format::number( intdiv( $diff, 86400 ) ) ),
	};
};

/**
 * A moment as a date and how long ago it was.
 *
 * @param \DateTimeInterface|int|null $moment
 * @return string HTML.
 */
$when = static function ( \DateTimeInterface|int|null $moment ) use ( $ago ) : string {
	$timestamp = $moment instanceof \DateTimeInterface ? $moment->getTimestamp() : (int) $moment;

	if ( $timestamp <= 0 ) {
		return '<span class="smliser-app-overview_muted">' . smliser_esc_html__( 'Never' ) . '</span>';
	}

	return sprintf(
		'<time datetime="%1$s" title="%2$s">%2$s</time> <span class="smliser-app-overview_muted">%3$s</span>',
		escAttr( gmdate( 'c', $timestamp ) ),
		escHtml( smliser_format_datetime( $timestamp ) ),
		escHtml( $ago( $timestamp ) )
	);
};

/**
 * A website as its host, linked; empty for none.
 *
 * @param string $website
 * @return string HTML.
 */
$site = static function ( string $website ) : string {
	if ( '' === $website ) {
		return '';
	}

	$host = (string) ( parse_url( $website, PHP_URL_HOST ) ?: $website );

	if ( ! preg_match( '#^https?://#i', $website ) ) {
		return escHtml( $host );
	}

	return sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', escUrl( $website ), escHtml( $host ) );
};

// Figures.
$max_sites  = (int) $license->get_max_allowed_domains( 'total' );
$used_sites = count( $activations );
$end        = $license->get_end_date();
$end_left   = null === $end ? null : $end->getTimestamp() - time();
$growth     = 0 === $summary['previous'] ? null : ( $summary['period'] - $summary['previous'] ) / $summary['previous'] * 100;
$type_label = null === $licensed_app ? '' : HostedAppsRegistry::instance()->get_app_type_label( $licensed_app->get_type() );

$text = [
	/* translators: 1: sites activated, 2: sites allowed. */
	'sites'          => $max_sites < 0 ? Format::number( $used_sites ) : sprintf( smliser__( '%1$s of %2$s' ), Format::number( $used_sites ), Format::number( $max_sites ) ),
	'sites_note'     => match ( true ) {
		$max_sites < 0           => smliser__( 'No limit on sites' ),
		$used_sites >= $max_sites => smliser__( 'No site slots left' ),
		/* translators: %s: number of site slots left. */
		default                  => sprintf( smliser_n( '%s slot left', '%s slots left', $max_sites - $used_sites ), Format::number( $max_sites - $used_sites ) ),
	},
	'ends'           => null === $end ? smliser__( 'Never' ) : smliser_format_date( $end ),
	'ends_note'      => match ( true ) {
		null === $end_left => smliser__( 'Lifetime license' ),
		/* translators: %s: number of days. */
		$end_left > 0      => sprintf( smliser_n( 'Expires in %s day', 'Expires in %s days', max( 1, (int) ceil( $end_left / 86400 ) ) ), Format::number( max( 1, (int) ceil( $end_left / 86400 ) ) ) ),
		/* translators: %s: number of days. */
		default            => sprintf( smliser_n( 'Expired %s day ago', 'Expired %s days ago', max( 1, intdiv( -$end_left, 86400 ) ) ), Format::number( max( 1, intdiv( -$end_left, 86400 ) ) ) ),
	},
	'growth'         => null === $growth ? '' : ( 0.0 === round( $growth, 1 ) ? '0%' : ( $growth > 0 ? '+' : '−' ) . Format::number( abs( $growth ), 1 ) . '%' ),
	/* translators: %d: number of days logs are kept. */
	'kept'           => sprintf( smliser_n( 'Kept for %d day', 'Kept for %d days', $log_days ), $log_days ),
	/* translators: %d: license ID. */
	'title'          => sprintf( smliser__( 'License #%d' ), $license_id ),
	/* translators: 1: sites activated, 2: sites allowed. */
	'sites_head'     => $max_sites < 0 ? smliser__( 'No limit' ) : sprintf( smliser__( '%1$s of %2$s used' ), Format::number( $used_sites ), Format::number( $max_sites ) ),
	/* translators: %s: number of log entries. */
	'all_entries'    => sprintf( smliser_n( 'View all %s entry', 'View all %s entries', $summary['total'] ), Format::number( $summary['total'] ) ),
];
$trend = null === $growth || 0.0 === round( $growth, 1 ) ? '' : ( $growth > 0 ? 'up' : 'down' );

$token_args = [
	'license_id' => $license_id,
	'app_name'   => $licensed_app?->get_name() ?? '',
	'app_type'   => $licensed_app?->get_type() ?? '',
	'app_slug'   => $licensed_app?->get_slug() ?? '',
	'is_issued'  => null !== $licensed_app,
];
$events_total = max( 1, array_sum( $summary['events'] ) );
?>
<div class="smliser-admin-page smliser-app-overview smliser-license-overview">
	<?php smliser_print_admin_content_header( $args ); ?>

	<header class="smliser-app-overview_head">
		<div class="smliser-app-overview_identity">
			<span class="smliser-app-overview_icon">
				<?php if ( null !== $licensed_app && '' !== (string) $licensed_app->get_icon() ) : ?>
					<img src="<?php echo escUrl( (string) $licensed_app->get_icon() ); ?>" alt="" width="48" height="48">
				<?php else : ?>
					<i class="ti ti-license" aria-hidden="true"></i>
				<?php endif; ?>
			</span>

			<div>
				<h1 class="smliser-page-title"><?php echo escHtml( '' !== $licensee ? $licensee : $text['title'] ); ?></h1>
				<p class="smliser-app-overview_subtitle">
					<span class="smliser-pill smliser-pill--<?php echo escAttr( $status_tones[ $status ] ?? 'neutral' ); ?>"><?php echo escHtml( License::get_status_label( $status ) ); ?></span>
					<?php if ( null !== $licensed_app ) : ?>
						<span class="smliser-pill"><?php echo escHtml( $licensed_app->get_name() ); ?></span>
					<?php else : ?>
						<span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Not issued to an app' ); ?></span>
					<?php endif; ?>
					<?php if ( '' !== $licensee ) : ?>
						<span class="smliser-pill"><?php echo escHtml( $text['title'] ); ?></span>
					<?php endif; ?>
					<code><?php echo escHtml( $license->get_partial_key() ); ?></code>
				</p>
			</div>
		</div>

		<div class="smliser-app-overview_actions">
			<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $links['logs'] ); ?>">
				<i class="ti ti-logs" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Activity log' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $links['document'] ); ?>">
				<i class="ti ti-file-download" aria-hidden="true"></i> <?php smliser_esc_html_e( 'License document' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-secondary smliser-generate-download-token-btn" href="#" role="button" aria-haspopup="dialog"
				data-args="<?php echo escAttr( smliser_json_encode_attr( $token_args ) ); ?>"
				<?php echo null === $licensed_app ? 'aria-disabled="true" title="' . smliser_esc_attr__( 'Download tokens need a license issued to an app.' ) . '"' : ''; ?>>
				<i class="ti ti-key" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Download token' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-primary" href="<?php echo escUrl( $links['edit'] ); ?>">
				<i class="ti ti-edit" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Edit' ); ?>
			</a>
		</div>
	</header>

	<section class="smliser-app-overview_kpis" aria-label="<?php smliser_esc_attr_e( 'Key figures' ); ?>">
		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Sites activated' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( $text['sites'] ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $text['sites_note'] ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Valid until' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( $text['ends'] ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $text['ends_note'] ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Activity' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $summary['period'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note">
				<?php if ( '' !== $text['growth'] ) : ?>
					<span class="smliser-app-overview_trend<?php echo '' !== $trend ? ' is-' . escAttr( $trend ) : ''; ?>"><?php echo escHtml( $text['growth'] ); ?></span>
				<?php endif; ?>
				<?php smliser_esc_html_e( 'Log entries in the last 30 days' ); ?>
			</span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Last verified' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( $summary['last_verified'] > 0 ? $ago( $summary['last_verified'] ) : smliser__( 'Never' ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $summary['last_verified'] > 0 ? smliser_format_datetime( $summary['last_verified'] ) : smliser__( 'No verification in the log' ) ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Clients' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $summary['clients'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php smliser_esc_html_e( 'Distinct IP addresses in the last 30 days' ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Log entries' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $summary['total'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $text['kept'] ); ?></span>
		</div>
	</section>

	<div class="smliser-app-overview_grid">
		<div class="smliser-app-overview_main">
			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-recent-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-recent-title"><?php smliser_esc_html_e( 'Recent activity' ); ?></h2>
					<span class="smliser-app-overview_panel-links">
						<a href="<?php echo escUrl( $links['logs'] ); ?>"><?php echo escHtml( $summary['total'] > 0 ? $text['all_entries'] : smliser__( 'Activity log' ) ); ?></a>
					</span>
				</header>

				<?php if ( [] === $summary['recent'] ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'Nothing has been logged for this license yet. Activations, verifications and site removals show here.' ); ?></p>
				<?php else : ?>
					<ol class="smliser-app-activity" role="list">
						<?php foreach ( $summary['recent'] as $entry ) : ?>
							<li class="smliser-app-activity_item">
								<span class="smliser-app-activity_what">
									<span class="smliser-pill smliser-pill--<?php echo escAttr( LicenseLogQuery::event_tone( $entry['event_type'] ) ); ?>"><?php echo escHtml( LicenseLogQuery::event_label( $entry['event_type'] ) ); ?></span>
									<?php echo $site( $entry['website'] ); // phpcs:ignore -- escaped in $site. ?>
									<?php if ( '' !== $entry['comment'] ) : ?>
										<span class="smliser-license-overview_comment"><?php echo escHtml( $entry['comment'] ); ?></span>
									<?php endif; ?>
								</span>
								<span class="smliser-app-activity_meta">
									<?php if ( '' !== $entry['ip_address'] ) : ?>
										<span class="smliser-app-overview_muted"><?php echo escHtml( $entry['ip_address'] ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== $entry['user_agent'] ) : ?>
										<span class="smliser-app-overview_muted smliser-license-overview_agent" title="<?php echo escAttr( $entry['user_agent'] ); ?>"><?php echo escHtml( $entry['user_agent'] ); ?></span>
									<?php endif; ?>
								</span>
								<span class="smliser-app-activity_when"><?php echo $when( $entry['created_at'] ); // phpcs:ignore -- escaped in $when. ?></span>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-events-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-events-title"><?php smliser_esc_html_e( 'Activity by kind' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Last 30 days' ); ?></span>
				</header>

				<?php if ( [] === $summary['events'] ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'No activity for this license in the last 30 days.' ); ?></p>
				<?php else : ?>
					<ul class="smliser-app-overview_bars">
						<?php foreach ( $summary['events'] as $event => $count ) : ?>
							<?php $share = $count / $events_total * 100; ?>
							<li>
								<a class="smliser-app-overview_bar-label" href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'logs', [ 'license_id' => $license_id, 'event' => (string) $event ] )->url() ); ?>"><?php echo escHtml( LicenseLogQuery::event_label( (string) $event ) ); ?></a>
								<span class="smliser-app-overview_bar" aria-hidden="true"><span style="width: <?php echo escAttr( number_format( $share, 2, '.', '' ) ); ?>%"></span></span>
								<span class="smliser-app-overview_bar-value">
									<?php echo escHtml( Format::number( $count ) ); ?>
									<span class="smliser-app-overview_muted"><?php echo escHtml( Format::number( $share, 0 ) . '%' ); ?></span>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-sites-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-sites-title"><?php smliser_esc_html_e( 'Activated sites' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php echo escHtml( $text['sites_head'] ); ?></span>
				</header>

				<?php if ( [] === $activations ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'No site has activated this license.' ); ?></p>
				<?php else : ?>
					<table class="smliser-app-overview_table smliser-all-license-domains">
						<thead>
							<tr>
								<th scope="col"><?php smliser_esc_html_e( 'Site' ); ?></th>
								<th scope="col"><?php smliser_esc_html_e( 'Activated' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Actions' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $activations as $activation ) : ?>
								<tr data-domain-value="<?php echo escAttr( $activation->get_host() ); ?>">
									<td>
										<?php echo $site( '' !== $activation->get_origin() ? $activation->get_origin() : $activation->get_host() ); // phpcs:ignore -- escaped in $site. ?>
									</td>
									<td><?php echo $when( $activation->get_activated_at() ); // phpcs:ignore -- escaped in $when. ?></td>
									<td class="smliser-license-overview_row-actions">
										<?php /* translators: %s: site host name. */ ?>
										<button type="button" class="smliser-btn smliser-btn-ghost smliser-btn-sm remove" aria-label="<?php echo escAttr( sprintf( smliser__( 'Remove %s from the license' ), $activation->get_host() ) ); ?>">
											<i class="ti ti-trash" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Remove' ); ?>
										</button>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>
		</div>

		<aside class="smliser-app-overview_aside">
			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-checks-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-checks-title"><?php smliser_esc_html_e( 'Checks' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Whether this license can be used now' ); ?></span>
				</header>

				<?php if ( [] === $alerts ) : ?>
					<p class="smliser-license-overview_ok"><i class="ti ti-circle-check" aria-hidden="true"></i> <?php smliser_esc_html_e( 'No problems found.' ); ?></p>
				<?php else : ?>
					<ul class="smliser-license-overview_alerts" role="list">
						<?php foreach ( $alerts as $alert ) : ?>
							<li class="smliser-license-overview_alert is-<?php echo escAttr( $alert['type'] ); ?>">
								<i class="ti <?php echo 'error' === $alert['type'] ? 'ti-alert-octagon' : 'ti-alert-triangle'; ?>" aria-hidden="true"></i>
								<span><?php echo escHtml( $alert['message'] ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-key-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-key-title"><?php smliser_esc_html_e( 'Key and service' ); ?></h2>
				</header>

				<div class="smliser-license-overview_key">
					<span class="smliser-license-overview_key-label"><?php smliser_esc_html_e( 'License key' ); ?></span>
					<div class="smliser-license-obfuscation">
								<div class="smliser-license-obfuscation_data">
									<span class="smliser-license-input">
										<input type="text" value="<?php echo escAttr( (string) $license->get_license_key() ); ?>" readonly class="smliser-license-text" aria-label="<?php smliser_esc_attr_e( 'License key' ); ?>">
										<span class="ti ti-copy copy-key smliser-tooltip" title="<?php smliser_esc_attr_e( 'Copy license key' ); ?>"></span>
									</span>
									<span class="smliser-obfuscated-license-text"><?php echo escHtml( $license->get_partial_key() ); ?></span>
								</div>
								<input type="checkbox" class="smliser-licence-key-visibility-toggle smliser-tooltip" title="<?php smliser_esc_attr_e( 'Toggle visibility' ); ?>" aria-label="<?php smliser_esc_attr_e( 'Show the license key' ); ?>">
							</div>
				</div>

				<dl class="smliser-app-overview_facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Service ID' ); ?></dt>
						<dd>
							<code><?php echo escHtml( (string) $license->get_service_id() ); ?></code>
							<button type="button" class="smliser-btn smliser-btn-ghost smliser-btn-sm smliser-click-to-copy" data-copy-value="<?php echo escAttr( (string) $license->get_service_id() ); ?>" aria-label="<?php smliser_esc_attr_e( 'Copy the service ID' ); ?>">
								<i class="ti ti-copy" aria-hidden="true"></i>
							</button>
						</dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Public document URL' ); ?></dt>
						<dd>
							<button type="button" class="smliser-btn smliser-btn-ghost smliser-btn-sm smliser-click-to-copy" data-copy-value="<?php echo escAttr( $links['public_document'] ); ?>" title="<?php echo escAttr( $links['public_document'] ); ?>">
								<i class="ti ti-copy" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Copy' ); ?>
							</button>
						</dd>
					</div>
				</dl>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-app-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-app-title"><?php smliser_esc_html_e( 'Licensed app' ); ?></h2>
					<?php if ( '' !== $links['app'] ) : ?>
						<span class="smliser-app-overview_panel-links">
							<a href="<?php echo escUrl( $links['app'] ); ?>"><?php smliser_esc_html_e( 'Open app' ); ?></a>
						</span>
					<?php endif; ?>
				</header>

				<?php if ( null === $licensed_app ) : ?>
					<p class="smliser-app-overview_empty">
						<?php if ( '' !== $license->get_app_prop() ) : ?>
							<?php /* translators: %s: app type and slug, such as wpplugin/my-plugin. */ ?>
							<?php echo escHtml( sprintf( smliser__( 'The app this license names (%s) no longer exists.' ), $license->get_app_prop() ) ); ?>
						<?php else : ?>
							<?php smliser_esc_html_e( 'This license is not issued to an app, so it cannot be activated.' ); ?>
						<?php endif; ?>
					</p>
				<?php else : ?>
					<dl class="smliser-app-overview_facts">
						<div>
							<dt><?php smliser_esc_html_e( 'Name' ); ?></dt>
							<dd><a href="<?php echo escUrl( $links['app'] ); ?>"><?php echo escHtml( $licensed_app->get_name() ); ?></a></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Type' ); ?></dt>
							<dd><?php echo escHtml( $type_label ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Slug' ); ?></dt>
							<dd><code><?php echo escHtml( $licensed_app->get_slug() ); ?></code></dd>
						</div>
						<?php if ( '' !== $licensed_app->get_version() ) : ?>
							<div>
								<dt><?php smliser_esc_html_e( 'Version' ); ?></dt>
								<dd><?php echo escHtml( $licensed_app->get_version() ); ?></dd>
							</div>
						<?php endif; ?>
					</dl>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-record-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="license-record-title"><?php smliser_esc_html_e( 'Record' ); ?></h2>
				</header>

				<dl class="smliser-app-overview_facts">
					<div>
						<dt><?php smliser_esc_html_e( 'License ID' ); ?></dt>
						<dd>#<?php echo escHtml( (string) $license_id ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Licensee' ); ?></dt>
						<dd><?php echo '' !== $licensee ? escHtml( $licensee ) : '<span class="smliser-app-overview_muted">' . smliser_esc_html__( 'None' ) . '</span>'; ?></dd>
					</div>
					<?php if ( '' !== $license->get_licensee_email() ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Email' ); ?></dt>
							<dd><a href="mailto:<?php echo escAttr( $license->get_licensee_email() ); ?>"><?php echo escHtml( $license->get_licensee_email() ); ?></a></dd>
						</div>
					<?php endif; ?>
					<div>
						<dt><?php smliser_esc_html_e( 'Status' ); ?></dt>
						<dd><?php echo escHtml( License::get_status_label( $status ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Starts' ); ?></dt>
						<dd><?php echo $when( $license->get_start_date() ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Ends' ); ?></dt>
						<dd><?php echo null === $end ? smliser_esc_html__( 'Never (lifetime)' ) : $when( $end ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Sites allowed' ); ?></dt>
						<dd><?php echo escHtml( $max_sites < 0 ? smliser__( 'Unlimited' ) : Format::number( $max_sites ) ); ?></dd>
					</div>
					<?php if ( '' !== $license->get_provider_id() ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Sold through' ); ?></dt>
							<dd><?php echo escHtml( $license->get_provider_id() ); ?> <code><?php echo escHtml( $license->get_external_ref() ); ?></code></dd>
						</div>
					<?php endif; ?>
					<div>
						<dt><?php smliser_esc_html_e( 'Created' ); ?></dt>
						<dd><?php echo $when( $license->get_created_at() ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Last modified' ); ?></dt>
						<dd><?php echo $when( $license->get_updated_at() ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
				</dl>
			</section>

			<a href="#" id="smliser-license-delete-button" class="smliser-btn smliser-btn-ghost smliser-app-overview_trash" role="button">
				<i class="ti ti-trash" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Delete license' ); ?>
			</a>
		</aside>
	</div>
</div>
<?php $this->slot( 'admin.contents.license.view.after-content', $data ); ?>
