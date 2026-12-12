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
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Schema\SchemaInstaller;

/**
 * Registers the provider. Its checkout script and icon are in assets/, which
 * the server publishes to the public extensions folder.
 *
 * Version 1 kept a subscription lookup table; the server now stores each
 * purchase's subscription itself. The table is still dropped on uninstall.
 */
final class Extension implements ExtensionInterface, ExtensionActivationInterface, ExtensionUninstallInterface {

	public function register( Container $container ) : void {

	}

	public function boot( Container $container ) : void {
		$container->get( MonetizationRegistry::class )->add( FlutterwaveProvider::class );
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
