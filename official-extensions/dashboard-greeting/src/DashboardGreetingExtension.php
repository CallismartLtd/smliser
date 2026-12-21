<?php
/**
 * Dashboard Greeting entry class file.
 *
 * @package Callismart\DashboardGreeting
 */

declare( strict_types = 1 );

namespace Callismart\DashboardGreeting;

use SmartLicenseServer\Admin\AdminDashboardRegistry;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Security\Context\Guard;

/**
 * Adds a time-aware, animated greeting to the admin dashboard's top menu.
 *
 * register() runs first for every enabled extension: bind services there.
 * boot() runs once all of them are registered: use services there, such as
 * the router. On the console a route added here is simply never served.
 */
final class DashboardGreetingExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		if ( \is_cli() ) return;

		$admin_dashboard = $container->get( AdminDashboardRegistry::class );
		$assets          = $container->get( AssetsManager::class );
		$urlmanager      = $container->get( URLManager::class );

		$assets->register_style(
			'dashboard-greeting-admin',
			$urlmanager->extensions_url(
				'dashboard-greeting/admin.css',
				[ 'version' => '1.0.0' ]
			),
			[],
			'1.0.0',
			'all',
			AssetsManager::CATEGORY_ADMIN_DASHBOARD
		);
		$assets->enqueue_style( 'dashboard-greeting-admin' );

		$admin_dashboard->add_top_menu( 'dashboard_greeting', [
			'title'      => static function () use ( $container ) : string {
				$principal = $container->get( Guard::class )->get_principal();

				return DashboardGreeting::greeting( $principal?->get_display_name() ?? '' );
			},
			'type'       => 'button',
			'icon'       => 'ti ti-sparkles',
			'visibility' => static fn() : bool => null !== $container->get( Guard::class )->get_principal(),
			'attributes' => [
				'class' => 'smliser-top-menu-link dashboard-greeting-menu',
			],
		], 0 );
	}
}
