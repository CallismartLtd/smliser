<?php
/**
 * Selling one app: whether it is for sale, its pricing tiers and the tier form.
 *
 * @author Callistus Nwachukwu
 * @var array{name: string, type: string, id: int, url: string} $app
 * @var array{exists: bool, enabled: bool} $monetization
 * @var list<array{id: int, name: string, term: string, sites: string, features: list<string>,
 *     provider: string, price: string, checkout_url: string, edit_url: string}> $tiers
 * @var array{id: int, name: string, term_unit: string, term_length: int, max_sites: string,
 *     features: string, provider: string, provider_data: array<string, mixed>} $form
 * @var array<string, array{name: string, fields: array<string, array<string, mixed>>}> $providers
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
 * One field a provider asks for on a tier.
 *
 * @param string               $provider Provider ID.
 * @param string               $key      Field key.
 * @param array<string, mixed> $field    Its schema (MonetizationProviderInterface::get_tier_schema()).
 * @param mixed                $value    Its current value.
 */
$provider_field = static function ( string $provider, string $key, array $field, mixed $value ) : void {
	$id       = sprintf( 'provider_%s_%s', $provider, $key );
	$name     = sprintf( 'provider_data[%s][%s]', $provider, $key );
	$type     = (string) ( $field['type'] ?? 'text' );
	$required = ! empty( $field['required'] ) ? ' required' : '';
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
							<span class="muted"><?php echo escHtml( '' !== $tier['price'] ? $tier['price'] : smliser__( 'No price shown' ) ); ?></span>
						</div>
						<?php if ( $tier['id'] === $form['id'] ) : ?>
							<span class="badge" data-tone="neutral"><?php smliser_esc_html_e( 'Editing' ); ?></span>
						<?php endif; ?>
					</div>
					<dl class="record-facts">
						<div>
							<dt><?php smliser_esc_html_e( 'Term' ); ?></dt>
							<dd><?php echo escHtml( $tier['term'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Sites' ); ?></dt>
							<dd><?php echo escHtml( $tier['sites'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Sold by' ); ?></dt>
							<dd><?php echo escHtml( $tier['provider'] ); ?></dd>
						</div>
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

		<?php if ( [] === $providers ) : ?>
			<p class="muted"><?php smliser_esc_html_e( 'This site has no payment provider yet, so tiers cannot be sold. Ask its administrator to set one up.' ); ?></p>
		<?php endif; ?>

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
				<span class="field-label"><?php smliser_esc_html_e( 'Sold by' ); ?></span>
				<select name="provider_id" data-fieldset-switch>
					<option value=""><?php smliser_esc_html_e( 'Not sold yet (no provider)' ); ?></option>
					<?php foreach ( $providers as $id => $provider ) : ?>
						<option value="<?php echo escAttr( $id ); ?>"<?php echo $id === $form['provider'] ? ' selected' : ''; ?>><?php echo escHtml( $provider['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>

			<?php foreach ( $providers as $id => $provider ) : ?>
				<?php if ( [] === $provider['fields'] ) : ?>
					<?php continue; ?>
				<?php endif; ?>
				<?php $current = $id === $form['provider']; ?>
				<fieldset class="dash-fieldset" data-fieldset-for="provider_id" data-fieldset-value="<?php echo escAttr( $id ); ?>"<?php echo $current ? '' : ' disabled hidden'; ?>>
					<legend><?php echo escHtml( $provider['name'] ); ?></legend>
					<?php foreach ( $provider['fields'] as $key => $field ) : ?>
						<?php $provider_field( (string) $id, (string) $key, (array) $field, $current ? ( $form['provider_data'][ $key ] ?? $field['default'] ?? '' ) : ( $field['default'] ?? '' ) ); ?>
					<?php endforeach; ?>
				</fieldset>
			<?php endforeach; ?>

			<div class="dash-form-actions">
				<button type="submit" class="btn btn-accent"><?php echo escHtml( $editing ? smliser__( 'Save tier' ) : smliser__( 'Add tier' ) ); ?></button>
				<?php if ( $editing ) : ?>
					<a class="btn" href="<?php echo escUrl( $new_url ); ?>"><?php smliser_esc_html_e( 'Cancel' ); ?></a>
				<?php endif; ?>
			</div>
		</form>
	</section>
<?php endif; ?>
