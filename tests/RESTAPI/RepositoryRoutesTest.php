<?php
/**
 * The repository routes a publishing pipeline uses.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\RESTAPI;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\RESTAPI\Handlers\HostedApps;
use SmartLicenseServer\RESTAPI\Versions\V1;
use SmartLicenseServer\Routing\DispatchStatus;
use SmartLicenseServer\Routing\Router;

final class RepositoryRoutesTest extends TestCase {

	private Router $router;

	protected function setUp() : void {
		$this->router = new Router();

		foreach ( V1::get_routes()['routes'] as $route ) {
			$this->router->add( $route['route'], $route['methods'], $route['handler'] );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: array<string, string>}>
	 */
	public static function routes() : array {
		return [
			'create an app of a custom type' => [ 'POST', 'repository/smliser-extension', 'create_app', [ 'app_type' => 'smliser-extension' ] ],
			'create or update an app'        => [ 'PUT', 'repository/smliser-extension/dashboard-greeting', 'update_app', [ 'app_slug' => 'dashboard-greeting' ] ],
			'upload an artifact'             => [ 'POST', 'repository/software/acme/artifacts', 'upload_app_artifact', [ 'app_slug' => 'acme' ] ],
			'put a signature artifact'       => [ 'PUT', 'repository/software/acme/artifacts/acme-1.2.0.zip.sha256.sig', 'put_app_artifact', [ 'artifact_filename' => 'acme-1.2.0.zip.sha256.sig' ] ],
			'delete an artifact'             => [ 'DELETE', 'repository/software/acme/artifacts/acme-1.2.0.zip', 'delete_app_artifact', [ 'artifact_filename' => 'acme-1.2.0.zip' ] ],
		];
	}

	/**
	 * @param array<string, string> $params
	 */
	#[DataProvider( 'routes' )]
	public function test_route_resolves( string $method, string $path, string $handler, array $params ) : void {
		$result = $this->router->dispatch( $method, $path );

		$this->assertSame( DispatchStatus::Found, $result->status, "{$method} {$path}" );
		$this->assertSame( [ HostedApps::class, $handler ], $result->handler );

		foreach ( $params as $name => $value ) {
			$this->assertSame( $value, $result->params[ $name ] ?? null, $name );
		}
	}

	public function test_artifact_names_cannot_leave_the_app() : void {
		foreach ( [ '../evil.zip', '.hidden', 'a/b.zip' ] as $name ) {
			$this->assertNotSame(
				[ HostedApps::class, 'put_app_artifact' ],
				$this->router->dispatch( 'PUT', 'repository/software/acme/artifacts/' . $name )->handler,
				$name
			);
		}
	}
}
