<?php
/**
 * The themed checkout route tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Monetization\ActionHandlers\CheckoutActions;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\CSRF\CSRF;

final class CheckoutActionsTest extends TestCase {

	public static function setUpBeforeClass() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
	}

	public function test_provider_failure_uses_the_themed_checkout_page_and_status() : void {
		$actions = ( new ReflectionClass( CheckoutActions::class ) )->newInstanceWithoutConstructor();
		$request = new Request( [], [], 'GET', '/checkout/42' );
		$request->set(
			'_smliser_checkout_error',
			[
				'message' => 'The checkout could not be started. Please contact us for help.',
				'status'  => 503,
				'data'    => [
					'app_name'  => 'Premium App',
					'tier_name' => 'Annual',
				],
			]
		);

		$view = $actions->unavailable_page( $request );

		$this->assertInstanceOf( View::class, $view );
		$this->assertSame( 'checkout', $view->get_template() );
		$this->assertSame( 503, $view->get_status_code() );
		$this->assertSame( 'The checkout could not be started. Please contact us for help.', $view->get( 'unavailable' ) );
		$this->assertSame( 'Premium App', $view->get( 'app_name' ) );
		$this->assertSame( 'no-store', $view->get_headers()['Cache-Control'] ?? null );
	}

	public function test_inline_provider_fields_render_escaped_on_the_shared_page() : void {
		$data = [
			'unavailable'    => '',
			'app_name'       => 'Premium App',
			'tier_name'      => 'Annual',
			'term'           => 'One year',
			'max_sites'      => 1,
			'features'       => [],
			'price'          => '$49',
			'buyer_name'     => '',
			'buyer_email'    => '',
			'provider_name'  => 'Acme Pay',
			'provider_fields' => [
				[
					'id'       => 'tax_id',
					'type'     => 'text',
					'label'    => 'Tax ID',
					'value'    => '"<value>',
					'required' => true,
				],
			],
			'manual_payment' => false,
			'instructions'   => '',
			'action'         => '',
			'accept'         => '',
			'max_bytes'      => 0,
			'downloads_url'  => 'https://example.test/downloads/wpplugin/premium',
		];

		ob_start();
		( static function () use ( $data ) : void {
			extract( $data, EXTR_SKIP );
			require dirname( __DIR__, 2 ) . '/themes/default/templates/pages/checkout.php';
		} )();
		$html = ob_get_clean();

		$this->assertIsString( $html );
		$this->assertStringContainsString( 'name="provider_fields[tax_id]"', $html );
		$this->assertStringContainsString( 'value="&quot;&lt;value&gt;"', $html );
		$this->assertStringContainsString( 'required>', $html );
		$this->assertStringContainsString( 'data-downloads-url="https://example.test/downloads/wpplugin/premium"', $html );
		$this->assertStringNotContainsString( 'data-smliser-license-key', $html );
		$this->assertStringNotContainsString( 'data-smliser-license-service-id', $html );
	}

	public function test_provider_checkout_requires_csrf_protected_start() : void {
		$data = [
			'unavailable' => '',
			'app_name' => 'App',
			'tier_name' => 'Annual',
			'term' => 'Yearly',
			'max_sites' => 1,
			'features' => [],
			'price' => '$10',
			'provider_name' => 'Provider',
			'start_url' => 'https://example.test/checkout/1/start',
			'start_token' => 'token"><invalid',
			'collect_hosted_buyer' => true,
		];

		ob_start();
		( static function () use ( $data ) : void {
			extract( $data, EXTR_SKIP );
			require dirname( __DIR__, 2 ) . '/themes/default/templates/pages/checkout.php';
		} )();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'method="post" action="https://example.test/checkout/1/start"', $html );
		$this->assertStringContainsString( 'name="_token" value="token&quot;&gt;&lt;invalid"', $html );
		$this->assertStringContainsString( 'name="buyer_name"', $html );
		$this->assertStringContainsString( 'name="buyer_email"', $html );
		$this->assertStringNotContainsString( 'data-smliser-inline-checkout', $html );
	}

	public function test_blocked_checkout_offers_recovery_without_another_start() : void {
		$data = [
			'unavailable' => '',
			'app_name' => 'App',
			'tier_name' => 'Annual',
			'term' => 'Yearly',
			'max_sites' => 1,
			'features' => [],
			'price' => '$10',
			'provider_name' => 'Provider',
			'start_url' => 'https://example.test/checkout/1/start',
			'start_token' => 'token',
			'recovery_tier' => 1,
			'checkout_blocked' => true,
			'downloads_url' => 'https://example.test/downloads/app',
		];
		ob_start();
		( static function () use ( $data ) : void {
			extract( $data, EXTR_SKIP );
			require dirname( __DIR__, 2 ) . '/themes/default/templates/pages/checkout.php';
		} )();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'data-checkout-recovery-verify', $html );
		$this->assertStringNotContainsString( 'data-checkout-recovery-start', $html );
		$this->assertStringContainsString( 'An earlier purchase for this option is unresolved.', $html );
	}

	public function test_guest_manual_recovery_shows_request_status_without_another_payment_form() : void {
		$data = [
			'unavailable' => '',
			'app_name' => 'App',
			'tier_name' => 'Annual',
			'term' => 'Yearly',
			'max_sites' => 1,
			'features' => [],
			'price' => '$10',
			'provider_name' => 'Manual',
			'manual_recovery' => [
				'id' => 17,
				'status' => 'Awaiting review',
				'withdraw_url' => 'https://example.test/checkout/1/withdraw',
				'withdraw_token' => 'token"><invalid',
			],
			'manual_recovery_blocked' => true,
		];
		ob_start();
		( static function () use ( $data ) : void {
			extract( $data, EXTR_SKIP );
			require dirname( __DIR__, 2 ) . '/themes/default/templates/pages/checkout.php';
		} )();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'data-smliser-manual-recovery', $html );
		$this->assertStringContainsString( '#17', $html );
		$this->assertStringContainsString( 'Awaiting review', $html );
		$this->assertStringContainsString( 'This status describes the request, not the payment.', $html );
		$this->assertStringNotContainsString( 'data-smliser-manual-checkout', $html );
		$this->assertStringContainsString( 'action="https://example.test/checkout/1/withdraw"', $html );
		$this->assertStringContainsString( 'name="_token" value="token&quot;&gt;&lt;invalid"', $html );
		$this->assertStringContainsString( 'name="purchase_id" value="17"', $html );
		$this->assertStringContainsString( 'This does not cancel or refund any payment.', $html );
	}

	#[RunInSeparateProcess]
	public function test_guest_browser_binding_is_separate_from_csrf_and_other_browsers() : void {
		$_COOKIE = [];
		$sessions = new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false );
		$csrf = new CSRF( 'test-secret', 'test-salt', $sessions, false, 'test-csrf' );
		$browser_token = $csrf->token( 'checkout-browser' );
		$form_token = $csrf->token();

		$this->assertNotSame( $form_token, $browser_token );
		$this->assertSame( $browser_token, $csrf->token( 'checkout-browser' ) );
		$this->assertTrue( $csrf->verify( $form_token ) );
		$_COOKIE['test-csrf'] = str_repeat( 'a', 64 );
		$this->assertNotSame( $browser_token, $csrf->token( 'checkout-browser' ) );
		$this->assertFalse( $csrf->verify( $form_token ) );
	}
}
