<?php
/**
 * Tier offers schema definition.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Definitions;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;
use SmartLicenseServer\Schema\TableName;

/**
 * The providers that sell each pricing tier (Monetization\TierOffer).
 *
 * One row per tier and provider. `provider_id` is the full provider ID
 * ("remote:<service account ID>" for a remote store); `data` (JSON) holds
 * the provider's fields for the tier.
 */
final class TierOffersSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return smliser__( 'Tier offers' );
	}

	public static function get_description() : string {
		return smliser__( 'Stores which providers sell each pricing tier.' );
	}

	public static function get_table_name() : string {
		return TableName::TIER_OFFERS->value;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'tier_id' )->type( ColumnType::BIG_INT )->required(),
			Column::make( 'provider_id' )->type( ColumnType::VARCHAR )->size( 100 )->required(),
			Column::make( 'data' )->type( ColumnType::TEXT ),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'updated_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	public static function get_constraints() : array {
		$prefix = 'smliser_tieroffers_';

		return [
			Constraint::primary( "{$prefix}primary" )->on( 'id' ),
			Constraint::unique( "{$prefix}tier_provider_unique" )->on( 'tier_id', 'provider_id' ),
			Constraint::index( "{$prefix}provider_index" )->on( 'provider_id' ),
			Constraint::foreign_key( "{$prefix}tier_fk" )
				->on( 'tier_id' )
				->references( TableName::PRICING_TIERS->table(), 'id' )
				->on_delete( 'CASCADE' ),
		];
	}
}
