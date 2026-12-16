<?php

declare( strict_types = 1 );

namespace SmliserPayPal;

use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Monetization\MonetizationRegistry;

final class Extension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		$container->get( MonetizationRegistry::class )->add( PayPalProvider::class );
	}
}
