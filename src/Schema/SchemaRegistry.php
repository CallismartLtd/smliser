<?php
/**
 * Database Schema Registry
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Schema
 * @since 0.2.0
 */

namespace SmartLicenseServer\Schema;

use Callismart\DBPrism\Utils\Column;
use SmartLicenseServer\Contracts\AbstractRegistry;
use SmartLicenseServer\Schema\Definitions\{
	LicenseSchema, LicenseMetaSchema, LicenseActivationsSchema, PurchasesSchema, PurchaseEventsSchema, AppsSchema, AppMetaSchema, AppTransfersSchema, AppReviewsSchema,
	AnalyticsLogsSchema, AnalyticsDailySchema, AppDownloadTokenSchema,
	MonetizationSchema, PricingTierSchema, TierOffersSchema, BulkMessagesSchema,
	BulkMessagesAppsSchema, OptionsSchema, OwnersSchema, UsersSchema,
	UserOptionsSchema, UserSecuritySchema, UserPasskeysSchema, AuthChallengesSchema,
	ServiceAccountsSchema, ServiceAccountAppsSchema, RolesSchema,
	RoleCapabilitiesSchema, RoleAssignmentSchema, OrganizationsSchema,
	OrganizationMembersSchema, IdentityFederationSchema,
	BackgroundJobsSchema, FailedJobsSchema
};
use InvalidArgumentException;
use Callismart\DBPrism\Utils\Table;

/**
 * Database Schema Registry
 *
 * Manages the registration and instantiation of database table schemas,
 * and resolves table names: schemas are registered by logical (unprefixed)
 * name, and the active prefix is added when a name is resolved.
 *
 * @method class-string<DatabaseSchemaInterface>|null get( string $table_name )
 * @method array<string, class-string<DatabaseSchemaInterface>|DatabaseSchemaInterface> all( bool $assoc = true, bool $objects = false)
 */
class SchemaRegistry extends AbstractRegistry {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance;

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function instance() : self {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Prefix added to every table name.
	 *
	 * Null until set_prefix() is called.
	 *
	 * @var string|null
	 */
	private ?string $prefix = null;

	/**
	 * Set the database table prefix.
	 *
	 * Set when the container registers the registry, and called again to
	 * override it (e.g. by the installer when the prefix changes), so table
	 * names resolved afterwards use the new prefix in the same process.
	 *
	 * @param string $prefix Letters, digits and underscores; may be empty.
	 * @return static
	 * @throws InvalidArgumentException When the prefix contains other characters.
	 */
	public function set_prefix( string $prefix ) : static {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]*$/', $prefix ) ) {
			throw new InvalidArgumentException(
				sprintf( 'SchemaRegistry: invalid table prefix "%s". Use letters, digits and underscores only.', $prefix )
			);
		}

		$this->prefix = $prefix;
		return $this;
	}

	/**
	 * Get the database table prefix.
	 *
	 * @return string
	 * @throws \LogicException When the prefix has not been set.
	 */
	public function prefix() : string {
		if ( null === $this->prefix ) {
			throw new \LogicException( 'SchemaRegistry: the table prefix has not been set.' );
		}

		return $this->prefix;
	}

	/**
	 * Get the real name of a table: the active prefix plus its logical name.
	 *
	 * @param TableName|string $table A TableName, or a logical name registered by an extension.
	 * @return string E.g. "smliser_users".
	 * @throws \LogicException When the prefix has not been set.
	 */
	public function table_name( TableName|string $table ) : string {
		return $this->prefix() . ( $table instanceof TableName ? $table->value : $table );
	}

	/**
	 * Get the logical (unprefixed) name of a registered table.
	 *
	 * Accepts a TableName, a logical name, or a real (prefixed) name, so
	 * code that already holds a real name can still look up its schema.
	 *
	 * @param TableName|string $table
	 * @return string|null Null when no such table is registered.
	 */
	public function logical_name( TableName|string $table ) : ?string {
		$name = $table instanceof TableName ? $table->value : $table;

		if ( null !== $this->get( $name ) ) {
			return $name;
		}

		$prefix = $this->prefix ?? '';

		if ( '' !== $prefix && str_starts_with( $name, $prefix ) ) {
			$name = substr( $name, strlen( $prefix ) );

			return null !== $this->get( $name ) ? $name : null;
		}

		return null;
	}

	/**
	 * Get all registered tables as Table instances, named with the active prefix.
	 *
	 * @return Table[]
	 */
	public function get_all_tables() : array {
		$tables = [];

		foreach ( array_keys( $this->all() ) as $name ) {
			$tables[] = $this->get_table( $name );
		}

		return array_filter( $tables );
	}

	/**
	 * Get a Table instance, named with the active prefix.
	 *
	 * @param TableName|string $table A TableName, a logical name, or a real (prefixed) name.
	 * @return Table|null Null when no such table is registered.
	 */
	public function get_table( TableName|string $table ) : ?Table {
		$name = $this->logical_name( $table );

		if ( null === $name ) {
			return null;
		}

		$class_string = $this->get( $name );

		return Table::make( $this->table_name( $name ) )
			->add_columns( $class_string::get_columns() )
			->add_constraints( $class_string::get_constraints() );
	}

	/**
	 * Get the columns of the given table.
	 *
	 * @param TableName|string $table A TableName, a logical name, or a real (prefixed) name.
	 * @return null|Column[]
	 */
	public function get_table_columns( TableName|string $table ) : ?array {
		return $this->get_table( $table )?->get_columns();
	}

	/**
	 * Get table column names as array.
	 *
	 * @param TableName|string $table A TableName, a logical name, or a real (prefixed) name.
	 * @return string[]
	 */
	public function get_table_column_names( TableName|string $table ) : array {
		$names = [];

		foreach ( $this->get_table_columns( $table ) ?? [] as $column ) {
			$names[] = $column->name;
		}

		return $names;
	}

	/**
	 * Return the real (prefixed) names of all registered tables.
	 *
	 * @return array<int, string>
	 */
	public function table_names() : array {
		return array_map( [ $this, 'table_name' ], $this->logical_names() );
	}

	/**
	 * Return the logical (unprefixed) names of all registered tables.
	 *
	 * @return array<int, string>
	 */
	public function logical_names() : array {
		return array_map( 'strval', array_keys( $this->all() ) );
	}

	/**
	 * Register a table schema, by its logical (unprefixed) table name.
	 *
	 * For extensions: register the schemas of the tables an extension owns
	 * in its register(), so the app knows them (system health checks they
	 * exist) and SchemaInstaller can create and drop them. Registering the
	 * same name again replaces the schema.
	 *
	 * @param class-string<DatabaseSchemaInterface> $class_string
	 * @return static
	 * @throws InvalidArgumentException When the class is not a schema, its table name is invalid, or it is a core table.
	 */
	public function add( string $class_string ) : static {
		$this->ensure_core();
		$this->assert_implements_interface( $class_string );

		$name = $class_string::get_table_name();
		$name = $name instanceof TableName ? $name->value : $name;

		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,47}$/', $name ) ) {
			throw new InvalidArgumentException(
				sprintf( 'SchemaRegistry: invalid table name "%s" in %s. Use lowercase letters, digits and underscores, starting with a letter, at most 48 characters.', $name, $class_string )
			);
		}

		if ( isset( $this->core[ $name ] ) ) {
			throw new InvalidArgumentException(
				sprintf( 'SchemaRegistry: "%s" is a core table; %s cannot register it.', $name, $class_string )
			);
		}

		$this->custom[ $name ] = $class_string;

		return $this;
	}

	/**
	 * Whether a logical table name is a core table.
	 *
	 * @param TableName|string $table
	 * @return bool
	 */
	public function is_core( TableName|string $table ) : bool {
		$this->ensure_core();

		return isset( $this->core[ $table instanceof TableName ? $table->value : $table ] );
	}

	/**
	 * Load core database schemas.
	 *
	 * @return void
	 */
	protected function load_core() : void {
		if ( $this->core_loaded ) {
			return;
		}

		/** @var class-string<DatabaseSchemaInterface>[] */
		$schemas = [
			LicenseSchema::class,
			LicenseMetaSchema::class,
			LicenseActivationsSchema::class,
			AppsSchema::class,
			AppMetaSchema::class,
			AppTransfersSchema::class,
			AppReviewsSchema::class,
			AnalyticsLogsSchema::class,
			AnalyticsDailySchema::class,
			AppDownloadTokenSchema::class,
			MonetizationSchema::class,
			PricingTierSchema::class,
			TierOffersSchema::class,
			PurchasesSchema::class,
			PurchaseEventsSchema::class,
			BulkMessagesSchema::class,
			BulkMessagesAppsSchema::class,
			OptionsSchema::class,
			OwnersSchema::class,
			UsersSchema::class,
			UserOptionsSchema::class,
			UserSecuritySchema::class,
			UserPasskeysSchema::class,
			AuthChallengesSchema::class,
			ServiceAccountsSchema::class,
			ServiceAccountAppsSchema::class,
			RolesSchema::class,
			RoleCapabilitiesSchema::class,
			RoleAssignmentSchema::class,
			OrganizationsSchema::class,
			OrganizationMembersSchema::class,
			IdentityFederationSchema::class,
			BackgroundJobsSchema::class,
			FailedJobsSchema::class,
		];

		foreach ( $schemas as $schema ) {
			// Indexed by logical (unprefixed) name; the prefix is added when a name is resolved.
			$name = $schema::get_table_name();

			$this->core[ $name instanceof TableName ? $name->value : $name ] = $schema;
		}

		$this->core_loaded = true;
	}

	/**
	 * Assert schema interface compliance.
	 *
	 * @param string $class_string
	 * @throws InvalidArgumentException
	 */
	protected function assert_implements_interface( string $class_string ) : void {
		if ( ! class_exists( $class_string ) ) {
			throw new InvalidArgumentException(
				sprintf( 'SchemaRegistry: Class "%s" does not exist.', $class_string )
			);
		}

		$interfaces = class_implements( $class_string ) ?: [];
		if ( ! in_array( DatabaseSchemaInterface::class, $interfaces, true ) ) {
			throw new InvalidArgumentException(
				sprintf(
					'SchemaRegistry: "%s" must implement %s.',
					$class_string,
					DatabaseSchemaInterface::class
				)
			);
		}
	}
}
