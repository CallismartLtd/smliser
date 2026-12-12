<?php
/**
 * Pricing tier class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use Callismart\DBPrism\Database;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Utils\DatePropertyAwareTrait;
use SmartLicenseServer\Utils\Format;
use SmartLicenseServer\Utils\SanitizeAwareTrait;

/**
 * One thing an app sells: a license template and its pricing.
 *
 * The tier is the bridge between selling and issuing:
 *
 *  - The **template** (term, sites, features, start date) is what a license
 *    issued from the tier starts with (to_license_contract()). Changing a
 *    tier never changes licenses already issued.
 *  - The **pricing** is either free, or a price list with one price per
 *    currency. On-site providers charge these prices; remote stores charge
 *    their own and only use the template.
 *  - The **offers** (TierOffer) are the providers that sell the tier, each
 *    with its own fields for it. A tier is not bound to one provider: every
 *    provider with an offer is listed at checkout and the buyer chooses.
 *
 * A tier that licenses were issued from is archived, not deleted. An
 * archived tier sells nothing; its licenses keep working.
 */
class PricingTier extends DataStore {
	use SanitizeAwareTrait, DatePropertyAwareTrait;

	/** A license that never ends. */
	public const TERM_LIFETIME = 'lifetime';

	/** A term of N days. */
	public const TERM_DAY = 'day';

	/** A term of N calendar months. */
	public const TERM_MONTH = 'month';

	/** A term of N calendar years. */
	public const TERM_YEAR = 'year';

	/** The tier is for sale. */
	public const STATUS_ACTIVE = 'active';

	/** The tier sells nothing; licenses issued from it are unaffected. */
	public const STATUS_ARCHIVED = 'archived';

	/** Licenses are given away: no price, no provider. */
	public const PRICING_FREE = 'free';

	/** Licenses are sold at the tier's prices. */
	public const PRICING_PAID = 'paid';

	/** The number of sites that means "unlimited". */
	public const UNLIMITED_SITES = -1;

	protected int $id = 0;

	protected int $monetization_id = 0;

	protected string $name = '';

	/** One of the TERM_* constants. */
	protected string $term_unit = self::TERM_LIFETIME;

	/** The number of term units; 1 for a lifetime term. */
	protected int $term_length = 1;

	/** Sites per license; UNLIMITED_SITES for no limit. */
	protected int $max_sites = 1;

	/** @var list<string> */
	protected array $features = [];

	/** One of the PRICING_* constants. */
	protected string $pricing = self::PRICING_PAID;

	/** @var array<string, Price> Currency code => price, in the order they were given. */
	protected array $prices = [];

	/** Whether on-site providers bill every term by themselves, where they can. */
	protected bool $recurring = false;

	/** Licenses issued before this date start on it; null for none. */
	protected ?DateTimeImmutable $starts_at = null;

	/** One of the STATUS_* constants. */
	protected string $status = self::STATUS_ACTIVE;

	protected ?DateTimeImmutable $created_at = null;

	protected ?DateTimeImmutable $updated_at = null;

	/** @var list<TierOffer>|null Loaded on first use. */
	protected ?array $offers = null;

	public function __construct() {}

	/*
	|---------
	| GETTERS
	|---------
	*/

	public function get_id() : int {
		return $this->id;
	}

	public function get_monetization_id() : int {
		return $this->monetization_id;
	}

	public function get_name() : string {
		return $this->name;
	}

	public function get_term_unit() : string {
		return $this->term_unit;
	}

	/**
	 * The number of term units; 0 for a lifetime term.
	 *
	 * @return int
	 */
	public function get_term_length() : int {
		return $this->is_lifetime() ? 0 : $this->term_length;
	}

	public function get_max_sites() : int {
		return $this->max_sites;
	}

	/**
	 * @return list<string>
	 */
	public function get_features() : array {
		return $this->features;
	}

	/**
	 * PRICING_FREE or PRICING_PAID.
	 *
	 * @return string
	 */
	public function get_pricing() : string {
		return $this->pricing;
	}

	/**
	 * Whether licenses from this tier are free.
	 *
	 * @return bool
	 */
	public function is_free() : bool {
		return static::PRICING_FREE === $this->pricing;
	}

	/**
	 * The price list; empty for a free tier.
	 *
	 * @return array<string, Price> Currency code => price.
	 */
	public function get_prices() : array {
		return $this->is_free() ? [] : $this->prices;
	}

	/**
	 * The price in one currency.
	 *
	 * @param string $currency An ISO 4217 code.
	 * @return Price|null Null when the tier has no price in it.
	 */
	public function get_price( string $currency ) : ?Price {
		return $this->get_prices()[ strtoupper( $currency ) ] ?? null;
	}

	/**
	 * Whether on-site providers that support it bill every term by themselves.
	 *
	 * Only a paid tier with a term recurs.
	 *
	 * @return bool
	 */
	public function is_recurring() : bool {
		return $this->recurring && ! $this->is_free() && ! $this->is_lifetime();
	}

	/**
	 * The date licenses issued before it start on; null for none.
	 *
	 * @return DateTimeImmutable|null
	 */
	public function get_starts_at() : ?DateTimeImmutable {
		return $this->starts_at;
	}

	public function get_status() : string {
		return $this->status;
	}

	public function get_created_at() : ?DateTimeImmutable {
		return $this->created_at;
	}

	public function get_updated_at() : ?DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * The providers that sell this tier.
	 *
	 * @return list<TierOffer>
	 */
	public function get_offers() : array {
		if ( null === $this->offers ) {
			$this->offers = TierOffer::get_for_tier( $this->id );
		}

		return $this->offers;
	}

	/**
	 * The offer of one provider.
	 *
	 * @param string $provider_id The full provider ID ("remote:<account ID>" for a remote store).
	 * @return TierOffer|null
	 */
	public function get_offer( string $provider_id ) : ?TierOffer {
		foreach ( $this->get_offers() as $offer ) {
			if ( $offer->get_provider_id() === $provider_id ) {
				return $offer;
			}
		}

		return null;
	}

	/*
	|---------
	| SETTERS
	|---------
	*/

	public function set_id( $id ) : static {
		$this->id = static::sanitize_int( $id );
		return $this;
	}

	public function set_monetization_id( $monetization_id ) : static {
		$this->monetization_id = static::sanitize_int( $monetization_id );
		return $this;
	}

	public function set_name( $name ) : static {
		$this->name = static::sanitize_text( $name );
		return $this;
	}

	/**
	 * @param string $unit   One of the TERM_* constants.
	 * @param int    $length At least 1; ignored for a lifetime term.
	 * @throws InvalidArgumentException
	 */
	public function set_term( string $unit, int $length = 1 ) : static {
		$unit = strtolower( trim( $unit ) );

		if ( ! in_array( $unit, static::get_term_units(), true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown term unit "%s". Use one of: %s.', $unit, implode( ', ', static::get_term_units() ) ) );
		}

		if ( static::TERM_LIFETIME !== $unit && $length < 1 ) {
			throw new InvalidArgumentException( 'The term length must be at least 1.' );
		}

		$this->term_unit   = $unit;
		$this->term_length = static::TERM_LIFETIME === $unit ? 1 : $length;
		return $this;
	}

	/**
	 * @param int|string $max_sites At least 1, or UNLIMITED_SITES.
	 * @throws InvalidArgumentException
	 */
	public function set_max_sites( $max_sites ) : static {
		$max_sites = (int) $max_sites;

		if ( static::UNLIMITED_SITES !== $max_sites && $max_sites < 1 ) {
			throw new InvalidArgumentException( 'The number of sites must be at least 1, or -1 for unlimited.' );
		}

		$this->max_sites = $max_sites;
		return $this;
	}

	/**
	 * @param array<mixed> $features
	 */
	public function set_features( array $features ) : static {
		$this->features = static::normalize_features( $features );
		return $this;
	}

	/**
	 * Make the tier free, or paid at the given prices.
	 *
	 * @param string      $pricing PRICING_FREE or PRICING_PAID.
	 * @param list<Price> $prices  For a paid tier: at most one per currency. A paid
	 *                             tier without prices is not for sale.
	 * @throws InvalidArgumentException On an unknown pricing, a repeated currency or a zero price.
	 */
	public function set_pricing( string $pricing, array $prices = [] ) : static {
		if ( ! in_array( $pricing, [ static::PRICING_FREE, static::PRICING_PAID ], true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown pricing "%s".', $pricing ) );
		}

		$list = [];

		foreach ( static::PRICING_PAID === $pricing ? $prices : [] as $price ) {
			if ( ! $price instanceof Price ) {
				throw new InvalidArgumentException( 'Prices must be Price objects.' );
			}

			if ( isset( $list[ $price->currency ] ) ) {
				throw new InvalidArgumentException( sprintf( 'The currency %s is listed twice.', $price->currency ) );
			}

			if ( $price->is_zero() ) {
				throw new InvalidArgumentException( 'A paid price must be more than zero; make the tier free instead.' );
			}

			$list[ $price->currency ] = $price;
		}

		$this->pricing = $pricing;
		$this->prices  = $list;
		return $this;
	}

	public function set_recurring( bool $recurring ) : static {
		$this->recurring = $recurring;
		return $this;
	}

	/**
	 * @param string|DateTimeImmutable|null $date Null or empty for none.
	 */
	public function set_starts_at( string|DateTimeImmutable|null $date ) : static {
		if ( null === $date || '' === $date ) {
			$this->starts_at = null;
			return $this;
		}

		return $this->set_date_prop( $date, 'starts_at' );
	}

	/**
	 * @param string $status One of the STATUS_* constants.
	 * @throws InvalidArgumentException
	 */
	public function set_status( string $status ) : static {
		if ( ! in_array( $status, [ static::STATUS_ACTIVE, static::STATUS_ARCHIVED ], true ) ) {
			throw new InvalidArgumentException( sprintf( 'Unknown pricing tier status "%s".', $status ) );
		}

		$this->status = $status;
		return $this;
	}

	public function set_created_at( string|DateTimeImmutable|null $date ) : static {
		return $this->set_date_prop( $date, 'created_at' );
	}

	public function set_updated_at( string|DateTimeImmutable|null $date ) : static {
		return $this->set_date_prop( $date, 'updated_at' );
	}

	/**
	 * Replace the offers; saved with the tier.
	 *
	 * @param list<TierOffer> $offers At most one per provider ID.
	 * @throws InvalidArgumentException When a provider is listed twice.
	 */
	public function set_offers( array $offers ) : static {
		$seen = [];

		foreach ( $offers as $offer ) {
			if ( ! $offer instanceof TierOffer ) {
				throw new InvalidArgumentException( 'Offers must be TierOffer objects.' );
			}

			if ( isset( $seen[ $offer->get_provider_id() ] ) ) {
				throw new InvalidArgumentException( sprintf( 'The provider %s is listed twice.', $offer->get_provider_id() ) );
			}

			$seen[ $offer->get_provider_id() ] = true;
		}

		$this->offers = array_values( $offers );
		return $this;
	}

	/*
	|---------
	| STORAGE
	|---------
	*/

	/**
	 * Save the tier and its offers.
	 *
	 * @return bool True on success.
	 * @throws DatabaseException When the database refuses a write.
	 */
	public function save() : bool {
		return static::$DB->transactional( function( Database $db ) {
			$now  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
			$data = [
				'monetization_id' => $this->monetization_id,
				'name'            => $this->name,
				'term_unit'       => $this->term_unit,
				'term_length'     => $this->term_length,
				'max_sites'       => $this->max_sites,
				'features'        => Format::encode( $this->features, Format::ENCODING_PHP ),
				'pricing'         => $this->pricing,
				'prices'          => json_encode( array_values( array_map( static fn ( Price $p ) : array => $p->to_array(), $this->get_prices() ) ), JSON_THROW_ON_ERROR ),
				'recurring'       => $this->recurring ? 1 : 0,
				'starts_at'       => $this->starts_at?->format( 'Y-m-d H:i:s' ),
				'status'          => $this->status,
				'updated_at'      => $now->format( 'Y-m-d H:i:s' ),
			];

			$lock_sql = static::query()
				->select( 'id' )->from( TableName::PRICING_TIERS->table() )
				->where( 'id', '=', $this->get_id() )
				->limit( 1 )->lock_for_update();
			$id = (int) $db->get_var( $lock_sql->build(), $lock_sql->get_bindings() );

			if ( $id ) {
				$result = $db->update( TableName::PRICING_TIERS->table(), $data, [ 'id' => $id ] );
			} else {
				$data['created_at'] = $now->format( 'Y-m-d H:i:s' );
				$result             = $db->insert( TableName::PRICING_TIERS->table(), $data );
			}

			if ( false === $result ) {
				throw new DatabaseException( $id ? 'update_failed' : 'insert_failed', $db->get_last_error() );
			}

			if ( ! $id ) {
				$this->set_id( $result )->set_created_at( $now );
			}

			if ( null !== $this->offers ) {
				$this->offers = array_map( fn ( TierOffer $offer ) : TierOffer => $offer->for_tier( $this->id ), $this->offers );
				TierOffer::replace_for_tier( $db, $this->id, $this->offers );
			}

			$this->set_updated_at( $now );
			static::cache_invalidate();

			return true;
		} );
	}

	/**
	 * Delete the tier and its offers.
	 *
	 * A tier that licenses were issued from is not deleted; archive it.
	 *
	 * @return bool True when deleted; false when it does not exist or has licenses.
	 * @throws DatabaseException When the database refuses the delete.
	 */
	public function delete() : bool {
		if ( ! $this->id || $this->has_licenses() ) {
			return false;
		}

		return (bool) static::$DB->transactional( function( Database $db ) {
			TierOffer::replace_for_tier( $db, $this->id, [] );

			if ( false === $db->delete( TableName::PRICING_TIERS->table(), [ 'id' => $this->id ] ) ) {
				throw new DatabaseException( 'delete_failed', $db->get_last_error() );
			}

			static::cache_invalidate();
			return true;
		} );
	}

	/**
	 * @param int|string $id
	 * @return static|null
	 */
	public static function get_by_id( $id ) : ?static {
		$cache_key = static::make_cache_key( __METHOD__, [ $id ] );
		/** @var static|null|false $static */
		$static = static::cache_get( $cache_key );

		if ( false === $static ) {
			$data   = static::fetch_by( 'id', $id, TableName::PRICING_TIERS->table() );
			$static = $data ? static::from_array( $data ) : null;

			static::cache_set( $cache_key, $static );
		}

		// A cached copy may carry offers loaded by another request; load them fresh.
		if ( $static ) {
			$static = clone $static;
			$static->offers = null;
		}

		return $static;
	}

	/**
	 * @param int|string $monetization_id
	 * @return list<static> Ordered by ID.
	 */
	public static function get_by_monetization_id( $monetization_id ) : array {
		$cache_key = static::make_cache_key( __METHOD__, [ $monetization_id ] );

		/** @var static[]|false */
		$result = static::cache_get( $cache_key );

		if ( false === $result ) {
			$sql = static::query()
				->select( '*' )->from( TableName::PRICING_TIERS->table() )
				->where( 'monetization_id', '=', $monetization_id )
				->order_by( 'id', 'ASC' );

			$result = array_map( [ static::class, 'from_array' ], static::$DB->get_results( $sql->build(), $sql->get_bindings() ) );

			static::cache_set( $cache_key, $result );
		}

		return array_map( static function ( PricingTier $tier ) : static {
			$tier         = clone $tier;
			$tier->offers = null;
			return $tier;
		}, $result );
	}

	/**
	 * The tiers a provider has an offer on.
	 *
	 * @param string $provider_id The full provider ID ("remote:<account ID>" for a remote store).
	 * @return list<static> Ordered by ID.
	 */
	public static function get_by_provider( string $provider_id ) : array {
		$tiers = [];

		foreach ( TierOffer::tier_ids_for_provider( $provider_id ) as $id ) {
			$tier = static::get_by_id( $id );

			if ( $tier ) {
				$tiers[] = $tier;
			}
		}

		return $tiers;
	}

	/*
	|------------------
	| LICENSE TEMPLATE
	|------------------
	*/

	public function is_lifetime() : bool {
		return static::TERM_LIFETIME === $this->term_unit;
	}

	public function is_active() : bool {
		return static::STATUS_ACTIVE === $this->status;
	}

	/**
	 * Whether buyers can get a license from this tier now: it is active and
	 * free, or paid with at least one price.
	 *
	 * Remote stores sell at their own prices, so they only need it active.
	 *
	 * @return bool
	 */
	public function is_for_sale() : bool {
		return $this->is_active() && ( $this->is_free() || [] !== $this->prices );
	}

	/**
	 * The term as people read it: "Lifetime", "1 year", "3 months".
	 *
	 * @return string
	 */
	public function get_term_label() : string {
		if ( $this->is_lifetime() ) {
			return smliser__( 'Lifetime' );
		}

		return match ( $this->term_unit ) {
			/* translators: %d: number of days. */
			static::TERM_DAY   => sprintf( smliser_n( '%d day', '%d days', $this->term_length ), $this->term_length ),
			/* translators: %d: number of months. */
			static::TERM_MONTH => sprintf( smliser_n( '%d month', '%d months', $this->term_length ), $this->term_length ),
			/* translators: %d: number of years. */
			default            => sprintf( smliser_n( '%d year', '%d years', $this->term_length ), $this->term_length ),
		};
	}

	/**
	 * When a license issued at a given moment starts: then, or the tier's
	 * start date when that is later.
	 *
	 * @param DateTimeImmutable $issued_at
	 * @return DateTimeImmutable
	 */
	public function license_start( DateTimeImmutable $issued_at ) : DateTimeImmutable {
		return null !== $this->starts_at && $this->starts_at > $issued_at ? $this->starts_at : $issued_at;
	}

	/**
	 * The end of a term that starts at the given date.
	 *
	 * Months and years are calendar months and years. When the start day
	 * does not exist in the end month, the term ends on that month's last
	 * day: one month from 31 January is 28 (or 29) February.
	 *
	 * @param DateTimeImmutable $start
	 * @return DateTimeImmutable|null Null for a lifetime term.
	 */
	public function calculate_end_date( DateTimeImmutable $start ) : ?DateTimeImmutable {
		if ( $this->is_lifetime() ) {
			return null;
		}

		if ( static::TERM_DAY === $this->term_unit ) {
			return $start->modify( sprintf( '+%d days', $this->term_length ) );
		}

		$months = static::TERM_YEAR === $this->term_unit ? $this->term_length * 12 : $this->term_length;
		$target = $start->modify( 'first day of this month' )->modify( sprintf( '+%d months', $months ) );
		$day    = min( (int) $start->format( 'j' ), (int) $target->format( 't' ) );

		return $target->setDate( (int) $target->format( 'Y' ), (int) $target->format( 'n' ), $day );
	}

	/**
	 * The terms a license from this tier starts with.
	 *
	 * @param DateTimeImmutable $start The start of the license (see license_start()).
	 * @return array{max_allowed_domains: int, start_date: DateTimeImmutable, end_date: DateTimeImmutable|null, features: list<string>}
	 */
	public function to_license_contract( DateTimeImmutable $start ) : array {
		return [
			'max_allowed_domains' => $this->max_sites,
			'start_date'          => $start,
			'end_date'            => $this->calculate_end_date( $start ),
			'features'            => $this->features,
		];
	}

	/**
	 * The template as a snapshot, saved on a purchase when its checkout
	 * starts, so the license matches what the buyer was shown.
	 *
	 * @return array{name: string, term_unit: string, term_length: int, max_sites: int, features: list<string>, starts_at: string|null}
	 */
	public function to_terms() : array {
		return [
			'name'        => $this->name,
			'term_unit'   => $this->term_unit,
			'term_length' => $this->term_length,
			'max_sites'   => $this->max_sites,
			'features'    => $this->features,
			'starts_at'   => $this->starts_at?->format( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * A copy of this tier with a snapshot's template (to_terms()).
	 *
	 * Values that are missing or invalid in the snapshot are kept from the tier.
	 *
	 * @param array<string, mixed> $terms
	 * @return static
	 */
	public function with_terms( array $terms ) : static {
		$copy = clone $this;

		try {
			if ( isset( $terms['term_unit'] ) ) {
				$copy->set_term( (string) $terms['term_unit'], (int) ( $terms['term_length'] ?? 1 ) );
			}

			if ( isset( $terms['max_sites'] ) ) {
				$copy->set_max_sites( (int) $terms['max_sites'] );
			}
		} catch ( InvalidArgumentException ) {
			return clone $this;
		}

		if ( isset( $terms['features'] ) && is_array( $terms['features'] ) ) {
			$copy->set_features( $terms['features'] );
		}

		if ( array_key_exists( 'starts_at', $terms ) ) {
			$copy->set_starts_at( is_string( $terms['starts_at'] ) ? $terms['starts_at'] : null );
		}

		return $copy;
	}

	/**
	 * Whether any license was issued from this tier.
	 *
	 * @return bool
	 */
	public function has_licenses() : bool {
		if ( ! $this->id ) {
			return false;
		}

		$sql = static::query()->select( 'id' )->from( TableName::LICENSES->table() )
			->where( 'tier_id', '=', $this->id )
			->limit( 1 );

		return null !== static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/*
	|---------
	| UTILITY
	|---------
	*/

	/**
	 * The term units, in the order they are offered.
	 *
	 * @return list<string>
	 */
	public static function get_term_units() : array {
		return [ static::TERM_LIFETIME, static::TERM_DAY, static::TERM_MONTH, static::TERM_YEAR ];
	}

	/**
	 * The term units as the tier form lists them.
	 *
	 * @return array<string, string> Unit => label.
	 */
	public static function term_unit_labels() : array {
		return [
			static::TERM_YEAR     => smliser__( 'Years' ),
			static::TERM_MONTH    => smliser__( 'Months' ),
			static::TERM_DAY      => smliser__( 'Days' ),
			static::TERM_LIFETIME => smliser__( 'Lifetime' ),
		];
	}

	/**
	 * Trimmed feature names, without empty or repeated ones, in the given order.
	 *
	 * @param array<mixed> $features
	 * @return list<string>
	 */
	public static function normalize_features( array $features ) : array {
		$names = [];

		foreach ( $features as $feature ) {
			if ( ! is_scalar( $feature ) ) {
				continue;
			}

			$feature = static::sanitize_text( trim( (string) $feature ) );

			if ( '' !== $feature && ! in_array( $feature, $names, true ) ) {
				$names[] = $feature;
			}
		}

		return $names;
	}

	/**
	 * Build a tier from a stored row.
	 *
	 * @param array<string, mixed> $data
	 * @return static
	 */
	public static function from_array( array $data ) : static {
		$static = ( new static() )
			->set_id( $data['id'] ?? 0 )
			->set_monetization_id( $data['monetization_id'] ?? 0 )
			->set_name( $data['name'] ?? '' )
			->set_created_at( $data['created_at'] ?? null )
			->set_updated_at( $data['updated_at'] ?? null )
			->set_starts_at( $data['starts_at'] ?? null );

		// Stored values are trusted as written by save().
		$static->term_unit   = (string) ( $data['term_unit'] ?? static::TERM_LIFETIME );
		$static->term_length = (int) ( $data['term_length'] ?? 1 );
		$static->max_sites   = (int) ( $data['max_sites'] ?? 1 );
		$static->status      = (string) ( $data['status'] ?? static::STATUS_ACTIVE );
		$static->pricing     = static::PRICING_FREE === ( $data['pricing'] ?? '' ) ? static::PRICING_FREE : static::PRICING_PAID;
		$static->recurring   = ! empty( $data['recurring'] );

		$features         = Format::decode( $data['features'] ?? null );
		$static->features = is_array( $features ) ? static::normalize_features( $features ) : [];

		$prices = json_decode( (string) ( $data['prices'] ?? '' ), true );

		foreach ( is_array( $prices ) ? $prices : [] as $row ) {
			$price = Price::from_array( $row );

			if ( $price && ! isset( $static->prices[ $price->currency ] ) ) {
				$static->prices[ $price->currency ] = $price;
			}
		}

		return $static;
	}

	/**
	 * The tier as stored, for exports and the dashboards.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array() : array {
		return [
			'id'              => $this->id,
			'monetization_id' => $this->monetization_id,
			'name'            => $this->name,
			'term_unit'       => $this->term_unit,
			'term_length'     => $this->get_term_length(),
			'max_sites'       => $this->max_sites,
			'features'        => $this->features,
			'pricing'         => $this->pricing,
			'prices'          => array_values( array_map( static fn ( Price $p ) : array => $p->to_array(), $this->get_prices() ) ),
			'recurring'       => $this->is_recurring(),
			'starts_at'       => $this->starts_at?->format( DateTimeImmutable::ATOM ),
			'offers'          => array_map( static fn ( TierOffer $o ) : array => [ 'provider_id' => $o->get_provider_id(), 'data' => $o->get_data() ], $this->get_offers() ),
			'status'          => $this->status,
			'created_at'      => $this->created_at?->format( DateTimeImmutable::ATOM ),
			'updated_at'      => $this->updated_at?->format( DateTimeImmutable::ATOM ),
		];
	}

	/**
	 * The tier as buyers see it (an app's public data): the template, the
	 * prices and where to buy it. Offer fields are not included.
	 *
	 * `offer` is kept for clients written before price lists: the first
	 * price ("Free" for a free tier) and the checkout URL.
	 *
	 * @return array<string, mixed>
	 */
	public function to_public_array() : array {
		$prices       = array_values( $this->get_prices() );
		$checkout_url = $this->is_active() && ( $this->is_free() || [] !== $this->get_offers() ) && isset( static::$urlmanager )
			? static::$urlmanager->url( sprintf( 'checkout/%d', $this->id ) )->url()
			: '';

		return [
			'id'           => $this->id,
			'name'         => $this->name,
			'term_unit'    => $this->term_unit,
			'term_length'  => $this->get_term_length(),
			'term_label'   => $this->get_term_label(),
			'max_sites'    => $this->max_sites,
			'features'     => $this->features,
			'pricing'      => $this->pricing,
			'prices'       => array_map( static fn ( Price $p ) : array => $p->to_array() + [ 'formatted' => $p->format() ], $prices ),
			'recurring'    => $this->is_recurring(),
			'starts_at'    => $this->starts_at?->format( DateTimeImmutable::ATOM ),
			'checkout_url' => $checkout_url,
			'offer'        => [
				'price'        => $this->is_free() ? 'Free' : ( isset( $prices[0] ) ? $prices[0]->format() : '' ),
				'checkout_url' => $checkout_url,
			],
		];
	}

	public function exists() : bool {
		return (bool) $this->id;
	}
}
