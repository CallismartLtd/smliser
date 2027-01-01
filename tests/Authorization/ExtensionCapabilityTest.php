<?php
/**
 * Extension-registered capabilities and admin pages/actions.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Authorization;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Admin\AdminAreas;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\Capability;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;

final class ExtensionCapabilityTest extends TestCase {

	protected function tearDown() : void {
		Capability::clear_registered();
		AdminAreas::clear_registered();
	}

	public function test_an_extension_capability_is_registered_and_granted_to_the_system_administrator() : void {
		Capability::register( 'backups', 'backups.manage', 'Manage backups' );

		$this->assertTrue( Capability::exists( 'backups.manage' ) );
		$this->assertSame( 'Manage backups', Capability::all()['backups.manage'] );
		$this->assertContains( 'backups.manage', DefaultRoles::get( 'system_admin' )['capabilities'] );
		$this->assertNotContains( 'backups.manage', DefaultRoles::get( 'security_admin' )['capabilities'] );

		// Registering the same capability again is harmless.
		Capability::register( 'backups', 'backups.manage', 'Manage backups' );
		$this->assertTrue( Capability::exists( 'backups.manage' ) );
	}

	public function test_extension_capabilities_cannot_override_built_ins_or_break_naming() : void {
		$this->assertInvalid( static fn () => Capability::register( 'admin', 'admin.access', 'Changed' ), 'built-in' );
		$this->assertInvalid( static fn () => Capability::register( 'Backups', 'Backups.manage', 'Manage backups' ), 'domain' );
		$this->assertInvalid( static fn () => Capability::register( 'backups', 'other.manage', 'Manage backups' ), 'belong' );
		$this->assertInvalid( static fn () => Capability::register( 'backups', 'backups', 'Manage backups' ), 'invalid' );
		$this->assertInvalid( static fn () => Capability::register( 'backups', 'backups.manage', '' ), 'description' );

		Capability::register( 'backups', 'backups.manage', 'Manage backups' );
		$this->assertInvalid( static fn () => Capability::register( 'backups', 'backups.manage', 'Something else' ), 'already registered' );
	}

	public function test_extension_admin_pages_and_actions_are_authorized_by_their_capability() : void {
		Capability::register( 'backups', 'backups.manage', 'Manage backups' );

		AdminAreas::register_page( 'backups', 'backups.manage' );
		AdminAreas::register_actions( [ 'backups/run', 'backups-*' ], 'backups.manage' );

		$this->assertSame( 'backups.manage', AdminAreas::page_capability( 'backups' ) );
		$this->assertSame( 'backups.manage', AdminAreas::action_capability( 'backups/run' ) );
		$this->assertSame( 'backups.manage', AdminAreas::action_capability( 'backups-create' ) );

		$allowed = $this->principal( 'system_admin' );
		$role    = $this->principal( 'custom', [ 'admin.access', 'backups.manage' ] );
		$none    = $this->principal( 'custom', [ 'admin.access' ] );

		$this->assertTrue( AdminAreas::allows_page( $allowed, 'backups' ) );
		$this->assertTrue( AdminAreas::allows_page( $role, 'backups' ) );
		$this->assertFalse( AdminAreas::allows_page( $none, 'backups' ) );
		$this->assertTrue( AdminAreas::allows( $role, AdminAreas::action_capability( 'backups/run' ) ) );
		$this->assertFalse( AdminAreas::allows( $none, AdminAreas::action_capability( 'backups/run' ) ) );

		// Unknown actions still fail closed.
		$this->assertNull( AdminAreas::action_capability( 'backups/../options' ) );
		$this->assertNull( AdminAreas::action_capability( 'something-else' ) );
	}

	public function test_extension_registrations_cannot_override_core_or_each_other() : void {
		Capability::register( 'backups', 'backups.manage', 'Manage backups' );
		Capability::register( 'other', 'other.manage', 'Manage others' );

		AdminAreas::register_action( 'backups/run', 'backups.manage' );

		$this->assertInvalid( static fn () => AdminAreas::register_action( 'purchase-request-approve', 'backups.manage' ), 'defined by the app' );
		$this->assertInvalid( static fn () => AdminAreas::register_action( 'purchase-*', 'backups.manage' ), 'defined by the app' );
		$this->assertInvalid( static fn () => AdminAreas::register_action( 'backups/run', 'other.manage' ), 'overlaps' );
		$this->assertInvalid( static fn () => AdminAreas::register_action( 'backups/*', 'backups.manage' ), 'overlaps' );
		$this->assertInvalid( static fn () => AdminAreas::register_action( 'backups/run', 'missing.capability' ), 'Unknown capability' );
		$this->assertInvalid( static fn () => AdminAreas::register_page( 'overview', 'backups.manage' ), 'cannot be registered' );
		$this->assertInvalid( static fn () => AdminAreas::register_page( 'backup page', 'backups.manage' ), 'cannot be registered' );

		// Registering the same pattern for the same capability again is harmless.
		AdminAreas::register_action( 'backups/run', 'backups.manage' );
		$this->assertSame( 'backups.manage', AdminAreas::action_capability( 'backups/run' ) );
	}

	private function principal( string $role, ?array $capabilities = null ) : Principal {
		$role = null === $capabilities
			? ( new Role() )->set_slug( $role )
			: ( new Role() )->set_slug( 'custom' )->set_capabilities( $capabilities );
		$owner = ( new Owner() )->set_id( 1 )->set_type( Owner::TYPE_INDIVIDUAL );

		return new Principal( ( new User() )->set_id( 1 ), $role, $owner );
	}

	private function assertInvalid( callable $callback, string $message ) : void {
		try {
			$callback();
			$this->fail( 'Expected an InvalidArgumentException: ' . $message );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsStringIgnoringCase( $message, $e->getMessage() );
		}
	}
}
