<?php
/**
 * Admin license activity log: every license's activations, verifications
 * and site removals, filtered, sorted and paged.
 *
 * Laid out like the admin app page (repository/view.php).
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 *
 * @var array $filters See \SmartLicenseServer\Admin\LicenseLogQuery::filters().
 * @var array $result  See \SmartLicenseServer\Admin\LicenseLogQuery::query().
 * @var \SmartLicenseServer\Monetization\License|null $license The license the log is narrowed to.
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var \SmartLicenseServer\Core\URL $base_url
 * @var int $log_duration How many days license logs are kept.
 */

use SmartLicenseServer\Admin\LicenseLogQuery;
use SmartLicenseServer\Utils\Format;

defined( 'SMLISER_ROOT' ) || exit;

$defaults = LicenseLogQuery::filters( [] );
$this->slot( 'admin.contents.license.logs.before-content', $data );
$items    = $result['items'];
$total    = (int) $result['pagination']['total'];
$filtered = '' !== $filters['event'] || '' !== $filters['search'] || '' !== $filters['from'] || '' !== $filters['to'] || $filters['license_id'] > 0;

/**
 * The log's URL with the current filters, changed by $changes. Values equal
 * to the defaults are left out, and any change but paging starts at page 1.
 *
 * @param array<string, int|string> $changes
 * @return string
 */
$link = static function ( array $changes = [] ) use ( $filters, $defaults, $base_url ) : string {
	if ( ! array_key_exists( 'page', $changes ) ) {
		$changes['page'] = 1;
	}

	$query = [];

	foreach ( array_merge( $filters, $changes ) as $key => $value ) {
		if ( $value === $defaults[ $key ] ) {
			continue;
		}

		$query[ 'page' === $key ? 'paged' : $key ] = $value;
	}

	return $base_url->add_query_params( $query )->url();
};

$columns = [
	'created_at' => smliser__( 'Date' ),
	'event_type' => smliser__( 'Event' ),
	'license_id' => smliser__( 'License' ),
	'website'    => smliser__( 'Website' ),
	'ip_address' => smliser__( 'IP address' ),
	'duration'   => smliser__( 'Duration' ),
];

/**
 * A sortable column header: the first click sorts the way the column is
 * most useful (newest, slowest, A to Z), the next reverses it.
 *
 * @param string $column
 * @param string $label
 * @return string HTML.
 */
$sort_header = static function ( string $column, string $label ) use ( $filters, $link ) : string {
	$current = $column === $filters['orderby'];
	$first   = in_array( $column, [ 'created_at', 'duration' ], true ) ? 'desc' : 'asc';
	$next    = $current ? ( 'asc' === $filters['order'] ? 'desc' : 'asc' ) : $first;
	$icon    = $current ? ( 'asc' === $filters['order'] ? 'ti-sort-ascending' : 'ti-sort-descending' ) : 'ti-arrows-sort';
	$sort    = $current ? ( 'asc' === $filters['order'] ? 'ascending' : 'descending' ) : 'none';

	return sprintf(
		'<th scope="col" aria-sort="%1$s"><a class="smliser-sort-link%2$s" href="%3$s">%4$s <i class="ti %5$s" aria-hidden="true"></i></a></th>',
		escAttr( $sort ),
		$current ? ' is-sorted' : '',
		escUrl( $link( [ 'orderby' => $column, 'order' => $next ] ) ),
		escHtml( $label ),
		escAttr( $icon )
	);
};

/**
 * How long a request took, in milliseconds or seconds.
 *
 * @param float $duration Seconds.
 * @return string
 */
$seconds = static function ( float $duration ) : string {
	if ( $duration < 1 ) {
		/* translators: %s: duration in milliseconds. */
		return sprintf( smliser__( '%s ms' ), Format::number( $duration * 1000 ) );
	}

	/* translators: %s: duration in seconds. */
	return sprintf( smliser__( '%s s' ), Format::number( $duration, 2 ) );
};

$title = null !== $license
	/* translators: %d: license ID. */
	? sprintf( smliser__( 'Activity of license #%d' ), $filters['license_id'] )
	: smliser__( 'License activity' );

/* translators: %s: number of log entries. */
$found = sprintf( smliser_n( '%s entry', '%s entries', $total ), Format::number( $total ) );
?>
<div class="smliser-admin-page smliser-app-overview smliser-license-log">
	<?php smliser_print_admin_content_header( $page_handler->get_menu_args( $request ) ); ?>

	<header class="smliser-app-overview_head">
		<div class="smliser-app-overview_identity">
			<span class="smliser-app-overview_icon"><i class="ti ti-logs" aria-hidden="true"></i></span>
			<div>
				<h1 class="smliser-page-title"><?php echo escHtml( $title ); ?></h1>
				<p class="smliser-app-overview_subtitle">
					<span class="smliser-pill"><?php echo escHtml( $found ); ?></span>
					<?php if ( null !== $license && '' !== $license->get_licensee_fullname() ) : ?>
						<span class="smliser-pill"><?php echo escHtml( $license->get_licensee_fullname() ); ?></span>
					<?php endif; ?>
					<span class="smliser-app-overview_muted">
						<?php /* translators: %d: number of days logs are kept. */ ?>
						<?php echo escHtml( sprintf( smliser_n( 'Entries older than %d day are deleted automatically.', 'Entries older than %d days are deleted automatically.', $log_duration ), $log_duration ) ); ?>
					</span>
				</p>
			</div>
		</div>

		<div class="smliser-app-overview_actions">
			<?php if ( null !== $license ) : ?>
				<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'view', [ 'id' => $filters['license_id'] ] )->url() ); ?>">
					<i class="ti ti-license" aria-hidden="true"></i> <?php smliser_esc_html_e( 'View license' ); ?>
				</a>
				<a class="smliser-btn smliser-btn-ghost" href="<?php echo escUrl( $link( [ 'license_id' => 0 ] ) ); ?>">
					<?php smliser_esc_html_e( 'All licenses' ); ?>
				</a>
			<?php endif; ?>
		</div>
	</header>

	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-log-filters-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="license-log-filters-title"><?php smliser_esc_html_e( 'Filters' ); ?></h2>
			<?php if ( $filtered ) : ?>
				<span class="smliser-app-overview_panel-links">
					<a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a>
				</span>
			<?php endif; ?>
		</header>

		<form class="smliser-log-filters" method="get" action="<?php echo escUrl( $base_url->url() ); ?>" role="search">
			<?php foreach ( $base_url->get_query_params() as $name => $value ) : ?>
				<?php if ( is_scalar( $value ) ) : ?>
					<input type="hidden" name="<?php echo escAttr( (string) $name ); ?>" value="<?php echo escAttr( (string) $value ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
			<input type="hidden" name="orderby" value="<?php echo escAttr( $filters['orderby'] ); ?>">
			<input type="hidden" name="order" value="<?php echo escAttr( $filters['order'] ); ?>">

			<label class="smliser-log-filters_field smliser-log-filters_field--wide">
				<span><?php smliser_esc_html_e( 'Search' ); ?></span>
				<input type="search" name="search" value="<?php echo escAttr( $filters['search'] ); ?>" maxlength="200" placeholder="<?php smliser_esc_attr_e( 'Website, IP address, user agent or comment' ); ?>">
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'License ID' ); ?></span>
				<input type="number" name="license_id" min="1" step="1" inputmode="numeric" value="<?php echo $filters['license_id'] > 0 ? escAttr( (string) $filters['license_id'] ) : ''; ?>">
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Event' ); ?></span>
				<select name="event">
					<option value=""><?php smliser_esc_html_e( 'All events' ); ?></option>
					<?php
					$event_options = LicenseLogQuery::event_labels();
foreach ( array_keys( $result['events'] ) as $event ) {
	$event_options[ (string) $event ] ??= LicenseLogQuery::event_label( (string) $event );
}
if ( '' !== $filters['event'] ) {
	$event_options[ $filters['event'] ] ??= LicenseLogQuery::event_label( $filters['event'] );
}
?>
					<?php foreach ( $event_options as $event => $label ) : ?>
						<option value="<?php echo escAttr( (string) $event ); ?>" <?php echo (string) $event === $filters['event'] ? 'selected' : ''; ?>>
							<?php echo escHtml( $label ); ?> (<?php echo escHtml( Format::number( $result['events'][ $event ] ?? 0 ) ); ?>)
						</option>
					<?php endforeach; ?>
				</select>
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'From' ); ?></span>
				<input type="date" name="from" value="<?php echo escAttr( $filters['from'] ); ?>">
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'To' ); ?></span>
				<input type="date" name="to" value="<?php echo escAttr( $filters['to'] ); ?>">
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Per page' ); ?></span>
				<select name="limit">
					<?php foreach ( LicenseLogQuery::LIMITS as $limit ) : ?>
						<option value="<?php echo escAttr( (string) $limit ); ?>" <?php echo $limit === $filters['limit'] ? 'selected' : ''; ?>><?php echo escHtml( Format::number( $limit ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>

			<div class="smliser-log-filters_submit">
				<button type="submit" class="smliser-btn smliser-btn-primary"><i class="ti ti-filter" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Apply' ); ?></button>
			</div>
		</form>

		<?php if ( [] !== $result['events'] ) : ?>
			<nav class="smliser-template-filter smliser-log-filters_events" aria-label="<?php smliser_esc_attr_e( 'Filter by event' ); ?>">
				<a class="smliser-filter-btn<?php echo '' === $filters['event'] ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'event' => '' ] ) ); ?>"<?php echo '' === $filters['event'] ? ' aria-current="page"' : ''; ?>>
					<?php smliser_esc_html_e( 'All' ); ?>
					<span class="smliser-filter-count"><?php echo escHtml( Format::number( array_sum( $result['events'] ) ) ); ?></span>
				</a>
				<?php foreach ( $result['events'] as $event => $count ) : ?>
					<?php $active = (string) $event === $filters['event']; ?>
					<a class="smliser-filter-btn<?php echo $active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'event' => (string) $event ] ) ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
						<?php echo escHtml( LicenseLogQuery::event_label( (string) $event ) ); ?>
						<span class="smliser-filter-count"><?php echo escHtml( Format::number( $count ) ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
		<?php endif; ?>
	</section>

	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="license-log-entries-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="license-log-entries-title"><?php smliser_esc_html_e( 'Entries' ); ?></h2>
			<span class="smliser-app-overview_muted"><?php echo escHtml( $found ); ?></span>
		</header>

		<?php if ( [] === $items ) : ?>
			<p class="smliser-app-overview_empty">
				<?php if ( $filtered ) : ?>
					<?php smliser_esc_html_e( 'No log entries match these filters.' ); ?>
					<a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a>
				<?php else : ?>
					<?php smliser_esc_html_e( 'License activations, verifications and site removals will appear here.' ); ?>
				<?php endif; ?>
			</p>
		<?php else : ?>
			<div class="smliser-license-log_scroll">
				<table class="smliser-app-overview_table smliser-license-log_table">
					<thead>
						<tr>
							<?php
		foreach ( $columns as $column => $label ) {
			echo $sort_header( $column, $label ); // phpcs:ignore -- escaped in $sort_header.
		}
			?>
							<th scope="col"><?php smliser_esc_html_e( 'Details' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $entry ) : ?>
							<tr>
								<td class="smliser-license-log_date">
									<time datetime="<?php echo escAttr( gmdate( 'c', $entry['created_at'] ) ); ?>"><?php echo escHtml( smliser_format_datetime( $entry['created_at'] ) ); ?></time>
								</td>
								<td>
									<span class="smliser-pill smliser-pill--<?php echo escAttr( LicenseLogQuery::event_tone( $entry['event_type'] ) ); ?>"><?php echo escHtml( LicenseLogQuery::event_label( $entry['event_type'] ) ); ?></span>
								</td>
								<td>
									<?php if ( $entry['license_id'] > 0 ) : ?>
										<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'view', [ 'id' => $entry['license_id'] ] )->url() ); ?>">#<?php echo escHtml( (string) $entry['license_id'] ); ?></a>
										<?php if ( $entry['license_id'] !== $filters['license_id'] ) : ?>
											<?php /* translators: %d: license ID. */ ?>
											<a class="smliser-license-log_narrow" href="<?php echo escUrl( $link( [ 'license_id' => $entry['license_id'] ] ) ); ?>" title="<?php echo escAttr( sprintf( smliser__( 'Only show license #%d' ), $entry['license_id'] ) ); ?>">
												<i class="ti ti-filter" aria-hidden="true"></i>
												<?php /* translators: %d: license ID. */ ?>
												<span class="screen-reader-text"><?php echo escHtml( sprintf( smliser__( 'Only show license #%d' ), $entry['license_id'] ) ); ?></span>
											</a>
										<?php endif; ?>
									<?php else : ?>
										<span class="smliser-app-overview_muted">—</span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( '' === $entry['website'] ) : ?>
										<span class="smliser-app-overview_muted">—</span>
									<?php else : ?>
										<?php echo escHtml( smliser_url_origin( $entry['website'] ) ); ?>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( '' === $entry['ip_address'] ) : ?>
										<span class="smliser-app-overview_muted">—</span>
									<?php else : ?>
										<code><?php echo escHtml( $entry['ip_address'] ); ?></code>
									<?php endif; ?>
								</td>
								<td class="smliser-license-log_num">
									<?php echo null === $entry['duration'] ? '<span class="smliser-app-overview_muted">—</span>' : escHtml( $seconds( $entry['duration'] ) ); ?>
								</td>
								<td class="smliser-license-log_details">
									<?php if ( '' !== $entry['comment'] ) : ?>
										<span><?php echo escHtml( $entry['comment'] ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== $entry['user_agent'] ) : ?>
										<span class="smliser-app-overview_muted" title="<?php echo escAttr( $entry['user_agent'] ); ?>"><?php echo escHtml( $entry['user_agent'] ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>

	<?php if ( $total > 0 ) : ?>
		<div class="smliser-license-log_pages">
			<?php smliser_render_pagination( $result['pagination'] ); ?>
		</div>
	<?php endif; ?>
</div>
<?php $this->slot( 'admin.contents.license.logs.after-content', $data ); ?>
