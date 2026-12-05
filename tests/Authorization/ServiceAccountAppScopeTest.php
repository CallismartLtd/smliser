<?php
declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Authorization;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Security\SecurityAwareTrait;

/**
 * A service account API key limited to some apps works only on those, and
 * creates no apps; without a limit it works on every app of its owner.
 */
final class ServiceAccountAppScopeTest extends TestCase {

	public function test_unscoped_key_works_on_every_app_of_its_owner() : void {
		$account = $this->account( [] );

		$this->assertFalse( $account->is_app_scoped() );
		$this->assertNull( $this->check( $account, 'resource_owner', $this->app( 11, 7 ) ) );
		$this->assertNull( $this->check( $account, 'resource_owner', $this->app( 12, 7 ) ) );
	}

	public function test_unscoped_key_may_create_apps() : void {
		$this->assertNull( $this->check( $this->account( [] ), 'resource_owner', new Software() ) );
	}

	public function test_scoped_key_works_on_its_apps() : void {
		$this->assertNull( $this->check( $this->account( [ 11 ] ), 'resource_owner', $this->app( 11, 7 ) ) );
	}

	public function test_scoped_key_does_not_see_other_apps_of_its_owner() : void {
		$this->assertSame( 'resource_not_found', $this->check( $this->account( [ 11 ] ), 'resource_owner', $this->app( 12, 7 ) ) );
	}

	public function test_scoped_key_cannot_create_apps() : void {
		$this->assertSame( 'unauthorized_scope', $this->check( $this->account( [ 11 ] ), 'resource_owner', new Software() ) );
	}

	public function test_scope_binds_even_a_system_admin_role() : void {
		$this->assertSame( 'resource_not_found', $this->check( $this->account( [ 11 ] ), 'system_admin', $this->app( 12, 99 ) ) );
		$this->assertNull( $this->check( $this->account( [ 11 ] ), 'system_admin', $this->app( 11, 99 ) ) );
	}

	public function test_scope_does_not_widen_ownership() : void {
		// An app of another owner stays out of reach even when listed.
		$this->assertSame( 'unuathorized_app_access', $this->check( $this->account( [ 13 ] ), 'resource_owner', $this->app( 13, 8 ) ) );
	}

	public function test_users_are_not_affected() : void {
		$owner = ( new Owner() )->set_id( 7 )->set_type( Owner::TYPE_INDIVIDUAL );
		$role  = ( new Role() )->set_slug( 'resource_owner' )->set_capabilities( DefaultRoles::get( 'resource_owner' )['capabilities'] );

		$this->assertNull( $this->run_check( new Principal( new User(), $role, $owner ), new Software() ) );
	}

	public function test_set_app_ids_normalizes() : void {
		$account = $this->account( [ '12', 3, 12, 0, -4, 'x' ] );

		$this->assertSame( [ 3, 12 ], $account->get_app_ids() );
		$this->assertTrue( $account->may_work_on_app( 3 ) );
		$this->assertFalse( $account->may_work_on_app( 4 ) );
		$this->assertFalse( $account->may_work_on_app( 0 ) );
	}

	/**
	 * @param array<int|string> $app_ids
	 */
	private function account( array $app_ids ) : ServiceAccount {
		return ( new ServiceAccount() )->set_app_ids( $app_ids );
	}

	private function app( int $id, int $owner_id ) : Software {
		$app = new Software();
		$app->set_id( $id );
		$app->set_owner_id( $owner_id );

		return $app;
	}

	/**
	 * @return string|null The error code, or null when allowed.
	 */
	private function check( ServiceAccount $account, string $role_slug, Software $app ) : ?string {
		$owner = ( new Owner() )->set_id( 7 )->set_type( Owner::TYPE_INDIVIDUAL );
		$role  = ( new Role() )->set_slug( $role_slug )->set_capabilities( DefaultRoles::get( $role_slug )['capabilities'] );

		return $this->run_check( new Principal( $account, $role, $owner ), $app );
	}

	private function run_check( Principal $principal, Software $app ) : ?string {
		$guard = new Guard();
		$guard->set_principal( $principal );

		$subject = new class( $guard ) {
			use SecurityAwareTrait;

			public function __construct( Guard $guard ) {
				$this->guard = $guard;
			}

			public function run( Software $app ) : void {
				$this->check_app_ownership( $app );
			}
		};

		try {
			$subject->run( $app );
			return null;
		} catch ( RequestException $e ) {
			return (string) $e->get_error_code();
		}
	}
}
