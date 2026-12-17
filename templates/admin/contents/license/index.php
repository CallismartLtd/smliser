<?php
/**
 * The admin license page dashboard template.
 * 
 * @author Callistus Nwachukwu
 * @package Smliser\templates
 * @var SmartLicenseServer\Monetization\License[] $licenses
 * @var SmartLicenseServer\Core\Request $request
 * @var SmartLicenseServer\Core\URL $add_url
 * @var SmartLicenseServer\Core\URL $current_url
 * @var array $pagination
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

defined( 'SMLISER_ROOT' ) || exit;

/** @var array $args */
$this->slot( 'admin.contents.license.index.before-content', $data );
$args = $page_handler->get_menu_args( $request );

unset( $args['breadcrumbs'][0] ); // Remove the home link.

\array_unshift(
	$args['actions'],
	[
		'title' => smliser__( 'Add New License' ),
		'label' => smliser__( 'Add New' ),
		'url'   => $add_url,
		'icon'  => 'ti ti-plus',
	],

	[
		'title' => smliser__( 'View Activity Logs' ),
		'label' => smliser__( 'Activity Logs' ),
		'url'   => $urlmanager->admin_license_page_url( 'logs' ),
		'icon'  => 'ti ti-activity',
	]

);
?>
<div class="smliser-admin-page smliser-app-overview smliser-list-overview">
    <?php smliser_print_admin_content_header( $args ); ?>
    <?php if ( $message = $request->get( 'message' ) ) : ?>
        <div class="notice notice-info is-dismissible"><p><?php echo escHtml( $message ); ?></p></div>
    <?php endif; ?>

    <?php $base_url = $urlmanager->admin_license_page_url(); ?>
    <section class="smliser-panel smliser-app-overview_panel" aria-labelledby="licenses-filters-title">
        <header class="smliser-app-overview_panel-head">
            <h2 id="licenses-filters-title"><?php smliser_esc_html_e( 'Filters' ); ?></h2>
            <?php if ( $request->get( 'search_term' ) || $request->get( 'limit' ) ) : ?>
                <span class="smliser-app-overview_panel-links"><a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a></span>
            <?php endif; ?>
        </header>
        <form class="smliser-log-filters" method="get" action="<?php echo escUrl( $base_url->url() ); ?>" role="search">
            <?php foreach ( $base_url->get_query_params() as $name => $value ) : ?>
                <?php if ( is_scalar( $value ) ) : ?>
                    <input type="hidden" name="<?php echo escAttr( (string) $name ); ?>" value="<?php echo escAttr( (string) $value ); ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <label class="smliser-log-filters_field smliser-log-filters_field--wide">
                <span><?php smliser_esc_html_e( 'Search' ); ?></span>
                <input type="search" name="search_term" value="<?php echo escAttr( (string) $request->get( 'search_term', '' ) ); ?>" placeholder="<?php smliser_esc_attr_e( 'Search licenses...' ); ?>">
            </label>
            <label class="smliser-log-filters_field">
                <span><?php smliser_esc_html_e( 'Per page' ); ?></span>
                <select name="limit">
                    <?php foreach ( [ 10, 20, 50, 100 ] as $limit ) : ?>
                        <option value="<?php echo escAttr( (string) $limit ); ?>"<?php echo $limit === (int) $request->get( 'limit', 20 ) ? ' selected' : ''; ?>><?php echo escHtml( (string) $limit ); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="smliser-log-filters_submit"><button type="submit" class="smliser-btn smliser-btn-primary"><i class="ti ti-filter" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Apply' ); ?></button></div>
        </form>
    </section>
    <div class="smliser-table-wrapper">

        <?php if ( empty( $licenses ) ) : ?>
            <?php echo sanitize_html( smliser_not_found_container( $request->get( 'search_term' ) ? smliser__( 'No licenses found.' ) : smliser__( 'All licenses will appear here' ) ) ); ?>
        <?php else : ?>
            <form id="smliser-bulk-action-form" method="post">
            
                <div class="smliser-actions-wrapper">
                    <div class="smliser-bulk-actions">
                        <select name="bulk_action" id="smliser-bulk-action" class="smliser-bulk-action-select" required>
                            <option value=""><?php echo smliser_esc_html__( 'Bulk Actions' ); ?></option>
                            <option value=""><?php echo smliser_esc_html__( 'Auto Calc' ); ?></option>
                            <option value="Deactivated"><?php echo smliser_esc_html__( 'Deactivate' ); ?></option>
                            <option value="Suspended"><?php echo smliser_esc_html__( 'Suspend' ); ?></option>
                            <option value="Revoked"><?php echo smliser_esc_html__( 'Revoke' ); ?></option>
                            <option value="delete"><?php echo smliser_esc_html__( 'Delete' ); ?></option>
                        </select>
                        <button type="submit" class="button action smliser-bulk-action-button"><?php echo smliser_esc_html__( 'Apply' ); ?></button>
                    </div>
                </div>
            
                <input type="hidden" name="action" value="smliser_bulk_action">
                <input type="hidden" name="context" value="license">
                <table class="smliser-table widefat striped">
                    <thead>
                    <tr>
                        <th><input type="checkbox" id="smliser-select-all"></th>
                        <th><?php echo smliser_esc_html__( 'License ID' ); ?></th>
                        <th><?php echo smliser_esc_html__( 'Licensee Name' ); ?></th>
                        <th><?php echo smliser_esc_html__( 'License Key' ); ?></th>
                        <th><?php echo smliser_esc_html__( 'Service ID' ); ?></th>
                        <th><?php echo smliser_esc_html__( 'Licensed App' ); ?></th>
                        <th><?php echo smliser_esc_html__( 'Status' ); ?></th>
                    </tr>
                    </thead>
                    <tbody>
            
                        <?php foreach ( $licenses as $license ) :
                        	?>        
                            <tr>
                                <td><input type="checkbox" class="smliser-license-checkbox" name="ids[]" value="<?php echo escAttr( $license->get_id() ); ?>"> </td>
                                <td class="smliser-edit-row">
                                    <?php echo escHtml( $license->get_id() ); ?>
                                    <p class="smliser-edit-link">
                                        <a href="<?php echo
                        					escUrl( $urlmanager->admin_license_page_url(
                        						'edit',['id' => $license->get_id()]
                        					)->url() ); ?>"><?php smliser_esc_html_e( 'edit' ); ?></a>|
                                        <a href="<?php echo
                        					escUrl( $urlmanager->admin_license_page_url(
                        						'view', ['id' => $license->get_id()]
                        					)->url() ); ?>"><?php smliser_esc_html_e( 'view' ); ?></a>
                                    </p>
                                </td>
                            
                                <td><?php echo escHtml( $license->get_licensee_fullname() ); ?></td>
                                <td>
                                    <div class="smliser-license-obfuscation">
                                        <div class="smliser-license-obfuscation_data">
                                            <span class="smliser-license-input">
                                                <input type="text" id="<?php echo escHtml( $license->get_id() ); ?>" value="<?php echo escHtml( $license->get_license_key() ) ?>" readonly class="smliser-license-text" />
                                                <span class="ti ti-copy copy-key smliser-tooltip" title="<?php smliser_esc_attr_e( 'copy license key' ); ?>"></span>
                                            </span>

                                            <span class="smliser-obfuscated-license-text">
                                                <?php echo $license->get_partial_key(); ?>
                                            </span>
                                        </div>
                                        <input type="checkbox" id="<?php echo intval( microtime( true ) ); ?>" class="smliser-licence-key-visibility-toggle smliser-tooltip" title="<?php smliser_esc_attr_e( 'toggle visibility' ); ?>">
                                    </div>
                                </td>
                                <td><?php echo escHtml( $license->get_service_id() ); ?></td>
                                <td><?php echo escHtml( $license->get_app_prop() ); ?></td>
                                <td><?php echo escHtml( $license->get_status() ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
            <?php smliser_render_pagination( $pagination, $current_url->url() ); ?>
        <?php endif; ?>
    </div>
</div>
<?php $this->slot( 'admin.contents.license.index.after-content', $data ); ?>
