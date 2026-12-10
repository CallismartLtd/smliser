<?php
/**
 * Purchases schema definition.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Definitions;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;
use SmartLicenseServer\Schema\TableName;

/**
 * A common checkout and sale record for every monetization provider.
 */
final class PurchasesSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return smliser__( 'Purchases' );
	}

	public static function get_description() : string {
		return smliser__( 'Records checkout attempts, provider sales, and manual payment reviews.' );
	}

	public static function get_table_name() : string {
		return TableName::PURCHASES->value;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'checkout_id' )->type( ColumnType::VARCHAR )->size( 64 ),
			Column::make( 'legacy_request_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'purchase_method' )->type( ColumnType::VARCHAR )->size( 20 )->default( 'provider' )->required(),
			Column::make( 'provider_id' )->type( ColumnType::VARCHAR )->size( 100 )->required(),
			Column::make( 'provider_reference' )->type( ColumnType::VARCHAR )->size( 191 ),
			Column::make( 'tier_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'app_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'app_name' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'tier_name' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'price' )->type( ColumnType::VARCHAR )->size( 100 ),
			Column::make( 'amount_minor' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'currency' )->type( ColumnType::VARCHAR )->size( 3 ),
			Column::make( 'buyer_name' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'buyer_email' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'user_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'create_account' )->type( ColumnType::BOOLEAN )->default( 0 )->required(),
			Column::make( 'status' )->type( ColumnType::VARCHAR )->size( 30 )->default( 'started' )->required(),
			Column::make( 'payment_reference' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'note' )->type( ColumnType::TEXT ),
			Column::make( 'receipt_file' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'receipt_name' )->type( ColumnType::VARCHAR )->size( 255 ),
			Column::make( 'receipt_mime' )->type( ColumnType::VARCHAR )->size( 100 ),
			Column::make( 'ip_address' )->type( ColumnType::VARCHAR )->size( 45 ),
			Column::make( 'review_note' )->type( ColumnType::TEXT ),
			Column::make( 'reviewed_by' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'reviewed_at' )->type( ColumnType::DATETIME ),
			Column::make( 'license_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'updated_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	public static function get_constraints() : array {
		$prefix = 'smliser_purchases_';

		return [
			Constraint::primary( "{$prefix}primary" )->on( 'id' ),
			Constraint::unique( "{$prefix}checkout_unique" )->on( 'checkout_id' ),
			Constraint::unique( "{$prefix}legacy_request_unique" )->on( 'legacy_request_id' ),
			Constraint::unique( "{$prefix}license_unique" )->on( 'license_id' ),
			Constraint::unique( "{$prefix}provider_reference_unique" )->on( 'provider_id', 'provider_reference' ),
			Constraint::index( "{$prefix}buyer_email_index" )->on( 'buyer_email' ),
			Constraint::index( "{$prefix}user_id_index" )->on( 'user_id' ),
			Constraint::index( "{$prefix}app_status_index" )->on( 'app_id', 'status' ),
			Constraint::index( "{$prefix}tier_id_index" )->on( 'tier_id' ),
		];
	}
}
