<?php
/**
 * Purchase ledger migration tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Schema;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Background\Jobs\Purchases\PurchaseRequestEmailJob;
use SmartLicenseServer\Background\Jobs\Purchases\RasterizeReceiptJob;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseRequest;
use SmartLicenseServer\Monetization\PurchaseRequestNote;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Schema\Migrations\CreatePurchaseLedger;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Security\Actors\User;

final class CreatePurchaseLedgerTest extends TestCase {

	#[RunInSeparateProcess]
	public function test_signed_in_checkout_blocks_unresolved_attempts_for_the_same_tier() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'ledger_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE ledger_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE ledger_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE ledger_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE ledger_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( "INSERT INTO ledger_pricing_tiers VALUES (1, 1, 'Annual'), (2, 1, 'Lifetime'), (3, 1, 'Monthly')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_id' )->willReturn( 1 );
		$app->method( 'get_name' )->willReturn( 'App' );
		$tier = ( new PricingTier() )->set_id( 1 )->set_name( 'Annual' );
		$other_tier = ( new PricingTier() )->set_id( 2 )->set_name( 'Lifetime' );
		$ledger = new PurchaseLedger();
		$request = static fn ( PricingTier $tier, string $id, int $user ) : CheckoutRequest => new CheckoutRequest( $tier, $app, 'example', '', '', '', '', $id, $user );

		$first = $ledger->start_checkout( $request( $tier, 'first', 7 ) );
		$this->assertInstanceOf( Purchase::class, $first );
		$blocked = $ledger->start_checkout( $request( $tier, 'duplicate', 7 ) );
		$this->assertInstanceOf( Exception::class, $blocked );
		$this->assertSame( 'checkout_unresolved', $blocked->get_error_code() );
		$this->assertInstanceOf( Purchase::class, $ledger->start_checkout( $request( $tier, 'other-user', 8 ) ) );
		$this->assertInstanceOf( Purchase::class, $ledger->start_checkout( $request( $other_tier, 'other-tier', 7 ) ) );
		$ledger->update_checkout( $first, Purchase::STATUS_FAILED, 'checkout_initialization_uncertain' );
		$this->assertInstanceOf( Exception::class, $ledger->start_checkout( $request( $tier, 'still-blocked', 7 ) ) );
		$ledger->update_checkout( $first, Purchase::STATUS_FULFILLED, 'verified_sale' );
		$after = $ledger->start_checkout( $request( $tier, 'after-fulfillment', 7 ) );
		$this->assertInstanceOf( Purchase::class, $after );

		$db->exec( "INSERT INTO ledger_purchases (purchase_method, provider_id, tier_id, buyer_email, user_id, status, created_at, updated_at) VALUES ('manual', 'local', 3, 'buyer@example.test', NULL, 'pending', '2026-01-01', '2026-01-01')" );
		$guest_tier = ( new PricingTier() )->set_id( 3 )->set_name( 'Monthly' );
		$this->assertInstanceOf( Exception::class, $ledger->start_checkout( new CheckoutRequest( $guest_tier, $app, 'example', 'buyer@example.test', '', '', '', 'verified-guest', 9, '', true ) ) );
		$this->assertInstanceOf( Purchase::class, $ledger->start_checkout( new CheckoutRequest( $guest_tier, $app, 'example', 'buyer@example.test', '', '', '', 'unverified-guest', 10 ) ) );

		$browser = str_repeat( 'a', 64 );
		$guest = $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'guest-first', browser_hash: $browser ) );
		$this->assertInstanceOf( Purchase::class, $guest );
		$this->assertSame( $guest->get_id(), Purchase::unresolved_for_browser( 1, $browser )?->get_id() );
		$this->assertInstanceOf( Exception::class, $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'guest-repeat', browser_hash: $browser ) ) );
		$this->assertInstanceOf( Purchase::class, $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'guest-other', browser_hash: str_repeat( 'b', 64 ) ) ) );
		$this->assertInstanceOf( Exception::class, $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'guest-no-binding' ) ) );
		$this->assertTrue( $guest->delete() );
		$this->assertInstanceOf( Exception::class, $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'guest-after-deletion', browser_hash: $browser ) ) );
		$this->assertTrue( $after->delete() );
		$this->assertInstanceOf( Exception::class, $ledger->start_checkout( $request( $tier, 'signed-after-deletion', 7 ) ) );
	}

	#[RunInSeparateProcess]
	public function test_provider_checkout_records_sale_and_does_not_regress_on_replay() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'ledger_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE ledger_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE ledger_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE ledger_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE ledger_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( "INSERT INTO ledger_pricing_tiers VALUES (1, 1, 'Annual')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_id' )->willReturn( 1 );
		$app->method( 'get_name' )->willReturn( 'App' );
		$tier = ( new PricingTier() )->set_id( 1 )->set_name( 'Annual' );
		$ledger = new PurchaseLedger();
		$purchase = $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'checkout-1', browser_hash: str_repeat( 'a', 64 ) ) );
		$this->assertInstanceOf( Purchase::class, $purchase );
		$license = ( new License() )->set_id( 7 )->set_tier_id( 1 );
		$sale = SaleEvent::purchased( 'example', 'order-1', 1, 'buyer@example.test', event_id: 'sale-1', checkout_id: 'checkout-1' );
		$this->assertInstanceOf( Purchase::class, $ledger->record_sale( $sale, $license, Purchase::STATUS_FULFILLED ) );
		$ledger->update_checkout( $purchase, Purchase::STATUS_PENDING, 'inline_checkout_ready' );
		$this->assertSame( Purchase::STATUS_FULFILLED, Purchase::get_by_checkout_id( 'checkout-1' )?->get_status() );
		$refund = SaleEvent::refunded( 'example', 'order-1', 'refund-1', 'checkout-1' );
		$this->assertInstanceOf( Purchase::class, $ledger->record_sale( $refund, $license, Purchase::STATUS_REFUNDED ) );
		$ledger->record_sale( $sale, $license, Purchase::STATUS_FULFILLED );
		$ledger->record_checkout_status( new CheckoutStatusEvent( 'example', 'checkout-1', CheckoutStatusEvent::PENDING, event_id: 'late-1' ) );
		$this->assertSame( Purchase::STATUS_REFUNDED, Purchase::get_by_checkout_id( 'checkout-1' )?->get_status() );
		$this->assertInstanceOf( Exception::class, $ledger->record_checkout_status( new CheckoutStatusEvent( 'other', 'checkout-1', CheckoutStatusEvent::FAILED ) ) );

		$second = $ledger->start_checkout( new CheckoutRequest( $tier, $app, 'example', '', '', '', '', 'checkout-2', browser_hash: str_repeat( 'b', 64 ) ) );
		$this->assertInstanceOf( Purchase::class, $second );
		$db->exec( "CREATE TRIGGER reject_ledger_events BEFORE INSERT ON ledger_purchase_events BEGIN SELECT RAISE(FAIL, 'event failure'); END" );
		$this->assertInstanceOf( Exception::class, $ledger->update_checkout( $second, Purchase::STATUS_PENDING, 'inline_checkout_ready' ) );
		$db->exec( 'DROP TRIGGER reject_ledger_events' );
		$this->assertSame( Purchase::STATUS_STARTED, Purchase::get_by_checkout_id( 'checkout-2' )?->get_status() );

		$db->exec( "INSERT INTO ledger_purchases (purchase_method, provider_id, tier_id, app_id, buyer_email, user_id, status, created_at, updated_at) VALUES ('provider', 'example', 1, 2, 'buyer@example.test', NULL, 'pending', '2026-01-01', '2026-01-01'), ('provider', 'example', 1, 2, 'buyer@example.test', 99, 'pending', '2026-01-01', '2026-01-01'), ('provider', 'example', 1, 1, 'other@example.test', 7, 'pending', '2026-01-01', '2026-01-01')" );
		$user = ( new User() )->set_id( 7 )->set_email( 'buyer@example.test' );
		$this->assertSame( 1, PurchaseRequest::get_for_buyer( $user )['pagination']['total'] );
		$user->set_email_verified_at( new DateTimeImmutable() );
		$this->assertSame( 2, PurchaseRequest::get_for_buyer( $user )['pagination']['total'] );
		$this->assertSame( 3, Purchase::get_for_apps( [ 1 ] )['pagination']['total'] );
		$this->assertSame( 0, Purchase::get_for_apps( [] )['pagination']['total'] );
	}

	#[RunInSeparateProcess]
	public function test_manual_requests_and_provider_licenses_survive_a_round_trip() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'ledger_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE ledger_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE ledger_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE ledger_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE ledger_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT, licensee_fullname TEXT, licensee_email TEXT, user_id INTEGER, created_at TEXT, updated_at TEXT)' );
		$db->exec( 'CREATE TABLE ledger_purchase_requests (id INTEGER PRIMARY KEY, tier_id INTEGER, buyer_name TEXT, buyer_email TEXT, license_id INTEGER, status TEXT, created_at TEXT, updated_at TEXT)' );
		$db->exec( 'CREATE TABLE ledger_purchase_request_notes (id INTEGER PRIMARY KEY, request_id INTEGER, author_id INTEGER, body TEXT, sent_to_buyer INTEGER, created_at TEXT)' );
		$db->exec( "INSERT INTO ledger_apps VALUES (1, 'App')" );
		$db->exec( 'INSERT INTO ledger_monetization VALUES (1, 1)' );
		$db->exec( "INSERT INTO ledger_pricing_tiers VALUES (1, 1, 'Annual')" );
		$db->exec( "INSERT INTO ledger_purchase_requests VALUES (5, 1, 'Buyer', 'buyer@example.test', 8, 'approved', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO ledger_purchase_request_notes VALUES (3, 5, 1, 'Reviewed', 1, '2026-01-01')" );
		$db->exec( "INSERT INTO ledger_licenses VALUES (8, 1, 'local', 'request-5', 'Buyer', 'buyer@example.test', NULL, '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO ledger_licenses VALUES (9, 1, 'provider', 'sale-1', 'Other', 'other@example.test', NULL, '2026-01-01', '2026-01-01')" );

		$migration = new CreatePurchaseLedger( $db );
		$migration->up();
		$this->assertSame( 2, (int) $db->get_var( 'SELECT COUNT(*) FROM ledger_purchases', [] ) );
		$this->assertSame( 1, (int) $db->get_var( 'SELECT COUNT(*) FROM ledger_purchase_events', [] ) );
		$this->assertSame( 3, (int) $db->get_var( "SELECT id FROM ledger_purchase_events WHERE body = 'Reviewed'", [] ) );

		$db->exec( "INSERT INTO ledger_purchases (id, purchase_method, provider_id, tier_id, buyer_name, buyer_email, status, receipt_file, created_at, updated_at) VALUES (10, 'manual', 'local', 1, 'New buyer', 'new@example.test', 'pending', 'receipt.pdf', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO ledger_purchase_events (purchase_id, event_type, body, sent_to_buyer, created_at) VALUES (10, 'review_note', 'New note', 1, '2026-01-01')" );
		$migration->down();
		$this->assertSame( 10, (int) $db->get_var( "SELECT request_id FROM ledger_purchase_request_notes WHERE body = 'New note'", [] ) );
		$this->assertSame( 3, (int) $db->get_var( "SELECT id FROM ledger_purchase_request_notes WHERE body = 'Reviewed'", [] ) );
		$this->assertSame( 3, (int) $db->get_var( 'SELECT COUNT(*) FROM ledger_purchases', [] ) );
		$db->exec( "UPDATE ledger_purchase_requests SET status = 'rejected' WHERE id = 10" );
		$db->exec( "INSERT INTO ledger_purchase_requests (id, tier_id, buyer_name, buyer_email, receipt_file, status, created_at, updated_at) VALUES (6, 1, 'Downgrade buyer', 'downgrade@example.test', 'receipt.pdf', 'pending', '2026-01-01', '2026-01-01')" );
		$db->exec( "INSERT INTO ledger_purchase_request_notes (request_id, body, sent_to_buyer, created_at) VALUES (6, 'Downgrade note', 1, '2026-01-01')" );
		$db->exec( "INSERT INTO ledger_purchase_events (id, purchase_id, event_type, created_at) VALUES (5, 10, 'checkout_started', '2026-01-01')" );
		$migration->up();
		$this->assertSame( 4, (int) $db->get_var( 'SELECT COUNT(*) FROM ledger_purchases', [] ) );
		$this->assertSame( 'rejected', $db->get_var( 'SELECT status FROM ledger_purchases WHERE id = 10', [] ) );
		$this->assertSame( 4, (int) $db->get_var( 'SELECT COUNT(*) FROM ledger_purchase_events', [] ) );
		$this->assertSame( 'downgrade@example.test', $db->get_var( "SELECT p.buyer_email FROM ledger_purchase_events e JOIN ledger_purchases p ON p.id = e.purchase_id WHERE e.body = 'Downgrade note'", [] ) );
		DataStore::set_database( $db );
		$job = ( new \ReflectionClass( LedgerEmailProbe::class ) )->newInstanceWithoutConstructor();
		$legacy_note_id = (int) $db->get_var( "SELECT legacy_note_id FROM ledger_purchase_events WHERE body = 'Downgrade note'", [] );
		$ledger_note_id = (int) $db->get_var( "SELECT id FROM ledger_purchase_events WHERE body = 'Downgrade note'", [] );
		$ledger_request_id = (int) $db->get_var( "SELECT id FROM ledger_purchases WHERE legacy_request_id = 6", [] );
		$this->assertNotSame( 6, $ledger_request_id );
		$this->assertNotSame( $legacy_note_id, $ledger_note_id );
		$this->assertSame( 'downgrade@example.test:Downgrade note', $job->handle( [ 'request_id' => 6, 'note_id' => $legacy_note_id ] )['message'] );
		$this->assertSame( 'downgrade@example.test:Downgrade note', $job->handle( [ 'request_id' => $ledger_request_id, 'note_id' => $ledger_note_id, 'ledger_ids' => true ] )['message'] );
		$requests = $this->createMock( PurchaseRequestService::class );
		$requests->expects( $this->exactly( 2 ) )->method( 'render_receipt_pages' )
			->with( $this->callback( static fn ( PurchaseRequest $request ) : bool => 'downgrade@example.test' === $request->get_buyer_email() ) )
			->willReturn( 1 );
		$rasterize = new RasterizeReceiptJob( $requests );
		$this->assertTrue( $rasterize->handle( [ 'request_id' => 6 ] )['success'] );
		$this->assertTrue( $rasterize->handle( [ 'request_id' => $ledger_request_id, 'ledger_ids' => true ] )['success'] );
	}
}

final class LedgerEmailProbe extends PurchaseRequestEmailJob {
	protected function build( PurchaseRequest $request, string $event, int $note_id ) : string {
		return $request->get_buyer_email() . ':' . ( PurchaseRequestNote::get_by_id( $note_id )?->get_body() ?? '' );
	}
}
