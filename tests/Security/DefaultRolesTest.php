<?php
/**
 * What each built-in role can do, checked against the capabilities the code
 * asks for (HostingController, OwnerAppScope, the REST handlers,
 * Monetization\Controller, AppOwnerScope, RequestController).
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Security\Permission\Capability;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;

final class DefaultRolesTest extends TestCase {

	/**
	 * Operations, with the capabilities the code checks for them ("any" of
	 * them is enough).
	 *
	 * @var array<string, list<string>>
	 */
	private const OPERATIONS = [
		// Apps.
		'create an app'                    => [ 'hosted_apps.create' ],
		'edit an app / publish a version'  => [ 'hosted_apps.update' ],
		'change an app status'             => [ 'hosted_apps.change_status' ],
		'delete an app'                    => [ 'hosted_apps.delete' ],
		'transfer an app'                  => [ 'hosted_apps.transfer' ],
		'upload a new artifact (REST)'     => [ 'hosted_apps.upload_assets' ],
		'replace an artifact (REST PUT)'   => [ 'hosted_apps.edit_assets' ],
		'delete an artifact'               => [ 'hosted_apps.delete_assets', 'hosted_apps.edit_assets' ],
		'upload an image'                  => [ 'hosted_apps.upload_assets', 'hosted_apps.edit_assets' ],
		'replace an image (REST PUT)'      => [ 'hosted_apps.edit_assets' ],
		'delete an image'                  => [ 'hosted_apps.delete_assets' ],
		'download package files'           => [ 'hosted_apps.access_files', 'repository.download' ],
		'see an app'                       => [ 'hosted_apps.update', 'repository.view', 'analytics.view' ],
		'see app statistics'               => [ 'analytics.view' ],
		'reply to or delete app reviews'   => [ 'hosted_apps.manage_reviews' ],

		// Money.
		'turn monetization on'             => [ 'monetization.create' ],
		'edit monetization'                => [ 'monetization.update' ],
		'add a pricing tier'               => [ 'monetization.pricing.create' ],
		'remove a pricing tier'            => [ 'monetization.pricing.delete' ],
		'issue a license'                  => [ 'monetization.license.issue' ],
		'change a license'                 => [ 'monetization.license.update' ],
		'revoke a license'                 => [ 'monetization.license.revoke' ],
		'free a licensed site'             => [ 'monetization.license.uninstall_domain' ],
		'delete a license'                 => [ 'monetization.license.delete' ],

		// People and keys.
		'manage service accounts'          => [ 'security.service_account.update' ],
		'manage organization members'      => [ 'security.organization.update_members' ],
		'manage roles'                     => [ 'security.role.update' ],
		'see accounts'                     => [ 'security.user.view' ],

		// The admin dashboard (platform roles only).
		'open the admin dashboard'         => [ 'admin.access' ],
		'work on every owner\'s records'   => [ 'admin.all_owners' ],
		'use the admin Repository'         => [ 'admin.repository' ],
		'use the admin Licenses'           => [ 'admin.licenses' ],
		'use the admin Accounts'           => [ 'admin.accounts' ],
		'send broadcasts'                  => [ 'messaging.send_bulk' ],
	];

	/**
	 * What each role is for: the operations it must be able to do. Every
	 * other operation it must not be able to do.
	 *
	 * @var array<string, list<string>>
	 */
	private const INTENT = [
		'resource_owner'     => [
			'create an app', 'edit an app / publish a version', 'change an app status', 'delete an app', 'transfer an app',
			'upload a new artifact (REST)', 'replace an artifact (REST PUT)', 'delete an artifact',
			'upload an image', 'replace an image (REST PUT)', 'delete an image', 'download package files', 'see an app', 'see app statistics',
			'reply to or delete app reviews',
			'turn monetization on', 'edit monetization', 'add a pricing tier', 'remove a pricing tier',
			'issue a license', 'change a license', 'revoke a license', 'free a licensed site', 'delete a license',
			'manage service accounts',
		],
		'organization_admin' => [
			'create an app', 'edit an app / publish a version', 'change an app status', 'delete an app', 'transfer an app',
			'upload a new artifact (REST)', 'replace an artifact (REST PUT)', 'delete an artifact',
			'upload an image', 'replace an image (REST PUT)', 'delete an image', 'download package files', 'see an app', 'see app statistics',
			'reply to or delete app reviews',
			'turn monetization on', 'edit monetization', 'add a pricing tier', 'remove a pricing tier',
			'issue a license', 'change a license', 'revoke a license', 'free a licensed site', 'delete a license',
			'manage service accounts', 'manage organization members',
		],
		'resource_admin'     => [
			'create an app', 'edit an app / publish a version', 'change an app status', 'delete an app',
			'upload a new artifact (REST)', 'replace an artifact (REST PUT)', 'delete an artifact',
			'upload an image', 'replace an image (REST PUT)', 'delete an image', 'download package files', 'see an app', 'see app statistics',
			'reply to or delete app reviews',
			'turn monetization on', 'edit monetization', 'add a pricing tier', 'remove a pricing tier',
			'issue a license', 'change a license', 'revoke a license', 'free a licensed site', 'delete a license',
		],
		'app_manager'        => [
			'create an app', 'edit an app / publish a version', 'change an app status',
			'upload a new artifact (REST)', 'replace an artifact (REST PUT)', 'delete an artifact',
			'upload an image', 'replace an image (REST PUT)', 'delete an image', 'download package files', 'see an app', 'see app statistics',
			'reply to or delete app reviews',
		],
		'license_manager'    => [
			'see an app', 'add a pricing tier', 'remove a pricing tier',
			'issue a license', 'change a license', 'revoke a license', 'free a licensed site',
		],
		'security_admin'     => [
			'manage service accounts', 'manage organization members', 'manage roles', 'see accounts',
			'open the admin dashboard', 'use the admin Accounts',
		],
		'repository_admin'   => [
			'create an app', 'edit an app / publish a version', 'change an app status', 'delete an app',
			'upload a new artifact (REST)', 'replace an artifact (REST PUT)', 'delete an artifact',
			'upload an image', 'replace an image (REST PUT)', 'delete an image', 'download package files', 'see an app', 'see app statistics',
			'reply to or delete app reviews',
			'turn monetization on', 'edit monetization', 'add a pricing tier', 'remove a pricing tier',
			'issue a license', 'change a license', 'revoke a license', 'free a licensed site', 'delete a license',
			'open the admin dashboard', 'work on every owner\'s records', 'use the admin Repository', 'use the admin Licenses', 'send broadcasts',
		],
		'support_agent'      => [
			'download package files', 'see an app', 'see app statistics',
			'issue a license', 'change a license', 'free a licensed site', 'see accounts',
			'open the admin dashboard', 'work on every owner\'s records', 'use the admin Repository', 'use the admin Licenses', 'use the admin Accounts',
		],
		'analyst'            => [ 'see an app', 'see app statistics' ],
		'viewer'             => [ 'see an app', 'download package files' ],
	];

	private function role( string $slug ) : Role {
		return ( new Role() )->set_slug( $slug );
	}

	/**
	 * @return iterable<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function matrix() : iterable {
		foreach ( self::INTENT as $slug => $allowed ) {
			foreach ( array_keys( self::OPERATIONS ) as $operation ) {
				yield "{$slug}: {$operation}" => [ $slug, $operation, in_array( $operation, $allowed, true ) ];
			}
		}
	}

	#[DataProvider( 'matrix' )]
	public function test_each_role_can_do_its_job_and_nothing_else( string $slug, string $operation, bool $allowed ) : void {
		$this->assertSame( $allowed, $this->role( $slug )->has_any_capability( self::OPERATIONS[ $operation ] ) );
	}

	public function test_the_intent_covers_every_role_but_the_system_administrator() : void {
		$this->assertEqualsCanonicalizing( array_values( array_diff( array_keys( DefaultRoles::all() ), [ 'system_admin' ] ) ), array_keys( self::INTENT ) );
	}

	public function test_every_granted_capability_exists() : void {
		foreach ( DefaultRoles::all() as $slug => $role ) {
			$this->assertNotEmpty( $role['capabilities'], $slug );
			$this->assertSame( $role['capabilities'], array_values( array_unique( $role['capabilities'] ) ), "{$slug} lists a capability twice" );

			foreach ( $role['capabilities'] as $capability ) {
				$this->assertTrue( Capability::exists( $capability ), "{$slug}: {$capability}" );
			}
		}
	}

	public function test_the_system_administrator_has_everything() : void {
		$this->assertEqualsCanonicalizing( array_keys( Capability::all() ), DefaultRoles::get( 'system_admin' )['capabilities'] );
	}

	public function test_the_security_administrator_has_the_whole_security_domain_and_the_accounts_area_only() : void {
		$this->assertEqualsCanonicalizing( [ ...array_keys( Capability::by_domain( 'security' ) ), 'admin.access', 'admin.accounts' ], DefaultRoles::get( 'security_admin' )['capabilities'] );
	}

	public function test_only_platform_roles_reach_the_admin_dashboard() : void {
		$this->assertSame( [], array_intersect( DefaultRoles::PLATFORM_ROLES, DefaultRoles::ORGANIZATION_ROLES ) );

		foreach ( DefaultRoles::all() as $slug => $role ) {
			$admin = array_filter( $role['capabilities'], static fn ( string $cap ) : bool => str_starts_with( $cap, 'admin.' ) );

			if ( in_array( $slug, DefaultRoles::PLATFORM_ROLES, true ) ) {
				$this->assertContains( 'admin.access', $role['capabilities'], $slug );
			} else {
				$this->assertSame( [], array_values( $admin ), "{$slug} holds admin capabilities but is not a platform role" );
			}
		}
	}

	public function test_roles_that_share_a_job_share_its_capabilities() : void {
		$apps = static fn ( string $slug ) : array => array_values( array_filter( DefaultRoles::get( $slug )['capabilities'], static fn ( string $cap ) : bool => ! str_starts_with( $cap, 'security.' ) ) );

		// An organization administrator does for the organization what an owner does for themselves.
		$this->assertEqualsCanonicalizing( $apps( 'resource_owner' ), $apps( 'organization_admin' ) );

		// A resource administrator: the same, but not who owns the apps.
		$this->assertEqualsCanonicalizing( array_values( array_diff( $apps( 'resource_owner' ), [ 'hosted_apps.transfer' ] ) ), $apps( 'resource_admin' ) );

		// An app manager's capabilities are all a resource administrator's.
		$this->assertSame( [], array_diff( DefaultRoles::get( 'app_manager' )['capabilities'], DefaultRoles::get( 'resource_admin' )['capabilities'] ) );
	}

	public function test_organization_roles_hold_no_platform_capability() : void {
		foreach ( DefaultRoles::ORGANIZATION_ROLES as $slug ) {
			foreach ( DefaultRoles::get( $slug )['capabilities'] as $capability ) {
				$this->assertFalse(
					str_starts_with( $capability, 'admin.' ) || str_starts_with( $capability, 'security.role.' ) || str_starts_with( $capability, 'security.capability.' ) || str_starts_with( $capability, 'security.owner.' ) || 'security.user.create' === $capability,
					"{$slug}: {$capability}"
				);
			}
		}
	}
}
