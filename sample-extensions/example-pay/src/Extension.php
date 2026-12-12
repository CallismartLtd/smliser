<?php
/**
 * Example Pay: the extension's entry class.
 */

declare( strict_types = 1 );

namespace ExamplePay;

use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Events\EventDispatcher;
use SmartLicenseServer\Events\Monetization\SaleProcessed;
use SmartLicenseServer\Monetization\MonetizationRegistry;

/**
 * Registers the provider, and listens to the sales it completes.
 */
final class Extension implements ExtensionInterface {

	public function register( Container $container ) : void {
		// Nothing to bind: the provider is built by the container when it is used.
	}

	public function boot( Container $container ) : void {
		// Tier owners can now list "Example Pay" among a tier's ways to pay.
		$container->get( MonetizationRegistry::class )->add( ExamplePayProvider::class );

		// Optional: react to the licenses the core issued, renewed or revoked for our sales.
		EventDispatcher::instance()->listen( SaleProcessed::class, static function ( SaleProcessed $event ) : void {
			if ( ExamplePayProvider::get_id() !== $event->provider_id ) {
				return;
			}

			\smliser_log_error( sprintf( 'Example Pay: license %d %s for checkout %s.', $event->license->get_id(), $event->outcome, $event->purchase?->get_checkout_id() ?? '' ), true );
		} );
	}
}
