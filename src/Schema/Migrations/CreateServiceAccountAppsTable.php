<?php
/**
 * Create service account apps table migration class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Migrations
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

use Callismart\DBPrism\Inspection\Inspector;
use Callismart\DBPrism\Migrations\AbstractMigration;
use Callismart\DBPrism\Migrations\Contracts\ReversibleMigrationInterface;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;

/**
 * Adds the table of the apps service account API keys are limited to
 * (ServiceAccountAppsSchema).
 *
 * down() drops it only when this migration created it.
 */
final class CreateServiceAccountAppsTable extends AbstractMigration implements ReversibleMigrationInterface {

	public static function get_description() : string {
		return smliser__( 'Create the service account apps table' );
	}

	public function up() : void {
		$table     = SchemaRegistry::instance()->get_table( TableName::SERVICE_ACCOUNT_APPS );
		$snapshots = new MigrationSnapshotStore( $this->database() );

		if ( null !== $table && ! ( new Inspector( $this->database() ) )->table_exists( $table->get_name() ) ) {
			// Record ownership before DDL so an interrupted up() can resume safely.
			$snapshots->capture( self::class, 'table:' . $table->get_name(),
				[ 'kind' => 'table_absent', 'name' => $table->get_name() ],
				[ 'kind' => 'table_created', 'name' => $table->get_name() ]
			);

			$this->table( $table->get_name() )->create( static function ( $create ) use ( $table ) : void {
				$create->add_columns( $table->get_columns() )->add_constraints( $table->get_constraints() );
			} );
		}

		$snapshots->complete( self::class );
	}

	public function down() : void {
		$snapshots = new MigrationSnapshotStore( $this->database() );

		foreach ( $snapshots->rows( self::class ) as $snapshot ) {
			if ( 'table_created' !== ( $snapshot['after']['kind'] ?? null ) ) {
				continue;
			}

			$name = (string) ( $snapshot['after']['name'] ?? '' );

			if ( '' !== $name ) {
				$this->table( $name )->drop();
			}
		}

		$snapshots->clear( self::class );
	}
}
