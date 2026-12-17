<?php
/**
 * Admin purchase page: what was bought, the payment, the receipt, the
 * history and the reviewer's actions.
 *
 * @author Callistus Nwachukwu
 * @package Smliser\templates
 * @var \SmartLicenseServer\Monetization\Purchase|null $purchase
 * @var \SmartLicenseServer\Monetization\PricingTier|null $tier
 * @var \SmartLicenseServer\HostedApps\HostedAppsInterface|null $app
 * @var int $purchase_id
 * @var string $provider_name
 * @var string $receipt_url Empty when there is no receipt file.
 * @var int $receipt_size The receipt's size in bytes; 0 when missing.
 * @var string[] $receipt_pages URLs of a PDF receipt's page images; empty when not rendered.
 * @var int $receipt_retention Days a decided purchase's receipt is kept; 0 keeps it.
 * @var \SmartLicenseServer\Monetization\PurchaseEvent[] $events Oldest first.
 * @var array<int, string> $authors Reviewer names by user ID.
 * @var array{note: string, confirm: string, check: string, reject: string, remove_receipt: string, delete: string} $actions
 * @var bool $can_check   Whether the provider can be asked about the payment.
 * @var bool $can_confirm Whether a reviewer may confirm the payment.
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

use SmartLicenseServer\Monetization\Purchase;

defined( 'SMLISER_ROOT' ) || exit;

$args = $page_handler->get_menu_args( $request );
$this->slot( 'admin.contents.license.purchase.before-content', $data );

\array_splice( $args['breadcrumbs'], 1, 0, [ [ 'label' => smliser__( 'Purchases' ), 'url' => $urlmanager->admin_license_page_url( 'purchases' ) ] ] );

$hidden = static function ( Purchase $purchase ) : void {
	printf( '<input type="hidden" name="purchase_id" value="%d">', (int) $purchase->get_id() );
};
?>
<div class="smliser-admin-page smliser-app-overview">
	<?php smliser_print_admin_content_header( $args ); ?>
	<?php if ( ! $purchase ) : ?>
		<?php echo \smliser_not_found_container(
			\sprintf(
				/* translators: 1: purchase ID, 2: URL of the purchases list. */
				smliser__( 'There is no purchase #%1$d. <a href="%2$s"><i class="ti ti-arrow-narrow-left"></i> Go Back</a>' ),
				$purchase_id,
				$urlmanager->admin_license_page_url( 'purchases' )->url()
			)
		); ?>
	<?php else : ?>
		<?php
		$status   = $purchase->get_status();
		$license  = $purchase->get_license_id() ?: $purchase->get_renews_license_id();
		$is_open  = $purchase->is_open();
		?>
		<header class="smliser-app-overview_head">
			<div class="smliser-app-overview_identity">
				<span class="smliser-app-overview_icon"><i class="ti ti-shopping-cart" aria-hidden="true"></i></span>
				<div>
					<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Purchase' ); ?> #<?php echo escHtml( (string) $purchase->get_id() ); ?></h1>
					<p class="smliser-app-overview_subtitle">
						<span class="smliser-pill"><?php echo escHtml( Purchase::status_label( $status ) ); ?></span>
						<?php if ( $purchase->awaits_review() ) : ?>
							<span class="smliser-pill"><?php smliser_esc_html_e( 'Awaiting review' ); ?></span>
						<?php endif; ?>
						<span class="smliser-pill"><?php echo escHtml( $provider_name ); ?></span>
						<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Started:' ); ?> <?php echo escHtml( \smliser_format_datetime( $purchase->get_created_at(), null, 'N/A' ) ); ?></span>
					</p>
				</div>
			</div>
		</header>
		<div class="smliser-app-overview_grid">
			<div class="smliser-app-overview_main">
				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-payment-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-payment-title"><?php smliser_esc_html_e( 'Payment' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
						<table class="widefat smliser-license-table">
							<tbody>
								<tr><th><?php smliser_esc_html_e( 'Payment method' ); ?></th><td><?php echo escHtml( $provider_name ); ?> <code><?php echo escHtml( $purchase->get_provider_id() ); ?></code></td></tr>
								<tr><th><?php smliser_esc_html_e( 'Price' ); ?></th><td><?php echo escHtml( $purchase->get_price() ?: smliser__( 'Free' ) ); ?><?php echo $purchase->is_recurring() ? ' · ' . escHtml( smliser__( 'renews automatically' ) ) : ''; ?></td></tr>
								<tr><th><?php smliser_esc_html_e( 'Checkout ID' ); ?></th><td><code><?php echo escHtml( $purchase->get_checkout_id() ); ?></code></td></tr>
								<tr><th><?php smliser_esc_html_e( 'Payment reference' ); ?></th><td><?php echo escHtml( $purchase->get_provider_reference() ?: ( $purchase->get_payment_reference() ?: smliser__( 'None given' ) ) ); ?></td></tr>
								<?php if ( '' !== $purchase->get_subscription_reference() ) : ?>
									<tr><th><?php smliser_esc_html_e( 'Subscription' ); ?></th><td><code><?php echo escHtml( $purchase->get_subscription_reference() ); ?></code></td></tr>
								<?php endif; ?>
								<?php if ( '' !== $purchase->get_note() ) : ?>
									<tr><th><?php smliser_esc_html_e( 'Buyer\'s note' ); ?></th><td><?php echo nl2br( escHtml( $purchase->get_note() ) ); ?></td></tr>
								<?php endif; ?>
								<?php if ( '' !== $purchase->get_ip_address() ) : ?>
									<tr><th><?php smliser_esc_html_e( 'Receipt sent from' ); ?></th><td><?php echo escHtml( $purchase->get_ip_address() ); ?></td></tr>
								<?php endif; ?>
								<?php if ( $purchase->get_reviewed_at() ) : ?>
									<tr>
										<th><?php smliser_esc_html_e( 'Reviewed' ); ?></th>
										<td>
											<?php
											/* translators: 1: date and time, 2: reviewer name. */
											echo escHtml( sprintf( smliser__( '%1$s by %2$s' ), \smliser_format_datetime( $purchase->get_reviewed_at(), null, 'N/A' ), $authors[ $purchase->get_reviewed_by() ] ?? smliser__( 'Unknown' ) ) );
									?>
										</td>
									</tr>
									<?php if ( '' !== $purchase->get_review_note() ) : ?>
										<tr><th><?php echo escHtml( Purchase::STATUS_REJECTED === $status ? smliser__( 'Reason sent to the buyer' ) : smliser__( 'How the payment was confirmed' ) ); ?></th><td><?php echo nl2br( escHtml( $purchase->get_review_note() ) ); ?></td></tr>
									<?php endif; ?>
								<?php endif; ?>
								<?php if ( $license ) : ?>
									<tr>
										<th><?php echo escHtml( $purchase->get_renews_license_id() ? smliser__( 'Renews license' ) : smliser__( 'License' ) ); ?></th>
										<td><a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'view', [ 'id' => $license ] )->url() ); ?>">#<?php echo escHtml( (string) $license ); ?></a></td>
									</tr>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</section>

				<?php if ( '' !== $purchase->get_receipt_name() ) : ?>
					<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-receipt-title">
						<header class="smliser-app-overview_panel-head"><h2 id="purchase-receipt-title"><?php smliser_esc_html_e( 'Receipt' ); ?></h2></header>
						<div class="smliser-purchase-overview_body">
							<?php if ( '' === $purchase->get_receipt_file() ) : ?>
								<p class="smliser-review-help"><?php /* translators: %s: receipt file name. */ echo escHtml( sprintf( smliser__( 'The receipt (%s) was deleted. See the history.' ), $purchase->get_receipt_name() ) ); ?></p>
							<?php elseif ( '' === $receipt_url ) : ?>
								<p class="smliser-review-help"><?php smliser_esc_html_e( 'The receipt file is missing from storage.' ); ?></p>
							<?php else : ?>
								<div class="smliser-review-receipt-row">
									<span class="smliser-review-receipt-type"><?php echo escHtml( strtoupper( (string) ( explode( '/', $purchase->get_receipt_mime() )[1] ?? 'file' ) ) ); ?></span>
									<span>
										<strong><?php echo escHtml( $purchase->get_receipt_name() ); ?></strong><br>
										<small><?php echo escHtml( \SmartLicenseServer\Utils\Format::bytes( $receipt_size ) ); ?></small>
									</span>
									<button type="button" class="smliser-btn smliser-surface-btn" data-smliser-receipt
										data-url="<?php echo escAttr( $receipt_url ); ?>"
										data-mime="<?php echo escAttr( $purchase->get_receipt_mime() ); ?>"
										data-pages="<?php echo escAttr( (string) smliser_safe_json_encode( $receipt_pages ) ); ?>"
										data-name="<?php echo escAttr( sprintf( 'purchase-%d-receipt.%s', $purchase->get_id(), pathinfo( $purchase->get_receipt_file(), PATHINFO_EXTENSION ) ) ); ?>">
										<i class="ti ti-eye"></i> <?php smliser_esc_html_e( 'View receipt' ); ?>
									</button>
								</div>
								<?php if ( ! $is_open && $receipt_retention > 0 && $purchase->get_updated_at() ) : ?>
									<p class="smliser-review-help">
										<?php
										/* translators: 1: date, 2: number of days. */
										echo escHtml( sprintf( smliser__( 'Kept until about %1$s (%2$d days after the decision), then deleted automatically. The purchase stays.' ), \smliser_format_datetime( $purchase->get_updated_at()->modify( sprintf( '+%d days', $receipt_retention ) ) ), $receipt_retention ) );
									?>
									</p>
								<?php endif; ?>
								<?php if ( ! $is_open ) : ?>
									<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['remove_receipt'] ); ?>" data-smliser-form
										data-confirm="<?php smliser_esc_attr_e( 'Delete the receipt file now? The purchase and its history stay.' ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Delete receipt' ); ?>" data-confirm-danger>
										<div class="notice" data-smliser-form-message hidden></div>
										<?php $hidden( $purchase ); ?>
										<label>
											<span><?php smliser_esc_html_e( 'Reason (kept in the history)' ); ?></span>
											<input type="text" name="reason" maxlength="500">
										</label>
										<button type="submit" class="smliser-btn smliser-surface-btn"><i class="ti ti-trash"></i> <?php smliser_esc_html_e( 'Delete receipt' ); ?></button>
									</form>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</section>
				<?php endif; ?>

				<?php if ( $can_check || $can_confirm || $is_open ) : ?>
					<section id="purchase-decision" class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-decision-title">
						<header class="smliser-app-overview_panel-head"><h2 id="purchase-decision-title"><?php smliser_esc_html_e( 'Decide' ); ?></h2></header>
						<div class="smliser-purchase-overview_body">
							<div class="smliser-review-decisions">
								<?php if ( $can_check ) : ?>
									<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['check'] ); ?>" data-smliser-form>
										<div class="notice" data-smliser-form-message hidden></div>
										<?php $hidden( $purchase ); ?>
										<p class="smliser-review-help"><?php smliser_esc_html_e( 'Ask the payment provider about this purchase. When it reports the payment, the license is issued and emailed.' ); ?></p>
										<button type="submit" class="smliser-btn smliser-btn-glass"><i class="ti ti-refresh"></i> <?php smliser_esc_html_e( 'Check payment with the provider' ); ?></button>
									</form>
								<?php endif; ?>

								<?php if ( $can_confirm ) : ?>
									<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['confirm'] ); ?>" data-smliser-form
										data-confirm="<?php smliser_esc_attr_e( 'Confirm that you received this payment? The license is issued (or renewed) and emailed to the buyer. This cannot be undone here.' ); ?>">
										<div class="notice" data-smliser-form-message hidden></div>
										<?php $hidden( $purchase ); ?>
										<p class="smliser-review-help">
											<?php
										/* translators: %s: price, such as "USD 49.00". */
										echo escHtml( sprintf( smliser__( 'Confirm only after checking your account for %s.' ), $purchase->get_price() ?: smliser__( 'the price' ) ) );
									?>
										</p>
										<label>
											<span><?php smliser_esc_html_e( 'How you confirmed the payment (kept in the history)' ); ?></span>
											<textarea name="evidence" rows="3" required maxlength="2000" placeholder="<?php smliser_esc_attr_e( 'E.g. bank transfer received on 2 March, reference 4471.' ); ?>"></textarea>
										</label>
										<button type="submit" class="smliser-btn smliser-btn-glass"><i class="ti ti-circle-check"></i> <?php smliser_esc_html_e( 'Confirm payment and issue the license' ); ?></button>
									</form>
								<?php endif; ?>

								<?php if ( $is_open ) : ?>
									<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['reject'] ); ?>" data-smliser-form>
										<div class="notice" data-smliser-form-message hidden></div>
										<?php $hidden( $purchase ); ?>
										<label>
											<span><?php smliser_esc_html_e( 'Reason (sent to the buyer)' ); ?></span>
											<textarea name="reason" rows="3" required maxlength="2000" placeholder="<?php smliser_esc_attr_e( 'E.g. no payment matching this receipt was received.' ); ?>"></textarea>
										</label>
										<button type="submit" class="smliser-btn smliser-btn-danger"><i class="ti ti-circle-x"></i> <?php smliser_esc_html_e( 'Reject' ); ?></button>
									</form>
								<?php endif; ?>
							</div>
						</div>
					</section>
				<?php endif; ?>

				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-events-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-events-title"><?php smliser_esc_html_e( 'History' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
						<?php if ( [] === $events ) : ?>
							<p class="smliser-review-help"><?php smliser_esc_html_e( 'Nothing was recorded yet.' ); ?></p>
						<?php else : ?>
							<ol class="smliser-review-notes">
								<?php foreach ( $events as $event ) : ?>
									<li class="smliser-review-note<?php echo $event->is_sent_to_buyer() ? ' is-sent' : ''; ?>">
										<p class="smliser-review-note__meta">
											<strong><?php echo escHtml( $event->get_label() ); ?></strong>
											· <?php echo escHtml( \smliser_format_datetime( $event->get_created_at(), null, '' ) ); ?>
											<?php if ( $event->get_author_id() ) : ?>
												· <?php echo escHtml( $authors[ $event->get_author_id() ] ?? smliser__( 'Unknown' ) ); ?>
											<?php endif; ?>
											<?php if ( $event->is_sent_to_buyer() ) : ?>
												· <?php smliser_esc_html_e( 'Emailed to the buyer' ); ?>
											<?php endif; ?>
										</p>
										<?php if ( '' !== $event->get_body() ) : ?>
											<p><?php echo nl2br( escHtml( $event->get_body() ) ); ?></p>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ol>
						<?php endif; ?>

						<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['note'] ); ?>" data-smliser-form>
							<div class="notice" data-smliser-form-message hidden></div>
							<?php $hidden( $purchase ); ?>
							<label>
								<span><?php smliser_esc_html_e( 'Add a note' ); ?></span>
								<textarea name="note" rows="3" required maxlength="5000"></textarea>
							</label>
							<label class="smliser-review-check">
								<input type="checkbox" name="notify_buyer" value="1">
								<span>
									<?php
									/* translators: %s: buyer email. */
									echo escHtml( sprintf( smliser__( 'Also email this note to the buyer (%s)' ), $purchase->get_buyer_email() ) );
?>
								</span>
							</label>
							<button type="submit" class="smliser-btn smliser-surface-btn"><i class="ti ti-note"></i> <?php smliser_esc_html_e( 'Add note' ); ?></button>
						</form>
					</div>
				</section>

				<?php if ( $purchase->is_deletable() ) : ?>
					<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-delete-title">
						<header class="smliser-app-overview_panel-head"><h2 id="purchase-delete-title"><?php smliser_esc_html_e( 'Delete' ); ?></h2></header>
						<div class="smliser-purchase-overview_body">
							<p class="smliser-review-help"><?php smliser_esc_html_e( 'Deletes this purchase, its history and its receipt. The buyer is not told, and no payment is cancelled or refunded.' ); ?></p>
							<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['delete'] ); ?>" data-smliser-form
								data-confirm="<?php /* translators: %d: purchase ID. */ echo escAttr( sprintf( smliser__( 'Delete purchase #%d? This cannot be undone.' ), $purchase->get_id() ) ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Delete' ); ?>" data-confirm-danger>
								<div class="notice" data-smliser-form-message hidden></div>
								<?php $hidden( $purchase ); ?>
								<button type="submit" class="smliser-btn smliser-btn-danger"><i class="ti ti-trash"></i> <?php smliser_esc_html_e( 'Delete purchase' ); ?></button>
							</form>
						</div>
					</section>
				<?php endif; ?>
			</div>
			<aside class="smliser-app-overview_aside">
				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-buyer-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-buyer-title"><?php smliser_esc_html_e( 'Buyer' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
						<p><i class="ti ti-user" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_buyer_name() ); ?></p>
						<p><i class="ti ti-mail" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_buyer_email() ); ?></p>
						<p><i class="ti ti-id" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_user_id() ? sprintf( /* translators: %d: user ID. */ smliser__( 'Signed in as user #%d' ), $purchase->get_user_id() ) : smliser__( 'Guest' ) ); ?></p>
					</div>
				</section>
				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-product-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-product-title"><?php smliser_esc_html_e( 'Bought' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
						<p><i class="ti ti-apps" aria-hidden="true"></i> <?php echo escHtml( $app ? $app->get_name() : ( $purchase->get_app_name() ?: smliser__( 'Unknown app' ) ) ); ?></p>
						<p><i class="ti ti-tag" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_tier_name() ); ?></p>
						<?php if ( ! $tier ) : ?>
							<p class="smliser-review-help"><?php /* translators: %d: tier ID. */ echo escHtml( sprintf( smliser__( 'Tier #%d was deleted, so this purchase can no longer issue a license.' ), $purchase->get_tier_id() ) ); ?></p>
						<?php endif; ?>
					</div>
				</section>
			</aside>
		</div>
	<?php endif; ?>
</div>
<?php $this->slot( 'admin.contents.license.purchase.after-content', $data ); ?>
