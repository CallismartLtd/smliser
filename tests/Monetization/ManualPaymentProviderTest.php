<?php
/**
 * Tests for manual payment instructions: per app, per tier, site-wide.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Tests\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\Providers\ManualPaymentProvider;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentStep;

class ManualPaymentProviderTest extends TestCase {

	private ManualPaymentProvider $provider;

	protected function setUp() : void {
		$this->provider = new ManualPaymentProvider( new URLManager( $this->createStub( URLManagerInterface::class ) ) );
		$this->provider->set_settings( [ 'instructions' => 'Site default' ] );
	}

	private function app() : AbstractHostedApp {
		return $this->createStub( AbstractHostedApp::class );
	}

	public function test_instructions_fall_back_from_tier_to_app_to_site() : void {
		$own = [ 'custom_instructions' => '1', 'payment_instructions' => 'Tier text' ];
		$app = [ 'instructions' => 'App text' ];

		$this->assertSame( 'Tier text', $this->provider->instructions( $own, $app ) );
		$this->assertSame( 'App text', $this->provider->instructions( [], $app ) );
		$this->assertSame( 'Site default', $this->provider->instructions( [], [ 'instructions' => '  ' ] ) );
	}

	public function test_an_unticked_tier_uses_the_apps_instructions() : void {
		$offer = [ 'custom_instructions' => '0', 'payment_instructions' => 'Old tier text' ];

		$this->assertSame( 'App text', $this->provider->instructions( $offer, [ 'instructions' => 'App text' ] ) );
		$this->assertSame( '0', ManualPaymentProvider::offer_form_values( $offer )['custom_instructions'] );
	}

	public function test_offers_saved_before_the_box_keep_their_instructions() : void {
		$legacy = [ 'payment_instructions' => 'Legacy text' ];

		$this->assertSame( 'Legacy text', $this->provider->instructions( $legacy, [ 'instructions' => 'App text' ] ) );
		$this->assertSame( '1', ManualPaymentProvider::offer_form_values( $legacy )['custom_instructions'] );
	}

	public function test_a_tier_with_its_own_box_ticked_needs_instructions() : void {
		$refused = $this->provider->prepare_offer_data( [ 'custom_instructions' => '1', 'payment_instructions' => ' ' ], $this->app() );

		$this->assertInstanceOf( Exception::class, $refused );
		$this->assertSame( 'payment_instructions', $refused->get_error_data()['field_id'] ?? null );
	}

	public function test_unticking_the_box_drops_the_tiers_instructions() : void {
		$data = $this->provider->prepare_offer_data( [ 'custom_instructions' => '0', 'payment_instructions' => 'Kept?' ], $this->app() );

		$this->assertSame( [ 'custom_instructions' => '0', 'payment_instructions' => '' ], $data );

		$data = $this->provider->prepare_offer_data( [ 'custom_instructions' => '1', 'payment_instructions' => '<b>Pay</b> here' ], $this->app() );

		$this->assertSame( [ 'custom_instructions' => '1', 'payment_instructions' => 'Pay here' ], $data );
	}

	public function test_app_settings_are_cleaned_and_limited() : void {
		$this->assertSame( [ 'instructions' => 'Bank' ], $this->provider->prepare_app_settings( [ 'instructions' => ' Bank<script></script> ' ], $this->app() ) );

		$refused = $this->provider->prepare_app_settings( [ 'instructions' => str_repeat( 'a', ManualPaymentProvider::MAX_LENGTH + 1 ) ], $this->app() );

		$this->assertInstanceOf( Exception::class, $refused );
		$this->assertSame( 'instructions', $refused->get_error_data()['field_id'] ?? null );
	}

	public function test_the_payment_step_shows_the_apps_instructions() : void {
		$request = new PaymentRequest(
			'chk_1', 4900, 'USD', false, 'year', 1, 4, 'Pro', 'Demo', 'ada@example.test', 'Ada',
			[], 'https://example.test/return', app_settings: [ 'instructions' => 'App text' ]
		);

		$step = $this->provider->start_payment( $request );

		$this->assertInstanceOf( PaymentStep::class, $step );
		$this->assertSame( PaymentStep::REVIEW, $step->type );
		$this->assertSame( 'App text', $step->instructions );
	}
}
