<?php
/**
 * Admin hosted app page: what an administrator reads about one app.
 *
 * Traffic (downloads, client access, active installs, growth), licenses and
 * monetization, the stored package and artifacts, and the app's record.
 * How the app looks to the public (screenshots, changelog, installation)
 * is on its repository page, linked from here.
 *
 * Every app type shares this page, unless the type registers its own
 * (RepositoryPage::render_app_template()).
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 *
 * @var \SmartLicenseServer\HostedApps\AbstractHostedApp $app
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\RepositoryPage $repo_page
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var string $type_label
 * @var array $overview See \SmartLicenseServer\Admin\AppOverview::for_app().
 * @var array<string, string> $links repository, download, edit, artifacts, files, monetization,
 *     health, review_approve, review_reject, review_delete.
 * @var array{label: string, icon: string, class: string, args: array}|null $status_action Trash or restore.
 * @var array $chart The 30-day timeline, as admin-repository.js draws it.
 * @var int $package_size Bytes.
 * @var array $activity Newest entries of the app's activity log, see \SmartLicenseServer\HostedApps\AppActivityLog::entries().
 */

use SmartLicenseServer\Admin\AppOverview;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\AppActivityLog;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Utils\Format;

defined( 'SMLISER_ROOT' ) || exit;

$traffic      = $overview['traffic'];
$this->slot( 'admin.contents.repository.view.before-content', $data );
$downloads    = $traffic['downloads'];
$access       = $traffic['access'];
$licenses     = $overview['licenses'];
$monetization = $overview['monetization'];
$artifacts    = $overview['artifacts'];
$reviews      = $overview['reviews'];
$dates        = $overview['dates'];

$review_tones = [
	'approved' => 'success',
	'pending'  => 'warning',
	'rejected' => 'danger',
];

/**
 * A hidden review field of a moderation form.
 */
$review_hidden = static function ( array $review ) : void {
	printf( '<input type="hidden" name="review_id" value="%d">', (int) $review['id'] );
};

$status_tones = [
	AbstractHostedApp::STATUS_ACTIVE    => 'success',
	AbstractHostedApp::STATUS_SUSPENDED => 'warning',
	AbstractHostedApp::STATUS_TRASH     => 'danger',
];

/**
 * A growth percentage as a signed figure, and its tone.
 *
 * @param float $growth
 * @return array{0: string, 1: string}
 */
$growth = static function ( float $growth ) : array {
	if ( 0.0 === round( $growth, 1 ) ) {
		return [ '0%', '' ];
	}

	return [ ( $growth > 0 ? '+' : '−' ) . Format::number( abs( $growth ), 1 ) . '%', $growth > 0 ? 'up' : 'down' ];
};

/**
 * A moment as a date and how long ago it was.
 *
 * @param \DateTimeInterface|int $moment
 * @return string HTML.
 */
$when = static function ( \DateTimeInterface|int $moment ) : string {
	$timestamp = $moment instanceof \DateTimeInterface ? $moment->getTimestamp() : $moment;

	if ( $timestamp <= 0 ) {
		return '<span class="smliser-app-overview_muted">' . smliser_esc_html__( 'Never' ) . '</span>';
	}

	return sprintf(
		'<time datetime="%1$s" title="%2$s">%2$s</time> <span class="smliser-app-overview_muted">%3$s</span>',
		escAttr( gmdate( 'c', $timestamp ) ),
		escHtml( smliser_format_datetime( $timestamp ) ),
		escHtml( Format::time_ago( $timestamp ) )
	);
};

[ $download_growth, $download_trend ] = $growth( (float) $downloads['growth'] );
[ $access_growth, $access_trend ]     = $growth( (float) $access['growth'] );

$active_licenses = $licenses['statuses'][ License::STATUS_ACTIVE ] + $licenses['statuses'][ License::STATUS_LIFETIME ];
$license_info    = $app->get_license();
$owner           = $app->get_owner();
$author_url      = $app->get_author_profile()?->is_valid() ? $app->get_author_profile()->url() : '';
$support_url     = $app->get_support_url()?->is_valid() ? $app->get_support_url()->url() : '';
// Without its own homepage an app's is its repository page, linked above.
$homepage        = $app->get_homepage()->url();
$homepage        = $homepage === $links['repository'] ? '' : $homepage;
$public_download = $app->is_monetized() ? (string) $app->monetized_url_sample() : $app->get_download_url()->url();
$manifest        = $app->get_manifest();

unset( $manifest['name'], $manifest['slug'], $manifest['version'] );

// Only what the manifest says: empty entries are left out.
$manifest = array_filter( $manifest, static fn ( $value ) : bool => is_array( $value ) ? [] !== array_filter( $value ) : '' !== trim( (string) $value ) );

$traffic_rows   = [
	[ smliser__( 'Downloads' ), $downloads ],
	[ smliser__( 'Client access' ), $access ],
];
$unlisted       = $artifacts['count'] - count( $artifacts['recent'] );
$text           = [
	/* translators: %s: app version, such as 1.4.2. */
	'version'          => sprintf( smliser__( 'v%s' ), $app->get_version() ),
	/* translators: %s: number of downloads. */
	'downloads_period' => sprintf( smliser__( '%s in the last 30 days' ), Format::number( $downloads['period'] ) ),
	/* translators: %s: number of active licenses. */
	'active_licenses'  => sprintf( smliser__( '%s active' ), Format::number( $active_licenses ) ),
	/* translators: %s: number of artifacts not listed. */
	'more_artifacts'   => sprintf( smliser_n( 'and %s more artifact', 'and %s more artifacts', max( 0, $unlisted ) ), Format::number( $unlisted ) ),
];
?>
<div class="smliser-admin-page smliser-app-overview">
	<?php smliser_print_admin_content_header( $repo_page->get_menu_args( $request, $app ) ); ?>

	<header class="smliser-app-overview_head">
		<div class="smliser-app-overview_identity">
			<span class="smliser-app-overview_icon">
				<?php if ( '' !== (string) $app->get_icon() ) : ?>
					<img src="<?php echo escUrl( (string) $app->get_icon() ); ?>" alt="" width="48" height="48">
				<?php else : ?>
					<i class="ti ti-app-window" aria-hidden="true"></i>
				<?php endif; ?>
			</span>

			<div>
				<h1 class="smliser-page-title"><?php echo escHtml( $app->get_name() ); ?></h1>
				<p class="smliser-app-overview_subtitle">
					<span class="smliser-pill smliser-pill--<?php echo escAttr( $status_tones[ $app->get_status() ] ?? 'neutral' ); ?>"><?php echo escHtml( AbstractHostedApp::get_statuses()[ $app->get_status() ] ?? $app->get_status() ); ?></span>
					<span class="smliser-pill"><?php echo escHtml( $type_label ); ?></span>
					<?php if ( '' !== $app->get_version() ) : ?>
						<span class="smliser-pill"><?php echo escHtml( $text['version'] ); ?></span>
					<?php endif; ?>
					<code><?php echo escHtml( $app->get_slug() ); ?></code>
				</p>
			</div>
		</div>

		<div class="smliser-app-overview_actions">
			<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $links['repository'] ); ?>" target="_blank" rel="noopener">
				<i class="ti ti-external-link" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Repository page' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $links['download'] ); ?>">
				<i class="ti ti-download" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Download' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-primary" href="<?php echo escUrl( $links['edit'] ); ?>">
				<i class="ti ti-edit" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Edit' ); ?>
			</a>
		</div>
	</header>

	<section class="smliser-app-overview_kpis" aria-label="<?php smliser_esc_attr_e( 'Key figures' ); ?>">
		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Total downloads' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $downloads['total'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $text['downloads_period'] ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Download growth' ); ?></span>
			<strong class="smliser-app-overview_kpi-value smliser-app-overview_trend<?php echo '' !== $download_trend ? ' is-' . escAttr( $download_trend ) : ''; ?>"><?php echo escHtml( $download_growth ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php smliser_esc_html_e( 'Last 30 days against the 30 before' ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Active installs' ); ?></span>
			<strong class="smliser-app-overview_kpi-value">~<?php echo escHtml( Format::number( $access['active_installs'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php smliser_esc_html_e( 'Distinct clients in the last 30 days' ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Client access' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $access['period'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note">
				<span class="smliser-app-overview_trend<?php echo '' !== $access_trend ? ' is-' . escAttr( $access_trend ) : ''; ?>"><?php echo escHtml( $access_growth ); ?></span>
				<?php smliser_esc_html_e( 'in the last 30 days' ); ?>
			</span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Licenses' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $licenses['total'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $text['active_licenses'] ); ?></span>
		</div>

		<div class="smliser-app-overview_kpi">
			<span class="smliser-app-overview_kpi-label"><?php smliser_esc_html_e( 'Licensed sites' ); ?></span>
			<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $licenses['sites'] ) ); ?></strong>
			<span class="smliser-app-overview_kpi-note"><?php smliser_esc_html_e( 'Sites activated on its licenses' ); ?></span>
		</div>
	</section>

	<div class="smliser-app-overview_grid">
		<div class="smliser-app-overview_main">
			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-traffic-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-traffic-title"><?php smliser_esc_html_e( 'Traffic' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Last 30 days, by day (UTC)' ); ?></span>
				</header>

				<div class="smliser-app-overview_chart">
					<?php if ( 0 === $downloads['period'] && 0 === $access['period'] ) : ?>
						<div class="smliser-empty-state">
							<i class="ti ti-chart-bar-off" aria-hidden="true"></i>
							<strong><?php smliser_esc_html_e( 'No traffic in the last 30 days' ); ?></strong>
							<p><?php smliser_esc_html_e( 'Downloads and client requests show here as they come in.' ); ?></p>
						</div>
					<?php else : ?>
						<canvas class="smliser-app-mini-analytics" data-analytics="<?php echo escAttr( smliser_json_encode_attr( $chart ) ); ?>" aria-label="<?php smliser_esc_attr_e( 'Downloads and client access per day' ); ?>" role="img"></canvas>
					<?php endif; ?>
				</div>

				<table class="smliser-app-overview_table">
					<thead>
						<tr>
							<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Measure' ); ?></span></th>
							<th scope="col"><?php smliser_esc_html_e( 'Today' ); ?></th>
							<th scope="col"><?php smliser_esc_html_e( 'Average a day' ); ?></th>
							<th scope="col"><?php smliser_esc_html_e( 'Busiest day (past year)' ); ?></th>
							<th scope="col"><?php smliser_esc_html_e( 'All time' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $traffic_rows as [ $label, $row ] ) : ?>
							<tr>
								<th scope="row"><?php echo escHtml( $label ); ?></th>
								<td><?php echo escHtml( Format::number( $row['today'] ) ); ?></td>
								<td><?php echo escHtml( Format::number( $row['average'], 1 ) ); ?></td>
								<td>
									<?php if ( null === $row['peak'] ) : ?>
										<span class="smliser-app-overview_muted">—</span>
									<?php else : ?>
										<?php echo escHtml( Format::number( $row['peak']['count'] ) ); ?>
										<span class="smliser-app-overview_muted"><?php echo escHtml( smliser_format_date( $row['peak']['date'] ) ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo escHtml( Format::number( $row['total'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-reviews-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-reviews-title"><?php smliser_esc_html_e( 'Ratings and reviews' ); ?></h2>
					<span class="smliser-app-overview_muted">
						<?php if ( $reviews['summary']['pending'] > 0 ) : ?>
							<?php
							/* translators: %s: number of reviews waiting for approval. */
							echo escHtml( sprintf( smliser_n( '%s review is waiting for approval.', '%s reviews are waiting for approval.', (int) $reviews['summary']['pending'] ), Format::number( (int) $reviews['summary']['pending'] ) ) );
							?>
						<?php else : ?>
							<?php smliser_esc_html_e( 'Newest first, every status' ); ?>
						<?php endif; ?>
					</span>
				</header>

				<dl class="smliser-app-overview_facts smliser-app-overview_facts--row">
					<div>
						<dt><?php smliser_esc_html_e( 'Average rating' ); ?></dt>
						<dd>
							<?php if ( $reviews['summary']['total'] > 0 ) : ?>
								<strong><?php echo escHtml( number_format( (float) $reviews['summary']['average'], 1 ) ); ?></strong> / 5
								<?php
								$review_stars = '';
								$review_round = round( (float) $reviews['summary']['average'] * 2 ) / 2;
								$review_full  = (int) floor( $review_round );

								for ( $star = 1; $star <= 5; $star++ ) {
									$review_stars .= '<i class="ti ' . ( $star <= $review_full ? 'ti-star-filled' : ( $review_round - $review_full >= 0.5 && $star === $review_full + 1 ? 'ti-star-half-filled' : 'ti-star' ) ) . '" aria-hidden="true"></i>';
								}
								?>
								<span class="smliser-app-overview_muted smliser-app-overview_review-stars"><?php echo $review_stars; // phpcs:ignore -- built from fixed icon names. ?></span>
							<?php else : ?>
								<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'No approved reviews yet' ); ?></span>
							<?php endif; ?>
						</dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Published' ); ?></dt>
						<dd><?php echo escHtml( Format::number( (int) $reviews['summary']['total'] ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Pending' ); ?></dt>
						<dd><?php echo escHtml( Format::number( (int) $reviews['summary']['pending'] ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Replied' ); ?></dt>
						<dd><?php echo escHtml( Format::number( (int) $reviews['summary']['replied'] ) ); ?></dd>
					</div>
				</dl>

				<?php if ( [] === $reviews['items'] ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'No reviews yet.' ); ?></p>
				<?php else : ?>
					<table class="smliser-app-overview_table smliser-app-overview_reviews">
						<thead>
							<tr>
								<th scope="col"><?php smliser_esc_html_e( 'Review' ); ?></th>
								<th scope="col"><?php smliser_esc_html_e( 'Status' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Actions' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $reviews['items'] as $review ) : ?>
								<tr>
									<td>
										<strong><?php echo escHtml( $review['author'] ); ?></strong>
										<span class="smliser-app-overview_muted smliser-app-overview_review-stars" role="img" aria-label="<?php echo escAttr( sprintf( smliser__( '%d out of 5' ), (int) $review['rating'] ) ); ?>">
											<?php
											$review_item_stars = '';
								for ( $star = 1; $star <= 5; $star++ ) {
									$review_item_stars .= '<i class="ti ' . ( $star <= $review['rating'] ? 'ti-star-filled' : 'ti-star' ) . '" aria-hidden="true"></i>';
								}
								echo $review_item_stars; // phpcs:ignore -- built from fixed icon names.
								?>
										</span>
										<?php if ( '' !== $review['title'] ) : ?>
											<br><strong><?php echo escHtml( $review['title'] ); ?></strong>
										<?php endif; ?>
										<?php if ( '' !== $review['content'] ) : ?>
											<div class="smliser-app-overview_review-content"><?php echo $review['content']; // phpcs:ignore -- sanitized on submission (sanitize_editor), printed as HTML. ?></div>
										<?php endif; ?>
										<?php if ( '' !== $review['reply'] ) : ?>
											<div class="smliser-app-overview_review-reply">
												<?php smliser_esc_html_e( 'Owner reply:' ); ?> <?php echo escHtml( $review['reply'] ); // phpcs:ignore -- plain text, escaped on print. ?>
											</div>
										<?php endif; ?>
										<?php if ( null !== $review['created'] ) : ?>
											<span class="smliser-app-overview_muted"><?php echo $when( $review['created'] ); // phpcs:ignore -- escaped in $when. ?></span>
										<?php endif; ?>
									</td>
									<td>
										<span class="smliser-pill smliser-pill--<?php echo escAttr( $review_tones[ $review['status'] ] ?? 'neutral' ); ?>"><?php echo escHtml( $review['status_label'] ); ?></span>
									</td>
									<td class="smliser-app-overview_review-actions">
										<?php if ( 'pending' !== $review['status'] ) : ?>
											<form method="post" action="<?php echo escUrl( $links['review_approve'] ); ?>" data-smliser-form>
												<?php $review_hidden( $review ); ?>
												<button type="submit" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-circle-check" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Approve' ); ?></button>
											</form>
										<?php endif; ?>

										<?php if ( 'rejected' !== $review['status'] ) : ?>
											<form method="post" action="<?php echo escUrl( $links['review_reject'] ); ?>" data-smliser-form>
												<?php $review_hidden( $review ); ?>
												<button type="submit" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-circle-off" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Reject' ); ?></button>
											</form>
										<?php endif; ?>

										<form method="post" action="<?php echo escUrl( $links['review_delete'] ); ?>" data-smliser-form
											data-confirm="<?php smliser_esc_attr_e( 'Delete this review for good?' ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Delete' ); ?>" data-confirm-danger>
											<?php $review_hidden( $review ); ?>
											<button type="submit" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-trash" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Delete' ); ?></button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-access-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-access-title"><?php smliser_esc_html_e( 'Requests by kind' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Last 30 days' ); ?></span>
				</header>

				<?php if ( [] === $traffic['events'] ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'No requests for this app in the last 30 days.' ); ?></p>
				<?php else : ?>
					<?php $events_total = max( 1, array_sum( $traffic['events'] ) ); ?>
					<ul class="smliser-app-overview_bars">
						<?php foreach ( $traffic['events'] as $event => $count ) : ?>
							<?php $share = $count / $events_total * 100; ?>
							<li>
								<span class="smliser-app-overview_bar-label"><?php echo escHtml( AppOverview::event_label( (string) $event ) ); ?></span>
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

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-files-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-files-title"><?php smliser_esc_html_e( 'Package and artifacts' ); ?></h2>
					<span class="smliser-app-overview_panel-links">
						<a href="<?php echo escUrl( $links['artifacts'] ); ?>"><?php smliser_esc_html_e( 'Manage artifacts' ); ?></a>
						<a href="<?php echo escUrl( $links['files'] ); ?>"><?php smliser_esc_html_e( 'Browse storage' ); ?></a>
					</span>
				</header>

				<dl class="smliser-app-overview_facts smliser-app-overview_facts--row">
					<div>
						<dt><?php smliser_esc_html_e( 'Package' ); ?></dt>
						<dd><?php echo escHtml( null === $artifacts['package'] ? smliser__( 'None uploaded' ) : Format::bytes( $package_size ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Artifacts' ); ?></dt>
						<dd><?php echo escHtml( Format::number( $artifacts['count'] ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Stored in all' ); ?></dt>
						<dd><?php echo escHtml( Format::bytes( $artifacts['total_size'] ) ); ?></dd>
					</div>
				</dl>

				<?php if ( null === $artifacts['package'] && [] === $artifacts['recent'] ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'Nothing is stored for this app yet.' ); ?></p>
				<?php else : ?>
					<table class="smliser-app-overview_table">
						<thead>
							<tr>
								<th scope="col"><?php smliser_esc_html_e( 'File' ); ?></th>
								<th scope="col"><?php smliser_esc_html_e( 'Size' ); ?></th>
								<th scope="col"><?php smliser_esc_html_e( 'Uploaded' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( array_filter( [ $artifacts['package'], ...$artifacts['recent'] ] ) as $index => $file ) : ?>
								<tr>
									<td>
										<code><?php echo escHtml( $file['filename'] ); ?></code>
										<?php if ( 0 === $index && null !== $artifacts['package'] ) : ?>
											<span class="smliser-pill smliser-pill--accent"><?php smliser_esc_html_e( 'Package' ); ?></span>
										<?php endif; ?>
									</td>
									<td><?php echo escHtml( Format::bytes( $file['size'] ) ); ?></td>
									<td><?php echo $when( $file['mtime'] ); // phpcs:ignore -- escaped in $when. ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>

					<?php if ( $unlisted > 0 ) : ?>
						<p class="smliser-app-overview_more">
							<a href="<?php echo escUrl( $links['artifacts'] ); ?>"><?php echo escHtml( $text['more_artifacts'] ); ?></a>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-activity-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-activity-title"><?php smliser_esc_html_e( 'Activity' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Who changed this app, newest first' ); ?></span>
				</header>

				<?php if ( empty( $activity ) ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'No changes have been recorded for this app yet.' ); ?></p>
				<?php else : ?>
					<ol class="smliser-app-activity" role="list">
						<?php foreach ( $activity as $entry ) : ?>
							<?php
							$entry_actor = AppActivityLog::describe_actor( $entry );
							$entry_via   = AppActivityLog::describe_via( $entry );
							$entry_time  = strtotime( $entry['time'] ) ?: 0;
							?>
							<li class="smliser-app-activity_item">
								<span class="smliser-app-activity_what"><?php echo escHtml( AppActivityLog::describe( $entry ) ); ?></span>
								<span class="smliser-app-activity_meta">
									<strong><?php echo escHtml( $entry_actor['name'] ); ?></strong>
									<span class="smliser-app-overview_muted"><?php echo escHtml( '' !== $entry_via ? $entry_actor['kind'] . ' · ' . $entry_via : $entry_actor['kind'] ); ?></span>
									<?php if ( '' !== $entry['ip'] ) : ?>
										<span class="smliser-app-overview_muted"><?php echo escHtml( $entry['ip'] ); ?></span>
									<?php endif; ?>
								</span>
								<span class="smliser-app-activity_when"><?php echo $when( $entry_time ); // phpcs:ignore -- escaped by $when. ?></span>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</section>
		</div>

		<aside class="smliser-app-overview_aside">
			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-health-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-health-title"><?php smliser_esc_html_e( 'Health' ); ?></h2>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Problems found in the app\'s stored files' ); ?></span>
				</header>

				<div class="smliser-app-health" data-smliser-app-health data-button-class="smliser-btn smliser-btn-secondary" data-url="<?php echo escUrl( $links['health'] ); ?>">
					<noscript><p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'Turn on JavaScript to check this app\'s files.' ); ?></p></noscript>
				</div>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-licenses-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-licenses-title"><?php smliser_esc_html_e( 'Licenses and sales' ); ?></h2>
					<span class="smliser-app-overview_panel-links">
						<a href="<?php echo escUrl( $links['monetization'] ); ?>"><?php smliser_esc_html_e( 'Monetization' ); ?></a>
					</span>
				</header>

				<dl class="smliser-app-overview_facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Selling' ); ?></dt>
						<dd>
							<?php if ( $monetization['enabled'] ) : ?>
								<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'On' ); ?></span>
							<?php elseif ( $monetization['exists'] ) : ?>
								<span class="smliser-pill"><?php smliser_esc_html_e( 'Off' ); ?></span>
							<?php else : ?>
								<span class="smliser-pill"><?php smliser_esc_html_e( 'Not set up' ); ?></span>
							<?php endif; ?>
						</dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Pricing tiers' ); ?></dt>
						<dd><?php echo escHtml( Format::number( $monetization['tiers'] ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Licenses issued' ); ?></dt>
						<dd><?php echo escHtml( Format::number( $licenses['total'] ) ); ?></dd>
					</div>
					<?php foreach ( License::get_status_labels() as $status => $label ) : ?>
						<?php
						if ( 0 === $licenses['statuses'][ $status ] ) {
							continue;
						}
						?>
						<div class="smliser-app-overview_fact--sub">
							<dt><?php echo escHtml( $label ); ?></dt>
							<dd><?php echo escHtml( Format::number( $licenses['statuses'][ $status ] ) ); ?></dd>
						</div>
					<?php endforeach; ?>
					<div>
						<dt><?php smliser_esc_html_e( 'Sites activated' ); ?></dt>
						<dd><?php echo escHtml( Format::number( $licenses['sites'] ) ); ?></dd>
					</div>
				</dl>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-record-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="app-record-title"><?php smliser_esc_html_e( 'Record' ); ?></h2>
				</header>

				<dl class="smliser-app-overview_facts">
					<div>
						<dt><?php smliser_esc_html_e( 'App ID' ); ?></dt>
						<dd>#<?php echo escHtml( (string) $app->get_id() ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Created' ); ?></dt>
						<dd><?php echo $when( $dates['created'] ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Last modified' ); ?></dt>
						<dd><?php echo $when( $dates['updated'] ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Package uploaded' ); ?></dt>
						<dd><?php echo $when( $dates['released'] ); // phpcs:ignore -- escaped in $when. ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Owner' ); ?></dt>
						<dd><?php echo null === $owner ? '<span class="smliser-app-overview_muted">' . smliser_esc_html__( 'None' ) . '</span>' : escHtml( $owner->get_name() ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Author' ); ?></dt>
						<dd>
							<?php if ( '' !== $author_url ) : ?>
								<a href="<?php echo escUrl( $author_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo escHtml( $app->get_author() ); ?></a>
							<?php else : ?>
								<?php echo escHtml( $app->get_author() ); ?>
							<?php endif; ?>
						</dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'License' ); ?></dt>
						<dd>
							<?php if ( ! empty( $license_info['license_uri'] ) ) : ?>
								<a href="<?php echo escUrl( (string) $license_info['license_uri'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo escHtml( (string) ( $license_info['license'] ?? '' ) ); ?></a>
							<?php else : ?>
								<?php echo escHtml( (string) ( $license_info['license'] ?? '' ) ); ?>
							<?php endif; ?>
						</dd>
					</div>
					<?php if ( '' !== $homepage ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Homepage' ); ?></dt>
							<dd><a href="<?php echo escUrl( $homepage ); ?>" target="_blank" rel="noopener noreferrer"><?php echo escHtml( (string) parse_url( $homepage, PHP_URL_HOST ) ?: $homepage ); ?></a></dd>
						</div>
					<?php endif; ?>
					<?php if ( '' !== $support_url ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Support' ); ?></dt>
							<dd><a href="<?php echo escUrl( $support_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo escHtml( (string) parse_url( $support_url, PHP_URL_HOST ) ?: $support_url ); ?></a></dd>
						</div>
					<?php endif; ?>
					<div>
						<dt><?php smliser_esc_html_e( 'Public download URL' ); ?></dt>
						<dd>
							<button type="button" class="smliser-btn smliser-btn-ghost smliser-btn-sm smliser-click-to-copy" data-copy-value="<?php echo escAttr( $public_download ); ?>" title="<?php echo escAttr( $public_download ); ?>">
								<i class="ti ti-copy" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Copy' ); ?>
							</button>
						</dd>
					</div>
				</dl>
			</section>

			<?php if ( [] !== $manifest ) : ?>
				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="app-manifest-title">
					<header class="smliser-app-overview_panel-head">
						<h2 id="app-manifest-title"><?php smliser_esc_html_e( 'Manifest' ); ?></h2>
					</header>

					<dl class="smliser-app-overview_facts">
						<?php foreach ( $manifest as $key => $value ) : ?>
							<div>
								<dt><?php echo escHtml( Format::label( (string) $key ) ); ?></dt>
								<dd><?php echo escHtml( is_array( $value ) ? Format::implode_deep( $value ) : (string) $value ); ?></dd>
							</div>
						<?php endforeach; ?>
					</dl>
				</section>
			<?php endif; ?>

			<?php if ( null !== $status_action ) : ?>
				<a href="#" class="<?php echo escAttr( $status_action['class'] ); ?>" data-action-args="<?php echo escAttr( smliser_json_encode_attr( $status_action['args'] ) ); ?>">
					<i class="<?php echo escAttr( $status_action['icon'] ); ?>" aria-hidden="true"></i> <?php echo escHtml( $status_action['label'] ); ?>
				</a>
			<?php endif; ?>
		</aside>
	</div>
</div>
<?php $this->slot( 'admin.contents.repository.view.after-content', $data ); ?>
