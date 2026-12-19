<?php
/**
 * The Stripe extension against the on-site provider contract.
 *
 * Stripe's API is faked: each test lists the responses by path.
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
use SmliserStripe\StripeProvider;

require_once __DIR__ . '/../../official-extensions/stripe/src/StripeProvider.php';

#[RunTestsInSeparateProcesses]
final class StripeProviderTest extends TestCase {

	private const CHECKOUT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const BASE     = 'https://api.stripe.com/v1';

	/** @var array<string, array<string, mixed>|int> path (with query) => response body, or an error status. */
	private array $api = [];

	/** @var list<HttpRequest> */
	private array $sent = [];

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		$storage   = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturn( null );
		$container = new Container();
		$container->set( Settings::class, Settings::instance( $storage ) );
		MonetizationRegistry::instance( $container );
	}

	private function provider( string $publishable = '' ) : StripeProvider {
		$adapter = $this->createStub( HttpAdapterInterface::class );
		$adapter->method( 'send' )->willReturnCallback( function ( HttpRequest $request ) : HttpResponse {
			$this->sent[] = $request;
			$path         = substr( $request->url, strlen( self::BASE ) );
			$response     = $this->api[ $path ] ?? null;

			if ( null === $response ) {
				return new HttpResponse( 404, 'Not Found', body: '{"error":{"message":"No such object"}}' );
			}

			if ( is_int( $response ) ) {
				return new HttpResponse( $response, 'Error', body: '{"error":{"message":"No such object"}}' );
			}

			return new HttpResponse( 200, 'OK', body: json_encode( $response, JSON_THROW_ON_ERROR ) );
		} );

		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$urls->method( 'extensions_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => ( new URL( 'https://example.test/extensions/' ) )->append_path( $path )->add_query_params( $query ) );
		$urlmanager = new URLManager( $urls );

		$provider = new StripeProvider( new HttpClient( $adapter ), $urlmanager, new SalesUrls( $urlmanager ) );
		$provider->set_settings( [
			'secret_key'      => 'sk_test',
			'publishable_key' => $publishable,
			'webhook_secret'  => 'whsec_test',
		] );

		return $provider;
	}

	private function request( string $reference = '', bool $recurring = false, string $unit = 'year' ) : PaymentRequest {
		return new PaymentRequest(
			checkout_id: self::CHECKOUT,
			amount_minor: 4900,
			currency: 'USD',
			recurring: $recurring,
			term_unit: $unit,
			term_length: 1,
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

	/**
	 * @param array<string, mixed> $extra
	 */
	private function session( string $id, string $status, string $payment_status, array $extra = [] ) : array {
		return array_replace( [
			'id'             => $id,
			'object'         => 'checkout.session',
			'status'         => $status,
			'payment_status' => $payment_status,
			'mode'           => 'payment',
			'amount_total'   => 4900,
			'currency'       => 'usd',
			'metadata'       => [ 'smliser_checkout_id' => self::CHECKOUT ],
		], $extra );
	}

	private function webhook( array $event ) : Request {
		$payload   = json_encode( $event, JSON_THROW_ON_ERROR );
		$timestamp = time();
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $payload, 'whsec_test' );
		$request   = new Request( [], [ 'stripe-signature' => "t={$timestamp},v1={$signature}" ], 'POST', '/smliser/v1/monetization/webhooks/stripe' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $request, $payload );

		return $request;
	}

	public function test_a_valid_signature_is_accepted_and_a_stale_or_wrong_one_rejected() : void {
		$event = [ 'id' => 'evt_1', 'type' => 'charge.succeeded', 'data' => [ 'object' => [] ] ];
		$valid = $this->webhook( $event );

		$this->assertSame( [], $this->provider()->handle_webhook( $valid ) );

		// Stale: the timestamp is outside the tolerance.
		$payload   = json_encode( $event, JSON_THROW_ON_ERROR );
		$signature = hash_hmac( 'sha256', ( time() - 3600 ) . '.' . $payload, 'whsec_test' );
		$stale     = new Request( [], [ 'stripe-signature' => 't=' . ( time() - 3600 ) . ',v1=' . $signature ], 'POST', '/webhook' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $stale, $payload );
		$this->assertInstanceOf( Exception::class, $this->provider()->handle_webhook( $stale ) );

		// Wrong signature.
		$wrong = new Request( [], [ 'stripe-signature' => 't=' . time() . ',v1=deadbeef' ], 'POST', '/webhook' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $wrong, $payload );
		$this->assertInstanceOf( Exception::class, $this->provider()->handle_webhook( $wrong ) );
	}

	public function test_an_open_or_expired_unpaid_session_is_nothing_happened_yet() : void {
		$this->api[ '/checkout/sessions/cs_open?expand[]=subscription' ]   = $this->session( 'cs_open', 'open', 'unpaid' );
		$this->api[ '/checkout/sessions/cs_expired?expand[]=subscription' ] = $this->session( 'cs_expired', 'expired', 'unpaid' );

		$this->assertSame( PaymentResult::NONE, $this->provider()->verify_payment( $this->request( 'cs_open' ) )->status );
		$this->assertSame( PaymentResult::NONE, $this->provider()->verify_payment( $this->request( 'cs_expired' ) )->status );
	}

	public function test_a_complete_unpaid_session_is_pending_and_a_paid_one_is_paid() : void {
		$this->api[ '/checkout/sessions/cs_async?expand[]=subscription' ] = $this->session( 'cs_async', 'complete', 'unpaid' );
		$this->api[ '/checkout/sessions/cs_paid?expand[]=subscription' ]  = $this->session( 'cs_paid', 'complete', 'paid', [ 'payment_intent' => 'pi_paid' ] );

		$this->assertSame( PaymentResult::PENDING, $this->provider()->verify_payment( $this->request( 'cs_async' ) )->status );

		$paid = $this->provider()->verify_payment( $this->request( 'cs_paid' ) );
		$this->assertTrue( $paid->is_paid() );
		$this->assertSame( 'pi_paid', $paid->reference, 'the PaymentIntent is the reference, not the session' );
		$this->assertSame( 4900, $paid->amount_minor );
		$this->assertSame( 'USD', $paid->currency );
	}

	public function test_the_purchase_reference_is_preferred_over_the_hint() : void {
		$this->api[ '/checkout/sessions/cs_mine?expand[]=subscription' ] = $this->session( 'cs_mine', 'complete', 'paid', [ 'payment_intent' => 'pi_mine' ] );
		$this->api[ '/checkout/sessions/cs_other?expand[]=subscription' ] = $this->session( 'cs_other', 'complete', 'paid', [ 'payment_intent' => 'pi_other' ] );

		// The hint names another session; the purchase's own reference wins.
		$result = $this->provider()->verify_payment( $this->request( 'cs_mine' ), [ 'stripe_session_id' => 'cs_other' ] );

		$this->assertSame( 'pi_mine', $result->reference );
	}

	public function test_an_async_payment_failure_is_reported() : void {
		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'   => 'evt_fail',
			'type' => 'checkout.session.async_payment_failed',
			'data' => [ 'object' => [ 'metadata' => [ 'smliser_checkout_id' => self::CHECKOUT ] ] ],
		] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::FAILED, $events[0]->type );
		$this->assertSame( self::CHECKOUT, $events[0]->checkout_id );
		$this->assertSame( 'evt_fail', $events[0]->event_id );
	}

	public function test_a_subscription_create_invoice_is_ignored() : void {
		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'   => 'evt_create',
			'type' => 'invoice.paid',
			'data' => [ 'object' => [
				'id'             => 'in_create',
				'billing_reason' => 'subscription_create',
				'amount_paid'    => 4900,
				'currency'       => 'usd',
				'subscription'   => 'sub_1',
			] ],
		] ) );

		$this->assertSame( [], $events );
	}

	public function test_a_subscription_cycle_invoice_renews_in_both_payload_shapes() : void {
		// The current shape: parent.subscription_details.subscription.
		$current = $this->provider()->handle_webhook( $this->webhook( [
			'id'   => 'evt_cycle',
			'type' => 'invoice.paid',
			'data' => [ 'object' => [
				'id'             => 'in_cycle',
				'billing_reason' => 'subscription_cycle',
				'amount_paid'    => 4900,
				'currency'       => 'usd',
				'parent'         => [ 'subscription_details' => [ 'subscription' => 'sub_current' ] ],
				'payments'       => [ 'data' => [ [ 'payment' => [ 'payment_intent' => 'pi_cycle' ] ] ] ],
			] ],
		] ) );

		$this->assertCount( 1, $current );
		$this->assertSame( PaymentEvent::RENEWED, $current[0]->type );
		$this->assertSame( 'sub_current', $current[0]->subscription_reference );
		$this->assertSame( 'pi_cycle', $current[0]->reference );
		$this->assertSame( 4900, $current[0]->amount_minor );
		$this->assertSame( 'evt_cycle', $current[0]->event_id );

		// The legacy shape: subscription, and no expanded payment (falls back to the invoice ID).
		$legacy = $this->provider()->handle_webhook( $this->webhook( [
			'id'   => 'evt_legacy',
			'type' => 'invoice.paid',
			'data' => [ 'object' => [
				'id'             => 'in_legacy',
				'billing_reason' => 'subscription_cycle',
				'amount_paid'    => 4900,
				'currency'       => 'usd',
				'subscription'   => 'sub_legacy',
			] ],
		] ) );

		$this->assertCount( 1, $legacy );
		$this->assertSame( PaymentEvent::RENEWED, $legacy[0]->type );
		$this->assertSame( 'sub_legacy', $legacy[0]->subscription_reference );
		$this->assertSame( 'in_legacy', $legacy[0]->reference );
	}

	public function test_the_refund_reference_equals_the_paid_reference() : void {
		// paid() reports the PaymentIntent ...
		$this->api[ '/checkout/sessions/cs_paid?expand[]=subscription' ] = $this->session( 'cs_paid', 'complete', 'paid', [ 'payment_intent' => 'pi_shared' ] );
		$paid = $this->provider()->verify_payment( $this->request( 'cs_paid' ) );

		// ... and a full refund reports the same PaymentIntent.
		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'   => 'evt_refund',
			'type' => 'charge.refunded',
			'data' => [ 'object' => [ 'id' => 'ch_1', 'refunded' => true, 'payment_intent' => 'pi_shared' ] ],
		] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::REFUNDED, $events[0]->type );
		$this->assertSame( $paid->reference, $events[0]->reference );
	}

	public function test_a_partial_refund_does_not_revoke() : void {
		$events = $this->provider()->handle_webhook( $this->webhook( [
			'id'   => 'evt_partial',
			'type' => 'charge.refunded',
			'data' => [ 'object' => [ 'id' => 'ch_1', 'refunded' => false, 'payment_intent' => 'pi_shared' ] ],
		] ) );

		$this->assertSame( [], $events );
	}

	public function test_the_embedded_session_request_has_the_expected_fields() : void {
		$this->api[ '/checkout/sessions' ] = [ 'id' => 'cs_embedded' ];

		$step = $this->provider( 'pk_test' )->start_payment( $this->request() );

		$this->assertInstanceOf( PaymentStep::class, $step );
		$this->assertSame( PaymentStep::WIDGET, $step->type );
		$this->assertSame( 'https://example.test/extensions/stripe/checkout.js', $step->url );
		$this->assertSame( 'cs_embedded', $step->reference );
		$this->assertSame( 'pk_test', $step->config['publishable_key'] );
		$this->assertSame( 'cs_embedded', $step->config['session_id'] );

		// The client secret is never sent to the browser; the widget fetches it
		// on demand from the purchase's payment-secret action.
		$this->assertArrayNotHasKey( 'client_secret', $step->config, 'the client secret must not be sent to the client' );
		$this->assertSame( 'https://example.test/checkout/purchase/' . self::CHECKOUT . '/payment-secret', $step->config['secret_url'] ?? null );

		$body = [];
		parse_str( $this->sent[0]->body, $body );
		$this->assertSame( 'embedded_page', $body['ui_mode'] );
		$this->assertSame( 'if_required', $body['redirect_on_completion'] );
		$this->assertSame( 'https://example.test/checkout/purchase/' . self::CHECKOUT, $body['return_url'] );
		$this->assertArrayNotHasKey( 'success_url', $body );
		$this->assertArrayNotHasKey( 'cancel_url', $body );

		// embedded_page needs a pinned, recent API version, or Stripe rejects it.
		$this->assertSame( '2026-03-25.dahlia', $this->sent[0]->headers['Stripe-Version'] ?? null );
	}

	public function test_client_secret_reads_the_session_secret_back() : void {
		$this->api[ '/checkout/sessions/cs_embedded' ] = [ 'id' => 'cs_embedded', 'client_secret' => 'cs_secret_abc' ];

		$this->assertSame( 'cs_secret_abc', $this->provider()->client_secret( 'cs_embedded' ) );

		// A reference that is not a checkout session is refused, not fetched.
		$this->assertInstanceOf( Exception::class, $this->provider()->client_secret( '../nope' ) );
	}

	public function test_without_a_publishable_key_it_falls_back_to_the_hosted_redirect() : void {
		$this->api[ '/checkout/sessions' ] = [ 'id' => 'cs_hosted', 'url' => 'https://checkout.stripe.com/pay/cs_hosted' ];

		$step = $this->provider( '' )->start_payment( $this->request() );

		$this->assertSame( PaymentStep::REDIRECT, $step->type );
		$this->assertSame( 'https://checkout.stripe.com/pay/cs_hosted', $step->url );

		$body = [];
		parse_str( $this->sent[0]->body, $body );
		$this->assertArrayHasKey( 'success_url', $body );
		$this->assertArrayHasKey( 'cancel_url', $body );
		$this->assertArrayNotHasKey( 'ui_mode', $body );
	}
}
