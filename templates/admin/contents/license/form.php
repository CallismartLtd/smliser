<?php
/**
 * License edit form
 * 
 * @var \SmartLicenseServer\Core\Request $request
 * @var int $license_id
 * @var array $form_fields
 * @var \SmartLicenseServer\Admin\ContentHandlers\LicensePage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var \SmartLicenseServer\Monetization\License|null $license
 * @var string $tab
 */

defined( 'SMLISER_ROOT' ) || exit;

/** @var array $args */
$this->slot( 'admin.contents.license.form.before-content', $data );
$args = $page_handler->get_menu_args( $request );

if ( 'add-new' !== $tab ) {
	\array_unshift(
		$args['actions'],
		[
			'title' => smliser__( 'View License' ),
			'label' => smliser__( 'View license' ),
			'url'   => $urlmanager->admin_license_page_url( 'view', ['id' => $license_id] ),
			'icon'  => 'ti ti-eye'
		]
	);
}
?>

<div class="smliser-admin-page">
    <?php smliser_print_admin_content_header( $args ); ?>

    <form class="smliser-form-container smliser-license-form" data-slug="license-save">
        <?php foreach( $form_fields as $field ) : ?>
            <?php smliser_render_input_field( $field ); ?>
        <?php endforeach; ?>

        <label for="save_license" class="smliser-form-label-row">
            <span><?php smliser_esc_html_e( 'Save License' ); ?></span>
            <button type="submit" id="save_license" class="smliser-submit-button"><?php printf( '%s', isset( $license ) ? 'Update' : 'Save' ); ?></button>
        </label>
        <span class="smliser-spinner"></span>
    </form>
</div>
<?php $this->slot( 'admin.contents.license.form.after-content', $data ); ?>
