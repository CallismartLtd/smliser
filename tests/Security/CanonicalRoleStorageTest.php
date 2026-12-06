<?php
/**
 * Canonical roles take their capabilities from code, custom roles from the
 * database; and the migration that stops storing canonical capabilities.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Security;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Schema\Migrations\CanonicalRolesFromCode;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/json-functions.php';

final class CanonicalRoleStorageTest extends TestCase {

	private Database $db;

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		SchemaRegistry::instance()->set_prefix( 'smliser_' );

		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );

		foreach ( [
			'CREATE TABLE ' . TableName::ROLES->table() . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, label TEXT NOT NULL, is_canonical INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)',
			'CREATE TABLE ' . TableName::ROLE_CAPS->table() . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, role_id INTEGER NOT NULL, capabilities TEXT)',
			'CREATE TABLE ' . TableName::PRINCIPAL_ROLES->table() . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, principal_id INTEGER, role_id INTEGER, owner_id INTEGER)',
		] as $sql ) {
			$this->db->execute( $sql, [] );
		}

		( new ReflectionClass( DataStore::class ) )->getProperty( 'DB' )->setValue( null, $this->db );
	}

	/**
	 * Store a role row and its capabilities row, the way older versions did.
	 *
	 * @param list<string> $capabilities
	 */
	private function stored_role( string $slug, bool $canonical, array $capabilities ) : int {
		$this->db->insert( TableName::ROLES->table(), [ 'slug' => $slug, 'label' => ucfirst( $slug ), 'is_canonical' => (int) $canonical ] );
		$id = (int) $this->db->get_insert_id();
		$this->db->insert( TableName::ROLE_CAPS->table(), [ 'role_id' => $id, 'capabilities' => json_encode( $capabilities ) ] );

		return $id;
	}

	private function caps_rows( int $role_id ) : int {
		return (int) $this->db->get_var( 'SELECT COUNT(*) FROM ' . TableName::ROLE_CAPS->table() . ' WHERE role_id = ?', [ $role_id ] );
	}

	/*
	|--------------
	| Role objects
	|--------------
	*/

	public function test_a_canonical_role_ignores_capabilities_given_to_it() : void {
		$role = ( new Role() )->set_slug( 'app_manager' )->set_capabilities( [ 'analytics.view' ] );

		$this->assertTrue( $role->get_is_canonical() );
		$this->assertSame( DefaultRoles::get( 'app_manager' )['capabilities'], $role->get_capabilities() );
		$this->assertTrue( $role->has_capability( 'hosted_apps.edit_assets' ) );
		$this->assertSame( DefaultRoles::get( 'app_manager' )['capabilities'], $role->to_array()['capabilities'] );
	}

	public function test_a_custom_role_keeps_its_own_capabilities() : void {
		$role = ( new Role() )->set_slug( 'release_bot' )->set_capabilities( [ 'hosted_apps.update' ] );

		$this->assertFalse( $role->get_is_canonical() );
		$this->assertSame( [ 'hosted_apps.update' ], $role->get_capabilities() );
		$this->assertFalse( $role->has_capability( 'hosted_apps.edit_assets' ) );
	}

	/*
	|----------
	| Loading
	|----------
	*/

	public function test_a_stored_canonical_role_reads_its_capabilities_from_code() : void {
		// An installation whose stored copy is outdated: app_manager without edit_assets.
		$this->stored_role( 'app_manager', true, [ 'hosted_apps.create', 'hosted_apps.update', 'hosted_apps.upload_assets', 'hosted_apps.change_status' ] );

		$role = Role::get_by_slug( 'app_manager' );

		$this->assertSame( DefaultRoles::get( 'app_manager' )['capabilities'], $role->get_capabilities() );
		$this->assertTrue( $role->has_capability( 'hosted_apps.edit_assets' ) );
	}

	public function test_a_role_stored_as_custom_with_a_built_in_slug_is_still_built_in() : void {
		$this->stored_role( 'viewer', false, [ 'hosted_apps.delete' ] );

		$role = Role::get_by_slug( 'viewer' );

		$this->assertTrue( $role->get_is_canonical() );
		$this->assertFalse( $role->has_capability( 'hosted_apps.delete' ) );
	}

	public function test_a_built_in_role_no_longer_in_code_grants_nothing() : void {
		$this->stored_role( 'retired_role', true, [ 'hosted_apps.delete' ] );

		$role = Role::get_by_slug( 'retired_role' );

		$this->assertTrue( $role->get_is_canonical() );
		$this->assertSame( [], $role->get_capabilities() );
	}

	public function test_a_custom_role_loads_its_stored_capabilities_and_skips_unknown_ones() : void {
		$this->stored_role( 'release_bot', false, [ 'hosted_apps.update', 'no.such.capability', 'hosted_apps.edit_assets' ] );

		$role = Role::get_by_slug( 'release_bot' );

		$this->assertFalse( $role->get_is_canonical() );
		$this->assertSame( [ 'hosted_apps.update', 'hosted_apps.edit_assets' ], $role->get_capabilities() );
	}

	/*
	|---------
	| Saving
	|---------
	*/

	public function test_saving_a_canonical_role_stores_no_capabilities() : void {
		$role = ( new Role() )->set_slug( 'license_manager' )->set_label( 'License Manager' )->set_capabilities( [ 'hosted_apps.delete' ] );

		$this->assertTrue( $role->save() );
		$this->assertGreaterThan( 0, $role->get_id() );
		$this->assertSame( 0, $this->caps_rows( $role->get_id() ) );
		$this->assertSame( 1, (int) $this->db->get_var( 'SELECT is_canonical FROM ' . TableName::ROLES->table() . ' WHERE id = ?', [ $role->get_id() ] ) );
	}

	public function test_saving_a_canonical_role_removes_a_stored_copy() : void {
		$id = $this->stored_role( 'analyst', true, [ 'analytics.view' ] );

		$this->assertTrue( Role::get_by_slug( 'analyst' )->save() );
		$this->assertSame( 0, $this->caps_rows( $id ) );
	}

	public function test_saving_a_custom_role_stores_its_capabilities() : void {
		$role = ( new Role() )->set_slug( 'release_bot' )->set_label( 'Release bot' )->set_capabilities( [ 'hosted_apps.update', 'hosted_apps.edit_assets' ] );

		$this->assertTrue( $role->save() );
		$this->assertSame( 1, $this->caps_rows( $role->get_id() ) );
		$this->assertSame( [ 'hosted_apps.update', 'hosted_apps.edit_assets' ], Role::get_by_slug( 'release_bot' )->get_capabilities() );
	}

	/*
	|-------------
	| Migration
	|-------------
	*/

	public function test_migration_stops_storing_canonical_capabilities_and_reverts() : void {
		$owner_id  = $this->stored_role( 'resource_owner', true, [ 'hosted_apps.create' ] );
		$viewer_id = $this->stored_role( 'viewer', false, [ 'repository.view' ] );
		$retired   = $this->stored_role( 'retired_role', true, [ 'analytics.view' ] );
		$custom_id = $this->stored_role( 'release_bot', false, [ 'hosted_apps.update' ] );
		$before    = $this->db->get_results( 'SELECT * FROM ' . TableName::ROLE_CAPS->table() . ' ORDER BY id', [] );

		$migration = new CanonicalRolesFromCode( $this->db );
		$migration->up();

		foreach ( [ $owner_id, $viewer_id, $retired ] as $id ) {
			$this->assertSame( 0, $this->caps_rows( $id ), "role {$id}" );
		}

		$this->assertSame( 1, $this->caps_rows( $custom_id ), 'A custom role keeps its capabilities.' );
		$this->assertSame( 1, (int) $this->db->get_var( 'SELECT is_canonical FROM ' . TableName::ROLES->table() . ' WHERE id = ?', [ $viewer_id ] ) );

		// Every built-in role exists, so it can be assigned.
		$slugs = array_map( 'strval', $this->db->get_col( 'SELECT slug FROM ' . TableName::ROLES->table(), [] ) );
		$this->assertSame( [], array_diff( array_keys( DefaultRoles::all() ), $slugs ) );

		// Running again changes nothing.
		$migration->up();
		$this->assertSame( 1, (int) $this->db->get_var( 'SELECT COUNT(*) FROM ' . TableName::ROLE_CAPS->table(), [] ) );

		// down(): the old rows exactly, and only the roles that were there.
		$migration->down();
		$this->assertEquals( $before, $this->db->get_results( 'SELECT * FROM ' . TableName::ROLE_CAPS->table() . ' ORDER BY id', [] ) );
		$this->assertSame( 0, (int) $this->db->get_var( 'SELECT is_canonical FROM ' . TableName::ROLES->table() . ' WHERE id = ?', [ $viewer_id ] ) );
		$this->assertEqualsCanonicalizing( [ 'resource_owner', 'viewer', 'retired_role', 'release_bot' ], array_map( 'strval', $this->db->get_col( 'SELECT slug FROM ' . TableName::ROLES->table(), [] ) ) );
	}

	public function test_migration_down_keeps_an_added_role_that_was_assigned_since() : void {
		$migration = new CanonicalRolesFromCode( $this->db );
		$migration->up();

		$app_manager = (int) $this->db->get_var( 'SELECT id FROM ' . TableName::ROLES->table() . ' WHERE slug = ?', [ 'app_manager' ] );
		$this->db->insert( TableName::PRINCIPAL_ROLES->table(), [ 'principal_id' => 7, 'role_id' => $app_manager, 'owner_id' => 3 ] );

		$migration->down();

		$this->assertSame( [ 'app_manager' ], array_map( 'strval', $this->db->get_col( 'SELECT slug FROM ' . TableName::ROLES->table(), [] ) ) );
	}
}
