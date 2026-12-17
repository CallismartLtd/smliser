<?php
/**
 * Email service providers list template file.
 *
 * @package SmartLicenseServer\templates
 * @since   0.2.0
 * @var array<string, Callismart\Mail\Providers\EmailProviderInterface> $providers
 * @var string|null $default_provider
 * @var array<int, array> $email_fields
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\OptionsPage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var \SmartLicenseServer\Email\EmailProviderIcons $icons_provider
 */

defined( 'SMLISER_ROOT' ) || exit;

$menu_args = $page_handler->get_menu_args( $request );
$this->slot( 'admin.contents.options.email.index.before-content', $data );

$current_url = smliser_get_current_url()->remove_query_param( 'message', 'section', 'provider' );
?>
<div class="smliser-admin-page">
    <?php smliser_print_admin_content_header( $menu_args ); ?>

    <div class="smliser-page-intro">
        <div>
            <h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Email' ); ?></h1>
            <p class="smliser-page-lead"><?php smliser_esc_html_e( 'How this site sends email: the default sender and provider, the settings of each provider, and a test message.' ); ?></p>
        </div>
    </div>

    <div class="smliser-options-heading">
        <h2 class="smliser-section-title"><?php smliser_esc_html_e( 'Global Email Configuration' ); ?></h2>
        <p class="smliser-section-description">
            <?php smliser_esc_html_e( 'Configure the global default options for sending emails.' ); ?>
        </p> 
    </div>
    
    <form action="" class="smliser-options-form" data-slug="default-email-save">
        
        <div class="smliser-options-form_body">
            <?php foreach ( $email_fields as $field ) : ?>
                <?php smliser_render_input_field( $field ); ?>
            <?php endforeach; ?>

            <div class="smliser-form-label-row">
                <span><?php smliser_esc_html_e( 'Save Defaults' ); ?></span>
                <span>
                    <button type="submit" id="save_email_settings" class="smliser-submit-button"><?php smliser_esc_html_e( 'Save' ); ?></button>
                </span>
            </div>
            <span class="smliser-spinner"></span>
        </div>
    </form>

    <div class="smliser-providers-grid">
        <h2 class="smliser-section-title"><?php smliser_esc_html_e( 'Email Providers' ); ?></h2>
        <div class="notice notice-info" style="margin: 10px;">
            <p class="smliser-section-description">
                <?php smliser_esc_html_e( 'Configure the email provider you want to use for outgoing system emails. The active provider is determined by the Default Email Provider setting above.' ); ?>
            </p>            
        </div>


        <div class="smliser-provider-cards">
            <?php foreach ( $providers as $provider_id => $provider ) :
            	$is_default   = $default_provider === $provider_id;
            	$provider_url = $current_url->add_query_param( 'provider', $provider_id );
            	?>
                <div class="smliser-provider-card <?php echo escAttr( $provider_id ); ?> <?php echo $is_default ? 'smliser-provider-card--active' : ''; ?>">

                    <div class="smliser-provider-card__icon-wrap">
                        <?php echo $icons_provider->render( $provider_id, $provider->get_name() ); ?>
                    </div>

                    <div class="smliser-provider-card__body">
                        <span class="smliser-provider-card__name">
                            <?php echo escHtml( $provider->get_name() ); ?>
                        </span>

                        <?php if ( $is_default ) : ?>
                            <span class="smliser-provider-card__badge"><?php smliser_esc_html_e( '✓ Active' ); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="smliser-provider-card__actions">
                        <a href="<?php echo escUrl( $provider_url->url() ); ?>"
                        class="smliser-button smliser-button--secondary">
                            <?php smliser_esc_html_e( 'Configure' ); ?>
                        </a>
                    </div>
                    <?php if ( 'php_mail' === $provider_id ) : ?>
                        <p class="smliser-provider-card__notice">
                            <?php smliser_esc_html_e( 'Not recommended for production use.' ); ?>
                        </p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="smliser-test-email" id="send-test-email">
        <h2 class="smliser-section-title"><?php smliser_esc_html_e( 'Send Test Email' ); ?></h2>
        <p class="smliser-section-description">
            <?php smliser_esc_html_e( 'Send a test email through any configured provider to verify it is working correctly. The provider must have its settings configure and saved before testing.' ); ?>
        </p>

        <form action="" class="smliser-options-form" id="smliser-test-email-form" data-slug="email-provider-test">
            <input type="hidden" name="action" value="smliser_send_test_email" />

            <div class="smliser-options-form_body">

                <?php smliser_render_input_field( [
                	'label' => smliser__( 'Provider' ),
                	'help'  => smliser__( 'Select the provider you want to test.' ),
                	'input' => [
                		'type'    => 'select',
                		'name'    => 'provider_id',
                		'value'   => $default_provider ?? '',
                		'class'   => 'smliser-form-label-row smliser-auto-select2',
                		'options' => array_map(
                			fn( $p ) => $p->get_name(),
                			$providers
                		),
                	],
                ] ); ?>

                <?php smliser_render_input_field( [
                	'label' => smliser__( 'Send To' ),
                	'help'  => smliser__( 'Email address to deliver the test message to.' ),
                	'input' => [
                		'type'  => 'text',
                		'name'  => 'test_email',
                		'value' => '',
                		'attr'  => [
                			'placeholder'  => 'you@example.com',
                			'autocomplete' => 'email',
                			'spellcheck'   => 'off',
                		],
                	],
                ] ); ?>

                <div class="smliser-form-label-row">
                    <span style="text-align: right;">
                        <button type="submit" id="send_test_email" class="smliser-submit-button"><?php smliser_esc_html_e( 'Send Test Email' ); ?></button>
                    </span>
                </div>

                <span class="smliser-spinner"></span>                

            </div>
        </form>
    </div>

</div>
<?php $this->slot( 'admin.contents.options.email.index.after-content', $data ); ?>
