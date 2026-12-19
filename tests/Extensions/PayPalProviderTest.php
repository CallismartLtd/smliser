<?php
/**
 * The PayPal extension against the on-site provider contract.
 *
 * PayPal's API is faked: each test lists the responses by path.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Extensions;

use Callismart\Http\HttpAdapterInterface;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpRequest;
use Callismart\Http\HttpResponse;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;
use SmliserPayPal\PayPalProvider;

require_once __DIR__ . '/../../official-extensions/paypal/src/PayPalProvider.php';

#[RunTestsInSeparateProcesses]
final class PayPalProviderTest extends TestCase {

	private const CHECKOUT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var array<string, array<string, mixed>|int|\Closure> path => response body, an error status, or a factory. */
	private array $api = [];

	/** @var list<HttpRequest> */
	private array $sent = [];

	/** @var array<string, mixed> */
	private array $stored = [];

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( fn ( string $key, mixed $default = null ) : mixed => $this->stored[ $key ] ?? $default );
		$storage->method( 'set' )->willReturnCallback( function ( string $key, mixed $value ) : bool {
			$this->stored[ $key ] = $value;
			return true;
		} );
		$container = new Container();
		$container->set( Settings::class, Settings::instance( $storage ) );
		MonetizationRegistry::instance( $container );

		// Webhook signatures verify by default; individual tests can override.
		$this->api['/v1/notifications/verify-webhook-signature'] = [ 'verification_status' => 'SUCCESS' ];
	}

	private function provider( string|bool|null $sandbox = false ) : PayPalProvider {
		$adapter = $this->createStub( HttpAdapterInterface::class );
		$adapter->method( 'send' )->willReturnCallback( function ( HttpRequest $request ) : HttpResponse {
			$this->sent[] = $request;
			$path         = (string) parse_url( $request->url, PHP_URL_PATH );

			if ( '/v1/oauth2/token' === $path ) {
				return new HttpResponse( 200, 'OK', body: json_encode( [ 'access_token' => 'tok', 'token_type' => 'Bearer' ] ) );
			}

			$body = $this->api[ $path ] ?? null;

			if ( $body instanceof \Closure ) {
				$body = $body();
			}

			if ( null === $body ) {
				return new HttpResponse( 404, 'Not Found', body: '{"message":"Not Found"}' );
			}

			if ( is_int( $body ) ) {
				return new HttpResponse( $body, 'Error', body: '{"message":"error","name":"RESOURCE_NOT_USED"}' );
			}

			return new HttpResponse( 200, 'OK', body: json_encode( $body, JSON_THROW_ON_ERROR ) );
		} );

		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$urls->method( 'extensions_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => ( new URL( 'https://example.test/extensions/' ) )->append_path( $path )->add_query_params( $query ) );
		$urlmanager = new URLManager( $urls );

		$provider = new PayPalProvider( new HttpClient( $adapter ), $urlmanager, new SalesUrls( $urlmanager ) );
		$provider->set_settings( [
			'client_id'     => 'client-id',
			'client_secret' => 'client-secret',
			'webhook_id'    => 'wh-id',
			'sandbox'       => $sandbox,
		] );

		return $provider;
	}

	private function request( string $reference = '', bool $recurring = false, string $unit = 'year', int $length = 1, string $currency = 'USD', int $amount = 4900 ) : PaymentRequest {
		return new PaymentRequest(
			checkout_id: self::CHECKOUT,
			amount_minor: $amount,
			currency: $currency,
			recurring: $recurring,
			term_unit: $unit,
			term_length: $length,
			tier_id: 4,
			tier_name: 'Annual',
			app_name: 'Premium App',
			buyer_email: 'ada@example.test',
			buyer_name: 'Ada',
			offer: [],
			return_url: 'https://example.test/checkout/purchase/' . self::CHECKOUT,
			payment_reference: $reference
		);
	}

	private function webhook( array $payload ) : Request {
		$request = new Request( [], [], 'POST', '/smliser/v1/monetization/webhooks/paypal' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $request, json_encode( $payload, JSON_THROW_ON_ERROR ) );

		return $request;
	}

	/**
	 * @return list<HttpRequest>
	 */
	private function matching( string $path, string $method ) : array {
		return array_values( array_filter( $this->sent, static fn ( HttpRequest $request ) : bool =>
			(string) parse_url( $request->url, PHP_URL_PATH ) === $path && $request->method === $method ) );
	}

	public function test_an_approved_order_is_checked_so_it_is_captured() : void {
		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'         => 'evt_approve',
			'event_type' => 'CHECKOUT.ORDER.APPROVED',
			'resource'   => [ 'purchase_units' => [ [ 'custom_id' => self::CHECKOUT ] ] ],
		] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::CHECK, $events[0]->type );
		$this->assertSame( self::CHECKOUT, $events[0]->checkout_id );
	}

	public function test_a_completed_capture_reads_its_custom_id_at_the_top_level() : void {
		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'         => 'evt_capture',
			'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
			'resource'   => [ 'id' => 'CAP1', 'custom_id' => self::CHECKOUT, 'status' => 'COMPLETED' ],
		] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::CHECK, $events[0]->type );
		$this->assertSame( self::CHECKOUT, $events[0]->checkout_id );
	}

	public function test_a_sale_completed_renews_using_amount_total() : void {
		$this->api['/v1/billing/subscriptions/I-RENEW'] = [
			'status'       => 'ACTIVE',
			'billing_info' => [ 'cycle_executions' => [ [ 'cycles_completed' => 2 ] ] ],
		];

		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'         => 'evt_sale',
			'event_type' => 'PAYMENT.SALE.COMPLETED',
			'resource'   => [
				'id'                   => 'SALE1',
				'billing_agreement_id' => 'I-RENEW',
				'amount'               => [ 'total' => '49.00', 'currency' => 'USD' ],
			],
		] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::RENEWED, $events[0]->type );
		$this->assertSame( 'I-RENEW', $events[0]->subscription_reference );
		$this->assertSame( 'SALE1', $events[0]->reference );
		$this->assertSame( 4900, $events[0]->amount_minor );
		$this->assertSame( 'USD', $events[0]->currency );
		$this->assertSame( 'evt_sale', $events[0]->event_id );
	}

	public function test_the_first_subscription_payment_is_not_a_renewal() : void {
		$this->api['/v1/billing/subscriptions/I-FIRST'] = [
			'status'       => 'ACTIVE',
			'billing_info' => [ 'cycle_executions' => [ [ 'cycles_completed' => 1 ] ] ],
		];

		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'         => 'evt_first',
			'event_type' => 'PAYMENT.SALE.COMPLETED',
			'resource'   => [
				'id'                   => 'SALE_FIRST',
				'billing_agreement_id' => 'I-FIRST',
				'amount'               => [ 'total' => '49.00', 'currency' => 'USD' ],
			],
		] ) );

		$this->assertSame( [], $events );
	}

	public function test_a_refund_uses_the_up_link_and_ignores_a_partial_one() : void {
		// The "up" link points at the capture; links[0] would be the refund.
		$refund = [
			'id'    => 'REF1',
			'status' => 'COMPLETED',
			'links' => [
				[ 'rel' => 'self', 'href' => 'https://api.paypal.com/v2/payments/refunds/REF1' ],
				[ 'rel' => 'up',   'href' => 'https://api.paypal.com/v2/payments/captures/CAP9' ],
			],
		];

		$this->api['/v2/payments/captures/CAP9'] = [ 'id' => 'CAP9', 'status' => 'REFUNDED' ];
		$full = $this->provider()->handle_webhook( $this->webhook( [ 'id' => 'evt_refund', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => $refund ] ) );

		$this->assertCount( 1, $full );
		$this->assertSame( PaymentEvent::REFUNDED, $full[0]->type );
		$this->assertSame( 'CAP9', $full[0]->reference );

		// A partially refunded capture is left alone.
		$this->api['/v2/payments/captures/CAP9'] = [ 'id' => 'CAP9', 'status' => 'PARTIALLY_REFUNDED' ];
		$partial = $this->provider()->handle_webhook( $this->webhook( [ 'id' => 'evt_partial', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => $refund ] ) );

		$this->assertSame( [], $partial );
	}

	public function test_a_created_order_and_an_approval_pending_subscription_are_nothing_yet() : void {
		$this->api['/v2/checkout/orders/ORDER_NEW'] = [ 'status' => 'CREATED', 'purchase_units' => [ [ 'custom_id' => self::CHECKOUT ] ] ];
		$this->api['/v1/billing/subscriptions/I-PENDING'] = [ 'status' => 'APPROVAL_PENDING', 'custom_id' => self::CHECKOUT ];

		$provider = $this->provider();
		$this->assertSame( PaymentResult::NONE, $provider->verify_payment( $this->request( 'ORDER_NEW' ) )->status );
		$this->assertSame( PaymentResult::NONE, $provider->verify_payment( $this->request( 'I-PENDING' ) )->status );
	}

	public function test_a_pending_capture_is_pending() : void {
		$this->api['/v2/checkout/orders/ORDER_P'] = [
			'status' => 'COMPLETED',
			'purchase_units' => [ [ 'custom_id' => self::CHECKOUT, 'payments' => [ 'captures' => [ [ 'status' => 'PENDING' ] ] ] ] ],
		];

		$this->assertSame( PaymentResult::PENDING, $this->provider()->verify_payment( $this->request( 'ORDER_P' ) )->status );
	}

	public function test_the_capture_sends_an_empty_object_body_and_a_request_id() : void {
		$this->api['/v2/checkout/orders/ORDER_C'] = [ 'status' => 'APPROVED', 'purchase_units' => [ [ 'custom_id' => self::CHECKOUT ] ] ];
		$this->api['/v2/checkout/orders/ORDER_C/capture'] = [
			'status' => 'COMPLETED',
			'purchase_units' => [ [ 'custom_id' => self::CHECKOUT, 'payments' => [ 'captures' => [ [
				'id' => 'CAP_C', 'status' => 'COMPLETED', 'amount' => [ 'value' => '49.00', 'currency_code' => 'USD' ],
			] ] ] ] ],
		];

		$result = $this->provider()->verify_payment( $this->request( 'ORDER_C' ) );

		$this->assertTrue( $result->is_paid() );
		$this->assertSame( 'CAP_C', $result->reference );

		$capture = $this->matching( '/v2/checkout/orders/ORDER_C/capture', 'POST' );
		$this->assertCount( 1, $capture );
		$this->assertSame( '{}', $capture[0]->body, 'the capture body is an empty JSON object, not []' );
		$this->assertSame( 'smliser-capture-ORDER_C', $capture[0]->headers['PayPal-Request-Id'] ?? null );
	}

	public function test_a_422_capture_re_reads_the_order_instead_of_failing() : void {
		$states = [
			[ 'status' => 'APPROVED', 'purchase_units' => [ [ 'custom_id' => self::CHECKOUT ] ] ],
			[
				'status' => 'COMPLETED',
				'purchase_units' => [ [ 'custom_id' => self::CHECKOUT, 'payments' => [ 'captures' => [ [
					'id' => 'CAP_422', 'status' => 'COMPLETED', 'amount' => [ 'value' => '49.00', 'currency_code' => 'USD' ],
				] ] ] ] ],
			],
		];
		$index = 0;
		$this->api['/v2/checkout/orders/ORDER_422'] = function () use ( &$index, $states ) : array {
			return $states[ min( $index++, count( $states ) - 1 ) ];
		};
		$this->api['/v2/checkout/orders/ORDER_422/capture'] = 422;

		$result = $this->provider()->verify_payment( $this->request( 'ORDER_422' ) );

		$this->assertTrue( $result->is_paid(), 'the order is re-read after a 422 and found captured' );
		$this->assertSame( 'CAP_422', $result->reference );
		$this->assertCount( 2, $this->matching( '/v2/checkout/orders/ORDER_422', 'GET' ), 'the order is read twice: first, then after the 422' );
	}

	public function test_an_unreadable_order_amount_is_an_error() : void {
		$this->api['/v2/checkout/orders/ORDER_BAD'] = [
			'status' => 'COMPLETED',
			'purchase_units' => [ [ 'custom_id' => self::CHECKOUT, 'payments' => [ 'captures' => [ [
				'id' => 'CAP_BAD', 'status' => 'COMPLETED', 'amount' => [ 'value' => 'not-money', 'currency_code' => 'USD' ],
			] ] ] ] ],
		];

		$this->assertInstanceOf( Exception::class, $this->provider()->verify_payment( $this->request( 'ORDER_BAD' ) ) );
	}

	public function test_a_subscriptions_custom_id_must_match_the_checkout() : void {
		$this->api['/v1/billing/subscriptions/I-OTHER'] = [ 'status' => 'ACTIVE', 'custom_id' => str_repeat( 'b', 32 ) ];

		$result = $this->provider()->verify_payment( $this->request( 'I-OTHER' ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'transaction_mismatch', $result->get_error_code() );
	}

	public function test_huf_five_thousand_formats_as_a_whole_number() : void {
		$this->api['/v2/checkout/orders'] = [ 'id' => 'ORDER_HUF', 'links' => [ [ 'rel' => 'approve', 'href' => 'https://paypal.test/approve' ] ] ];

		$step = $this->provider()->start_payment( $this->request( '', false, 'year', 1, 'HUF', 500000 ) );

		$this->assertInstanceOf( PaymentStep::class, $step );
		$order = $this->matching( '/v2/checkout/orders', 'POST' );
		$this->assertCount( 1, $order );
		$body = json_decode( $order[0]->body, true );
		$this->assertSame( '5000', $body['purchase_units'][0]['amount']['value'] );
		$this->assertSame( 'HUF', $body['purchase_units'][0]['amount']['currency_code'] );
	}

	public function test_a_fractional_huf_amount_is_refused() : void {
		// 5000.50 HUF cannot be charged: HUF takes no decimals.
		$result = $this->provider()->start_payment( $this->request( '', false, 'year', 1, 'HUF', 500050 ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 422, $result->get_error_data()['status'] );
	}

	public function test_a_thirty_day_interval_is_accepted() : void {
		$this->api['/v1/catalogs/products'] = [ 'id' => 'PROD1' ];
		$this->api['/v1/billing/plans']      = [ 'id' => 'PLAN1' ];
		$this->api['/v1/billing/subscriptions'] = [ 'id' => 'I-SUB', 'links' => [ [ 'rel' => 'approve', 'href' => 'https://paypal.test/approve' ] ] ];

		$step = $this->provider()->start_payment( $this->request( '', true, 'day', 30 ) );

		$this->assertInstanceOf( PaymentStep::class, $step );
		$plans = $this->matching( '/v1/billing/plans', 'POST' );
		$this->assertCount( 1, $plans );
		$body = json_decode( $plans[0]->body, true );
		$this->assertSame( 'DAY', $body['billing_cycles'][0]['frequency'] );
		$this->assertSame( '30', $body['billing_cycles'][0]['frequency_interval'] );
	}

	public function test_a_multi_year_interval_is_refused() : void {
		$result = $this->provider()->start_payment( $this->request( '', true, 'year', 2 ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'unsupported_interval', $result->get_error_code() );
	}

	public function test_the_webhook_verification_sends_the_raw_body_byte_for_byte() : void {
		// A hand-written body with its own whitespace, to prove it is not re-encoded.
		$raw = '{"id":"evt_raw","event_type":"CHECKOUT.ORDER.APPROVED","resource":{"purchase_units":[{"custom_id":"' . self::CHECKOUT . '"}],"note":"keep  this  spacing"}}';

		$request = new Request( [], [], 'POST', '/smliser/v1/monetization/webhooks/paypal' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $request, $raw );

		$this->provider()->handle_webhook( $request );

		$verification = $this->matching( '/v1/notifications/verify-webhook-signature', 'POST' );
		$this->assertCount( 1, $verification );
		$this->assertStringContainsString( ',"webhook_event":' . $raw . '}', $verification[0]->body, 'the raw event body is spliced in verbatim' );
	}

	public function test_an_unchecked_sandbox_checkbox_saves_as_false() : void {
		// Stored as '' (unchecked): it must not fall back to the default (true).
		$this->api['/v2/checkout/orders/ORDER_SB'] = [ 'status' => 'CREATED', 'purchase_units' => [ [ 'custom_id' => self::CHECKOUT ] ] ];

		$provider = $this->provider( '' );
		$provider->verify_payment( $this->request( 'ORDER_SB' ) );

		$host = (string) parse_url( $this->sent[0]->url, PHP_URL_HOST );
		$this->assertStringNotContainsString( 'sandbox', $host, 'an unchecked checkbox is live mode' );
	}

	public function test_a_checked_sandbox_checkbox_and_the_default_use_sandbox() : void {
		$this->api['/v2/checkout/orders/ORDER_SBX'] = [ 'status' => 'CREATED', 'purchase_units' => [ [ 'custom_id' => self::CHECKOUT ] ] ];

		$checked = $this->provider( '1' );
		$checked->verify_payment( $this->request( 'ORDER_SBX' ) );
		$this->assertStringContainsString( 'sandbox', (string) parse_url( $this->sent[0]->url, PHP_URL_HOST ) );

		$this->sent = [];
		$default = $this->provider( null );
		$default->verify_payment( $this->request( 'ORDER_SBX' ) );
		$this->assertStringContainsString( 'sandbox', (string) parse_url( $this->sent[0]->url, PHP_URL_HOST ), 'never saved: the schema default (sandbox) applies' );
	}
}
