<?php
/**
 * Download token exchange tests.
 *
 * @package SmartLicenseServer\Tests
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Update;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Environments\Application\Update\ModuleLicense;
use SmartLicenseServer\Environments\Application\Update\UpdateServer;
use SmartLicenseServer\RESTAPI\Handlers\Licenses;
use SmartLicenseServer\RESTAPI\Versions\V1;
use SmartLicenseServer\Security\Licensing\LicenseMonitor;

final class DownloadTokenExchangeTest extends TestCase {

	public function test_module_license_needs_both_values() : void {
		$license = ModuleLicense::from( ' KEY-1 ', ' svc ' );

		$this->assertNotNull( $license );
		$this->assertSame( 'KEY-1', $license->license_key );
		$this->assertSame( 'svc', $license->service_id );
		$this->assertNull( ModuleLicense::from( 'KEY-1', '' ) );
		$this->assertNull( ModuleLicense::from( '', 'svc' ) );
		$this->assertNull( ModuleLicense::from( [ 'KEY' ], 'svc' ) );
	}

	public function test_signed_url_must_point_at_the_marketplace() : void {
		$host = rtrim( UpdateServer::HOST, '/' );

		$this->assertTrue( UpdateServer::is_marketplace_url( $host . '/downloads/smliser-theme/a.zip?download_token=x' ) );
		$this->assertFalse( UpdateServer::is_marketplace_url( 'https://evil.example/downloads/a.zip' ) );
		$this->assertFalse( UpdateServer::is_marketplace_url( str_replace( 'https://', 'http://', $host ) . '/a.zip' ) );
		$this->assertFalse( UpdateServer::is_marketplace_url( str_replace( 'https://', 'https://user:pass@', $host ) . '/a.zip' ) );
		$this->assertFalse( UpdateServer::is_marketplace_url( 'not a url' ) );
	}

	public function test_artifact_names_are_plain_file_names() : void {
		$this->assertTrue( Licenses::is_artifact_name( 'my-app-docs.zip' ) );
		$this->assertTrue( Licenses::is_artifact_name( 'v1.2.3_build.tar.gz' ) );
		$this->assertFalse( Licenses::is_artifact_name( '../secret.zip' ) );
		$this->assertFalse( Licenses::is_artifact_name( 'a/b.zip' ) );
		$this->assertFalse( Licenses::is_artifact_name( '.hidden' ) );
		$this->assertFalse( Licenses::is_artifact_name( '' ) );
	}

	public function test_exchange_token_lasts_ten_minutes() : void {
		$this->assertSame( 600, Licenses::EXCHANGE_TOKEN_LIFETIME );
	}

	public function test_exchanges_are_rate_limited_per_hour() : void {
		$this->assertSame( 3600, LicenseMonitor::window( LicenseMonitor::ACTION_DOWNLOAD ) );
	}

	public function test_exchange_route_is_registered() : void {
		$routes = array_values( array_filter(
			V1::get_routes()['routes'],
			static fn( array $route ) : bool => [ Licenses::class, 'download_token_exchange' ] === $route['handler']
		) );

		$this->assertCount( 1, $routes );
		$this->assertSame( [ 'POST' ], $routes[0]['methods'] );
		$this->assertStringStartsWith( 'download-token/', $routes[0]['route'] );
		$this->assertTrue( $routes[0]['args']['license_key']['required'] );
		$this->assertTrue( $routes[0]['args']['service_id']['required'] );
		$this->assertFalse( $routes[0]['args']['artifact']['required'] );
	}
}
