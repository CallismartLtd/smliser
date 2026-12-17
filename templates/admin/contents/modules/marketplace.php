<?php
/**
 * The admin Modules > Marketplace page template.
 *
 * The page is a shell: it never waits for the update server. modules.js
 * reads what the update server publishes from admin/json/<kind>s/marketplace
 * (for the search term, the page and the section: Extensions or Themes) and
 * draws it as module cards into [data-marketplace-results], mirroring
 * card.php. Switching section, searching and paging do not reload the page;
 * modules.js keeps the address in step (?section=, ?search=, ?paged=).
 *
 * @author Callistus Nwachukwu
 * @var string                     $section   A ModulesPage::MARKETPLACE_SECTIONS key.
 * @var string                     $kind      The kind of module the section lists: "theme" or "extension".
 * @var string                     $search    The search term.
 * @var int                        $paged     The page number, from 1.
 * @var string                     $page_url  This section's URL.
 * @var array<string, mixed>       $menu_args The content header (its section links carry data-section).
 * @var SmartLicenseServer\Admin\ContentHandlers\ModulesPage $page_handler
 * @var SmartLicenseServer\Core\Request $request
 */

use SmartLicenseServer\Admin\ContentHandlers\ModulesPage;

$this->slot( 'admin.contents.modules.marketplace.before-content', $data );

?>
<div
	class="smliser-admin-page smliser-modules"
	id="smliser-modules"
	data-module-kind="<?php echo escAttr( $kind ); ?>"
	data-marketplace
	data-section="<?php echo escAttr( $section ); ?>"
	data-paged="<?php echo escAttr( (string) $paged ); ?>"
	data-kinds="<?php echo escAttr( (string) json_encode( ModulesPage::MARKETPLACE_KINDS ) ); ?>"
>
	<?php smliser_print_admin_content_header( $menu_args ); ?>

	<div class="smliser-page-intro">
		<div>
			<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Marketplace' ); ?></h1>
			<p class="smliser-page-lead"><?php smliser_esc_html_e( 'Themes and extensions from the official marketplace, ready to install.' ); ?></p>
		</div>
	</div>

	<div class="smliser-modules-toolbar">
		<form class="smliser-modules-search" method="get" action="<?php echo escUrl( $page_url ); ?>" role="search" data-marketplace-search>
			<input type="hidden" name="<?php echo escAttr( ModulesPage::SECTION_VAR ); ?>" value="<?php echo escAttr( $section ); ?>">
			<div class="smliser-modules-search-field">
				<i class="ti ti-search" aria-hidden="true"></i>
				<input type="search" name="search" value="<?php echo escAttr( $search ); ?>" placeholder="<?php smliser_esc_attr_e( 'Search by name, slug or author' ); ?>" aria-label="<?php smliser_esc_attr_e( 'Search the marketplace' ); ?>">
			</div>
			<button type="submit" class="smliser-btn"><?php smliser_esc_html_e( 'Search' ); ?></button>
		</form>
		<p class="smliser-modules-trust">
			<i class="ti ti-shield-check" aria-hidden="true"></i>
			<?php smliser_esc_html_e( 'Published by the update server and always signed: every package is verified before it is installed.' ); ?>
		</p>
	</div>

	<div data-marketplace-results aria-live="polite">
		<noscript>
			<p class="smliser-modules-empty"><i class="ti ti-brand-javascript"></i> <?php smliser_esc_html_e( 'JavaScript is needed to browse the marketplace.' ); ?></p>
		</noscript>
	</div>
</div>
<?php $this->slot( 'admin.contents.modules.marketplace.after-content', $data ); ?>
