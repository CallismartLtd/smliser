<?php
/**
 * Software Monetization admin page template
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
 * @var list<array<string, mixed>> $tiers   TierEditor::tier_summary(), plus edit_url and monetization_id.
 * @var list<array<string, mixed>> $choices TierEditor::offer_choices(): the ways to pay a tier can list.
 * @var array<string, mixed>       $form    TierEditor::form_values(): the tier edited (?tier_id=), or a new one.
 * @var string                     $new_url The page without a tier being edited.
 * @var array<string, string>      $term_units
 */

defined( 'SMLISER_ROOT' ) || exit; ?>

<div class="smliser-admin-repository-template repo-page">
    <?php smliser_print_admin_content_header( $repo_page->get_menu_args( $request, $app ) ); ?>
    <?php if ( empty( $app ) ) : ?>
        <?php echo
			smliser_not_found_container(
				sprintf(
					smliser__( 'This app does not exist in the repository <a href="%s">Back</a>' ),
					$urlmanager->admin_repo_url()
				)
			);
    	?>
    <?php else : ?>
        <div class="smliser-monetization-ui">
            <div class="smliser-monetization-ui__software-info">

                <div class="smliser-monetization-ui__software-essentials">
                    <h2><?php smliser_esc_html_e( 'Application Details' ); ?></h2>
                    <table class="widefat striped">
                        <tr>
                            <th><?php smliser_esc_html_e( 'App Name:' ); ?></th>
                            <td><?php echo escHtml( $app->get_name() ); ?></td>
                        </tr>
                        
                        <tr>
                            <th><?php smliser_esc_html_e( 'App Type:' ); ?></th>
                            <td><?php echo escHtml( \SmartLicenseServer\HostedApps\HostedAppsRegistry::instance()->get_app_type_label( $app->get_type() ) ); ?></td>
                        </tr>

                        <tr>
                            <th><?php smliser_esc_html_e( 'Version:' ); ?></th>
                            <td><?php echo escHtml( $app->get_version() ); ?></td>
                        </tr>
                        <tr>
                            <th><?php smliser_esc_html_e( 'Description:' ); ?></th>
                            <td><?php echo sanitize_html( $app->get_short_description() ); ?></td>
                        </tr>
                        <tr>
                            <th><?php smliser_esc_html_e( 'Author:' ); ?></th>
                            <td><?php echo escHtml( $app->get_author() ); ?></td>
                        </tr>
                        <tr>
                            <th><?php smliser_esc_html_e( 'Monetization Status:' ); ?></th>
                            <td>
                                <?php
    							smliser_render_toggle_switch( [
    								'id'                   => 'monetization_enabled',
    								'name'                 => 'enabled',
    								'value'                => $monetization->is_enabled() ? 1 : 0,
    								'data-action'          => 'toggleMonetization',
    								'data-monetization-id' => intval( $monetization->get_id() ),
    							] );
    	?>
                            </td>
                        </tr>
                    </table>
                </div>

                <div class="smliser-monetization-ui__software-tiers">
                    <h2><?php smliser_esc_html_e( 'Tiers' ); ?></h2>
                    <table class="tier-list widefat striped">
                        <?php if ( [] === $tiers ) : ?>
                            <tr>
                                <td><?php smliser_esc_html_e( 'No pricing tiers has been set' ); ?></td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ( $tiers as $tier ) : ?>
                                <?php $tier_json = smliser_safe_json_encode( [ 'id' => $tier['id'], 'name' => $tier['name'], 'monetization_id' => $tier['monetization_id'] ] ); ?>
                                <tr class="tier-row-<?php echo escAttr( (string) $tier['id'] ); ?>">
                                    <th>
                                        <?php echo escHtml( $tier['name'] ); ?>
                                        <?php if ( $tier['archived'] ) : ?>
                                            <br><small><?php smliser_esc_html_e( '(Archived)' ); ?></small>
                                        <?php elseif ( ! $tier['for_sale'] ) : ?>
                                            <br><small><?php smliser_esc_html_e( '(Not for sale)' ); ?></small>
                                        <?php endif; ?>
                                    </th>
                                    <td>
                                        <div class="smliser-pricing-tier-info" data-json='<?php echo escAttr( (string) $tier_json ); ?>'>
                                            <p><strong><?php smliser_esc_html_e( 'Price:' ); ?></strong> <?php echo escHtml( '' !== $tier['price'] ? $tier['price'] : smliser__( 'No price' ) ); ?></p>
                                            <p><strong><?php smliser_esc_html_e( 'Term:' ); ?></strong> <?php echo escHtml( $tier['recurring'] ? sprintf( /* translators: %s: license term, such as "1 year". */ smliser__( '%s, renews automatically' ), $tier['term'] ) : $tier['term'] ); ?></p>
                                            <p><strong><?php smliser_esc_html_e( 'Sites:' ); ?></strong> <?php echo escHtml( $tier['sites'] ); ?></p>
                                            <p><strong><?php smliser_esc_html_e( 'Features:' ); ?></strong> <?php echo escHtml( [] !== $tier['features'] ? implode( ', ', $tier['features'] ) : smliser__( 'None' ) ); ?></p>
                                            <?php if ( '' !== $tier['starts_at'] ) : ?>
                                                <p><strong><?php smliser_esc_html_e( 'Licenses start:' ); ?></strong> <?php echo escHtml( $tier['starts_at'] ); ?></p>
                                            <?php endif; ?>
                                            <p><strong><?php smliser_esc_html_e( 'Ways to pay:' ); ?></strong> <?php echo escHtml( [] !== $tier['offered_by'] ? implode( ', ', $tier['offered_by'] ) : smliser__( 'None (issued by an administrator)' ) ); ?></p>

                                            <div class="smliser-pricing-tier-actions">
                                                <a class="button smliser-nav-btn" href="<?php echo escUrl( $tier['edit_url'] ); ?>#tier-form">
                                                    <span class="ti ti-edit"></span> <?php smliser_esc_html_e( 'Edit' ); ?>
                                                </a>
                                                <a class="button smliser-nav-btn" href="<?php echo escUrl( $tier['checkout_url'] ); ?>" target="_blank" rel="noopener noreferrer">
                                                    <span class="ti ti-external-link"></span> <?php smliser_esc_html_e( 'Checkout page' ); ?>
                                                </a>
                                                <button type="button" class="button smliser-tier-delete smliser-nav-btn" data-action="deleteTier">
                                                    <span class="ti ti-trash"></span> <?php smliser_esc_html_e( 'Delete' ); ?>
                                                </button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </table>
                </div>
            </div>

            <div class="smliser-monetization-ui__monetization-providers">
                <h2>
                    <?php
    				echo escHtml( $form['id'] > 0
    					/* translators: %s: tier name. */
    					? sprintf( smliser__( 'Edit "%s"' ), $form['name'] )
    					: smliser__( 'Add a pricing tier' ) );
?>
                </h2>
                <em><?php smliser_esc_html_e( 'A pricing tier is a license template with a price. Buyers pick a tier and one of the ways to pay you list for it.' ); ?></em>

                <form id="tier-form" class="smliser-admin-modal_content-form">
                    <input type="hidden" name="app_id" value="<?php echo intval( $app->get_id() ); ?>">
                    <input type="hidden" name="app_type" value="<?php echo escAttr( $app->get_type() ); ?>">
                    <input type="hidden" name="tier_id" value="<?php echo escAttr( (string) $form['id'] ); ?>">

                    <label for="tier_name"><?php smliser_esc_html_e( 'Tier Name:' ); ?>
                        <input type="text" name="tier_name" id="tier_name" value="<?php echo escAttr( $form['name'] ); ?>" required>
                    </label>
                    <label for="term_unit"><?php smliser_esc_html_e( 'License Term:' ); ?>
                        <select name="term_unit" id="term_unit">
                            <?php foreach ( $term_units as $unit => $label ) : ?>
                                <option value="<?php echo escAttr( $unit ); ?>"<?php echo $unit === $form['term_unit'] ? ' selected' : ''; ?>><?php echo escHtml( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label for="term_length"><?php smliser_esc_html_e( 'Term Length:' ); ?>
                        <input type="number" name="term_length" id="term_length" min="1" value="<?php echo escAttr( (string) $form['term_length'] ); ?>">
                    </label>
                    <label for="max_sites"><?php smliser_esc_html_e( 'Maximum Websites:' ); ?>
                        <input type="number" name="max_sites" id="max_sites" min="1" value="<?php echo escAttr( $form['max_sites'] ); ?>" placeholder="<?php smliser_esc_attr_e( 'Leave empty for unlimited' ); ?>">
                    </label>
                    <label for="features"><?php smliser_esc_html_e( 'Features:' ); ?>
                        <textarea name="features" id="features" placeholder="<?php smliser_esc_attr_e( 'One per line' ); ?>"><?php echo escHtml( $form['features'] ); ?></textarea>
                    </label>
                    <label for="starts_at"><?php smliser_esc_html_e( 'Licenses start:' ); ?>
                        <input type="date" name="starts_at" id="starts_at" value="<?php echo escAttr( $form['starts_at'] ); ?>">
                        <small><?php smliser_esc_html_e( 'Optional. Licenses issued before this date start on it, for a launch date or a trial that begins later. Leave empty to start each license when it is issued.' ); ?></small>
                    </label>

                    <label for="pricing"><?php smliser_esc_html_e( 'Pricing:' ); ?>
                        <select name="pricing" id="pricing" data-tier-pricing>
                            <option value="paid"<?php echo 'paid' === $form['pricing'] ? ' selected' : ''; ?>><?php smliser_esc_html_e( 'Paid' ); ?></option>
                            <option value="free"<?php echo 'free' === $form['pricing'] ? ' selected' : ''; ?>><?php smliser_esc_html_e( 'Free: signed-in buyers get a license at no cost' ); ?></option>
                        </select>
                    </label>
                    <fieldset class="smliser-tier-prices" data-tier-paid<?php echo 'paid' === $form['pricing'] ? '' : ' disabled hidden'; ?>>
                        <legend><?php smliser_esc_html_e( 'Prices' ); ?></legend>
                        <?php foreach ( $form['prices'] as $index => $price ) : ?>
                            <div class="smliser-tier-price-row">
                                <input type="text" id="prices_<?php echo escAttr( (string) $index ); ?>" name="prices[<?php echo escAttr( (string) $index ); ?>][currency]" value="<?php echo escAttr( $price['currency'] ); ?>" maxlength="3" pattern="[A-Za-z]{3}" placeholder="USD" aria-label="<?php smliser_esc_attr_e( 'Currency' ); ?>">
                                <input type="text" inputmode="decimal" name="prices[<?php echo escAttr( (string) $index ); ?>][amount]" value="<?php echo escAttr( $price['amount'] ); ?>" placeholder="49.00" aria-label="<?php smliser_esc_attr_e( 'Amount' ); ?>">
                            </div>
                        <?php endforeach; ?>
                        <small><?php smliser_esc_html_e( 'One price per currency. Save to add another row. Clear a row to remove that price.' ); ?></small>
                        <label class="smliser-check">
                            <input type="hidden" name="recurring" value="0">
                            <input type="checkbox" name="recurring" value="1"<?php echo $form['recurring'] ? ' checked' : ''; ?>>
                            <?php smliser_esc_html_e( 'Renew automatically every term where the payment method supports it' ); ?>
                        </label>
                    </fieldset>

                    <fieldset class="smliser-tier-offers">
                        <legend><?php smliser_esc_html_e( 'Ways to pay' ); ?></legend>
                        <small><?php smliser_esc_html_e( 'The checkout lists every way you choose here, and the buyer picks one. Stores sell at their own price; free tiers list stores only.' ); ?></small>
                        <?php if ( [] === $choices ) : ?>
                            <?php echo smliser_not_found_container( smliser__( 'No monetization provider found' ) ); ?>
                        <?php endif; ?>
                        <?php foreach ( $choices as $choice ) : ?>
                            <?php
		$pid   = $choice['provider_id'];
                        	$saved = $form['offers'][ $pid ] ?? null;
                        	?>
                            <div class="smliser-tier-offer">
                                <label class="smliser-check">
                                    <input type="hidden" name="offers[<?php echo escAttr( $pid ); ?>][enabled]" value="0">
                                    <input type="checkbox" name="offers[<?php echo escAttr( $pid ); ?>][enabled]" value="1"<?php echo null !== $saved ? ' checked' : ''; ?>>
                                    <?php if ( '' !== $choice['icon'] ) : ?>
                                        <img class="smliser-provider-icon" src="<?php echo escUrl( $choice['icon'] ); ?>" alt="" width="20" height="20">
                                    <?php endif; ?>
                                    <strong><?php echo escHtml( $choice['name'] ); ?></strong>
                                    <code><?php echo escHtml( $pid ); ?></code>
                                    <?php if ( ! $choice['ready'] ) : ?>
                                        <em><?php smliser_esc_html_e( '(not set up yet: hidden from buyers)' ); ?></em>
                                    <?php endif; ?>
                                </label>
                                <?php if ( '' !== $choice['description'] ) : ?>
                                    <p class="description"><?php echo escHtml( $choice['description'] ); ?></p>
                                <?php endif; ?>
                                <?php foreach ( $choice['schema'] as $key => $field ) :
                                	$field_id = sprintf( 'offers_%s_%s', $pid, $key );
                                	$name     = sprintf( 'offers[%s][%s]', $pid, $key );
                                	$type     = (string) ( $field['type'] ?? 'text' );
                                	$value    = $saved[ $key ] ?? $field['default'] ?? '';
                                	$value    = is_scalar( $value ) ? (string) $value : '';
                                	?>
                                    <label for="<?php echo escAttr( $field_id ); ?>"><?php echo escHtml( (string) ( $field['label'] ?? $key ) ); ?>:
                                        <?php if ( 'select' === $type ) : ?>
                                            <select name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>">
                                                <option value=""><?php smliser_esc_html_e( '-- Choose --' ); ?></option>
                                                <?php foreach ( (array) ( $field['options'] ?? [] ) as $option => $label ) : ?>
                                                    <option value="<?php echo escAttr( (string) $option ); ?>"<?php echo (string) $option === $value ? ' selected' : ''; ?>><?php echo escHtml( (string) $label ); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ( 'textarea' === $type ) : ?>
                                            <textarea name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" rows="4"><?php echo escHtml( $value ); ?></textarea>
                                        <?php elseif ( 'checkbox' === $type ) : ?>
                                            <input type="hidden" name="<?php echo escAttr( $name ); ?>" value="0">
                                            <input type="checkbox" name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" value="1"<?php echo '' !== $value && '0' !== $value ? ' checked' : ''; ?>>
                                        <?php else : ?>
                                            <input type="<?php echo escAttr( in_array( $type, [ 'number', 'url', 'email' ], true ) ? $type : 'text' ); ?>" name="<?php echo escAttr( $name ); ?>" id="<?php echo escAttr( $field_id ); ?>" value="<?php echo escAttr( $value ); ?>">
                                        <?php endif; ?>
                                        <?php if ( ! empty( $field['description'] ) ) : ?>
                                            <small><?php echo escHtml( (string) $field['description'] ); ?></small>
                                        <?php endif; ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </fieldset>

                    <p>
                        <button type="submit" class="button smliser-nav-btn"><span class="ti ti-cloud"></span> <?php echo escHtml( $form['id'] > 0 ? smliser__( 'Save tier' ) : smliser__( 'Add tier' ) ); ?></button>
                        <?php if ( $form['id'] > 0 ) : ?>
                            <a class="button smliser-nav-btn" href="<?php echo escUrl( $new_url ); ?>"><?php smliser_esc_html_e( 'Cancel' ); ?></a>
                        <?php endif; ?>
                    </p>
                </form>
                <div class="smliser-spinner"></div>
            </div>
        </div>
    <?php endif; ?>
</div>