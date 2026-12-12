<?php
/**
 * Redesign monetization migration class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Migrations
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

use Callismart\DBPrism\Inspection\Inspector;
use Callismart\DBPrism\Migrations\AbstractMigration;
use Callismart\DBPrism\Migrations\Contracts\ReversibleMigrationInterface;
use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use RuntimeException;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Schema\Definitions\PricingTierSchema;
use SmartLicenseServer\Schema\Definitions\PurchaseEventsSchema;
use SmartLicenseServer\Schema\Definitions\PurchasesSchema;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Utils\Format;

/**
 * Unbind pricing tiers from providers (schema 0.2.12).
 *
 * Up:
 *  - Creates the tier offers table and moves each tier's provider and its
 *    data into an offer.
 *  - Gives tiers a price list, a pricing (free or paid), a recurring flag
 *    and a start date. Prices are read from the provider data: an
 *    `amount` and `currency`, or a `price` text such as "USD 49" or
 *    "$49.00". A price that cannot be read is left out: the tier is then not
 *    for sale on this server until its owner adds a price. A
 *    `payment_type` of "subscription" makes the tier recurring.
 *  - Drops the tiers' `provider_id` and `provider_data`.
 *  - Adds to purchases what recurring billing and renewals need
 *    (`subscription_reference`, `recurring`, `renews_license_id`), the
 *    license template snapshot (`terms`) and the guest browser binding
 *    (`browser_hash`, moved out of the purchase history).
 *  - Adds `reference` to purchase events.
 *
 * Down restores the tiers' provider from their first offer (other offers
 * are lost) and drops what up added.
 */
final class RedesignMonetization extends AbstractMigration implements ReversibleMigrationInterface {

	/** Purchase columns added by this migration. */
	private const PURCHASE_COLUMNS = [ 'subscription_reference', 'recurring', 'renews_license_id', 'terms', 'browser_hash' ];

	/** Pricing tier columns added by this migration. */
	private const TIER_COLUMNS = [ 'pricing', 'prices', 'recurring', 'starts_at' ];

	/** Purchase indexes added by this migration: name => columns. */
	private const PURCHASE_INDEXES = [
		'smliser_purchases_subscription_index'   => [ 'provider_id', 'subscription_reference' ],
		'smliser_purchases_renews_license_index' => [ 'renews_license_id' ],
	];

	/** Purchase statuses of 0.2.11 that 0.2.12 names differently: old => new. */
	private const STATUSES = [
		'approved'   => 'completed',
		'fulfilled'  => 'completed',
		'processing' => 'pending',
		'expired'    => 'failed',
	];

	/** Currency symbols read from a price text. */
	private const SYMBOLS = [ '$' => 'USD', '€' => 'EUR', '£' => 'GBP', '₦' => 'NGN', '₹' => 'INR', '₵' => 'GHS' ];

	public static function get_description() : string {
		return smliser__( 'Let several providers sell each pricing tier at its own prices' );
	}

	public function up() : void {
		$tiers     = TableName::PRICING_TIERS->table();
		$purchases = TableName::PURCHASES->table();
		$events    = TableName::PURCHASE_EVENTS->table();
		$inspector = new Inspector( $this->database() );
		$offers    = SchemaRegistry::instance()->get_table( TableName::TIER_OFFERS );

		if ( null === $offers ) {
			throw new RuntimeException( 'The tier offers schema is not registered.' );
		}

		if ( ! $inspector->table_exists( $offers->get_name() ) ) {
			$this->table( $offers->get_name() )->create( static function ( $create ) use ( $offers ) : void {
				$create->add_columns( $offers->get_columns() )->add_constraints( $offers->get_constraints() );
			} );
		}

		foreach ( self::TIER_COLUMNS as $name ) {
			if ( ! $this->column( $tiers )->exists( $name ) ) {
				$this->column( $tiers )->add( self::schema_column( PricingTierSchema::get_columns(), $name ) );
			}
		}

		if ( $this->column( $tiers )->exists( 'provider_id' ) ) {
			$this->move_providers_to_offers();
			$this->index( $tiers )->drop( 'smliser_pricingtiers_provider_index' );
			$this->column( $tiers )->drop( 'provider_data' );
			$this->column( $tiers )->drop( 'provider_id' );
		}

		foreach ( self::PURCHASE_COLUMNS as $name ) {
			if ( ! $this->column( $purchases )->exists( $name ) ) {
				$this->column( $purchases )->add( self::schema_column( PurchasesSchema::get_columns(), $name ) );
			}
		}

		foreach ( self::PURCHASE_INDEXES as $name => $columns ) {
			if ( ! $this->index( $purchases )->exists( $name ) ) {
				$this->index( $purchases )->create( $name, ...$columns );
			}
		}

		if ( ! $this->column( $events )->exists( 'reference' ) ) {
			$this->column( $events )->add( self::schema_column( PurchaseEventsSchema::get_columns(), 'reference' ) );
		}

		if ( ! $this->index( $events )->exists( 'smliser_purchase_events_reference_index' ) ) {
			$this->index( $events )->create( 'smliser_purchase_events_reference_index', 'provider_id', 'reference' );
		}

		$this->move_browser_bindings();
		$this->rename_statuses( self::STATUSES );
	}

	public function down() : void {
		$tiers     = TableName::PRICING_TIERS->table();
		$purchases = TableName::PURCHASES->table();
		$events    = TableName::PURCHASE_EVENTS->table();
		$offers    = TableName::TIER_OFFERS->table();
		$inspector = new Inspector( $this->database() );

		$this->index( $events )->drop( 'smliser_purchase_events_reference_index' );
		$this->column( $events )->drop( 'reference' );

		foreach ( array_keys( self::PURCHASE_INDEXES ) as $name ) {
			$this->index( $purchases )->drop( $name );
		}

		if ( $this->column( $purchases )->exists( 'browser_hash' ) ) {
			$this->restore_browser_bindings();
		}

		$this->restore_statuses();

		foreach ( self::PURCHASE_COLUMNS as $name ) {
			$this->column( $purchases )->drop( $name );
		}

		if ( ! $this->column( $tiers )->exists( 'provider_id' ) ) {
			$this->column( $tiers )->add( Column::make( 'provider_id' )->type( ColumnType::VARCHAR )->size( 100 ) );
			$this->column( $tiers )->add( Column::make( 'provider_data' )->type( ColumnType::TEXT ) );
			$this->index( $tiers )->create( 'smliser_pricingtiers_provider_index', 'provider_id' );

			if ( $inspector->table_exists( $offers ) ) {
				$this->restore_providers_from_offers();
			}
		}

		foreach ( self::TIER_COLUMNS as $name ) {
			$this->column( $tiers )->drop( $name );
		}

		if ( $inspector->table_exists( $offers ) ) {
			$this->table( $offers )->drop();
		}
	}

	/**
	 * Turn each tier's provider into an offer, and its price into the price list.
	 *
	 * @return void
	 */
	private function move_providers_to_offers() : void {
		$db     = $this->database();
		$tiers  = TableName::PRICING_TIERS->table();
		$offers = TableName::TIER_OFFERS->table();
		$now    = gmdate( 'Y-m-d H:i:s' );

		foreach ( $this->rows( "SELECT id, provider_id, provider_data FROM {$tiers}" ) as $row ) {
			$provider_id = trim( (string) ( $row['provider_id'] ?? '' ) );
			$data        = Format::decode( $row['provider_data'] ?? null );
			$data        = is_array( $data ) ? $data : [];
			$price       = self::read_price( $data );
			$update      = [
				'pricing'   => 'paid',
				'prices'    => json_encode( null === $price ? [] : [ $price->to_array() ], JSON_THROW_ON_ERROR ),
				'recurring' => 'subscription' === ( $data['payment_type'] ?? '' ) ? 1 : 0,
			];

			if ( false === $db->update( $tiers, $update, [ 'id' => (int) $row['id'] ] ) ) {
				throw new RuntimeException( sprintf( 'Could not update pricing tier %d: %s', (int) $row['id'], $db->get_last_error() ) );
			}

			if ( '' === $provider_id ) {
				continue;
			}

			$exists = $this->rows(
				"SELECT id FROM {$offers} WHERE tier_id = ? AND provider_id = ?",
				[ (int) $row['id'], $provider_id ]
			);

			if ( [] !== $exists ) {
				continue;
			}

			$inserted = $db->insert( $offers, [
				'tier_id'     => (int) $row['id'],
				'provider_id' => $provider_id,
				'data'        => json_encode( self::offer_data( $provider_id, $data ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'created_at'  => $now,
				'updated_at'  => $now,
			] );

			if ( false === $inserted ) {
				throw new RuntimeException( sprintf( 'Could not create the offer of pricing tier %d: %s', (int) $row['id'], $db->get_last_error() ) );
			}
		}
	}

	/**
	 * Put each tier's first offer back as its provider.
	 *
	 * @return void
	 */
	private function restore_providers_from_offers() : void {
		$db     = $this->database();
		$tiers  = TableName::PRICING_TIERS->table();
		$offers = TableName::TIER_OFFERS->table();

		foreach ( $this->rows( "SELECT id, prices FROM {$tiers}" ) as $tier ) {
			$offer = $this->rows( "SELECT provider_id, data FROM {$offers} WHERE tier_id = ? ORDER BY id ASC", [ (int) $tier['id'] ] )[0] ?? null;

			if ( null === $offer ) {
				continue;
			}

			$data   = json_decode( (string) ( $offer['data'] ?? '' ), true );
			$data   = is_array( $data ) ? $data : [];
			$prices = json_decode( (string) ( $tier['prices'] ?? '' ), true );
			$price  = Price::from_array( is_array( $prices ) ? ( $prices[0] ?? null ) : null );

			if ( null !== $price && ! str_starts_with( (string) $offer['provider_id'], 'remote:' ) ) {
				$data += [ 'price' => $price->format(), 'amount' => $price->to_decimal(), 'currency' => $price->currency ];
			}

			$saved = $db->update( $tiers, [
				'provider_id'   => (string) $offer['provider_id'],
				'provider_data' => Format::encode( $data, Format::ENCODING_PHP ),
			], [ 'id' => (int) $tier['id'] ] );

			if ( false === $saved ) {
				throw new RuntimeException( sprintf( 'Could not restore the provider of pricing tier %d: %s', (int) $tier['id'], $db->get_last_error() ) );
			}
		}
	}

	/**
	 * Move guest browser bindings from the purchase history onto the purchase.
	 *
	 * @return void
	 */
	private function move_browser_bindings() : void {
		$db        = $this->database();
		$purchases = TableName::PURCHASES->table();
		$events    = TableName::PURCHASE_EVENTS->table();

		foreach ( $this->rows( "SELECT purchase_id, body FROM {$events} WHERE event_type = ? ORDER BY id ASC", [ 'checkout_browser_binding' ] ) as $row ) {
			$hash = (string) ( $row['body'] ?? '' );

			if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
				continue;
			}

			$db->update( $purchases, [ 'browser_hash' => $hash ], [ 'id' => (int) $row['purchase_id'] ] );
		}
	}

	/**
	 * Write the browser bindings back as purchase events, where the 0.2.11 code reads them.
	 *
	 * @return void
	 */
	private function restore_browser_bindings() : void {
		$db        = $this->database();
		$purchases = TableName::PURCHASES->table();
		$events    = TableName::PURCHASE_EVENTS->table();

		foreach ( $this->rows( "SELECT id, browser_hash, created_at FROM {$purchases} WHERE browser_hash IS NOT NULL" ) as $row ) {
			$known = $this->rows( "SELECT id FROM {$events} WHERE purchase_id = ? AND event_type = ?", [ (int) $row['id'], 'checkout_browser_binding' ] );

			if ( [] !== $known ) {
				continue;
			}

			$db->insert( $events, [
				'purchase_id'   => (int) $row['id'],
				'event_type'    => 'checkout_browser_binding',
				'body'          => (string) $row['browser_hash'],
				'sent_to_buyer' => 0,
				'created_at'    => (string) ( $row['created_at'] ?? gmdate( 'Y-m-d H:i:s' ) ),
			] );
		}
	}

	/**
	 * Rename purchase statuses.
	 *
	 * @param array<string, string> $map Old => new.
	 * @return void
	 */
	private function rename_statuses( array $map ) : void {
		$db        = $this->database();
		$purchases = TableName::PURCHASES->table();

		foreach ( $map as $old => $new ) {
			if ( false === $db->update( $purchases, [ 'status' => $new ], [ 'status' => $old ] ) ) {
				throw new RuntimeException( sprintf( 'Could not rename the purchase status "%s": %s', $old, $db->get_last_error() ) );
			}
		}
	}

	/**
	 * Give completed purchases back the status 0.2.11 used for them.
	 *
	 * @return void
	 */
	private function restore_statuses() : void {
		$db        = $this->database();
		$purchases = TableName::PURCHASES->table();

		foreach ( [ 'manual' => 'approved', 'provider' => 'fulfilled' ] as $method => $status ) {
			if ( false === $db->update( $purchases, [ 'status' => $status ], [ 'status' => 'completed', 'purchase_method' => $method ] ) ) {
				throw new RuntimeException( sprintf( 'Could not restore the purchase status "%s": %s', $status, $db->get_last_error() ) );
			}
		}
	}

	/**
	 * The price a provider's tier data held.
	 *
	 * @param array<string, mixed> $data
	 * @return Price|null Null when there is none, it is zero, or it cannot be read.
	 */
	public static function read_price( array $data ) : ?Price {
		if ( isset( $data['amount'], $data['currency'] ) && is_scalar( $data['amount'] ) && is_string( $data['currency'] ) ) {
			$price = Price::from_decimal( (string) $data['amount'], $data['currency'] );

			return null !== $price && ! $price->is_zero() ? $price : null;
		}

		$text = trim( (string) ( is_scalar( $data['price'] ?? null ) ? $data['price'] : '' ) );

		if ( '' === $text ) {
			return null;
		}

		$price = null;

		if ( preg_match( '/^([A-Za-z]{3})\s*([\d][\d.,\s]*)$/u', $text, $m ) ) {
			$price = Price::from_decimal( $m[2], $m[1] );
		} elseif ( preg_match( '/^([\d][\d.,\s]*)\s*([A-Za-z]{3})$/u', $text, $m ) ) {
			$price = Price::from_decimal( $m[1], $m[2] );
		} else {
			foreach ( self::SYMBOLS as $symbol => $currency ) {
				if ( preg_match( '/^' . preg_quote( $symbol, '/' ) . '\s*([\d][\d.,\s]*)$/u', $text, $m ) ) {
					$price = Price::from_decimal( $m[1], $currency );
					break;
				}
			}
		}

		return null !== $price && ! $price->is_zero() ? $price : null;
	}

	/**
	 * A provider's tier data as offer fields: the price moves to the tier.
	 *
	 * A remote store keeps its displayed price: it sells at its own.
	 *
	 * @param string               $provider_id
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private static function offer_data( string $provider_id, array $data ) : array {
		if ( str_starts_with( $provider_id, 'remote:' ) ) {
			unset( $data['service_account'] );
			return $data;
		}

		foreach ( [ 'price', 'amount', 'currency', 'payment_type', 'interval' ] as $key ) {
			unset( $data[ $key ] );
		}

		return $data;
	}

	/**
	 * Read rows, or fail the migration.
	 *
	 * @param string       $sql
	 * @param list<mixed>  $bindings
	 * @return list<array<string, mixed>>
	 */
	private function rows( string $sql, array $bindings = [] ) : array {
		$rows = $this->database()->get_results( $sql, $bindings );

		if ( ! is_array( $rows ) ) {
			throw new RuntimeException( sprintf( 'Could not read monetization data: %s', $this->database()->get_last_error() ) );
		}

		return array_values( $rows );
	}

	/**
	 * A column from a schema definition.
	 *
	 * @param list<Column> $columns
	 * @param string       $name
	 * @return Column
	 */
	private static function schema_column( array $columns, string $name ) : Column {
		foreach ( $columns as $column ) {
			if ( $name === $column->name ) {
				return $column;
			}
		}

		throw new RuntimeException( sprintf( 'The schema does not define "%s".', $name ) );
	}
}
