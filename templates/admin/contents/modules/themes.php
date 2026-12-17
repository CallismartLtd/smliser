<?php
/**
 * The admin Modules > Themes page template.
 *
 * Section "installed" (the default) shows every theme as a module card;
 * section "upload" shows the package upload form. modules.js posts the
 * actions to admin/json/themes/* (ThemeManagement) and reloads the page.
 *
 * @author Callistus Nwachukwu
 * @var string                     $section   A ModulesPage::THEME_SECTIONS key.
 * @var list<array<string, mixed>> $cards     Module cards (ModulesPage::card()); empty outside "installed".
 * @var string                     $active    Slug of the theme rendering the pages.
 * @var string                     $recorded  Slug recorded as active.
 * @var array<string, mixed>       $menu_args The content header.
 * @var SmartLicenseServer\Admin\ContentHandlers\ModulesPage $page_handler
 * @var SmartLicenseServer\Core\Request $request
 */
$this->slot( 'admin.contents.modules.themes.before-content', $data );

$fallback = $recorded !== $active;
?>
<div class="smliser-admin-page smliser-modules" id="smliser-modules" data-module-kind="theme">
	<?php smliser_print_admin_content_header( $menu_args ); ?>

	<div class="smliser-page-intro">
		<div>
			<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Themes' ); ?></h1>
			<p class="smliser-page-lead"><?php smliser_esc_html_e( 'Themes change how the public pages look.' ); ?></p>
		</div>

		<?php if ( 'upload' !== $section ) : ?>
			<div class="smliser-modules-toolbar-actions">
				<button type="button" class="smliser-btn" data-module-page-action="check"><i class="ti ti-refresh"></i> <?php smliser_esc_html_e( 'Check for updates' ); ?></button>
				<button type="button" class="smliser-btn smliser-btn-ghost" data-module-page-action="publish" data-confirm="<?php smliser_esc_attr_e( 'Publish every installed theme\'s assets in the public folder again?' ); ?>"><i class="ti ti-world-upload"></i> <?php smliser_esc_html_e( 'Republish assets' ); ?></button>
			</div>
		<?php endif; ?>
	</div>

	<?php if ( 'upload' === $section ) :
		$form_fields	= [
			[
				'label'	=> smliser__( 'Package (.zip)' ),
				'help'	=> smliser__( 'A zip holding the theme: theme.json, templates/ and an optional assets/. A package whose top folder has another name is rearranged on upload.' ),
				'input'	=> [
					'type'	=> 'file',
					'name'	=> 'package',
					'attr'	=> [
						'accept'				=> '.zip, application/zip',
						'required'				=> true,
						'data-smliser-uploader'	=> true,
					]
				]
			],
			[
				'label'	=> smliser__( 'Checksums (.sha256)' ),
				'help'	=> '',
				'input'	=> [
					'type'	=> 'file',
					'name'	=> 'checksums',
					'attr'	=> [
						'accept'				=> '.sha256',
						'data-smliser-uploader'	=> true
					]
				]
			],
			[
				'label'	=> smliser__( 'Signature (.sha256.sig)' ),
				'help'	=> '',
				'input'	=> [
					'type'	=> 'file',
					'name'	=> 'signature',
					'attr'	=> [
						'accept'				=> '.sig',
						'data-smliser-uploader'	=> true
					]
				]
			],
			[
				'label'	=> smliser__( 'Overwrite' ),
				'help'	=> smliser__( 'Replace the installed theme of the same slug (same or newer version; downgrades are refused)' ),
				'input'	=> [
					'type'	=> 'checkbox',
					'name'	=> 'replace',
					'value'	=> '0'
				]
			],
			[
				'label'	=> smliser__( 'Trust Package' ),
				'help'	=> smliser__( 'Trust this package without a valid signature (only for a package you built or received directly: its templates run on every public page)' ),
				'input'	=> [
					'type'	=> 'checkbox',
					'name'	=> 'trust_unsigned',
					'value'	=> '0'
				]
			],
			[
				'label'	=> smliser__( 'Activate it once installed' ),
				'help'	=> smliser__( 'Activate this package after installing?' ),
				'input'	=> [
					'type'	=> 'checkbox',
					'name'	=> 'activate',
					'value'	=> '0'
				]
			],
		];

		$upload_title = smliser__( 'Upload a theme' );
		$upload_lead  = smliser__( 'Install a theme from a package file. Signed packages are verified; add the checksums and signature files beside it.' );

		include __DIR__ . '/upload.php';
		?>
	<?php else : ?>
		<?php if ( $fallback ) : ?>
			<div class="notice notice-warning">
				<i class="ti ti-alert-triangle"></i>
				<p><?php echo escHtml( sprintf( /* translators: %s: theme slug. */ smliser__( 'The active theme "%s" cannot be used, so the default theme renders the public pages. The error log says why.' ), $recorded ) ); ?></p>
			</div>
		<?php endif; ?>

		<div class="smliser-module-grid">
			<?php foreach ( $cards as $card ) : ?>
				<?php include __DIR__ . '/card.php'; ?>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
<?php $this->slot( 'admin.contents.modules.themes.after-content', $data ); ?>
