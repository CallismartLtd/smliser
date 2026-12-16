<?php
/**
 * Flutterwave subscription mapping table.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;

/**
 * Maps Flutterwave subscriptions to the stable references used by licenses.
 */
final class SubscriptionsSchema implements DatabaseSchemaInterface {

	public const TABLE = 'flutterwave_subscriptions';

	public static function get_label() : string {
		return 'Flutterwave subscriptions';
	}

	public static function get_description() : string {
		return 'Maps Flutterwave subscriptions to Smliser licenses.';
	}

	public static function get_table_name() : string {
		return self::TABLE;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'subscription_id' )->type( ColumnType::VARCHAR )->size( 64 )->required(),
			Column::make( 'initial_transaction_id' )->type( ColumnType::VARCHAR )->size( 64 )->required(),
			Column::make( 'external_ref' )->type( ColumnType::VARCHAR )->size( 191 )->required(),
			Column::make( 'customer_email' )->type( ColumnType::VARCHAR )->size( 255 )->required(),
			Column::make( 'plan_id' )->type( ColumnType::VARCHAR )->size( 64 )->required(),
			Column::make( 'tier_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'amount' )->type( ColumnType::VARCHAR )->size( 32 )->required(),
			Column::make( 'currency' )->type( ColumnType::VARCHAR )->size( 3 )->required(),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	public static function get_constraints() : array {
		return [
			Constraint::primary( 'smliser_flw_subscriptions_primary' )->on( 'id' ),
			Constraint::unique( 'smliser_flw_subscription_id' )->on( 'subscription_id' ),
			Constraint::unique( 'smliser_flw_initial_txn' )->on( 'initial_transaction_id' ),
			Constraint::unique( 'smliser_flw_subscription_ref' )->on( 'external_ref' ),
		];
	}
}
