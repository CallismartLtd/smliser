<?php
/**
 * Every currency an on-site provider offers must be one this server knows
 * about (Currencies::CODES), so the checkout can filter and quote it.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Extensions;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Monetization\Currencies;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;

require_once __DIR__ . '/../../official-extensions/stripe/src/StripeProvider.php';
require_once __DIR__ . '/../../official-extensions/paypal/src/PayPalProvider.php';
require_once __DIR__ . '/../../official-extensions/paystack/src/MonetizationSupport.php';
require_once __DIR__ . '/../../official-extensions/paystack/src/PaystackProvider.php';

#[RunTestsInSeparateProcesses]
final class ProviderCurrenciesTest extends TestCase {

	/**
	 * @return list<class-string<OnsiteProviderInterface>>
	 */
	private function providers() : array {
		return [
			\SmliserStripe\StripeProvider::class,
			\SmliserPayPal\PayPalProvider::class,
			\SmliserPaystack\PaystackProvider::class,
		];
	}

	public function test_every_provider_only_offers_known_currencies() : void {
		foreach ( $this->providers() as $class ) {
			/** @var OnsiteProviderInterface $provider */
			$provider = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
			$currencies = $provider->get_currencies();

			$this->assertNotSame( [], $currencies, $class . ' should offer at least one currency.' );

			foreach ( $currencies as $code ) {
				$this->assertContains( $code, Currencies::CODES, sprintf( '%s offers "%s", which is not in Currencies::CODES.', $class, $code ) );
			}
		}
	}

	public function test_the_listed_currencies_are_uppercase_and_unique() : void {
		foreach ( $this->providers() as $class ) {
			/** @var OnsiteProviderInterface $provider */
			$provider = ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
			$currencies = $provider->get_currencies();

			$this->assertSame( array_unique( $currencies ), array_values( $currencies ), $class . ' lists a currency twice.' );

			foreach ( $currencies as $code ) {
				$this->assertSame( strtoupper( $code ), $code, $class . ' offers a non-uppercase code.' );
			}
		}
	}
}
