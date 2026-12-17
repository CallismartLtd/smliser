<?php
/**
 * Admin dashboard menu template
 * 
 * @author Callistus Nwachukwu
 * @var \SmartLicenseServer\Admin\AdminDashboardRegistry $registry
 * @var array{
 *      title: string,
 *      slug: string,
 *      handler: class-string<\SmartLicenseServer\Admin\Contracts\AdminPageInterface>,
 *      icon: string, index_title: string, visibility: bool|(callable(): bool)
 * }|null $current_menu
 * @var array{
 *      title: string,
 *      slug: string,
 *      callback: callable,
 *      visibility: bool|(callable(): bool)
 *  }|null $current_submenu
 * 
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */
defined( 'SMLISER_ROOT' ) || exit; ?>

<nav class="dashboard-left-menu" id="dashboard-left-menu" aria-label="<?php smliser_esc_attr_e( 'Primary' ); ?>">
    <?php $this->slot( 'admin.menu.before-content', $data ); ?>
    <ul class="dashboard-menu-list">
        <?php foreach ( $registry->all() as $key => $menu ) : ?>
            <?php if ( ( is_callable( $menu['visibility'] ) && ! $menu['visibility']() ) || ! $menu['visibility'] ) : continue; ?>
            <?php endif; ?>

            <?php
			$url                = $urlmanager->admin_url( $menu['slug'] );
        	$has_submenu        = $registry->has_submenu( $key );
        	$is_current_section = $menu['slug'] === ( $current_menu['slug'] ?? '' );
        	$is_index_page      = $is_current_section && null === $current_submenu;
        	// A menu whose page is one of its submenus lists that submenu once, not twice.
        	$index_submenu      = $has_submenu ? $registry->get_index_submenu( $key ) : null;
        	$submenu_id         = 'dashboard-submenu-' . $key;

        	$extra_li_class  = $is_current_section ? ' is-open is-current' : '';
        	$extra_li_class .= $has_submenu ? ' has-submenu' : '';
        	?>
            <li class="dashboard-menu-item<?php echo escAttr( $extra_li_class ); ?>" id="menu-<?php echo escAttr( $key ); ?>">
                <?php
        		// A menu with submenus opens them (dashboard.js); its own page is the first
        		// submenu entry. It stays a link, so the collapsed sidebar can still go there.
        	?>
                <a
                    href="<?php echo escUrl( $url->url() ); ?>"
                    class="dashboard-menu-link"
                    <?php if ( $has_submenu ) : ?>
                        data-toggle="submenu"
                        aria-controls="<?php echo escAttr( $submenu_id ); ?>"
                        aria-expanded="<?php echo $is_current_section ? 'true' : 'false'; ?>"
                    <?php elseif ( $is_index_page ) : ?>
                        aria-current="page"
                    <?php endif; ?>
                >
                    <span class="dashboard-menu-icon <?php echo escAttr( $menu['icon'] ); ?>" aria-hidden="true"></span>

                    <span class="dashboard-menu-text"><?php echo escHtml( $menu['title'] ); ?></span>

                    <?php if ( $has_submenu ) : ?>
                        <span class="dashboard-menu-arrow" aria-hidden="true"></span>
                    <?php endif; ?>
                </a>

                <?php if ( $has_submenu ) : ?>
                    <ul class="dashboard-submenu" id="<?php echo escAttr( $submenu_id ); ?>">
                        <?php // The menu's name atop the flyout of the collapsed sidebar; the link already names it for screen readers. ?>
                        <li class="dashboard-submenu-heading" aria-hidden="true"><?php echo escHtml( $menu['title'] ); ?></li>
                        <?php if ( null === $index_submenu ) : ?>
                            <li class="dashboard-submenu-item<?php echo $is_index_page ? ' is-current' : ''; ?>">
                                <a
                                    href="<?php echo escUrl( $url->url() ); ?>"
                                    class="dashboard-submenu-link"
                                    <?php echo $is_index_page ? ' aria-current="page"' : ''; ?>
                                >
                                    <?php echo escHtml( $menu['index_title'] ); ?>
                                </a>
                            </li>
                        <?php endif; ?>

                        <?php foreach ( $registry->get_submenu( $key ) as $submenu ) : ?>
                            <?php if ( ( is_callable( $submenu['visibility'] ) && ! $submenu['visibility']() ) || ! $submenu['visibility'] ) : continue; ?>
                            <?php endif; ?>
                            <?php
        				$sub_url        = $urlmanager->admin_url( $menu['slug'], $submenu['slug'] );
                        	$is_current_sub = $is_current_section && null !== $current_submenu && $submenu['slug'] === $current_submenu['slug'];
                        	?>
                            <li class="dashboard-submenu-item<?php echo $is_current_sub ? ' is-current' : ''; ?>" id="submenu-<?php echo escAttr( $key . '-' . $submenu['slug'] ); ?>">
                                <a
                                    href="<?php echo escUrl( $sub_url->url() ); ?>"
                                    class="dashboard-submenu-link"
                                    <?php echo $is_current_sub ? ' aria-current="page"' : ''; ?>
                                >
                                    <?php echo escHtml( $submenu['title'] ); ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php $this->slot( 'admin.menu.after-content', $data ); ?>
</nav>

<script>
    var wrapper = document.querySelector( '#dashboard-wrapper' );
    restoreCollapsedState( wrapper );
</script>