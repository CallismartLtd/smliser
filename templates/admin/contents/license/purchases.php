<?php
/**
 * Admin purchases: every checkout buyers started, filtered by status.
 *
 * @author Callistus Nwachukwu
 * @package Smliser\templates
 * @var \SmartLicenseServer\Monetization\Purchase[] $purchases
 * @var string $status The status shown; empty for all.
 * @var array<string, int> $status_counts Purchases per status.
 * @var int $awaiting Manual payments with a receipt, awaiting review.
 * @var string $delete_url URL the delete forms post to (one purchase, or the selected ones).
 * @var array $pagination
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

use SmartLicenseServer\Monetization\Purchase;

defined( 'SMLISER_ROOT' ) || exit;

$args     = $page_handler->get_menu_args( $request );
$this->slot( 'admin.contents.license.purchases.before-content', $data );
$base_url = $urlmanager->admin_license_page_url( 'purchases' );
$limit    = (int) $request->get( 'limit', 20 );
$filters  = [ '' => [ smliser__( 'All' ), array_sum( $status_counts ) ] ];

foreach ( Purchase::get_statuses() as $key ) {
	$filters[ $key ] = [ Purchase::status_label( $key ), (int) ( $status_counts[ $key ] ?? 0 ) ];
}
?>
<div class="smliser-admin-page smliser-app-overview smliser-list-overview">
	<?php smliser_print_admin_content_header( $args ); ?>
	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-filters-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="purchase-filters-title"><?php smliser_esc_html_e( 'Filters' ); ?></h2>
			<?php if ( '' !== $status || 20 !== $limit ) : ?>
				<span class="smliser-app-overview_panel-links"><a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a></span>
			<?php endif; ?>
		</header>
		<?php if ( $awaiting > 0 ) : ?>
			<p>
				<?php
				/* translators: %d: number of purchases. */
				echo escHtml( sprintf( smliser_n( '%d manual payment is awaiting review.', '%d manual payments are awaiting review.', $awaiting ), $awaiting ) );
			?>
				<a href="<?php echo escUrl( $base_url->add_query_params( [ 'status' => Purchase::STATUS_PENDING ] )->url() ); ?>"><?php smliser_esc_html_e( 'Show pending purchases' ); ?></a>
			</p>
		<?php endif; ?>
		<nav class="smliser-template-filter smliser-log-filters_events" aria-labelledby="purchase-filters-title">
			<?php foreach ( $filters as $value => [ $label, $count ] ) : ?>
				<?php $active = (string) $value === $status; ?>
				<a class="smliser-filter-btn<?php echo $active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $base_url->add_query_params( array_filter( [ 'status' => (string) $value, 'limit' => 20 !== $limit ? $limit : '' ] ) )->url() ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
					<?php echo escHtml( $label ); ?> <span class="smliser-filter-count"><?php echo escHtml( (string) $count ); ?></span>
				</a>
			<?php endforeach; ?>
		</nav>
	</section>
	<div class="smliser-table-wrapper">
		<?php if ( empty( $purchases ) ) : ?>
			<?php echo sanitize_html( smliser_not_found_container( smliser__( 'No purchases yet' ) ) ); ?>
		<?php else : ?>
			<?php // The row checkboxes belong to this form through their form attribute. ?>
			<form id="smliser-purchases-bulk" method="post" action="<?php echo escUrl( $delete_url ); ?>" data-smliser-form
				data-confirm="<?php smliser_esc_attr_e( 'Delete the selected purchases and their receipts? Purchases that were paid, are awaiting a decision or issued a license are kept. Payments are not cancelled or refunded. This cannot be undone.' ); ?>"
				data-confirm-label="<?php smliser_esc_attr_e( 'Delete' ); ?>" data-confirm-danger>
				<div class="notice" data-smliser-form-message hidden></div>
				<input type="hidden" name="status" value="<?php echo escAttr( $status ); ?>">
				<div class="smliser-actions-wrapper">
					<div class="smliser-bulk-actions">
						<button type="submit" class="button action smliser-bulk-action-button"><?php smliser_esc_html_e( 'Delete selected' ); ?></button>
					</div>
				</div>
			</form>
			<table class="smliser-table widefat striped">
				<thead>
					<tr>
						<th><input type="checkbox" id="smliser-select-all" aria-label="<?php smliser_esc_attr_e( 'Select all' ); ?>"></th>
						<th><?php smliser_esc_html_e( 'Purchase' ); ?></th>
						<th><?php smliser_esc_html_e( 'Buyer' ); ?></th>
						<th><?php smliser_esc_html_e( 'Product' ); ?></th>
						<th><?php smliser_esc_html_e( 'Payment method' ); ?></th>
						<th><?php smliser_esc_html_e( 'Price' ); ?></th>
						<th><?php smliser_esc_html_e( 'Status' ); ?></th>
						<th><?php smliser_esc_html_e( 'Started' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $purchases as $purchase ) : ?>
						<tr>
							<td>
								<?php if ( $purchase->is_deletable() ) : ?>
									<input type="checkbox" class="smliser-checkbox" form="smliser-purchases-bulk" name="ids[]" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>" aria-label="<?php /* translators: %d: purchase ID. */ echo escAttr( sprintf( smliser__( 'Select purchase #%d' ), $purchase->get_id() ) ); ?>">
								<?php endif; ?>
							</td>
							<td class="smliser-edit-row">
								<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase', [ 'id' => $purchase->get_id() ] )->url() ); ?>">#<?php echo escHtml( (string) $purchase->get_id() ); ?></a>
								<?php if ( $purchase->get_renews_license_id() > 0 ) : ?>
									<br><small><?php /* translators: %d: license ID. */ echo escHtml( sprintf( smliser__( 'Renews license #%d' ), $purchase->get_renews_license_id() ) ); ?></small>
								<?php endif; ?>
							</td>
							<td>
								<?php echo escHtml( $purchase->get_buyer_name() ); ?><br>
								<small><?php echo escHtml( $purchase->get_buyer_email() ); ?></small>
							</td>
							<td><?php echo escHtml( $purchase->get_app_name() . ' — ' . $purchase->get_tier_name() ); ?></td>
							<td><?php echo escHtml( $purchase->get_provider_id() ); ?></td>
							<td><?php echo escHtml( $purchase->get_price() ); ?></td>
							<td>
								<?php echo escHtml( Purchase::status_label( $purchase->get_status() ) ); ?>
								<?php if ( $purchase->awaits_review() ) : ?>
									<br><small><?php smliser_esc_html_e( 'Awaiting review' ); ?></small>
								<?php endif; ?>
							</td>
							<td><?php echo escHtml( \smliser_format_datetime( $purchase->get_created_at(), null, '' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php smliser_render_pagination( $pagination ); ?>
		<?php endif; ?>
	</div>
</div>
<?php $this->slot( 'admin.contents.license.purchases.after-content', $data ); ?>
