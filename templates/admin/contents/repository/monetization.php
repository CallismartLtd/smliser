<?php
/**
 * Admin app monetization page: whether the app is for sale, its pricing
 * tiers, and the payment settings its seller gives once for every tier.
 *
 * Tiers are added and edited in a dialog (SmliserModal, admin/core.js); the
 * editor form is filled from each tier's "form" values.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 * @subpackage Admin
 * @since 0.0.5
 * @var SmartLicenseServer\Core\URL $url
 * @var SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Monetization\Monetization|null $monetization
 * @var \SmartLicenseServer\HostedApps\AbstractHostedApp|null $app
 * @var \SmartLicenseServer\Admin\ContentHandlers\RepositoryPage $repo_page
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var list<array<string, mixed>> $tiers        TierEditor::tier_summary(), plus monetization_id.
 * @var list<array<string, mixed>> $choices      TierEditor::offer_choices(): the ways to pay a tier can list.
 * @var list<array<string, mixed>> $app_settings TierEditor::app_settings_choices(): settings given once for the app.
 * @var array<string, mixed>       $form         TierEditor::form_values( null ): a new tier.
 * @var int                        $edit_tier    The tier to open in the editor on load (?tier_id=), or 0.
 * @var array<string, string>      $term_units
 * @var string                     $accounts_url Where service accounts are created.
 */

defined( 'SMLISER_ROOT' ) || exit;

/**
$this->slot( 'admin.contents.repository.monetization.before-content', $data );
 * Print one schema field (provider offer or app settings).
 *
 * @param string               $name_prefix Such as "offers[local]".
 * @param string               $id_prefix   Such as "offers_local".
 * @param string               $key
 * @param array<string, mixed> $field
 * @param mixed                $value
 */
$render_field = static function ( string $name_prefix, string $id_prefix, string $key, array $field, mixed $value ) : void {
	$field_id = sprintf( '%s_%s', $id_prefix, $key );
	$name     = sprintf( '%s[%s]', $name_prefix, $key );
	$type     = (string) ( $field['type'] ?? 'text' );
	$value    = is_scalar( $value ) ? (string) $value : '';
	$depends  = (string) ( $field['depends_on'] ?? '' );
	$attrs    = '' !== $depends ? sprintf( ' data-depends-on="%s"', escAttr( sprintf( '%s_%s', $id_prefix, $depends ) ) ) : '';
	$required = ! empty( $field['required'] ) ? ' data-required="1"' : '';
	?>
	<?php if ( 'checkbox' === $type ) : ?>
		<label class="smliser-check"<?php echo $attrs; ?>>
			<input type="hidden" name="<?php echo escAttr( $name ); ?>" value="0">
			<input type="checkbox" name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" value="1"<?php echo '' !== $value && '0' !== $value ? ' checked' : ''; ?>>
			<?php echo escHtml( (string) ( $field['label'] ?? $key ) ); ?>
		</label>
	<?php else : ?>
		<label class="smliser-monetization_field" for="<?php echo escAttr( $field_id ); ?>"<?php echo $attrs; ?>>
			<span class="smliser-monetization_label"><?php echo escHtml( (string) ( $field['label'] ?? $key ) ); ?></span>
			<?php if ( 'select' === $type ) : ?>
				<select name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" data-default="<?php echo escAttr( (string) ( $field['default'] ?? '' ) ); ?>"<?php echo $required; ?>>
					<option value=""><?php smliser_esc_html_e( '-- Choose --' ); ?></option>
					<?php foreach ( (array) ( $field['options'] ?? [] ) as $option => $label ) : ?>
						<option value="<?php echo escAttr( (string) $option ); ?>"<?php echo (string) $option === $value ? ' selected' : ''; ?>><?php echo escHtml( (string) $label ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php elseif ( 'textarea' === $type ) : ?>
				<textarea name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" rows="4"<?php echo $required; ?>><?php echo escHtml( $value ); ?></textarea>
			<?php else : ?>
				<input type="<?php echo escAttr( in_array( $type, [ 'number', 'url', 'email' ], true ) ? $type : 'text' ); ?>" name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" value="<?php echo escAttr( $value ); ?>"<?php echo $required; ?>>
			<?php endif; ?>
			<?php if ( ! empty( $field['description'] ) ) : ?>
				<small><?php echo escHtml( (string) $field['description'] ); ?></small>
			<?php endif; ?>
		</label>
	<?php endif; ?>
	<?php
};
?>

<div class="smliser-admin-page smliser-app-overview smliser-monetization-page">
	<?php smliser_print_admin_content_header( $repo_page->get_menu_args( $request, $app ) ); ?>
	<?php if ( empty( $app ) ) : ?>
		<?php
		echo smliser_not_found_container(
			sprintf(
				smliser__( 'This app does not exist in the repository <a href="%s">Back</a>' ),
				$urlmanager->admin_repo_url()
			)
		);
		?>
	<?php else : ?>
		<?php $for_sale = $monetization->exists() && $monetization->is_enabled(); ?>
		<div class="smliser-monetization-ui" data-edit-tier="<?php echo escAttr( (string) $edit_tier ); ?>">
			<header class="smliser-app-overview_head">
				<div class="smliser-app-overview_identity">
					<span class="smliser-app-overview_icon">
						<?php if ( '' !== (string) $app->get_icon() ) : ?>
							<img src="<?php echo escUrl( (string) $app->get_icon() ); ?>" alt="" width="48" height="48">
						<?php else : ?>
							<i class="ti ti-app-window" aria-hidden="true"></i>
						<?php endif; ?>
					</span>
					<div>
						<h1 class="smliser-page-title"><?php echo escHtml( $app->get_name() ); ?></h1>
						<p class="smliser-app-overview_subtitle">
							<span class="smliser-pill"><?php echo escHtml( \SmartLicenseServer\HostedApps\HostedAppsRegistry::instance()->get_app_type_label( $app->get_type() ) ); ?></span>
							<?php if ( '' !== $app->get_version() ) : ?>
								<?php /* translators: %s: app version, such as 1.4.2. */ ?>
								<span class="smliser-pill"><?php echo escHtml( sprintf( smliser__( 'v%s' ), $app->get_version() ) ); ?></span>
							<?php endif; ?>
							<?php /* translators: %d: number of pricing tiers. */ ?>
							<span class="smliser-pill"><?php echo escHtml( sprintf( smliser_n( '%d pricing tier', '%d pricing tiers', count( $tiers ) ), count( $tiers ) ) ); ?></span>
						</p>
					</div>
				</div>

				<div class="smliser-app-overview_actions">
					<label class="smliser-monetization_sale-toggle">
						<span><?php smliser_esc_html_e( 'For sale' ); ?></span>
						<?php
						smliser_render_toggle_switch( [
							'id'                   => 'monetization_enabled',
							'name'                 => 'enabled',
							'value'                => $for_sale ? 1 : 0,
							'data-action'          => 'toggleMonetization',
							'data-monetization-id' => intval( $monetization->get_id() ),
							'disabled'             => ! $monetization->exists(),
							'title'                => $monetization->exists() ? '' : smliser__( 'Add a pricing tier first.' ),
						] );
?>
					</label>
					<button type="button" class="smliser-btn smliser-btn-primary" data-command="addTier">
						<i class="ti ti-plus" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Add pricing tier' ); ?>
					</button>
				</div>
			</header>

			<?php if ( [] !== $tiers && ! $for_sale ) : ?>
				<p class="smliser-monetization_notice">
					<i class="ti ti-info-circle" aria-hidden="true"></i>
					<?php smliser_esc_html_e( 'This app is not for sale: buyers cannot open its checkout pages. Turn on "For sale" when its tiers are ready.' ); ?>
				</p>
			<?php endif; ?>

			<div class="smliser-app-overview_grid">
				<div class="smliser-app-overview_main">
					<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="pricing-tiers-title">
						<header class="smliser-app-overview_panel-head">
							<h2 id="pricing-tiers-title"><?php smliser_esc_html_e( 'Pricing tiers' ); ?></h2>
							<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Buyers pick a tier, then one of its ways to pay.' ); ?></span>
						</header>

						<?php if ( [] === $tiers ) : ?>
							<div class="smliser-empty-state">
								<i class="ti ti-tags-off" aria-hidden="true"></i>
								<strong><?php smliser_esc_html_e( 'No pricing tiers yet' ); ?></strong>
								<p><?php smliser_esc_html_e( 'A pricing tier is a license (term, sites, features) with a price. Add one to start selling this app.' ); ?></p>
								<button type="button" class="smliser-btn smliser-btn-primary" data-command="addTier"><i class="ti ti-plus" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Add pricing tier' ); ?></button>
							</div>
						<?php else : ?>
							<ul class="smliser-tier-cards">
								<?php foreach ( $tiers as $tier ) : ?>
									<?php
			$tier_json = smliser_safe_json_encode( [
				'id'              => $tier['id'],
				'name'            => $tier['name'],
				'monetization_id' => $tier['monetization_id'],
				'form'            => $tier['form'],
			] );
									?>
									<li class="smliser-tier-card tier-row-<?php echo escAttr( (string) $tier['id'] ); ?>" data-json="<?php echo escAttr( (string) $tier_json ); ?>">
										<header class="smliser-tier-card_head">
											<div>
												<h3><?php echo escHtml( $tier['name'] ); ?></h3>
												<p class="smliser-tier-card_price">
													<?php echo escHtml( '' !== $tier['price'] ? $tier['price'] : smliser__( 'No price' ) ); ?>
													<span class="smliser-app-overview_muted">
														<?php
														echo escHtml( $tier['recurring']
															/* translators: %s: license term, such as "1 year". */
															? sprintf( smliser__( '%s, renews automatically' ), $tier['term'] )
															: $tier['term'] );
									?>
													</span>
												</p>
											</div>
											<?php if ( $tier['archived'] ) : ?>
												<span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Archived' ); ?></span>
											<?php elseif ( $tier['for_sale'] && $for_sale ) : ?>
												<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'On sale' ); ?></span>
											<?php elseif ( ! $tier['for_sale'] ) : ?>
												<span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Not for sale' ); ?></span>
											<?php endif; ?>
										</header>

										<dl class="smliser-tier-card_facts">
											<div><dt><?php smliser_esc_html_e( 'Sites' ); ?></dt><dd><?php echo escHtml( $tier['sites'] ); ?></dd></div>
											<?php if ( '' !== $tier['starts_at'] ) : ?>
												<div><dt><?php smliser_esc_html_e( 'Licenses start' ); ?></dt><dd><?php echo escHtml( $tier['starts_at'] ); ?></dd></div>
											<?php endif; ?>
											<?php if ( [] !== $tier['features'] ) : ?>
												<div class="smliser-tier-card_wide"><dt><?php smliser_esc_html_e( 'Features' ); ?></dt><dd><?php echo escHtml( implode( ', ', $tier['features'] ) ); ?></dd></div>
											<?php endif; ?>
										</dl>

										<div class="smliser-tier-card_ways">
											<?php if ( [] === $tier['ways'] ) : ?>
												<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'No way to pay yet: only an administrator can issue its licenses.' ); ?></span>
											<?php endif; ?>
											<?php foreach ( $tier['ways'] as $way ) : ?>
												<span class="smliser-tier-card_way">
													<?php if ( '' !== $way['icon'] ) : ?>
														<img class="smliser-provider-icon" src="<?php echo escUrl( $way['icon'] ); ?>" alt="" width="18" height="18">
													<?php endif; ?>
													<?php echo escHtml( $way['name'] ); ?>
												</span>
											<?php endforeach; ?>
										</div>

										<footer class="smliser-tier-card_actions">
											<button type="button" class="smliser-btn smliser-btn-secondary smliser-btn-sm" data-action="editTier">
												<i class="ti ti-edit" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Edit' ); ?>
											</button>
											<a class="smliser-btn smliser-btn-secondary smliser-btn-sm" href="<?php echo escUrl( $tier['checkout_url'] ); ?>" target="_blank" rel="noopener noreferrer">
												<i class="ti ti-external-link" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Checkout page' ); ?>
											</a>
											<button type="button" class="smliser-btn smliser-btn-danger smliser-btn-sm smliser-btn-icon" data-action="deleteTier" aria-label="<?php smliser_esc_attr_e( 'Delete' ); ?>" title="<?php smliser_esc_attr_e( 'Delete' ); ?>">
												<i class="ti ti-trash" aria-hidden="true"></i>
											</button>
										</footer>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</section>
				</div>

				<aside class="smliser-app-overview_aside">
					<?php foreach ( $app_settings as $setting ) : ?>
						<?php
						$preview = '';

						foreach ( $setting['schema'] as $key => $field ) {
							if ( 'checkbox' !== ( $field['type'] ?? 'text' ) && '' !== trim( (string) ( $setting['values'][ $key ] ?? '' ) ) ) {
								$preview = trim( (string) $setting['values'][ $key ] );
								break;
							}
						}
						?>
						<section class="smliser-panel smliser-app-overview_panel smliser-monetization_settings" aria-labelledby="settings-<?php echo escAttr( $setting['provider_id'] ); ?>-title">
							<header class="smliser-app-overview_panel-head">
								<h2 id="settings-<?php echo escAttr( $setting['provider_id'] ); ?>-title">
									<?php if ( '' !== $setting['icon'] ) : ?>
										<img class="smliser-provider-icon" src="<?php echo escUrl( $setting['icon'] ); ?>" alt="" width="20" height="20">
									<?php endif; ?>
									<?php echo escHtml( $setting['name'] ); ?>
								</h2>
								<button type="button" class="smliser-btn smliser-btn-secondary" data-command="editAppSettings" data-provider="<?php echo escAttr( $setting['provider_id'] ); ?>">
									<i class="ti ti-settings" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Configure' ); ?>
								</button>
							</header>
							<?php if ( '' !== $preview ) : ?>
								<p class="smliser-monetization_preview"><?php echo nl2br( escHtml( $preview ) ); ?></p>
							<?php else : ?>
								<p class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Not set up for this app yet. Buyers see the site\'s default, if any.' ); ?></p>
							<?php endif; ?>
							<p class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'Given once for every tier. A tier can still have its own.' ); ?></p>

							<form class="smliser-monetization_settings-form" data-provider="<?php echo escAttr( $setting['provider_id'] ); ?>" hidden>
								<input type="hidden" name="app_id" value="<?php echo intval( $app->get_id() ); ?>">
								<input type="hidden" name="app_type" value="<?php echo escAttr( $app->get_type() ); ?>">
								<input type="hidden" name="provider_id" value="<?php echo escAttr( $setting['provider_id'] ); ?>">
								<?php foreach ( $setting['schema'] as $key => $field ) : ?>
									<?php $render_field( 'settings', 'settings', (string) $key, $field, $setting['values'][ $key ] ?? $field['default'] ?? '' ); ?>
								<?php endforeach; ?>
							</form>
						</section>
					<?php endforeach; ?>

					<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="ways-to-pay-title">
						<header class="smliser-app-overview_panel-head">
							<h2 id="ways-to-pay-title"><?php smliser_esc_html_e( 'Ways to pay' ); ?></h2>
						</header>
						<?php if ( [] === $choices ) : ?>
							<p class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'No monetization provider found' ); ?></p>
						<?php endif; ?>
						<ul class="smliser-monetization_providers">
							<?php foreach ( $choices as $choice ) : ?>
								<li>
									<img class="smliser-provider-icon" src="<?php echo escUrl( $choice['icon'] ); ?>" alt="" width="20" height="20">
									<span>
										<strong><?php echo escHtml( $choice['name'] ); ?></strong>
										<?php if ( '' !== $choice['note'] ) : ?>
											<small class="smliser-app-overview_muted"><?php echo escHtml( $choice['note'] ); ?></small>
										<?php elseif ( '' !== $choice['description'] ) : ?>
											<small class="smliser-app-overview_muted"><?php echo escHtml( $choice['description'] ); ?></small>
										<?php endif; ?>
									</span>
									<?php if ( $choice['ready'] ) : ?>
										<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'Ready' ); ?></span>
									<?php else : ?>
										<span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Not ready' ); ?></span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</section>
				</aside>
			</div>

			<div id="smliser-tier-editor" hidden>
				<form id="tier-form" class="smliser-tier-form" novalidate>
					<input type="hidden" name="app_id" value="<?php echo intval( $app->get_id() ); ?>">
					<input type="hidden" name="app_type" value="<?php echo escAttr( $app->get_type() ); ?>">
					<input type="hidden" name="tier_id" value="">

					<fieldset class="smliser-tier-form_section">
						<legend><?php smliser_esc_html_e( 'License' ); ?></legend>
						<label class="smliser-monetization_field" for="tier_name">
							<span class="smliser-monetization_label"><?php smliser_esc_html_e( 'Tier name' ); ?></span>
							<input type="text" name="tier_name" id="tier_name" value="" required placeholder="<?php smliser_esc_attr_e( 'e.g. Single site' ); ?>">
						</label>
						<div class="smliser-tier-form_row">
							<label class="smliser-monetization_field" for="term_unit">
								<span class="smliser-monetization_label"><?php smliser_esc_html_e( 'License term' ); ?></span>
								<select name="term_unit" id="term_unit" data-default="<?php echo escAttr( $form['term_unit'] ); ?>">
									<?php foreach ( $term_units as $unit => $label ) : ?>
										<option value="<?php echo escAttr( $unit ); ?>"<?php echo $unit === $form['term_unit'] ? ' selected' : ''; ?>><?php echo escHtml( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<label class="smliser-monetization_field" for="term_length" data-term-length>
								<span class="smliser-monetization_label"><?php smliser_esc_html_e( 'Term length' ); ?></span>
								<input type="number" name="term_length" id="term_length" min="1" value="1">
							</label>
							<label class="smliser-monetization_field" for="max_sites">
								<span class="smliser-monetization_label"><?php smliser_esc_html_e( 'Maximum websites' ); ?></span>
								<input type="number" name="max_sites" id="max_sites" min="1" value="" placeholder="<?php smliser_esc_attr_e( 'Unlimited' ); ?>">
							</label>
						</div>
						<label class="smliser-monetization_field" for="features">
							<span class="smliser-monetization_label"><?php smliser_esc_html_e( 'Features' ); ?></span>
							<textarea name="features" id="features" rows="3" placeholder="<?php smliser_esc_attr_e( 'One per line' ); ?>" data-list-input="<?php smliser_esc_attr_e( 'Add a feature, then press Enter' ); ?>"></textarea>
							<small><?php smliser_esc_html_e( 'Each feature is its own item: press Enter or type a comma to add it.' ); ?></small>
						</label>
						<label class="smliser-monetization_field" for="starts_at">
							<span class="smliser-monetization_label"><?php smliser_esc_html_e( 'Licenses start (optional)' ); ?></span>
							<input type="text" name="starts_at" id="starts_at" value="" placeholder="YYYY-MM-DD" pattern="\d{4}-\d{2}-\d{2}" autocomplete="off" data-tier-date>
							<small><?php smliser_esc_html_e( 'Licenses issued before this date start on it, for a launch date or a trial that begins later. Leave empty to start each license when it is issued.' ); ?></small>
						</label>
					</fieldset>

					<fieldset class="smliser-tier-form_section">
						<legend><?php smliser_esc_html_e( 'Price' ); ?></legend>
						<div class="smliser-tier-form_pricing" role="radiogroup" aria-label="<?php smliser_esc_attr_e( 'Pricing' ); ?>">
							<label class="smliser-check"><input type="radio" name="pricing" value="paid" checked data-tier-pricing> <?php smliser_esc_html_e( 'Paid' ); ?></label>
							<label class="smliser-check"><input type="radio" name="pricing" value="free" data-tier-pricing> <?php smliser_esc_html_e( 'Free: signed-in buyers get a license at no cost' ); ?></label>
						</div>
						<div data-tier-paid>
							<div class="smliser-tier-prices" data-price-rows></div>
							<button type="button" class="smliser-btn smliser-btn-secondary smliser-btn-sm" data-add-price>
								<i class="ti ti-plus" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Add a currency' ); ?>
							</button>
							<label class="smliser-check" data-tier-recurring>
								<input type="hidden" name="recurring" value="0">
								<input type="checkbox" name="recurring" value="1">
								<?php smliser_esc_html_e( 'Renew automatically every term where the payment method supports it' ); ?>
							</label>
						</div>
						<template data-price-row>
							<div class="smliser-tier-price-row">
								<select data-price="currency" aria-label="<?php smliser_esc_attr_e( 'Currency' ); ?>">
									<option value=""><?php smliser_esc_html_e( '-- Choose --' ); ?></option>
									<?php foreach ( \SmartLicenseServer\Monetization\Currencies::options() as $currency_code => $currency_label ) : ?>
										<option value="<?php echo escAttr( $currency_code ); ?>"><?php echo escHtml( $currency_label ); ?></option>
									<?php endforeach; ?>
								</select>
								<input type="text" data-price="amount" inputmode="decimal" placeholder="49.00" aria-label="<?php smliser_esc_attr_e( 'Amount' ); ?>">
								<button type="button" class="smliser-btn smliser-btn-secondary smliser-btn-icon" data-remove-price aria-label="<?php smliser_esc_attr_e( 'Remove this price' ); ?>" title="<?php smliser_esc_attr_e( 'Remove this price' ); ?>"><i class="ti ti-x" aria-hidden="true"></i></button>
							</div>
						</template>
					</fieldset>

					<fieldset class="smliser-tier-form_section">
						<legend><?php smliser_esc_html_e( 'Ways to pay' ); ?></legend>
						<p class="smliser-app-overview_muted" data-free-note hidden><?php smliser_esc_html_e( 'Free tiers are claimed on the checkout page; only a remote store can be listed besides.' ); ?></p>
						<?php if ( [] === $choices ) : ?>
							<p class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'No monetization provider found' ); ?></p>
						<?php endif; ?>
						<?php foreach ( $choices as $choice ) : ?>
							<?php $pid = $choice['provider_id']; ?>
							<div class="smliser-tier-offer" data-offer="<?php echo escAttr( $pid ); ?>" data-kind="<?php echo escAttr( $choice['kind'] ); ?>">
								<label class="smliser-tier-offer_head">
									<input type="hidden" name="offers[<?php echo escAttr( $pid ); ?>][enabled]" value="0">
									<input type="checkbox" name="offers[<?php echo escAttr( $pid ); ?>][enabled]" id="offers_<?php echo escAttr( $pid ); ?>_enabled" value="1" data-offer-toggle<?php echo 'remote' === $choice['kind'] && ! $choice['ready'] ? ' disabled' : ''; ?>>
									<img class="smliser-provider-icon" src="<?php echo escUrl( $choice['icon'] ); ?>" alt="" width="24" height="24">
									<span class="smliser-tier-offer_name">
										<strong><?php echo escHtml( $choice['name'] ); ?></strong>
										<?php if ( '' !== $choice['description'] ) : ?>
											<small><?php echo escHtml( $choice['description'] ); ?></small>
										<?php endif; ?>
										<?php if ( '' !== $choice['note'] ) : ?>
											<small class="smliser-tier-offer_note">
												<?php echo escHtml( $choice['note'] ); ?>
												<?php if ( 'remote' === $choice['kind'] && '' !== $accounts_url ) : ?>
													<a href="<?php echo escUrl( $accounts_url ); ?>"><?php smliser_esc_html_e( 'Service accounts' ); ?></a>
												<?php endif; ?>
											</small>
										<?php endif; ?>
									</span>
								</label>
								<?php if ( [] !== $choice['schema'] ) : ?>
									<div class="smliser-tier-offer_fields" data-offer-fields hidden>
										<?php foreach ( $choice['schema'] as $key => $field ) : ?>
											<?php $render_field( sprintf( 'offers[%s]', $pid ), sprintf( 'offers_%s', $pid ), (string) $key, $field, $field['default'] ?? '' ); ?>
										<?php endforeach; ?>
									</div>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</fieldset>
				</form>
			</div>
		</div>
	<?php endif; ?>
</div>
<?php $this->slot( 'admin.contents.repository.monetization.after-content', $data ); ?>
