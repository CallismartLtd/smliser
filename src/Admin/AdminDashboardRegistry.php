<?php
/**
 * SmartLicenseServer Admin Menu Configuration
 *
 * @package SmartLicenseServer\Admin
 */

namespace SmartLicenseServer\Admin;

use SmartLicenseServer\Admin\Contracts\AdminPageInterface;
use SmartLicenseServer\Admin\ContentHandlers\AccessControlPage;
use SmartLicenseServer\Admin\ContentHandlers\BulkMessagePage;
use SmartLicenseServer\Admin\ContentHandlers\DashboardPage;
use SmartLicenseServer\Admin\ContentHandlers\LicensePage;
use SmartLicenseServer\Admin\ContentHandlers\OptionsPage;
use SmartLicenseServer\Admin\ContentHandlers\RepositoryPage;
use SmartLicenseServer\Admin\ContentHandlers\ModulesPage;
use SmartLicenseServer\Admin\ContentHandlers\ToolsPage;
use SmartLicenseServer\Contracts\AbstractDashboardRegistry;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Security\Context\Guard;

final class AdminDashboardRegistry extends AbstractDashboardRegistry {

	public function __construct(
		protected URLManager $urlmanager,
		protected Container $container
	) {}

	/**
	 * Register an admin menu, listed only for those who may open it.
	 *
	 * Its visibility is combined with AdminAreas: a page only platform roles
	 * holding its area's capability may open (AdminAreas::PAGES, or the
	 * "capability" an extension's menu data names; otherwise the system
	 * administrator's alone). The admin index template refuses (403) a
	 * page whose menu is not visible, so what is listed and what opens agree.
	 *
	 * @param string   $key      Menu key.
	 * @param array    $data     Menu data; may hold "capability".
	 * @param int|null $position
	 * @return static
	 */
	public function register( string $key, array $data, ?int $position = null ) : static {
		$visibility = $data['visibility'] ?? true;
		$capability = AdminAreas::page_capability( $key, isset( $data['capability'] ) ? (string) $data['capability'] : null );

		$data['visibility'] = function () use ( $visibility, $capability ) : bool {
			if ( ! AdminAreas::allows( $this->container->get( Guard::class )->get_principal(), $capability ) ) {
				return false;
			}

			return is_callable( $visibility ) ? (bool) $visibility() : (bool) $visibility;
		};

		return parent::register( $key, $data, $position );
	}

	/**
	 * Whether the current principal may open a resolved page (its menu is visible to them).
	 *
	 * @param array{menu: array} $resolved From resolve_page().
	 * @return bool
	 */
	public function is_page_allowed( array $resolved ) : bool {
		$visibility = $resolved['menu']['visibility'] ?? false;

		return is_callable( $visibility ) ? (bool) $visibility() : (bool) $visibility;
	}

	protected function boot() : void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;
   
		$core_menu = [
			DashboardPage::class,
			RepositoryPage::class,
			LicensePage::class,
			BulkMessagePage::class,
			AccessControlPage::class,
			ModulesPage::class,
			ToolsPage::class,
			OptionsPage::class
		];

		foreach( $core_menu as $id ) {
			/** @var AdminPageInterface */
			$class = $this->container->get( $id );
			$this->register( $class->get_menu_key(), $class->get_menu_data() );
			
			foreach( $class->get_submenu() as $value ) {
				$this->add_submenu( $class->get_menu_key(), $value );
			}
		}

		$this->add_top_menu( 'theme_toggle', [
			'type'  => 'button',
			'icons' => [
				[ 'class' => 'dashboard-theme-icon dashboard-theme-icon-light ti ti-moon', 'attributes' => [ 'aria-hidden' => 'true' ] ],
				[ 'class' => 'dashboard-theme-icon dashboard-theme-icon-dark ti ti-sun', 'attributes' => [ 'aria-hidden' => 'true' ] ],
			],
			'attributes' => [
				'id'         => 'dashboard-theme-toggle',
				'class'      => 'dashboard-theme-toggle',
				'aria-label' => smliser__( 'Toggle theme' ),
			],
			'visibility' => true,
		] );
		
		$this->add_top_menu( 'client_dashboard', [
			'title'      => smliser__( 'Client Dashboard' ),
			'type'       => 'link',
			'href'       => $this->urlmanager->client_dashboard_url(),
			'visibility' => true,
			'icon'       => 'ti ti-user',
			'attributes' => [
				'class' => 'dashboard-home-url smliser-top-menu-link'
			]
		] );

		$this->add_top_menu( 'home_url', [
			'title'      => smliser__( 'Home' ),
			'type'       => 'link',
			'href'       => $this->urlmanager->url( '/' ),
			'visibility' => true,
			'icon'       => 'ti ti-home',
			'attributes' => [
				'class' => 'dashboard-home-url smliser-top-menu-link'
			]
		] );

		$this->add_top_menu( 'logout_button', [
			'title'      => smliser__( 'Logout' ),
			'type'       => 'link',
			'href'       => $this->urlmanager->logout_url(),
			'visibility' => true,
			'icon'       => 'ti ti-logout',
			'attributes' => [
				'class' => 'smliser-top-menu-link'
			]
		] );
	}

	/**
	 * {@inheritdoc}
	 */
	protected function page_contract() : string {
		return AdminPageInterface::class;
	}

	/**
	 * Determine whether a key represents the root/overview menu item.
	 *
	 * @param string $key Already canonicalized.
	 * @return bool
	 */
	public function is_root_menu( string $key ) : bool {
		$key = $this->canonical_key( $key );
		return 'overview' === $key;
	}
}
