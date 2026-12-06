<?php
/**
 * Service account API keys: regenerate, revoke, key health and the admin
 * action that does both.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Accounts;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Security\RequestController;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/json-functions.php';

final class ServiceAccountApiKeyTest extends TestCase {

	private Database $db;

	/**
	 * IDs differ between tests: ServiceAccount::get_by_id() keeps what it loaded.
	 */
	private static int $next_id = 500;

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		SchemaRegistry::instance()->set_prefix( 'smliser_' );
		ServiceAccount::set_keys( 'test-secret', 'test-salt' );

		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->db->execute(
			'CREATE TABLE ' . TableName::SERVICE_ACCOUNTS->table() . ' (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				identifier TEXT NOT NULL,
				owner_id INTEGER NOT NULL,
				display_name TEXT NOT NULL,
				description TEXT,
				api_key_hash TEXT NOT NULL,
				status TEXT NOT NULL DEFAULT "active",
				created_at TEXT,
				updated_at TEXT NOT NULL,
				last_used_at TEXT
			)',
			[]
		);

		$property = ( new ReflectionClass( DataStore::class ) )->getProperty( 'DB' );
		$property->setValue( null, $this->db );
	}

	/**
	 * Insert a service account row and load it.
	 *
	 * @param array<string, mixed> $row
	 */
	private function account( array $row = [] ) : ServiceAccount {
		$id = self::$next_id++;

		$this->db->insert( TableName::SERVICE_ACCOUNTS->table(), $row + [
			'id'           => $id,
			'identifier'   => 'sa_test-' . $id,
			'owner_id'     => 1,
			'display_name' => 'Bot ' . $id,
			'description'  => '',
			'api_key_hash' => password_hash( 'old', PASSWORD_BCRYPT ),
			'status'       => 'active',
			'created_at'   => '2026-01-01 00:00:00',
			'updated_at'   => '2026-01-01 00:00:00',
		] );

		return ServiceAccount::get_by_id( $id );
	}

	private function stored_hash( ServiceAccount $account ) : string {
		return (string) $this->db->get_var( 'SELECT api_key_hash FROM ' . TableName::SERVICE_ACCOUNTS->table() . ' WHERE id = ?', [ $account->get_id() ] );
	}

	public function test_regenerated_key_signs_in_and_keeps_the_identifier() : void {
		$account    = $this->account();
		$identifier = $account->get_identifier();
		$old_hash   = $this->stored_hash( $account );

		$data = $account->regenerate_api_key();

		$this->assertSame( $identifier, $data->get( 'identifier' ) );
		$this->assertSame( $identifier, $account->get_identifier() );
		$this->assertNotSame( $old_hash, $this->stored_hash( $account ) );
		$this->assertSame( $account->get_id(), ServiceAccount::verify_api_key( (string) $data->get( 'api_key' ) )->get_id() );
	}

	public function test_regenerating_stops_the_previous_key() : void {
		$account = $this->account();
		$first   = (string) $account->regenerate_api_key()->get( 'api_key' );

		$account->regenerate_api_key();

		$this->expectException( Exception::class );
		ServiceAccount::verify_api_key( $first );
	}

	public function test_revoked_key_no_longer_signs_in() : void {
		$account = $this->account();
		$key     = (string) $account->regenerate_api_key()->get( 'api_key' );

		$account->revoke_api_key();

		$this->assertFalse( $account->has_api_key() );
		$this->assertSame( '', $this->stored_hash( $account ) );

		try {
			ServiceAccount::verify_api_key( $key );
			$this->fail( 'A revoked key signed in.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'key_mismatch', $e->get_error_code() );
		}
	}

	public function test_unsaved_account_has_no_key_to_change() : void {
		$this->expectException( Exception::class );
		( new ServiceAccount() )->revoke_api_key();
	}

	public function test_key_filters_and_health() : void {
		$this->account( [ 'api_key_hash' => '' ] );
		$this->account( [ 'last_used_at' => null ] );
		$this->account( [ 'last_used_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-200 days' ) ) ] );
		$this->account( [ 'last_used_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) ), 'status' => 'suspended', 'display_name' => 'Nightly importer' ] );

		$this->assertSame( [ 'no_key' => 1, 'never_used' => 1, 'stale' => 1 ], ServiceAccount::count_key_health() );

		$this->assertSame( 1, ServiceAccount::find_all( '', '', 1, 20, ServiceAccount::KEY_FILTER_NONE )['pagination']['total'] );
		$this->assertSame( 1, ServiceAccount::find_all( '', '', 1, 20, ServiceAccount::KEY_FILTER_UNUSED )['pagination']['total'] );
		$this->assertSame( 1, ServiceAccount::find_all( '', '', 1, 20, ServiceAccount::KEY_FILTER_STALE )['pagination']['total'] );
		$this->assertSame( 1, ServiceAccount::find_all( '', 'suspended' )['pagination']['total'] );
		$this->assertSame( 'Nightly importer', ServiceAccount::find_all( 'nightly' )['items'][0]->get_display_name() );
		$this->assertSame( 4, ServiceAccount::find_all()['pagination']['total'] );
	}

	/*
	|------------------------------
	| The admin action
	|------------------------------
	*/

	private function controller( string $role_slug ) : RequestController {
		$role  = ( new Role() )->set_slug( $role_slug )->set_capabilities( DefaultRoles::get( $role_slug )['capabilities'] );
		$guard = new Guard();
		$guard->set_principal( new Principal( ( new User() )->set_id( 1 ), $role ) );

		$controller = ( new ReflectionClass( RequestController::class ) )->newInstanceWithoutConstructor();
		( new ReflectionClass( RequestController::class ) )->getProperty( 'guard' )->setValue( $controller, $guard );

		return $controller;
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request( array $params ) : Request {
		$request = new Request();

		foreach ( $params as $name => $value ) {
			$request->set( $name, $value );
		}

		return $request;
	}

	private function error_code( Response $response ) : string {
		return (string) $response->get_exception()->get_error_code();
	}

	public function test_admin_regenerates_and_gets_the_key_once() : void {
		$account  = $this->account();
		$response = $this->controller( 'system_admin' )->service_account_api_key( $this->request( [ 'id' => $account->get_id(), 'key_action' => 'regenerate' ] ) );
		$body     = $response->get_body();

		$this->assertTrue( $body['success'] );
		$this->assertSame( $account->get_id(), ServiceAccount::verify_api_key( (string) $body['data']['api_keys']->get( 'api_key' ) )->get_id() );
	}

	public function test_admin_revokes() : void {
		$account  = $this->account();
		$response = $this->controller( 'system_admin' )->service_account_api_key( $this->request( [ 'id' => $account->get_id(), 'key_action' => 'revoke' ] ) );

		$this->assertTrue( $response->get_body()['success'] );
		$this->assertArrayNotHasKey( 'api_keys', $response->get_body()['data'] );
		$this->assertSame( '', $this->stored_hash( $account ) );
	}

	public function test_other_roles_are_refused() : void {
		$account  = $this->account();
		$response = $this->controller( 'resource_owner' )->service_account_api_key( $this->request( [ 'id' => $account->get_id(), 'key_action' => 'revoke' ] ) );

		$this->assertSame( 'unauthorized_scope', $this->error_code( $response ) );
		$this->assertNotSame( '', $this->stored_hash( $account ) );
	}

	public function test_unknown_account_is_not_found() : void {
		$response = $this->controller( 'system_admin' )->service_account_api_key( $this->request( [ 'id' => 99999, 'key_action' => 'revoke' ] ) );

		$this->assertSame( 'not_found', $this->error_code( $response ) );
		$this->assertSame( 404, $response->get_exception()->get_error_data()['status'] );
	}

	public function test_unknown_action_is_refused() : void {
		$account  = $this->account();
		$response = $this->controller( 'system_admin' )->service_account_api_key( $this->request( [ 'id' => $account->get_id(), 'key_action' => 'delete' ] ) );

		$this->assertSame( 'invalid_param', $this->error_code( $response ) );
		$this->assertNotSame( '', $this->stored_hash( $account ) );
	}
}
