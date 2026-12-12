<?php
/**
 * The 0.2.12 monetization migration: tiers lose their provider, gain prices and offers.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Schema;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\DBPrism\Inspection\Inspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Schema\Migrations\CreatePurchaseLedger;
use SmartLicenseServer\Schema\Migrations\RedesignMonetization;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Utils\Format;

final class RedesignMonetizationTest extends TestCase {

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: ?array{amount_minor: int, currency: string}}>
	 */
	public static function prices() : array {
		return [
			'amount and currency' => [ [ 'amount' => '49.00', 'currency' => 'usd' ], [ 'amount_minor' => 4900, 'currency' => 'USD' ] ],
			'code and amount'     => [ [ 'price' => 'NGN 25,000' ], [ 'amount_minor' => 2500000, 'currency' => 'NGN' ] ],
			'symbol'              => [ [ 'price' => '$19.99' ], [ 'amount_minor' => 1999, 'currency' => 'USD' ] ],
			'amount then code'    => [ [ 'price' => '15 EUR' ], [ 'amount_minor' => 1500, 'currency' => 'EUR' ] ],
			'no currency'         => [ [ 'price' => '49' ], null ],
			'words'               => [ [ 'price' => 'Contact us' ], null ],
			'nothing'             => [ [], null ],
		];
	}

	/**
	 * @param array<string, mixed>                              $data
	 * @param ?array{amount_minor: int, currency: string}       $expected
	 */
	#[DataProvider( 'prices' )]
	public function test_old_provider_prices_are_read_when_unambiguous( array $data, ?array $expected ) : void {
		$price = RedesignMonetization::read_price( $data );

		$this->assertSame( $expected, null === $price ? null : [ 'amount_minor' => $price->amount_minor, 'currency' => $price->currency ] );
	}

	#[RunInSeparateProcess]
	public function test_up_moves_providers_to_offers_and_down_restores_them() : void {
		if ( ! extension_loaded( 'sqlite3' ) && ! extension_loaded( 'pdo_sqlite' ) ) {
			$this->markTestSkipped( 'Needs SQLite.' );
		}

		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		SchemaRegistry::instance()->set_prefix( 'redesign_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );

		// The 0.2.11 tables.
		$db->exec( 'CREATE TABLE redesign_apps (id INTEGER PRIMARY KEY, name TEXT)' );
		$db->exec( 'CREATE TABLE redesign_monetization (id INTEGER PRIMARY KEY, app_id INTEGER)' );
		$db->exec( 'CREATE TABLE redesign_licenses (id INTEGER PRIMARY KEY, tier_id INTEGER, provider_id TEXT)' );
		$db->exec( 'CREATE TABLE redesign_pricing_tiers (id INTEGER PRIMARY KEY, monetization_id INTEGER, name TEXT, term_unit TEXT, term_length INTEGER, max_sites INTEGER, features TEXT, provider_id VARCHAR(100), provider_data TEXT, status TEXT, created_at TEXT, updated_at TEXT)' );
		$db->exec( 'CREATE INDEX smliser_pricingtiers_provider_index ON redesign_pricing_tiers (provider_id)' );
		( new CreatePurchaseLedger( $db ) )->up();

		$db->insert( 'redesign_pricing_tiers', [ 'id' => 1, 'monetization_id' => 1, 'name' => 'Annual', 'term_unit' => 'year', 'term_length' => 1, 'max_sites' => 1, 'features' => '', 'provider_id' => 'local', 'provider_data' => Format::encode( [ 'price' => '$49.00', 'instructions' => 'Pay to bank' ], Format::ENCODING_PHP ), 'status' => 'active' ] );
		$db->insert( 'redesign_pricing_tiers', [ 'id' => 2, 'monetization_id' => 1, 'name' => 'Monthly', 'term_unit' => 'month', 'term_length' => 1, 'max_sites' => 1, 'features' => '', 'provider_id' => 'flutterwave', 'provider_data' => Format::encode( [ 'amount' => '5000', 'currency' => 'NGN', 'payment_type' => 'subscription' ], Format::ENCODING_PHP ), 'status' => 'active' ] );
		$db->insert( 'redesign_pricing_tiers', [ 'id' => 3, 'monetization_id' => 1, 'name' => 'Store', 'term_unit' => 'year', 'term_length' => 1, 'max_sites' => 1, 'features' => '', 'provider_id' => 'remote:abc', 'provider_data' => Format::encode( [ 'price' => 'Ask the store' ], Format::ENCODING_PHP ), 'status' => 'active' ] );

		$columns = $db->get_results( 'PRAGMA table_info(redesign_purchases)' );
		$this->assertNotEmpty( $columns );
		$db->insert( 'redesign_purchases', array_intersect_key(
			[ 'id' => 9, 'checkout_id' => str_repeat( 'c', 32 ), 'purchase_method' => 'provider', 'provider_id' => 'flutterwave', 'tier_id' => 2, 'buyer_email' => 'ada@example.test', 'status' => 'fulfilled', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ],
			array_flip( array_column( $columns, 'name' ) )
		) );
		$db->insert( 'redesign_purchase_events', [ 'purchase_id' => 9, 'event_type' => 'checkout_browser_binding', 'body' => str_repeat( 'b', 64 ), 'sent_to_buyer' => 0, 'created_at' => '2026-01-01 00:00:00' ] );

		$migration = new RedesignMonetization( $db );
		$migration->up();

		$tiers = array_column( $db->get_results( 'SELECT * FROM redesign_pricing_tiers ORDER BY id' ), null, 'id' );
		$this->assertArrayNotHasKey( 'provider_id', $tiers[1] );
		$this->assertSame( [ [ 'amount_minor' => 4900, 'currency' => 'USD' ] ], json_decode( (string) $tiers[1]['prices'], true ) );
		$this->assertSame( [ [ 'amount_minor' => 500000, 'currency' => 'NGN' ] ], json_decode( (string) $tiers[2]['prices'], true ) );
		$this->assertSame( 1, (int) $tiers[2]['recurring'] );
		$this->assertSame( [], json_decode( (string) $tiers[3]['prices'], true ), 'An unreadable price is left out.' );

		$offers = $db->get_results( 'SELECT tier_id, provider_id, data FROM redesign_tier_offers ORDER BY tier_id' );
		$this->assertSame( [ 'local', 'flutterwave', 'remote:abc' ], array_column( $offers, 'provider_id' ) );
		$local = json_decode( (string) $offers[0]['data'], true );
		$this->assertSame( 'Pay to bank', $local['instructions'] ?? null );
		$this->assertArrayNotHasKey( 'price', $local, 'The price moved to the tier.' );

		$purchase = $db->get_row( 'SELECT status, browser_hash FROM redesign_purchases WHERE id = 9' );
		$this->assertSame( 'completed', $purchase['status'] );
		$this->assertSame( str_repeat( 'b', 64 ), $purchase['browser_hash'] );

		// Running it again changes nothing.
		$migration->up();
		$this->assertCount( 3, $db->get_results( 'SELECT id FROM redesign_tier_offers' ) );

		$migration->down();

		$inspector = new Inspector( $db );
		$this->assertFalse( $inspector->table_exists( 'redesign_tier_offers' ) );
		$tiers = array_column( $db->get_results( 'SELECT * FROM redesign_pricing_tiers ORDER BY id' ), null, 'id' );
		$this->assertArrayNotHasKey( 'prices', $tiers[1] );
		$this->assertSame( 'local', $tiers[1]['provider_id'] );
		$this->assertSame( 'flutterwave', $tiers[2]['provider_id'] );
		$restored = Format::decode( $tiers[1]['provider_data'] );
		$this->assertSame( 'Pay to bank', $restored['instructions'] );
		$this->assertSame( 'USD', $restored['currency'] );
		$this->assertSame( 'fulfilled', $db->get_row( 'SELECT status FROM redesign_purchases WHERE id = 9' )['status'] );
	}
}
