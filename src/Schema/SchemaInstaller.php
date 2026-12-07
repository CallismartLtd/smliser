<?php
/**
 * Schema installer class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Schema
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Schema;

use Callismart\DBPrism\Database;
use Callismart\DBPrism\Inspection\Inspector;
use Callismart\DBPrism\Query\SQLBuilder;
use InvalidArgumentException;
use RuntimeException;

/**
 * Creates and drops the tables of registered schemas that are not core tables.
 *
 * For extensions: register a schema (SchemaRegistry::add()) in register(),
 * create its table in the activation hook and drop it in the uninstall hook:
 *
 *     $container->get( SchemaInstaller::class )->create( InvoicesSchema::class );
 *     $container->get( SchemaInstaller::class )->drop( InvoicesSchema::class );
 *
 * The SQL is built by the query builder for the database the app runs on
 * (MySQL, PostgreSQL, SQLite), so a schema works on every one of them. Core
 * tables are created and changed by the app's migrations only, so both
 * methods refuse them.
 */
final class SchemaInstaller {

	/**
	 * Class constructor.
	 *
	 * @param Database       $db       The app's database.
	 * @param SchemaRegistry $registry The registered schemas.
	 */
	public function __construct(
		private Database $db,
		private SchemaRegistry $registry
	) {}

	/**
	 * Create the tables of schemas that do not exist yet, registering the schemas first.
	 *
	 * @param class-string<DatabaseSchemaInterface> ...$schemas
	 * @return string[] The real names of the tables created.
	 * @throws InvalidArgumentException When a schema is invalid or is a core table.
	 * @throws RuntimeException When a table cannot be created.
	 */
	public function create( string ...$schemas ) : array {
		$created = [];

		foreach ( $schemas as $schema ) {
			$name  = $this->register( $schema );
			$table = $this->registry->get_table( $name );

			if ( null === $table || $this->exists( $table->get_name() ) ) {
				continue;
			}

			$sql = new SQLBuilder( $this->db->get_driver() )
				->create_table( $table->get_name() )
				->add_columns( $table->get_columns() )
				->add_constraints( $table->get_constraints() )
				->build() . $this->db->get_charset_collate();

			if ( ! $this->db->exec( $sql ) ) {
				throw new RuntimeException( sprintf( 'SchemaInstaller: could not create the table "%s".', $table->get_name() ) );
			}

			$created[] = $table->get_name();
		}

		return $created;
	}

	/**
	 * Drop the tables of schemas, with their rows, and unregister the schemas.
	 *
	 * @param class-string<DatabaseSchemaInterface> ...$schemas
	 * @return string[] The real names of the tables dropped.
	 * @throws InvalidArgumentException When a schema is invalid or is a core table.
	 * @throws RuntimeException When a table cannot be dropped.
	 */
	public function drop( string ...$schemas ) : array {
		$dropped = [];

		foreach ( $schemas as $schema ) {
			$name = $this->register( $schema );
			$real = $this->registry->table_name( $name );

			if ( $this->exists( $real ) ) {
				$sql = new SQLBuilder( $this->db->get_driver() )->drop_table( $real )->if_exists()->build();

				if ( ! $this->db->exec( $sql ) ) {
					throw new RuntimeException( sprintf( 'SchemaInstaller: could not drop the table "%s".', $real ) );
				}

				$dropped[] = $real;
			}

			$this->registry->remove( $name );
		}

		return $dropped;
	}

	/**
	 * Whether the table of a schema exists.
	 *
	 * @param class-string<DatabaseSchemaInterface> $schema
	 * @return bool
	 * @throws InvalidArgumentException When the schema is invalid or is a core table.
	 */
	public function installed( string $schema ) : bool {
		return $this->exists( $this->registry->table_name( $this->register( $schema ) ) );
	}

	/**
	 * Register a schema that is not a core table (SchemaRegistry::add()).
	 *
	 * @param class-string<DatabaseSchemaInterface> $schema
	 * @return string Its logical table name.
	 * @throws InvalidArgumentException When it is invalid or is a core table.
	 */
	private function register( string $schema ) : string {
		$this->registry->add( $schema );

		$name = $schema::get_table_name();

		return $name instanceof TableName ? $name->value : $name;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Real (prefixed) name.
	 * @return bool
	 */
	private function exists( string $table ) : bool {
		return ( new Inspector( $this->db ) )->table_exists( $table );
	}
}
