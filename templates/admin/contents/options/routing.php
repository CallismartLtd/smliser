<?php
/**
 * Page routing options template.
 * 
 * @author Callistus
 * @package Smliser\templates
 * @since 0.2.0
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\OptionsPage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

defined( 'SMLISER_ROOT' ) || exit;

$menu_args = $page_handler->get_menu_args( $request ); ?>
<?php $this->slot( 'admin.contents.options.routing.before-content', $data ); ?>

<div class="smliser-admin-page smliser-settings">
    <?php smliser_print_admin_content_header( $menu_args ); ?>

    <div class="smliser-page-intro">
        <div>
            <h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Routes' ); ?></h1>
            <p class="smliser-page-lead"><?php smliser_esc_html_e( 'The URL prefixes of the admin, the client dashboard and the public repository pages.' ); ?></p>
        </div>
    </div>

    <?php if ( $message = $request->query( 'message' ) ) : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php echo escHtml( $message ); ?></p>
        </div>
    <?php endif; ?>

    <form class="smliser-options-form smliser-settings-form" data-slug="route-url-prefixes">
        <span class="smliser-spinner"></span>
        <input type="hidden" name="action" value="smliser_save_route_options">

        <section class="smliser-settings-section" aria-labelledby="settings-routes-title">
            <header class="smliser-settings-section-header">
                <span class="smliser-settings-section-icon" aria-hidden="true"><i class="ti ti-route"></i></span>
                <div>
                    <h2 id="settings-routes-title"><?php smliser_esc_html_e( 'URL prefixes' ); ?></h2>
                    <p><?php smliser_esc_html_e( 'Changing these values will update the public URLs of your hosted applications. Any existing links shared with users may stop working until they are updated.' ); ?></p>
                </div>
            </header>

            <div class="smliser-settings-section-fields">
                <?php foreach ( $page_handler->get_routing_fields() as $field ) : ?>
                    <?php smliser_render_input_field( $field ); ?>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="smliser-settings-actions" data-state="clean">
            <p class="smliser-settings-actions_status" aria-live="polite"
                data-text-clean="<?php smliser_esc_attr_e( 'No unsaved changes' ); ?>"
                data-text-dirty="<?php smliser_esc_attr_e( 'Unsaved changes' ); ?>"
                data-text-saved="<?php smliser_esc_attr_e( 'All changes saved' ); ?>"
            ><?php smliser_esc_html_e( 'No unsaved changes' ); ?></p>
            <button type="submit" class="smliser-btn smliser-btn-primary"><?php smliser_esc_html_e( 'Save changes' ); ?></button>
        </div>
    </form>
</div>
<?php $this->slot( 'admin.contents.options.routing.after-content', $data ); ?>
