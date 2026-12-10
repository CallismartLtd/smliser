<?php
/**
 * Canonical purchase record.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Actors\User;

/**
 * A provider checkout, confirmed sale, or manual payment request.
 *
 * PurchaseRequest remains a compatibility subclass for existing manual
 * payment workflows.
 */
final class Purchase extends PurchaseRequest {

	public function belongs_to_buyer( User $user ) : bool {
		return $this->get_user_id() > 0
			? $this->get_user_id() === $user->get_id()
			: $user->is_email_verified() && '' !== $this->get_buyer_email()
				&& hash_equals( strtolower( trim( $this->get_buyer_email() ) ), strtolower( trim( $user->get_email() ) ) );
	}

	/**
	 * Serialize checkout creation for a tier, including the first attempt.
	 * Must be called inside a transaction.
	 */
	public static function lock_tier( int $tier_id ) : bool {
		$sql = static::query()->select( 'id' )->from( TableName::PRICING_TIERS->table() )
			->where( 'id', '=', $tier_id )->limit( 1 )->lock_for_update();

		return (bool) static::$DB->get_var( $sql->build(), $sql->get_bindings() );
	}

	/**
	 * Find an attempt that must be resolved before another can be started.
	 * Failed/cancelled/expired records may have been changed locally rather
	 * than verified at the provider, so they cannot authorize a replacement.
	 */
	public static function unresolved_for_user( int $tier_id, int $user_id, string $verified_email = '' ) : ?self {
		if ( $tier_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		$sql = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where( 'tier_id', '=', $tier_id )
			->where_group( static function ( $group ) use ( $user_id, $verified_email ) : void {
				$group->where( 'user_id', '=', $user_id );

				if ( '' !== $verified_email ) {
					$group->or_where_group( static function ( $guest ) use ( $verified_email ) : void {
						$guest->where_null( 'user_id' )->where( 'buyer_email', '=', strtolower( trim( $verified_email ) ) );
					} );
				}
			} )
			->where_group( static function ( $group ) : void {
				$group->where_group( static function ( $provider ) : void {
					$provider->where( 'purchase_method', '=', 'provider' )
						->where_in( 'status', [ self::STATUS_STARTED, self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_EXPIRED ] );
				} )->or_where_group( static function ( $manual ) : void {
					$manual->where( 'purchase_method', '=', 'manual' )->where_in( 'status', [ self::STATUS_PENDING, self::STATUS_REJECTED ] );
				} );
			} )
			->order_by( 'id', 'DESC' )->limit( 1 );
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );

		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Find a guest attempt bound to an opaque, browser-specific digest.
	 */
	public static function unresolved_for_browser( int $tier_id, string $browser_hash ) : ?self {
		if ( $tier_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{64}$/', $browser_hash ) ) {
			return null;
		}

		$purchases = TableName::PURCHASES->table();
		$events    = TableName::PURCHASE_EVENTS->table();
		$sql = static::query()->select( 'p.*' )->from( "{$purchases} p" )
			->join( "{$events} e", 'e.purchase_id', '=', 'p.id' )
			->where( 'p.tier_id', '=', $tier_id )
			->where_null( 'p.user_id' )
			->where( 'e.event_type', '=', 'checkout_browser_binding' )
			->where( 'e.body', '=', $browser_hash )
			->where_in( 'p.status', [ self::STATUS_STARTED, self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_EXPIRED, self::STATUS_REJECTED ] )
			->where_group( static function ( $group ) : void {
				$group->where( 'p.purchase_method', '!=', 'manual' )->or_where( 'p.status', '!=', self::STATUS_CANCELLED );
			} )
			->order_by( 'p.id', 'DESC' )->limit( 1 );
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );

		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}

		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Recover the last manual request made by this guest browser.
	 */
	public static function latest_manual_for_browser( int $tier_id, string $browser_hash ) : ?self {
		if ( $tier_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{64}$/', $browser_hash ) ) {
			return null;
		}
		$purchases = TableName::PURCHASES->table();
		$events = TableName::PURCHASE_EVENTS->table();
		$sql = static::query()->select( 'p.*' )->from( "{$purchases} p" )
			->join( "{$events} e", 'e.purchase_id', '=', 'p.id' )
			->where( 'p.tier_id', '=', $tier_id )
			->where( 'p.purchase_method', '=', 'manual' )
			->where_null( 'p.user_id' )
			->where( 'e.event_type', '=', 'checkout_browser_binding' )
			->where( 'e.body', '=', $browser_hash )
			->order_by( 'p.id', 'DESC' )->limit( 1 );
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}
		return $data ? static::from_array( $data ) : null;
	}

	/**
	 * Find a completed provider checkout on the same browser for delivery recovery.
	 */
	public static function latest_completed_provider_for_browser( int $tier_id, string $provider_id, string $browser_hash ) : ?self {
		if ( $tier_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{64}$/', $browser_hash ) ) {
			return null;
		}
		$purchases = TableName::PURCHASES->table();
		$events = TableName::PURCHASE_EVENTS->table();
		$sql = static::query()->select( 'p.*' )->from( "{$purchases} p" )
			->join( "{$events} e", 'e.purchase_id', '=', 'p.id' )
			->where( 'p.tier_id', '=', $tier_id )
			->where( 'p.purchase_method', '=', 'provider' )
			->where( 'p.status', '=', self::STATUS_FULFILLED )
			->where( 'e.event_type', '=', 'checkout_browser_binding' )
			->where( 'e.body', '=', $browser_hash )
			->order_by( 'p.id', 'DESC' )->limit( 1 );
		if ( '' !== $provider_id ) {
			$sql->where( 'p.provider_id', '=', $provider_id );
		}
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}
		return $data ? static::from_array( $data ) : null;
	}

	public static function get_by_id_for_update( int $id ) : ?self {
		if ( $id <= 0 ) {
			return null;
		}

		$sql  = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where( 'id', '=', $id )->limit( 1 )->lock_for_update();
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );

		return $data ? static::from_array( $data ) : null;
	}

	public static function get_by_checkout_id( string $checkout_id ) : ?self {
		if ( '' === $checkout_id ) {
			return null;
		}

		$data = static::fetch_by( 'checkout_id', $checkout_id, TableName::PURCHASES->table() );

		return $data ? static::from_array( $data ) : null;
	}

	public static function get_by_provider_reference( string $provider_id, string $reference ) : ?self {
		if ( '' === $provider_id || '' === $reference ) {
			return null;
		}

		$sql = static::query()->select( '*' )->from( TableName::PURCHASES->table() )
			->where( 'provider_id', '=', $provider_id )
			->where( 'provider_reference', '=', $reference )
			->limit( 1 );
		$data = static::$DB->get_row( $sql->build(), $sql->get_bindings() );

		if ( $data ) {
			return static::from_array( $data );
		}

		$alias = static::query()->select( 'purchase_id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'provider_id', '=', $provider_id )
			->where( 'event_type', '=', 'sale_reference' )
			->where( 'body', '=', $reference )
			->order_by( 'id', 'DESC' )->limit( 1 );
		$purchase_id = (int) static::$DB->get_var( $alias->build(), $alias->get_bindings() );

		return $purchase_id > 0 ? static::get_by_id( $purchase_id ) : null;
	}

	/**
	 * Check every retained purchase before delivering its linked license.
	 */
	public static function license_buyer_matches( License $license ) : bool {
		$sql = static::query()->select( 'buyer_email' )->from( TableName::PURCHASES->table() )
			->where( 'license_id', '=', $license->get_id() );
		$rows = static::$DB->get_results( $sql->build(), $sql->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'purchase_lookup_failed', static::$DB->get_last_error() );
		}
		foreach ( $rows as $row ) {
			$email = (string) ( $row['buyer_email'] ?? '' );
			if ( '' === $email || 0 !== strcasecmp( trim( $email ), trim( $license->get_licensee_email() ) ) ) {
				return false;
			}
		}
		return true;
	}

	public function is_bound_to_browser( string $browser_hash ) : bool {
		if ( $this->get_id() <= 0 || 1 !== preg_match( '/^[a-f0-9]{64}$/', $browser_hash ) ) {
			return false;
		}
		$sql = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $this->get_id() )
			->where( 'event_type', '=', 'checkout_browser_binding' )
			->where( 'body', '=', $browser_hash )->limit( 1 );
		$id = static::$DB->get_var( $sql->build(), $sql->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}
		return (bool) $id;
	}

	/** @return array{amount_minor:int,currency:string}|null */
	public function hosted_checkout_expected_payment() : ?array {
		if ( $this->get_id() <= 0 ) {
			return null;
		}
		$sql = static::query()->select( 'body' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $this->get_id() )
			->where( 'event_type', '=', 'hosted_checkout_expected_payment' )
			->order_by( 'id', 'ASC' )->limit( 1 );
		$body = static::$DB->get_var( $sql->build(), $sql->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}
		if ( ! is_string( $body ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)\|([A-Z]{3})$/', $body, $parts ) ) {
			return null;
		}
		$amount = filter_var( $parts[1], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		return false === $amount ? null : [ 'amount_minor' => $amount, 'currency' => $parts[2] ];
	}

	public function is_bound_to_provider_reference( string $reference ) : bool {
		if ( $this->get_id() <= 0 || '' === $reference ) {
			return false;
		}
		$sql = static::query()->select( 'id' )->from( TableName::PURCHASE_EVENTS->table() )
			->where( 'purchase_id', '=', $this->get_id() )
			->where_in( 'event_type', [ 'checkout_provider_reference', 'sale_reference' ] )
			->where( 'body', '=', $reference )->limit( 1 );
		$id = static::$DB->get_var( $sql->build(), $sql->get_bindings() );
		if ( static::$DB->get_last_error() ) {
			throw new DatabaseException( 'checkout_lookup_failed', static::$DB->get_last_error() );
		}
		return (bool) $id;
	}

	/**
	 * Purchases for app IDs already authorized by the caller.
	 *
	 * @param list<int> $app_ids
	 * @return array{items: list<self>, pagination: array{page:int, limit:int, total:int, total_pages:int}}
	 */
	public static function get_for_apps( array $app_ids, int $page = 1, int $limit = 20 ) : array {
		$page    = max( 1, $page );
		$limit   = max( 1, $limit );
		$app_ids = array_values( array_unique( array_filter( array_map( 'intval', $app_ids ), static fn ( int $id ) : bool => $id > 0 ) ) );

		if ( [] === $app_ids ) {
			return [
				'items'      => [],
				'pagination' => [ 'page' => $page, 'limit' => $limit, 'total' => 0, 'total_pages' => 0 ],
			];
		}

		$table = TableName::PURCHASES->table();
		$sql   = static::query()->select( '*' )->from( $table )->where_in( 'app_id', $app_ids );
		$count = static::query()->select( 'COUNT(*)' )->from( $table )->where_in( 'app_id', $app_ids );
		$sql->order_by( 'id', 'DESC' )->limit( $limit )->offset( static::$DB->calculate_query_offset( $page, $limit ) );
		$total = (int) static::$DB->get_var( $count->build(), $count->get_bindings() );
		$rows  = static::$DB->get_results( $sql->build(), $sql->get_bindings() );

		return [
			'items'      => array_map( [ static::class, 'from_array' ], $rows ),
			'pagination' => [
				'page'        => $page,
				'limit'       => $limit,
				'total'       => $total,
				'total_pages' => (int) ceil( $total / $limit ),
			],
		];
	}
}
