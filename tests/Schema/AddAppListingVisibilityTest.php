<?php
/**
 * App listing visibility migration tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Schema;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\DBPrism\Inspection\Inspector;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Schema\Migrations\AddAppListingVisibility;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;

final class AddAppListingVisibilityTest extends TestCase {

	public function test_migration_adds_public_defaults_and_can_be_reversed() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		SchemaRegistry::instance()->set_prefix( 'smliser_' );
		$db    = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$table = TableName::APPS->table();
		$db->execute( "CREATE TABLE {$table} (id INTEGER PRIMARY KEY, name TEXT NOT NULL)", [] );
		$db->insert( $table, [ 'name' => 'Existing app' ] );

		$migration = new AddAppListingVisibility( $db );
		$migration->up();

		$row = $db->get_row( "SELECT listed_on_repository, public_in_rest FROM {$table} WHERE id = 1", [] );
		$this->assertSame( 1, (int) $row['listed_on_repository'] );
		$this->assertSame( 1, (int) $row['public_in_rest'] );

		$migration->down();

		$inspector = new Inspector( $db );
		$this->assertFalse( $inspector->column_exists( $table, 'listed_on_repository' ) );
		$this->assertFalse( $inspector->column_exists( $table, 'public_in_rest' ) );
	}
}
