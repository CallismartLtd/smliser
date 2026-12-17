<?php
/**
 * The admin Modules > Extensions page template.
 *
 * Section "installed" (the default) shows every installed extension as a
 * module card; section "upload" shows the package upload form. modules.js
 * posts the actions to admin/json/extensions/* (ExtensionManagement) and
 * reloads the page.
 *
 * @author Callistus Nwachukwu
 * @var string                     $section   A ModulesPage::EXTENSION_SECTIONS key.
 * @var list<array<string, mixed>> $cards     Module cards (ModulesPage::card()); empty outside "installed".
 * @var array<string, mixed>       $menu_args The content header.
 * @var SmartLicenseServer\Admin\ContentHandlers\ModulesPage $page_handler
 * @var SmartLicenseServer\Core\Request $request
 */
$this->slot( 'admin.contents.modules.extensions.before-content', $data );

?>
<div class="smliser-admin-page smliser-modules" id="smliser-modules" data-module-kind="extension">
	<?php smliser_print_admin_content_header( $menu_args ); ?>

	<div class="smliser-page-intro">
		<div>
			<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Extensions' ); ?></h1>
			<p class="smliser-page-lead"><?php smliser_esc_html_e( 'Extensions add features to this installation. An enabled extension\'s PHP runs on every request, so enable only extensions you trust; changes apply from the next request.' ); ?></p>
		</div>

		<?php if ( 'upload' !== $section ) : ?>
			<div class="smliser-modules-toolbar-actions">
				<button type="button" class="smliser-btn" data-module-page-action="check"><i class="ti ti-refresh"></i> <?php smliser_esc_html_e( 'Check for updates' ); ?></button>
				<button type="button" class="smliser-btn smliser-btn-ghost" data-module-page-action="publish" data-confirm="<?php smliser_esc_attr_e( 'Publish every installed extension\'s assets in the public folder again?' ); ?>"><i class="ti ti-world-upload"></i> <?php smliser_esc_html_e( 'Republish assets' ); ?></button>
			</div>
		<?php endif; ?>
	</div>

	<?php if ( 'upload' === $section ) :
		$form_fields	= [
			[
				'label'	=> smliser__( 'Package (.zip)' ),
				'help'	=> smliser__( 'A zip holding one folder named after the extension (extension.json, src/ and an optional assets/). PHP is allowed anywhere except assets/; links, server configuration files and paths outside the extension folder are refused.' ),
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
				'help'	=> smliser__( 'Replace the installed extension of the same slug (same or newer version; downgrades are refused)' ),
				'input'	=> [
					'type'	=> 'checkbox',
					'name'	=> 'replace',
					'value'	=> '0'
				]
			],
			[
				'label'	=> smliser__( 'Trust Package' ),
				'help'	=> smliser__( 'Trust this package without a valid signature (only for a package you built or received directly: once enabled, its PHP runs on every request)' ),
				'input'	=> [
					'type'	=> 'checkbox',
					'name'	=> 'trust_unsigned',
					'value'	=> '0'
				]
			],
			[
				'label'	=> smliser__( 'Enable it once installed' ),
				'help'	=> smliser__( 'Enable this extension after installing? It loads from the next request on.' ),
				'input'	=> [
					'type'	=> 'checkbox',
					'name'	=> 'enable',
					'value'	=> '0'
				]
			],
		];

		$upload_title = smliser__( 'Upload an extension' );
		$upload_lead  = smliser__( 'Install an extension from a package file. Signed packages are verified; add the checksums and signature files beside it.' );

		include __DIR__ . '/upload.php';
		?>
	<?php elseif ( [] === $cards ) : ?>
		<div class="smliser-empty-state">
			<i class="ti ti-puzzle"></i>
			<strong><?php smliser_esc_html_e( 'No extensions yet' ); ?></strong>
			<p><?php smliser_esc_html_e( 'No extension is installed. Upload a package, or install one from the marketplace.' ); ?></p>
		</div>
	<?php else : ?>
		<div class="smliser-module-grid">
			<?php foreach ( $cards as $card ) : ?>
				<?php include __DIR__ . '/card.php'; ?>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
<?php $this->slot( 'admin.contents.modules.extensions.after-content', $data ); ?>
