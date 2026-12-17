<?php
/**
 * Admin Greeting entry class file.
 *
 * @package Callismart\AdminGreeting
 */

declare( strict_types = 1 );

namespace Callismart\AdminGreeting;

use SmartLicenseServer\Admin\AdminDashboardRegistry;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Routing\Router;
use SmartLicenseServer\Security\Context\Guard;

/**
 * Adds a public page, to try installing, enabling and disabling an extension.
 *
 * register() runs first for every enabled extension: bind services there.
 * boot() runs once all of them are registered: use services there, such as
 * the router. On the console a route added here is simply never served.
 */
final class AdminGreetingExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		if ( \is_cli() ) return;
		
		$admin_dashboard = $container->get( AdminDashboardRegistry::class );
		$assets          = $container->get( AssetsManager::class );
		$urlmanager      = $container->get( URLManager::class );

		$assets->register_style(
			'admin-greeting-admin',
			$urlmanager->extensions_url(
				'admin-greeting/admin.css',
				[ 'version' => '1.2.0' ]
			),
			[],
			'1.2.0',
			'all',
			AssetsManager::CATEGORY_ADMIN_DASHBOARD
		);
		$assets->enqueue_style( 'admin-greeting-admin' );

		$admin_dashboard->add_top_menu( 'admin_greeting', [
			'title'      => static function () use ( $container ) : string {
				$principal = $container->get( Guard::class )->get_principal();

				return AdminGreeting::admin_greeting( $principal?->get_display_name() ?? '' );
			},
			'type'       => 'button',
			'icon'       => 'ti ti-sparkles',
			'visibility' => static fn() : bool => null !== $container->get( Guard::class )->get_principal(),
			'attributes' => [
				'class' => 'smliser-top-menu-link admin-greeting-menu',
			],
		], 0 );

		$container->get( Router::class )->get(
			'/admin-greeting/hello',
			static fn( Request $request ) : Response => new Response(
				200,
				[ 'Content-Type' => 'text/plain; charset=utf-8' ],
				AdminGreeting::greeting()
			)
		);
	}
}
