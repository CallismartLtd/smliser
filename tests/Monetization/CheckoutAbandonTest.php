<?php
/**
 * The checkout's buyer actions that do not change the purchase: abandon
 * (records that the widget was closed, at most once per 10 minutes) and the
 * on-demand payment-secret fetch for embedded widgets.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\DBPrism\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\ActionHandlers\CheckoutActions;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\Providers\ClientSecretProviderInterface;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesService;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

#[RunTestsInSeparateProcesses]
final class CheckoutAbandonTest extends TestCase {

	private Database $db;
	private CSRF $csrf;
	private string $browser_hash;

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';

		SchemaRegistry::instance()->set_prefix( 'abandon_' );
		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->create_tables( TableName::PURCHASES, TableName::PURCHASE_EVENTS );
		DataStore::set_database( $this->db );
		( new ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'abandon-test' ) );

		$sessions = new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false );
		$this->csrf = new CSRF( 'test-secret', 'test-salt', $sessions, false, 'test-csrf' );
		$this->browser_hash = hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );
	}

	private function create_tables( TableName ...$names ) : void {
		$migration = new class( $this->db ) extends AbstractMigration {
			public array $tables = [];

			public static function get_description() : string {
				return 'Test tables';
			}

			public function up() : void {
				foreach ( $this->tables as $table ) {
					$this->table( $table->get_name() )->create( static function ( $create ) use ( $table ) : void {
						$create->add_columns( $table->get_columns() )->add_constraints( $table->get_constraints() );
					} );
				}
			}
		};

		foreach ( $names as $name ) {
			$migration->tables[] = SchemaRegistry::instance()->get_table( $name );
		}

		$migration->up();
	}

	private function actions() : CheckoutActions {
		$bare = static fn ( string $class ) : object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();

		return new CheckoutActions(
			$bare( SalesService::class ),
			$bare( SalesUrls::class ),
			$bare( MonetizationRegistry::class ),
			$bare( LicenseDelivery::class ),
			$bare( URLManager::class ),
			new Guard(),
			$this->csrf,
			$bare( Settings::class )
		);
	}

	private function purchase( string $browser_hash, string $status = Purchase::STATUS_STARTED ) : Purchase {
		$purchase = ( new Purchase() )
			->set_checkout_id( bin2hex( random_bytes( 16 ) ) )
			->set_provider_id( 'stripe' )
			->set_app( 1, 'Premium App' )
			->set_quote( new Price( 4900, 'USD' ), false )
			->set_buyer( 'Ada Buyer', 'ada@example.test', 0 )
			->set_browser_hash( $browser_hash )
			->set_status( $status );

		$this->assertTrue( $purchase->save() );

		return $purchase;
	}

	/**
	 * A JSON POST whose body is set after construction: Request reads the body
	 * once, at construction (empty under test), so json_parsed is reset to let
	 * json() read the injected body.
	 */
	private function json_request( string $checkout_id, array $body ) : Request {
		$request = new Request( [], [ 'Content-Type' => 'application/json' ], 'POST', '/checkout/purchase/' . $checkout_id . '/abandon' );
		$request->set_route_param( 'checkout_id', $checkout_id );
		( new ReflectionProperty( Request::class, 'raw_content' ) )->setValue( $request, json_encode( $body, JSON_THROW_ON_ERROR ) );
		( new ReflectionProperty( Request::class, 'json_parsed' ) )->setValue( $request, false );

		return $request;
	}

	private function abandon( Purchase $purchase, string $reason = 'dismissed' ) : \SmartLicenseServer\Core\Response {
		return $this->actions()->abandon( $this->json_request( $purchase->get_checkout_id(), [ 'reason' => $reason ] ) );
	}

	/**
	 * @return list<PurchaseEvent>
	 */
	private function abandonment_events( Purchase $purchase ) : array {
		return array_values( array_filter(
			PurchaseEvent::get_for_purchase( $purchase->get_id() ),
			static fn ( PurchaseEvent $event ) : bool => PurchaseEvent::PAYMENT_ABANDONED === $event->get_event_type()
		) );
	}

	public function test_it_records_one_event_and_leaves_the_purchase_alone() : void {
		$purchase = $this->purchase( $this->browser_hash );

		$response = $this->abandon( $purchase, 'dismissed' );

		$this->assertSame( 200, $response->get_status_code() );

		$events = $this->abandonment_events( $purchase );
		$this->assertCount( 1, $events );
		$this->assertSame( 'dismissed', $events[0]->get_body() );
		$this->assertSame( 'stripe', $events[0]->get_provider_id() );

		$current = Purchase::get_by_checkout_id( $purchase->get_checkout_id() );
		$this->assertSame( Purchase::STATUS_STARTED, $current?->get_status(), 'the status is untouched' );
	}

	public function test_an_error_reason_is_recorded() : void {
		$purchase = $this->purchase( $this->browser_hash );

		$this->abandon( $purchase, 'error' );

		$this->assertSame( 'error', $this->abandonment_events( $purchase )[0]->get_body() );
	}

	public function test_it_is_throttled_to_one_event_per_ten_minutes() : void {
		$purchase = $this->purchase( $this->browser_hash );

		$this->abandon( $purchase );
		$this->abandon( $purchase );
		$this->abandon( $purchase );

		$this->assertCount( 1, $this->abandonment_events( $purchase ), 'repeated dismissals within ten minutes record one event' );
	}

	public function test_it_is_refused_for_a_purchase_of_another_browser() : void {
		// Bound to a browser hash this request does not present.
		$purchase = $this->purchase( str_repeat( 'a', 64 ) );

		$response = $this->abandon( $purchase );

		$this->assertSame( 404, $response->get_status_code() );
		$this->assertCount( 0, $this->abandonment_events( $purchase ) );
	}

	public function test_a_closed_purchase_is_ignored() : void {
		$purchase = $this->purchase( $this->browser_hash, Purchase::STATUS_COMPLETED );

		$response = $this->abandon( $purchase );

		$this->assertSame( 200, $response->get_status_code() );
		$this->assertCount( 0, $this->abandonment_events( $purchase ), 'a decided purchase records no abandonment' );
	}

	public function test_an_unknown_purchase_is_not_found() : void {
		$request = $this->json_request( str_repeat( 'd', 32 ), [ 'reason' => 'dismissed' ] );

		$this->assertSame( 404, $this->actions()->abandon( $request )->get_status_code() );
	}

	/*
	| The on-demand payment secret for embedded widgets.
	*/

	private function secret_request( string $checkout_id ) : Request {
		$request = new Request( [], [], 'POST', '/checkout/purchase/' . $checkout_id . '/payment-secret' );
		$request->set_route_param( 'checkout_id', $checkout_id );

		return $request;
	}

	/**
	 * CheckoutActions wired to a registry holding a provider that issues a
	 * client secret.
	 */
	private function secret_actions() : CheckoutActions {
		$storage   = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturn( null );
		$container = new Container();
		$container->set( Settings::class, Settings::instance( $storage ) );
		$container->set( TestSecretProvider::class, new TestSecretProvider() );
		$registry = MonetizationRegistry::instance( $container );
		$registry->add( TestSecretProvider::class );

		$bare = static fn ( string $class ) : object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();

		return new CheckoutActions(
			$bare( SalesService::class ),
			$bare( SalesUrls::class ),
			$registry,
			$bare( LicenseDelivery::class ),
			$bare( URLManager::class ),
			new Guard(),
			$this->csrf,
			Settings::instance( $storage )
		);
	}

	public function test_the_payment_secret_endpoint_returns_the_provider_secret() : void {
		$purchase = $this->purchase( $this->browser_hash );
		$purchase->set_provider_id( TestSecretProvider::get_id() )->set_provider_reference( 'ref-123' )->save();

		$response = $this->secret_actions()->payment_secret( $this->secret_request( $purchase->get_checkout_id() ) );

		$this->assertSame( 200, $response->get_status_code() );

		$body = $response->get_body();
		$body = is_string( $body ) ? json_decode( $body, true ) : $body;
		$this->assertSame( 'cs_secret_ref-123', $body['client_secret'] ?? null );
	}

	public function test_the_payment_secret_endpoint_is_refused_for_another_browser() : void {
		$purchase = $this->purchase( str_repeat( 'a', 64 ) );

		$response = $this->secret_actions()->payment_secret( $this->secret_request( $purchase->get_checkout_id() ) );

		$this->assertSame( 404, $response->get_status_code() );
	}
}

/**
 * A minimal on-site provider that can issue a client secret.
 */
final class TestSecretProvider implements OnsiteProviderInterface, ClientSecretProviderInterface {

	public static function get_id() : string {
		return 'testsecret';
	}

	public static function get_name() : string {
		return 'Test Secret';
	}

	public function get_settings_schema() : array {
		return [];
	}

	public function set_settings( array $settings ) : void {}

	public function get_icon() : ?URL {
		return null;
	}

	public function get_description() : string {
		return '';
	}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		return [];
	}

	public function is_ready() : bool {
		return true;
	}

	public function get_currencies() : array {
		return [];
	}

	public function supports_recurring() : bool {
		return false;
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		return PaymentStep::redirect( 'https://example.test/pay' );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		return PaymentResult::pending();
	}

	public function client_secret( string $provider_reference ) : string|Exception {
		return 'cs_secret_' . $provider_reference;
	}
}
