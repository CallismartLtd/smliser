<?php
/**
 * Platform roles in the admin dashboard: areas (AdminAreas), admin
 * capabilities never honoured inside organizations, the ownership bypass
 * (admin.all_owners), and who may hand out platform administration rights.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Admin\AdminAreas;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\Capability;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Security\RequestController;
use SmartLicenseServer\Security\SecurityAwareTrait;

final class PlatformAdminAccessTest extends TestCase {

	private function principal( string $role, int $owner_id = 1, string $owner_type = Owner::TYPE_INDIVIDUAL, ?array $capabilities = null ) : Principal {
		$role  = null === $capabilities
			? ( new Role() )->set_slug( $role )
			: ( new Role() )->set_slug( 'test_custom_role' )->set_capabilities( $capabilities );
		$owner = ( new Owner() )->set_id( $owner_id )->set_type( $owner_type );

		return new Principal( ( new User() )->set_id( 1 ), $role, $owner );
	}

	/*
	|--------
	| Areas
	|--------
	*/

	public function test_every_area_names_a_known_capability() : void {
		foreach ( [ ...AdminAreas::PAGES, ...AdminAreas::ACTIONS ] as $key => $capability ) {
			$this->assertTrue( Capability::exists( $capability ), "{$key}: {$capability}" );
		}
	}

	public function test_actions_resolve_to_their_area_and_unknown_ones_to_nothing() : void {
		$this->assertSame( 'admin.repository', AdminAreas::action_capability( 'save-app' ) );
		$this->assertSame( 'admin.repository', AdminAreas::action_capability( '/repository-browser/file/' ) );
		$this->assertSame( 'admin.repository', AdminAreas::action_capability( 'review-approve' ) );
		$this->assertSame( 'admin.repository', AdminAreas::page_capability( 'reviews' ) );
		$this->assertSame( 'admin.licenses', AdminAreas::action_capability( 'purchase-request-approve' ) );
		$this->assertSame( 'admin.accounts', AdminAreas::action_capability( 'search/users' ) );
		$this->assertSame( 'messaging.send_bulk', AdminAreas::action_capability( 'broadcast-save' ) );

		// The system administrator's alone: not in the map.
		foreach ( [ '', 'repository-browser/rename-app', 'options/save', 'cache/flush', 'update/run', 'search/users/extra', 'save-app/../options' ] as $action ) {
			$this->assertNull( AdminAreas::action_capability( $action ), $action );
		}
	}

	/**
	 * @return iterable<string, array{0: string, 1: array<string, bool>}>
	 */
	public static function areas_by_role() : iterable {
		$none = [ 'overview' => false, 'repository' => false, 'reviews' => false, 'licenses' => false, 'accounts' => false, 'broadcasts' => false, 'settings' => false, 'modules' => false, 'tools' => false ];

		yield 'system administrator' => [ 'system_admin', array_map( static fn () : bool => true, $none ) ];
		yield 'security administrator' => [ 'security_admin', [ 'overview' => true, 'accounts' => true ] + $none ];
		yield 'repository administrator' => [ 'repository_admin', [ 'overview' => true, 'repository' => true, 'reviews' => true, 'licenses' => true, 'broadcasts' => true ] + $none ];
		yield 'support agent' => [ 'support_agent', [ 'overview' => true, 'repository' => true, 'reviews' => true, 'licenses' => true, 'accounts' => true ] + $none ];
		yield 'resource owner' => [ 'resource_owner', $none ];
		yield 'app manager' => [ 'app_manager', $none ];
	}

	/**
	 * @param array<string, bool> $expected
	 */
	#[DataProvider( 'areas_by_role' )]
	public function test_each_platform_role_opens_its_areas_only( string $role, array $expected ) : void {
		$principal = $this->principal( $role );

		foreach ( $expected as $page => $allowed ) {
			$this->assertSame( $allowed, AdminAreas::allows_page( $principal, $page ), "{$role}: {$page}" );
		}

		$this->assertSame( in_array( true, $expected, true ), AdminAreas::may_enter( $principal ) );
	}

	public function test_an_extension_page_is_the_system_administrators_unless_it_names_an_area() : void {
		$this->assertNull( AdminAreas::page_capability( 'acme-reports' ) );
		$this->assertFalse( AdminAreas::allows( $this->principal( 'support_agent' ), AdminAreas::page_capability( 'acme-reports' ) ) );
		$this->assertTrue( AdminAreas::allows( $this->principal( 'support_agent' ), AdminAreas::page_capability( 'acme-reports', 'admin.licenses' ) ) );

		// A core page's area cannot be changed by what is declared.
		$this->assertSame( 'admin.accounts', AdminAreas::page_capability( 'accounts', 'admin.access' ) );
	}

	/*
	|-------------------------------------
	| Organizations never reach the admin
	|-------------------------------------
	*/

	public function test_admin_capabilities_are_void_inside_an_organization() : void {
		// A custom role that lists admin capabilities, held inside an organization.
		$in_org = $this->principal( 'x', 9, Owner::TYPE_ORGANIZATION, [ 'admin.access', 'admin.all_owners', 'admin.accounts', 'hosted_apps.update' ] );

		$this->assertFalse( $in_org->can( 'admin.access' ) );
		$this->assertFalse( $in_org->acts_for_every_owner() );
		$this->assertFalse( AdminAreas::may_enter( $in_org ) );
		$this->assertTrue( $in_org->can( 'hosted_apps.update' ), 'Other capabilities still apply.' );

		// The same role outside organizations.
		$this->assertTrue( $this->principal( 'x', 1, Owner::TYPE_INDIVIDUAL, [ 'admin.access', 'admin.all_owners' ] )->acts_for_every_owner() );
	}

	/*
	|-----------
	| Ownership
	|-----------
	*/

	/**
	 * @return string|null The error code, or null when allowed.
	 */
	private function ownership( Principal $principal, ?Software $app ) : ?string {
		$guard = new Guard();
		$guard->set_principal( $principal );

		$subject = new class( $guard ) {
			use SecurityAwareTrait;

			public function __construct( Guard $guard ) {
				$this->guard = $guard;
			}

			public function check( ?Software $app ) : void {
				$this->check_record_app_ownership( $app );
			}
		};

		try {
			$subject->check( $app );
			return null;
		} catch ( RequestException $e ) {
			return $e->get_error_code();
		}
	}

	public function test_platform_roles_with_all_owners_work_on_every_owners_records() : void {
		$foreign = ( new Software() )->set_id( 3 )->set_owner_id( 42 );

		$this->assertNull( $this->ownership( $this->principal( 'repository_admin' ), $foreign ) );
		$this->assertNull( $this->ownership( $this->principal( 'support_agent' ), $foreign ) );
		$this->assertNull( $this->ownership( $this->principal( 'repository_admin' ), null ), 'A record whose app is gone.' );

		$this->assertSame( 'unuathorized_app_access', $this->ownership( $this->principal( 'security_admin' ), $foreign ) );
		$this->assertSame( 'unuathorized_app_access', $this->ownership( $this->principal( 'resource_owner' ), $foreign ) );
	}

	/*
	|--------------------------------------
	| Handing out platform administration
	|--------------------------------------
	*/

	private function grant( Principal $principal, Role $role, array $caps = [] ) : ?string {
		$guard = new Guard();
		$guard->set_principal( $principal );

		$controller = ( new ReflectionClass( RequestController::class ) )->newInstanceWithoutConstructor();
		( new ReflectionClass( RequestController::class ) )->getProperty( 'guard' )->setValue( $controller, $guard );

		try {
			( new \ReflectionMethod( RequestController::class, 'assert_may_grant' ) )->invoke( $controller, $role, $caps );
			return null;
		} catch ( RequestException $e ) {
			return $e->get_error_code();
		}
	}

	public function test_only_the_system_administrator_gives_platform_administration_rights() : void {
		$security = $this->principal( 'security_admin' );
		$system   = $this->principal( 'system_admin' );

		foreach ( [ 'system_admin', 'security_admin', 'repository_admin', 'support_agent' ] as $slug ) {
			$this->assertSame( 'unauthorized_scope', $this->grant( $security, ( new Role() )->set_slug( $slug ) ), $slug );
			$this->assertNull( $this->grant( $system, ( new Role() )->set_slug( $slug ) ), $slug );
		}

		// Organization and owner roles: the security administrator's job.
		foreach ( [ 'viewer', 'app_manager', 'organization_admin', 'resource_owner' ] as $slug ) {
			$this->assertNull( $this->grant( $security, ( new Role() )->set_slug( $slug ) ), $slug );
		}

		// A custom role with an admin capability is platform administration too.
		$this->assertSame( 'unauthorized_scope', $this->grant( $security, ( new Role() )->set_slug( 'helpdesk' ), [ 'repository.view', 'admin.all_owners' ] ) );
		$this->assertNull( $this->grant( $security, ( new Role() )->set_slug( 'helpdesk' ), [ 'repository.view' ] ) );
	}

	public function test_the_role_picker_offers_platform_roles_to_the_system_administrator_only() : void {
		$this->assertTrue( ( new Role() )->set_slug( 'support_agent' )->grants_platform_admin() );
		$this->assertTrue( ( new Role() )->set_slug( 'system_admin' )->grants_platform_admin() );
		$this->assertFalse( ( new Role() )->set_slug( 'organization_admin' )->grants_platform_admin() );
		$this->assertTrue( ( new Role() )->set_slug( 'helpdesk' )->set_capabilities( [ 'admin.access' ] )->grants_platform_admin() );
	}
}
