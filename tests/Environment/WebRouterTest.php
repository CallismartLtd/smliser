<?php
/**
 * Extensions and the web dispatcher share one router.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Boot\WebBootstrapper;
use SmartLicenseServer\Environments\Application\Web\HttpDispatcher;
use SmartLicenseServer\Routing\DispatchStatus;
use SmartLicenseServer\Routing\Router;

final class WebRouterTest extends TestCase {

	public function test_a_route_added_by_an_extension_is_dispatched() : void {
		$container = new Container();
		( new WebBootstrapper() )->register( $container );

		// What an extension's boot() does.
		$container->get( Router::class )->get( '/example-greeter/hello', static fn() => 'hello' );

		$dispatcher = $container->get( HttpDispatcher::class );

		$this->assertSame( $container->get( Router::class ), $dispatcher->router() );
		$this->assertSame( DispatchStatus::Found, $dispatcher->router()->dispatch( 'GET', '/example-greeter/hello' )->status );
	}
}
