<?php
/**
 * Admin reviews page: every app's reviews, filtered, paged and moderated.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 *
 * @var array $filters See \SmartLicenseServer\HostedApps\Reviews\AppReviewService::admin_filters().
 * @var array $result  See \SmartLicenseServer\HostedApps\Reviews\AppReviewService::admin_query().
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var \SmartLicenseServer\Admin\ContentHandlers\ReviewsPage $page_handler
 * @var \SmartLicenseServer\Core\URL $base_url
 * @var string $return_url The page to return to after moderating.
 * @var bool $can_moderate
 * @var array{approve: string, reject: string, delete: string} $actions
 */

use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\Reviews\AppReview;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Utils\Format;

defined( 'SMLISER_ROOT' ) || exit;

$this->slot( 'admin.contents.reviews.index.before-content', $data );

$defaults      = AppReviewService::admin_filters( [] );
$items         = $result['items'];
$pagination    = $result['pagination'];
$statuses      = $result['statuses'];
$total         = (int) $pagination['total'];
$status_labels = AppReview::status_labels();
$status_tones  = [
	AppReview::STATUS_APPROVED => 'success',
	AppReview::STATUS_PENDING  => 'warning',
	AppReview::STATUS_REJECTED => 'danger',
];
$filtered      = '' !== $filters['status'] || '' !== $filters['app_type'] || '' !== $filters['search'];

/**
 * The reviews page URL with the current filters, changed by $changes. Values
 * equal to the defaults are left out, and any change but paging starts at page 1.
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

$type_options = $result['app_types'];

if ( '' !== $filters['app_type'] && ! in_array( $filters['app_type'], $type_options, true ) ) {
	$type_options[] = $filters['app_type'];
}

/**
 * A review's created date as a time element.
 *
 * @param \DateTimeImmutable|null $moment
 * @return string HTML.
 */
$when = static function ( ?\DateTimeImmutable $moment ) : string {
	if ( null === $moment ) {
		return '<span class="smliser-app-overview_muted">—</span>';
	}

	return sprintf(
		'<time class="smliser-reviews-table_date" datetime="%1$s">%2$s</time>',
		escAttr( gmdate( 'c', $moment->getTimestamp() ) ),
		escHtml( smliser_format_datetime( $moment ) )
	);
};

/**
 * Hidden review fields of a moderation form.
 *
 * @param AppReview $review
 * @return void
 */
$review_hidden = static function ( AppReview $review ) use ( $return_url ) : void {
	printf( '<input type="hidden" name="review_id" value="%d">', $review->id );
	printf( '<input type="hidden" name="redirect" value="%s">', escAttr( $return_url ) );
};

/* translators: %s: number of reviews. */
$found = sprintf( smliser_n( '%s review', '%s reviews', $total ), Format::number( $total ) );
?>
<div class="smliser-admin-page smliser-app-overview smliser-list-overview smliser-reviews-overview">
	<?php smliser_print_admin_content_header( $page_handler->get_menu_args( $request ) ); ?>

	<header class="smliser-app-overview_head">
		<div class="smliser-app-overview_identity">
			<span class="smliser-app-overview_icon"><i class="ti ti-star" aria-hidden="true"></i></span>
			<div>
				<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Reviews' ); ?></h1>
				<p class="smliser-app-overview_subtitle">
					<span class="smliser-pill"><?php echo escHtml( $found ); ?></span>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Approve, reject or delete reviews from every app.' ); ?></span>
				</p>
			</div>
		</div>
	</header>

	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="reviews-filters-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="reviews-filters-title"><?php smliser_esc_html_e( 'Filters' ); ?></h2>
			<?php if ( $filtered ) : ?>
				<span class="smliser-app-overview_panel-links">
					<a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a>
				</span>
			<?php endif; ?>
		</header>

		<form class="smliser-log-filters" method="get" action="<?php echo escUrl( $base_url->url() ); ?>" role="search">
			<?php if ( '' !== $filters['status'] ) : ?>
				<input type="hidden" name="status" value="<?php echo escAttr( $filters['status'] ); ?>">
			<?php endif; ?>

			<label class="smliser-log-filters_field smliser-log-filters_field--wide">
				<span><?php smliser_esc_html_e( 'Search' ); ?></span>
				<input type="search" name="search" value="<?php echo escAttr( $filters['search'] ); ?>" maxlength="200" placeholder="<?php smliser_esc_attr_e( 'Author, title or review text' ); ?>">
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'App type' ); ?></span>
				<select name="app_type">
					<option value=""><?php smliser_esc_html_e( 'All app types' ); ?></option>
					<?php foreach ( $type_options as $type ) : ?>
						<option value="<?php echo escAttr( $type ); ?>" <?php echo $type === $filters['app_type'] ? 'selected' : ''; ?>>
							<?php echo escHtml( HostedAppsRegistry::instance()->get_app_type_label( $type, true ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</label>

			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Per page' ); ?></span>
				<select name="limit">
					<?php foreach ( AppReviewService::ADMIN_LIMITS as $limit ) : ?>
						<option value="<?php echo escAttr( (string) $limit ); ?>" <?php echo $limit === $filters['limit'] ? 'selected' : ''; ?>><?php echo escHtml( Format::number( $limit ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>

			<div class="smliser-log-filters_submit">
				<button type="submit" class="smliser-btn smliser-btn-primary"><i class="ti ti-filter" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Apply' ); ?></button>
			</div>
		</form>

		<nav class="smliser-template-filter smliser-log-filters_events" aria-label="<?php smliser_esc_attr_e( 'Filter by status' ); ?>">
			<a class="smliser-filter-btn<?php echo '' === $filters['status'] ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'status' => '' ] ) ); ?>"<?php echo '' === $filters['status'] ? ' aria-current="page"' : ''; ?>>
				<?php smliser_esc_html_e( 'All' ); ?>
				<span class="smliser-filter-count"><?php echo escHtml( Format::number( (int) $statuses['all'] ) ); ?></span>
			</a>
			<?php foreach ( $status_labels as $status => $label ) : ?>
				<?php $active = $status === $filters['status']; ?>
				<a class="smliser-filter-btn<?php echo $active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'status' => $status ] ) ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
					<?php echo escHtml( $label ); ?>
					<span class="smliser-filter-count"><?php echo escHtml( Format::number( (int) ( $statuses[ $status ] ?? 0 ) ) ); ?></span>
				</a>
			<?php endforeach; ?>
		</nav>
	</section>

	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="reviews-entries-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="reviews-entries-title"><?php smliser_esc_html_e( 'Reviews' ); ?></h2>
			<span class="smliser-app-overview_muted"><?php echo escHtml( $found ); ?></span>
		</header>

		<?php if ( [] === $items ) : ?>
			<p class="smliser-app-overview_empty">
				<?php if ( $filtered ) : ?>
					<?php smliser_esc_html_e( 'No reviews match these filters.' ); ?>
					<a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a>
				<?php else : ?>
					<?php smliser_esc_html_e( 'No reviews yet.' ); ?>
				<?php endif; ?>
			</p>
		<?php else : ?>
			<?php if ( $can_moderate && isset( $actions['bulk'] ) ) : ?>
				<form id="smliser-reviews-bulk" method="post" action="<?php echo escUrl( $actions['bulk'] ); ?>" data-smliser-form
					data-confirm="<?php smliser_esc_attr_e( 'Apply the selected action to the chosen reviews?' ); ?>"
					data-confirm-delete="<?php smliser_esc_attr_e( 'Delete the selected reviews for good? This cannot be undone.' ); ?>">
					<div class="notice" data-smliser-form-message hidden></div>
					<input type="hidden" name="redirect" value="<?php echo escAttr( $return_url ); ?>">
					<div class="smliser-actions-wrapper">
						<div class="smliser-bulk-actions">
							<select name="bulk_action" id="smliser-bulk-action" class="smliser-bulk-action-select" required>
								<option value=""><?php smliser_esc_html_e( 'Bulk Actions' ); ?></option>
								<option value="approved"><?php smliser_esc_html_e( 'Approve' ); ?></option>
								<option value="rejected"><?php smliser_esc_html_e( 'Reject' ); ?></option>
								<option value="delete"><?php smliser_esc_html_e( 'Delete' ); ?></option>
							</select>
							<button type="submit" class="button action smliser-bulk-action-button" data-smliser-needs-selection><?php smliser_esc_html_e( 'Apply' ); ?></button>
						</div>
					</div>
				</form>
			<?php endif; ?>
			<div class="smliser-reviews-table_scroll">
				<table class="smliser-app-overview_table smliser-reviews-table">
					<thead>
						<tr>
							<?php if ( $can_moderate ) : ?>
								<th scope="col"><input type="checkbox" id="smliser-select-all" aria-label="<?php smliser_esc_attr_e( 'Select all' ); ?>"></th>
							<?php endif; ?>
							<th scope="col"><?php smliser_esc_html_e( 'Review' ); ?></th>
							<th scope="col"><?php smliser_esc_html_e( 'App' ); ?></th>
							<th scope="col"><?php smliser_esc_html_e( 'Status' ); ?></th>
							<?php if ( $can_moderate ) : ?>
								<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Actions' ); ?></span></th>
							<?php endif; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<?php
							$review = $item['review'];
							$stars  = str_repeat( '★', $review->rating ) . str_repeat( '☆', AppReview::MAX_RATING - $review->rating );
							?>
							<tr>
								<?php if ( $can_moderate ) : ?>
									<td><input type="checkbox" class="smliser-checkbox" form="smliser-reviews-bulk" name="ids[]" value="<?php echo escAttr( (string) $review->id ); ?>" aria-label="<?php /* translators: %d: review ID. */ echo escAttr( sprintf( smliser__( 'Select review #%d' ), $review->id ) ); ?>"></td>
								<?php endif; ?>
								<td class="smliser-reviews-table_review">
									<div class="smliser-reviews-table_author">
										<strong><?php echo escHtml( $review->author_name ); ?></strong>
										<span class="smliser-app-overview_muted smliser-app-overview_review-stars" role="img" aria-label="<?php echo escAttr( sprintf( smliser__( '%d out of 5' ), $review->rating ) ); ?>"><?php echo escHtml( $stars ); ?></span>
									</div>
									<?php if ( '' !== $review->title ) : ?>
										<div><strong><?php echo escHtml( $review->title ); ?></strong></div>
									<?php endif; ?>
									<?php if ( '' !== $review->content ) : ?>
										<div class="smliser-app-overview_review-content"><?php echo $review->content; // phpcs:ignore -- sanitized on submission (sanitize_editor), printed as HTML. ?></div>
									<?php endif; ?>
									<?php if ( $review->has_reply() ) : ?>
										<div class="smliser-app-overview_review-reply">
											<?php smliser_esc_html_e( 'Owner reply:' ); ?> <?php echo escHtml( $review->owner_reply ); ?>
										</div>
									<?php endif; ?>
									<?php echo $when( $review->created_at ); // phpcs:ignore -- escaped in $when. ?>
								</td>
								<td class="smliser-reviews-table_app">
									<?php if ( $item['app_missing'] ) : ?>
										<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'App no longer exists' ); ?></span>
										<br><span class="smliser-app-overview_muted"><?php echo escHtml( $item['app_type_label'] ); ?></span>
									<?php else : ?>
										<a href="<?php echo escUrl( $urlmanager->admin_repo_url( 'view', [ 'app_id' => $review->app_id, 'type' => $review->app_type ] )->url() ); ?>">
											<?php echo escHtml( $item['app_name'] ); ?>
										</a>
										<br><span class="smliser-app-overview_muted"><?php echo escHtml( $item['app_type_label'] ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<span class="smliser-pill smliser-pill--<?php echo escAttr( $status_tones[ $review->status ] ?? 'neutral' ); ?>">
										<?php echo escHtml( $status_labels[ $review->status ] ?? $review->status ); ?>
									</span>
								</td>
								<?php if ( $can_moderate ) : ?>
									<td class="smliser-app-overview_review-actions">
										<?php if ( ! $review->is_approved() ) : ?>
											<form method="post" action="<?php echo escUrl( $actions['approve'] ); ?>" data-smliser-form>
												<?php $review_hidden( $review ); ?>
												<button type="submit" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-circle-check" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Approve' ); ?></button>
											</form>
										<?php endif; ?>

										<?php if ( AppReview::STATUS_REJECTED !== $review->status ) : ?>
											<form method="post" action="<?php echo escUrl( $actions['reject'] ); ?>" data-smliser-form>
												<?php $review_hidden( $review ); ?>
												<button type="submit" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-circle-off" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Reject' ); ?></button>
											</form>
										<?php endif; ?>

										<form method="post" action="<?php echo escUrl( $actions['delete'] ); ?>" data-smliser-form
											data-confirm="<?php smliser_esc_attr_e( 'Delete this review for good?' ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Delete' ); ?>" data-confirm-danger>
											<?php $review_hidden( $review ); ?>
											<button type="submit" class="smliser-btn smliser-btn-ghost smliser-btn-sm"><i class="ti ti-trash" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Delete' ); ?></button>
										</form>
									</td>
								<?php endif; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>

	<?php if ( $total > 0 ) : ?>
		<div class="smliser-reviews-table_pages">
			<?php smliser_render_pagination( $pagination, $link( [] ) ); ?>
		</div>
	<?php endif; ?>
</div>
<?php $this->slot( 'admin.contents.reviews.index.after-content', $data ); ?>
