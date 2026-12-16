<?php
/**
 * The extension entry class file.
 * 
 * @author Callistus Nwachukwu
 * @package SmliserPaystack
 */
declare( strict_types=1 );
namespace SmliserPaystack;

use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Monetization\MonetizationRegistry;

/**
 * The paystack extension entry class.
 */
class Extension implements ExtensionInterface {

    public function register( Container $container ) : void {}
    
    public function boot( Container $container ) : void {
        $container->get( MonetizationRegistry::class )->add( PaystackProvider::class );
    }
}