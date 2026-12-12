<?php
/**
 * Purchase events schema definition.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Definitions;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;
use SmartLicenseServer\Schema\TableName;

/**
 * The history of a purchase: what the provider reported and what reviewers
 * did, oldest first. `provider_event_id` is the provider's ID of a
 * notification, unique per provider, so a notification delivered twice is
 * applied once. `reference` is the payment reference of a renewal, so a
 * refund of that payment finds its license.
 */
final class PurchaseEventsSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return smliser__( 'Purchase Events' );
	}

	public static function get_description() : string {
		return smliser__( 'Stores provider status notifications and manual purchase review history.' );
	}

	public static function get_table_name() : string {
		return TableName::PURCHASE_EVENTS->value;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'purchase_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'legacy_note_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'provider_id' )->type( ColumnType::VARCHAR )->size( 100 ),
			Column::make( 'provider_event_id' )->type( ColumnType::VARCHAR )->size( 191 ),
			Column::make( 'reference' )->type( ColumnType::VARCHAR )->size( 191 ),
			Column::make( 'event_type' )->type( ColumnType::VARCHAR )->size( 40 )->required(),
			Column::make( 'status' )->type( ColumnType::VARCHAR )->size( 30 ),
			Column::make( 'author_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'body' )->type( ColumnType::TEXT ),
			Column::make( 'sent_to_buyer' )->type( ColumnType::BOOLEAN )->default( 0 )->required(),
			Column::make( 'metadata' )->type( ColumnType::TEXT ),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	public static function get_constraints() : array {
		$prefix = 'smliser_purchase_events_';

		return [
			Constraint::primary( "{$prefix}primary" )->on( 'id' ),
			Constraint::unique( "{$prefix}legacy_note_unique" )->on( 'legacy_note_id' ),
			Constraint::unique( "{$prefix}provider_event_unique" )->on( 'provider_id', 'provider_event_id' ),
			Constraint::index( "{$prefix}purchase_id_index" )->on( 'purchase_id' ),
			Constraint::index( "{$prefix}reference_index" )->on( 'provider_id', 'reference' ),
			Constraint::index( "{$prefix}status_index" )->on( 'status' ),
		];
	}
}
