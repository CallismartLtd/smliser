<?php
/**
 * Example Greeter entry class file.
 *
 * @package Callismart\ExampleGreeter
 */

declare( strict_types = 1 );

namespace Callismart\ExampleGreeter;

use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Routing\Router;

/**
 * Adds a public page, to try installing, enabling and disabling an extension.
 *
 * register() runs first for every enabled extension: bind services there.
 * boot() runs once all of them are registered: use services there, such as
 * the router. On the console a route added here is simply never served.
 */
final class GreeterExtension implements ExtensionInterface {

	public function register( Container $container ) : void {}

	public function boot( Container $container ) : void {
		$container->get( Router::class )->get(
			'/example-greeter/hello',
			static fn( Request $request ) : Response => new Response(
				200,
				[ 'Content-Type' => 'text/plain; charset=utf-8' ],
				Greeter::greeting()
			)
		);
	}
}
