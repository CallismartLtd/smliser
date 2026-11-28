<?php
/**
 * App transfers schema.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Definitions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Definitions;

use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;
use SmartLicenseServer\Schema\TableName;

/**
 * Offers to move an app to another owner (HostedApps\Transfers).
 *
 * A row is pending until its recipient accepts or declines it, its sender
 * cancels it, or it expires; it is kept afterwards as the record of what
 * happened. The recipient is a person or an organization (to_type,
 * to_subject_id), not an owner record: a person who has never owned
 * anything has none yet, and gets one on accepting.
 *
 * pending_app_id holds the app's ID while the offer is pending and is NULL
 * otherwise; its unique index allows one pending offer per app (app IDs
 * are unique across app types). token_hash is the SHA-256 hash of the
 * token in the emailed link; the token itself is never stored.
 */
final class AppTransfersSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return smliser__( 'App Transfers' );
	}

	public static function get_description() : string {
		return smliser__( 'Stores offers to transfer a hosted app to another owner, and their outcome.' );
	}

	public static function get_table_name() : string {
		return TableName::APP_TRANSFERS->value;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment(),
			Column::make( 'app_type' )->type( ColumnType::VARCHAR )->size( 50 )->required(),
			Column::make( 'app_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'pending_app_id' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'from_owner_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'to_type' )->type( ColumnType::VARCHAR )->size( 20 )->required(),
			Column::make( 'to_subject_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'requested_by' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'token_hash' )->type( ColumnType::CHAR )->size( 64 )->required(),
			Column::make( 'status' )->type( ColumnType::VARCHAR )->size( 20 )->default( 'pending' )->required(),
			Column::make( 'resolved_by' )->type( ColumnType::BIG_INT )->unsigned(),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'expires_at' )->type( ColumnType::DATETIME )->required(),
			Column::make( 'resolved_at' )->type( ColumnType::DATETIME ),
		];
	}

	public static function get_constraints() : array {
		return [
			Constraint::primary( 'smliser_apptransfers_primary' )->on( 'id' ),
			Constraint::unique( 'smliser_apptransfers_pending_app' )->on( 'pending_app_id' ),
			Constraint::unique( 'smliser_apptransfers_token' )->on( 'token_hash' ),
			Constraint::index( 'smliser_apptransfers_recipient' )->on( 'to_type', 'to_subject_id', 'status' ),
			Constraint::index( 'smliser_apptransfers_sender' )->on( 'from_owner_id', 'status' ),
			Constraint::index( 'smliser_apptransfers_expiry' )->on( 'status', 'expires_at' ),
		];
	}
}
