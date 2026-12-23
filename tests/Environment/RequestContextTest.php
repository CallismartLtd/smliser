<?php
/**
 * Request context detection tests.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\CoreURLManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Boot\RequestContext;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

#[RunTestsInSeparateProcesses]
final class RequestContextTest extends TestCase {

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		parent::setUp();
	}

	/**
	 * A URL manager rooted at the domain root (default prefixes).
	 *
	 * @return URLManager
	 */
	private function manager() : URLManager {
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );

		return new URLManager( new CoreURLManager(
			Settings::instance( $storage ),
			new URL( 'https://example.test/' ),
			new URL( 'https://example.test/' ),
			new URL( 'https://example.test/assets/' ),
			new URL( 'https://example.test/themes/' )
		) );
	}

	/**
	 * A URL manager rooted in a subdirectory.
	 *
	 * @return URLManager
	 */
	private function subdirectoryManager() : URLManager {
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );

		return new URLManager( new CoreURLManager(
			Settings::instance( $storage ),
			new URL( 'https://example.test/licensing/' ),
			new URL( 'https://example.test/licensing/' ),
			new URL( 'https://example.test/licensing/assets/' ),
			new URL( 'https://example.test/licensing/themes/' )
		) );
	}

	public function test_admin_path_is_detected_as_admin() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/smliser-admin/apps' );
		$context = new RequestContext( $request, $this->manager() );

		$this->assertSame( RequestContext::ADMIN, $context->context() );
		$this->assertTrue( $context->isAdmin() );
		$this->assertFalse( $context->isClientDashboard() );
		$this->assertFalse( $context->isFrontend() );
	}

	public function test_admin_prefix_path_is_detected_as_admin() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/smliser-admin/' );
		$context = new RequestContext( $request, $this->manager() );

		$this->assertTrue( $context->isAdmin() );
	}

	public function test_client_dashboard_path_is_detected_as_client_dashboard() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/client-dashboard/apps/12' );
		$context = new RequestContext( $request, $this->manager() );

		$this->assertSame( RequestContext::CLIENT_DASHBOARD, $context->context() );
		$this->assertFalse( $context->isAdmin() );
		$this->assertTrue( $context->isClientDashboard() );
		$this->assertFalse( $context->isFrontend() );
	}

	public function test_repository_path_is_detected_as_frontend() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/repository/plugin/acme' );
		$context = new RequestContext( $request, $this->manager() );

		$this->assertSame( RequestContext::FRONTEND, $context->context() );
		$this->assertFalse( $context->isAdmin() );
		$this->assertFalse( $context->isClientDashboard() );
		$this->assertTrue( $context->isFrontend() );
	}

	public function test_root_path_is_detected_as_frontend() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/' );
		$context = new RequestContext( $request, $this->manager() );

		$this->assertTrue( $context->isFrontend() );
	}

	public function test_admin_in_subdirectory_is_detected_as_admin() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/licensing/smliser-admin/apps' );
		$context = new RequestContext( $request, $this->subdirectoryManager() );

		$this->assertTrue( $context->isAdmin() );
	}

	public function test_frontend_in_subdirectory_is_detected_as_frontend() : void {
		$request = new Request( [], [], 'GET', 'https://example.test/licensing/repository/plugin/acme' );
		$context = new RequestContext( $request, $this->subdirectoryManager() );

		$this->assertTrue( $context->isFrontend() );
	}
}
