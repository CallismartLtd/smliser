<?php

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\Cache\Cache;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Http\HttpAdapterInterface;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpResponse;
use Callismart\Http\HttpRequest;
use ExamplePay\ExamplePayProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\ActionHandlers\HostedCheckoutActions;
use SmartLicenseServer\Monetization\ActionHandlers\CheckoutActions;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicensingService;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Schema\Migrations\CreatePurchaseLedger;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\CSRF\CSRF;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;

require_once dirname( __DIR__, 2 ) . '/sample-extensions/example-pay/src/ExamplePayProvider.php';

final class HostedCheckoutTest extends TestCase {
	#[RunInSeparateProcess]
	public function test_verified_sale_rechecks_purchase_under_real_ledger_locks() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'hosted_lock_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE hosted_lock_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE hosted_lock_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE hosted_lock_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE hosted_lock_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( "INSERT INTO hosted_lock_pricing_tiers VALUES (1, 0, 'Tier')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'hosted-lock' ) );
		$id = str_repeat( 'a', 32 );
		$hash = str_repeat( 'b', 64 );
		$purchase = ( new Purchase() )->set_checkout_id( $id )->set_tier_id( 1 )->set_purchase_method( 'provider' )
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $hash );
		PurchaseEvent::record( $purchase, 'hosted_checkout_expected_payment', body: '1250|USD' );
		$issued = null;
		$license = ( new License() )->set_id( 10 )->set_tier_id( 1 );
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturnCallback( static function () use ( &$issued ) { return $issued; } );
		$licensing->expects( $this->once() )->method( 'issue' )->willReturnCallback( static function () use ( &$issued, $license ) { return $issued = $license; } );
		$fulfillment = new class( $licensing ) extends SaleFulfillment {
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};
		$sale = SaleEvent::purchased( 'example-pay', $id, 1, 'buyer@example.test', checkout_id: $id, amount_minor: 1250, currency: 'USD' );
		$wrong = SaleEvent::purchased( 'example-pay', 'other', 1, 'buyer@example.test', checkout_id: $id, amount_minor: 1250, currency: 'USD' );
		$this->assertInstanceOf( Exception::class, $fulfillment->process_verified_checkout( $wrong, $purchase->get_id(), $hash ) );
		$wrong_amount = SaleEvent::purchased( 'example-pay', $id, 1, 'buyer@example.test', checkout_id: $id, amount_minor: 1249, currency: 'USD' );
		$this->assertInstanceOf( Exception::class, $fulfillment->process_verified_checkout( $wrong_amount, $purchase->get_id(), $hash ) );
		$this->assertInstanceOf( Exception::class, $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), str_repeat( 'c', 64 ) ) );
		$purchase->set_purchase_status( Purchase::STATUS_REFUNDED )->save();
		$this->assertInstanceOf( Exception::class, $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), $hash ) );
		$purchase->set_purchase_status( Purchase::STATUS_PENDING )->save();
		$result = $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), $hash );
		$this->assertIsArray( $result, $result instanceof Exception ? $result->get_error_message() : '' );
		$this->assertSame( Purchase::STATUS_FULFILLED, Purchase::get_by_checkout_id( $id )?->get_status() );
		$this->assertSame( 'unchanged', $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), $hash )['outcome'] );
		$db->exec( 'DELETE FROM hosted_lock_purchases WHERE id = ' . $purchase->get_id() );
		$this->assertInstanceOf( Exception::class, $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), $hash ) );
	}

	#[RunInSeparateProcess]
	public function test_guest_and_signed_in_server_verification_resumption_and_idempotent_delivery() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		if ( ! function_exists( 'smliser_generate_item_token' ) ) {
			require __DIR__ . '/fixtures/hosted-checkout-token.php';
		}
		SchemaRegistry::instance()->set_prefix( 'hosted_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE hosted_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE hosted_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE hosted_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE hosted_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( 'CREATE TABLE hosted_users (id INTEGER PRIMARY KEY, email TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'hosted-test' ) );

		$_COOKIE = [];
		$sessions = new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false );
		$csrf = new CSRF( 'test-secret', 'test-salt', $sessions, false, 'hosted-csrf' );
		$hash = hash( 'sha256', $csrf->token( 'checkout-browser' ) );
		$cookie = $_COOKIE['hosted-csrf'];
		$id = str_repeat( 'a', 32 );
		$purchase = ( new Purchase() )->set_checkout_id( $id )->set_tier_id( 1 )->set_purchase_method( 'provider' )
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $hash );
		PurchaseEvent::record( $purchase, 'hosted_checkout_expected_payment', body: '1250|USD' );

		$url_adapter = $this->createStub( URLManagerInterface::class );
		$url_adapter->method( 'url' )->willReturn( new URL( 'https://example.test/' ) );
		$url_adapter->method( 'assets_url' )->willReturn( new URL( 'https://example.test/asset.js' ) );
		$url_adapter->method( 'repository_url' )->willReturn( new URL( 'https://example.test/repository' ) );
		$url_adapter->method( 'document_download_url' )->willReturn( new URL( 'https://example.test/license' ) );
		$url_adapter->method( 'login_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => new URL( 'https://example.test/signup' . ( $query ? '?email=buyer%40example.test' : '' ) ) );
		$urls = new URLManager( $url_adapter );
		$state = 'pending';
		$api_tier = 1;
		$resume_url = 'https://pay.example.com/continue';
		$mutation = null;
		$api_amount = 1250;
		$api_currency = 'USD';
		$calls = 0;
		$http = $this->createStub( HttpAdapterInterface::class );
		$http->method( 'send' )->willReturnCallback( function ( HttpRequest $request ) use ( &$state, &$api_tier, &$api_amount, &$api_currency, &$calls, &$id, &$resume_url, &$mutation ) : HttpResponse {
			$calls++;
			$this->assertSame( 'https://api.example.com/v1/checkouts/' . $id, $request->url );
			$this->assertSame( 'Bearer api-key', $request->headers['Authorization'] ?? null );
			$this->assertSame( 0, $request->max_redirects );
			if ( null !== $mutation ) {
				$change = $mutation;
				$mutation = null;
				$change();
			}
			return new HttpResponse( 200, 'OK', body: json_encode( [
				'checkout_id' => $id, 'provider_id' => 'example-pay', 'tier_id' => $api_tier,
				'status' => $state, 'checkout_url' => $resume_url,
				'email' => 'buyer@example.test', 'name' => 'Buyer', 'amount_minor' => $api_amount, 'currency' => $api_currency,
			], JSON_THROW_ON_ERROR ) );
		} );
		$example = new ExamplePayProvider( new SalesUrls( $urls ), new HttpClient( $http ) );
		$example->set_settings( [ 'api_key' => 'api-key', 'checkout_base_url' => 'https://pay.example.com/checkout', 'webhook_secret' => 'webhook-key' ] );
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_package' )->willReturn( null );
		$tier = ( new PricingTier() )->set_id( 1 )->set_provider( 'example-pay', [ 'amount_minor' => 1250, 'currency' => 'USD' ] );
		$return_url = 'https://example.test/checkout/1?checkout_id=' . $id;
		$session = $example->create_checkout( new CheckoutRequest( $tier, $app, 'example-pay', '', '', $return_url, $return_url, $id ) );
		$this->assertInstanceOf( CheckoutSession::class, $session );
		$this->assertSame( $id, $session->reference );
		parse_str( (string) parse_url( $session->url, PHP_URL_QUERY ), $query );
		$this->assertSame( $return_url, $query['success'] );
		$this->assertSame( $id, $query['checkout_id'] );
		$webhook_body = json_encode( [ 'id' => 'evt', 'type' => 'order.paid', 'order' => 'order-1', 'tier_id' => 1, 'checkout_id' => $id, 'email' => 'buyer@example.test', 'amount_minor' => 1250, 'currency' => 'USD' ], JSON_THROW_ON_ERROR );
		$webhook = new class( $webhook_body ) extends Request {
			public function __construct( private string $body ) {
				parent::__construct();
			}
			public function getContent() : string {
				return $this->body;
			}
			public function get_header( string $header, string $default = '' ) : string {
				return 'sha256=' . hash_hmac( 'sha256', $this->body, 'webhook-key' );
			}
		};
		$event = $example->handle_webhook( $webhook )[0];
		$this->assertSame( $id, $event->checkout_id );
		$this->assertSame( $id, $event->reference );
		$missing_id_body = json_encode( [ 'id' => 'evt', 'type' => 'order.paid', 'order' => 'order-1', 'tier_id' => 1, 'email' => 'buyer@example.test' ], JSON_THROW_ON_ERROR );
		$missing_id = new class( $missing_id_body ) extends Request {
			public function __construct( private string $body ) {
				parent::__construct();
			}
			public function getContent() : string {
				return $this->body;
			}
			public function get_header( string $header, string $default = '' ) : string {
				return 'sha256=' . hash_hmac( 'sha256', $this->body, 'webhook-key' );
			}
		};
		$this->assertInstanceOf( Exception::class, $example->handle_webhook( $missing_id ) );
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturn( [ 'example-pay' => [ 'api_key' => 'api-key' ] ] );
		$settings = Settings::instance( $storage );
		$container = new Container();
		$container->set( Settings::class, $settings );
		$container->set( ExamplePayProvider::class, $example );
		$registry = MonetizationRegistry::instance( $container );
		$registry->add( ExamplePayProvider::class );
		$assets = ( new \ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		$assets->register_script( 'modal', new URL( 'https://example.test/modal.js' ) );
		$assets->register_style( 'modal', new URL( 'https://example.test/modal.css' ) );
		View::use_assets( static fn () : AssetsManager => $assets );
		$checkout = new CheckoutActions( $registry, $urls, new Guard(), new PurchaseLedger(), $csrf );
		$get = ( new Request( [], [], 'GET', '/checkout/1?checkout_id=' . $id ) )->set_route_param( 'tier_id', 1 );
		$view = $checkout->begin( $get );
		$this->assertInstanceOf( View::class, $view, 'A removed tier does not hide an existing hosted checkout.' );
		$this->assertSame( $id, $view->get( 'hosted_checkout_id' ) );
		$this->assertTrue( $view->get( 'hosted_auto_verify' ) );
		$this->assertTrue( $view->get( 'checkout_blocked' ) );
		$this->assertSame( 'no-store', $view->get_headers()['Cache-Control'] ?? null );

		require_once dirname( __DIR__, 2 ) . '/sample-extensions/flutterwave/src/SubscriptionStore.php';
		require_once dirname( __DIR__, 2 ) . '/sample-extensions/flutterwave/src/FlutterwaveProvider.php';
		$flutterwave = new \SmliserFlutterwave\FlutterwaveProvider(
			new HttpClient( $http ),
			( new \ReflectionClass( \SmliserFlutterwave\SubscriptionStore::class ) )->newInstanceWithoutConstructor(),
			$urls,
			$csrf
		);
		$container->set( \SmliserFlutterwave\FlutterwaveProvider::class, $flutterwave );
		$registry->add( \SmliserFlutterwave\FlutterwaveProvider::class );
		$this->assertSame( $flutterwave, $registry->get_provider( 'flutterwave' ) );
		$inline_id = str_repeat( 'f', 32 );
		$reference = 'smliser-' . str_repeat( 'b', 40 );
		$inline = ( new Purchase() )->set_checkout_id( $inline_id )->set_tier_id( 1 )->set_purchase_method( 'provider' )
			->set_provider_id( 'flutterwave' )->set_provider_reference( $reference )->set_purchase_status( Purchase::STATUS_PENDING );
		$inline->save();
		PurchaseEvent::record( $inline, 'checkout_browser_binding', body: $hash );
		$inline_get = ( new Request( [], [], 'GET', '/checkout/1?checkout_id=' . $inline_id ) )->set_route_param( 'tier_id', 1 );
		$this->assertSame( $inline_id, $inline_get->query( 'checkout_id' ) );
		$this->assertSame( 'flutterwave', Purchase::get_by_checkout_id( $inline_id )?->get_provider_id() );
		$this->assertTrue( Purchase::get_by_checkout_id( $inline_id )->is_bound_to_browser( $hash ) );
		$this->assertSame( $hash, hash( 'sha256', $csrf->token( 'checkout-browser' ) ) );
		$assets = ( new \ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		$assets->register_script( 'modal', new URL( 'https://example.test/modal.js' ) );
		$assets->register_style( 'modal', new URL( 'https://example.test/modal.css' ) );
		View::use_assets( static fn () : AssetsManager => $assets );
		$inline_view = $checkout->begin( $inline_get );
		$this->assertInstanceOf( View::class, $inline_view, is_array( $inline_view ) ? json_encode( $inline_view ) : '' );
		$this->assertSame( [ 'checkout_id' => $inline_id, 'tx_ref' => $reference ], $inline_view->get( 'hosted_verify_payload' ) );
		$this->assertTrue( $inline_view->get( 'checkout_blocked' ) );
		$db->exec( 'DELETE FROM hosted_purchases WHERE id = ' . $inline->get_id() );

		$license = $this->createStub( License::class );
		$license->method( 'get_app' )->willReturn( $app );
		$license->method( 'get_id' )->willReturn( 7 );
		$license->method( 'get_licensee_email' )->willReturn( 'buyer@example.test' );
		$license->method( 'to_document' )->willReturn( 'document' );
		$issued = [];
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturnCallback( static function ( string $provider, string $reference ) use ( &$issued ) { return $issued[ $reference ] ?? null; } );
		$licensing->expects( $this->exactly( 2 ) )->method( 'issue' )->willReturnCallback( static function ( $tier, $email, $name, $provider, $reference ) use ( &$issued, $license ) { return $issued[ $reference ] = $license; } );
		$fulfillment = new class( $licensing, $tier ) extends SaleFulfillment {
			public $before_lock = null;
			public function __construct( LicensingService $licensing, private PricingTier $tier ) {
				parent::__construct( $licensing );
			}
			protected function with_locked_sale( SaleEvent $sale, callable $work ) : array {
				if ( null !== $this->before_lock ) {
					$change = $this->before_lock;
					$this->before_lock = null;
					$change();
				}
				return $work();
			}
			protected function validate_sale_checkout( SaleEvent $sale ) : true|Exception {
				return true;
			}
			protected function find_tier( int $id ) : ?PricingTier {
				return $this->tier;
			}
			protected function record_purchase( SaleEvent $sale, License $license ) : true|Exception {
				return true;
			}
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};
		$guard = new Guard();
		$actions = new HostedCheckoutActions( $registry, $fulfillment, new LicenseDelivery( $urls ), $guard, $csrf, $urls );
		$middleware = new CSRFMiddleware( $csrf, $urls );
		$request = static function ( string $token ) use ( &$id ) : Request {
			$request = new class( $id, $token ) extends Request {
				public function __construct( private string $id, string $token ) {
					parent::__construct( [], [ 'Content-Type' => 'application/json', 'X-CSRF-Token' => $token, 'Origin' => 'https://example.test' ], 'POST', '/checkout/1/verify' );
					$this->set_route_param( 'tier_id', 1 );
				}
				public function json( ?string $key = null, mixed $default = null ) : mixed {
					return null === $key ? [ 'checkout_id' => $this->id ] : ( 'checkout_id' === $key ? $this->id : $default );
				}
			};
			return $request;
		};
		$next = static fn ( Request $request ) => $actions->verify( $request );
		$this->assertSame( 403, $middleware->handle( $request( 'wrong' ), $next )->get_status_code() );
		$this->assertSame( 0, $calls );
		$token = $csrf->token();
		$_COOKIE['hosted-csrf'] = str_repeat( 'b', 64 );
		$this->assertSame( 404, $actions->verify( $request( $csrf->token() ) )->get_status_code() );
		$this->assertSame( 0, $calls );
		$_COOKIE['hosted-csrf'] = $cookie;
		$pending = $middleware->handle( $request( $token ), $next );
		$this->assertSame( 'https://pay.example.com/continue', $pending->get_body()['resume_url'] );
		$this->assertFalse( $pending->get_body()['success'] );
		$this->assertSame( [], $issued );
		foreach ( [ 'https://user:secret@pay.example.com/continue', 'https://@pay.example.com/continue', 'javascript:alert(1)' ] as $unsafe ) {
			$resume_url = $unsafe;
			$response = $middleware->handle( $request( $token ), $next );
			$this->assertContains( $response->get_status_code(), [ 404, 409 ] );
			$this->assertArrayNotHasKey( 'resume_url', $response->get_body() );
		}
		$resume_url = 'https://pay.example.com/continue';
		$mutation = static fn () => Purchase::get_by_checkout_id( $id )->set_provider_reference( 'other' )->save();
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		Purchase::get_by_checkout_id( $id )->set_provider_reference( $id )->save();
		$mutation = static fn () => Purchase::get_by_checkout_id( $id )->set_purchase_status( Purchase::STATUS_REFUNDED )->save();
		$refunded = $middleware->handle( $request( $token ), $next );
		$this->assertSame( 404, $refunded->get_status_code() );
		$this->assertArrayNotHasKey( 'resume_url', $refunded->get_body() );
		$this->assertSame( 'no-store, private', $refunded->get_header( 'Cache-Control' ) );
		Purchase::get_by_checkout_id( $id )->set_purchase_status( Purchase::STATUS_PENDING )->save();
		foreach ( [ Purchase::STATUS_FAILED, Purchase::STATUS_CANCELLED, Purchase::STATUS_EXPIRED, Purchase::STATUS_REFUNDED ] as $status ) {
			Purchase::get_by_checkout_id( $id )->set_purchase_status( $status )->save();
			$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		}
		Purchase::get_by_checkout_id( $id )->set_purchase_status( Purchase::STATUS_PENDING )->save();
		$state = 'failed';
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertSame( [], $issued );
		$state = 'paid';
		$api_tier = 2;
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertSame( [], $issued );
		$api_tier = 1;
		$api_amount = 1249;
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$api_amount = 1250;
		$api_currency = 'EUR';
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$api_currency = 'USD';
		$this->assertSame( [], $issued );
		$mutation = static fn () => Purchase::get_by_checkout_id( $id )->set_provider_reference( 'other' )->save();
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertSame( [], $issued );
		Purchase::get_by_checkout_id( $id )->set_provider_reference( $id )->save();
		$fulfillment->before_lock = static fn () => Purchase::get_by_checkout_id( $id )->set_purchase_status( Purchase::STATUS_REFUNDED )->save();
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertSame( [], $issued );
		Purchase::get_by_checkout_id( $id )->set_purchase_status( Purchase::STATUS_PENDING )->save();
		$success = $middleware->handle( $request( $token ), $next );
		$this->assertTrue( $success->get_body()['success'], json_encode( $success->get_body() ) );
		$this->assertSame( 'https://example.test/license', $success->get_body()['license_document_url'] );
		$this->assertStringContainsString( '/signup', $success->get_body()['account_signup_url'] );
		$this->assertStringNotContainsString( 'buyer', $success->get_body()['account_signup_url'] );
		$this->assertSame( 'no-store, private', $success->get_header( 'Cache-Control' ) );
		$this->assertSame( 'unchanged', $fulfillment->process( $event )['outcome'] );
		$this->assertTrue( $middleware->handle( $request( $token ), $next )->get_body()['success'] );
		$purchase->set_purchase_status( Purchase::STATUS_FULFILLED )->save();
		$state = 'pending';
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$state = 'paid';
		$refresh = ( new Request( [], [], 'GET', '/checkout/1' ) )->set_route_param( 'tier_id', 1 );
		$this->assertSame( $id, Purchase::latest_completed_provider_for_browser( 1, '', $hash )?->get_checkout_id() );
		$this->assertNull( Purchase::unresolved_for_browser( 1, $hash ) );
		$assets = ( new \ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		$assets->register_script( 'modal', new URL( 'https://example.test/modal.js' ) );
		$assets->register_style( 'modal', new URL( 'https://example.test/modal.css' ) );
		View::use_assets( static fn () : AssetsManager => $assets );
		$refreshed = $checkout->begin( $refresh );
		$this->assertInstanceOf( View::class, $refreshed );
		$this->assertSame( $id, $refreshed->get( 'hosted_checkout_id' ) );
		$sessions->create( 7 );
		$signed_cookie = $_COOKIE['test-session'];
		$id = str_repeat( 'd', 32 );
		$signed_hash = hash( 'sha256', $csrf->token( 'checkout-browser' ) );
		$purchase = ( new Purchase() )->set_checkout_id( $id )->set_tier_id( 1 )->set_purchase_method( 'provider' )
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_user_id( 7 )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $signed_hash );
		PurchaseEvent::record( $purchase, 'hosted_checkout_expected_payment', body: '1250|USD' );
		$guard->set_principal( new Principal( ( new User() )->set_id( 7 ), new Role() ) );
		$token = $csrf->token();
		$state = 'pending';
		$this->assertSame( 'https://pay.example.com/continue', $middleware->handle( $request( $token ), $next )->get_body()['resume_url'] );
		$mutation = static fn () => Purchase::get_by_checkout_id( $id )->set_user_id( 8 )->save();
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		Purchase::get_by_checkout_id( $id )->set_user_id( 7 )->save();
		$assets = ( new \ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		$assets->register_script( 'modal', new URL( 'https://example.test/modal.js' ) );
		$assets->register_style( 'modal', new URL( 'https://example.test/modal.css' ) );
		View::use_assets( static fn () : AssetsManager => $assets );
		$signed_checkout = new CheckoutActions( $registry, $urls, $guard, new PurchaseLedger(), $csrf );
		$signed_get = ( new Request( [], [], 'GET', '/checkout/1?checkout_id=' . $id ) )->set_route_param( 'tier_id', 1 );
		$this->assertSame( $id, $signed_checkout->begin( $signed_get )->get( 'hosted_checkout_id' ) );
		$sessions->create( 7 );
		$this->assertSame( 'https://pay.example.com/continue', $middleware->handle( $request( $csrf->token() ), $next )->get_body()['resume_url'] );
		$_COOKIE['test-session'] = $signed_cookie;
		$token = $csrf->token();
		$guard->set_principal( new Principal( ( new User() )->set_id( 8 ), new Role() ) );
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$guard->set_principal( new Principal( ( new User() )->set_id( 7 ), new Role() ) );
		$state = 'paid';
		$fulfillment->before_lock = static fn () => Purchase::get_by_checkout_id( $id )->set_user_id( 8 )->save();
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertArrayNotHasKey( $id, $issued );
		Purchase::get_by_checkout_id( $id )->set_user_id( 7 )->save();
		$fulfillment->before_lock = static fn () => Purchase::get_by_checkout_id( $id )->set_provider_reference( 'other' )->save();
		$this->assertSame( 409, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertArrayNotHasKey( $id, $issued );
		Purchase::get_by_checkout_id( $id )->set_provider_reference( $id )->save();
		Purchase::get_by_checkout_id( $id )->set_purchase_status( Purchase::STATUS_CANCELLED )->save();
		$signed_in = $middleware->handle( $request( $token ), $next );
		$this->assertTrue( $signed_in->get_body()['success'] );
		$this->assertSame( '', $signed_in->get_body()['account_signup_url'] );
		$this->assertTrue( $middleware->handle( $request( $token ), $next )->get_body()['success'] );
		$purchase->set_purchase_status( Purchase::STATUS_REFUNDED )->save();
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$purchase->set_purchase_status( Purchase::STATUS_PENDING )->save();
		$mutation = static fn () => $db->exec( 'DELETE FROM hosted_purchases WHERE id = ' . $purchase->get_id() );
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$this->assertSame( 404, $middleware->handle( $request( $token ), $next )->get_status_code() );
		$id = str_repeat( 'e', 32 );
		$purchase = ( new Purchase() )->set_checkout_id( $id )->set_tier_id( 1 )->set_purchase_method( 'provider' )
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_user_id( 7 )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $signed_hash );
		PurchaseEvent::record( $purchase, 'hosted_checkout_expected_payment', body: '1250|USD' );
		$state = 'pending';
		$mutation = static fn () => $db->exec( 'DELETE FROM hosted_purchases WHERE id = ' . $purchase->get_id() );
		$deleted = $middleware->handle( $request( $token ), $next );
		$this->assertSame( 404, $deleted->get_status_code() );
		$this->assertArrayNotHasKey( 'resume_url', $deleted->get_body() );
	}
}
