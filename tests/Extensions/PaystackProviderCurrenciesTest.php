<?php
/**
 * The Paystack extension's selectable currencies setting.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Extensions;

use Callismart\Cache\Cache;
use Callismart\Http\HttpClient;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmliserPaystack\PaystackProvider;

require_once __DIR__ . '/../../official-extensions/paystack/src/MonetizationSupport.php';
require_once __DIR__ . '/../../official-extensions/paystack/src/PaystackProvider.php';

#[RunTestsInSeparateProcesses]
final class PaystackProviderCurrenciesTest extends TestCase {

	private function provider() : PaystackProvider {
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$urlmanager = new URLManager( $urls );
		$cache      = ( new \ReflectionClass( Cache::class ) )->newInstanceWithoutConstructor();

		return new PaystackProvider(
			$this->createStub( HttpClient::class ),
			$cache,
			$urlmanager,
			new SalesUrls( $urlmanager )
		);
	}

	public function test_the_currencies_setting_limits_the_currencies_it_offers() : void {
		$provider = $this->provider();
		$schema   = $provider->get_settings_schema();

		$this->assertSame( 'select', $schema['currencies']['type'] );
		$this->assertTrue( $schema['currencies']['attr']['multiple'] ?? false );
		$this->assertArrayHasKey( 'NGN', $schema['currencies']['options'] );
		$this->assertArrayHasKey( 'XOF', $schema['currencies']['options'] );
		$this->assertArrayNotHasKey( 'EUR', $schema['currencies']['options'] );

		$default = $provider->get_currencies();
		$this->assertSame( [ 'NGN', 'USD', 'GHS', 'ZAR', 'KES', 'XOF' ], $default );

		$provider->set_settings( [ 'currencies' => [ 'usd', 'NGN', 'JPY' ] ] );
		$this->assertSame( [ 'NGN', 'USD' ], $provider->get_currencies() );

		$provider->set_settings( [ 'currencies' => [] ] );
		$this->assertSame( $default, $provider->get_currencies() );
	}
}
