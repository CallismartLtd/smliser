<?php
/**
 * The checkout page template: the tier's checkout and a purchase's page.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\ActionHandlers\CheckoutActions;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;
use SmartLicenseServer\Monetization\Sales\SalesService;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

final class CheckoutActionsTest extends TestCase {

	public static function setUpBeforeClass() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
	}

	protected function setUp() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/url-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';

		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		Settings::instance( $storage );
	}

	/**
	 * The data every view shares.
	 *
	 * @return array<string, mixed>
	 */
	private function base() : array {
		return [
			'app_name' => 'Premium App',
			'tier'     => [
				'id'        => 7,
				'name'      => 'Annual',
				'term'      => '1 year',
				'max_sites' => 2,
				'features'  => [ 'Updates' ],
				'prices'    => [ [ 'currency' => 'USD', 'formatted' => '$49.00' ], [ 'currency' => 'NGN', 'formatted' => '₦25,000.00' ] ],
				'recurring' => false,
				'starts_at' => null,
			],
		];
	}

	/**
	 * The checkout view's data.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function checkout( array $extra = [] ) : array {
		return array_replace(
			$this->base(),
			[
				'view'           => 'checkout',
				'free'           => false,
				'onsite'         => [
					[ 'provider_id' => 'local', 'name' => 'Manual payment', 'description' => 'Bank transfer', 'icon' => 'https://example.test/assets/bank.svg', 'currencies' => [ 'USD', 'NGN' ], 'recurring' => false ],
					[ 'provider_id' => 'acme', 'name' => 'Acme "Pay"', 'description' => 'Cards <b>& wallets</b>', 'icon' => 'javascript:alert(1)', 'currencies' => [ 'USD' ], 'recurring' => false ],
				],
				'remote'         => [],
				'signed_in'      => false,
				'email_verified' => false,
				'buyer_name'     => '',
				'buyer_email'    => '',
				'renew'          => null,
				'start_url'      => 'https://example.test/checkout/7/start',
				'claim_url'      => 'https://example.test/checkout/7/claim',
				'login_url'      => 'https://example.test/login',
				'signup_url'     => 'https://example.test/signup',
			],
			$extra
		);
	}

	/**
	 * The purchase view's data.
	 *
	 * @param array<string, mixed> $purchase
	 * @return array<string, mixed>
	 */
	private function purchase( array $purchase ) : array {
		return array_replace(
			$this->base(),
			[
				'view'         => 'purchase',
				'signed_in'    => false,
				'purchase'     => array_replace(
					[
						'status'        => 'started',
						'status_label'  => 'Started',
						'price'         => '$49.00',
						'provider_name' => 'Acme Pay',
						'manual'        => false,
						'checkable'     => true,
						'cancellable'   => true,
						'awaits_review' => false,
						'renewal'       => false,
						'review_note'   => '',
					],
					$purchase
				),
				'urls'         => [
					'pay'      => 'https://example.test/checkout/purchase/abc/pay',
					'verify'   => 'https://example.test/checkout/purchase/abc/verify',
					'receipt'  => 'https://example.test/checkout/purchase/abc/receipt',
					'cancel'   => 'https://example.test/checkout/purchase/abc/cancel',
					'checkout' => 'https://example.test/checkout/7',
					'licenses' => 'https://example.test/client-dashboard/licenses',
				],
				'instructions' => "Pay to <bank>\nAccount 123",
				'accept'       => '.pdf,.png',
				'max_bytes'    => 1024,
				'delivery'     => null,
				'license_end'  => null,
			]
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function render( array $data ) : string {
		$theme = new class {
			/** @param array<string, mixed> $context */
			public function slot( string $name, array $context = [] ) : void {}

			public function view() : object {
				return new class {
					/** @return array<string, mixed> */
					public function get_data() : array {
						return [];
					}
				};
			}
		};

		return ( function () use ( $data ) : string {
			extract( $data, EXTR_SKIP );
			ob_start();
			require dirname( __DIR__, 2 ) . '/themes/default/templates/pages/checkout.php';

			return (string) ob_get_clean();
		} )->call( $theme );
	}

	public function test_guest_checkout_lists_every_onsite_provider_and_currency() : void {
		$html = $this->render( $this->checkout() );

		$this->assertStringContainsString( 'action="https://example.test/checkout/7/start" data-smliser-checkout-start', $html );
		$this->assertStringContainsString( 'name="buyer_name"', $html );
		$this->assertStringContainsString( 'name="buyer_email"', $html );
		$this->assertStringContainsString( '<option value="NGN">', $html );
		$this->assertStringContainsString( 'value="local" checked', $html );
		$this->assertStringContainsString( 'value="acme"', $html );
		$this->assertStringContainsString( 'data-currencies="USD"', $html );
		$this->assertStringContainsString( 'Acme &quot;Pay&quot;', $html );
		$this->assertStringNotContainsString( 'Get it free', $html );
	}

	public function test_each_way_to_pay_shows_its_icon_and_escaped_description() : void {
		$html = $this->render( $this->checkout() );

		$this->assertStringContainsString( '<img class="choice-icon" src="https://example.test/assets/bank.svg" alt=""', $html );
		$this->assertStringContainsString( 'Bank transfer', $html );
		$this->assertStringContainsString( 'Cards &lt;b&gt;&amp; wallets&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( 'javascript:', $html, 'an icon URL is escaped like any URL' );
	}

	public function test_signed_in_buyer_is_not_asked_for_details_and_renewal_is_carried() : void {
		$html = $this->render( $this->checkout( [
			'signed_in'   => true,
			'buyer_name'  => 'Ada',
			'buyer_email' => 'ada@example.test',
			'renew'       => [ 'id' => 55, 'end_date' => new DateTimeImmutable( '2027-01-31' ) ],
		] ) );

		$this->assertStringNotContainsString( 'name="buyer_email"', $html );
		$this->assertStringContainsString( 'ada@example.test', $html );
		$this->assertStringContainsString( 'name="renew" value="55"', $html );
		$this->assertStringContainsString( '2027-01-31', $html );
	}

	public function test_single_currency_is_sent_without_a_choice() : void {
		$data                     = $this->checkout();
		$data['tier']['prices']   = [ [ 'currency' => 'USD', 'formatted' => '$49.00' ] ];

		$html = $this->render( $data );

		$this->assertStringContainsString( 'type="hidden" name="currency" value="USD"', $html );
		$this->assertStringNotContainsString( '<select name="currency"', $html );
	}

	public function test_remote_only_tier_links_to_the_stores() : void {
		$html = $this->render( $this->checkout( [
			'onsite' => [],
			'remote' => [ [ 'provider_id' => 'remote:shop', 'name' => 'Shop', 'price' => '$59', 'url' => 'https://shop.example.test/p/1' ] ],
		] ) );

		$this->assertStringNotContainsString( 'data-smliser-checkout-start', $html );
		$this->assertStringContainsString( 'href="https://shop.example.test/p/1"', $html );
		$this->assertStringContainsString( 'Shop: $59', $html );
		$this->assertStringContainsString( 'Buy from a store', $html );
	}

	public function test_free_tier_asks_guests_to_sign_in_and_verified_users_to_claim() : void {
		$guest = $this->render( $this->checkout( [ 'free' => true, 'onsite' => [] ] ) );
		$this->assertStringContainsString( 'href="https://example.test/login"', $guest );
		$this->assertStringNotContainsString( 'claim', $guest );

		$unverified = $this->render( $this->checkout( [ 'free' => true, 'onsite' => [], 'signed_in' => true ] ) );
		$this->assertStringContainsString( 'Verify your email address', $unverified );
		$this->assertStringNotContainsString( 'claim', $unverified );

		$verified = $this->render( $this->checkout( [ 'free' => true, 'onsite' => [], 'signed_in' => true, 'email_verified' => true ] ) );
		$this->assertStringContainsString( 'action="https://example.test/checkout/7/claim" data-smliser-form', $verified );
		$this->assertStringContainsString( 'Free', $verified );
	}

	public function test_future_start_date_is_shown() : void {
		$data                       = $this->checkout();
		$data['tier']['starts_at']  = new DateTimeImmutable( '+10 days' );

		$this->assertStringContainsString( 'License starts', $this->render( $data ) );
	}

	public function test_started_provider_purchase_offers_pay_check_and_cancel() : void {
		$html = $this->render( $this->purchase( [] ) );

		$this->assertStringContainsString( 'data-smliser-checkout-pay data-url="https://example.test/checkout/purchase/abc/pay"', $html );
		$this->assertStringContainsString( 'data-smliser-checkout-verify data-url="https://example.test/checkout/purchase/abc/verify" data-auto="1"', $html );
		$this->assertStringContainsString( 'action="https://example.test/checkout/purchase/abc/cancel"', $html );
		$this->assertStringNotContainsString( 'name="receipt"', $html );
	}

	public function test_started_manual_purchase_shows_escaped_instructions_and_receipt_form() : void {
		$html = $this->render( $this->purchase( [ 'manual' => true, 'checkable' => false ] ) );

		$this->assertStringContainsString( 'Pay to &lt;bank&gt;<br />', $html );
		$this->assertStringContainsString( 'action="https://example.test/checkout/purchase/abc/receipt" enctype="multipart/form-data"', $html );
		$this->assertStringContainsString( 'accept=".pdf,.png"', $html );
		$this->assertStringNotContainsString( 'data-smliser-checkout-pay', $html );
		$this->assertStringNotContainsString( 'data-smliser-checkout-verify', $html );
	}

	public function test_completed_purchase_shows_delivery_links_not_credentials() : void {
		$data             = $this->purchase( [ 'status' => 'completed', 'status_label' => 'Completed', 'checkable' => false, 'cancellable' => false ] );
		$data['delivery'] = [
			'license_document_url' => 'https://example.test/license.txt',
			'app_download_url'     => 'https://example.test/app.zip',
			'account_signup_url'   => '',
			'expires_at'           => '2026-12-19 10:00',
		];

		$html = $this->render( $data );

		$this->assertStringContainsString( 'href="https://example.test/license.txt"', $html );
		$this->assertStringContainsString( 'href="https://example.test/app.zip"', $html );
		$this->assertStringNotContainsString( 'data-smliser-checkout-pay', $html );
		$this->assertStringNotContainsString( 'Cancel purchase', $html );
	}

	public function test_rejected_purchase_shows_the_note_and_a_new_start() : void {
		$html = $this->render( $this->purchase( [ 'status' => 'rejected', 'review_note' => 'Wrong <amount>', 'checkable' => false, 'cancellable' => false ] ) );

		$this->assertStringContainsString( 'Wrong &lt;amount&gt;', $html );
		$this->assertStringContainsString( 'href="https://example.test/checkout/7"', $html );
	}

	public function test_each_way_to_pay_says_whether_it_renews_automatically() : void {
		$data              = $this->checkout();
		$data['tier']['recurring'] = true;
		$data['onsite'][1]['recurring'] = true;
		$html = $this->render( $data );

		$this->assertMatchesRegularExpression( '/value="local".*?data-smliser-renewal="manual">\s*Pay one term at a time; renew from My licenses/s', $html );
		$this->assertMatchesRegularExpression( '/value="acme".*?data-smliser-renewal="automatic">\s*Renews automatically/s', $html );
		$this->assertStringNotContainsString( '(renews automatically)', $html, 'not every way to pay renews' );
	}

	public function test_the_term_renews_automatically_when_every_way_to_pay_does() : void {
		$data              = $this->checkout();
		$data['tier']['recurring'] = true;
		$data['onsite'][0]['recurring'] = true;
		$data['onsite'][1]['recurring'] = true;

		$this->assertStringContainsString( '(renews automatically)', $this->render( $data ) );
	}

	public function test_a_tier_without_renewal_shows_no_renewal_notes() : void {
		$html = $this->render( $this->checkout() );

		$this->assertStringNotContainsString( 'data-smliser-renewal', $html );
		$this->assertStringNotContainsString( '(renews automatically)', $html );
	}

	public function test_a_purchase_shows_renewal_from_what_was_bought() : void {
		$data              = $this->purchase( [] );
		$data['tier']['recurring'] = true;

		$this->assertStringContainsString( '(renews automatically)', $this->render( $data ) );
	}

	/**
	 * A bare asset manager with the checkout's scripts registered, bound to View.
	 */
	private function bind_assets() : AssetsManager {
		$assets = ( new ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();

		foreach ( [ 'checkout', View::FORMS_SCRIPT, View::UPLOADER_ASSET ] as $handle ) {
			$assets->register_script( $handle, new URL( 'https://example.test/' . $handle . '.js' ) );
		}

		View::use_assets( static fn () : AssetsManager => $assets );

		return $assets;
	}

	#[RunInSeparateProcess]
	public function test_checkout_pages_load_the_script_that_sends_the_csrf_token() : void {
		$assets  = $this->bind_assets();
		$actions = ( new ReflectionClass( CheckoutActions::class ) )->newInstanceWithoutConstructor();
		$view    = $actions->page( [ 'view' => 'purchase' ] );

		// Without page-forms.js the claim, receipt and cancel forms post without the token and are refused.
		$this->assertSame( [ 'checkout', View::FORMS_SCRIPT ], $assets->get_enqueued_scripts() );
		$this->assertSame( 'no-store', $view->get_headers()['Cache-Control'] ?? null );
	}

	#[RunInSeparateProcess]
	public function test_a_free_tier_page_loads_the_script_its_claim_form_needs() : void {
		$assets = $this->bind_assets();

		$tier = new PricingTier();
		$tier->set_id( 9 )->set_name( 'Trial' )->set_term( 'month', 1 )->set_pricing( PricingTier::PRICING_FREE, [] );
		$app  = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_name' )->willReturn( 'Premium App' );

		$sales = $this->createStub( SalesService::class );
		$sales->method( 'get_sellable_tier' )->willReturn( [ 'tier' => $tier, 'app' => $app ] );
		$sales->method( 'get_payment_options' )->willReturn( [ 'onsite' => [], 'remote' => [] ] );

		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'url' )->willReturn( new URL( 'https://example.test/' ) );
		$adapter->method( 'login_url' )->willReturn( new URL( 'https://example.test/login' ) );
		$urls     = new URLManager( $adapter );
		$sessions = new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false );
		$bare     = static fn ( string $class ) : object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();

		$actions = new CheckoutActions(
			$sales,
			new SalesUrls( $urls ),
			$bare( MonetizationRegistry::class ),
			$bare( LicenseDelivery::class ),
			$urls,
			$bare( Guard::class ),
			new CSRF( 'test-secret', 'test-salt', $sessions, false, 'test-csrf' ),
			Settings::instance( $this->createStub( SettingsStorageInterface::class ) )
		);

		$view = $actions->checkout_page( new Request( [], [], 'GET', '/checkout/9' ) );

		$this->assertSame( 'checkout', $view->get( 'view' ) );
		$this->assertTrue( $view->get( 'free' ) );
		$this->assertContains( View::FORMS_SCRIPT, $assets->get_enqueued_scripts() );
	}

	#[RunInSeparateProcess]
	public function test_guest_browser_binding_is_separate_from_csrf_and_other_browsers() : void {
		$_COOKIE       = [];
		$sessions      = new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false );
		$csrf          = new CSRF( 'test-secret', 'test-salt', $sessions, false, 'test-csrf' );
		$browser_token = $csrf->token( 'checkout-browser' );
		$form_token    = $csrf->token();

		$this->assertNotSame( $form_token, $browser_token );
		$this->assertSame( $browser_token, $csrf->token( 'checkout-browser' ) );
		$this->assertTrue( $csrf->verify( $form_token ) );
		$_COOKIE['test-csrf'] = str_repeat( 'a', 64 );
		$this->assertNotSame( $browser_token, $csrf->token( 'checkout-browser' ) );
		$this->assertFalse( $csrf->verify( $form_token ) );
	}
}
