<?php
/**
 * Flutterwave provider contract tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Extensions;

use Callismart\Http\HttpAdapterInterface;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpResponse;
use Callismart\Http\HttpRequest;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmliserFlutterwave\FlutterwaveProvider;
use SmliserFlutterwave\FlutterwaveCheckoutActions;
use SmliserFlutterwave\SubscriptionStore;
use SmliserFlutterwave\SubscriptionsSchema;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\CSRF\CSRF;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Schema\SchemaRegistry;

require_once __DIR__ . '/../../sample-extensions/flutterwave/src/SubscriptionStore.php';
require_once __DIR__ . '/../../sample-extensions/flutterwave/src/SubscriptionsSchema.php';
require_once __DIR__ . '/../../sample-extensions/flutterwave/src/FlutterwaveProvider.php';
require_once __DIR__ . '/../../sample-extensions/flutterwave/src/FlutterwaveCheckoutActions.php';

final class FlutterwaveProviderTest extends TestCase {

	public function test_recovery_uses_the_existing_checkout_and_reference() : void {
		$purchase = ( new Purchase() )->set_checkout_id( str_repeat( 'a', 32 ) )->set_provider_reference( 'smliser-' . str_repeat( 'b', 40 ) );
		$recovery = $this->provider()->checkout_recovery( $purchase );
		$this->assertStringEndsWith( '/flutterwave/checkout/complete', $recovery['url'] );
		$this->assertSame( [
			'checkout_id' => str_repeat( 'a', 32 ),
			'tx_ref' => 'smliser-' . str_repeat( 'b', 40 ),
		], $recovery['payload'] );
	}

	public static function setUpBeforeClass() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		defined( 'SMLISER_UPLOAD_TMP_PREFIX' ) || define( 'SMLISER_UPLOAD_TMP_PREFIX', 'smliser_tmp_' );
	}

	public function test_one_time_tier_data_is_normalized_without_calling_flutterwave() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->never() )->method( 'send' );
		$provider = $this->provider( $adapter );

		$data = $provider->prepare_tier_data(
			[
				'payment_type' => 'one_time',
				'amount'       => '0010.5000',
				'currency'     => 'ngn',
			],
			$this->createStub( HostedAppsInterface::class )
		);

		$this->assertSame(
			[
				'payment_type' => 'one_time',
				'amount'       => '10.5',
				'currency'     => 'NGN',
			],
			$data
		);
	}

	public function test_amounts_that_are_not_plain_decimals_are_rejected() : void {
		$provider = $this->provider();
		$result   = $provider->prepare_tier_data(
			[
				'payment_type' => 'one_time',
				'amount'       => '1e4',
				'currency'     => 'NGN',
			],
			$this->createStub( HostedAppsInterface::class )
		);

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'amount', $result->get_error_data()['field_id'] );
	}

	public function test_recurring_plan_must_match_the_tier_amount_and_currency() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->once() )
			->method( 'send' )
			->willReturn( new HttpResponse(
				200,
				'OK',
				body: json_encode( [
					'status'  => 'success',
					'data'    => [
						'id'       => 52,
						'amount'   => 999,
						'currency' => 'NGN',
						'interval' => 'monthly',
						'status'   => 'active',
					],
				], JSON_THROW_ON_ERROR )
			) );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->prepare_tier_data(
			[
				'payment_type'    => 'subscription',
				'amount'          => '1000',
				'currency'        => 'NGN',
				'payment_plan_id' => '52',
			],
			$this->createStub( HostedAppsInterface::class )
		);

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'payment_plan_id', $result->get_error_data()['field_id'] );
	}

	public function test_checkout_uses_verified_tier_data_and_a_unique_reference() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->once() )
			->method( 'send' )
			->with( $this->callback( static function ( HttpRequest $request ) : bool {
				$payload = json_decode( $request->body, true );

				return 'POST' === $request->method
					&& str_starts_with( $request->url, 'https://api.flutterwave.com/v3/payments' )
					&& is_array( $payload )
					&& str_starts_with( (string) ( $payload['tx_ref'] ?? '' ), 'smliser-' )
					&& '25.5' === (string) ( $payload['amount'] ?? '' )
					&& 'USD' === ( $payload['currency'] ?? '' )
					&& 'buyer@example.com' === ( $payload['customer']['email'] ?? '' )
					&& 42 === ( $payload['meta']['smliser_tier_id'] ?? 0 )
					&& 'checkout-example' === ( $payload['meta']['smliser_checkout_id'] ?? '' )
					&& 'https://example.test/thanks' === ( $payload['redirect_url'] ?? '' );
			} ) )
			->willReturn( new HttpResponse(
				200,
				'OK',
				body: '{"status":"success","data":{"link":"https://checkout.flutterwave.com/pay/abc"}}'
			) );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );
		$tier = ( new PricingTier() )
			->set_id( 42 )
			->set_name( 'Premium' )
			->set_provider( 'flutterwave', [ 'payment_type' => 'one_time', 'amount' => '25.5', 'currency' => 'USD' ] );

		$result = $provider->create_checkout(
			new CheckoutRequest(
				$tier,
				$this->createStub( AbstractHostedApp::class ),
				'flutterwave',
				'buyer@example.com',
				'Ada Buyer',
				'https://example.test/thanks',
				'https://example.test/cancel',
				'checkout-example'
			)
		);

		$this->assertInstanceOf( CheckoutSession::class, $result );
		$this->assertSame( 'https://checkout.flutterwave.com/pay/abc', $result->url );
		$this->assertStringStartsWith( 'smliser-', $result->reference );
	}

	public function test_inline_checkout_adds_provider_configuration_and_scripts_to_the_themed_view() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->never() )->method( 'send' );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [
			'public_key' => 'FLWPUBK_TEST',
			'secret_key' => 'FLWSECK_TEST',
		] );
		$tier = ( new PricingTier() )
			->set_id( 42 )
			->set_name( 'Premium' )
			->set_provider( 'flutterwave', [ 'payment_type' => 'one_time', 'amount' => '25.5', 'currency' => 'USD' ] );
		$assets = ( new ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		View::use_assets( static fn () : AssetsManager => $assets );
		$view = View::make( 'checkout', [ 'buyer_email' => '', 'buyer_name' => '' ] );

		$result = $provider->prepare_inline_checkout(
			new CheckoutRequest(
				$tier,
				$this->createStub( AbstractHostedApp::class ),
				'flutterwave',
				'',
				'',
				'https://example.test/thanks',
				'https://example.test/cancel',
				'checkout-example'
			),
			$view
		);

		$this->assertNull( $result );
		$config = $assets->get_js_constant( 'SMLISER_FLUTTERWAVE_CHECKOUT' );
		$this->assertIsArray( $config );
		$this->assertSame( 'FLWPUBK_TEST', $config['public_key'] );
		$this->assertSame( 42, $config['meta']['smliser_tier_id'] );
		$this->assertSame( 'checkout-example', $config['meta']['smliser_checkout_id'] );
		$this->assertSame( $config['tx_ref'], $view->get( 'provider_reference' ) );
		$this->assertSame( 'https://example.test/flutterwave/checkout/complete', $config['callback_url'] );
		$this->assertTrue( $assets->has_script( 'flutterwave-sdk' ) );
		$this->assertSame( [ 'flutterwave-sdk', 'checkout-result' ], $assets->get_script( 'flutterwave-checkout' )['dependencies'] );
		$this->assertSame( '', $view->get( 'buyer_email' ) );
	}

	public function test_inline_checkout_reports_missing_public_key_as_a_provider_error() : void {
		$provider = $this->provider();
		$tier     = ( new PricingTier() )
			->set_id( 42 )
			->set_name( 'Premium' )
			->set_provider( 'flutterwave', [ 'payment_type' => 'one_time', 'amount' => '25.5', 'currency' => 'USD' ] );

		$result = $provider->prepare_inline_checkout(
			new CheckoutRequest(
				$tier,
				$this->createStub( AbstractHostedApp::class ),
				'flutterwave',
				'',
				'',
				'https://example.test/thanks',
				'https://example.test/cancel'
			),
			View::make( 'checkout' )
		);

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	public function test_checkout_response_only_contains_delivery_links_and_gates_signup() : void {
		$guard = new Guard();
		$reflection = new ReflectionClass( FlutterwaveCheckoutActions::class );
		$actions = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'guard' )->setValue( $actions, $guard );
		$respond = $reflection->getMethod( 'delivery_response' );
		$delivery = [
			'license_key' => 'secret-key',
			'service_id' => 'secret-service',
			'license_document_url' => '/document',
			'app_download_url' => '/package',
			'account_signup_url' => '/signup',
			'expires_at' => 'tomorrow',
			'attachments' => [ 'secret-attachment' ],
		];

		$response = $respond->invoke( $actions, $delivery );
		$this->assertSame(
			[
				'success' => true,
				'license_document_url' => '/document',
				'app_download_url' => '/package',
				'account_signup_url' => '/signup',
				'download_links_expires' => 'tomorrow',
			],
			$response->get_body()
		);
		$this->assertSame( 'no-store', $response->get_header( 'Cache-Control' ) );

		$delivery['account_signup_url'] = '';
		$this->assertSame( '', $respond->invoke( $actions, $delivery )->get_body()['account_signup_url'] );

		$guard->set_principal( new Principal( new User(), new Role() ) );
		$delivery['account_signup_url'] = '/signup';
		$this->assertSame( '', $respond->invoke( $actions, $delivery )->get_body()['account_signup_url'] );
	}

	public function test_inline_checkout_rejects_invalid_callback_reference_before_api_request() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->never() )->method( 'send' );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'FLWSECK_TEST' ] );

		$result = $provider->verify_checkout( '123456', 'untrusted-reference' );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 400, $result->get_error_data()['status'] ?? null );
	}

	public function test_webhook_rejects_an_invalid_secret_hash_before_processing() : void {
		$provider = $this->provider();
		$provider->set_settings( [ 'secret_hash' => 'configured-secret' ] );

		$result = $provider->handle_webhook(
			new Request( [], [ 'verif-hash' => 'wrong-secret' ], 'POST', '/' )
		);

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'bad_signature', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	public function test_verified_failed_payment_reports_its_checkout() : void {
		$reference = 'smliser-' . str_repeat( 'a', 40 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->once() )->method( 'send' )->willReturn( new HttpResponse(
			200,
			'OK',
			body: json_encode( [
				'status' => 'success',
				'data' => [
					'id' => 123,
					'tx_ref' => $reference,
					'status' => 'failed',
					'meta' => [ 'smliser_provider' => 'flutterwave', 'smliser_checkout_id' => 'checkout-example' ],
				],
			], JSON_THROW_ON_ERROR )
		) );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_checkout( '123', $reference );
		$this->assertIsArray( $result );
		$this->assertInstanceOf( CheckoutStatusEvent::class, $result[0] );
		$this->assertSame( 'checkout-example', $result[0]->checkout_id );
		$this->assertSame( CheckoutStatusEvent::FAILED, $result[0]->status );
	}

	public function test_reference_recovery_verifies_the_provider_transaction_before_reporting_status() : void {
		$reference = 'smliser-' . str_repeat( 'a', 40 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->exactly( 2 ) )->method( 'send' )->willReturn(
			new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [ 'id' => 123, 'tx_ref' => $reference ] ], JSON_THROW_ON_ERROR ) ),
			new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
				'id' => 123, 'tx_ref' => $reference, 'status' => 'failed',
				'meta' => [ 'smliser_provider' => 'flutterwave', 'smliser_checkout_id' => 'checkout-example' ],
			] ], JSON_THROW_ON_ERROR ) )
		);
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );
		$result = $provider->verify_checkout_reference( $reference );
		$this->assertInstanceOf( CheckoutStatusEvent::class, $result[0] );
		$this->assertSame( CheckoutStatusEvent::FAILED, $result[0]->status );
	}

	public function test_reference_recovery_rejects_mismatched_response() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->once() )->method( 'send' )->willReturn(
			new HttpResponse( 200, 'OK', body: '{"status":"success","data":{"id":123,"tx_ref":"wrong"}}' )
		);
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );
		$result = $provider->verify_checkout_reference( 'smliser-' . str_repeat( 'a', 40 ) );
		$this->assertInstanceOf( Exception::class, $result );
	}

	#[RunInSeparateProcess]
	public function test_admin_verification_paginates_and_verifies_each_candidate_using_saved_reference() : void {
		$db = $this->admin_verification_database();
		$reference = 'smliser-' . str_repeat( 'c', 40 );
		$checkout_id = str_repeat( 'd', 32 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->exactly( 4 ) )->method( 'send' )->willReturnCallback(
			static function ( HttpRequest $request ) use ( $reference, $checkout_id ) : HttpResponse {
				if ( str_contains( $request->url, '/transactions?' ) ) {
					parse_str( (string) parse_url( $request->url, PHP_URL_QUERY ), $query );
					if ( $reference !== ( $query['tx_ref'] ?? '' ) || '100' !== (string) ( $query['perPage'] ?? '' )
						|| '2026-01-13' !== ( $query['from'] ?? '' )
						|| ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->modify( '+2 days' )->format( 'Y-m-d' ) !== ( $query['to'] ?? '' ) ) {
						return new HttpResponse( 400, 'Bad Request', body: '{"status":"error"}' );
					}

					$page = (int) ( $query['page'] ?? 0 );
					$transactions = 1 === $page
						? [ [ 'id' => 101, 'tx_ref' => $reference ] ]
						: [ [ 'id' => 202, 'tx_ref' => $reference ] ];

					return new HttpResponse( 200, 'OK', body: json_encode( [
						'status' => 'success',
						'data' => $transactions,
						'meta' => [ 'page_info' => [ 'current_page' => $page, 'total_pages' => 2, 'total' => 2, 'page_size' => 1 ] ],
					], JSON_THROW_ON_ERROR ) );
				}

				if ( str_ends_with( $request->url, '/transactions/101/verify' ) ) {
					return new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
						'id' => 101, 'tx_ref' => $reference, 'status' => 'failed',
					] ], JSON_THROW_ON_ERROR ) );
				}

				return new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
					'id' => 202,
					'tx_ref' => $reference,
					'status' => 'successful',
					'amount' => '25.50',
					'currency' => 'USD',
					'customer' => [ 'email' => 'buyer@example.test', 'name' => 'Ada Buyer' ],
					'meta' => [
						'smliser_provider' => 'flutterwave',
						'smliser_tier_id' => 42,
						'smliser_checkout_id' => $checkout_id,
						'smliser_payment_type' => 'one_time',
					],
				] ], JSON_THROW_ON_ERROR ) );
			}
		);
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, $checkout_id ) );

		$this->assertInstanceOf( SaleEvent::class, $result, $result instanceof Exception ? $result->get_error_message() : '' );
		$this->assertSame( SaleEvent::PURCHASED, $result->type );
		$this->assertSame( $checkout_id, $result->checkout_id );
		$this->assertSame( 42, $result->tier_id );
		$this->assertSame( $reference, $result->reference );
		$this->assertSame( 'charge-202', $result->event_id );
		$this->assertSame( 2550, $result->amount_minor );
		$this->assertSame( 'USD', $result->currency );
		$this->assertNotNull( $db );
	}

	#[RunInSeparateProcess]
	public function test_admin_verification_fails_closed_without_saved_purchase_creation_time() : void {
		$this->admin_verification_database();
		$reference = 'smliser-' . str_repeat( 'a', 40 );
		$purchase = $this->admin_purchase( $reference, str_repeat( 'b', 32 ) );
		( new ReflectionClass( PurchaseRequest::class ) )->getProperty( 'created_at' )->setValue( $purchase, null );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->never() )->method( 'send' );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $purchase );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'provider_verification_failed', $result->get_error_code() );
	}

	#[RunInSeparateProcess]
	public function test_admin_attestation_uses_saved_one_time_checkout_without_provider_ids() : void {
		$this->admin_verification_database();
		$purchase = $this->admin_purchase( 'smliser-' . str_repeat( 'a', 40 ), str_repeat( 'b', 32 ) );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->never() )->method( 'send' );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$this->assertTrue( $provider->can_attest_admin_purchase( $purchase ) );
		$result = $provider->attest_admin_purchase( $purchase );

		$this->assertInstanceOf( SaleEvent::class, $result );
		$this->assertSame( $purchase->get_provider_reference(), $result->reference );
		$this->assertSame( $purchase->get_checkout_id(), $result->checkout_id );
		$this->assertSame( 42, $result->tier_id );
		$this->assertSame( 2550, $result->amount_minor );
		$this->assertSame( 'USD', $result->currency );
		$this->assertSame( '', $result->event_id );
	}

	#[RunInSeparateProcess]
	public function test_admin_attestation_accepts_explicit_delivery_email_for_legacy_guest_checkout() : void {
		$this->admin_verification_database();
		$purchase = $this->admin_purchase( 'smliser-' . str_repeat( 'c', 40 ), str_repeat( 'd', 32 ) );
		$purchase->set_buyer_email( '' );
		$provider = $this->provider();
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$this->assertTrue( $provider->can_attest_admin_purchase( $purchase ) );
		$this->assertFalse( $provider->can_attest_admin_purchase( $purchase, 'not-an-email' ) );
		$result = $provider->attest_admin_purchase( $purchase, 'recovered@example.test' );

		$this->assertInstanceOf( SaleEvent::class, $result );
		$this->assertSame( 'recovered@example.test', $result->licensee_email );
	}

	#[RunInSeparateProcess]
	public function test_admin_attestation_rejects_recurring_checkout_without_subscription_mapping() : void {
		$this->admin_verification_database(
			'{"payment_type":"subscription","amount":"25.50","currency":"USD","payment_plan_id":"77","interval":"monthly"}',
			'month'
		);
		$purchase = $this->admin_purchase( 'smliser-' . str_repeat( 'a', 40 ), str_repeat( 'b', 32 ) );
		$provider = $this->provider();
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$this->assertFalse( $provider->can_attest_admin_purchase( $purchase ) );
		$this->assertInstanceOf( Exception::class, $provider->attest_admin_purchase( $purchase ) );
	}

	#[RunInSeparateProcess]
	public function test_admin_verification_rejects_multiple_successful_transactions_for_one_reference() : void {
		$this->admin_verification_database();
		$reference = 'smliser-' . str_repeat( 'e', 40 );
		$checkout_id = str_repeat( 'f', 32 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->exactly( 3 ) )->method( 'send' )->willReturnCallback(
			static function ( HttpRequest $request ) use ( $reference ) : HttpResponse {
				if ( str_contains( $request->url, '/transactions?' ) ) {
					return new HttpResponse( 200, 'OK', body: json_encode( [
						'status' => 'success',
						'data' => [
							[ 'id' => 303, 'tx_ref' => $reference ],
							[ 'id' => 404, 'tx_ref' => $reference ],
						],
						'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 1, 'total' => 2, 'page_size' => 100 ] ],
					], JSON_THROW_ON_ERROR ) );
				}

				return new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
					'id' => str_contains( $request->url, '/303/' ) ? 303 : 404,
					'tx_ref' => $reference,
					'status' => 'successful',
				] ], JSON_THROW_ON_ERROR ) );
			}
		);
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, $checkout_id ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'provider_verification_failed', $result->get_error_code() );
	}

	#[RunInSeparateProcess]
	public function test_admin_verification_fails_closed_when_transaction_listing_is_incomplete() : void {
		$this->admin_verification_database();
		$reference = 'smliser-' . str_repeat( 'a', 40 );
		$checkout_id = str_repeat( 'b', 32 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->exactly( 2 ) )->method( 'send' )->willReturn(
			new HttpResponse( 200, 'OK', body: json_encode( [
				'status' => 'success',
				'data' => [ [ 'id' => 505, 'tx_ref' => $reference ] ],
				'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 2, 'total' => 2, 'page_size' => 1 ] ],
			], JSON_THROW_ON_ERROR ) ),
			new HttpResponse( 200, 'OK', body: json_encode( [
				'status' => 'success',
				'data' => [ [ 'id' => 505, 'tx_ref' => $reference ] ],
				'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 2, 'total' => 2, 'page_size' => 1 ] ],
			], JSON_THROW_ON_ERROR ) )
		);
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, $checkout_id ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'provider_verification_failed', $result->get_error_code() );
	}

	#[RunInSeparateProcess]
	public function test_admin_verification_rejects_listing_count_mismatch_without_page_size() : void {
		$this->admin_verification_database();
		$reference = 'smliser-' . str_repeat( 'd', 40 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->once() )->method( 'send' )->willReturn(
			new HttpResponse( 200, 'OK', body: json_encode( [
				'status' => 'success',
				'data' => [ [ 'id' => 909, 'tx_ref' => $reference ] ],
				'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 1, 'total' => 2 ] ],
			], JSON_THROW_ON_ERROR ) )
		);
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, str_repeat( 'c', 32 ) ) );

		$this->assertInstanceOf( Exception::class, $result );
		$this->assertSame( 'provider_verification_failed', $result->get_error_code() );
	}

	#[RunInSeparateProcess]
	public function test_admin_verification_rejects_settled_amount_or_currency_mismatches() : void {
		$this->admin_verification_database();
		$reference = 'smliser-' . str_repeat( 'f', 40 );
		$checkout_id = str_repeat( 'a', 32 );

		foreach ( [ [ '26.00', 'USD' ], [ '25.50', 'EUR' ] ] as [ $paid_amount, $currency ] ) {
			$adapter = $this->createMock( HttpAdapterInterface::class );
			$adapter->expects( $this->exactly( 2 ) )->method( 'send' )->willReturnCallback(
				static function ( HttpRequest $request ) use ( $reference, $checkout_id, $paid_amount, $currency ) : HttpResponse {
					if ( str_contains( $request->url, '/transactions?' ) ) {
						return new HttpResponse( 200, 'OK', body: json_encode( [
							'status' => 'success',
							'data' => [ [ 'id' => 808, 'tx_ref' => $reference ] ],
							'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 1, 'total' => 1, 'page_size' => 100 ] ],
						], JSON_THROW_ON_ERROR ) );
					}

					return new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
						'id' => 808,
						'tx_ref' => $reference,
						'status' => 'successful',
						'amount' => $paid_amount,
						'currency' => $currency,
						'customer' => [ 'email' => 'buyer@example.test' ],
						'meta' => [
							'smliser_provider' => 'flutterwave',
							'smliser_tier_id' => 42,
							'smliser_checkout_id' => $checkout_id,
							'smliser_payment_type' => 'one_time',
						],
					] ], JSON_THROW_ON_ERROR ) );
				}
			);
			$provider = $this->provider( $adapter );
			$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

			$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, $checkout_id ) );

			$this->assertInstanceOf( Exception::class, $result );
			$this->assertSame( 'provider_verification_failed', $result->get_error_code() );
		}
	}

	#[RunInSeparateProcess]
	public function test_admin_subscription_confirmation_saves_the_stable_subscription_mapping() : void {
		$db = $this->admin_verification_database(
			'{"payment_type":"subscription","amount":"25.50","currency":"USD","payment_plan_id":"77","interval":"monthly"}',
			'month'
		);
		$reference = 'smliser-' . str_repeat( 'c', 40 );
		$checkout_id = str_repeat( 'd', 32 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->exactly( 3 ) )->method( 'send' )->willReturnCallback(
			static function ( HttpRequest $request ) use ( $reference, $checkout_id ) : HttpResponse {
				if ( str_contains( $request->url, '/transactions?' ) ) {
					return new HttpResponse( 200, 'OK', body: json_encode( [
						'status' => 'success',
						'data' => [ [ 'id' => 606, 'tx_ref' => $reference ] ],
						'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 1, 'total' => 1, 'page_size' => 100 ] ],
					], JSON_THROW_ON_ERROR ) );
				}

				if ( str_contains( $request->url, '/subscriptions?' ) ) {
					parse_str( (string) parse_url( $request->url, PHP_URL_QUERY ), $query );
					if ( '606' !== (string) ( $query['transaction_id'] ?? '' ) || 1 !== (int) ( $query['page'] ?? 0 ) ) {
						return new HttpResponse( 400, 'Bad Request', body: '{"status":"error"}' );
					}

					return new HttpResponse( 200, 'OK', body: '{"status":"success","data":[{"id":707,"plan":{"id":77}}],"meta":{"page_info":{"current_page":1,"total_pages":1,"page_size":100,"total":1}}}' );
				}

				return new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
					'id' => 606,
					'tx_ref' => $reference,
					'status' => 'successful',
					'amount' => '25.50',
					'currency' => 'USD',
					'customer' => [ 'email' => 'buyer@example.test', 'name' => 'Ada Buyer' ],
					'meta' => [
						'smliser_provider' => 'flutterwave',
						'smliser_tier_id' => 42,
						'smliser_checkout_id' => $checkout_id,
						'smliser_payment_type' => 'subscription',
						'smliser_plan_id' => '77',
					],
				] ], JSON_THROW_ON_ERROR ) );
			}
		);
		$provider = $this->provider( $adapter, new SubscriptionStore( $db ) );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, $checkout_id ) );

		$this->assertInstanceOf( SaleEvent::class, $result );
		$this->assertSame( 'flwsub_707', $result->reference );
		$this->assertSame( $checkout_id, $result->checkout_id );
		$this->assertSame( 2550, $result->amount_minor );
		$this->assertSame( 'USD', $result->currency );
		$this->assertSame( '606', $db->get_var( 'SELECT initial_transaction_id FROM flutterwave_test_flutterwave_subscriptions WHERE subscription_id = ?', [ '707' ] ) );
	}

	#[RunInSeparateProcess]
	public function test_admin_subscription_confirmation_uses_existing_mapping_external_reference() : void {
		$db = $this->admin_verification_database(
			'{"payment_type":"subscription","amount":"25.50","currency":"USD","payment_plan_id":"77","interval":"monthly"}',
			'month'
		);
		$db->insert( 'flutterwave_test_flutterwave_subscriptions', [
			'subscription_id' => '707',
			'initial_transaction_id' => '606',
			'external_ref' => 'flwsub_707',
			'customer_email' => 'buyer@example.test',
			'plan_id' => '77',
			'tier_id' => 42,
			'amount' => '25.5',
			'currency' => 'USD',
			'created_at' => '2026-01-15 12:00:00',
		] );
		$stored_mapping = ( new SubscriptionStore( $db ) )->find( '707' );
		$this->assertSame( '606', $stored_mapping['initial_transaction_id'] ?? null );
		$this->assertSame( 42, (int) ( $stored_mapping['tier_id'] ?? 0 ) );
		$this->assertSame( '77', (string) ( $stored_mapping['plan_id'] ?? '' ) );
		$this->assertSame( '25.5', $stored_mapping['amount'] ?? null );
		$this->assertSame( 'USD', $stored_mapping['currency'] ?? null );
		$this->assertSame( 'buyer@example.test', $stored_mapping['customer_email'] ?? null );
		$this->assertSame( 'flwsub_707', $stored_mapping['external_ref'] ?? null );
		$reference = 'smliser-' . str_repeat( 'c', 40 );
		$checkout_id = str_repeat( 'd', 32 );
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->exactly( 3 ) )->method( 'send' )->willReturnCallback(
			static function ( HttpRequest $request ) use ( $reference, $checkout_id ) : HttpResponse {
				if ( str_contains( $request->url, '/transactions?' ) ) {
					return new HttpResponse( 200, 'OK', body: json_encode( [
						'status' => 'success',
						'data' => [ [ 'id' => 606, 'tx_ref' => $reference ] ],
						'meta' => [ 'page_info' => [ 'current_page' => 1, 'total_pages' => 1, 'total' => 1, 'page_size' => 100 ] ],
					], JSON_THROW_ON_ERROR ) );
				}
				if ( str_contains( $request->url, '/subscriptions?' ) ) {
					return new HttpResponse( 200, 'OK', body: '{"status":"success","data":[{"id":707,"plan":{"id":77}}],"meta":{"page_info":{"current_page":1,"total_pages":1,"page_size":100,"total":1}}}' );
				}
				return new HttpResponse( 200, 'OK', body: json_encode( [ 'status' => 'success', 'data' => [
					'id' => 606,
					'tx_ref' => $reference,
					'status' => 'successful',
					'amount' => '25.5',
					'currency' => 'USD',
					'customer' => [ 'email' => 'buyer@example.test', 'name' => 'Ada Buyer' ],
					'meta' => [
						'smliser_provider' => 'flutterwave',
						'smliser_tier_id' => 42,
						'smliser_checkout_id' => $checkout_id,
						'smliser_payment_type' => 'subscription',
						'smliser_plan_id' => '77',
					],
				] ], JSON_THROW_ON_ERROR ) );
			}
		);
		$provider = $this->provider( $adapter, new SubscriptionStore( $db ) );
		$provider->set_settings( [ 'secret_key' => 'test-secret' ] );

		$result = $provider->verify_admin_purchase( $this->admin_purchase( $reference, $checkout_id ) );

		$this->assertInstanceOf( SaleEvent::class, $result, $result instanceof Exception ? $result->get_error_message() : '' );
		$this->assertSame( 'flwsub_707', $result->reference );
	}

	public function test_full_refund_webhook_uses_flutterwaves_top_level_payload() : void {
		$adapter = $this->createMock( HttpAdapterInterface::class );
		$adapter->expects( $this->once() )
			->method( 'send' )
			->willReturn( new HttpResponse(
				200,
				'OK',
				body: json_encode( [
					'status' => 'success',
					'data'   => [
						'id'             => 123,
						'tx_ref'         => 'smliser-ref',
						'status'         => 'successful',
						'amount'         => 10,
						'charged_amount' => 10,
						'meta'           => [
							'smliser_provider'     => 'flutterwave',
							'smliser_payment_type' => 'one_time',
						],
					],
				], JSON_THROW_ON_ERROR )
			) );
		$provider = $this->provider( $adapter );
		$provider->set_settings( [ 'secret_key' => 'test-secret', 'secret_hash' => 'webhook-secret' ] );

		$request = new Request( [], [ 'verif-hash' => 'webhook-secret' ], 'POST', '/' );
		( new ReflectionClass( Request::class ) )->getProperty( 'raw_content' )->setValue(
			$request,
			json_encode( [
				'id'             => 456,
				'TransactionId'  => 123,
				'AmountRefunded' => 10,
				'status'         => 'completed',
			], JSON_THROW_ON_ERROR )
		);

		$result = $provider->handle_webhook( $request );

		$this->assertCount( 1, $result );
		$this->assertInstanceOf( SaleEvent::class, $result[0] );
		$this->assertSame( SaleEvent::REFUNDED, $result[0]->type );
		$this->assertSame( 'smliser-ref', $result[0]->reference );
	}

	private function provider( ?HttpAdapterInterface $adapter = null, ?SubscriptionStore $subscriptions = null ) : FlutterwaveProvider {
		$subscriptions ??= ( new ReflectionClass( SubscriptionStore::class ) )->newInstanceWithoutConstructor();
		$url_adapter   = $this->createStub( URLManagerInterface::class );
		$url_adapter->method( 'url' )->willReturnCallback(
			static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) )
		);

		return new FlutterwaveProvider(
			new HttpClient( $adapter ?? $this->createStub( HttpAdapterInterface::class ) ),
			$subscriptions,
			new URLManager( $url_adapter ),
			$this->csrf()
		);
	}

	private function admin_verification_database( string $provider_data = '{"payment_type":"one_time","amount":"25.50","currency":"USD"}', string $term_unit = 'year' ) : Database {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'flutterwave_test_' );
		SchemaRegistry::instance()->add( SubscriptionsSchema::class );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE flutterwave_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT, term_unit TEXT, term_length INTEGER, max_sites INTEGER, features TEXT, provider_id TEXT, provider_data TEXT, status TEXT, created_at TEXT, updated_at TEXT)' );
		$db->exec( "INSERT INTO flutterwave_test_pricing_tiers VALUES (42, 1, 'Premium', '{$term_unit}', 1, 1, '[]', 'flutterwave', '{$provider_data}', 'active', '2026-01-01', '2026-01-01')" );
		$db->exec( 'CREATE TABLE flutterwave_test_flutterwave_subscriptions (id INTEGER PRIMARY KEY, subscription_id TEXT, initial_transaction_id TEXT, external_ref TEXT, customer_email TEXT, plan_id TEXT, tier_id INTEGER, amount TEXT, currency TEXT, created_at TEXT, UNIQUE(subscription_id), UNIQUE(initial_transaction_id), UNIQUE(external_ref))' );
		DataStore::set_database( $db );
		DataStore::set_cache( new Cache( new RuntimeCacheAdapter(), prefix: 'flutterwave-admin-test' ) );

		return $db;
	}

	private function admin_purchase( string $reference, string $checkout_id ) : Purchase {
		$purchase = ( new Purchase() )
			->set_checkout_id( $checkout_id )
			->set_purchase_method( 'provider' )
			->set_provider_id( 'flutterwave' )
			->set_provider_reference( $reference )
			->set_tier_id( 42 )
			->set_buyer_email( 'buyer@example.test' )
			->set_purchase_status( Purchase::STATUS_PENDING );
		( new ReflectionClass( PurchaseRequest::class ) )->getProperty( 'id' )->setValue( $purchase, 7 );
		( new ReflectionClass( PurchaseRequest::class ) )->getProperty( 'created_at' )->setValue( $purchase, new \DateTimeImmutable( '2026-01-15 12:00:00', new \DateTimeZone( 'UTC' ) ) );

		return $purchase;
	}

	private function csrf() : CSRF {
		$sessions = new SessionManager( 'test-secret', 'test-salt', 'smliser_test_session', secure: false );

		return new CSRF( 'test-secret', 'test-salt', $sessions, false, 'smliser_test_csrf' );
	}
}
