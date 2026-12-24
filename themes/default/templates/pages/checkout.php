<?php
/**
 * The checkout: a tier's page, a purchase's page, or why neither can be shown.
 *
 * Every view:
 * @var string $view          "checkout", "purchase" or "unavailable".
 *
 * "unavailable":
 * @var string $message       Why there is nothing to buy or see.
 *
 * "checkout" and "purchase":
 * @var string $app_name      The app being bought.
 * @var array{id: int, name: string, term: string, max_sites: int, features: string[], prices: list<array{currency: string, formatted: string}>, recurring: bool, starts_at: ?DateTimeImmutable} $tier
 *
 * "checkout":
 * @var bool   $free          Whether the tier is free.
 * @var list<array{provider_id: string, name: string, description: string, icon: string, currencies: string[], recurring: bool}> $onsite
 * @var list<array{provider_id: string, name: string, price: string, url: string}>            $remote
 * @var bool   $signed_in
 * @var bool   $email_verified
 * @var string $buyer_name
 * @var string $buyer_email
 * @var ?array{id: int, end_date: ?DateTimeImmutable} $renew The license being renewed.
 * @var string $start_url
 * @var string $claim_url
 * @var string $login_url
 * @var string $signup_url
 *
 * "purchase":
 * @var array<string, mixed> $purchase     See CheckoutActions::purchase_page().
 * @var array<string, string> $urls        pay, verify, receipt, cancel, checkout, licenses.
 * @var string $instructions               How to pay a manual payment.
 * @var string $accept                     Accepted receipt types.
 * @var int    $max_bytes                  Largest receipt.
 * @var ?array{license_document_url: string, app_download_url: string, account_signup_url: string, expires_at: string} $delivery
 * @var ?DateTimeImmutable $license_end    The license's end date after a completed purchase.
 *
 * @author Callistus Nwachukwu
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.checkout.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

if ( 'unavailable' === $view ) {
	$actions = [
		[ 'label' => smliser__( 'Browse the repository' ), 'url' => $this->urls()->repository_url()->url(), 'accent' => true ],
		[ 'label' => smliser__( 'Return to home' ), 'url' => $this->url( '/' )->url() ],
	];

	if ( isset( $login_url ) && '' !== $login_url ) {
		$actions[] = [ 'label' => smliser__( 'Sign in' ), 'url' => $login_url ];
	}

	$this->partial(
		'status',
		[
			'tone'    => 'neutral',
			'diagram' => 'missing',
			'heading' => smliser__( 'Not available' ),
			'message' => $message,
			'actions' => $actions,
		]
	);
	return;
}

// Days as the site shows them, in its timezone.
$date = static fn ( ?DateTimeImmutable $at ) : string => smliser_format_date( $at );
?>
<div class="panel panel-wide" data-smliser-checkout>
	<h1 class="panel-heading">
		<?php
		/* translators: %s: app name. */
		echo escHtml( sprintf( smliser__( 'Buy %s' ), $app_name ) );
?>
	</h1>
	<p class="panel-lead"><?php echo escHtml( $tier['name'] ); ?></p>

	<dl class="purchase-summary">
		<?php if ( 'checkout' === $view ) : ?>
			<dt><?php smliser_esc_html_e( 'Price' ); ?></dt>
			<dd data-smliser-checkout-price>
				<?php if ( $free ) : ?>
					<?php smliser_esc_html_e( 'Free' ); ?>
				<?php elseif ( [] !== $tier['prices'] ) : ?>
					<?php echo escHtml( implode( ' / ', array_column( $tier['prices'], 'formatted' ) ) ); ?>
				<?php else : ?>
					<?php smliser_esc_html_e( 'Set by the store' ); ?>
				<?php endif; ?>
			</dd>
		<?php else : ?>
			<dt><?php smliser_esc_html_e( 'Price' ); ?></dt>
			<dd><?php echo escHtml( (string) $purchase['price'] ); ?></dd>
			<dt><?php smliser_esc_html_e( 'Status' ); ?></dt>
			<dd data-smliser-purchase-status><?php echo escHtml( (string) $purchase['status_label'] ); ?></dd>
			<dt><?php smliser_esc_html_e( 'Payment method' ); ?></dt>
			<dd><?php echo escHtml( (string) $purchase['provider_name'] ); ?></dd>
		<?php endif; ?>
		<?php if ( '' !== $tier['term'] ) : ?>
			<dt><?php smliser_esc_html_e( 'License term' ); ?></dt>
			<dd>
				<?php echo escHtml( $tier['term'] ); ?>
				<?php
				// On a tier's page the buyer has not chosen yet: claim automatic renewal
				// only when every way to pay renews; otherwise each option says so.
				$renews = 'checkout' === $view
					? $tier['recurring'] && [] !== $onsite && [] === array_filter( $onsite, static fn ( array $option ) : bool => ! $option['recurring'] )
					: $tier['recurring'];
			?>
				<?php if ( $renews ) : ?>
					<?php smliser_esc_html_e( '(renews automatically)' ); ?>
				<?php endif; ?>
			</dd>
		<?php endif; ?>
		<?php if ( $tier['starts_at'] && $tier['starts_at'] > new DateTimeImmutable() ) : ?>
			<dt><?php smliser_esc_html_e( 'License starts' ); ?></dt>
			<dd><?php echo escHtml( $date( $tier['starts_at'] ) ); ?></dd>
		<?php endif; ?>
		<?php if ( 0 !== $tier['max_sites'] ) : ?>
			<dt><?php smliser_esc_html_e( 'Sites' ); ?></dt>
			<dd><?php echo escHtml( -1 === $tier['max_sites'] ? smliser__( 'Unlimited' ) : (string) $tier['max_sites'] ); ?></dd>
		<?php endif; ?>
		<?php if ( [] !== $tier['features'] ) : ?>
			<dt><?php smliser_esc_html_e( 'Includes' ); ?></dt>
			<dd><?php echo escHtml( implode( ', ', $tier['features'] ) ); ?></dd>
		<?php endif; ?>
	</dl>

	<?php if ( 'checkout' === $view ) : ?>

		<?php if ( null !== $renew ) : ?>
			<p class="notice">
				<?php
		echo escHtml( $renew['end_date']
			/* translators: %s: the license's current end date. */
			? sprintf( smliser__( 'This purchase renews your license. It now ends on %s.' ), $date( $renew['end_date'] ) )
			: smliser__( 'This purchase renews your license.' ) );
			?>
			</p>
		<?php endif; ?>

		<?php if ( $free ) : ?>
			<?php if ( ! $signed_in ) : ?>
				<p><?php smliser_esc_html_e( 'Sign in or create an account to get this license.' ); ?></p>
				<p class="smliser-choice-buttons">
					<a class="btn btn-accent" href="<?php echo escUrl( $login_url ); ?>"><?php smliser_esc_html_e( 'Sign in' ); ?></a>
					<?php if ( ! $registration_disabled ) : ?>
						<a class="btn" href="<?php echo escUrl( $signup_url ); ?>"><?php smliser_esc_html_e( 'Create an account' ); ?></a>
					<?php endif; ?>
				</p>
			<?php elseif ( ! $email_verified ) : ?>
				<p class="notice"><?php smliser_esc_html_e( 'Verify your email address to get this license.' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo escUrl( $claim_url ); ?>" data-smliser-form>
					<div class="notice" data-smliser-form-message hidden></div>
					<button type="submit" class="btn btn-accent btn-block"><?php smliser_esc_html_e( 'Get it free' ); ?></button>
				</form>
			<?php endif; ?>
		<?php else : ?>

			<?php if ( [] !== $onsite ) : ?>
				<form method="post" action="<?php echo escUrl( $start_url ); ?>" data-smliser-checkout-start>
					<div class="notice" data-smliser-checkout-message role="status" aria-live="polite" hidden></div>
					<?php if ( null !== $renew ) : ?>
						<input type="hidden" name="renew" value="<?php echo escAttr( (string) $renew['id'] ); ?>">
					<?php endif; ?>

					<?php if ( ! $signed_in ) : ?>
						<label class="field">
							<span class="field-label"><?php smliser_esc_html_e( 'Name on the license' ); ?></span>
							<input type="text" name="buyer_name" autocomplete="name" maxlength="191" required>
						</label>
						<label class="field">
							<span class="field-label"><?php smliser_esc_html_e( 'Email address' ); ?></span>
							<input type="email" name="buyer_email" autocomplete="email" maxlength="254" required>
							<span class="field-hint"><?php smliser_esc_html_e( 'The license is sent here.' ); ?></span>
						</label>
						<p class="field-hint">
							<a href="<?php echo escUrl( $login_url ); ?>"><?php smliser_esc_html_e( 'Have an account? Sign in to find the license in your dashboard.' ); ?></a>
						</p>
					<?php else : ?>
						<p class="field-hint">
							<?php
						/* translators: 1: buyer name, 2: buyer email. */
						echo escHtml( sprintf( smliser__( 'The license is issued to %1$s (%2$s).' ), $buyer_name, $buyer_email ) );
						?>
						</p>
					<?php endif; ?>

					<?php if ( count( $tier['prices'] ) > 1 ) : ?>
						<label class="field">
							<span class="field-label"><?php smliser_esc_html_e( 'Currency' ); ?></span>
							<select name="currency" required data-prices="<?php echo escAttr( (string) json_encode( array_column( $tier['prices'], 'formatted', 'currency' ) ) ); ?>">
								<?php foreach ( $tier['prices'] as $price ) : ?>
									<option value="<?php echo escAttr( $price['currency'] ); ?>"><?php echo escHtml( $price['formatted'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
					<?php elseif ( [] !== $tier['prices'] ) : ?>
						<input type="hidden" name="currency" value="<?php echo escAttr( $tier['prices'][0]['currency'] ); ?>">
					<?php endif; ?>

					<fieldset class="field">
						<legend class="field-label"><?php smliser_esc_html_e( 'Pay with' ); ?></legend>
						<?php foreach ( $onsite as $index => $option ) : ?>
							<label class="choice" data-currencies="<?php echo escAttr( implode( ',', $option['currencies'] ) ); ?>">
								<input type="radio" name="provider_id" value="<?php echo escAttr( $option['provider_id'] ); ?>" <?php echo 0 === $index ? 'checked' : ''; ?> required>
								<img class="choice-icon" src="<?php echo escUrl( $option['icon'] ); ?>" alt="" width="28" height="28" loading="lazy">
								<span class="choice-body">
									<span class="choice-name"><?php echo escHtml( $option['name'] ); ?></span>
									<?php if ( '' !== $option['description'] ) : ?>
										<small class="field-hint"><?php echo escHtml( $option['description'] ); ?></small>
									<?php endif; ?>
									<?php if ( $tier['recurring'] ) : ?>
										<small class="field-hint" data-smliser-renewal="<?php echo $option['recurring'] ? 'automatic' : 'manual'; ?>">
											<?php echo escHtml( $option['recurring'] ? smliser__( 'Renews automatically' ) : smliser__( 'Pay one term at a time; renew from My licenses' ) ); ?>
										</small>
									<?php endif; ?>
								</span>
							</label>
						<?php endforeach; ?>
					</fieldset>

					<button type="submit" class="btn btn-accent btn-block"><?php smliser_esc_html_e( 'Continue to payment' ); ?></button>
				</form>
			<?php endif; ?>

			<?php if ( [] !== $remote ) : ?>
				<section class="record-message">
					<h2 class="field-label"><?php echo escHtml( [] !== $onsite ? smliser__( 'Or buy from a store' ) : smliser__( 'Buy from a store' ) ); ?></h2>
					<ul class="plain-list">
						<?php foreach ( $remote as $store ) : ?>
							<li>
								<a class="btn btn-block" href="<?php echo escUrl( $store['url'] ); ?>" rel="noopener" target="_blank">
									<?php echo escHtml( '' !== $store['price'] ? sprintf( '%s: %s', $store['name'], $store['price'] ) : $store['name'] ); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
					<p class="field-hint"><?php smliser_esc_html_e( 'The store sells the license at its own price and sends it to you.' ); ?></p>
				</section>
			<?php endif; ?>
		<?php endif; ?>

	<?php else : /* purchase */ ?>

		<?php if ( 'completed' === $purchase['status'] ) : ?>
			<section class="record-message">
				<?php if ( $purchase['renewal'] ) : ?>
					<p>
						<?php
						echo escHtml( $license_end
						/* translators: %s: the license's new end date. */
						? sprintf( smliser__( 'Your license was renewed. It now ends on %s.' ), $date( $license_end ) )
						: smliser__( 'Your license was renewed.' ) );
					?>
					</p>
				<?php else : ?>
					<p><?php smliser_esc_html_e( 'Your purchase was successful. Your license details were sent to your email address.' ); ?></p>
				<?php endif; ?>
				<?php if ( $delivery ) : ?>
					<?php if ( '' !== $delivery['expires_at'] ) : ?>
						<p class="field-hint">
							<?php
						/* translators: %s: date and time the download links expire. */
						echo escHtml( sprintf( smliser__( 'Download links expire on %s.' ), $delivery['expires_at'] ) );
						?>
						</p>
					<?php endif; ?>
					<p class="smliser-choice-buttons">
						<a class="btn" href="<?php echo escUrl( $delivery['license_document_url'] ); ?>"><?php smliser_esc_html_e( 'Download license document' ); ?></a>
						<?php if ( '' !== $delivery['app_download_url'] ) : ?>
							<a class="btn btn-accent" href="<?php echo escUrl( $delivery['app_download_url'] ); ?>"><?php smliser_esc_html_e( 'Download app' ); ?></a>
						<?php endif; ?>
					</p>
					<?php if ( '' !== $delivery['account_signup_url'] ) : ?>
						<p>
							<?php smliser_esc_html_e( 'Create an account to find this license in your dashboard. Verify this email address after signing up.' ); ?>
							<a href="<?php echo escUrl( $delivery['account_signup_url'] ); ?>"><?php smliser_esc_html_e( 'Create my account' ); ?></a>
						</p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $signed_in ) ) : ?>
					<p><a href="<?php echo escUrl( $urls['licenses'] ); ?>"><?php smliser_esc_html_e( 'Go to my licenses' ); ?></a></p>
				<?php endif; ?>
			</section>

		<?php elseif ( 'started' === $purchase['status'] && $purchase['manual'] ) : ?>
			<h2 class="field-label"><?php smliser_esc_html_e( 'How to pay' ); ?></h2>
			<div class="payment-instructions"><?php echo nl2br( escHtml( $instructions ) ); ?></div>

			<form method="post" action="<?php echo escUrl( $urls['receipt'] ); ?>" enctype="multipart/form-data" data-smliser-form>
				<div class="notice" data-smliser-form-message hidden></div>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Payment reference (optional)' ); ?></span>
					<input type="text" name="payment_reference" maxlength="255">
				</label>
				<div class="field">
					<span class="field-label" id="receipt-label"><?php smliser_esc_html_e( 'Payment receipt' ); ?></span>
					<input type="file" name="receipt" accept="<?php echo escAttr( $accept ); ?>" required aria-labelledby="receipt-label"
						data-smliser-uploader data-max-size="<?php echo escAttr( (string) $max_bytes ); ?>" data-label="<?php smliser_esc_attr_e( 'Drop your receipt here or click to choose' ); ?>">
				</div>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Note (optional)' ); ?></span>
					<textarea name="note" rows="3" maxlength="2000"></textarea>
				</label>
				<button type="submit" class="btn btn-accent btn-block"><?php smliser_esc_html_e( 'Send for review' ); ?></button>
			</form>

		<?php elseif ( $purchase['awaits_review'] ) : ?>
			<p class="notice"><?php smliser_esc_html_e( 'Your receipt is waiting for review. We will email you once it is decided.' ); ?></p>

		<?php elseif ( 'started' === $purchase['status'] ) : ?>
			<p><?php smliser_esc_html_e( 'Your payment was not completed yet. Continue to payment, or check again if you already paid.' ); ?></p>
			<button type="button" class="btn btn-accent btn-block" data-smliser-checkout-pay data-url="<?php echo escUrl( $urls['pay'] ); ?>"><?php smliser_esc_html_e( 'Continue to payment' ); ?></button>

		<?php elseif ( 'pending' === $purchase['status'] ) : ?>
			<p class="notice"><?php smliser_esc_html_e( 'Your payment is still being processed. We will email your license once it is confirmed.' ); ?></p>

		<?php elseif ( 'rejected' === $purchase['status'] ) : ?>
			<p class="notice"><?php smliser_esc_html_e( 'The payment for this purchase was not accepted.' ); ?></p>
			<?php if ( '' !== $purchase['review_note'] ) : ?>
				<blockquote><?php echo nl2br( escHtml( (string) $purchase['review_note'] ) ); ?></blockquote>
			<?php endif; ?>

		<?php elseif ( 'failed' === $purchase['status'] ) : ?>
			<p class="notice"><?php smliser_esc_html_e( 'The payment did not go through.' ); ?></p>

		<?php elseif ( 'refunded' === $purchase['status'] ) : ?>
			<p class="notice"><?php smliser_esc_html_e( 'This purchase was refunded and its license was revoked.' ); ?></p>

		<?php else : ?>
			<p class="notice"><?php smliser_esc_html_e( 'This purchase was cancelled.' ); ?></p>
		<?php endif; ?>

		<?php if ( $purchase['checkable'] ) : ?>
			<div data-smliser-checkout-verify data-url="<?php echo escUrl( $urls['verify'] ); ?>" data-auto="<?php echo in_array( $purchase['status'], [ 'started', 'pending' ], true ) ? '1' : '0'; ?>">
				<p class="notice" data-smliser-checkout-message role="status" aria-live="polite" hidden></p>
				<button type="button" class="btn btn-block"><?php smliser_esc_html_e( 'Check payment' ); ?></button>
			</div>
		<?php endif; ?>

		<?php if ( $purchase['cancellable'] ) : ?>
			<form method="post" action="<?php echo escUrl( $urls['cancel'] ); ?>" data-smliser-form
				data-confirm="<?php smliser_esc_attr_e( 'Cancel this purchase? This does not cancel or refund any payment you made.' ); ?>"
				data-confirm-label="<?php smliser_esc_attr_e( 'Cancel purchase' ); ?>" data-confirm-danger>
				<div class="notice" data-smliser-form-message hidden></div>
				<button type="submit" class="btn btn-small"><?php smliser_esc_html_e( 'Cancel purchase' ); ?></button>
			</form>
		<?php endif; ?>

		<?php if ( in_array( $purchase['status'], [ 'failed', 'cancelled', 'rejected' ], true ) ) : ?>
			<p><a class="btn btn-block" href="<?php echo escUrl( $urls['checkout'] ); ?>"><?php smliser_esc_html_e( 'Start a new purchase' ); ?></a></p>
		<?php endif; ?>

	<?php endif; ?>

	<?php
	// The payment panel: a hidden dialog the widget providers mount into
	// (assets/js/checkout.js, CheckoutSession::container). Hidden by default,
	// revealed when a provider asks for it, emptied and hidden again when the
	// session ends. The checkout and purchase views share one panel.
?>
	<div class="smliser-checkout-panel" data-smliser-checkout-panel role="dialog" aria-modal="true" aria-labelledby="smliser-checkout-panel-title" hidden>
		<div class="smliser-checkout-panel__backdrop" data-smliser-checkout-panel-backdrop></div>
		<div class="smliser-checkout-panel__dialog" role="document">
			<header class="smliser-checkout-panel__head">
				<h2 class="smliser-checkout-panel__title" id="smliser-checkout-panel-title"><?php smliser_esc_html_e( 'Complete your payment' ); ?></h2>
				<button type="button" class="smliser-checkout-panel__close" data-smliser-checkout-panel-close aria-label="<?php smliser_esc_attr_e( 'Close the payment window' ); ?>">
					<span aria-hidden="true">&times;</span>
				</button>
			</header>
			<div class="smliser-checkout-panel__body" data-smliser-checkout-panel-body tabindex="-1"></div>
		</div>
	</div>
</div>
<?php $this->slot( 'pages.checkout.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
