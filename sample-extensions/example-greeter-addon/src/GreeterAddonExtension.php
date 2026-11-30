<?php
/**
 * Example Greeter Add-on entry class file.
 *
 * @package Callismart\ExampleGreeterAddon
 */

declare( strict_types = 1 );

namespace Callismart\ExampleGreeterAddon;

use Callismart\ExampleGreeter\Greeter;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Routing\Router;

/**
 * Adds a page that uses a class of Example Greeter, which it declares in
 * "depends": the app loads Example Greeter first, and refuses to enable this
 * add-on without it or to disable Example Greeter while this is enabled.
 */
final class GreeterAddonExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		$container->get( Router::class )->get(
			'/example-greeter/addon',
			static fn( Request $request ) : Response => new Response(
				200,
				[ 'Content-Type' => 'text/plain; charset=utf-8' ],
				Greeter::greeting() . ' This page comes from the add-on, which depends on it.'
			)
		);
	}
}
