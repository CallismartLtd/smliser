<?php
/**
 * The themed checkout page shared by payment providers.
 *
 * @author Callistus Nwachukwu
 * @var string   $unavailable   Why the checkout cannot start; empty when ready.
 * @var string   $app_name      The app being purchased.
 * @var string   $tier_name     The pricing tier.
 * @var string   $term          The license term.
 * @var int      $max_sites     Sites per license; -1 for unlimited.
 * @var string[] $features      Features included in the tier.
 * @var string   $price         The price buyers pay.
 * @var string   $buyer_name    The signed-in buyer's name; empty for a guest.
 * @var string   $buyer_email   The signed-in buyer's email; empty for a guest.
 * @var string   $provider_name The payment provider.
 * @var array    $provider_fields Provider-specific fields for the buyer form.
 * @var bool     $manual_payment Whether this provider needs a payment receipt.
 * @var string   $instructions  Manual-payment instructions.
 * @var string   $action        Manual-payment form URL.
 * @var string   $accept        Accepted receipt MIME types.
 * @var int      $max_bytes     Largest receipt in bytes.
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */

if ( '' !== $unavailable ) {
	$this->partial(
		'status',
		[
			'tone'    => 'neutral',
			'diagram' => 'missing',
			'heading' => smliser__( 'Not available' ),
			'message' => $unavailable,
			'actions' => [
				[ 'label' => smliser__( 'Browse the repository' ), 'url' => $this->urls()->repository_url()->url(), 'accent' => true ],
				[ 'label' => smliser__( 'Return to home' ), 'url' => $this->url( '/' )->url() ],
			],
		]
	);
	return;
}

?>
<div class="panel panel-wide">
	<h1 class="panel-heading"><?php smliser_esc_html_e( 'Buy' ); ?> <?php echo escHtml( $app_name ); ?></h1>
	<p class="panel-lead"><?php echo escHtml( $tier_name ); ?></p>

	<dl class="purchase-summary">
		<dt><?php smliser_esc_html_e( 'Price' ); ?></dt>
		<dd><?php echo escHtml( $price ); ?></dd>
		<dt><?php smliser_esc_html_e( 'License term' ); ?></dt>
		<dd><?php echo escHtml( $term ); ?></dd>
		<dt><?php smliser_esc_html_e( 'Sites' ); ?></dt>
		<dd><?php echo escHtml( -1 === $max_sites ? smliser__( 'Unlimited' ) : (string) $max_sites ); ?></dd>
		<?php if ( [] !== $features ) : ?>
			<dt><?php smliser_esc_html_e( 'Includes' ); ?></dt>
			<dd><?php echo escHtml( implode( ', ', $features ) ); ?></dd>
		<?php endif; ?>
	</dl>

	<?php if ( '' !== $provider_name ) : ?>
		<p class="field-hint"><?php echo escHtml( $provider_name ); ?></p>
	<?php endif; ?>

	<?php if ( $manual_payment ) : ?>
		<h2 class="field-label"><?php smliser_esc_html_e( 'How to pay' ); ?></h2>
		<div class="payment-instructions"><?php echo escHtml( $instructions ); ?></div>
	<?php endif; ?>

	<form
		<?php if ( $manual_payment ) : ?>
			method="post" action="<?php echo escUrl( $action ); ?>" enctype="multipart/form-data" data-smliser-form
		<?php else : ?>
			data-smliser-inline-checkout
		<?php endif; ?>
	>
		<?php if ( $manual_payment ) : ?>
			<div class="notice" data-smliser-form-message hidden></div>
		<?php endif; ?>
		<label class="field">
			<span class="field-label"><?php smliser_esc_html_e( 'Name on the license' ); ?></span>
			<input <?php if ( ! $manual_payment ) : ?>id="smliser-checkout-name"<?php endif; ?>
				type="text" name="<?php echo escAttr( $manual_payment ? 'buyer_name' : 'licensee_name' ); ?>"
				autocomplete="name" value="<?php echo escAttr( $buyer_name ); ?>" required>
		</label>
		<label class="field">
			<span class="field-label"><?php smliser_esc_html_e( 'Email address' ); ?></span>
			<input <?php if ( ! $manual_payment ) : ?>id="smliser-checkout-email"<?php endif; ?>
				type="email" name="<?php echo escAttr( $manual_payment ? 'buyer_email' : 'licensee_email' ); ?>"
				autocomplete="email" required value="<?php echo escAttr( $buyer_email ); ?>">
			<span class="field-hint"><?php smliser_esc_html_e( 'The license is sent here.' ); ?></span>
		</label>
		<?php foreach ( $provider_fields as $field ) :
			if ( ! is_array( $field ) ) {
				continue;
			}

			$field_id = $field['id'] ?? '';
			$type     = $field['type'] ?? 'text';
			$label    = $field['label'] ?? '';

			if (
				! is_string( $field_id ) ||
				1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $field_id ) ||
				! is_string( $type ) ||
				! in_array( $type, [ 'text', 'email', 'number', 'url', 'textarea', 'select', 'checkbox' ], true ) ||
				! is_string( $label ) ||
				'' === trim( $label )
			) {
				continue;
			}

			$name        = sprintf( 'provider_fields[%s]', $field_id );
			$input_id    = sprintf( 'smliser-provider-field-%s', $field_id );
			$value       = is_scalar( $field['value'] ?? null ) ? (string) $field['value'] : '';
			$placeholder = is_string( $field['placeholder'] ?? null ) ? $field['placeholder'] : '';
			$description = is_string( $field['description'] ?? null ) ? $field['description'] : '';
			$required    = ! empty( $field['required'] );
			?>
			<label class="field" for="<?php echo escAttr( $input_id ); ?>">
				<span class="field-label"><?php echo escHtml( $label ); ?></span>
				<?php if ( 'textarea' === $type ) : ?>
					<textarea id="<?php echo escAttr( $input_id ); ?>" name="<?php echo escAttr( $name ); ?>" rows="3"
						<?php if ( '' !== $placeholder ) : ?>placeholder="<?php echo escAttr( $placeholder ); ?>"<?php endif; ?>
						<?php if ( $required ) : ?>required<?php endif; ?>><?php echo escHtml( $value ); ?></textarea>
				<?php elseif ( 'select' === $type ) : ?>
					<select id="<?php echo escAttr( $input_id ); ?>" name="<?php echo escAttr( $name ); ?>" <?php if ( $required ) : ?>required<?php endif; ?>>
						<?php foreach ( (array) ( $field['options'] ?? [] ) as $option_value => $option_label ) :
							if ( ! is_scalar( $option_value ) || ! is_string( $option_label ) ) {
								continue;
							}
							?>
							<option value="<?php echo escAttr( (string) $option_value ); ?>" <?php if ( $value === (string) $option_value ) : ?>selected<?php endif; ?>>
								<?php echo escHtml( $option_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php elseif ( 'checkbox' === $type ) : ?>
					<input id="<?php echo escAttr( $input_id ); ?>" type="checkbox" name="<?php echo escAttr( $name ); ?>"
						value="<?php echo escAttr( '' !== $value ? $value : '1' ); ?>"
						<?php if ( ! empty( $field['checked'] ) ) : ?>checked<?php endif; ?>
						<?php if ( $required ) : ?>required<?php endif; ?>>
				<?php else : ?>
					<input id="<?php echo escAttr( $input_id ); ?>" type="<?php echo escAttr( $type ); ?>"
						name="<?php echo escAttr( $name ); ?>" value="<?php echo escAttr( $value ); ?>"
						<?php if ( '' !== $placeholder ) : ?>placeholder="<?php echo escAttr( $placeholder ); ?>"<?php endif; ?>
						<?php if ( $required ) : ?>required<?php endif; ?>>
				<?php endif; ?>
				<?php if ( '' !== $description ) : ?>
					<span class="field-hint"><?php echo escHtml( $description ); ?></span>
				<?php endif; ?>
			</label>
		<?php endforeach; ?>
		<?php if ( $manual_payment ) : ?>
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
				<textarea name="note" rows="3"></textarea>
			</label>
			<button type="submit" class="btn btn-accent btn-block"><?php smliser_esc_html_e( 'Send for review' ); ?></button>
		<?php else : ?>
			<p
				data-smliser-checkout-status
				data-verifying-message="<?php echo escAttr( smliser__( 'We received your payment. Verifying it now...' ) ); ?>"
				class="notice"
				role="status"
				aria-live="polite"
				hidden
			></p>
			<button type="button" class="btn btn-block" data-smliser-checkout-verify hidden><?php smliser_esc_html_e( 'Retry verification' ); ?></button>
			<button type="submit" class="btn btn-accent btn-block"><?php smliser_esc_html_e( 'Continue' ); ?></button>
		<?php endif; ?>
	</form>

	<section data-smliser-checkout-result hidden>
		<p><?php smliser_esc_html_e( 'Your license has been successfully issued. Below are your license details. Please keep this information safe.' ); ?></p>
		<strong><?php smliser_esc_html_e( 'License Key' ); ?></strong>
		<code data-smliser-license-key></code>
		<strong><?php smliser_esc_html_e( 'Service ID' ); ?></strong>
		<code data-smliser-license-service-id></code>
		<p><a class="btn btn-block" data-smliser-license-document hidden><?php smliser_esc_html_e( 'Download license document' ); ?></a></p>
		<p><a class="btn btn-block" data-smliser-app-download hidden><?php smliser_esc_html_e( 'Download app' ); ?></a></p>
		<p><?php smliser_esc_html_e( 'Download links expire after 7 days.' ); ?></p>
		<p data-smliser-create-account-message hidden><?php smliser_esc_html_e( 'Create an account to find this license in your dashboard. Verify this email address after signing up.' ); ?></p>
		<p><a class="btn btn-block" data-smliser-create-account hidden><?php smliser_esc_html_e( 'Create my account' ); ?></a></p>
	</section>
</div>
