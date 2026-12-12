<?php
/**
 * Selling one app: whether it is for sale, its pricing tiers and the tier form.
 *
 * @author Callistus Nwachukwu
 * @var array{name: string, type: string, id: int, url: string} $app
 * @var array{exists: bool, enabled: bool} $monetization
 * @var list<array<string, mixed>> $tiers   Monetization\TierEditor::tier_summary() plus edit_url.
 * @var array<string, mixed>       $form    Monetization\TierEditor::form_values().
 * @var list<array{provider_id: string, name: string, kind: string, ready: bool, currencies: list<string>,
 *     recurring: bool, schema: array<string, array<string, mixed>>}> $choices The ways to pay a tier can list.
 * @var array<string, string> $term_units
 * @var array{status: bool, save: bool, delete: bool} $can
 * @var array{save: string, status: string, delete: string} $actions
 * @var string $new_url The page without a tier being edited.
 * @var string $back_url The app's page.
 * @var string $sales_url The app owner's sales ledger.
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */

$hidden = static function ( array $fields ) : void {
	foreach ( $fields as $name => $value ) {
		printf( '<input type="hidden" name="%s" value="%s">', escAttr( $name ), escAttr( (string) $value ) );
	}
};
$app_ref = [ 'app_type' => $app['type'], 'app_id' => $app['id'] ];
$on_sale = $monetization['enabled'] && [] !== $tiers;
$editing = $form['id'] > 0;

/**
 * One field a provider asks for in a tier's offer.
 *
 * @param string               $provider Provider ID.
 * @param string               $key      Field key.
 * @param array<string, mixed> $field    Its schema (MonetizationProviderInterface::get_offer_schema()).
 * @param mixed                $value    Its current value.
 */
$provider_field = static function ( string $provider, string $key, array $field, mixed $value ) : void {
	$id       = sprintf( 'offers_%s_%s', $provider, $key );
	$name     = sprintf( 'offers[%s][%s]', $provider, $key );
	$type     = (string) ( $field['type'] ?? 'text' );
	// Checked when the tier is saved, and only for the ways to pay that are ticked.
	$required = ! empty( $field['required'] ) ? ' aria-required="true"' : '';
	$value    = is_scalar( $value ) ? (string) $value : '';
	?>
	<label class="<?php echo 'checkbox' === $type ? 'check' : 'field'; ?>" for="<?php echo escAttr( $id ); ?>">
		<?php if ( 'checkbox' === $type ) : ?>
			<input type="hidden" name="<?php echo escAttr( $name ); ?>" value="0">
			<input type="checkbox" id="<?php echo escAttr( $id ); ?>" name="<?php echo escAttr( $name ); ?>" value="1"<?php echo '' !== $value && '0' !== $value ? ' checked' : ''; ?>>
			<span><?php echo escHtml( (string) ( $field['label'] ?? $key ) ); ?></span>
		<?php else : ?>
			<span class="field-label"><?php echo escHtml( (string) ( $field['label'] ?? $key ) ); ?></span>
			<?php if ( 'select' === $type ) : ?>
				<select id="<?php echo escAttr( $id ); ?>" name="<?php echo escAttr( $name ); ?>"<?php echo $required; ?>>
					<?php foreach ( (array) ( $field['options'] ?? [] ) as $option => $label ) : ?>
						<option value="<?php echo escAttr( (string) $option ); ?>"<?php echo (string) $option === $value ? ' selected' : ''; ?>><?php echo escHtml( (string) $label ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php elseif ( 'textarea' === $type ) : ?>
				<textarea id="<?php echo escAttr( $id ); ?>" name="<?php echo escAttr( $name ); ?>" rows="3"<?php echo $required; ?>><?php echo escHtml( $value ); ?></textarea>
			<?php else : ?>
				<input type="<?php echo escAttr( in_array( $type, [ 'number', 'url', 'email' ], true ) ? $type : 'text' ); ?>" id="<?php echo escAttr( $id ); ?>" name="<?php echo escAttr( $name ); ?>" value="<?php echo escAttr( $value ); ?>"<?php echo $required; ?>>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( '' !== (string) ( $field['description'] ?? '' ) ) : ?>
			<span class="field-hint"><?php echo escHtml( (string) $field['description'] ); ?></span>
		<?php endif; ?>
	</label>
	<?php
};
?>
<p class="dash-lead"><a href="<?php echo escUrl( $back_url ); ?>">&larr; <?php echo escHtml( $app['name'] ); ?></a></p>

<div class="record">
	<div class="record-head">
		<div>
			<h3><?php echo escHtml( $app['name'] ); ?></h3>
			<span class="muted"><?php echo escHtml( $on_sale ? smliser__( 'Buyers can buy a license for any tier below.' ) : smliser__( 'Buyers cannot buy this app now.' ) ); ?></span>
		</div>
		<span class="badge" data-tone="<?php echo escAttr( $on_sale ? 'success' : 'neutral' ); ?>"><?php echo escHtml( $on_sale ? smliser__( 'For sale' ) : smliser__( 'Not for sale' ) ); ?></span>
	</div>
	<p><a class="btn btn-small" href="<?php echo escUrl( $sales_url ); ?>"><?php smliser_esc_html_e( 'View sales' ); ?></a></p>

	<?php if ( $can['status'] && $monetization['exists'] && [] !== $tiers ) : ?>
		<form method="post" action="<?php echo escUrl( $actions['status'] ); ?>" data-smliser-form>
			<?php $hidden( $app_ref + [ 'enabled' => $monetization['enabled'] ? '0' : '1' ] ); ?>
			<div class="notice" data-smliser-form-message hidden></div>
			<button type="submit" class="btn btn-small"><?php echo escHtml( $monetization['enabled'] ? smliser__( 'Stop selling' ) : smliser__( 'Start selling' ) ); ?></button>
		</form>
	<?php endif; ?>
</div>

<section class="dash-section" aria-labelledby="tiers-title">
	<h2 id="tiers-title"><?php smliser_esc_html_e( 'Pricing tiers' ); ?></h2>

	<?php if ( [] === $tiers ) : ?>
		<p class="muted"><?php smliser_esc_html_e( 'No pricing tiers yet. Add the first one below, then start selling.' ); ?></p>
	<?php else : ?>
		<ul class="records">
			<?php foreach ( $tiers as $tier ) : ?>
				<li class="record">
					<div class="record-head">
						<div>
							<h3><?php echo escHtml( $tier['name'] ); ?></h3>
							<span class="muted"><?php echo escHtml( '' !== $tier['price'] ? $tier['price'] : smliser__( 'No price' ) ); ?></span>
						</div>
						<?php if ( $tier['id'] === $form['id'] ) : ?>
							<span class="badge" data-tone="neutral"><?php smliser_esc_html_e( 'Editing' ); ?></span>
						<?php elseif ( $tier['archived'] ) : ?>
							<span class="badge" data-tone="neutral"><?php smliser_esc_html_e( 'Archived' ); ?></span>
						<?php elseif ( ! $tier['for_sale'] ) : ?>
							<span class="badge" data-tone="warning"><?php smliser_esc_html_e( 'Not for sale' ); ?></span>
						<?php endif; ?>
					</div>
					<dl class="record-facts">
						<div>
							<dt><?php smliser_esc_html_e( 'Term' ); ?></dt>
							<dd><?php echo escHtml( $tier['recurring'] ? sprintf( /* translators: %s: license term, such as "1 year". */ smliser__( '%s, renews automatically' ), $tier['term'] ) : $tier['term'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Sites' ); ?></dt>
							<dd><?php echo escHtml( $tier['sites'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Ways to pay' ); ?></dt>
							<dd><?php echo escHtml( [] !== $tier['offered_by'] ? implode( ', ', $tier['offered_by'] ) : smliser__( 'None' ) ); ?></dd>
						</div>
						<?php if ( '' !== $tier['starts_at'] ) : ?>
							<div>
								<dt><?php smliser_esc_html_e( 'Licenses start' ); ?></dt>
								<dd><?php echo escHtml( $tier['starts_at'] ); ?></dd>
							</div>
						<?php endif; ?>
						<?php if ( [] !== $tier['features'] ) : ?>
							<div>
								<dt><?php smliser_esc_html_e( 'Features' ); ?></dt>
								<dd><?php echo escHtml( implode( ', ', $tier['features'] ) ); ?></dd>
							</div>
						<?php endif; ?>
					</dl>
					<?php if ( $can['save'] || $can['delete'] ) : ?>
						<div class="record-actions">
							<?php if ( $can['save'] ) : ?>
								<a class="btn btn-small" href="<?php echo escUrl( $tier['edit_url'] ); ?>#tier-form-title"><?php smliser_esc_html_e( 'Edit' ); ?></a>
							<?php endif; ?>
							<?php if ( '' !== $tier['checkout_url'] ) : ?>
								<a class="btn btn-small" href="<?php echo escUrl( $tier['checkout_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php smliser_esc_html_e( 'Checkout page' ); ?></a>
							<?php endif; ?>
							<?php if ( $can['delete'] ) : ?>
								<form method="post" action="<?php echo escUrl( $actions['delete'] ); ?>" data-smliser-form
									data-confirm="<?php /* translators: %s: tier name. */ echo escAttr( sprintf( smliser__( 'Delete the pricing tier "%s"? Licenses already sold from it keep working.' ), $tier['name'] ) ); ?>"
									data-confirm-label="<?php smliser_esc_attr_e( 'Delete tier' ); ?>" data-confirm-danger>
									<?php $hidden( $app_ref + [ 'tier_id' => $tier['id'] ] ); ?>
									<div class="notice" data-smliser-form-message hidden></div>
									<button type="submit" class="btn btn-small"><?php smliser_esc_html_e( 'Delete' ); ?></button>
								</form>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>

<?php if ( $can['save'] ) : ?>
	<section class="dash-section" aria-labelledby="tier-form-title">
		<h2 id="tier-form-title"><?php echo escHtml( $editing ? sprintf( /* translators: %s: tier name. */ smliser__( 'Edit "%s"' ), $form['name'] ) : smliser__( 'Add a pricing tier' ) ); ?></h2>

		<form class="dash-form dash-form-wide" method="post" action="<?php echo escUrl( $actions['save'] ); ?>" data-smliser-form>
			<?php $hidden( $app_ref + [ 'tier_id' => $form['id'] ] ); ?>
			<div class="notice" data-smliser-form-message hidden></div>

			<label class="field">
				<span class="field-label"><?php smliser_esc_html_e( 'Name' ); ?></span>
				<input type="text" name="tier_name" value="<?php echo escAttr( $form['name'] ); ?>" placeholder="<?php smliser_esc_attr_e( 'Single site' ); ?>" required>
			</label>

			<div class="field-row">
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'License term' ); ?></span>
					<select name="term_unit">
						<?php foreach ( $term_units as $unit => $label ) : ?>
							<option value="<?php echo escAttr( $unit ); ?>"<?php echo $unit === $form['term_unit'] ? ' selected' : ''; ?>><?php echo escHtml( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Length' ); ?></span>
					<input type="number" name="term_length" min="1" value="<?php echo escAttr( (string) $form['term_length'] ); ?>">
					<span class="field-hint"><?php smliser_esc_html_e( 'Ignored for a lifetime license.' ); ?></span>
				</label>
			</div>

			<label class="field">
				<span class="field-label"><?php smliser_esc_html_e( 'Sites per license' ); ?></span>
				<input type="number" name="max_sites" min="1" value="<?php echo escAttr( $form['max_sites'] ); ?>" placeholder="<?php smliser_esc_attr_e( 'Unlimited' ); ?>">
				<span class="field-hint"><?php smliser_esc_html_e( 'Leave empty for unlimited sites.' ); ?></span>
			</label>

			<label class="field">
				<span class="field-label"><?php smliser_esc_html_e( 'Features' ); ?></span>
				<textarea name="features" rows="3" placeholder="<?php smliser_esc_attr_e( 'One per line' ); ?>"><?php echo escHtml( $form['features'] ); ?></textarea>
			</label>

			<label class="field">
				<span class="field-label"><?php smliser_esc_html_e( 'Licenses start' ); ?></span>
				<input type="date" name="starts_at" value="<?php echo escAttr( $form['starts_at'] ); ?>">
				<span class="field-hint"><?php smliser_esc_html_e( 'Optional. Licenses issued before this date start on it, for a launch date or a trial that begins later. Leave empty to start each license when it is issued.' ); ?></span>
			</label>

			<fieldset class="dash-fieldset">
				<legend><?php smliser_esc_html_e( 'Price' ); ?></legend>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Pricing' ); ?></span>
					<select name="pricing" data-fieldset-switch>
						<option value="paid"<?php echo 'paid' === $form['pricing'] ? ' selected' : ''; ?>><?php smliser_esc_html_e( 'Paid' ); ?></option>
						<option value="free"<?php echo 'free' === $form['pricing'] ? ' selected' : ''; ?>><?php smliser_esc_html_e( 'Free: signed-in buyers get a license at no cost' ); ?></option>
					</select>
				</label>
				<fieldset class="dash-subfieldset" data-fieldset-for="pricing" data-fieldset-value="paid"<?php echo 'paid' === $form['pricing'] ? '' : ' disabled hidden'; ?>>
					<?php foreach ( $form['prices'] as $index => $price ) : ?>
						<div class="field-row">
							<label class="field">
								<span class="field-label"><?php smliser_esc_html_e( 'Currency' ); ?></span>
								<input type="text" name="prices[<?php echo escAttr( (string) $index ); ?>][currency]" id="prices_<?php echo escAttr( (string) $index ); ?>" value="<?php echo escAttr( $price['currency'] ); ?>" maxlength="3" pattern="[A-Za-z]{3}" placeholder="USD">
							</label>
							<label class="field">
								<span class="field-label"><?php smliser_esc_html_e( 'Amount' ); ?></span>
								<input type="text" inputmode="decimal" name="prices[<?php echo escAttr( (string) $index ); ?>][amount]" value="<?php echo escAttr( $price['amount'] ); ?>" placeholder="49.00">
							</label>
						</div>
					<?php endforeach; ?>
					<span class="field-hint"><?php smliser_esc_html_e( 'One price per currency. Save to add another row. Clear a row to remove that price.' ); ?></span>
					<label class="check">
						<input type="hidden" name="recurring" value="0">
						<input type="checkbox" name="recurring" value="1"<?php echo $form['recurring'] ? ' checked' : ''; ?>>
						<span><?php smliser_esc_html_e( 'Renew automatically every term where the payment method supports it' ); ?></span>
					</label>
				</fieldset>
			</fieldset>

			<fieldset class="dash-fieldset">
				<legend><?php smliser_esc_html_e( 'Ways to pay' ); ?></legend>
				<p class="field-hint"><?php smliser_esc_html_e( 'The checkout lists every way you choose here, and the buyer picks one. Stores sell at their own price; free tiers list stores only.' ); ?></p>
				<?php if ( [] === $choices ) : ?>
					<p class="muted"><?php smliser_esc_html_e( 'This site has no payment method yet. Ask its administrator to set one up.' ); ?></p>
				<?php endif; ?>
				<?php foreach ( $choices as $choice ) : ?>
					<?php
					$pid     = $choice['provider_id'];
					$saved   = $form['offers'][ $pid ] ?? null;
					$enabled = null !== $saved;
					?>
					<div class="dash-subfieldset">
						<label class="check">
							<input type="hidden" name="offers[<?php echo escAttr( $pid ); ?>][enabled]" value="0">
							<input type="checkbox" name="offers[<?php echo escAttr( $pid ); ?>][enabled]" value="1"<?php echo $enabled ? ' checked' : ''; ?>>
							<?php if ( '' !== $choice['icon'] ) : ?>
								<img class="choice-icon" src="<?php echo escUrl( $choice['icon'] ); ?>" alt="" width="20" height="20">
							<?php endif; ?>
							<span>
								<?php echo escHtml( $choice['name'] ); ?>
								<?php if ( ! $choice['ready'] ) : ?>
									<em class="muted"><?php smliser_esc_html_e( '(not set up yet: hidden from buyers)' ); ?></em>
								<?php endif; ?>
							</span>
						</label>
						<?php if ( '' !== $choice['description'] ) : ?>
							<span class="field-hint"><?php echo escHtml( $choice['description'] ); ?></span>
						<?php endif; ?>
						<?php if ( [] !== $choice['currencies'] ) : ?>
							<span class="field-hint">
								<?php
								/* translators: %s: currency codes, such as "USD, NGN". */
								echo escHtml( sprintf( smliser__( 'Charges %s.' ), implode( ', ', $choice['currencies'] ) ) );
							?>
							</span>
						<?php endif; ?>
						<?php foreach ( $choice['schema'] as $key => $field ) : ?>
							<?php $provider_field( (string) $pid, (string) $key, (array) $field, $saved[ $key ] ?? $field['default'] ?? '' ); ?>
						<?php endforeach; ?>
					</div>
				<?php endforeach; ?>
			</fieldset>

			<div class="dash-form-actions">
				<button type="submit" class="btn btn-accent"><?php echo escHtml( $editing ? smliser__( 'Save tier' ) : smliser__( 'Add tier' ) ); ?></button>
				<?php if ( $editing ) : ?>
					<a class="btn" href="<?php echo escUrl( $new_url ); ?>"><?php smliser_esc_html_e( 'Cancel' ); ?></a>
				<?php endif; ?>
			</div>
		</form>
	</section>
<?php endif; ?>
