<?php
/**
 * Tests for the published asset URLs of CoreURLManager.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\CoreURLManager;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

#[RunTestsInSeparateProcesses]
final class CoreURLManagerTest extends TestCase {

	private function manager( ?URL $extensions_url = null ) : CoreURLManager {
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );

		return new CoreURLManager(
			Settings::instance( $storage ),
			new URL( 'https://licenses.example.test/' ),
			new URL( 'https://licenses.example.test/' ),
			new URL( 'https://licenses.example.test/assets/' ),
			new URL( 'https://licenses.example.test/themes/' ),
			$extensions_url
		);
	}

	public function test_extension_assets_default_to_the_published_extensions_folder() : void {
		$this->assertSame(
			'https://licenses.example.test/extensions/flutterwave/checkout.js?version=2.1.0',
			$this->manager()->extensions_url( 'flutterwave/checkout.js', [ 'version' => '2.1.0' ] )->url()
		);
	}

	public function test_a_host_can_serve_extension_assets_elsewhere() : void {
		$this->assertSame(
			'https://cdn.example.test/ext/acme/logo.svg',
			$this->manager( new URL( 'https://cdn.example.test/ext/' ) )->extensions_url( 'acme/logo.svg' )->url()
		);
	}

	public function test_theme_and_extension_assets_are_separate() : void {
		$this->assertSame( 'https://licenses.example.test/themes/default/theme.css', $this->manager()->themes_url( 'default/theme.css' )->url() );
	}
}
