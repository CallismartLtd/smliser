<?php
/**
 * SalesService against a real (SQLite, in memory) purchase ledger.
 *
 * Licenses are issued and changed by a LicensingService mock; everything
 * else (purchases, their history, tiers and offers) is stored.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use Callismart\Background\Queue\JobQueue;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\DBPrism\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Events\EventDispatcher;
use SmartLicenseServer\Events\Monetization\SaleProcessed;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicensingService;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\OnsiteProviderInterface;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\Receipts;
use SmartLicenseServer\Monetization\Sales\SalesService;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Monetization\TierOffer;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * An on-site provider the tests steer through its static properties.
 */
final class TestPayProvider implements OnsiteProviderInterface, SubscriptionProviderInterface {
	public static ?PaymentResult $result      = null;
	public static bool $recurring             = true;
	public static array $currencies           = [];
	public static array $cancelled            = [];
	public static int $starts                 = 0;

	public static function get_id() : string {
		return 'testpay';
	}

	public static function get_name() : string {
		return 'Test Pay';
	}

	public function get_settings_schema() : array {
		return [];
	}

	public function set_settings( array $settings ) : void {}

	public function get_icon() : ?URL {
		return null;
	}

	public function get_description() : string {
		return 'Cards & wallets';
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
		return self::$currencies;
	}

	public function supports_recurring() : bool {
		return self::$recurring;
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		self::$starts++;

		return PaymentStep::redirect( 'https://pay.example.test/' . $request->checkout_id, 'ref-' . $request->checkout_id );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		return self::$result ?? PaymentResult::pending();
	}

	public function cancel_subscription( string $subscription_reference ) : true|Exception {
		self::$cancelled[] = $subscription_reference;

		return true;
	}
}

#[RunTestsInSeparateProcesses]
#[AllowMockObjectsWithoutExpectations]
final class SalesServiceTest extends TestCase {

	private const BROWSER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	private Database $db;

	/** @var LicensingService&\PHPUnit\Framework\MockObject\MockObject */
	private LicensingService $licensing;

	/** @var list<SaleProcessed> */
	private array $fired = [];

	/** @var list<array{0: PricingTier, 1: string, 2: string, 3: string, 4: string}> */
	private array $issued = [];

	private int $next_license = 100;

	protected function setUp() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';

		SchemaRegistry::instance()->set_prefix( 'sales_' );
		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->create_tables( TableName::PRICING_TIERS, TableName::TIER_OFFERS, TableName::PURCHASES, TableName::PURCHASE_EVENTS, TableName::LICENSES );
		DataStore::set_database( $this->db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'sales-test' ) );

		$settings = $this->createStub( SettingsStorageInterface::class );
		$settings->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		$container = new Container();
		$container->set( Settings::class, Settings::instance( $settings ) );
		$container->set( JobQueue::class, $this->createStub( JobQueue::class ) );
		$container->set( TestPayProvider::class, new TestPayProvider() );
		MonetizationRegistry::instance( $container )->add( TestPayProvider::class );

		EventDispatcher::instance( $container )->listen( SaleProcessed::class, function ( SaleProcessed $event ) : void {
			$this->fired[] = $event;
		} );

		$this->licensing = $this->createMock( LicensingService::class );
		$this->licensing->method( 'issue' )->willReturnCallback( function ( PricingTier $tier, string $email, string $name = '', string $provider = '', string $reference = '' ) : License {
			$this->issued[] = [ $tier, $email, $name, $provider, $reference ];
			$id             = $this->next_license++;
			$this->db->insert( 'sales_licenses', [
				'id'             => $id,
				'tier_id'        => $tier->get_id(),
				'provider_id'    => $provider,
				'external_ref'   => $reference,
				'licensee_email' => $email,
				'license_key'    => 'KEY-' . $id,
				'service_id'     => 'svc-' . $id,
				'created_at'     => '2026-01-01 00:00:00',
				'updated_at'     => '2026-01-01 00:00:00',
			] );
			$license = License::get_by_id( $id );
			$this->assertNotNull( $license, 'The test license was not stored.' );

			return $license;
		} );
	}

	/**
	 * Create tables from their registered schemas.
	 */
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

	private function service() : SalesService {
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_id' )->willReturn( 5 );
		$app->method( 'get_name' )->willReturn( 'Premium App' );

		$receipts = $this->createStub( Receipts::class );

		// The app and its monetization are outside this ledger: every stored tier is sellable.
		return new class( MonetizationRegistry::instance(), $this->licensing, $receipts, new SalesUrls( new URLManager( $adapter ) ), $this->createStub( JobQueue::class ), $app ) extends SalesService {
			public function __construct( $providers, $licensing, $receipts, $urls, $queue, private AbstractHostedApp $app ) {
				parent::__construct( $providers, $licensing, $receipts, $urls, $queue );
			}

			public array $emails = [];

			protected function email( Purchase $purchase, string $event, array $extra = [] ) : void {
				$this->emails[] = $event;
			}

			public function get_sellable_tier( int $tier_id, bool $paid_only = false ) : array|Exception {
				$tier = PricingTier::get_by_id( $tier_id );

				if ( null === $tier || ( $paid_only && ! $tier->is_for_sale() ) ) {
					return new Exception( 'tier_not_found', 'Not sold.', [ 'status' => 404 ] );
				}

				return [ 'tier' => $tier, 'app' => $this->app ];
			}
		};
	}

	private function tier( bool $recurring = false, bool $free = false ) : PricingTier {
		$tier = ( new PricingTier() )
			->set_monetization_id( 1 )
			->set_name( $free ? 'Trial' : 'Annual' )
			->set_term( PricingTier::TERM_YEAR, 1 )
			->set_max_sites( 2 )
			->set_pricing( $free ? PricingTier::PRICING_FREE : PricingTier::PRICING_PAID, $free ? [] : [ new Price( 4900, 'USD' ), new Price( 2500000, 'NGN' ) ] )
			->set_recurring( $recurring );

		if ( ! $free ) {
			$tier->set_offers( [ new TierOffer( TestPayProvider::get_id(), [] ) ] );
		}

		$this->assertTrue( $tier->save() );

		return PricingTier::get_by_id( $tier->get_id() );
	}

	private function start( PricingTier $tier, string $currency = 'USD' ) : Purchase {
		$started = $this->service()->start( $tier, TestPayProvider::get_id(), $currency, null, 'Ada Buyer', 'ada@example.test', self::BROWSER );
		$this->assertIsArray( $started, $started instanceof Exception ? $started->get_error_message() : '' );

		return $started['purchase'];
	}

	/**
	 * @return list<string>
	 */
	private function history( Purchase $purchase ) : array {
		return array_map( static fn ( PurchaseEvent $e ) : string => $e->get_event_type(), PurchaseEvent::get_for_purchase( $purchase->get_id() ) );
	}

	public function test_start_quotes_the_tier_price_and_asks_the_provider_for_a_step() : void {
		$started = $this->service()->start( $this->tier(), 'testpay', 'ngn', null, 'Ada Buyer', 'ada@example.test', self::BROWSER );

		$this->assertIsArray( $started );
		$purchase = Purchase::get_by_checkout_id( $started['purchase']->get_checkout_id() );
		$this->assertSame( Purchase::STATUS_STARTED, $purchase->get_status() );
		$this->assertSame( 2500000, $purchase->get_amount_minor() );
		$this->assertSame( 'NGN', $purchase->get_currency() );
		$this->assertSame( 'ref-' . $purchase->get_checkout_id(), $purchase->get_provider_reference() );
		$this->assertSame( PaymentStep::REDIRECT, $started['step']->type );
		$this->assertTrue( $purchase->is_bound_to_browser( self::BROWSER ) );
		$this->assertFalse( $purchase->is_bound_to_browser( str_repeat( 'b', 64 ) ) );
	}

	public function test_start_refuses_unknown_providers_currencies_and_unbound_guests() : void {
		$tier = $this->tier();

		$this->assertSame( 'provider_unavailable', $this->service()->start( $tier, 'nope', 'USD', null, 'Ada', 'ada@example.test', self::BROWSER )->get_error_code() );
		$this->assertSame( 'currency_unavailable', $this->service()->start( $tier, 'testpay', 'EUR', null, 'Ada', 'ada@example.test', self::BROWSER )->get_error_code() );
		$this->assertSame( 'invalid_email', $this->service()->start( $tier, 'testpay', 'USD', null, 'Ada', 'not-an-email', self::BROWSER )->get_error_code() );
		$this->assertSame( 'checkout_browser_missing', $this->service()->start( $tier, 'testpay', 'USD', null, 'Ada', 'ada@example.test', '' )->get_error_code() );

		TestPayProvider::$currencies = [ 'USD' ];
		$this->assertSame( 'currency_unavailable', $this->service()->start( $tier, 'testpay', 'NGN', null, 'Ada', 'ada@example.test', self::BROWSER )->get_error_code() );
	}

	public function test_recurring_is_quoted_only_when_the_tier_and_provider_both_allow_it() : void {
		$this->assertTrue( $this->start( $this->tier( true ) )->is_recurring() );
		$this->assertFalse( $this->start( $this->tier( false ) )->is_recurring() );

		TestPayProvider::$recurring = false;
		$this->assertFalse( $this->start( $this->tier( true ) )->is_recurring() );
	}

	public function test_a_verified_payment_issues_one_license_from_the_quoted_terms() : void {
		$tier     = $this->tier();
		$purchase = $this->start( $tier );

		// The owner changes the tier after the buyer was quoted.
		$tier->set_term( PricingTier::TERM_MONTH, 1 )->set_max_sites( 9 )->save();

		TestPayProvider::$result = PaymentResult::paid( 'pay_1', 4900, 'USD' );
		$done = $this->service()->verify( $purchase );

		$this->assertInstanceOf( Purchase::class, $done );
		$this->assertSame( Purchase::STATUS_COMPLETED, $done->get_status() );
		$this->assertSame( 100, $done->get_license_id() );
		$this->assertCount( 1, $this->issued );
		[ $template, $email, $name, $provider, $reference ] = $this->issued[0];
		$this->assertSame( PricingTier::TERM_YEAR, $template->get_term_unit() );
		$this->assertSame( 2, $template->get_max_sites() );
		$this->assertSame( [ 'ada@example.test', 'Ada Buyer', 'testpay', $purchase->get_checkout_id() ], [ $email, $name, $provider, $reference ] );
		$this->assertSame( [ SaleProcessed::ISSUED ], array_map( static fn ( SaleProcessed $e ) : string => $e->outcome, $this->fired ) );

		// Checking again, or the webhook arriving later, changes nothing.
		$this->service()->verify( $done );
		$this->service()->apply_result( $done, PaymentResult::paid( 'pay_1', 4900, 'USD' ), 'evt_1' );
		$this->assertCount( 1, $this->issued );
		$this->assertCount( 1, $this->fired );
	}

	public function test_a_payment_that_differs_from_the_quote_stays_pending_for_review() : void {
		$purchase = $this->start( $this->tier() );

		$result = $this->service()->apply_result( $purchase, PaymentResult::paid( 'pay_1', 100, 'USD' ) );

		$this->assertSame( Purchase::STATUS_PENDING, $result->get_status() );
		$this->assertContains( PurchaseEvent::AMOUNT_MISMATCH, $this->history( $purchase ) );
		$this->assertSame( [], $this->issued );

		// Recording the same mismatch twice keeps one entry.
		$this->service()->apply_result( $purchase, PaymentResult::paid( 'pay_1', 100, 'USD' ) );
		$this->assertCount( 1, array_keys( $this->history( $purchase ), PurchaseEvent::AMOUNT_MISMATCH, true ) );
	}

	public function test_one_payment_reference_cannot_complete_two_purchases() : void {
		$tier  = $this->tier();
		$first = $this->start( $tier );
		$other = $this->start( $tier );

		$this->service()->apply_result( $first, PaymentResult::paid( 'pay_same', 4900, 'USD' ) );
		$second = $this->service()->apply_result( $other, PaymentResult::paid( 'pay_same', 4900, 'USD' ) );

		$this->assertInstanceOf( Exception::class, $second );
		$this->assertSame( 'reference_in_use', $second->get_error_code() );
		$this->assertCount( 1, $this->issued );
	}

	public function test_failed_and_pending_results_only_change_open_purchases() : void {
		$purchase = $this->start( $this->tier() );

		$this->assertSame( Purchase::STATUS_PENDING, $this->service()->apply_result( $purchase, PaymentResult::pending() )->get_status() );
		$this->assertSame( Purchase::STATUS_FAILED, $this->service()->apply_result( $purchase, PaymentResult::failed( 'Declined' ) )->get_status() );

		// A late payment of a failed purchase is still honored.
		$late = $this->service()->apply_result( Purchase::get_by_id( $purchase->get_id() ), PaymentResult::paid( 'pay_late', 4900, 'USD' ) );
		$this->assertSame( Purchase::STATUS_COMPLETED, $late->get_status() );
		$this->assertSame( Purchase::STATUS_COMPLETED, $this->service()->apply_result( $late, PaymentResult::failed() )->get_status() );
	}

	public function test_webhook_events_are_applied_once_by_their_id() : void {
		$purchase = $this->start( $this->tier() );
		$events   = [ PaymentEvent::paid( $purchase->get_checkout_id(), 'pay_1', 4900, 'USD', event_id: 'evt_1' ) ];

		$this->assertSame( [ 'applied' => 1, 'skipped' => 0, 'failed' => 0, 'retry' => false ], $this->service()->apply_events( new TestPayProvider(), $events ) );
		$this->assertSame( [ 'applied' => 0, 'skipped' => 1, 'failed' => 0, 'retry' => false ], $this->service()->apply_events( new TestPayProvider(), $events ) );
		$this->assertCount( 1, $this->issued );

		$unknown = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::paid( 'missing', 'pay_2', 1, 'USD', event_id: 'evt_2' ) ] );
		$this->assertSame( 1, $unknown['failed'] );
		$this->assertFalse( $unknown['retry'] );
	}

	public function test_subscription_renewals_extend_the_license_and_refunds_revoke_it() : void {
		$purchase = $this->start( $this->tier( true ) );
		$this->service()->apply_result( $purchase, PaymentResult::paid( 'pay_1', 4900, 'USD', 'sub_1' ) );

		$this->licensing->expects( $this->once() )->method( 'renew' )->willReturn( true );
		$this->licensing->expects( $this->once() )->method( 'set_status' )
			->with( $this->anything(), License::STATUS_REVOKED, $this->anything() )->willReturn( true );

		// The first charge is the purchase itself; it is not a renewal.
		$first = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::renewed( 'sub_1', 'pay_1', 4900, 'USD', 'evt_r0' ) ] );
		$this->assertSame( 1, $first['skipped'] );

		$renewed = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::renewed( 'sub_1', 'pay_2', 4900, 'USD', 'evt_r1' ) ] );
		$this->assertSame( 1, $renewed['applied'] );

		// A renewal charging less than the quote is not applied.
		$short = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::renewed( 'sub_1', 'pay_3', 10, 'USD', 'evt_r2' ) ] );
		$this->assertSame( 1, $short['failed'] );

		// Refunding the renewal's payment revokes the license.
		$refund = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::refunded( 'pay_2', 'evt_x' ) ] );
		$this->assertSame( 1, $refund['applied'] );
		$this->assertContains( SaleProcessed::REVOKED, array_map( static fn ( SaleProcessed $e ) : string => $e->outcome, $this->fired ) );
	}

	public function test_a_renewal_before_the_first_payment_is_retried() : void {
		$this->start( $this->tier( true ) );

		$early = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::renewed( 'sub_unknown', 'pay_2', 4900, 'USD', 'evt_1' ) ] );

		$this->assertSame( 1, $early['failed'] );
	}

	public function test_automatic_renewal_can_be_stopped_once() : void {
		$purchase = $this->start( $this->tier( true ) );
		$this->service()->apply_result( $purchase, PaymentResult::paid( 'pay_1', 4900, 'USD', 'sub_1' ) );
		$license = License::get_by_id( 100 );

		$state = $this->service()->get_renewal_state( $license );
		$this->assertTrue( $state['automatic'] );
		$this->assertTrue( $state['can_stop'] );

		$this->assertTrue( $this->service()->stop_renewal( $license ) );
		$this->assertSame( [ 'sub_1' ], TestPayProvider::$cancelled );
		$this->assertFalse( $this->service()->get_renewal_state( $license )['automatic'] );
		$this->assertInstanceOf( Exception::class, $this->service()->stop_renewal( $license ) );

		// The platform's own cancellation notice is not recorded twice.
		$again = $this->service()->apply_events( new TestPayProvider(), [ PaymentEvent::cancelled( 'sub_1', 'evt_c' ) ] );
		$this->assertSame( 1, $again['skipped'] );
	}

	public function test_a_reviewer_confirms_with_evidence_or_rejects_with_a_reason() : void {
		$tier = $this->tier();
		$one  = $this->start( $tier );
		$two  = $this->start( $tier );

		$this->assertSame( 'missing_evidence', $this->service()->confirm( $one, 1, ' ' )->get_error_code() );
		$confirmed = $this->service()->confirm( $one, 1, 'Seen in the bank statement' );
		$this->assertSame( Purchase::STATUS_COMPLETED, $confirmed->get_status() );
		$this->assertSame( 'Seen in the bank statement', $confirmed->get_review_note() );
		$this->assertSame( 'purchase_decided', $this->service()->confirm( $confirmed, 1, 'Again' )->get_error_code() );

		// The provider's payment arriving after the confirmation links to the same license.
		$this->service()->apply_result( $confirmed, PaymentResult::paid( 'pay_1', 4900, 'USD' ) );
		$this->assertCount( 1, $this->issued );
		$this->assertSame( 'pay_1', Purchase::get_by_id( $one->get_id() )->get_provider_reference() );

		$this->assertSame( 'missing_reason', $this->service()->reject( $two, 1, '' )->get_error_code() );
		$this->assertSame( Purchase::STATUS_REJECTED, $this->service()->reject( $two, 1, 'No payment found' )->get_status() );
		$this->assertSame( 'purchase_decided', $this->service()->reject( Purchase::get_by_id( $two->get_id() ), 1, 'Again' )->get_error_code() );
	}

	public function test_buyers_cancel_only_unpaid_but_any_purchase_can_be_deleted() : void {
		$tier = $this->tier();
		$open = $this->start( $tier );
		$paid = $this->start( $tier );
		$completed = $this->service()->apply_result( $paid, PaymentResult::paid( 'pay_1', 4900, 'USD' ) );
		$this->assertInstanceOf( Purchase::class, $completed );
		$license_id = $completed->get_license_id();
		$this->assertGreaterThan( 0, $license_id, 'the completed purchase issued a license' );

		// A buyer can cancel only an unpaid purchase.
		$this->assertSame( Purchase::STATUS_CANCELLED, $this->service()->cancel( $open )->get_status() );
		$this->assertSame( 'purchase_not_cancellable', $this->service()->cancel( $completed )->get_error_code() );

		// An admin may delete any purchase, cancelled or completed.
		$this->assertTrue( $this->service()->delete( Purchase::get_by_id( $open->get_id() ) ) );
		$this->assertNull( Purchase::get_by_id( $open->get_id() ) );

		$this->assertTrue( $this->service()->delete( Purchase::get_by_id( $completed->get_id() ) ) );
		$this->assertNull( Purchase::get_by_id( $completed->get_id() ) );

		// Deleting the purchase keeps the license it issued, and it keeps working.
		$this->assertNotNull( License::get_by_id( $license_id ) );
	}

	public function test_a_free_tier_gives_each_verified_account_one_license() : void {
		$tier     = $this->tier( false, true );
		$verified = $this->createStub( User::class );
		$verified->method( 'get_id' )->willReturn( 7 );
		$verified->method( 'get_email' )->willReturn( 'ada@example.test' );
		$verified->method( 'get_display_name' )->willReturn( 'Ada' );
		$verified->method( 'is_email_verified' )->willReturn( true );
		$unverified = $this->createStub( User::class );
		$unverified->method( 'get_id' )->willReturn( 8 );
		$unverified->method( 'is_email_verified' )->willReturn( false );

		$this->assertSame( 'email_not_verified', $this->service()->claim_free( $tier, $unverified )->get_error_code() );
		$this->assertInstanceOf( License::class, $this->service()->claim_free( $tier, $verified ) );
		$this->assertSame( [ SalesService::FREE, sprintf( 'tier-%d-user-7', $tier->get_id() ) ], [ $this->issued[0][3], $this->issued[0][4] ] );
		$this->assertSame( 'already_claimed', $this->service()->claim_free( $tier, $verified )->get_error_code() );
		$this->assertSame( 'not_free', $this->service()->claim_free( $this->tier(), $verified )->get_error_code() );
	}
}
