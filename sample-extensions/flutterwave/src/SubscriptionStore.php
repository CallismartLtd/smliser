<?php
/**
 * Flutterwave subscription mapping storage.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use Callismart\DBPrism\Database;
use SmartLicenseServer\Schema\SchemaRegistry;

/**
 * Stores the association between a Flutterwave subscription and its license.
 */
final class SubscriptionStore {

	public function __construct( private Database $database ) {}

	/**
	 * Find a Smliser subscription mapping.
	 *
	 * @param string $subscription_id Flutterwave's subscription ID.
	 * @return array<string, mixed>|null
	 */
	public function find( string $subscription_id ) : ?array {
		$query = \smliserQueryBuilder( $this->database->get_driver() )
			->select( 'subscription_id', 'initial_transaction_id', 'external_ref', 'customer_email', 'plan_id', 'tier_id', 'amount', 'currency' )
			->from( SchemaRegistry::instance()->table_name( SubscriptionsSchema::TABLE ) )
			->where( 'subscription_id', '=', $subscription_id )
			->limit( 1 );

		return $this->database->get_results( $query->build(), $query->get_bindings() )[0] ?? null;
	}

	/**
	 * Save a mapping once; repeated webhook delivery is safe.
	 *
	 * @param array{
	 *  subscription_id: string,
	 *  initial_transaction_id: string,
	 *  external_ref: string,
	 *  customer_email: string,
	 *  plan_id: string,
	 *  tier_id: int,
	 *  amount: string,
	 *  currency: string
	 * } $mapping
	 * @return bool
	 */
	public function remember( array $mapping ) : bool {
		$existing = $this->find( $mapping['subscription_id'] );

		if ( null !== $existing ) {
			return $existing['external_ref'] === $mapping['external_ref']
				&& $existing['initial_transaction_id'] === $mapping['initial_transaction_id']
				&& (int) $existing['tier_id'] === $mapping['tier_id']
				&& $existing['plan_id'] === $mapping['plan_id'];
		}

		return false !== $this->database->insert(
			SchemaRegistry::instance()->table_name( SubscriptionsSchema::TABLE ),
			$mapping + [ 'created_at' => gmdate( 'Y-m-d H:i:s' ) ]
		);
	}
}
