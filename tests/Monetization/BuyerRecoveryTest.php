<?php
/**
 * Buyer purchase recovery tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Monetization;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\Cache\Cache;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\ActionHandlers\PurchaseActions;
use SmartLicenseServer\Monetization\ActionHandlers\CheckoutActions;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\FileSystem\Adapters\FileSystemAdapterInterface;
use SmartLicenseServer\Schema\Migrations\CreatePurchaseLedger;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;

final class BuyerRecoveryTest extends TestCase {
	#[RunInSeparateProcess]
	public function test_guest_and_user_can_submit_new_manual_requests_after_withdrawing() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', getcwd() . '/' );
		defined( 'SMLISER_PRIVATE_DIR' ) || define( 'SMLISER_PRIVATE_DIR', getcwd() . '/unused-private/' );
		defined( 'SMLISER_UPLOAD_TMP_PREFIX' ) || define( 'SMLISER_UPLOAD_TMP_PREFIX', 'smliser_tmp_' );
		defined( 'SMLISER_DIR_PERMISSION' ) || define( 'SMLISER_DIR_PERMISSION', 0755 );
		defined( 'SMLISER_FILE_PERMISSION' ) || define( 'SMLISER_FILE_PERMISSION', 0644 );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'recovery_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( "INSERT INTO recovery_pricing_tiers VALUES (1, 0, 'Annual')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$adapter = $this->createStub( FileSystemAdapterInterface::class );
		foreach ( [ 'exists', 'is_dir', 'move', 'chmod' ] as $method ) {
			$adapter->method( $method )->willReturn( true );
		}
		$fs = FileSystem::instance( $adapter );
		$tier = ( new PricingTier() )->set_id( 1 )->set_name( 'Annual' )->set_provider( 'local', [ 'price' => '10' ] );
		$service = new class( $tier, $fs ) extends PurchaseRequestService {
			public function __construct( private PricingTier $tier, FileSystem $fs ) {
				$this->fs = $fs;
			}
			public function get_purchasable_tier( int $tier_id ) : PricingTier|Exception {
				return $this->tier;
			}
			protected function check_receipt( ?UploadedFile $receipt ) : ?Exception {
				return null;
			}
			protected function email( PurchaseRequest $request, string $event, array $extra = [] ) : void {}
		};
		$receipt = static fn () : UploadedFile => UploadedFile::from_array( [
			'name' => 'receipt.jpg', 'type' => 'image/jpeg', 'tmp_name' => getcwd() . '/smliser_tmp_fake',
			'error' => UPLOAD_ERR_OK, 'size' => 100,
		], fs: $fs );
		$hash = str_repeat( 'a', 64 );
		$guest = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'manual' )->set_provider_id( 'local' )
			->set_buyer_email( 'guest@example.test' )->set_purchase_status( Purchase::STATUS_PENDING );
		$guest->save();
		PurchaseEvent::record( $guest, 'checkout_browser_binding', body: $hash );
		$guest_stale = Purchase::get_by_id( $guest->get_id() );
		$this->assertInstanceOf( Purchase::class, $service->cancel_by_browser( $guest->get_id(), 1, $hash ) );
		$this->assertFalse( Purchase::get_by_id( $guest->get_id() )->can_approve() );
		$this->assertSame( 409, $service->approve( $guest_stale, 7 )->get_error_data()['status'] );
		$guest_retry = $service->submit( 1, [ 'buyer_name' => 'Guest', 'buyer_email' => 'guest@example.test' ], $receipt(), null, '', $hash );
		$this->assertInstanceOf( PurchaseRequest::class, $guest_retry, $guest_retry instanceof Exception ? $guest_retry->get_error_message() : '' );
		$this->assertTrue( $guest_retry->is_pending() );

		$user = ( new User() )->set_id( 7 )->set_email( 'buyer@example.test' );
		$previous = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'manual' )->set_provider_id( 'local' )
			->set_user_id( 7 )->set_buyer_email( 'buyer@example.test' )->set_purchase_status( Purchase::STATUS_PENDING );
		$previous->save();
		$stale = Purchase::get_by_id( $previous->get_id() );
		$this->assertInstanceOf( Purchase::class, $service->cancel_by_buyer( $previous->get_id(), $user ) );
		$this->assertFalse( Purchase::get_by_id( $previous->get_id() )->can_approve() );
		$this->assertSame( 409, $service->approve( $stale, 7 )->get_error_data()['status'] );
		$user_retry = $service->submit( 1, [ 'buyer_name' => 'Buyer' ], $receipt(), $user, '' );
		$this->assertInstanceOf( PurchaseRequest::class, $user_retry, $user_retry instanceof Exception ? $user_retry->get_error_message() : '' );
		$this->assertTrue( $user_retry->is_pending() );
		$this->assertSame( $guest_retry->get_id(), Purchase::unresolved_for_browser( 1, $hash )?->get_id() );
		$this->assertSame( $user_retry->get_id(), Purchase::unresolved_for_user( 1, 7 )?->get_id() );
		$guest_retry->set_purchase_status( Purchase::STATUS_REJECTED )->save();
		$user_retry->set_purchase_status( Purchase::STATUS_REJECTED )->save();
		$this->assertSame( $guest_retry->get_id(), Purchase::unresolved_for_browser( 1, $hash )?->get_id() );
		$this->assertSame( $user_retry->get_id(), Purchase::unresolved_for_user( 1, 7 )?->get_id() );
		$provider_guest = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'provider' )->set_provider_id( 'example' )->set_purchase_status( Purchase::STATUS_CANCELLED );
		$provider_guest->save();
		PurchaseEvent::record( $provider_guest, 'checkout_browser_binding', body: $hash );
		$provider_user = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'provider' )->set_provider_id( 'example' )->set_user_id( 7 )->set_purchase_status( Purchase::STATUS_CANCELLED );
		$provider_user->save();
		$this->assertSame( $provider_guest->get_id(), Purchase::unresolved_for_browser( 1, $hash )?->get_id() );
		$this->assertSame( $provider_user->get_id(), Purchase::unresolved_for_user( 1, 7 )?->get_id() );
		$provider_guest->set_purchase_status( Purchase::STATUS_REJECTED )->save();
		$this->assertSame( $provider_guest->get_id(), Purchase::unresolved_for_browser( 1, $hash )?->get_id() );
	}

	#[RunInSeparateProcess]
	public function test_guest_withdrawal_waits_for_an_in_progress_approval() : void {
		if ( ! extension_loaded( 'sqlite3' ) || ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3 and proc_open.' );
		}
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		$root = dirname( __DIR__, 2 );
		$path = $root . '/.guest-withdrawal-race-' . bin2hex( random_bytes( 8 ) ) . '.sqlite';
		$db = null;
		$process = null;
		$pipes = [];
		try {
			SchemaRegistry::instance()->set_prefix( 'recovery_' );
			$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => $path ] ) ) );
			$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
			$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
			$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
			$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
			( new CreatePurchaseLedger( $db ) )->up();
			DataStore::set_database( $db );
			$purchase = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'manual' )->set_provider_id( 'local' )->set_purchase_status( Purchase::STATUS_PENDING );
			$purchase->save();
			PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: str_repeat( 'a', 64 ) );
			$child_code = <<<'PHP'
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/src/Utils/functions/database-functions.php';
\SmartLicenseServer\Schema\SchemaRegistry::instance()->set_prefix('recovery_');
$db = new \Callismart\DBPrism\Database(new \Callismart\DBPrism\Adapters\SqliteAdapter(new \Callismart\DBPrism\DBConfigDTO(['driver' => 'sqlite', 'dbname' => $argv[2]])));
\SmartLicenseServer\Core\DataStore::set_database($db);
$service = (new \ReflectionClass(\SmartLicenseServer\Monetization\PurchaseRequestService::class))->newInstanceWithoutConstructor();
echo "ready\n"; flush();
$result = $service->cancel_by_browser(1, 1, str_repeat('a', 64));
echo $result instanceof \SmartLicenseServer\Exceptions\Exception ? $result->get_error_data()['status'] . "\n" : "withdrawn\n";
PHP;
			$finished_early = false;
			Purchase::transactional( function () use ( $root, $path, $child_code, &$process, &$pipes, &$finished_early ) : void {
				$current = Purchase::get_by_id_for_update( 1 );
				$process = proc_open( [ PHP_BINARY, '-r', $child_code, $root, $path ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, $root );
				$this->assertIsResource( $process );
				$this->assertSame( "ready\n", fgets( $pipes[1] ) );
				$read = [ $pipes[1] ];
				$write = null;
				$except = null;
				$finished_early = 1 === stream_select( $read, $write, $except, 0, 300000 );
				$current->set_review( Purchase::STATUS_APPROVED, 7, '', 10 )->save();
			} );
			$output = stream_get_contents( $pipes[1] );
			$error = stream_get_contents( $pipes[2] );
			foreach ( $pipes as $pipe ) fclose( $pipe );
			$pipes = [];
			$exit = proc_close( $process );
			$process = null;
			$this->assertFalse( $finished_early, 'Withdrawal must wait for the review transaction.' );
			$this->assertSame( 0, $exit, $error );
			$this->assertSame( "409\n", $output );
			$this->assertSame( Purchase::STATUS_APPROVED, Purchase::get_by_id( 1 )?->get_status() );
		} finally {
			foreach ( $pipes as $pipe ) fclose( $pipe );
			if ( is_resource( $process ) ) proc_close( $process );
			$db?->close();
			foreach ( [ $path, $path . '-wal', $path . '-shm', $path . '-journal' ] as $file ) {
				if ( is_file( $file ) ) unlink( $file );
			}
		}
	}

	#[RunInSeparateProcess]
	public function test_guest_withdrawal_requires_csrf_and_the_bound_cookie() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'recovery_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'recovery-test' ) );
		$_COOKIE = [];
		$csrf = new CSRF( 'test-secret', 'test-salt', new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false ), false, 'test-csrf' );
		$browser_hash = hash( 'sha256', $csrf->token( 'checkout-browser' ) );
		$cookie = $_COOKIE['test-csrf'];
		$purchase = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'manual' )->set_provider_id( 'local' )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $browser_hash );
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/' . ltrim( $path, '/' ) ) );
		$urls = new URLManager( $adapter );
		$service = ( new \ReflectionClass( PurchaseRequestService::class ) )->newInstanceWithoutConstructor();
		$actions = new PurchaseActions( $service, new Guard(), $csrf, $urls );
		$middleware = new CSRFMiddleware( $csrf, $urls );
		$assets = ( new \ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		$assets->register_script( View::FORMS_SCRIPT, new URL( 'https://example.test/forms.js' ) );
		$assets->register_script( 'modal', new URL( 'https://example.test/modal.js' ) );
		$assets->register_style( 'modal', new URL( 'https://example.test/modal.css' ) );
		View::use_assets( static fn () : AssetsManager => $assets );
		$checkout_reflection = new \ReflectionClass( CheckoutActions::class );
		$checkout = $checkout_reflection->newInstanceWithoutConstructor();
		$checkout_reflection->getProperty( 'guard' )->setValue( $checkout, new Guard() );
		$checkout_reflection->getProperty( 'csrf' )->setValue( $checkout, $csrf );
		$checkout_reflection->getProperty( 'urlmanager' )->setValue( $checkout, $urls );
		$get = ( new Request( [], [], 'GET', '/checkout/1' ) )->set_route_param( 'tier_id', 1 );
		$recovery = $checkout->begin( $get );
		$this->assertInstanceOf( View::class, $recovery, 'A deleted tier does not prevent withdrawal.' );
		$this->assertSame( 409, $recovery->get_status_code() );
		$this->assertSame( 'https://example.test/checkout/1/withdraw', $recovery->get( 'manual_recovery' )['withdraw_url'] );
		$_POST = [ 'purchase_id' => $purchase->get_id() ];
		$request = static function ( string $token, string $site = 'same-origin' ) : Request {
			return ( new Request( [], [ 'Sec-Fetch-Site' => $site, 'X-CSRF-Token' => $token ], 'POST', '/checkout/1/withdraw' ) )->set_route_param( 'tier_id', 1 );
		};
		$next = static fn ( Request $request ) => $actions->withdraw( $request );
		$this->assertSame( 403, $middleware->handle( $request( '' ), $next )->get_status_code() );
		$this->assertSame( 403, $middleware->handle( $request( $csrf->token(), 'cross-site' ), $next )->get_status_code() );
		$_COOKIE['test-csrf'] = str_repeat( 'f', 64 );
		$this->assertSame( 404, $middleware->handle( $request( $csrf->token() ), $next )->get_status_code() );
		$this->assertIsArray( $checkout->begin( $get ), 'An unrelated browser cannot recover the request.' );
		$this->assertSame( Purchase::STATUS_PENDING, Purchase::get_by_id( $purchase->get_id() )?->get_status() );
		$_COOKIE['test-csrf'] = $cookie;
		$response = $middleware->handle( $request( $csrf->token() ), $next );
		$this->assertSame( 200, $response->get_status_code() );
		$this->assertStringContainsString( 'does not cancel or refund', $response->get_body()['message'] );
		$this->assertSame( Purchase::STATUS_CANCELLED, Purchase::get_by_id( $purchase->get_id() )?->get_status() );
		$after = $checkout->begin( $get );
		$this->assertInstanceOf( View::class, $after );
		$this->assertSame( 'Request withdrawn', $after->get( 'manual_recovery' )['status'] );
		$this->assertSame( '', $after->get( 'manual_recovery' )['withdraw_url'] );
		$_POST = [];
	}

	#[RunInSeparateProcess]
	public function test_guest_withdrawal_checks_binding_method_status_and_approval_interleavings() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'recovery_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$service = ( new \ReflectionClass( PurchaseRequestService::class ) )->newInstanceWithoutConstructor();
		$hash = str_repeat( 'a', 64 );
		$make = static function ( string $method, string $status, bool $bind = true ) use ( $hash ) : Purchase {
			$purchase = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( $method )
				->set_provider_id( 'manual' === $method ? 'local' : 'flutterwave' )->set_purchase_status( $status );
			$purchase->save();
			if ( $bind ) {
				PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $hash );
			}
			return $purchase;
		};
		$pending = $make( 'manual', Purchase::STATUS_PENDING );
		$stale = Purchase::get_by_id( $pending->get_id() );
		$this->assertSame( 404, $service->cancel_by_browser( $pending->get_id(), 1, str_repeat( 'b', 64 ) )->get_error_data()['status'] );
		$this->assertSame( 404, $service->cancel_by_browser( $pending->get_id(), 1, '' )->get_error_data()['status'] );
		$this->assertSame( 404, $service->cancel_by_browser( $pending->get_id(), 2, $hash )->get_error_data()['status'] );
		$unbound = $make( 'manual', Purchase::STATUS_PENDING, false );
		$this->assertSame( 404, $service->cancel_by_browser( $unbound->get_id(), 1, $hash )->get_error_data()['status'] );
		$provider = $make( 'provider', Purchase::STATUS_PENDING );
		$this->assertSame( 409, $service->cancel_by_browser( $provider->get_id(), 1, $hash )->get_error_data()['status'] );
		$this->assertInstanceOf( Purchase::class, $service->cancel_by_browser( $pending->get_id(), 1, $hash ) );
		$this->assertSame( Purchase::STATUS_CANCELLED, Purchase::get_by_id( $pending->get_id() )?->get_status() );
		$this->assertSame( 409, $service->approve( $stale, 7 )->get_error_data()['status'], 'A stale reviewer cannot approve a withdrawn request.' );
		$this->assertSame( $provider->get_id(), Purchase::unresolved_for_browser( 1, $hash )?->get_id(), 'An unresolved provider attempt still blocks retries.' );

		$approved = $make( 'manual', Purchase::STATUS_PENDING );
		$approved->set_review( Purchase::STATUS_APPROVED, 7, '', 10 )->save();
		$this->assertSame( 409, $service->cancel_by_browser( $approved->get_id(), 1, $hash )->get_error_data()['status'], 'Approval wins before withdrawal reads the locked row.' );
		$this->assertSame( Purchase::STATUS_APPROVED, Purchase::get_by_id( $approved->get_id() )?->get_status() );

		$linked = $make( 'manual', Purchase::STATUS_PENDING );
		$linked->set_user_id( 7 )->save();
		$this->assertSame( 404, $service->cancel_by_browser( $linked->get_id(), 1, $hash )->get_error_data()['status'] );
		$rollback = $make( 'manual', Purchase::STATUS_PENDING );
		$db->exec( "CREATE TRIGGER reject_guest_withdrawal BEFORE INSERT ON recovery_purchase_events BEGIN SELECT RAISE(FAIL, 'event failure'); END" );
		$this->assertSame( 500, $service->cancel_by_browser( $rollback->get_id(), 1, $hash )->get_error_data()['status'] );
		$db->exec( 'DROP TRIGGER reject_guest_withdrawal' );
		$this->assertSame( Purchase::STATUS_PENDING, Purchase::get_by_id( $rollback->get_id() )?->get_status() );
	}

	#[RunInSeparateProcess]
	public function test_buyer_withdrawal_checks_ownership_state_and_rolls_back() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'recovery_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO recovery_purchases (id,purchase_method,provider_id,tier_id,user_id,buyer_email,status,created_at,updated_at) VALUES (1,'manual','local',1,7,'buyer@example.test','pending','2026-01-01','2026-01-01'),(2,'manual','local',1,NULL,'buyer@example.test','pending','2026-01-01','2026-01-01'),(3,'provider','example',1,7,'buyer@example.test','pending','2026-01-01','2026-01-01'),(4,'manual','local',1,8,'buyer@example.test','pending','2026-01-01','2026-01-01')" );
		$service = ( new \ReflectionClass( PurchaseRequestService::class ) )->newInstanceWithoutConstructor();
		$user = ( new User() )->set_id( 7 )->set_email( 'buyer@example.test' );
		$this->assertSame( 404, $service->cancel_by_buyer( 2, $user )->get_error_data()['status'] );
		$this->assertSame( 404, $service->cancel_by_buyer( 4, $user )->get_error_data()['status'] );
		$this->assertInstanceOf( Purchase::class, $service->cancel_by_buyer( 3, $user ) );
		$this->assertSame( Purchase::STATUS_CANCELLED, Purchase::get_by_id_for_update( 3 )?->get_status() );
		$this->assertSame( 409, $service->cancel_by_buyer( 3, $user )->get_error_data()['status'] );
		$user->set_email_verified_at( new DateTimeImmutable() );
		$this->assertInstanceOf( Purchase::class, $service->cancel_by_buyer( 2, $user ) );
		$this->assertSame( Purchase::STATUS_CANCELLED, Purchase::get_by_id_for_update( 2 )?->get_status() );
		$this->assertSame( 409, $service->cancel_by_buyer( 2, $user )->get_error_data()['status'] );
		$db->exec( "CREATE TRIGGER reject_cancel_event BEFORE INSERT ON recovery_purchase_events BEGIN SELECT RAISE(FAIL, 'event failure'); END" );
		$this->assertInstanceOf( Exception::class, $service->cancel_by_buyer( 1, $user ) );
		$db->exec( 'DROP TRIGGER reject_cancel_event' );
		$this->assertSame( Purchase::STATUS_PENDING, Purchase::get_by_id_for_update( 1 )?->get_status() );
		$this->assertInstanceOf( Purchase::class, $service->cancel_by_buyer( 1, $user ) );
		$this->assertSame( 3, Purchase::unresolved_for_user( 1, 7, 'buyer@example.test' )?->get_id(), 'An unresolved provider attempt still blocks retries.' );
	}

	#[RunInSeparateProcess]
	public function test_browser_binding_is_scoped_to_purchase_and_survives_fulfillment() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'recovery_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$purchase = ( new Purchase() )->set_tier_id( 1 )->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )->set_purchase_status( Purchase::STATUS_FULFILLED );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: str_repeat( 'a', 64 ) );
		PurchaseEvent::record( $purchase, 'checkout_provider_reference', body: 'smliser-original' );
		$this->assertTrue( $purchase->is_bound_to_browser( str_repeat( 'a', 64 ) ) );
		$this->assertFalse( $purchase->is_bound_to_browser( str_repeat( 'b', 64 ) ) );
		$this->assertFalse( $purchase->is_bound_to_browser( '' ) );
		$this->assertTrue( $purchase->is_bound_to_provider_reference( 'smliser-original' ) );
		$this->assertFalse( $purchase->is_bound_to_provider_reference( 'smliser-other' ) );
		$manual = ( new Purchase() )->set_tier_id( 2 )->set_purchase_method( 'manual' )->set_provider_id( 'local' )->set_purchase_status( Purchase::STATUS_CANCELLED );
		$manual->save();
		PurchaseEvent::record( $manual, 'checkout_browser_binding', body: str_repeat( 'a', 64 ) );
		$this->assertNull( Purchase::unresolved_for_browser( 2, str_repeat( 'a', 64 ) ) );
		$manual->set_purchase_status( Purchase::STATUS_APPROVED )->save();
		$this->assertNull( Purchase::unresolved_for_browser( 2, str_repeat( 'a', 64 ) ) );
		$this->assertSame( $manual->get_id(), Purchase::latest_manual_for_browser( 2, str_repeat( 'a', 64 ) )?->get_id() );
		$this->assertNull( Purchase::latest_manual_for_browser( 2, str_repeat( 'b', 64 ) ) );
		$this->assertNull( Purchase::latest_manual_for_browser( 3, str_repeat( 'a', 64 ) ) );
		$manual->set_user_id( 7 )->save();
		$this->assertNull( Purchase::latest_manual_for_browser( 2, str_repeat( 'a', 64 ) ) );
	}

	#[RunInSeparateProcess]
	public function test_flutterwave_recovery_rejects_foreign_browser_wrong_reference_and_refund() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		require_once dirname( __DIR__, 2 ) . '/sample-extensions/flutterwave/src/FlutterwaveProvider.php';
		require_once dirname( __DIR__, 2 ) . '/sample-extensions/flutterwave/src/FlutterwaveCheckoutActions.php';
		SchemaRegistry::instance()->set_prefix( 'recovery_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE recovery_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE recovery_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE recovery_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$_COOKIE = [];
		$csrf = new CSRF( 'test-secret', 'test-salt', new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false ), false, 'test-csrf' );
		$hash = hash( 'sha256', $csrf->token( 'checkout-browser' ) );
		$cookie = $_COOKIE['test-csrf'];
		$id = str_repeat( 'a', 32 );
		$ref = 'smliser-' . str_repeat( 'b', 40 );
		$purchase = ( new Purchase() )->set_checkout_id( $id )->set_tier_id( 1 )->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $hash );
		PurchaseEvent::record( $purchase, 'checkout_provider_reference', body: $ref );
		$reflection = new \ReflectionClass( \SmliserFlutterwave\FlutterwaveCheckoutActions::class );
		$actions = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'guard' )->setValue( $actions, new Guard() );
		$reflection->getProperty( 'csrf' )->setValue( $actions, $csrf );
		$request = new class extends Request {
			public array $payload = [];
			public function __construct() {}
			public function json( ?string $key = null, mixed $default = null ) : mixed {
				return null === $key ? $this->payload : ( $this->payload[ $key ] ?? $default );
			}
		};
		$request->payload = [ 'transaction_id' => 123, 'tx_ref' => 'smliser-' . str_repeat( 'c', 40 ), 'checkout_id' => $id ];
		$this->assertSame( 404, $actions->complete( $request )->get_status_code() );
		$request->payload['tx_ref'] = $ref;
		$_COOKIE['test-csrf'] = str_repeat( 'f', 64 );
		$this->assertSame( 404, $actions->complete( $request )->get_status_code() );
		$_COOKIE['test-csrf'] = $cookie;
		$refund = Purchase::get_by_checkout_id( $id );
		$refund->set_purchase_status( Purchase::STATUS_REFUNDED )->save();
		$this->assertSame( 404, $actions->complete( $request )->get_status_code() );
	}
}
