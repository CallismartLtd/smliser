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
use SmartLicenseServer\HostedApps\HostedAppsInterface;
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
use SmartLicenseServer\Security\Actors\ServiceAccount;

/**
 * The form is applied to a tier in memory. The remote provider has no
 * stores and no offers are submitted, so a tier has no offers.
 */
#[RunTestsInSeparateProcesses]
class TierEditorTest extends TestCase {

	private TierEditor $editor;

	private RemoteProvider $remote;

	/** The site's timezone setting. */
	private string $timezone = 'UTC';

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';

		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( fn ( string $key, mixed $default = null ) => Settings::TIMEZONE === $key ? $this->timezone : $default );

		// The remote store's service accounts, set by each test.
		$remote = $this->remote = new class() extends RemoteProvider {
			/** @var array<string, ServiceAccount> */
			public array $channels = [];

			public function get_channels( HostedAppsInterface $app ) : array {
				return $this->channels;
			}
		};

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

	public function test_the_remote_store_is_one_way_to_pay_that_needs_a_service_account() : void {
		$choices = array_column( $this->editor->offer_choices( $this->createStub( AbstractHostedApp::class ) ), null, 'provider_id' );
		$remote  = $choices[ RemoteProvider::get_id() ] ?? null;

		$this->assertNotNull( $remote );
		$this->assertSame( 'remote', $remote['kind'] );
		$this->assertFalse( $remote['ready'] );
		$this->assertNotSame( '', $remote['note'] );
		$this->assertSame( 1, count( array_filter( array_keys( $choices ), static fn ( string $id ) : bool => str_starts_with( $id, 'remote' ) ) ) );
	}

	public function test_a_remote_offer_is_saved_under_its_service_account() : void {
		$account = ( new ServiceAccount() )->set_identifier( 'sa_123' )->set_display_name( 'Shop' );
		$this->remote->channels = [ 'sa_123' => $account ];
		$choices = $this->editor->offer_choices( $this->createStub( AbstractHostedApp::class ) );
		$remote  = array_column( $choices, null, 'provider_id' )[ RemoteProvider::get_id() ];

		$this->assertTrue( $remote['ready'] );
		$this->assertSame( 'sa_123', $remote['schema']['service_account']['default'] );

		$tier = $this->apply( [
			'prices' => [ [ 'currency' => 'USD', 'amount' => '49' ] ],
			'offers' => [ 'remote' => [ 'enabled' => '1', 'service_account' => 'sa_123', 'price' => '$49', 'checkout_url' => '' ] ],
		] );

		$this->assertInstanceOf( PricingTier::class, $tier );
		$offer = $tier->get_offer( RemoteProvider::provider_id_for( 'sa_123' ) );
		$this->assertNotNull( $offer );
		$this->assertArrayNotHasKey( 'service_account', $offer->get_data() );

		$form = $this->editor->form_values( $tier );
		$this->assertSame( 'sa_123', $form['offers']['remote']['service_account'] );
		$this->assertSame( '$49', $form['offers']['remote']['price'] );

		$summary = $this->editor->tier_summary( $tier, $choices, '/checkout/1' );
		$this->assertSame( [ 'Remote store (Shop)' ], $summary['offered_by'] );
		$this->assertTrue( $summary['for_sale'] );
	}

	public function test_a_remote_offer_needs_one_of_the_apps_service_accounts() : void {
		$this->remote->channels = [ 'sa_123' => ( new ServiceAccount() )->set_identifier( 'sa_123' ) ];
		$refused = $this->apply( [
			'prices' => [ [ 'currency' => 'USD', 'amount' => '49' ] ],
			'offers' => [ 'remote' => [ 'enabled' => '1', 'service_account' => 'sa_other' ] ],
		] );

		$this->assertInstanceOf( Exception::class, $refused );
		$this->assertSame( 'offers_remote_service_account', $refused->get_error_data()['field_id'] ?? null );
	}

	public function test_a_manual_offer_keeps_the_tiers_own_instructions() : void {
		$tier = $this->apply( [
			'prices' => [ [ 'currency' => 'USD', 'amount' => '49' ] ],
			'offers' => [ 'local' => [ 'enabled' => '1', 'custom_instructions' => '1', 'payment_instructions' => 'Tier text' ] ],
		] );

		$this->assertInstanceOf( PricingTier::class, $tier );
		$form = $this->editor->form_values( $tier );
		$this->assertSame( [ 'custom_instructions' => '1', 'payment_instructions' => 'Tier text' ], $form['offers']['local'] );

		$plain = $this->apply( [
			'prices' => [ [ 'currency' => 'USD', 'amount' => '49' ] ],
			'offers' => [ 'local' => [ 'enabled' => '1', 'custom_instructions' => '0' ] ],
		] );

		$this->assertInstanceOf( PricingTier::class, $plain );
		$this->assertSame( '0', $this->editor->form_values( $plain )['offers']['local']['custom_instructions'] );
	}

	public function test_manual_payment_has_settings_given_once_per_app() : void {
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_meta' )->willReturn( [ 'local' => [ 'instructions' => 'Pay Acme' ] ] );

		$settings = array_column( $this->editor->app_settings_choices( $app ), null, 'provider_id' );

		$this->assertSame( [ ManualPaymentProvider::get_id() ], array_keys( $settings ) );
		$this->assertArrayHasKey( 'instructions', $settings['local']['schema'] );
		$this->assertSame( [ 'instructions' => 'Pay Acme' ], $settings['local']['values'] );
	}

	public function test_a_tier_starts_at_midnight_in_the_sites_timezone() : void {
		$this->timezone = 'Africa/Lagos';

		$tier = $this->apply( [
			'starts_at' => '2027-03-01',
			'prices'    => [ [ 'currency' => 'USD', 'amount' => '49' ] ],
		] );

		$this->assertInstanceOf( PricingTier::class, $tier );
		$this->assertSame( '2027-02-28 23:00:00', $tier->get_starts_at()?->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2027-03-01', $this->editor->form_values( $tier )['starts_at'] );
		$this->assertStringContainsString( '2027', $this->editor->tier_summary( $tier, [], '/checkout/1' )['starts_at'] );
	}
}
