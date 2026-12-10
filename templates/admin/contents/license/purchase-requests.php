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

$filters = [
	'all'      => sprintf( smliser__( 'All (%d)' ), array_sum( $method_counts ) ),
	'manual'   => sprintf( smliser__( 'Manual (%d)' ), $method_counts['manual'] ),
	'provider' => sprintf( smliser__( 'Provider (%d)' ), $method_counts['provider'] ),
];
$last_filter = array_key_last( $filters );
?>
<div class="smliser-admin-page">
	<?php smliser_print_admin_content_header( $args ); ?>
	<div class="smliser-table-wrapper">
		<p class="smliser-purchase-request-filters">
			<?php foreach ( $filters as $value => $label ) : ?>
				<?php if ( $value === $method ) : ?>
					<strong><?php echo escHtml( $label ); ?></strong>
				<?php else : ?>
					<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase-requests', [ 'method' => $value ] )->url() ); ?>"><?php echo escHtml( $label ); ?></a>
				<?php endif; ?>
				<?php echo $last_filter !== $value ? ' | ' : ''; ?>
			<?php endforeach; ?>
		</p>

		<?php if ( empty( $purchase_requests ) ) : ?>
			<?php echo sanitize_html( smliser_not_found_container( smliser__( 'Purchase requests buyers send for tiers sold by manual payment will appear here.' ) ) ); ?>
		<?php else : ?>
			<?php // The row checkboxes belong to this form through their form attribute, so each row can hold its own delete form. ?>
			<form id="smliser-purchase-requests-bulk" method="post" action="<?php echo escUrl( $delete_url ); ?>" data-smliser-form
				data-confirm="<?php smliser_esc_attr_e( 'Delete the selected purchase requests, with their notes and receipts? Licenses issued from them are kept. This cannot be undone.' ); ?>" data-confirm-label="Delete" data-confirm-danger>
				<div class="notice" data-smliser-form-message hidden></div>
				<input type="hidden" name="method" value="<?php echo escAttr( $method ); ?>">
				<div class="smliser-actions-wrapper">
					<div class="smliser-bulk-actions">
						<button type="submit" class="smliser-btn smliser-btn-danger" data-smliser-needs-selection hidden>
							<i class="ti ti-trash"></i> <?php smliser_esc_html_e( 'Delete selected (' ); ?><span data-smliser-selection-count>0</span>)
						</button>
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
							<td><?php if ( 'manual' === $purchase->get_purchase_method() ) : ?><input type="checkbox" class="smliser-checkbox" form="smliser-purchase-requests-bulk" name="ids[]" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>" aria-label="<?php echo escAttr( sprintf( smliser__( 'Select request #%d' ), $purchase->get_id() ) ); ?>"><?php endif; ?></td>
							<td class="smliser-edit-row">
								#<?php echo escHtml( (string) $purchase->get_id() ); ?>
								<div class="smliser-edit-link">
									<a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'purchase-request', [ 'id' => $purchase->get_id() ] )->url() ); ?>"><?php smliser_esc_html_e( 'view' ); ?></a>
									<?php if ( 'manual' === $purchase->get_purchase_method() ) : ?> |
									<form class="smliser-row-action" method="post" action="<?php echo escUrl( $delete_url ); ?>" data-smliser-form
										data-confirm="<?php echo escAttr( $purchase->get_license_id()
											? sprintf( smliser__( 'Delete purchase request #%d, with its notes and receipt? License #%d is kept. This cannot be undone.' ), $purchase->get_id(), $purchase->get_license_id() )
											: sprintf( smliser__( 'Delete purchase request #%d, with its notes and receipt? This cannot be undone.' ), $purchase->get_id() ) ); ?>"
										data-confirm-label="Delete" data-confirm-danger>
										<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
										<input type="hidden" name="method" value="<?php echo escAttr( $method ); ?>">
										<button type="submit" class="smliser-row-action__delete"><?php smliser_esc_html_e( 'delete' ); ?></button>
										<span class="notice" data-smliser-form-message hidden></span>
									</form>
									<?php endif; ?>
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
</div>