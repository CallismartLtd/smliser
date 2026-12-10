<?php

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Admin;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\Cache\Cache;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Http\HttpAdapterInterface;
use Callismart\Http\HttpClient;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Admin\ActionHandlers\PurchaseReview;
use SmartLicenseServer\Admin\ContentHandlers\LicensePage;
use SmartLicenseServer\Admin\AdminAreas;
use SmartLicenseServer\Analytics\RepositoryAnalytics;
use SmartLicenseServer\Assets\AssetsManager;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\LicensingService;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseDeletion;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Providers\RecoverableHostedCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Exceptions\Exception as SmliserException;
use SmartLicenseServer\Events\Monetization\SaleProcessed;
use SmartLicenseServer\FileSystem\Adapters\FileSystemAdapterInterface;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\Schema\Migrations\CreatePurchaseLedger;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\CSRF\CSRF;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Security\SecurityLogger;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Templates\TemplateLocator;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Exceptions\Exception as ProviderException;

final class PurchaseReviewTest extends TestCase {
	#[RunInSeparateProcess]
	public function test_listing_renders_bulk_actions_without_row_cancellation() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/html-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		$settings = $this->createStub( SettingsStorageInterface::class );
		$settings->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		Settings::instance( $settings );

		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin' ) );
		$urlmanager = new URLManager( $adapter );
		$page_handler = new class {
			public function get_menu_args( Request $request ) : array {
				return [ 'breadcrumbs' => [ [ 'label' => 'Purchase Requests' ] ], 'actions' => [] ];
			}
		};
		$prototype = new class extends PurchaseRequest {
			public function get_tier() : ?PricingTier {
				return null;
			}
		};
		$purchase_requests = [
			$prototype::from_array( [ 'id' => 1, 'purchase_method' => 'provider', 'provider_id' => 'example', 'status' => 'pending' ] ),
			$prototype::from_array( [ 'id' => 2, 'purchase_method' => 'manual', 'provider_id' => 'local', 'status' => 'pending' ] ),
		];
		$request = new Request();
		$method = 'all';
		$method_counts = [ 'manual' => 1, 'provider' => 1 ];
		$pagination = [ 'total' => 0 ];
		$delete_url = 'https://example.test/delete';
		$bulk_url = 'https://example.test/bulk';
		$status_url = 'https://example.test/status';
		$can_reconcile = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-requests.php';
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'Cancel locally', $html );
		$this->assertStringContainsString( 'name="bulk_action"', $html );
		$this->assertStringContainsString( 'action="https://example.test/bulk"', $html );
		$this->assertStringContainsString( 'smliser-log-filters', $html );
		$this->assertStringContainsString( 'smliser-filter-btn--active', $html );

		$purchase_requests = [];
		$method_counts = [ 'manual' => 0, 'provider' => 0 ];
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-requests.php';
		$empty_html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Cancel locally', $empty_html );
		$this->assertStringContainsString( 'No purchases yet', $empty_html );

		$can_reconcile = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-requests.php';
		$admin_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Deleted Purchase Reconciliation', $admin_html );
		$this->assertLessThan( strpos( $admin_html, 'purchase-filters-title' ), strpos( $admin_html, 'Deleted Purchase Reconciliation' ) );
		$this->assertStringNotContainsString( 'Deleted Purchase Reconciliation', $empty_html );

		$show_retry_guards = true;
		$guard_page = 1;
		$reconcile_url = 'https://example.test/reconcile';
		$retry_guards = [
			'items' => [ [
				'id' => 5, 'version' => str_repeat( 'a', 64 ), 'legacy' => true, 'tier_id' => 1, 'kind' => 'browser',
				'cases' => [ [ 'purchase_id' => 4, 'tier_id' => 1, 'method' => 'provider', 'status' => 'pending', 'provider' => '<script>', 'checkout' => 'checkout-1' ] ],
			] ],
			'has_more' => false,
		];
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-requests.php';
		$reconcile_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Legacy block:', $reconcile_html );
		$this->assertStringContainsString( 'name="legacy_attest"', $reconcile_html );
		$this->assertStringContainsString( 'payment can still settle', $reconcile_html );
		$this->assertStringContainsString( 'This page lists retry blocks for deleted purchases', $reconcile_html );
		$this->assertStringContainsString( 'Deleted purchase #4', $reconcile_html );
		$this->assertStringContainsString( 'Clear this retry block', $reconcile_html );
		$this->assertStringNotContainsString( 'purchase-filters-title', $reconcile_html );
		$this->assertStringContainsString( '&lt;script&gt;', $reconcile_html );
		$this->assertStringNotContainsString( '<script>', $reconcile_html );
	}

	#[RunInSeparateProcess]
	public function test_purchase_overview_keeps_provider_and_manual_controls() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/html-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		$settings = $this->createStub( SettingsStorageInterface::class );
		$settings->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		Settings::instance( $settings );
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin' ) );
		$urlmanager = new URLManager( $adapter );
		$page_handler = new class {
			public function get_menu_args( Request $request ) : array {
				return [ 'breadcrumbs' => [], 'actions' => [] ];
			}

		};
		$request = new Request();
		$request_id = 1;
		$tier = null;
		$app = null;
		$receipt_url = '';
		$receipt_size = 0;
		$receipt_pages = [];
		$receipt_retention = 0;
		$notes = [];
		$events = [];
		$authors = [];
		$actions = [
			'status' => 'https://example.test/status',
			'approve' => 'https://example.test/approve',
			'provider_confirm' => 'https://example.test/provider-confirm',
			'reject' => 'https://example.test/reject',
			'delete' => 'https://example.test/delete',
			'note' => 'https://example.test/note',
		];

		$can_provider_verify = true;
		$purchase = PurchaseRequest::from_array( [ 'id' => 1, 'purchase_method' => 'provider', 'checkout_id' => 'checkout-1', 'status' => 'pending', 'buyer_name' => '<buyer>' ] );
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-request.php';
		$provider = (string) ob_get_clean();
		$this->assertStringContainsString( 'smliser-app-overview_grid', $provider );
		$this->assertStringContainsString( 'action="https://example.test/status"', $provider );
		$this->assertStringContainsString( 'action="https://example.test/provider-confirm"', $provider );
		$this->assertStringContainsString( 'No transaction ID needs to be entered.', $provider );
		$this->assertStringNotContainsString( 'name="transaction_id"', $provider );
		$this->assertStringNotContainsString( 'name="evidence"', $provider );
		$this->assertStringContainsString( 'Cancel locally', $provider );
		$this->assertStringContainsString( 'action="https://example.test/delete"', $provider );

		$can_provider_verify = false;
		$this->assertStringNotContainsString( 'action="https://example.test/approve"', $provider );
		$this->assertStringContainsString( '&lt;buyer&gt;', $provider );

		$purchase = PurchaseRequest::from_array( [ 'id' => 2, 'purchase_method' => 'manual', 'status' => 'pending' ] );
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-request.php';
		$manual = (string) ob_get_clean();
		$this->assertStringContainsString( 'action="https://example.test/approve"', $manual );
		$this->assertStringContainsString( 'href="#purchase-decision"', $manual );
		$this->assertStringContainsString( 'id="purchase-decision"', $manual );
		$this->assertStringContainsString( 'action="https://example.test/reject"', $manual );
		$this->assertStringContainsString( 'action="https://example.test/delete"', $manual );
		$this->assertStringNotContainsString( 'action="https://example.test/status"', $manual );
	}

	#[RunInSeparateProcess]
	public function test_local_status_changes_are_restricted_and_atomic() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		SchemaRegistry::instance()->set_prefix( 'admin_test_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE admin_test_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE admin_test_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE admin_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE admin_test_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO admin_test_purchases (id, purchase_method, provider_id, tier_id, buyer_email, status, license_id, checkout_id, created_at, updated_at) VALUES (1, 'provider', 'example', 1, 'buyer@example.test', 'pending', NULL, 'checkout-1', '2026-01-01', '2026-01-01'), (2, 'manual', 'local', 1, 'buyer@example.test', 'pending', NULL, NULL, '2026-01-01', '2026-01-01'), (3, 'provider', 'example', 1, 'buyer@example.test', 'fulfilled', 10, NULL, '2026-01-01', '2026-01-01')" );

		$guard = new Guard();
		$guard->set_principal( new Principal( ( new User() )->set_id( 7 ), ( new Role() )->set_slug( 'system_admin' ) ) );
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin' ) );
		$review = new PurchaseReview(
			$this->createStub( PurchaseRequestService::class ),
			new URLManager( $urls ),
			$guard,
			( new \ReflectionClass( SecurityLogger::class ) )->newInstanceWithoutConstructor()
		);
		$call = static fn ( int $id, string $status ) => $review->handle_status( new Request( [ 'request_id' => $id, 'status' => $status ] ) );

		$this->assertSame( 400, $call( 1, 'fulfilled' )->get_status_code() );
		$this->assertSame( 409, $call( 2, 'cancelled' )->get_status_code() );
		$this->assertSame( 409, $call( 3, 'failed' )->get_status_code() );
		$this->assertSame( 400, $review->handle_bulk( new Request( [ 'bulk_action' => 'fulfilled', 'ids' => [ 1 ] ] ) )->get_status_code() );
		$this->assertSame( 400, $review->handle_bulk( new Request( [ 'bulk_action' => 'failed' ] ) )->get_status_code() );
		$this->assertSame( 404, $review->handle_bulk( new Request( [ 'bulk_action' => 'failed', 'ids' => [ 999 ] ] ) )->get_status_code() );
		$bulk = $review->handle_bulk( new Request( [ 'bulk_action' => 'failed', 'ids' => [ 1, 2 ] ] ) );
		$this->assertSame( 409, $bulk->get_status_code() );
		$this->assertStringContainsString( 'Updated 1 purchases.', $bulk->get_body()['message'] );
		$this->assertSame( 'failed', Purchase::get_by_id( 1 )?->get_status() );
		$this->assertSame( 'pending', Purchase::get_by_id( 2 )?->get_status() );
		Purchase::get_by_id( 1 )->set_purchase_status( 'pending' )->save();
		$db->exec( "CREATE TRIGGER reject_admin_event BEFORE INSERT ON admin_test_purchase_events BEGIN SELECT RAISE(FAIL, 'event failure'); END" );
		$this->assertSame( 500, $call( 1, 'cancelled' )->get_status_code() );
		$this->assertSame( 'pending', $db->get_var( 'SELECT status FROM admin_test_purchases WHERE id = 1', [] ) );
		$db->exec( 'DROP TRIGGER reject_admin_event' );
		$this->assertSame( 200, $call( 1, 'cancelled' )->get_status_code() );
		$this->assertSame( 'cancelled', $db->get_var( 'SELECT status FROM admin_test_purchases WHERE id = 1', [] ) );
		$this->assertSame( 7, (int) $db->get_var( "SELECT author_id FROM admin_test_purchase_events WHERE event_type = 'admin_status_changed'", [] ) );

		$sale = SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test', event_id: 'sale-1', checkout_id: 'checkout-1' );
		$result = ( new PurchaseLedger() )->record_sale( $sale, ( new License() )->set_id( 11 ), Purchase::STATUS_FULFILLED );
		$this->assertInstanceOf( Purchase::class, $result );
		$this->assertSame( 'fulfilled', $db->get_var( 'SELECT status FROM admin_test_purchases WHERE id = 1', [] ) );

		$guard->set_principal( new Principal( ( new User() )->set_id( 8 ), ( new Role() )->set_slug( 'resource_owner' )->set_capabilities( [ 'monetization.license.issue' ] ) ) );
		$this->assertSame( 403, $call( 1, 'cancelled' )->get_status_code() );
	}

	#[RunInSeparateProcess]
	public function test_provider_deletion_preserves_license_and_rejects_replays() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		defined( 'SMLISER_LOGS_DIR' ) || define( 'SMLISER_LOGS_DIR', 'logs/' );
		SchemaRegistry::instance()->set_prefix( 'delete_test_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE delete_test_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE delete_test_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE delete_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE delete_test_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT)' );
		$db->exec( 'CREATE TABLE delete_test_license_meta (id INTEGER PRIMARY KEY, license_id INTEGER, meta_key TEXT, meta_value TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO delete_test_licenses VALUES (10, 1, 'example', 'order-1')" );
		$db->exec( "INSERT INTO delete_test_purchases (id, purchase_method, provider_id, provider_reference, checkout_id, tier_id, buyer_email, status, license_id, created_at, updated_at) VALUES (1, 'provider', 'example', 'order-1', 'checkout-1', 1, 'buyer@example.test', 'fulfilled', 10, '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO delete_test_purchase_events (purchase_id, provider_id, provider_event_id, event_type, body, created_at) VALUES (1, 'example', 'event-1', 'sale_purchased', 'private note', '2026-01-01')" );
		$db->exec( "INSERT INTO delete_test_purchase_events (purchase_id, provider_id, event_type, body, created_at) VALUES (1, 'example', 'sale_reference', 'alternate-order-ref', '2026-01-01')" );

		$db->exec( "CREATE TRIGGER reject_guard BEFORE INSERT ON delete_test_purchase_events WHEN NEW.event_type = 'deleted_purchase_guard' BEGIN SELECT RAISE(FAIL, 'guard failure'); END" );
		try {
			PurchaseRequest::get_by_id( 1 )->delete();
			$this->fail( 'Deleting without a replay guard must fail.' );
		} catch ( \SmartLicenseServer\Exceptions\DatabaseException $e ) {
			$this->assertSame( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM delete_test_purchases WHERE id = 1', [] ) );
			$this->assertSame( 2, (int) $db->get_var( 'SELECT COUNT(*) FROM delete_test_purchase_events WHERE purchase_id = 1', [] ) );
		}
		$db->exec( 'DROP TRIGGER reject_guard' );
		$guard = new Guard();
		$guard->set_principal( new Principal( ( new User() )->set_id( 7 ), ( new Role() )->set_slug( 'system_admin' ) ) );
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin' ) );
		$fs = $this->createMock( FileSystemAdapterInterface::class );
		$fs->method( 'is_dir' )->willReturn( true );
		$fs->method( 'exists' )->willReturn( false );
		$fs->expects( $this->once() )->method( 'put_contents' )
			->with( $this->anything(), $this->callback( static fn ( string $log ) : bool => str_contains( $log, 'purchase_deleted' ) && str_contains( $log, '"actor_id":7' ) && str_contains( $log, '"license_id":10' ) ) )
			->willReturn( true );
		$service = $this->createStub( PurchaseRequestService::class );
		$service->method( 'delete' )->willReturnCallback( static fn ( PurchaseRequest $purchase ) : bool => $purchase->delete() );
		$review = new PurchaseReview( $service, new URLManager( $urls ), $guard, new SecurityLogger( FileSystem::instance( $fs ) ) );
		$this->assertSame( 200, $review->handle_delete( new Request( [ 'request_id' => 1 ] ) )->get_status_code() );
		$this->assertSame( 0, (int) $db->get_var( 'SELECT COUNT(*) FROM delete_test_purchases', [] ) );
		$this->assertSame( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM delete_test_licenses WHERE id = 10', [] ) );
		$this->assertSame( 0, (int) $db->get_var( "SELECT COUNT(*) FROM delete_test_purchase_events WHERE body = 'private note'", [] ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', '', 'alternate-order-ref' ) );

		$licensing = $this->createMock( LicensingService::class );
		$licensing->expects( $this->never() )->method( 'issue' );
		$license = ( new License() )->set_id( 10 )->set_tier_id( 1 );
		$licensing->method( 'find_by_reference' )->willReturnCallback( static fn ( string $provider, string $reference ) => 'example' === $provider && 'order-1' === $reference ? $license : null );
		$licensing->expects( $this->exactly( 2 ) )->method( 'extend' )->willReturn( true );
		$licensing->expects( $this->once() )->method( 'set_status' )->with( $license, License::STATUS_REVOKED )->willReturn( true );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			protected function persist( License $license ) : true|SmliserException {
				return true;
			}

			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};
		$events = [
			SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test', event_id: 'event-1', checkout_id: 'checkout-1' ),
			SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test' ),
			SaleEvent::purchased( 'example', 'different-reference', 1, 'buyer@example.test', event_id: 'event-1' ),
		];
		foreach ( $events as $event ) {
			$result = $fulfillment->process( $event );
			$this->assertInstanceOf( SmliserException::class, $result );
			$this->assertSame( 404, $result->get_error_data()['status'] );
			$this->assertInstanceOf( SmliserException::class, ( new PurchaseLedger() )->record_sale( $event, null, Purchase::STATUS_FULFILLED ) );
		}
		$renewal = SaleEvent::renewed( 'example', 'order-1', new \DateTimeImmutable( '2030-01-01' ), 'renew-1', 'checkout-1' );
		$renewed = $fulfillment->process( $renewal );
		$this->assertIsArray( $renewed, $renewed instanceof SmliserException ? $renewed->get_error_code() . ': ' . $renewed->get_error_message() : '' );
		$this->assertSame( SaleProcessed::RENEWED, $renewed['outcome'] );
		$this->assertSame( 'unchanged', $fulfillment->process( $renewal )['outcome'] );
		$renewal_without_checkout = SaleEvent::renewed( 'example', 'order-1', new \DateTimeImmutable( '2031-01-01' ), 'renew-2' );
		$this->assertSame( SaleProcessed::RENEWED, $fulfillment->process( $renewal_without_checkout )['outcome'] );
		$refund = SaleEvent::refunded( 'example', 'order-1', 'refund-1', 'checkout-1' );
		$this->assertSame( SaleProcessed::REVOKED, $fulfillment->process( $refund )['outcome'] );
		$this->assertSame( 'unchanged', $fulfillment->process( $refund )['outcome'] );
		$wrong_reference = SaleEvent::refunded( 'example', 'other-order', 'other-event', 'checkout-1' );
		$this->assertInstanceOf( SmliserException::class, $fulfillment->process( $wrong_reference ) );
		$this->assertSame( 0, (int) $db->get_var( 'SELECT COUNT(*) FROM delete_test_purchases', [] ) );
	}

	#[RunInSeparateProcess]
	public function test_deleting_unresolved_purchases_keeps_retry_guards() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'retry_test_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE retry_test_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE retry_test_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE retry_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE retry_test_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO retry_test_pricing_tiers VALUES (1, 1, 'Tier')" );
		$db->exec( "INSERT INTO retry_test_purchases (id, purchase_method, provider_id, provider_reference, checkout_id, tier_id, user_id, buyer_email, status, created_at, updated_at) VALUES (1, 'provider', 'example', 'order-1', 'checkout-1', 1, 7, 'buyer@example.test', 'pending', '2026-01-01', '2026-01-01'), (2, 'manual', 'local', NULL, NULL, 1, 8, 'other@example.test', 'pending', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO retry_test_purchases (id, purchase_method, provider_id, checkout_id, tier_id, user_id, status, created_at, updated_at) VALUES (4, 'provider', 'example', 'checkout-4', 1, 10, 'failed', '2026-01-01', '2026-01-01'), (5, 'provider', 'example', 'checkout-5', 1, 11, 'cancelled', '2026-01-01', '2026-01-01'), (6, 'provider', 'example', 'checkout-6', 1, 12, 'expired', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO retry_test_purchases (id, purchase_method, provider_id, tier_id, user_id, status, created_at, updated_at) VALUES (7, 'manual', 'local', 1, 13, 'cancelled', '2026-01-01', '2026-01-01'), (8, 'manual', 'local', 1, 14, 'rejected', '2026-01-01', '2026-01-01'), (10, 'manual', 'local', 1, 20, 'cancelled', '2026-01-01', '2026-01-01'), (11, 'manual', 'local', 1, 21, 'cancelled', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO retry_test_purchases (id, purchase_method, provider_id, checkout_id, tier_id, user_id, status, created_at, updated_at) VALUES (12, 'provider', 'example', 'checkout-12', 1, 21, 'pending', '2026-01-01', '2026-01-01')" );
		$browser = str_repeat( 'a', 64 );
		$withdrawn_browser = str_repeat( 'b', 64 );
		$db->exec( "INSERT INTO retry_test_purchases (id, purchase_method, provider_id, checkout_id, tier_id, buyer_email, status, created_at, updated_at) VALUES (3, 'provider', 'example', 'checkout-3', 1, 'guest@example.test', 'processing', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO retry_test_purchases (id, purchase_method, provider_id, tier_id, buyer_email, status, created_at, updated_at) VALUES (9, 'manual', 'local', 1, 'withdrawn@example.test', 'cancelled', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO retry_test_purchase_events (purchase_id, event_type, body, created_at) VALUES (3, 'checkout_browser_binding', '$browser', '2026-01-01')" );
		$db->exec( "INSERT INTO retry_test_purchase_events (purchase_id, event_type, body, created_at) VALUES (9, 'checkout_browser_binding', '$withdrawn_browser', '2026-01-01')" );
		PurchaseDeletion::record_retry_guard( 'user', 1, '20' );
		$this->assertNotNull( Purchase::unresolved_for_user( 1, 7 ) );
		$this->assertNotNull( Purchase::unresolved_for_user( 1, 8 ) );
		$this->assertNotNull( Purchase::unresolved_for_browser( 1, $browser ) );

		$db->exec( "CREATE TRIGGER reject_retry_guard BEFORE INSERT ON retry_test_purchase_events WHEN NEW.provider_id = 'smliser-retry-guard' BEGIN SELECT RAISE(FAIL, 'guard failure'); END" );
		try {
			PurchaseRequest::get_by_id( 1 )->delete();
			$this->fail( 'An unresolved purchase must not be deleted without its retry guard.' );
		} catch ( \SmartLicenseServer\Exceptions\DatabaseException $e ) {
			$this->assertNotNull( Purchase::get_by_id( 1 ) );
		}
		$db->exec( 'DROP TRIGGER reject_retry_guard' );

		foreach ( [ 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12 ] as $id ) {
			$this->assertTrue( PurchaseRequest::get_by_id( $id )->delete() );
		}
		$this->assertNull( Purchase::unresolved_for_user( 1, 7 ) );
		$this->assertNull( Purchase::unresolved_for_user( 1, 8 ) );
		$this->assertNull( Purchase::unresolved_for_browser( 1, $browser ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', 'checkout-1', 'order-1' ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', 'checkout-3' ) );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 7, '', '' ) );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 8, '', '' ) );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 0, '', $browser ) );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 9, 'guest@example.test', '' ) );
		foreach ( [ 10, 11, 12, 14, 20, 21 ] as $user_id ) {
			$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, $user_id, '', '' ) );
		}
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 13, '', '' ) );
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 0, '', $withdrawn_browser ) );
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 9, 'withdrawn@example.test', '' ) );
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 2, 7, '', '' ) );

		// Previously written guards must continue to block retries as well.
		PurchaseDeletion::record( 'smliser-retry-guard', 'retry-email', '1:buyer@example.test' );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 9, 'buyer@example.test', '' ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', 'checkout-1' ) );
		$no_issue = $this->createMock( LicensingService::class );
		$no_issue->expects( $this->never() )->method( 'issue' );
		$replayed = ( new SaleFulfillment( $no_issue, purchases: new PurchaseLedger() ) )->process(
			SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test', checkout_id: 'checkout-1' )
		);
		$this->assertInstanceOf( SmliserException::class, $replayed );
		$this->assertSame( 404, $replayed->get_error_data()['status'] );

		$tier = ( new PricingTier() )->set_id( 1 )->set_name( 'Tier' );
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_id' )->willReturn( 1 );
		$app->method( 'get_name' )->willReturn( 'App' );
		$ledger = new PurchaseLedger();
		$buyer = new CheckoutRequest( $tier, $app, 'example', 'buyer@example.test', '', '', '', 'checkout-new-user', 7, email_verified: true );
		$guest = new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'checkout-new-guest', browser_hash: $browser );
		$this->assertInstanceOf( SmliserException::class, $ledger->start_checkout( $buyer ) );
		$this->assertInstanceOf( SmliserException::class, $ledger->start_checkout( $guest ) );
	}

	#[RunInSeparateProcess]
	public function test_retry_reconciliation_requires_attestation_and_preserves_replay_guards() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		defined( 'SMLISER_LOGS_DIR' ) || define( 'SMLISER_LOGS_DIR', 'logs/' );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		SchemaRegistry::instance()->set_prefix( 'reconcile_test_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE reconcile_test_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE reconcile_test_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE reconcile_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE reconcile_test_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO reconcile_test_pricing_tiers VALUES (1, 1, 'Tier')" );
		$db->exec( "INSERT INTO reconcile_test_licenses VALUES (10, 1, 'example')" );
		$db->exec( "INSERT INTO reconcile_test_purchases (id, purchase_method, provider_id, provider_reference, checkout_id, tier_id, user_id, buyer_email, status, created_at, updated_at) VALUES (1, 'provider', 'example', 'reference-1', 'checkout-1', 1, 7, 'buyer@example.test', 'pending', '2026-01-01', '2026-01-01'), (2, 'provider', 'example', 'reference-2', 'checkout-2', 1, 7, 'buyer@example.test', 'cancelled', '2026-01-01', '2026-01-01'), (3, 'provider', 'example', 'reference-3', 'checkout-3', 1, NULL, 'guest@example.test', 'processing', '2026-01-01', '2026-01-01')" );
		$browser = str_repeat( 'a', 64 );
		$db->exec( "INSERT INTO reconcile_test_purchase_events (purchase_id, event_type, body, created_at) VALUES (3, 'checkout_browser_binding', '$browser', '2026-01-01')" );
		$db->exec( "INSERT INTO reconcile_test_purchase_events (purchase_id, event_type, body, created_at) VALUES (1, 'checkout_provider_reference', 'original-transaction-1', '2026-01-01')" );
		$this->assertTrue( PurchaseRequest::get_by_id( 1 )->delete() );
		$initial = PurchaseDeletion::retry_guards()['items'][0];
		$this->assertFalse( $initial['legacy'] );
		$this->assertSame( 'reference-1', $initial['cases'][0]['reference'] );
		$this->assertSame( [ 'original-transaction-1' ], $initial['cases'][0]['checkout_references'] );
		$this->assertTrue( PurchaseRequest::get_by_id( 2 )->delete() );
		$this->assertTrue( PurchaseRequest::get_by_id( 3 )->delete() );
		$current = PurchaseDeletion::retry_guards()['items'][0];
		$this->assertCount( 2, $current['cases'] );
		$this->assertNotSame( $initial['version'], $current['version'] );
		$this->assertTrue( PurchaseDeletion::retry_guards( 1, 1 )['has_more'] );
		$this->assertNotSame( $current['id'], PurchaseDeletion::retry_guards( 2, 1 )['items'][0]['id'] );

		$guard = new Guard();
		$guard->set_principal( new Principal( ( new User() )->set_id( 7 ), ( new Role() )->set_slug( 'system_admin' ) ) );
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin' ) );
		$urls->method( 'url' )->willReturn( new URL( 'https://example.test/' ) );
		$review = new PurchaseReview( $this->createStub( PurchaseRequestService::class ), new URLManager( $urls ), $guard, new SecurityLogger( FileSystem::instance( $this->createStub( FileSystemAdapterInterface::class ) ) ) );
		$this->assertSame( 'admin.licenses', AdminAreas::action_capability( 'purchase-request-reconcile-retry' ) );
		$submit = static fn ( array $data ) => $review->handle_retry_reconcile( new Request( $data ) );
		$form = [ 'guard_id' => $current['id'], 'version' => $current['version'], 'attest' => 'yes', 'evidence' => 'Provider confirmed both refunded.' ];
		$this->assertSame( 409, $submit( array_merge( $form, [ 'version' => $initial['version'] ] ) )->get_status_code() );
		$this->assertSame( 400, $submit( array_merge( $form, [ 'attest' => '' ] ) )->get_status_code() );
		$this->assertSame( 400, $submit( array_merge( $form, [ 'evidence' => 'short' ] ) )->get_status_code() );
		$guard->set_principal( new Principal( ( new User() )->set_id( 8 ), ( new Role() )->set_slug( 'resource_owner' )->set_capabilities( [ 'monetization.license.issue' ] ) ) );
		$this->assertSame( 403, $submit( $form )->get_status_code() );
		$guard->set_principal( new Principal( ( new User() )->set_id( 8 ), ( new Role() )->set_slug( 'custom' )->set_capabilities( [ 'admin.access', 'admin.licenses', 'admin.all_owners' ] ) ) );
		$this->assertSame( 403, $submit( $form )->get_status_code() );
		$guard->set_principal( new Principal( ( new User() )->set_id( 8 ), ( new Role() )->set_slug( 'custom' )->set_capabilities( [ 'admin.access', 'admin.licenses', 'monetization.license.issue' ] ) ) );
		$this->assertSame( 403, $submit( $form )->get_status_code() );
		$guard->set_principal( new Principal( ( new User() )->set_id( 7 ), ( new Role() )->set_slug( 'system_admin' ) ) );
		$_COOKIE = [];
		$csrf = new CSRF( 'test-secret', 'test-salt', new SessionManager( 'test-secret', 'test-salt', 'test-session', secure: false ), false, 'reconcile-csrf' );
		$token = $csrf->token();
		$middleware = new CSRFMiddleware( $csrf, new URLManager( $urls ) );
		$csrf_request = static fn ( string $value ) => new Request( $form, [ 'Content-Type' => 'application/json', 'X-CSRF-Token' => $value, 'Origin' => 'https://example.test' ], 'POST', '/admin/json/purchase-request-reconcile-retry' );
		$next = static fn ( Request $request ) => $review->handle_retry_reconcile( $request );
		$this->assertSame( 403, $middleware->handle( $csrf_request( 'invalid' ), $next )->get_status_code() );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 7, '', '' ) );
		$db->exec( "CREATE TRIGGER reject_audit BEFORE INSERT ON reconcile_test_purchase_events WHEN NEW.event_type = 'retry_guard_cleared' BEGIN SELECT RAISE(FAIL, 'audit failure'); END" );
		$this->assertSame( 500, $submit( $form )->get_status_code() );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 7, '', '' ) );
		$db->exec( 'DROP TRIGGER reject_audit' );
		$this->assertSame( 200, $middleware->handle( $csrf_request( $token ), $next )->get_status_code() );
		$this->assertSame( 404, $submit( $form )->get_status_code() );
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 7, '', '' ) );
		$this->assertSame( 7, (int) $db->get_var( "SELECT author_id FROM reconcile_test_purchase_events WHERE event_type = 'retry_guard_cleared'", [] ) );
		$this->assertSame( 'Provider confirmed both refunded.', $db->get_var( "SELECT body FROM reconcile_test_purchase_events WHERE event_type = 'retry_guard_cleared'", [] ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', 'checkout-1', 'reference-1' ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', '', 'original-transaction-1' ) );
		$this->assertSame( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM reconcile_test_licenses WHERE id = 10', [] ) );

		$guest = PurchaseDeletion::retry_guards()['items'];
		$this->assertCount( 2, $guest );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 0, '', $browser ) );
		foreach ( $guest as $index => $item ) {
			$this->assertSame( 200, $submit( array_merge( $form, [ 'guard_id' => $item['id'], 'version' => $item['version'] ] ) )->get_status_code() );
			if ( 0 === $index ) {
				$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 0, '', $browser ) );
			}
		}
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 0, '', $browser ) );
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 9, 'guest@example.test', '' ) );
		$this->assertTrue( PurchaseDeletion::matches( 'example', 'checkout-3', 'reference-3' ) );

		PurchaseDeletion::record( 'smliser-retry-guard', 'retry-user', '1:22' );
		PurchaseDeletion::record_retry_guard( 'user', 1, '22', [
			'purchase_id' => 23, 'tier_id' => 1, 'method' => 'provider', 'status' => 'pending',
			'provider' => 'example', 'checkout' => 'checkout-23', 'reference' => '', 'payment_reference' => '', 'checkout_references' => [],
		] );
		$legacy = PurchaseDeletion::retry_guards()['items'][0];
		$this->assertTrue( $legacy['legacy'] );
		$legacy_form = array_merge( $form, [ 'guard_id' => $legacy['id'], 'version' => $legacy['version'] ] );
		$this->assertSame( 400, $submit( $legacy_form )->get_status_code() );
		$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 22, '', '' ) );
		$this->assertSame( 200, $submit( array_merge( $legacy_form, [ 'legacy_attest' => 'yes' ] ) )->get_status_code() );
		$this->assertFalse( PurchaseDeletion::buyer_retry_blocked( 1, 22, '', '' ) );
	}

	#[RunInSeparateProcess]
	public function test_retry_reconciliation_waits_for_new_deletion_and_rejects_stale_attestation() : void {
		if ( ! extension_loaded( 'sqlite3' ) || ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3 and proc_open.' );
		}
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		$root = dirname( __DIR__, 2 );
		$path = $root . '/.retry-race-' . bin2hex( random_bytes( 8 ) ) . '.sqlite';
		$process = null;
		$pipes = [];
		$db = null;
		try {
			SchemaRegistry::instance()->set_prefix( 'guard_race_' );
			$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => $path ] ) ) );
			$db->exec( 'CREATE TABLE guard_race_apps (id INTEGER PRIMARY KEY, name TEXT)' );
			$db->exec( 'CREATE TABLE guard_race_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
			$db->exec( 'CREATE TABLE guard_race_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
			$db->exec( 'CREATE TABLE guard_race_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
			( new CreatePurchaseLedger( $db ) )->up();
			DataStore::set_database( $db );
			$db->exec( "INSERT INTO guard_race_pricing_tiers VALUES (1, 1, 'Tier')" );
			$db->exec( "INSERT INTO guard_race_purchases (id, purchase_method, provider_id, checkout_id, tier_id, user_id, status, created_at, updated_at) VALUES (1, 'provider', 'example', 'checkout-1', 1, 7, 'pending', '2026-01-01', '2026-01-01'), (2, 'provider', 'example', 'checkout-2', 1, 7, 'pending', '2026-01-01', '2026-01-01')" );
			PurchaseRequest::get_by_id( 1 )->delete();
			$old = PurchaseDeletion::retry_guards()['items'][0];
			$child_code = <<<'PHP'
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/src/Utils/functions/database-functions.php';
\SmartLicenseServer\Schema\SchemaRegistry::instance()->set_prefix('guard_race_');
$db = new \Callismart\DBPrism\Database(new \Callismart\DBPrism\Adapters\SqliteAdapter(new \Callismart\DBPrism\DBConfigDTO(['driver' => 'sqlite', 'dbname' => $argv[2]])));
\SmartLicenseServer\Core\DataStore::set_database($db);
echo "ready\n"; flush();
try {
    \SmartLicenseServer\Monetization\PurchaseDeletion::reconcile_retry_guard((int) $argv[3], $argv[4], 7, 'Verified with provider', false);
    echo "cleared\n";
} catch (\SmartLicenseServer\Exceptions\Exception $e) {
    echo ($e->get_error_data()['status'] ?? 500) . "\n";
}
PHP;
			$early = false;
			Purchase::transactional( function () use ( $root, $path, $old, $child_code, &$process, &$pipes, &$early ) : void {
				$this->assertTrue( PurchaseRequest::get_by_id( 2 )->delete() );
				$process = proc_open( [ PHP_BINARY, '-r', $child_code, $root, $path, (string) $old['id'], $old['version'] ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, $root );
				$this->assertIsResource( $process );
				$this->assertSame( "ready\n", fgets( $pipes[1] ) );
				$read = [ $pipes[1] ];
				$write = null;
				$except = null;
				$early = 1 === stream_select( $read, $write, $except, 0, 300000 );
			} );
			$output = stream_get_contents( $pipes[1] );
			$error = stream_get_contents( $pipes[2] );
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			$pipes = [];
			$exit = proc_close( $process );
			$process = null;
			$this->assertFalse( $early );
			$this->assertSame( 0, $exit, $error );
			$this->assertSame( "409\n", $output );
			$this->assertTrue( PurchaseDeletion::buyer_retry_blocked( 1, 7, '', '' ) );
			$this->assertCount( 2, PurchaseDeletion::retry_guards()['items'][0]['cases'] );
		} finally {
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			if ( is_resource( $process ) ) {
				proc_close( $process );
			}
			$db?->close();
			foreach ( [ $path, $path . '-wal', $path . '-shm' ] as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	public function test_missing_tier_allows_retained_sale_lifecycle_but_not_new_purchase() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'missing_tier_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE missing_tier_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE missing_tier_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE missing_tier_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE missing_tier_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT)' );
		$db->exec( 'CREATE TABLE missing_tier_license_meta (id INTEGER PRIMARY KEY, license_id INTEGER, meta_key TEXT, meta_value TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO missing_tier_licenses VALUES (10, 1, 'example', 'order-1')" );
		$db->exec( "INSERT INTO missing_tier_purchases (id, purchase_method, provider_id, provider_reference, checkout_id, tier_id, buyer_email, status, license_id, created_at, updated_at) VALUES (1, 'provider', 'example', 'order-1', 'checkout-1', 1, 'buyer@example.test', 'fulfilled', 10, '2026-01-01', '2026-01-01'), (2, 'provider', 'example', NULL, 'checkout-2', 1, 'buyer@example.test', 'pending', NULL, '2026-01-01', '2026-01-01')" );
		$license = ( new License() )->set_id( 10 )->set_tier_id( 1 );
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( $license );
		$licensing->expects( $this->never() )->method( 'issue' );
		$licensing->expects( $this->once() )->method( 'set_status' )->with( $license, License::STATUS_REVOKED )->willReturn( true );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			public int $fired = 0;
			protected function persist( License $license ) : true|SmliserException {
				return true;
			}
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {
				$this->fired++;
			}
		};

		$refund = SaleEvent::refunded( 'example', 'order-1', 'refund-1', 'checkout-1' );
		$this->assertSame( SaleProcessed::REVOKED, $fulfillment->process( $refund )['outcome'] );
		$this->assertSame( 'unchanged', $fulfillment->process( $refund )['outcome'] );
		$this->assertSame( 'refunded', $db->get_var( 'SELECT status FROM missing_tier_purchases WHERE id = 1', [] ) );
		$this->assertSame( 1, $fulfillment->fired );

		$purchase = SaleEvent::purchased( 'example', 'order-2', 1, 'buyer@example.test', checkout_id: 'checkout-2' );
		$this->assertInstanceOf( SmliserException::class, $fulfillment->process( $purchase ) );
		$this->assertSame( 'pending', $db->get_var( 'SELECT status FROM missing_tier_purchases WHERE id = 2', [] ) );
		$this->assertSame( 1, $fulfillment->fired );
	}

	#[RunInSeparateProcess]
	public function test_deletion_waits_for_fulfillment_commit() : void {
		if ( ! extension_loaded( 'sqlite3' ) || ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3 and proc_open.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		$root = dirname( __DIR__, 2 );
		$path = $root . '/.purchase-race-' . bin2hex( random_bytes( 8 ) ) . '.sqlite';
		$process = null;
		$pipes = [];
		$db = null;

		try {
			SchemaRegistry::instance()->set_prefix( 'race_test_' );
			$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => $path ] ) ) );
			$db->exec( 'CREATE TABLE race_test_apps (id INTEGER PRIMARY KEY, name TEXT)' );
			$db->exec( 'CREATE TABLE race_test_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
			$db->exec( 'CREATE TABLE race_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
			$db->exec( 'CREATE TABLE race_test_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
			( new CreatePurchaseLedger( $db ) )->up();
			DataStore::set_database( $db );
			$db->exec( "INSERT INTO race_test_pricing_tiers VALUES (1, 1, 'Tier')" );
			$db->exec( "INSERT INTO race_test_purchases (id, purchase_method, provider_id, provider_reference, checkout_id, tier_id, user_id, buyer_email, status, created_at, updated_at) VALUES (1, 'provider', 'example', 'order-1', 'checkout-1', 1, 7, 'buyer@example.test', 'pending', '2026-01-01', '2026-01-01')" );
			$child_code = <<<'PHP'
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/src/Utils/functions/database-functions.php';
\SmartLicenseServer\Schema\SchemaRegistry::instance()->set_prefix('race_test_');
$db = new \Callismart\DBPrism\Database(new \Callismart\DBPrism\Adapters\SqliteAdapter(new \Callismart\DBPrism\DBConfigDTO(['driver' => 'sqlite', 'dbname' => $argv[2]])));
\SmartLicenseServer\Core\DataStore::set_database($db);
echo "ready\n"; flush();
$purchase = \SmartLicenseServer\Monetization\PurchaseRequest::get_by_id(1);
echo $purchase && $purchase->delete() ? "deleted\n" : "failed\n";
PHP;
			$finished_early = false;
			$early_output = '';
			$licensing = $this->createStub( LicensingService::class );
			$licensing->method( 'find_by_reference' )->willReturn( null );
			$licensing->method( 'issue' )->willReturnCallback( function () use ( $root, $path, $db, $child_code, &$process, &$pipes, &$finished_early, &$early_output ) : License {
				$process = proc_open( [ PHP_BINARY, '-r', $child_code, $root, $path ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, $root );
				$this->assertIsResource( $process );
				$this->assertSame( "ready\n", fgets( $pipes[1] ) );
				$read = [ $pipes[1] ];
				$write = null;
				$except = null;
				$finished_early = 1 === stream_select( $read, $write, $except, 0, 300000 );
				if ( $finished_early ) {
					$early_output = (string) fgets( $pipes[1] );
				}
				$db->exec( "INSERT INTO race_test_licenses VALUES (10, 1, 'example')" );
				return ( new License() )->set_id( 10 )->set_tier_id( 1 );
			} );
			$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
				public int $fired = 0;
				protected function find_tier( int $id ) : ?PricingTier {
					return ( new PricingTier() )->set_id( $id );
				}
				protected function persist( License $license ) : true|SmliserException {
					return true;
				}
				protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {
					$this->fired++;
				}
			};
			$result = $fulfillment->process( SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test', event_id: 'event-1', checkout_id: 'checkout-1' ) );
			$child_output = $early_output . stream_get_contents( $pipes[1] );
			$child_error = stream_get_contents( $pipes[2] );
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			$pipes = [];
			$exit = proc_close( $process );
			$process = null;

			$this->assertFalse( $finished_early, 'Deletion completed before the license and purchase committed.' );
			$this->assertIsArray( $result );
			$this->assertSame( SaleProcessed::ISSUED, $result['outcome'] );
			$this->assertSame( 1, $fulfillment->fired );
			$this->assertSame( 0, $exit, $child_error );
			$this->assertSame( "deleted\n", $child_output );
			$this->assertSame( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM race_test_licenses WHERE id = 10', [] ) );
			$this->assertTrue( PurchaseDeletion::matches( 'example', 'checkout-1', 'order-1' ) );
			$this->assertTrue( PurchaseDeletion::matches( 'example', '', '', 'event-1' ) );
		} finally {
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			if ( is_resource( $process ) ) {
				proc_close( $process );
			}
			$db?->close();
			foreach ( [ $path, $path . '-wal', $path . '-shm' ] as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	public function test_fulfillment_rolls_back_license_and_suppresses_events_when_ledger_fails() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'fulfillment_test_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE fulfillment_test_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE fulfillment_test_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE fulfillment_test_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE fulfillment_test_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, status TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$db->exec( "INSERT INTO fulfillment_test_pricing_tiers VALUES (1, 1, 'Tier')" );
		$db->exec( "INSERT INTO fulfillment_test_purchases (id, purchase_method, provider_id, provider_reference, checkout_id, tier_id, buyer_email, status, created_at, updated_at) VALUES (1, 'provider', 'example', 'order-1', 'checkout-1', 1, 'buyer@example.test', 'pending', '2026-01-01', '2026-01-01')" );
		$db->exec( "CREATE TRIGGER reject_sale_event BEFORE INSERT ON fulfillment_test_purchase_events WHEN NEW.event_type = 'sale_purchased' BEGIN SELECT RAISE(FAIL, 'event failure'); END" );
		$license = ( new License() )->set_id( 10 )->set_tier_id( 1 );
		$licensing = $this->createStub( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturnCallback( static fn () : ?License => $db->get_var( 'SELECT id FROM fulfillment_test_licenses WHERE id = 10', [] ) ? ( new License() )->set_id( 10 )->set_tier_id( 1 ) : null );
		$licensing->method( 'issue' )->willReturnCallback( static function () use ( $db, $license ) : License {
			$db->exec( "INSERT INTO fulfillment_test_licenses VALUES (10, 1, 'example', 'active')" );
			return $license;
		} );
		$licensing->method( 'set_status' )->willReturnCallback( static function ( License $license, string $status ) use ( $db ) : bool {
			$db->update( 'fulfillment_test_licenses', [ 'status' => $status ], [ 'id' => 10 ] );
			$license->set_status( $status );
			return true;
		} );
		$logs = 0;
		$licensing->method( 'log_status_change' )->willReturnCallback( static function () use ( &$logs ) : void {
			$logs++;
		} );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			public int $fired = 0;
			protected function find_tier( int $id ) : ?PricingTier {
				return ( new PricingTier() )->set_id( $id );
			}
			protected function persist( License $license ) : true|SmliserException {
				return true;
			}
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {
				$this->fired++;
			}
		};
		$sale = SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test', event_id: 'event-1', checkout_id: 'checkout-1' );
		$this->assertInstanceOf( SmliserException::class, $fulfillment->process( $sale ) );
		$this->assertSame( 0, (int) $db->get_var( 'SELECT COUNT(*) FROM fulfillment_test_licenses', [] ) );
		$this->assertSame( 'pending', $db->get_var( 'SELECT status FROM fulfillment_test_purchases WHERE id = 1', [] ) );
		$this->assertSame( 0, $fulfillment->fired );

		$db->exec( 'DROP TRIGGER reject_sale_event' );
		$this->assertSame( SaleProcessed::ISSUED, $fulfillment->process( $sale )['outcome'] );
		$this->assertSame( 'unchanged', $fulfillment->process( $sale )['outcome'] );
		$this->assertSame( 1, $fulfillment->fired );
		$this->assertSame( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM fulfillment_test_licenses', [] ) );
		$this->assertSame( 1, (int) $db->get_var( "SELECT COUNT(*) FROM fulfillment_test_purchase_events WHERE event_type = 'sale_purchased'", [] ) );

		$db->exec( "CREATE TRIGGER reject_refund_event BEFORE INSERT ON fulfillment_test_purchase_events WHEN NEW.event_type = 'sale_refunded' BEGIN SELECT RAISE(FAIL, 'event failure'); END" );
		$refund = SaleEvent::refunded( 'example', 'order-1', 'refund-1', 'checkout-1' );
		$this->assertInstanceOf( SmliserException::class, $fulfillment->process( $refund ) );
		$this->assertSame( 'active', $db->get_var( 'SELECT status FROM fulfillment_test_licenses WHERE id = 10', [] ) );
		$this->assertSame( 0, $logs );
		$this->assertSame( 1, $fulfillment->fired );
		$db->exec( 'DROP TRIGGER reject_refund_event' );
		$this->assertSame( SaleProcessed::REVOKED, $fulfillment->process( $refund )['outcome'] );
		$this->assertSame( 'revoked', $db->get_var( 'SELECT status FROM fulfillment_test_licenses WHERE id = 10', [] ) );
		$this->assertSame( 1, $logs );
		$this->assertSame( 2, $fulfillment->fired );
	}

	#[RunInSeparateProcess]
	public function test_purchase_page_renders_flutterwave_attestation_and_hosted_verification() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/html-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		require_once dirname( __DIR__, 2 ) . '/sample-extensions/flutterwave/src/SubscriptionStore.php';
		require_once dirname( __DIR__, 2 ) . '/sample-extensions/flutterwave/src/FlutterwaveProvider.php';
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		SchemaRegistry::instance()->set_prefix( 'purchase_page_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE purchase_page_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE purchase_page_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE purchase_page_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT, term_unit TEXT, term_length INTEGER, max_sites INTEGER, features TEXT, provider_id TEXT, provider_data TEXT, status TEXT, created_at TEXT, updated_at TEXT)' );
		$db->exec( 'CREATE TABLE purchase_page_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( "INSERT INTO purchase_page_pricing_tiers VALUES (1, 0, 'Hosted', 'year', 1, 1, '[]', 'test-review-provider', '{}', 'active', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO purchase_page_pricing_tiers VALUES (42, 0, 'Premium', 'year', 1, 1, '[]', 'flutterwave', '{\"payment_type\":\"one_time\",\"amount\":\"25.50\",\"currency\":\"USD\"}', 'active', '2026-01-01', '2026-01-01')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		DataStore::set_cache( new Cache( new RuntimeCacheAdapter(), prefix: 'purchase-page' ) );
		$db->exec( "INSERT INTO purchase_page_purchases (id, checkout_id, purchase_method, provider_id, provider_reference, tier_id, buyer_email, status, created_at, updated_at) VALUES (1, '" . str_repeat( 'a', 32 ) . "', 'provider', 'test-review-provider', 'hosted-reference', 1, 'hosted@example.test', 'pending', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO purchase_page_purchases (id, checkout_id, purchase_method, provider_id, provider_reference, tier_id, buyer_email, status, created_at, updated_at) VALUES (2, '" . str_repeat( 'b', 32 ) . "', 'provider', 'flutterwave', 'smliser-" . str_repeat( 'c', 40 ) . "', 42, '', 'pending', '2026-01-01', '2026-01-01')" );
		PurchaseEvent::record( Purchase::get_by_id( 1 ), 'hosted_checkout_expected_payment', body: '1250|USD' );

		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		$settings = Settings::instance( $storage );
		$url_adapter = $this->createStub( URLManagerInterface::class );
		$url_adapter->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin/licenses' ) );
		$url_adapter->method( 'admin_url' )->willReturnCallback( static fn ( string $path ) => new URL( 'https://example.test/' . $path ) );
		$url_adapter->method( 'admin_downloads_url' )->willReturnCallback( static fn ( string $path ) => new URL( 'https://example.test/downloads/' . $path ) );
		$urlmanager = new URLManager( $url_adapter );
		$container = new Container();
		$container->set( Settings::class, $settings );
		$provider_registry = MonetizationRegistry::instance( $container );
		$provider_registry->add( PurchasePageTestProvider::class );
		$csrf = new CSRF( 'test-secret', 'test-salt', new SessionManager( 'test-secret', 'test-salt', 'purchase-page-session', secure: false ), false, 'purchase-page-csrf' );
		$flutterwave = new \SmliserFlutterwave\FlutterwaveProvider(
			new HttpClient( $this->createStub( HttpAdapterInterface::class ) ),
			new \SmliserFlutterwave\SubscriptionStore( $db ),
			$urlmanager,
			$csrf
		);
		$container->set( \SmliserFlutterwave\FlutterwaveProvider::class, $flutterwave );
		$provider_registry->add( \SmliserFlutterwave\FlutterwaveProvider::class );

		$locator = new class extends TemplateLocator {
			public string $html = '';
			public function render( string $slug, array $data = [] ) : void {
				extract( $data, EXTR_SKIP );
				ob_start();
				require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/purchase-request.php';
				$this->html = (string) ob_get_clean();
			}
		};
		$requests = $this->createStub( PurchaseRequestService::class );
		$requests->method( 'get_receipt_path' )->willReturn( null );
		$requests->method( 'get_receipt_pages' )->willReturn( [] );
		$assets = ( new \ReflectionClass( AssetsManager::class ) )->newInstanceWithoutConstructor();
		$assets->register_script( 'page-forms', new URL( 'https://example.test/page-forms.js' ) );
		$assets->register_script( 'purchase-review', new URL( 'https://example.test/purchase-review.js' ) );
		$page = new class(
			$locator,
			$this->createStub( RepositoryAnalytics::class ),
			$urlmanager,
			$settings,
			$requests,
			$assets,
			$this->createStub( FileSystem::class ),
			new Guard()
		) extends LicensePage {
			public function get_menu_args( Request $request ) : array {
				return [ 'breadcrumbs' => [ [ 'label' => 'Admin' ] ], 'actions' => [] ];
			}
		};

		$page->purchase_request_page( new Request( [ 'id' => 1 ] ) );
		$this->assertStringContainsString( 'Verify payment and issue the license', $locator->html );
		$this->assertStringNotContainsString( 'Confirm payment and issue the license', $locator->html );

		$page->purchase_request_page( new Request( [ 'id' => 2 ] ) );
		$this->assertStringContainsString( 'Confirm payment and issue the license', $locator->html );
		$this->assertStringContainsString( 'Buyer email for license delivery (required)', $locator->html );
	}
}

final class PurchasePageTestProvider implements RecoverableHostedCheckoutProviderInterface {

	public static function get_id() : string {
		return 'test-review-provider';
	}

	public static function get_name() : string {
		return 'Test review provider';
	}

	public function get_settings_schema() : array {
		return [];
	}

	public function set_settings( array $settings ) : void {}

	public function get_tier_schema( HostedAppsInterface $app ) : array {
		return [];
	}

	public function prepare_tier_data( array $input, HostedAppsInterface $app ) : array|ProviderException {
		return $input;
	}

	public function get_channel( array $data ) : string {
		return '';
	}

	public function get_offer( PricingTier $tier ) : array {
		return [ 'price' => '', 'checkout_url' => '' ];
	}

	public function create_checkout( CheckoutRequest $request ) : CheckoutSession|ProviderException {
		return new ProviderException( 'not_used', 'Not used.' );
	}

	public function expected_hosted_payment( PricingTier $tier ) : array|ProviderException {
		return [ 'amount_minor' => 1250, 'currency' => 'USD' ];
	}

	public function verify_hosted_checkout( Purchase $purchase ) : SaleEvent|CheckoutSession|ProviderException {
		return new ProviderException( 'not_used', 'Not used.' );
	}

}
