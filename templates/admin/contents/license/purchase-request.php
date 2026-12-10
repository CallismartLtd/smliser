<?php
/**
 * Admin purchase and manual-review detail page.
 *
 * @author Callistus Nwachukwu
 * @package Smliser\templates
 * @var \SmartLicenseServer\Monetization\PurchaseRequest|null $purchase
 * @var \SmartLicenseServer\Monetization\PricingTier|null $tier
 * @var \SmartLicenseServer\HostedApps\HostedAppsInterface|null $app
 * @var int $request_id
 * @var string $receipt_url Empty when the receipt file is missing.
 * @var int $receipt_size The receipt's size in bytes; 0 when missing.
 * @var string[] $receipt_pages URLs of a PDF receipt's page images; empty when not rendered.
 * @var int $receipt_retention Days a decided request's receipt is kept; 0 keeps it.
 * @var \SmartLicenseServer\Monetization\PurchaseRequestNote[] $notes Oldest first.
 * @var \SmartLicenseServer\Monetization\PurchaseEvent[] $events Ledger events, oldest first.
 * @var array<int, string> $authors Reviewer names by user ID.
 * @var array{note: string, approve: string, provider_confirm: string, provider_attest: string, reject: string, delete: string} $actions URLs the review forms post to.
 * @var bool $can_provider_verify Whether the provider supports authoritative server-side verification.
 * @var bool $can_provider_attest Whether the provider can safely correlate an administrator attestation to later events.
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

defined( 'SMLISER_ROOT' ) || exit;
$can_provider_verify = (bool) ( $can_provider_verify ?? false );
$can_provider_attest = (bool) ( $can_provider_attest ?? false );

$args = $page_handler->get_menu_args( $request );

if ( $purchase && $purchase->can_approve() ) {
	$args['actions'][] = [
		'title' => smliser__( 'Approve and issue the license' ),
		'label' => smliser__( 'Approve and issue the license' ),
		'url'   => '#purchase-decision',
		'icon'  => 'ti ti-circle-check',
	];
}
if ( $purchase && $can_provider_verify && $purchase->can_confirm_provider_payment() ) {
	$args['actions'][] = [
		'title' => smliser__( 'Verify payment and issue the license' ),
		'label' => smliser__( 'Verify payment and issue the license' ),
		'url'   => '#provider-payment-confirmation',
		'icon'  => 'ti ti-circle-check',
	];
}
if ( $purchase && $can_provider_attest && $purchase->can_confirm_provider_payment() ) {
	$args['actions'][] = [
		'title' => smliser__( 'Confirm payment and issue the license' ),
		'label' => smliser__( 'Confirm payment and issue the license' ),
		'url'   => '#provider-payment-attestation',
		'icon'  => 'ti ti-circle-check',
	];
}

\array_splice(
	$args['breadcrumbs'],
	1,
	0,
	[
		[
			'label' => smliser__( 'Purchase Requests' ),
			'url'   => $urlmanager->admin_license_page_url( 'purchase-requests' ),
		],
	]
);

?>
<div class="smliser-admin-page smliser-app-overview">
	<?php smliser_print_admin_content_header( $args ); ?>
	<?php if ( ! $purchase ) : ?>
		<?php echo \smliser_not_found_container(
			\sprintf(
				smliser__( 'There is no purchase request #%d. <a href="%s"><i class="ti ti-arrow-narrow-left"></i> Go Back</a>' ),
				$request_id,
				$urlmanager->admin_license_page_url( 'purchase-requests' )->url()
			)
		); ?>
	<?php else : ?>
		<header class="smliser-app-overview_head">
			<div class="smliser-app-overview_identity">
				<span class="smliser-app-overview_icon"><i class="ti ti-shopping-cart" aria-hidden="true"></i></span>
				<div>
					<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Purchase' ); ?> #<?php echo escHtml( (string) $purchase->get_id() ); ?></h1>
					<p class="smliser-app-overview_subtitle">
						<span class="smliser-pill"><?php echo escHtml( $purchase::status_label( $purchase->get_status(), $purchase->get_purchase_method() ) ); ?></span>
						<span class="smliser-pill"><?php echo escHtml( 'manual' === $purchase->get_purchase_method() ? smliser__( 'Manual payment' ) : smliser__( 'Provider checkout' ) ); ?></span>
						<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Submitted:' ); ?> <?php echo escHtml( \smliser_format_datetime( $purchase->get_created_at(), null, 'N/A' ) ); ?></span>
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
						<tr>
							<th><?php smliser_esc_html_e( 'Provider' ); ?></th>
							<td><?php echo escHtml( $purchase->get_provider_id() ); ?></td>
						</tr>
						<?php if ( '' !== $purchase->get_checkout_id() ) : ?>
							<tr><th><?php smliser_esc_html_e( 'Checkout ID' ); ?></th><td><?php echo escHtml( $purchase->get_checkout_id() ); ?></td></tr>
						<?php endif; ?>
						<tr>
							<th><?php smliser_esc_html_e( 'Payment reference' ); ?></th>
							<td><?php echo escHtml( $purchase->get_provider_reference() ?: $purchase->get_payment_reference() ?: smliser__( 'None given' ) ); ?></td>
						</tr>
						<?php if ( 'manual' === $purchase->get_purchase_method() ) : ?>
							<tr>
								<th><?php smliser_esc_html_e( 'Buyer\'s note' ); ?></th>
								<td><?php echo nl2br( escHtml( $purchase->get_note() ?: 'None' ) ); ?></td>
							</tr>
							<tr>
								<th><?php smliser_esc_html_e( 'Submitted from' ); ?></th>
								<td><?php echo escHtml( $purchase->get_ip_address() ?: 'N/A' ); ?></td>
							</tr>
						<?php endif; ?>
						<?php if ( 'manual' === $purchase->get_purchase_method() && ! $purchase->is_pending() ) : ?>
							<tr>
								<th><?php smliser_esc_html_e( 'Reviewed' ); ?></th>
								<td><?php echo escHtml( sprintf( smliser__( '%s on %s by %s' ), ucfirst( $purchase->get_status() ), \smliser_format_datetime( $purchase->get_reviewed_at(), null, 'N/A' ), $authors[ $purchase->get_reviewed_by() ] ?? 'Unknown' ) ); ?></td>
							</tr>
							<?php if ( '' !== $purchase->get_review_note() ) : ?>
								<tr>
									<th><?php echo escHtml( 'approved' === $purchase->get_status() ? smliser__( 'Message sent with the license' ) : smliser__( 'Reason sent to the buyer' ) ); ?></th>
									<td><?php echo nl2br( escHtml( $purchase->get_review_note() ) ); ?></td>
								</tr>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( $purchase->get_license_id() ) : ?>
							<tr>
								<th><?php smliser_esc_html_e( 'License' ); ?></th>
								<td><a href="<?php echo escUrl( $urlmanager->admin_license_page_url( 'view', [ 'id' => $purchase->get_license_id() ] )->url() ); ?>"><?php smliser_esc_html_e( 'License #' ); ?><?php echo escHtml( (string) $purchase->get_license_id() ); ?></a></td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>
				</div>
				</section>

				<?php if ( 'manual' === $purchase->get_purchase_method() ) : ?>
					<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-receipt-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-receipt-title"><?php smliser_esc_html_e( 'Receipt' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<?php if ( '' === $receipt_url && '' === $purchase->get_receipt_file() ) : ?>
					<p class="smliser-review-help"><?php echo escHtml( sprintf( smliser__( 'The receipt (%s) was deleted after the receipt retention period. See the notes.' ), $purchase->get_receipt_name() ?: 'receipt' ) ); ?></p>
				<?php elseif ( '' === $receipt_url ) : ?>
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'The receipt file is missing from storage.' ); ?></p>
				<?php else : ?>
					<div class="smliser-review-receipt-row">
						<span class="smliser-review-receipt-type"><?php echo escHtml( strtoupper( (string) ( explode( '/', $purchase->get_receipt_mime() )[1] ?? 'file' ) ) ); ?></span>
						<span>
							<strong><?php echo escHtml( $purchase->get_receipt_name() ?: 'receipt' ); ?></strong><br>
							<small><?php echo escHtml( \SmartLicenseServer\Utils\Format::bytes( $receipt_size ) ); ?></small>
						</span>
						<button type="button" class="smliser-btn smliser-surface-btn" data-smliser-receipt
							data-url="<?php echo escAttr( $receipt_url ); ?>"
							data-mime="<?php echo escAttr( $purchase->get_receipt_mime() ); ?>"
							data-pages="<?php echo escAttr( (string) smliser_safe_json_encode( $receipt_pages ) ); ?>"
							data-name="<?php echo escAttr( sprintf( 'purchase-request-%d-receipt.%s', $purchase->get_id(), pathinfo( $purchase->get_receipt_file(), PATHINFO_EXTENSION ) ) ); ?>">
							<i class="ti ti-eye"></i> <?php smliser_esc_html_e( 'View receipt' ); ?>
						</button>
					</div>
					<?php if ( ! $purchase->is_pending() && $receipt_retention > 0 && $purchase->get_reviewed_at() ) : ?>
						<p class="smliser-review-help"><?php echo escHtml( sprintf( smliser__( 'Kept until about %s (%d days after the decision), then deleted automatically. The request stays.' ), \smliser_format_datetime( $purchase->get_reviewed_at()->modify( sprintf( '+%d days', $receipt_retention ) ) ), $receipt_retention ) ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
					</div>
					</section>
				<?php endif; ?>

				<?php if ( 'provider' === $purchase->get_purchase_method() && $purchase->can_confirm_provider_payment() && $can_provider_verify ) : ?>
					<section id="provider-payment-confirmation" class="smliser-panel smliser-app-overview_panel">
					<header class="smliser-app-overview_panel-head"><h2><?php smliser_esc_html_e( 'Verify provider payment and issue the license' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'The server will ask the provider to verify this saved checkout and will issue a license only for one authoritative, settled payment matching the checkout. No transaction ID needs to be entered. If the provider cannot uniquely identify the payment or reports ambiguous results, no license is issued. This does not refund or cancel any payment.' ); ?></p>
					<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['provider_confirm'] ); ?>" data-smliser-form
						data-confirm="<?php smliser_esc_attr_e( 'Ask the provider to verify this checkout. The license is issued only if the server receives an unambiguous successful payment result.' ); ?>">
						<div class="notice" data-smliser-form-message hidden></div>
						<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
						<button type="submit" class="smliser-btn smliser-btn-glass"><i class="ti ti-circle-check"></i> <?php smliser_esc_html_e( 'Verify payment and issue the license' ); ?></button>
					</form>
					</div>
					</section>
				<?php elseif ( 'provider' === $purchase->get_purchase_method() && $purchase->can_confirm_provider_payment() && ! $can_provider_attest ) : ?>
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'This provider does not support authoritative server-side verification for administrator review. Wait for its verified webhook or reconcile the payment with the provider; this record cannot issue a license.' ); ?></p>
				<?php endif; ?>

				<?php if ( 'provider' === $purchase->get_purchase_method() && $purchase->can_confirm_provider_payment() && $can_provider_attest ) : ?>
					<section id="provider-payment-attestation" class="smliser-panel smliser-app-overview_panel">
					<header class="smliser-app-overview_panel-head"><h2><?php smliser_esc_html_e( 'Confirm payment and issue the license' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'Use this separate action only after independently confirming settlement with the payment provider. This records your attestation; it is not provider verification. The system uses the saved checkout data and requires no transaction IDs. Add an audit note explaining how you confirmed the payment.' ); ?></p>
					<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['provider_attest'] ); ?>" data-smliser-form
						data-confirm="<?php smliser_esc_attr_e( 'You are attesting that this payment has settled. The license will be issued and your evidence will be recorded.' ); ?>">
						<div class="notice" data-smliser-form-message hidden></div>
						<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
						<?php if ( '' === trim( $purchase->get_buyer_email() ) ) : ?>
							<label>
								<span><?php smliser_esc_html_e( 'Buyer email for license delivery (required)' ); ?></span>
								<input type="email" name="buyer_email" required maxlength="254" autocomplete="email">
							</label>
						<?php endif; ?>
						<label>
							<span><?php smliser_esc_html_e( 'Payment confirmation evidence (required)' ); ?></span>
							<textarea name="evidence" rows="4" minlength="12" maxlength="2000" required placeholder="<?php smliser_esc_attr_e( 'Describe how and where you confirmed settlement.' ); ?>"></textarea>
						</label>
						<button type="submit" class="smliser-btn smliser-btn-glass"><i class="ti ti-circle-check"></i> <?php smliser_esc_html_e( 'Confirm payment and issue the license' ); ?></button>
					</form>
					</div>
					</section>
				<?php endif; ?>

				<?php if ( $purchase->can_approve() ) : ?>
					<section id="purchase-decision" class="smliser-panel smliser-app-overview_panel">
					<header class="smliser-app-overview_panel-head"><h2><?php smliser_esc_html_e( 'Approve and issue the license' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<?php if ( $purchase->is_pending() ) : ?>
						<p class="smliser-review-help"><?php smliser_esc_html_e( 'Check the receipt against your account for' ); ?> <?php echo escHtml( $purchase->get_price() ?: 'the price shown' ); ?><?php smliser_esc_html_e( '. The decision is emailed to the buyer. A rejected request can still be approved later; an approval is final.' ); ?></p>
					<?php else : ?>
						<p class="smliser-review-help"><?php smliser_esc_html_e( 'This request was rejected. If the payment has since been confirmed (e.g. a resolved dispute), approve it: the license is issued and emailed, and the rejection stays in the notes.' ); ?></p>
					<?php endif; ?>
					<div class="smliser-review-decisions">
						<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['approve'] ); ?>" data-smliser-form>
							<div class="notice" data-smliser-form-message hidden></div>
							<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
							<label>
								<span><?php smliser_esc_html_e( 'Message to the buyer (optional)' ); ?></span>
								<textarea name="message" rows="3" placeholder="<?php smliser_esc_attr_e( 'Sent with the license.' ); ?>"></textarea>
							</label>
							<button type="submit" class="smliser-btn smliser-btn-glass"><i class="ti ti-circle-check"></i> <?php echo escHtml( $purchase->is_pending() ? smliser__( 'Approve and issue the license' ) : smliser__( 'Approve after all and issue the license' ) ); ?></button>
						</form>

						<?php if ( $purchase->can_reject() ) : ?>
							<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['reject'] ); ?>" data-smliser-form>
								<div class="notice" data-smliser-form-message hidden></div>
								<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
								<label>
									<span><?php smliser_esc_html_e( 'Reason (sent to the buyer)' ); ?></span>
									<textarea name="reason" rows="3" required placeholder="<?php smliser_esc_attr_e( 'E.g. no payment matching this receipt was received.' ); ?>"></textarea>
								</label>
								<button type="submit" class="smliser-btn smliser-btn-danger"><i class="ti ti-circle-x"></i> <?php smliser_esc_html_e( 'Reject' ); ?></button>
							</form>
						<?php endif; ?>
					</div>
					</div>
					</section>
				<?php endif; ?>

				<?php if ( 'provider' === $purchase->get_purchase_method() && ! $purchase->get_license_id() && in_array( $purchase->get_status(), [ 'started', 'pending', 'processing' ], true ) ) : ?>
					<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-manage-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-manage-title"><?php smliser_esc_html_e( 'Manage purchase' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'This only changes the local record; it does not cancel, refund or verify a provider payment. A verified payment may still issue a license, and the buyer remains blocked from starting another checkout.' ); ?></p>
					<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['status'] ); ?>" data-smliser-form
						data-confirm="<?php smliser_esc_attr_e( 'This only changes the local record; it does not cancel, refund or verify a provider payment. A verified payment may still issue a license, and the buyer remains blocked from starting another checkout.' ); ?>">
						<div class="notice" data-smliser-form-message hidden></div>
						<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
						<label>
							<span><?php smliser_esc_html_e( 'Status' ); ?></span>
							<select name="status">
								<option value="cancelled"><?php smliser_esc_html_e( 'Cancelled' ); ?></option>
								<option value="failed"><?php smliser_esc_html_e( 'Failed' ); ?></option>
								<option value="expired"><?php smliser_esc_html_e( 'Expired' ); ?></option>
							</select>
						</label>
						<button type="submit" class="smliser-btn smliser-surface-btn"><?php smliser_esc_html_e( 'Update status' ); ?></button>
					</form>
					<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['status'] ); ?>" data-smliser-form
						data-confirm="<?php smliser_esc_attr_e( 'This only changes the local record; it does not cancel, refund or verify a provider payment. A verified payment may still issue a license, and the buyer remains blocked from starting another checkout.' ); ?>">
						<div class="notice" data-smliser-form-message hidden></div>
						<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
						<input type="hidden" name="status" value="cancelled">
						<button type="submit" class="smliser-btn smliser-surface-btn"><?php smliser_esc_html_e( 'Cancel locally' ); ?></button>
					</form>
					</div>
					</section>
				<?php endif; ?>

				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-events-title">
				<header class="smliser-app-overview_panel-head"><h2 id="purchase-events-title"><?php smliser_esc_html_e( 'Purchase events' ); ?></h2></header>
				<div class="smliser-purchase-overview_body">
				<?php if ( [] === $events ) : ?>
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'No events have been recorded yet.' ); ?></p>
				<?php else : ?>
					<ol class="smliser-review-notes">
						<?php foreach ( $events as $event ) : ?>
							<li class="smliser-review-note">
								<p class="smliser-review-note__meta"><strong><?php echo escHtml( $event->get_label() ); ?></strong> · <?php echo escHtml( $purchase::status_label( $event->get_status(), $purchase->get_purchase_method() ) ); ?> · <?php echo escHtml( \smliser_format_datetime( $event->get_created_at(), null, '' ) ); ?><?php if ( $event->get_author_id() ) : ?> · <?php echo escHtml( $authors[ $event->get_author_id() ] ?? smliser__( 'Unknown' ) ); ?><?php endif; ?></p>
								<?php if ( '' !== $event->get_body() ) : ?><p><?php echo nl2br( escHtml( $event->get_body() ) ); ?></p><?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
				</div>
				</section>

				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-notes-title">
				<header class="smliser-app-overview_panel-head"><h2 id="purchase-notes-title"><?php smliser_esc_html_e( 'Notes' ); ?></h2></header>
				<div class="smliser-purchase-overview_body">
				<?php if ( [] === $notes ) : ?>
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'No notes yet.' ); ?></p>
				<?php else : ?>
					<ol class="smliser-review-notes">
						<?php foreach ( $notes as $note ) : ?>
							<li class="smliser-review-note<?php echo $note->is_sent_to_buyer() ? ' is-sent' : ''; ?>">
								<p class="smliser-review-note__meta">
									<strong><?php echo escHtml( $authors[ $note->get_author_id() ] ?? ( 0 === $note->get_author_id() ? 'System' : 'Unknown' ) ); ?></strong>
									· <?php echo escHtml( \smliser_format_datetime( $note->get_created_at(), null, '' ) ); ?>
									· <?php echo escHtml( $note->is_sent_to_buyer() ? smliser__( 'Emailed to the buyer' ) : 'Internal' ); ?>
								</p>
								<p><?php echo nl2br( escHtml( $note->get_body() ) ); ?></p>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>

				<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['note'] ); ?>" data-smliser-form>
					<div class="notice" data-smliser-form-message hidden></div>
					<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
					<label>
						<span><?php smliser_esc_html_e( 'Add a note' ); ?></span>
						<textarea name="note" rows="3" required></textarea>
					</label>
					<label class="smliser-review-check">
						<input type="checkbox" name="notify_buyer" value="1">
						<span><?php smliser_esc_html_e( 'Also email this note to the buyer (' ); ?><?php echo escHtml( $purchase->get_buyer_email() ); ?>)</span>
					</label>
					<button type="submit" class="smliser-btn smliser-surface-btn"><i class="ti ti-note"></i> <?php smliser_esc_html_e( 'Add note' ); ?></button>
				</form>
				</div>
				</section>

				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-delete-title">
				<header class="smliser-app-overview_panel-head"><h2 id="purchase-delete-title"><?php smliser_esc_html_e( 'Delete' ); ?></h2></header>
				<div class="smliser-purchase-overview_body">
				<p class="smliser-review-help">
					<?php if ( $purchase->get_license_id() ) : ?>
						<?php echo escHtml( sprintf( smliser__( 'Deletes this request, its notes and its receipt. License #%d is kept; change or revoke it on its own page.' ), $purchase->get_license_id() ) ); ?>
					<?php else : ?>
						<?php smliser_esc_html_e( 'Deletes this request, its notes and its receipt. The buyer is not told.' ); ?>
					<?php endif; ?>
				</p>
				<?php if ( 'provider' === $purchase->get_purchase_method() ) : ?>
					<p class="smliser-review-help"><?php smliser_esc_html_e( 'Provider payments are not cancelled or refunded. Verified renewals and refunds can still update the existing license; purchase replays will not recreate this record.' ); ?></p>
				<?php endif; ?>
				<p class="smliser-review-help"><?php smliser_esc_html_e( 'Before deleting an unresolved purchase, check the payment with the provider and resolve or refund it. After deletion, even a verified payment cannot issue a license from this checkout, and future checkout attempts may remain blocked.' ); ?></p>
				<form class="smliser-review-form" method="post" action="<?php echo escUrl( $actions['delete'] ); ?>" data-smliser-form
					data-confirm="<?php echo escAttr( sprintf( smliser__( 'Delete purchase request #%d? This cannot be undone.' ), $purchase->get_id() ) ); ?>" data-confirm-label="Delete" data-confirm-danger>
					<div class="notice" data-smliser-form-message hidden></div>
					<input type="hidden" name="request_id" value="<?php echo escAttr( (string) $purchase->get_id() ); ?>">
					<button type="submit" class="smliser-btn smliser-btn-danger"><i class="ti ti-trash"></i> <?php smliser_esc_html_e( 'Delete request' ); ?></button>
				</form>
				</div>
				</section>
			</div>
			<aside class="smliser-app-overview_aside">
				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-buyer-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-buyer-title"><?php smliser_esc_html_e( 'Buyer' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<p><i class="ti ti-user" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_buyer_name() ); ?></p>
					<p><i class="ti ti-mail" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_buyer_email() ); ?></p>
					<p><i class="ti ti-id" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_user_id() ? sprintf( smliser__( 'Signed in as user #%d' ), $purchase->get_user_id() ) : ( $purchase->wants_account() ? smliser__( 'Guest; asked for an account' ) : 'Guest' ) ); ?></p>
					</div>
				</section>
				<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="purchase-product-title">
					<header class="smliser-app-overview_panel-head"><h2 id="purchase-product-title"><?php smliser_esc_html_e( 'Bought' ); ?></h2></header>
					<div class="smliser-purchase-overview_body">
					<p><i class="ti ti-apps" aria-hidden="true"></i> <?php echo escHtml( $app ? $app->get_name() : ( $purchase->get_app_name() ?: smliser__( 'Unknown app' ) ) ); ?></p>
					<p><i class="ti ti-tag" aria-hidden="true"></i> <?php echo escHtml( $purchase->get_tier_name() ?: ( $tier ? $tier->get_name() : sprintf( smliser__( 'Deleted tier #%d' ), $purchase->get_tier_id() ) ) ); ?></p>
					<p><?php smliser_esc_html_e( 'Price shown:' ); ?> <?php echo escHtml( $purchase->get_price() ?: 'N/A' ); ?></p>
					<?php if ( null !== $purchase->get_amount_minor() ) : ?>
						<p><?php smliser_esc_html_e( 'Verified amount (minor units):' ); ?> <?php echo escHtml( sprintf( '%s %d', $purchase->get_currency(), $purchase->get_amount_minor() ) ); ?></p>
					<?php endif; ?>
					</div>
				</section>
			</aside>
		</div>
	<?php endif; ?>
</div>