<?php
/**
 * Flutterwave extension entry point.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use Callismart\DBPrism\Database;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionActivationInterface;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionUninstallInterface;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Routing\Router;
use SmartLicenseServer\Schema\SchemaInstaller;
use SmartLicenseServer\Schema\SchemaRegistry;

/**
 * Registers the provider and owns its subscription lookup table.
 */
final class Extension implements ExtensionInterface, ExtensionActivationInterface, ExtensionUninstallInterface {

	public function register( Container $container ) : void {
		SchemaRegistry::instance()->add( SubscriptionsSchema::class );
	}

	public function boot( Container $container ) : void {
		MonetizationRegistry::instance()->add( FlutterwaveProvider::class );

		$router = $container->get( Router::class );

		$router->get( '/flutterwave/checkout.js', [ FlutterwaveCheckoutActions::class, 'script' ] );
		$router->post(
			'/flutterwave/checkout/complete',
			[ FlutterwaveCheckoutActions::class, 'complete' ],
			middleware: [ CSRFMiddleware::class ]
		);
	}

	public function before_activation( Container $container ) : void {
		if ( ! $container->get( Database::class )->is_connected() ) {
			throw new \RuntimeException( smliser__( 'Flutterwave requires a database connection.' ) );
		}
	}

	public function after_activation( Container $container ) : void {
		$container->get( SchemaInstaller::class )->create( SubscriptionsSchema::class );
	}

	public function uninstall( Container $container ) : void {
		$container->get( SchemaInstaller::class )->drop( SubscriptionsSchema::class );
	}
}
