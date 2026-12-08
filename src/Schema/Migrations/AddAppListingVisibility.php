<?php
/**
 * Add app listing visibility migration class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Schema\Migrations
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema\Migrations;

use Callismart\DBPrism\Migrations\AbstractMigration;
use Callismart\DBPrism\Migrations\Contracts\ReversibleMigrationInterface;
use Callismart\DBPrism\Utils\Column;
use SmartLicenseServer\Schema\Definitions\AppsSchema;
use SmartLicenseServer\Schema\TableName;

/**
 * Let each app opt out of public repository pages and REST listings.
 */
final class AddAppListingVisibility extends AbstractMigration implements ReversibleMigrationInterface {

	/**
	 * Listing visibility columns added by this migration.
	 *
	 * @var list<string>
	 */
	private const COLUMNS = [ 'listed_on_repository', 'public_in_rest' ];

	public static function get_description() : string {
		return smliser__( 'Control where hosted apps appear in public listings' );
	}

	public function up() : void {
		$table     = TableName::APPS->table();
		$snapshots = new MigrationSnapshotStore( $this->database() );

		foreach ( self::COLUMNS as $name ) {
			if ( $this->column( $table )->exists( $name ) ) {
				continue;
			}

			$snapshots->capture( self::class, 'column:' . $name,
				[ 'kind' => 'column_absent', 'name' => $name ],
				[ 'kind' => 'column_added', 'name' => $name ]
			);

			$this->column( $table )->add( self::schema_column( $name ) );
		}

		$snapshots->complete( self::class );
	}

	public function down() : void {
		$table     = TableName::APPS->table();
		$snapshots = new MigrationSnapshotStore( $this->database() );

		foreach ( array_reverse( $snapshots->rows( self::class ) ) as $snapshot ) {
			if ( 'column_added' === ( $snapshot['after']['kind'] ?? null ) ) {
				$this->column( $table )->drop( (string) $snapshot['after']['name'] );
			}
		}

		$snapshots->clear( self::class );
	}

	/**
	 * Get a listing visibility column from the current app schema.
	 *
	 * @param string $name
	 * @return Column
	 */
	private static function schema_column( string $name ) : Column {
		foreach ( AppsSchema::get_columns() as $column ) {
			if ( $name === $column->name ) {
				return $column;
			}
		}

		throw new \RuntimeException( sprintf( 'The apps schema does not define "%s".', $name ) );
	}
}
