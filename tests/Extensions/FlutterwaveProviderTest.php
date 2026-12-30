<?php
/**
 * The Flutterwave sample extension against the on-site provider contract.
 *
 * Flutterwave's API is faked: each test lists the responses by path.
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
use SmliserFlutterwave\FlutterwaveProvider;

require_once __DIR__ . '/../../official-extensions/flutterwave/src/FlutterwaveProvider.php';

#[RunTestsInSeparateProcesses]
final class FlutterwaveProviderTest extends TestCase {

	private const CHECKOUT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** @var array<string, array<string, mixed>> API path (with query) => response body. */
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
	}

	private function provider( bool $configured = true ) : FlutterwaveProvider {
		$adapter = $this->createStub( HttpAdapterInterface::class );
		$adapter->method( 'send' )->willReturnCallback( function ( HttpRequest $request ) : HttpResponse {
			$this->sent[] = $request;
			$path         = substr( $request->url, strlen( 'https://api.flutterwave.com/v3' ) );
			$body         = $this->api[ $path ] ?? null;

			return null === $body
				? new HttpResponse( 400, 'Bad Request', body: '{"status":"error","message":"No transaction was found"}' )
				: new HttpResponse( 200, 'OK', body: json_encode( $body, JSON_THROW_ON_ERROR ) );
		} );
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$urls->method( 'extensions_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => ( new URL( 'https://example.test/extensions/' ) )->append_path( $path )->add_query_params( $query ) );
		$urlmanager = new URLManager( $urls );

		$provider = new FlutterwaveProvider( new HttpClient( $adapter ), $urlmanager, new SalesUrls( $urlmanager ) );

		if ( $configured ) {
			$provider->set_settings( [ 'public_key' => 'FLWPUBK-test', 'secret_key' => 'FLWSECK-test', 'secret_hash' => 'hash' ] );
		}

		return $provider;
	}

	private function request( bool $recurring = false, string $reference = '', string $unit = 'year' ) : PaymentRequest {
		return new PaymentRequest(
			checkout_id: self::CHECKOUT,
			amount_minor: 2500000,
			currency: 'NGN',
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
	 * A verified transaction as the API returns it.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function transaction( array $extra = [] ) : array {
		return [ 'status' => 'success', 'data' => array_replace( [
			'id'       => 777,
			'tx_ref'   => self::CHECKOUT . '-0011aabb',
			'status'   => 'successful',
			'amount'   => 25000,
			'currency' => 'NGN',
			'meta'     => [ 'smliser_checkout_id' => self::CHECKOUT ],
		], $extra ) ];
	}

	private function webhook( array $payload, string $hash = 'hash' ) : Request {
		$request = new Request( [], [ 'verif-hash' => $hash ], 'POST', '/smliser/v1/monetization/webhooks/flutterwave' );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $request, json_encode( $payload, JSON_THROW_ON_ERROR ) );

		return $request;
	}

	public function test_it_is_ready_only_with_every_key() : void {
		$this->assertTrue( $this->provider()->is_ready() );
		$this->assertFalse( $this->provider( false )->is_ready() );
		$this->assertInstanceOf( Exception::class, $this->provider( false )->start_payment( $this->request() ) );
	}

	public function test_start_returns_a_widget_step_charging_the_quoted_price() : void {
		$step = $this->provider()->start_payment( $this->request() );

		$this->assertInstanceOf( PaymentStep::class, $step );
		$this->assertSame( PaymentStep::WIDGET, $step->type );
		$this->assertSame( 'https://example.test/extensions/flutterwave/checkout.js?version=1.0.0', $step->url, 'The script is the published asset, not a route.' );
		$this->assertSame( '25000.00', $step->config['amount'] );
		$this->assertSame( 'NGN', $step->config['currency'] );
		$this->assertSame( 'ada@example.test', $step->config['customer']['email'] );
		$this->assertMatchesRegularExpression( '/^' . self::CHECKOUT . '-[a-f0-9]{8}$/', $step->config['tx_ref'] );
		$this->assertSame( $step->config['tx_ref'], $step->reference );
		$this->assertArrayNotHasKey( 'payment_plan', $step->config );
		$this->assertArrayNotHasKey( 'secret_key', $step->config );
		$this->assertSame( [], $this->sent, 'A one-time payment needs no API call.' );
	}

	public function test_its_icon_is_a_published_asset_and_it_has_a_description() : void {
		$provider = $this->provider();

		$this->assertSame( 'https://example.test/extensions/flutterwave/icon.png?version=1.0.0', $provider->get_icon()?->url() );
		$this->assertFileExists( dirname( __DIR__, 2 ) . '/official-extensions/flutterwave/assets/icon.png' );
		$this->assertNotSame( '', $provider->get_description() );
	}

	public function test_the_currencies_setting_limits_the_currencies_it_offers() : void {
		$provider = $this->provider();
		$schema   = $provider->get_settings_schema();

		$this->assertSame( 'select', $schema['currencies']['type'] );
		$this->assertTrue( $schema['currencies']['attr']['multiple'] ?? false );
		$this->assertArrayHasKey( 'NGN', $schema['currencies']['options'] );
		$this->assertArrayHasKey( 'USD', $schema['currencies']['options'] );
		$this->assertArrayNotHasKey( 'JPY', $schema['currencies']['options'] );

		$default = $provider->get_currencies();
		$this->assertContains( 'NGN', $default );
		$this->assertContains( 'EGP', $default );

		$provider->set_settings( [ 'currencies' => [ 'usd', 'NGN', 'JPY' ] ] );
		$this->assertSame( [ 'NGN', 'USD' ], $provider->get_currencies() );

		$provider->set_settings( [ 'currencies' => [] ] );
		$this->assertSame( $default, $provider->get_currencies() );
	}

	public function test_recurring_purchases_get_a_payment_plan_created_once() : void {
		$this->api['/payment-plans'] = [ 'status' => 'success', 'data' => [ 'id' => 91 ] ];

		$first  = $this->provider()->start_payment( $this->request( true ) );
		$second = $this->provider()->start_payment( $this->request( true ) );

		$this->assertSame( 91, $first->config['payment_plan'] );
		$this->assertSame( 91, $second->config['payment_plan'] );
		$this->assertSame( 1, $first->config['meta']['smliser_recurring'] );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'yearly', json_decode( $this->sent[0]->body, true )['interval'] );
	}

	public function test_a_term_flutterwave_cannot_bill_is_charged_once() : void {
		$request = new PaymentRequest( self::CHECKOUT, 2500000, 'NGN', true, 'month', 2, 4, 'Two months', 'App', 'ada@example.test', 'Ada', [], 'https://example.test/' );

		$step = $this->provider()->start_payment( $request );

		$this->assertArrayNotHasKey( 'payment_plan', $step->config );
		$this->assertSame( [], $this->sent );
	}

	public function test_verify_reads_the_transaction_the_modal_reported() : void {
		$this->api['/transactions/777/verify'] = $this->transaction();

		$result = $this->provider()->verify_payment( $this->request(), [ 'transaction_id' => '777' ] );

		$this->assertInstanceOf( PaymentResult::class, $result );
		$this->assertTrue( $result->is_paid() );
		$this->assertSame( '777', $result->reference );
		$this->assertSame( 2500000, $result->amount_minor );
		$this->assertSame( 'NGN', $result->currency );
		$this->assertSame( '', $result->subscription_reference );
	}

	public function test_verify_refuses_another_checkouts_transaction() : void {
		$this->api['/transactions/778/verify'] = $this->transaction( [ 'id' => 778, 'tx_ref' => str_repeat( 'b', 32 ) . '-0011aabb', 'meta' => [] ] );

		$result = $this->provider()->verify_payment( $this->request(), [ 'transaction_id' => '778' ] );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'transaction_mismatch', $result->get_error_code() );
	}

	public function test_verify_by_reference_is_none_until_flutterwave_has_a_transaction() : void {
		$reference = self::CHECKOUT . '-0011aabb';

		$this->assertSame( PaymentResult::NONE, $this->provider()->verify_payment( $this->request( false, $reference ) )->status );

		$this->api[ '/transactions/verify_by_reference?tx_ref=' . $reference ] = $this->transaction( [ 'status' => 'failed' ] );
		$this->assertSame( PaymentResult::FAILED, $this->provider()->verify_payment( $this->request( false, $reference ) )->status );

		// A hint that is not a transaction ID is ignored.
		$this->assertSame( PaymentResult::FAILED, $this->provider()->verify_payment( $this->request( false, $reference ), [ 'transaction_id' => '../x' ] )->status );
	}

	public function test_a_recurring_payment_reports_its_subscription_or_asks_to_retry() : void {
		$this->api['/transactions/777/verify']          = $this->transaction( [ 'meta' => [ 'smliser_checkout_id' => self::CHECKOUT, 'smliser_recurring' => 1 ] ] );
		$this->api['/subscriptions?transaction_id=777'] = [ 'status' => 'success', 'data' => [] ];

		$early = $this->provider()->verify_payment( $this->request( true ), [ 'transaction_id' => '777' ] );
		$this->assertInstanceOf( Exception::class, $early );
		$this->assertSame( 503, $early->get_error_data()['status'] );

		$this->api['/subscriptions?transaction_id=777'] = [ 'status' => 'success', 'data' => [ [ 'id' => 5001, 'status' => 'active' ] ] ];
		$this->assertSame( '5001', $this->provider()->verify_payment( $this->request( true ), [ 'transaction_id' => '777' ] )->subscription_reference );
	}

	public function test_webhooks_need_the_secret_hash() : void {
		$result = $this->provider()->handle_webhook( $this->webhook( [ 'event' => 'charge.completed', 'data' => [ 'id' => 777 ] ], 'wrong' ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	public function test_a_charge_webhook_is_read_back_from_the_api() : void {
		$this->api['/transactions/777/verify'] = $this->transaction( [ 'amount' => 1 ] );

		// The webhook claims more than was paid; the API's amount counts.
		$events = $this->provider()->handle_webhook( $this->webhook( [ 'event' => 'charge.completed', 'data' => [ 'id' => 777, 'amount' => 25000 ] ] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::PAID, $events[0]->type );
		$this->assertSame( self::CHECKOUT, $events[0]->checkout_id );
		$this->assertSame( 100, $events[0]->amount_minor );
		$this->assertSame( 'charge-777', $events[0]->event_id );
	}

	public function test_a_plans_later_charge_renews_its_subscription() : void {
		$this->api['/transactions/900/verify']          = $this->transaction( [ 'id' => 900, 'tx_ref' => 'flw-generated-ref', 'meta' => [ 'smliser_checkout_id' => self::CHECKOUT ] ] );
		$this->api['/subscriptions?transaction_id=900'] = [ 'status' => 'success', 'data' => [ [ 'id' => 5001 ] ] ];

		$events = $this->provider()->handle_webhook( $this->webhook( [ 'event' => 'charge.completed', 'data' => [ 'id' => 900 ] ] ) );

		$this->assertCount( 1, $events );
		$this->assertSame( PaymentEvent::RENEWED, $events[0]->type );
		$this->assertSame( '5001', $events[0]->subscription_reference );
		$this->assertSame( '900', $events[0]->reference );
		$this->assertSame( 2500000, $events[0]->amount_minor );
	}

	public function test_only_full_refunds_revoke() : void {
		$this->api['/transactions/777/verify'] = $this->transaction();

		$partial = $this->provider()->handle_webhook( $this->webhook( [ 'id' => 12, 'TransactionId' => 777, 'AmountRefunded' => 100, 'status' => 'completed' ] ) );
		$full    = $this->provider()->handle_webhook( $this->webhook( [ 'id' => 13, 'TransactionId' => 777, 'AmountRefunded' => 25000, 'status' => 'completed' ] ) );

		$this->assertSame( [], $partial );
		$this->assertSame( PaymentEvent::REFUNDED, $full[0]->type );
		$this->assertSame( '777', $full[0]->reference );
	}

	public function test_a_cancelled_subscription_is_reported() : void {
		$events = $this->provider()->handle_webhook( $this->webhook( [ 'event' => 'subscription.cancelled', 'data' => [ 'id' => 5001 ] ] ) );

		$this->assertSame( PaymentEvent::CANCELLED, $events[0]->type );
		$this->assertSame( '5001', $events[0]->subscription_reference );
		$this->assertSame( [], $this->provider()->handle_webhook( $this->webhook( [ 'event' => 'transfer.completed', 'data' => [] ] ) ) );
	}

	public function test_stopping_renewal_cancels_the_subscription() : void {
		$this->api['/subscriptions/5001/cancel'] = [ 'status' => 'success', 'data' => [] ];

		$this->assertTrue( $this->provider()->cancel_subscription( '5001' ) );
		$this->assertSame( 'PUT', $this->sent[0]->method );
		$this->assertInstanceOf( Exception::class, $this->provider()->cancel_subscription( '../5001' ) );
	}
}
