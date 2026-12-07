<?php
/**
 * Schema installer tests.
 *
 * @package SmartLicenseServer\Tests\Schema
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Schema;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\DBPrism\Inspection\Inspector;
use Callismart\DBPrism\Utils\Column;
use Callismart\DBPrism\Utils\ColumnType;
use Callismart\DBPrism\Utils\Constraint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Schema\DatabaseSchemaInterface;
use SmartLicenseServer\Schema\Definitions\OptionsSchema;
use SmartLicenseServer\Schema\SchemaInstaller;
use SmartLicenseServer\Schema\SchemaRegistry;

/**
 * Extensions create and drop the tables of their registered schemas through
 * the query builder, never touching core tables.
 */
final class SchemaInstallerTest extends TestCase {

	private Database $db;

	private SchemaRegistry $registry;

	private SchemaInstaller $installer;

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		$this->db        = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->registry  = ( new SchemaRegistry() )->set_prefix( 'test_' );
		$this->installer = new SchemaInstaller( $this->db, $this->registry );
	}

	public function test_creating_registers_the_schema_and_creates_its_table_once() : void {
		$this->assertSame( [ 'test_acme_invoices' ], $this->installer->create( AcmeInvoicesSchema::class ) );
		$this->assertSame( [], $this->installer->create( AcmeInvoicesSchema::class ), 'An existing table is left alone.' );

		$this->assertTrue( $this->installer->installed( AcmeInvoicesSchema::class ) );
		$this->assertContains( 'acme_invoices', $this->registry->logical_names() );

		$this->db->insert( 'test_acme_invoices', [ 'number' => 'INV-1', 'total' => 1250 ] );
		$this->assertSame( 'INV-1', $this->db->get_row( 'SELECT number FROM test_acme_invoices', [] )['number'] ?? null );
	}

	public function test_dropping_removes_the_table_and_the_schema() : void {
		$this->installer->create( AcmeInvoicesSchema::class );

		$this->assertSame( [ 'test_acme_invoices' ], $this->installer->drop( AcmeInvoicesSchema::class ) );
		$this->assertFalse( ( new Inspector( $this->db ) )->table_exists( 'test_acme_invoices' ) );
		$this->assertNotContains( 'acme_invoices', $this->registry->logical_names() );

		$this->assertSame( [], $this->installer->drop( AcmeInvoicesSchema::class ), 'Dropping a missing table is not an error.' );
	}

	public function test_core_tables_are_refused() : void {
		$this->db->exec( 'CREATE TABLE test_options (option_id INTEGER)' );

		foreach ( [ 'create', 'drop' ] as $method ) {
			try {
				$this->installer->$method( OptionsSchema::class );
				$this->fail( "{$method}() refuses a core table." );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( 'core table', $e->getMessage() );
			}
		}

		$this->assertTrue( ( new Inspector( $this->db ) )->table_exists( 'test_options' ) );
		$this->assertSame( OptionsSchema::class, $this->registry->get( 'options' ) );
	}

	public function test_a_schema_cannot_take_a_core_table_name() : void {
		$this->expectException( InvalidArgumentException::class );

		$this->registry->add( FakeOptionsSchema::class );
	}

	public function test_a_table_name_must_be_a_plain_identifier() : void {
		$this->expectException( InvalidArgumentException::class );

		$this->registry->add( BadNameSchema::class );
	}
}

/**
 * An extension's table.
 */
final class AcmeInvoicesSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return 'Invoices';
	}

	public static function get_description() : string {
		return 'Acme invoices.';
	}

	public static function get_table_name() : string {
		return 'acme_invoices';
	}

	public static function get_columns() : array {
		return [
			Column::make( 'id' )->type( ColumnType::BIG_INT )->unsigned()->auto_increment()->required(),
			Column::make( 'number' )->type( ColumnType::VARCHAR )->size( 64 )->required(),
			Column::make( 'total' )->type( ColumnType::BIG_INT )->required(),
		];
	}

	public static function get_constraints() : array {
		return [
			Constraint::primary( 'acme_invoices_primary' )->on( 'id' ),
			Constraint::unique( 'acme_invoices_number' )->on( 'number' ),
		];
	}
}

/**
 * A schema claiming a core table.
 */
final class FakeOptionsSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return 'Options';
	}

	public static function get_description() : string {
		return '';
	}

	public static function get_table_name() : string {
		return 'options';
	}

	public static function get_columns() : array {
		return [];
	}

	public static function get_constraints() : array {
		return [];
	}
}

/**
 * A schema with a table name that is not an identifier.
 */
final class BadNameSchema implements DatabaseSchemaInterface {

	public static function get_label() : string {
		return 'Bad';
	}

	public static function get_description() : string {
		return '';
	}

	public static function get_table_name() : string {
		return 'acme; DROP TABLE x';
	}

	public static function get_columns() : array {
		return [];
	}

	public static function get_constraints() : array {
		return [];
	}
}
