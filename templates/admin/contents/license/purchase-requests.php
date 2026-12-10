<?php
/**
 * Admin purchase ledger, including provider checkouts and manual requests.
 *
 * @author Callistus Nwachukwu
 * @package Smliser\templates
 * @var \SmartLicenseServer\Monetization\PurchaseRequest[] $purchase_requests
 * @var string $method The payment method shown: all, manual, or provider.
 * @var array{manual: int, provider: int} $method_counts Counts by payment method.
 * @var string $delete_url URL the delete forms post to (one request, or the selected ones).
 * @var array $pagination
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

defined( 'SMLISER_ROOT' ) || exit;

$args = $page_handler->get_menu_args( $request );

if ( $can_reconcile ) {
	if ( ! empty( $show_retry_guards ) ) {
		$args['breadcrumbs'][ count( $args['breadcrumbs'] ) - 1 ]['url'] = $urlmanager->admin_license_page_url( 'purchase-requests' );
		$args['breadcrumbs'][] = [ 'label' => smliser__( 'Deleted Purchase Reconciliation' ) ];
	} else {
		$args['actions'][] = [
			'title' => smliser__( 'Deleted Purchase Reconciliation' ),
			'label' => smliser__( 'Deleted Purchase Reconciliation' ),
			'url'   => $urlmanager->admin_license_page_url( 'purchase-requests', [ 'retry_blocks' => 1 ] )->url(),
			'icon'  => 'ti ti-file-search',
		];
	}
}

$filters = [
	'all'      => [ smliser__( 'All' ), array_sum( $method_counts ) ],
	'manual'   => [ smliser__( 'Manual' ), $method_counts['manual'] ],
	'provider' => [ smliser__( 'Provider' ), $method_counts['provider'] ],
];
$base_url = $urlmanager->admin_license_page_url( 'purchase-requests' );
$limit    = (int) $request->get( 'limit', 20 );
?>
<div class="smliser-admin-page smliser-app-overview smliser-list-overview">
	<?php smliser_print_admin_content_header( $args ); ?>
	<?php if ( empty( $show_retry_guards ) ) : ?>
	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-filters-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="purchase-filters-title"><?php smliser_esc_html_e( 'Filters' ); ?></h2>
			<?php if ( 'all' !== $method || 20 !== $limit ) : ?>
				<span class="smliser-app-overview_panel-links"><a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase-requests' )->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a></span>
			<?php endif; ?>
		</header>
		<form class="smliser-log-filters" method="get" action="<?php echo escUrl( $base_url->url() ); ?>">
			<?php foreach ( $base_url->get_query_params() as $name => $value ) : ?>
				<?php if ( is_scalar( $value ) ) : ?>
					<input type="hidden" name="<?php echo escAttr( (string) $name ); ?>" value="<?php echo escAttr( (string) $value ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Type' ); ?></span>
				<select name="method">
					<?php foreach ( $filters as $value => [ $label, $count ] ) : ?>
						<option value="<?php echo escAttr( $value ); ?>"<?php echo $value === $method ? ' selected' : ''; ?>><?php echo escHtml( $label ); ?> (<?php echo escHtml( (string) $count ); ?>)</option>
					<?php endforeach; ?>
				</select>
			</label>
			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Per page' ); ?></span>
				<select name="limit">
					<?php foreach ( [ 10, 20, 50, 100 ] as $option ) : ?>
						<option value="<?php echo escAttr( (string) $option ); ?>"<?php echo $option === $limit ? ' selected' : ''; ?>><?php echo escHtml( (string) $option ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<div class="smliser-log-filters_submit"><button type="submit" class="smliser-btn smliser-btn-primary"><i class="ti ti-filter" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Apply' ); ?></button></div>
		</form>
		<nav class="smliser-template-filter smliser-log-filters_events" aria-labelledby="purchase-filters-title">
			<?php foreach ( $filters as $value => [ $label, $count ] ) : ?>
				<?php $active = $value === $method; ?>
				<a class="smliser-filter-btn<?php echo $active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $base_url->add_query_params( [ 'method' => $value, 'limit' => $limit ] )->url() ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
					<?php echo escHtml( $label ); ?> <span class="smliser-filter-count"><?php echo escHtml( (string) $count ); ?></span>
				</a>
			<?php endforeach; ?>
		</nav>
	</section>
	<div class="smliser-table-wrapper">

		<?php if ( empty( $purchase_requests ) ) : ?>
			<?php echo sanitize_html( smliser_not_found_container( smliser__( 'No purchases yet' ) ) ); ?>
		<?php else : ?>
			<?php // The row checkboxes belong to this form through their form attribute, so each row can hold its own delete form. ?>
			<form id="smliser-purchase-requests-bulk" method="post" action="<?php echo escUrl( $bulk_url ); ?>" data-smliser-form
				data-confirm="<?php smliser_esc_attr_e( 'This only changes the local record; it does not cancel, refund or verify a provider payment. A verified payment may still issue a license, and the buyer remains blocked from starting another checkout.' ); ?>"
				data-confirm-delete="<?php smliser_esc_attr_e( 'Delete the selected purchases, notes and receipts? Licenses are kept. Check and resolve or refund unresolved payments first: deleted checkouts cannot issue licenses, and future attempts may remain blocked. Provider payments are not cancelled or refunded. This cannot be undone.' ); ?>">
				<div class="notice" data-smliser-form-message hidden></div>
				<input type="hidden" name="method" value="<?php echo escAttr( $method ); ?>">
				<div class="smliser-actions-wrapper">
					<div class="smliser-bulk-actions">
						<select name="bulk_action" id="smliser-bulk-action" class="smliser-bulk-action-select" required>
							<option value=""><?php smliser_esc_html_e( 'Bulk Actions' ); ?></option>
							<option value="cancelled"><?php smliser_esc_html_e( 'Cancelled' ); ?></option>
							<option value="failed"><?php smliser_esc_html_e( 'Failed' ); ?></option>
							<option value="expired"><?php smliser_esc_html_e( 'Expired' ); ?></option>
							<option value="delete"><?php smliser_esc_html_e( 'Delete' ); ?></option>
						</select>
						<button type="submit" class="button action smliser-bulk-action-button"><?php smliser_esc_html_e( 'Apply' ); ?></button>
					</div>
				</div>
			</form>
			<table class="smliser-table widefat striped">
				<thead>
					<tr>
						<th><input type="checkbox" id="smliser-select-all" aria-label="<?php smliser_esc_attr_e( 'Select all' ); ?>"></th>
						<th><?php echo smliser_esc_html__( 'Purchase' ); ?></th>
						<th><?php echo smliser_esc_html__( 'Buyer' ); ?></th>
						<th><?php echo smliser_esc_html__( 'Product' ); ?></th>
						<th><?php echo smliser_esc_html__( 'Provider' ); ?></th>
						<th><?php echo smliser_esc_html__( 'Price' ); ?></th>
						<th><?php echo smliser_esc_html__( 'Status' ); ?></th>
						<th><?php echo smliser_esc_html__( 'Submitted' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $purchase_requests as $purchase ) :
						$tier = $purchase->get_tier();
						?>
						<tr>
							<td><input type="checkbox" class="smliser-checkbox" form="smliser-purchase-requests-bulk" name="ids[]" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>" aria-label="<?php echo escAttr( sprintf( smliser__( 'Select request #%d' ), $purchase->get_id() ) ); ?>"></td>
							<td class="smliser-edit-row">
								#<?php echo escHtml( (string) $purchase->get_id() ); ?>
								<div class="smliser-edit-link">
									<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase-request', [ 'id' => $purchase->get_id() ] )->url() ); ?>"><?php smliser_esc_html_e( 'view' ); ?></a>
									|
									<form class="smliser-row-action" method="post" action="<?php echo escUrl( $delete_url ); ?>" data-smliser-form
										data-confirm="<?php smliser_esc_attr_e( 'Delete this purchase, its notes and receipt? Its license is kept. Check and resolve or refund unresolved payments first: deleted checkouts cannot issue licenses, and future attempts may remain blocked. Provider payments are not cancelled or refunded. This cannot be undone.' ); ?>"
										data-confirm-label="Delete" data-confirm-danger>
										<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
										<input type="hidden" name="method" value="<?php echo escAttr( $method ); ?>">
										<button type="submit" class="smliser-row-action__delete"><?php smliser_esc_html_e( 'delete' ); ?></button>
										<span class="notice" data-smliser-form-message hidden></span>
									</form>
								</div>
							</td>
							<td>
								<?php echo escHtml( $purchase->get_buyer_name() ); ?><br>
								<small><?php echo escHtml( $purchase->get_buyer_email() ); ?></small>
							</td>
							<td><?php echo escHtml( $purchase->get_app_name() . ' — ' . ( $purchase->get_tier_name() ?: ( $tier ? $tier->get_name() : sprintf( smliser__( 'Deleted tier #%d' ), $purchase->get_tier_id() ) ) ) ); ?></td>
							<td><?php echo escHtml( $purchase->get_provider_id() ); ?></td>
							<td><?php echo escHtml( $purchase->get_price() ?: ( null !== $purchase->get_amount_minor() ? sprintf( '%s %d', $purchase->get_currency(), $purchase->get_amount_minor() ) : '' ) ); ?></td>
							<td><?php echo escHtml( $purchase::status_label( $purchase->get_status(), $purchase->get_purchase_method() ) ); ?></td>
							<td><?php echo escHtml( \smliser_format_datetime( $purchase->get_created_at(), null, '' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php smliser_render_pagination( $pagination ); ?>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<?php if ( ! empty( $show_retry_guards ) && $can_reconcile ) : ?>
		<section class="smliser-table-wrapper">
			<h2><?php smliser_esc_html_e( 'Deleted Purchase Reconciliation' ); ?></h2>
			<p><?php smliser_esc_html_e( 'This page lists retry blocks for deleted purchases that may still need payment reconciliation. A block can cover multiple purchases, and a purchase can have separate blocks.' ); ?></p>
			<p><?php smliser_esc_html_e( 'Before clearing a block, verify the final outcome of every listed payment directly with its provider, or reconcile the manual payment records. Confirm that no further charge or settlement can occur and resolve or refund any payment received. Never clear a block while an outcome is unknown or a payment can still settle. A new attempt may charge the buyer again; this action does not verify, cancel or refund a payment, or issue a license.' ); ?></p>
			<p><?php smliser_esc_html_e( 'Purchase and payment references are retained for reconciliation after deletion. Guest email and browser blocks are separate and must each be reviewed. Other unresolved purchases may still block retries.' ); ?></p>
			<?php if ( empty( $retry_guards['items'] ) ) : ?>
				<p><?php smliser_esc_html_e( 'No retry blocks on this page.' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $retry_guards['items'] as $guard ) : ?>
				<article>
					<?php /* translators: %d is the retry block ID. */ ?>
					<h3><?php echo escHtml( sprintf( smliser__( 'Retry block #%d' ), $guard['id'] ) ); ?></h3>
					<?php if ( $guard['legacy'] ) : ?>
						<p><strong><?php smliser_esc_html_e( 'Legacy block: its original buyer, tier, payment method and complete purchase history cannot be identified from this block. Do not clear it unless every potentially related deleted purchase across all tiers and providers has been reconciled.' ); ?></strong></p>
					<?php else : ?>
						<?php /* translators: %1$d is the tier ID; %2$s is the block type. */ ?>
						<p><?php echo escHtml( sprintf( smliser__( 'Tier #%1$d; block type: %2$s' ), $guard['tier_id'], $guard['kind'] ) ); ?></p>
					<?php endif; ?>
					<?php foreach ( $guard['cases'] as $case ) : ?>
						<ul>
							<?php /* translators: %1$d is the purchase ID, %2$d the tier ID, %3$s the payment method and %4$s the local status. */ ?>
							<li><?php echo escHtml( sprintf( smliser__( 'Deleted purchase #%1$d, tier #%2$d, method %3$s, local status %4$s' ), (int) ( $case['purchase_id'] ?? 0 ), (int) ( $case['tier_id'] ?? 0 ), (string) ( $case['method'] ?? '' ), (string) ( $case['status'] ?? '' ) ) ); ?></li>
							<?php /* translators: %1$s is the provider, %2$s the checkout ID, %3$s the provider reference and %4$s the manual reference. */ ?>
							<li><?php echo escHtml( sprintf( smliser__( 'Provider: %1$s; checkout: %2$s; provider reference: %3$s; manual reference: %4$s' ), (string) ( $case['provider'] ?? '' ), (string) ( $case['checkout'] ?? '' ), (string) ( $case['reference'] ?? '' ), (string) ( $case['payment_reference'] ?? '' ) ) ); ?></li>
							<?php /* translators: %s is the list of original provider checkout references. */ ?>
							<li><?php echo escHtml( sprintf( smliser__( 'Original checkout references: %s' ), implode( ', ', array_filter( (array) ( $case['checkout_references'] ?? [] ), 'is_string' ) ) ) ); ?></li>
						</ul>
					<?php endforeach; ?>
					<form method="post" action="<?php echo escUrl( $reconcile_url ); ?>" data-smliser-form>
						<input type="hidden" name="guard_id" value="<?php echo escAttr( (string) $guard['id'] ); ?>">
						<input type="hidden" name="version" value="<?php echo escAttr( $guard['version'] ); ?>">
						<p><label><?php smliser_esc_html_e( 'Verification evidence, final outcome and confirmation that no further payment can settle' ); ?><br>
							<textarea name="evidence" required minlength="12" maxlength="2000"></textarea>
						</label></p>
						<p><label><input type="checkbox" name="attest" value="yes" required>
							<?php smliser_esc_html_e( 'I verified every represented payment directly with its provider or manual payment records, confirmed no further charge or settlement can occur, and resolved or refunded any payment received. I understand a retry may charge again and this action neither verifies payment nor issues a license.' ); ?>
						</label></p>
						<?php if ( $guard['legacy'] ) : ?>
							<p><label><input type="checkbox" name="legacy_attest" value="yes" required>
								<?php smliser_esc_html_e( 'I reconciled every potentially related deleted purchase across all tiers and providers, including purchases not identifiable from this legacy block.' ); ?>
							</label></p>
						<?php endif; ?>
						<button type="submit" class="smliser-btn smliser-btn-danger"><?php smliser_esc_html_e( 'Clear this retry block' ); ?></button>
						<div class="notice" data-smliser-form-message hidden></div>
					</form>
				</article>
			<?php endforeach; ?>
			<?php if ( $guard_page > 1 ) : ?>
				<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase-requests', [ 'retry_blocks' => 1, 'guard_page' => $guard_page - 1 ] )->url() ); ?>"><?php smliser_esc_html_e( 'Previous blocks' ); ?></a>
			<?php endif; ?>
			<?php if ( $retry_guards['has_more'] ) : ?>
				<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase-requests', [ 'retry_blocks' => 1, 'guard_page' => $guard_page + 1 ] )->url() ); ?>"><?php smliser_esc_html_e( 'Next blocks' ); ?></a>
			<?php endif; ?>
		</section>
	<?php endif; ?>
</div>