<?php
/**
 * Service account apps schema.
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
 * The apps a service account's API key is limited to.
 *
 * A service account with no rows here works on every app of its owner, as
 * its role allows. With rows, it works only on those apps and creates none
 * (see ServiceAccountAppScope). App IDs are unique across app types.
 */
final class ServiceAccountAppsSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return smliser__( 'Service Account Apps' );
	}

	public static function get_description() : string {
		return smliser__( 'Stores the apps a service account API key is limited to.' );
	}

	public static function get_table_name() : string {
		return TableName::SERVICE_ACCOUNT_APPS->value;
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment(),
			Column::make( 'service_account_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'app_id' )->type( ColumnType::BIG_INT )->unsigned()->required(),
			Column::make( 'created_at' )->type( ColumnType::DATETIME )->required(),
		];
	}

	public static function get_constraints() : array {
		return [
			Constraint::primary( 'smliser_sa_apps_primary' )->on( 'id' ),
			Constraint::unique( 'smliser_sa_apps_pair' )->on( 'service_account_id', 'app_id' ),
			Constraint::index( 'smliser_sa_apps_app' )->on( 'app_id' ),
		];
	}
}
