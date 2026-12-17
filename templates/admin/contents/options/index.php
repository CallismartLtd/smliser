<?php
/**
 * General settings template file.
 *
 * The settings in sections (OptionsPage::general_settings_sections()), each a
 * card with its title, what it is for, and its fields; one Save bar for all.
 * core.js posts the form to options-form/general-settings-save.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\templates
 * @since 0.2.0
 * @var SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\OptionsPage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var array{auto: string, light: string, dark: string} $themes
 * @var string $preferences_url
 */

defined( 'SMLISER_ROOT' ) || exit;

$menu_args = $page_handler->get_menu_args( $request );
$this->slot( 'admin.contents.options.index.before-content', $data );
// The menu's own page: like the other menus' pages, its name alone.
$menu_args['breadcrumbs'] = [ [ 'label' => $menu_args['breadcrumbs'][0]['label'], 'icon' => 'ti ti-home' ] ];

?>
<div class="smliser-admin-page smliser-settings">
	<?php smliser_print_admin_content_header( $menu_args ); ?>

	<div class="smliser-page-intro">
		<div>
			<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'General settings' ); ?></h1>
			<p class="smliser-page-lead"><?php smliser_esc_html_e( 'How this repository presents itself, shows dates, and creates licenses.' ); ?></p>
		</div>
	</div>

	<?php $this->render( 'admin.contents.options.theme', [ 'theme' => $theme, 'themes' => $themes, 'preferences_url' => $preferences_url ] ); ?>

	<form action="" class="smliser-options-form smliser-settings-form" data-slug="general-settings-save">
		<span class="smliser-spinner"></span>

		<?php foreach ( $page_handler->general_settings_sections() as $key => $section ) : ?>
			<section class="smliser-settings-section" id="<?php echo escAttr( 'settings-' . $key ); ?>" aria-labelledby="<?php echo escAttr( 'settings-' . $key . '-title' ); ?>">
				<header class="smliser-settings-section-header">
					<span class="smliser-settings-section-icon" aria-hidden="true"><i class="<?php echo escAttr( $section['icon'] ); ?>"></i></span>
					<div>
						<h2 id="<?php echo escAttr( 'settings-' . $key . '-title' ); ?>"><?php echo escHtml( $section['title'] ); ?></h2>
						<p><?php echo escHtml( $section['description'] ); ?></p>
					</div>
				</header>

				<div class="smliser-settings-section-fields">
					<?php foreach ( $section['fields'] as $field ) : ?>
						<?php if ( isset( $field['template'] ) ) : ?>
							<?php $this->render( $field['template'], [ 'field' => $field ] ); ?>
						<?php else : ?>
							<?php smliser_render_input_field( $field ); ?>
						<?php endif; ?>
					<?php endforeach; ?>

					<?php if ( 'site' === $key ) : ?>
						<?php $this->render( 'admin.contents.options.site-image-field', [ 'field' => $page_handler->favicon_field() ] ); ?>
						<?php $this->render( 'admin.contents.options.site-image-field', [ 'field' => $page_handler->logo_field() ] ); ?>
					<?php endif; ?>
				</div>
			</section>
		<?php endforeach; ?>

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
<?php $this->slot( 'admin.contents.options.index.after-content', $data ); ?>
