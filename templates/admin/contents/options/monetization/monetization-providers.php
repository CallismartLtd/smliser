<?php
/**
 * Admin monetization page - All providers list
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 * @var \SmartLicenseServer\Core\Request $request
 * @var array<int|string, \SmartLicenseServer\Monetization\Providers\MonetizationProviderInterface> $providers
 * @var array<int|string, string> $icons        On-site providers' icon URLs, by provider ID.
 * @var array<int|string, string> $descriptions On-site providers' descriptions, by provider ID.
 * @var \SmartLicenseServer\Admin\ContentHandlers\OptionsPage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

defined( 'SMLISER_ROOT' ) || exit; ?>
<?php $this->slot( 'admin.contents.options.monetization.monetization-providers.before-content', $data ); ?>

<div class="smliser-admin-page">
    <?php smliser_print_admin_content_header( $page_handler->get_menu_args( $request ) ); ?>

    <div class="smliser-page-intro">
        <div>
            <h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Monetization providers' ); ?></h1>
            <p class="smliser-page-lead"><?php smliser_esc_html_e( 'The payment providers licenses can be sold through, and their settings.' ); ?></p>
        </div>
    </div>
    <div class="smliser-table-wrapper">
        <table class="smliser-table widefat striped">
            <thead>
                <tr>
                    <th><?php smliser_esc_html_e( 'Provider ID' ); ?></th>
                    <th><?php smliser_esc_html_e( 'Provider Name' ); ?></th>
                    <th><?php smliser_esc_html_e( 'Action' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach( $providers as $id => $provider ) : ?>
                    <tr>
                        <td><?php echo escHtml( $id ); ?></td>
                        <td>
                            <span class="smliser-check">
                                <?php if ( isset( $icons[ $id ] ) ) : ?>
                                    <img class="smliser-provider-icon" src="<?php echo escUrl( $icons[ $id ] ); ?>" alt="" width="20" height="20">
                                <?php endif; ?>
                                <strong><?php echo escHtml( $provider::get_name() ); ?></strong>
                            </span>
                            <?php if ( '' !== ( $descriptions[ $id ] ?? '' ) ) : ?>
                                <p class="description"><?php echo escHtml( $descriptions[ $id ] ); ?></p>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ( empty( $provider->get_settings_schema() ) ) : ?>
                                <span><?php smliser_esc_html_e( 'No settings' ); ?></span>
                            <?php else : ?>
                                <a href="<?php
								echo escUrl( $urlmanager->admin_options_url( 'monetization' )
									->add_query_params( ['provider' => $provider::get_id() ] )->url()
								); ?>"
                                class="button smliser-nav-btn"> <i class="ti ti-settings"></i> <?php smliser_esc_html_e( 'Configure' ); ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php $this->slot( 'admin.contents.options.monetization.monetization-providers.after-content', $data ); ?>
