<?php
/**
 * Canonical purchase record.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Schema\TableName;

/**
 * A provider checkout, confirmed sale, or manual payment request.
 *
 * PurchaseRequest remains a compatibility subclass for existing manual
 * payment workflows.
 */
final class Purchase extends PurchaseRequest {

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

		return $data ? static::from_array( $data ) : null;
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
