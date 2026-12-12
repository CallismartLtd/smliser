<?php
/**
 * Tier offer class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use Callismart\DBPrism\Database;
use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Schema\TableName;

/**
 * A provider selling a pricing tier.
 *
 * A tier has one offer per provider that sells it. The offer holds what
 * that provider needs to sell the tier (a plan ID, a store link): its
 * shape is the provider's (MonetizationProviderInterface::get_offer_schema()).
 *
 * The provider ID is the full ID: "flutterwave", or "remote:<service
 * account ID>" for a remote store, since each service account is a seller
 * of its own (MonetizationRegistry::make_provider_id()).
 *
 * Offers are saved with their tier (PricingTier::save()).
 */
final class TierOffer extends DataStore {

	/**
	 * @param string               $provider_id The full provider ID.
	 * @param array<string, mixed> $data        The provider's fields for the tier.
	 * @param int                  $tier_id     The tier; 0 until the tier is saved.
	 */
	public function __construct(
		private string $provider_id,
		private array $data = [],
		private int $tier_id = 0
	) {}

	/**
	 * The full provider ID, with its channel when it has one.
	 *
	 * @return string
	 */
	public function get_provider_id() : string {
		return $this->provider_id;
	}

	/**
	 * The registered provider's ID: the part before the channel ("remote").
	 *
	 * @return string
	 */
	public function get_provider_type() : string {
		return MonetizationRegistry::parse_provider_id( $this->provider_id )['provider'];
	}

	/**
	 * The channel: the part after the provider ("<service account ID>"); empty for none.
	 *
	 * @return string
	 */
	public function get_channel() : string {
		return MonetizationRegistry::parse_provider_id( $this->provider_id )['channel'];
	}

	/**
	 * The provider's fields for the tier.
	 *
	 * @return array<string, mixed>
	 */
	public function get_data() : array {
		return $this->data;
	}

	/**
	 * One of the provider's fields.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ) : mixed {
		return $this->data[ $key ] ?? $default;
	}

	/**
	 * The tier ID.
	 *
	 * @return int
	 */
	public function get_tier_id() : int {
		return $this->tier_id;
	}

	/**
	 * A copy for another tier.
	 *
	 * @param int $tier_id
	 * @return static
	 */
	public function for_tier( int $tier_id ) : static {
		return new static( $this->provider_id, $this->data, $tier_id );
	}

	/*
	|---------
	| STORAGE
	|---------
	*/

	/**
	 * The offers of a tier, in the order they were added.
	 *
	 * @param int $tier_id
	 * @return list<static>
	 */
	public static function get_for_tier( int $tier_id ) : array {
		if ( $tier_id <= 0 ) {
			return [];
		}

		$sql = static::query()->select( '*' )->from( TableName::TIER_OFFERS->table() )
			->where( 'tier_id', '=', $tier_id )
			->order_by( 'id', 'ASC' );

		return array_map( [ static::class, 'from_row' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );
	}

	/**
	 * The IDs of the tiers a provider sells.
	 *
	 * @param string $provider_id The full provider ID.
	 * @return list<int> In ascending order.
	 */
	public static function tier_ids_for_provider( string $provider_id ) : array {
		if ( '' === $provider_id ) {
			return [];
		}

		$sql = static::query()->select( 'tier_id' )->from( TableName::TIER_OFFERS->table() )
			->where( 'provider_id', '=', $provider_id )
			->order_by( 'tier_id', 'ASC' );

		return array_map( 'intval', array_column( static::$DB->get_results( $sql->build(), $sql->get_bindings() ), 'tier_id' ) );
	}

	/**
	 * Replace a tier's offers. Called inside PricingTier::save()'s transaction.
	 *
	 * @param Database      $db
	 * @param int           $tier_id
	 * @param list<static>  $offers
	 * @return void
	 * @throws DatabaseException When the database refuses a write.
	 */
	public static function replace_for_tier( Database $db, int $tier_id, array $offers ) : void {
		if ( false === $db->delete( TableName::TIER_OFFERS->table(), [ 'tier_id' => $tier_id ] ) ) {
			throw new DatabaseException( 'delete_failed', $db->get_last_error() );
		}

		$now = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' );

		foreach ( $offers as $offer ) {
			$result = $db->insert( TableName::TIER_OFFERS->table(), [
				'tier_id'     => $tier_id,
				'provider_id' => $offer->get_provider_id(),
				'data'        => json_encode( $offer->get_data(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'created_at'  => $now,
				'updated_at'  => $now,
			] );

			if ( false === $result ) {
				throw new DatabaseException( 'insert_failed', $db->get_last_error() );
			}
		}
	}

	/**
	 * Build an offer from a stored row.
	 *
	 * @param array<string, mixed> $row
	 * @return static
	 */
	public static function from_row( array $row ) : static {
		$data = json_decode( (string) ( $row['data'] ?? '' ), true );

		return new static( (string) ( $row['provider_id'] ?? '' ), is_array( $data ) ? $data : [], (int) ( $row['tier_id'] ?? 0 ) );
	}
}
