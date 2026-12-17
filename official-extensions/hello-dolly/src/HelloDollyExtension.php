<?php
/**
 * Hello Dolly entry class file.
 *
 * @package Callismart\HelloDolly
 */

declare( strict_types = 1 );

namespace Callismart\HelloDolly;

use SmartLicenseServer\Admin\AdminDashboardRegistry;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\ClientDashboard\ClientDashboardRegistry;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Environments\Application\Middlewares\AdminAccessMiddleware;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;
use SmartLicenseServer\Routing\Router;
use SmartLicenseServer\Security\Context\Guard;

/**
 * Adds a rotating quote to the admin and client dashboard top menus.
 */
final class HelloDollyExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {

		if ( is_cli() ) return;
		
		$guard = $container->get( Guard::class );
		$urls  = $container->get( URLManager::class );
		$request = $container->get( Request::class );
		$quotes = json_encode( HelloDolly::quotes(), JSON_THROW_ON_ERROR );

		$admin_menu = [
			'title'      => static fn() : string => HelloDolly::quote(),
			'type'       => 'button',
			'icon'       => 'ti ti-message-quote',
			'visibility' => static fn () : bool => null !== $guard->get_principal(),
			'attributes' => [
				'class' => 'smliser-top-menu-link hello-dolly-quote',
				'data-hello-dolly-endpoint' => $urls->admin_url( 'admin/json/hello-dolly-quotes' )->url(),
			],
		];

		$container->get( AdminDashboardRegistry::class )->add_top_menu( 'hello_dolly', $admin_menu, 1 );
		$container->get( ClientDashboardRegistry::class )->add_top_menu( 'hello_dolly', [
			'title'      => static fn() : string => HelloDolly::quote(),
			'type'       => 'button',
			'icon'       => 'ti ti-message-quote',
			'visibility' => static fn () : bool => null !== $guard->get_principal(),
			'attributes' => [
				'class' => 'smliser-top-menu-link hello-dolly-quote',
				'data-hello-dolly-quotes' => $quotes,
			],
		], 1 );

		$assets = $container->get( AssetsManager::class );
		$assets->register_script(
			'hello-dolly-frontend',
			$urls->extensions_url( 'hello-dolly/hello-dolly.js', [ 'version' => '1.2.0' ] ),
			[],
			'1.2.0'
		);
		$assets->register_script(
			'hello-dolly-admin',
			$urls->extensions_url( 'hello-dolly/hello-dolly.js', [ 'version' => '1.2.0' ] ),
			[],
			'1.2.0',
			true,
			AssetsManager::CATEGORY_ADMIN_DASHBOARD
		);
		$assets->register_style(
			'hello-dolly-frontend',
			$urls->extensions_url( 'hello-dolly/hello-dolly.css', [ 'version' => '1.2.0' ] ),
			[],
			'1.2.0'
		);
		$assets->register_style(
			'hello-dolly-admin',
			$urls->extensions_url( 'hello-dolly/hello-dolly.css', [ 'version' => '1.2.0' ] ),
			[],
			'1.2.0',
			'all',
			AssetsManager::CATEGORY_ADMIN_DASHBOARD
		);
		$is_admin = str_starts_with(
			trim( $request->path(), '/' ),
			trim( $urls->admin_url_prefix(), '/' )
		);

		if ( $is_admin ) {
			$assets->enqueue_script( 'hello-dolly-admin' );
			$assets->enqueue_style( 'hello-dolly-admin' );
		} else {
			$assets->enqueue_script( 'hello-dolly-frontend' );
			$assets->enqueue_style( 'hello-dolly-frontend' );
		}

		$container->get( Router::class )->group(
			$urls->admin_url_prefix(),
			static function ( Router $router ) : void {
				$router->get(
					'admin/json/hello-dolly-quotes',
					static fn() : Response => Response::json( [
						'success' => true,
						'data'    => [
							'quotes' => HelloDolly::quotes(),
						],
					] )
				);
			},
			[ AdminAccessMiddleware::class, CSRFMiddleware::class ]
		);
	}
}
