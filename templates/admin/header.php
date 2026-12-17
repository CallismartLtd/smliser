<?php
/**
 * Dashboard Header.
 *
 * Renders the HTML document opening, <head> section (title, meta tags,
 * styles, scripts placeholders) and opens the <body> tag.
 *
 * Define DASHBOARD_PAGE_TITLE before including this file to set a custom
 * page title. Falls back to a default when not set.
 *
 * @package Dashboard
 * @var string $title
 * @var string $theme
 * @var bool $collapsed
 * @var \SmartLicenseServer\Admin\AdminDashboardRegistry $registry
 * @var \SmartLicenseServer\Assets\AssetsManager $assets_manager
 * @var \SmartLicenseServer\Core\SiteFavicon|null $favicon The site icon.
 */

use SmartLicenseServer\Assets\AssetsManager;

?>
<!DOCTYPE html>
<html <?php echo smliser_language_attributes(); // phpcs:ignore -- escaped. ?> data-theme="<?php echo $theme ? escAttr( $theme ) : ''; ?>" data-menu-state="<?php echo $collapsed ? ' is-collapsed' : '' ?>"<?php echo ! empty( $html_class ) ? ' class="' . escAttr( $html_class ) . '"' : ''; ?>>
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo escHtml( $title ?? smliser__( 'Dashboard' ) ); ?></title>
	<?php echo isset( $favicon ) ? $favicon->link_tag() : ''; // phpcs:ignore -- escaped by SiteFavicon::link_tag(). ?>

	<?php $assets_manager->print_style( 'view-transition' ); ?>
	<?php $assets_manager->print_category_styles( AssetsManager::CATEGORY_ADMIN_DASHBOARD ); ?>

	<?php $assets_manager->print_js_constants(); ?>
	<?php $assets_manager->print_category_scripts( AssetsManager::CATEGORY_ADMIN_DASHBOARD, false ); ?>

</head>
<body>

    <div class="dashboard-wrapper" id="dashboard-wrapper">
		<?php $this->slot( 'admin.header.before-top-menu', $data ); ?>
		<header class="dashboard-top-menu">
			<div class="dashboard-top-menu-left">
				<button type="button" class="dashboard-menu-toggle" id="dashboard-menu-toggle" aria-label="<?php smliser_esc_attr_e( 'Collapse menu' ); ?>" aria-controls="dashboard-left-menu" aria-expanded="true">
					<span></span><span></span><span></span>
				</button>
				<button type="button" class="dashboard-mobile-menu-toggle" id="dashboard-mobile-menu-toggle" aria-label="<?php smliser_esc_attr_e( 'Open menu' ); ?>" aria-controls="dashboard-left-menu" aria-expanded="false">
					<span></span><span></span><span></span>
				</button>
			</div>

			<div class="dashboard-top-menu-right">
				<?php foreach ( $registry->get_top_menus() as $key => $item ) : ?>
					<?php echo render_top_menu_item( $item ); ?>
				<?php endforeach; ?>
			</div>
		</header>
		<?php $this->slot( 'admin.header.after-top-menu', $data ); ?>