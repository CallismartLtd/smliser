<?php
/**
 * Tests for the provider icon URL (SalesUrls::provider_icon_url()).
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

final class SalesUrlsTest extends TestCase {

	private function urls() : SalesUrls {
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'assets_url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/assets/' . ltrim( $path, '/' ) ) );

		return new SalesUrls( new URLManager( $adapter ) );
	}

	public function test_a_provider_shows_its_own_icon() : void {
		$provider = $this->createStub( OnsiteProviderInterface::class );
		$provider->method( 'get_icon' )->willReturn( new URL( 'https://example.test/extensions/acme/icon.svg' ) );

		$this->assertSame( 'https://example.test/extensions/acme/icon.svg', $this->urls()->provider_icon_url( $provider ) );
	}

	public function test_a_provider_without_an_icon_shows_the_generic_one() : void {
		$provider = $this->createStub( OnsiteProviderInterface::class );
		$provider->method( 'get_icon' )->willReturn( null );

		$this->assertSame( 'https://example.test/assets/' . SalesUrls::GENERIC_ICON, $this->urls()->provider_icon_url( $provider ) );
		$this->assertFileExists( dirname( __DIR__, 2 ) . '/assets/' . SalesUrls::GENERIC_ICON );
	}
}
