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
use SmartLicenseServer\Monetization\PurchaseDeletion;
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
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_buyer_email( 'buyer@example.test' )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $hash );
		PurchaseEvent::record( $purchase, 'hosted_checkout_expected_payment', body: '1250|USD' );
		$issued = null;
		$license = ( new License() )->set_id( 10 )->set_tier_id( 1 );
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturnCallback( static function ( string $provider, string $reference ) use ( &$issued, $id ) {
			return $reference === $id ? $issued : null;
		} );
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
		$second_checkout = ( new Purchase() )->set_checkout_id( str_repeat( 'd', 32 ) )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'example-pay' )
			->set_provider_reference( 'different-reference' )->set_purchase_status( Purchase::STATUS_PENDING );
		$second_checkout->save();
		$collision = $fulfillment->process( SaleEvent::purchased(
			'example-pay',
			$id,
			1,
			'other@example.test',
			checkout_id: $second_checkout->get_checkout_id()
		) );
		$this->assertInstanceOf( Exception::class, $collision );
		$this->assertSame( 0, Purchase::get_by_checkout_id( $second_checkout->get_checkout_id() )?->get_license_id() );
		$db->exec( "INSERT INTO hosted_lock_licenses VALUES (10, 1, 'example-pay')" );
		$changed_reference = SaleEvent::purchased( 'example-pay', 'alternate-provider-reference', 1, 'buyer@example.test', event_id: 'event-2', checkout_id: $id );
		$changed = $fulfillment->process( $changed_reference );
		$this->assertIsArray( $changed, $changed instanceof Exception ? $changed->get_error_message() : '' );
		$this->assertSame( 'unchanged', $changed['outcome'] );
		$this->assertSame( 10, Purchase::get_by_checkout_id( $id )?->get_license_id() );
		$this->assertSame( $purchase->get_id(), Purchase::get_by_provider_reference( 'example-pay', 'alternate-provider-reference' )?->get_id() );
		$repeat = $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), $hash );
		$this->assertIsArray( $repeat, $repeat instanceof Exception ? $repeat->get_error_message() : '' );
		$this->assertSame( 'unchanged', $repeat['outcome'] );
		$db->exec( 'DELETE FROM hosted_lock_purchases WHERE id = ' . $purchase->get_id() );
		$this->assertInstanceOf( Exception::class, $fulfillment->process_verified_checkout( $sale, $purchase->get_id(), $hash ) );
	}

	#[RunInSeparateProcess]
	public function test_guest_buyer_details_require_the_checkout_browser_and_stop_after_fulfillment() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'buyer_details_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE buyer_details_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE buyer_details_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE buyer_details_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE buyer_details_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'buyer-details' ) );

		$checkout_id = str_repeat( 'e', 32 );
		$browser_hash = str_repeat( 'f', 64 );
		$purchase = ( new Purchase() )->set_checkout_id( $checkout_id )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )
			->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $browser_hash );
		$ledger = new PurchaseLedger();

		$wrong_browser = $ledger->update_buyer_details( $purchase, str_repeat( 'a', 64 ), 'Buyer', 'buyer@example.test' );
		$this->assertInstanceOf( Exception::class, $wrong_browser );
		$this->assertSame( '', Purchase::get_by_id( $purchase->get_id() )?->get_buyer_email() );

		$saved = $ledger->update_buyer_details( $purchase, $browser_hash, 'Buyer', 'buyer@example.test' );
		$this->assertInstanceOf( Purchase::class, $saved );
		$this->assertSame( 'buyer@example.test', Purchase::get_by_id( $purchase->get_id() )?->get_buyer_email() );

		Purchase::get_by_id( $purchase->get_id() )->set_purchase_status( Purchase::STATUS_FULFILLED )->set_license_id( 99 )->save();
		$after_fulfillment = $ledger->update_buyer_details( $purchase, $browser_hash, 'Changed', 'changed@example.test' );
		$this->assertInstanceOf( Exception::class, $after_fulfillment );
		$this->assertSame( 'buyer@example.test', Purchase::get_by_id( $purchase->get_id() )?->get_buyer_email() );
	}

	#[RunInSeparateProcess]
	public function test_admin_confirmation_audits_unique_transaction_and_deduplicates_reference_changes() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'admin_confirm_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE admin_confirm_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE admin_confirm_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE admin_confirm_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE admin_confirm_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT)' );
		$db->exec( "INSERT INTO admin_confirm_pricing_tiers VALUES (1, 0, 'Tier')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'admin-confirm' ) );

		$purchase = ( new Purchase() )->set_checkout_id( 'checkout-admin-1' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )
			->set_provider_reference( 'tx-ref-1' )->set_buyer_email( 'buyer@example.test' )->set_buyer_name( 'Checkout Buyer' )
			->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		$license = ( new License() )->set_id( 20 )->set_tier_id( 1 );
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( null );
		$licensing->expects( $this->once() )->method( 'issue' )
			->with( $this->isInstanceOf( PricingTier::class ), 'buyer@example.test', 'Checkout Buyer', 'flutterwave', 'tx-ref-1' )
			->willReturn( $license );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			protected function persist( License $license ) : true|Exception {
				return true;
			}
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};

		$verified_sale = SaleEvent::purchased(
			'flutterwave',
			'tx-ref-1',
			1,
			'payer@example.test',
			event_id: 'txn-100',
			checkout_id: 'checkout-admin-1',
			amount_minor: 1250,
			currency: 'USD'
		);
		$confirmed = $fulfillment->confirm_provider_checkout( $purchase, $verified_sale, 7 );
		$this->assertIsArray( $confirmed, $confirmed instanceof Exception ? $confirmed->get_error_message() : '' );
		$current = Purchase::get_by_checkout_id( 'checkout-admin-1' );
		$this->assertSame( Purchase::STATUS_FULFILLED, $current?->get_status() );
		$this->assertSame( 20, $current?->get_license_id() );
		$this->assertTrue( PurchaseEvent::provider_event_exists( 'flutterwave', 'txn-100' ) );
		$admin_event = array_values( array_filter(
			PurchaseEvent::get_for_purchase( $purchase->get_id() ),
			static fn ( PurchaseEvent $event ) : bool => 'Provider payment verified by administrator' === $event->get_label()
		) )[0] ?? null;
		$this->assertInstanceOf( PurchaseEvent::class, $admin_event );
		$this->assertSame( 7, $admin_event->get_author_id() );
		$this->assertStringContainsString( '"provider_event_id":"txn-100"', $admin_event->get_body() );

		$db->exec( "INSERT INTO admin_confirm_licenses VALUES (20, 1, 'flutterwave', 'tx-ref-1')" );
		$later = $fulfillment->process( SaleEvent::purchased( 'flutterwave', 'new-provider-reference', 1, 'buyer@example.test', checkout_id: 'checkout-admin-1' ) );
		$this->assertIsArray( $later, $later instanceof Exception ? $later->get_error_message() : '' );
		$this->assertSame( 'unchanged', $later['outcome'] );
		$this->assertSame( $purchase->get_id(), Purchase::get_by_provider_reference( 'flutterwave', 'new-provider-reference' )?->get_id() );

		$duplicate = ( new Purchase() )->set_checkout_id( 'checkout-admin-2' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )
			->set_purchase_status( Purchase::STATUS_PENDING );
		$duplicate->save();
		$duplicate_sale = SaleEvent::purchased(
			'flutterwave',
			'tx-ref-2',
			1,
			'buyer@example.test',
			event_id: 'txn-100',
			checkout_id: 'checkout-admin-2',
			amount_minor: 1250,
			currency: 'USD'
		);
		$rejected = $fulfillment->confirm_provider_checkout( $duplicate, $duplicate_sale, 7 );
		$this->assertInstanceOf( Exception::class, $rejected );
		$this->assertSame( 'provider_event_already_recorded', $rejected->get_error_code() );
		$this->assertSame( Purchase::STATUS_PENDING, Purchase::get_by_checkout_id( 'checkout-admin-2' )?->get_status() );
	}

	#[RunInSeparateProcess]
	public function test_admin_attestation_issues_once_and_records_reviewer_evidence() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'admin_attest_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE admin_attest_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE admin_attest_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE admin_attest_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE admin_attest_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT)' );
		$db->exec( "INSERT INTO admin_attest_pricing_tiers VALUES (1, 0, 'Tier')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'admin-attest' ) );

		$purchase = ( new Purchase() )->set_checkout_id( 'checkout-attest-1' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )
			->set_provider_reference( 'saved-tx-ref' )
			->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		$license = ( new License() )->set_id( 21 )->set_tier_id( 1 );
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( null );
		$licensing->expects( $this->once() )->method( 'issue' )->willReturn( $license );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			protected function persist( License $license ) : true|Exception {
				return true;
			}
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};
		$sale = SaleEvent::purchased(
			'flutterwave',
			'saved-tx-ref',
			1,
			'recovered@example.test',
			checkout_id: 'checkout-attest-1',
			amount_minor: 1250,
			currency: 'USD'
		);
		$evidence = 'Confirmed settlement in the provider dashboard.';

		$confirmed = $fulfillment->attest_provider_checkout( $purchase, $sale, 7, $evidence );

		$this->assertIsArray( $confirmed, $confirmed instanceof Exception ? $confirmed->get_error_message() : '' );
		$current = Purchase::get_by_checkout_id( 'checkout-attest-1' );
		$this->assertSame( Purchase::STATUS_FULFILLED, $current?->get_status() );
		$this->assertSame( 21, $current?->get_license_id() );
		$this->assertSame( 'recovered@example.test', $current?->get_buyer_email() );
		$admin_event = array_values( array_filter(
			PurchaseEvent::get_for_purchase( $purchase->get_id() ),
			static fn ( PurchaseEvent $event ) : bool => 'Payment attested by administrator' === $event->get_label()
		) )[0] ?? null;
		$this->assertInstanceOf( PurchaseEvent::class, $admin_event );
		$this->assertSame( 7, $admin_event->get_author_id() );
		$this->assertSame( $evidence, $admin_event->get_body() );
		$metadata = $db->get_var(
			"SELECT metadata FROM admin_attest_purchase_events WHERE event_type = 'admin_payment_attested' AND purchase_id = ?",
			[ $purchase->get_id() ]
		);
		$this->assertStringContainsString( '"attestation_evidence":"Confirmed settlement', (string) $metadata );

		$duplicate = $fulfillment->attest_provider_checkout( $current, $sale, 7, $evidence );
		$this->assertInstanceOf( Exception::class, $duplicate );
		$this->assertSame( Purchase::STATUS_FULFILLED, Purchase::get_by_checkout_id( 'checkout-attest-1' )?->get_status() );
	}

	#[RunInSeparateProcess]
	public function test_checkout_buyer_details_override_provider_identity_and_missing_email_fails_closed() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'buyer_identity_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE buyer_identity_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE buyer_identity_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE buyer_identity_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE buyer_identity_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT)' );
		$db->exec( "INSERT INTO buyer_identity_pricing_tiers VALUES (1, 0, 'Tier')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		DataStore::set_cache( new Cache( new RuntimeCacheAdapter(), prefix: 'buyer-identity' ) );

		$first = ( new Purchase() )->set_checkout_id( 'buyer-checkout' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'example' )->set_provider_reference( 'buyer-ref' )
			->set_buyer_email( 'checkout@example.test' )->set_buyer_name( 'Checkout Buyer' )->set_purchase_status( Purchase::STATUS_PENDING );
		$first->save();
		$second = ( new Purchase() )->set_checkout_id( 'reference-checkout' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'example' )->set_provider_reference( 'reference-only' )
			->set_buyer_email( 'second@example.test' )->set_buyer_name( 'Second Buyer' )->set_purchase_status( Purchase::STATUS_PENDING );
		$second->save();
		$missing = ( new Purchase() )->set_checkout_id( 'missing-checkout' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'example' )->set_provider_reference( 'missing-ref' )
			->set_purchase_status( Purchase::STATUS_PENDING );
		$missing->save();

		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( null );
		$issued = [];
		$licensing->expects( $this->exactly( 2 ) )->method( 'issue' )
			->willReturnCallback( static function ( PricingTier $tier, string $email, string $name, string $provider, string $reference ) use ( &$issued ) : License {
				$issued[] = [ $email, $name ];
				return ( new License() )->set_id( count( $issued ) )->set_tier_id( $tier->get_id() )->set_licensee_email( $email )->set_licensee_fullname( $name );
			} );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};
		$result = $fulfillment->process( SaleEvent::purchased( 'example', 'buyer-ref', 1, 'payer@example.test', 'Provider Name', checkout_id: 'buyer-checkout' ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'checkout@example.test', $result['license']->get_licensee_email() );
		$result = $fulfillment->process( SaleEvent::purchased( 'example', 'reference-only', 1, 'payer@example.test', 'Provider Name' ) );
		$this->assertIsArray( $result );
		$this->assertSame( [
			[ 'checkout@example.test', 'Checkout Buyer' ],
			[ 'second@example.test', 'Second Buyer' ],
		], $issued );
		$rejected = $fulfillment->process( SaleEvent::purchased( 'example', 'missing-ref', 1, 'payer@example.test', checkout_id: 'missing-checkout' ) );
		$this->assertInstanceOf( Exception::class, $rejected );
		$this->assertSame( 'missing_email', $rejected->get_error_code() );
		$this->assertSame( 0, Purchase::get_by_id( $missing->get_id() )?->get_license_id() );

		$urls = $this->createStub( URLManager::class );
		$delivery = new LicenseDelivery( $urls );
		$wrong = ( new License() )->set_id( 1 )->set_licensee_email( 'payer@example.test' );
		$blocked = $delivery->prepare( $wrong );
		$this->assertInstanceOf( Exception::class, $blocked );
		$this->assertSame( 'license_delivery_mismatch', $blocked->get_error_code() );
		$correct = $this->createStub( License::class );
		$correct->method( 'get_id' )->willReturn( 1 );
		$correct->method( 'get_licensee_email' )->willReturn( 'CHECKOUT@example.test' );
		$correct->method( 'get_app' )->willReturn( null );
		$this->assertSame( 'license_app_missing', $delivery->prepare( $correct )->get_error_code() );

		$legacy = ( new License() )->set_id( 3 )->set_tier_id( 1 )->set_licensee_email( 'payer@example.test' );
		$recorded = ( new PurchaseLedger() )->record_sale(
			SaleEvent::purchased( 'example', 'missing-ref', 1, 'payer@example.test', checkout_id: 'missing-checkout' ),
			$legacy,
			Purchase::STATUS_FULFILLED
		);
		$this->assertInstanceOf( Purchase::class, $recorded );
		$this->assertSame( '', $recorded->get_buyer_email(), 'An old license cannot fill in missing checkout details.' );
		$this->assertSame( 'license_delivery_mismatch', $delivery->prepare( $legacy )->get_error_code() );
	}

	#[RunInSeparateProcess]
	public function test_deleted_purchase_alias_still_routes_later_renewal_and_refund_to_license() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'deleted_alias_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE deleted_alias_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE deleted_alias_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE deleted_alias_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT)' );
		$db->exec( 'CREATE TABLE deleted_alias_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT, external_ref TEXT, status TEXT)' );
		$db->exec( 'CREATE TABLE deleted_alias_license_meta (id INTEGER PRIMARY KEY, license_id INTEGER, meta_key TEXT, meta_value TEXT)' );
		$db->exec( "INSERT INTO deleted_alias_pricing_tiers VALUES (1, 0, 'Tier')" );
		( new CreatePurchaseLedger( $db ) )->up();
		DataStore::set_database( $db );
		( new \ReflectionClass( DataStore::class ) )->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'deleted-alias' ) );
		$purchase = ( new Purchase() )->set_checkout_id( 'deleted-checkout' )->set_tier_id( 1 )
			->set_purchase_method( 'provider' )->set_provider_id( 'flutterwave' )
			->set_provider_reference( 'stable-license-reference' )->set_license_id( 50 )
			->set_purchase_status( Purchase::STATUS_FULFILLED );
		$purchase->save();
		$db->exec( "INSERT INTO deleted_alias_licenses VALUES (50, 1, 'flutterwave', 'stable-license-reference', 'active')" );
		PurchaseEvent::record( $purchase, 'sale_reference', body: 'provider-alias' );

		$this->assertTrue( Purchase::get_by_id( $purchase->get_id() )?->delete() ?? false );
		$this->assertSame( 50, PurchaseDeletion::license_id_for_reference( 'flutterwave', 'provider-alias' ) );

		$license = License::get_by_id( 50 );
		$this->assertNotNull( $license );
		$licensing = $this->createMock( LicensingService::class );
		$licensing->method( 'find_by_reference' )->willReturn( null );
		$licensing->expects( $this->once() )->method( 'extend' )->willReturn( true );
		$licensing->expects( $this->once() )->method( 'set_status' )->willReturn( true );
		$fulfillment = new class( $licensing, purchases: new PurchaseLedger() ) extends SaleFulfillment {
			protected function persist( License $license ) : true|Exception {
				return true;
			}
			protected function fire( SaleEvent $sale, License $license, string $outcome ) : void {}
		};

		$renewed = $fulfillment->process( SaleEvent::renewed(
			'flutterwave',
			'provider-alias',
			new \DateTimeImmutable( '+1 year', new \DateTimeZone( 'UTC' ) ),
			'renewal-1'
		) );
		$refunded = $fulfillment->process( SaleEvent::refunded( 'flutterwave', 'provider-alias', 'refund-1' ) );

		$this->assertIsArray( $renewed, $renewed instanceof Exception ? $renewed->get_error_message() : '' );
		$this->assertIsArray( $refunded, $refunded instanceof Exception ? $refunded->get_error_message() : '' );
		$this->assertSame( 50, $renewed['license']->get_id() );
		$this->assertSame( 50, $refunded['license']->get_id() );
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
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_buyer_email( 'buyer@example.test' )->set_purchase_status( Purchase::STATUS_PENDING );
		$purchase->save();
		PurchaseEvent::record( $purchase, 'checkout_browser_binding', body: $hash );
		PurchaseEvent::record( $purchase, 'hosted_checkout_expected_payment', body: '1250|USD' );

		$url_adapter = $this->createStub( URLManagerInterface::class );
		$url_adapter->method( 'url' )->willReturn( new URL( 'https://example.test/' ) );
		$url_adapter->method( 'assets_url' )->willReturn( new URL( 'https://example.test/asset.js' ) );
		$url_adapter->method( 'repository_url' )->willReturn( new URL( 'https://example.test/repository' ) );
		$url_adapter->method( 'document_download_url' )->willReturn( new URL( 'https://example.test/license' ) );
		$url_adapter->method( 'login_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) : URL => new URL( 'https://example.test/signup' . ( $query ? '?' . http_build_query( $query ) : '' ) ) );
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
		$license->method( 'get_tier_id' )->willReturn( 1 );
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
				$purchase = Purchase::get_by_checkout_id( $sale->checkout_id );
				if ( $purchase ) {
					$purchase->set_license_id( $license->get_id() )->set_purchase_status( Purchase::STATUS_FULFILLED )->save();
				}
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
		$this->assertStringContainsString( 'email=buyer%40example.test', ( new LicenseDelivery( $urls ) )->prepare( $license )['account_signup_url'] );
		$this->assertSame( 'no-store, private', $success->get_header( 'Cache-Control' ) );
		$repeat_sale = $fulfillment->process( $event );
		$this->assertIsArray( $repeat_sale, $repeat_sale instanceof Exception ? $repeat_sale->get_error_code() . ': ' . $repeat_sale->get_error_message() : '' );
		$this->assertSame( 'unchanged', $repeat_sale['outcome'] );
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
			->set_provider_id( 'example-pay' )->set_provider_reference( $id )->set_user_id( 7 )->set_buyer_email( 'buyer@example.test' )->set_purchase_status( Purchase::STATUS_PENDING );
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
