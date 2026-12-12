<?php
/**
 * Tests for the pricing tier form (TierEditor).
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Tests\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\RemoteProvider;
use SmartLicenseServer\Monetization\TierEditor;
use SmartLicenseServer\Monetization\Providers\ManualPaymentProvider;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * The form is applied to a tier in memory. The remote provider has no
 * stores and no offers are submitted, so a tier has no offers.
 */
#[RunTestsInSeparateProcesses]
class TierEditorTest extends TestCase {

	private TierEditor $editor;

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		$remote = $this->createStub( RemoteProvider::class );
		$remote->method( 'get_channels' )->willReturn( [] );

		$container = new Container();
		$container->set( Settings::class, Settings::instance( $storage ) );
		$container->set( RemoteProvider::class, $remote );
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'assets_url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/assets/' . ltrim( $path, '/' ) ) );
		$urlmanager = new URLManager( $urls );
		$container->set( URLManager::class, $urlmanager );

		$this->editor = new TierEditor( MonetizationRegistry::instance( $container ), new SalesUrls( $urlmanager ) );
	}

	/**
	 * Apply a form to a new tier.
	 *
	 * @param array<string, mixed> $params
	 */
	private function apply( array $params ) : PricingTier|Exception {
		$params += [
			'tier_name'   => 'Pro',
			'term_unit'   => 'year',
			'term_length' => '1',
		];

		return $this->editor->apply( new PricingTier(), new Request( $params, [], 'POST' ), $this->createStub( AbstractHostedApp::class ) );
	}

	public function test_on_site_choices_carry_the_providers_icon_and_description() : void {
		$choices = array_column( $this->editor->offer_choices( $this->createStub( AbstractHostedApp::class ) ), null, 'provider_id' );
		$manual  = $choices[ ManualPaymentProvider::get_id() ] ?? null;

		$this->assertNotNull( $manual );
		$this->assertSame( 'https://example.test/assets/images/payment-providers/manual-payment.svg', $manual['icon'] );
		$this->assertNotSame( '', $manual['description'] );
	}

	public function test_features_are_split_on_lines_and_commas() : void {
		$tier = $this->apply( [
			'features' => "Updates\r\nSupport, Docs\nUpdates",
			'prices'   => [ [ 'currency' => 'usd', 'amount' => '49' ] ],
		] );

		$this->assertInstanceOf( PricingTier::class, $tier );
		$this->assertSame( [ 'Updates', 'Support', 'Docs' ], $tier->get_features() );
	}

	public function test_a_paid_tier_needs_a_price() : void {
		$refused = $this->apply( [ 'pricing' => 'paid' ] );

		$this->assertInstanceOf( Exception::class, $refused );
		$this->assertSame( 'prices', $refused->get_error_data()['field_id'] ?? null );
	}

	public function test_a_free_tier_is_for_sale_without_offers_and_never_recurring() : void {
		$tier = $this->apply( [
			'pricing'   => 'free',
			'recurring' => '1',
			'starts_at' => '2027-01-15',
			'prices'    => [ [ 'currency' => 'USD', 'amount' => '49' ] ],
		] );

		$this->assertInstanceOf( PricingTier::class, $tier );
		$this->assertTrue( $tier->is_free() );
		$this->assertSame( [], $tier->get_prices() );
		$this->assertFalse( $tier->is_recurring() );
		$this->assertSame( '2027-01-15', $tier->get_starts_at()?->format( 'Y-m-d' ) );

		$summary = $this->editor->tier_summary( $tier, [], '/checkout/1' );

		$this->assertTrue( $summary['for_sale'] );
		$this->assertSame( [ 'Free for signed-in buyers' ], $summary['offered_by'] );
	}

	public function test_a_paid_tier_without_offers_is_not_for_sale() : void {
		$tier = $this->apply( [ 'prices' => [ [ 'currency' => 'USD', 'amount' => '49' ] ] ] );

		$this->assertInstanceOf( PricingTier::class, $tier );
		$this->assertTrue( $tier->is_for_sale() );

		$summary = $this->editor->tier_summary( $tier, [], '/checkout/1' );

		$this->assertFalse( $summary['for_sale'] );
		$this->assertSame( [], $summary['offered_by'] );
	}
}
