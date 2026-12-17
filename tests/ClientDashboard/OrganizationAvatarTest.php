<?php
/**
 * Only members whose role in the organization allows updating it change its
 * avatar; the others only see it.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\ClientDashboard;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\ClientDashboard\ActionHandlers\OrganizationActions;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\AvatarManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Auth\WebIdentityProvider;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Authentication\UserAccounts;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Organizations\OrganizationInvitations;
use SmartLicenseServer\Security\Organizations\OrganizationService;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\Security\SecurityLogger;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';

if ( ! defined( 'APP_DEBUG' ) ) {
	define( 'APP_DEBUG', false );
}

final class OrganizationAvatarTest extends TestCase {

	private const TEMPLATE = __DIR__ . '/../../themes/default/templates/pages/client/organization.php';

	/*
	|---------
	| ACTIONS
	|---------
	*/

	/**
	 * A guard for a user acting for an organization with a role, or for themselves.
	 *
	 * @param string|null $role A default organization role; null acts for themselves.
	 */
	private function guard( ?string $role ) : Guard {
		$user  = ( new User() )->set_id( 7 );
		$owner = null === $role
			? ( new Owner() )->set_id( 5 )->set_type( Owner::TYPE_INDIVIDUAL )->set_subject_id( 7 )
			: ( new Owner() )->set_id( 9 )->set_type( Owner::TYPE_ORGANIZATION )->set_subject_id( 3 )->set_name( 'Acme' );
		$slug  = $role ?? 'resource_owner';
		$guard = new Guard();
		$guard->set_principal( new Principal( $user, ( new Role() )->set_slug( $slug )->set_capabilities( DefaultRoles::get( $slug )['capabilities'] ), $owner ) );

		return $guard;
	}

	private function bare( string $class ) : object {
		return ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * Organization actions whose avatar manager must not be used.
	 */
	private function actions( Guard $guard ) : OrganizationActions {
		$avatars = $this->createMock( AvatarManager::class );
		$avatars->expects( $this->never() )->method( 'store' );
		$avatars->expects( $this->never() )->method( 'remove' );

		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'client_dashboard_url' )->willReturnCallback( static fn ( string $path = '' ) : URL => new URL( 'https://example.test/client-dashboard/' . $path ) );

		return new OrganizationActions(
			$guard,
			$this->bare( OrganizationService::class ),
			$this->bare( OrganizationInvitations::class ),
			$this->bare( WebIdentityProvider::class ),
			$this->bare( UserAccounts::class ),
			new URLManager( $urls ),
			$avatars,
			$this->bare( SecurityLogger::class )
		);
	}

	/**
	 * Organization roles without security.organization.update.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function roles_without_update() : iterable {
		foreach ( DefaultRoles::ORGANIZATION_ROLES as $slug ) {
			if ( ! in_array( 'security.organization.update', DefaultRoles::get( $slug )['capabilities'], true ) ) {
				yield $slug => [ $slug ];
			}
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'roles_without_update' )]
	public function test_a_member_without_the_capability_is_refused( string $role ) : void {
		foreach ( [ 'update_avatar', 'remove_avatar' ] as $action ) {
			$response = $this->actions( $this->guard( $role ) )->$action( new Request( [ 'x' => '1' ] ) );

			$this->assertSame( 403, $response->get_status_code(), "$role: $action" );
			$this->assertFalse( $response->get_body()['success'] );
		}
	}

	public function test_the_organization_admin_role_has_the_capability() : void {
		$this->assertContains( 'security.organization.update', DefaultRoles::get( 'organization_admin' )['capabilities'] );
		$this->assertNotSame( [], iterator_to_array( self::roles_without_update() ), 'Some organization roles cannot update it.' );
	}

	public function test_someone_not_acting_for_an_organization_is_refused() : void {
		// A non-member cannot act for the organization: they act for themselves.
		foreach ( [ 'update_avatar', 'remove_avatar' ] as $action ) {
			$response = $this->actions( $this->guard( null ) )->$action( new Request( [ 'x' => '1' ] ) );

			$this->assertSame( 409, $response->get_status_code(), $action );
			$this->assertFalse( $response->get_body()['success'] );
		}
	}

	public function test_signed_out_is_refused() : void {
		$response = $this->actions( new Guard() )->update_avatar( new Request( [ 'x' => '1' ] ) );

		$this->assertSame( 401, $response->get_status_code() );
	}

	/*
	|----------
	| TEMPLATE
	|----------
	*/

	/**
	 * @param bool $can_update
	 * @param bool $custom
	 */
	private function render( bool $can_update, bool $custom = true ) : string {
		$vars = [
			'organization'            => [ 'name' => 'Acme <b>', 'slug' => 'acme', 'created' => 'today' ],
			'avatar'                  => [ 'url' => 'https://example.test/uploads/avatars/organizations/x-1.png', 'default_url' => 'https://example.test/assets/default.svg', 'custom' => $custom, 'max_bytes' => AvatarManager::MAX_BYTES, 'accept' => 'image/png,image/jpeg,image/webp', 'min_side' => 32, 'max_side' => 2048 ],
			'members'                 => [],
			'roles'                   => [],
			'can'                     => [ 'update' => $can_update, 'delete' => false, 'update_members' => false, 'remove_members' => false, 'invite' => false ],
			'invitations_available'   => true,
			'invitations_unavailable' => '',
			'invitations'             => [],
			'actions'                 => [ 'rename' => 'REN', 'avatar' => 'AVT', 'avatar_remove' => 'AVR', 'delete' => 'DEL', 'member_role' => 'MR', 'member_remove' => 'MX', 'invite' => 'INV', 'invitation_resend' => 'IR', 'invitation_revoke' => 'IV' ],
		];

		$template = self::TEMPLATE;
		$theme = new class {
			/** @param array<string, mixed> $context */
			public function slot( string $name, array $context = [] ) : void {}

			public function view() : object {
				return new class {
					/** @return array<string, mixed> */
					public function get_data() : array {
						return [];
					}
				};
			}
		};

		return ( function () use ( $template, $vars ) : string {
			extract( $vars );
			ob_start();
			require $template;

			return (string) ob_get_clean();
		} )->call( $theme );
	}

	public function test_a_member_with_the_capability_can_upload_and_remove() : void {
		$html = $this->render( true );

		$this->assertStringContainsString( 'action="AVT"', $html );
		$this->assertStringContainsString( 'type="file" name="avatar"', $html );
		$this->assertStringContainsString( 'action="AVR"', $html );
		$this->assertStringNotContainsString( 'Acme <b>', $html );

		// Nothing to remove while the default avatar is used.
		$this->assertStringNotContainsString( 'action="AVR"', $this->render( true, false ) );
	}

	public function test_a_member_without_the_capability_only_sees_the_avatar() : void {
		$html = $this->render( false );

		$this->assertStringContainsString( 'src="https://example.test/uploads/avatars/organizations/x-1.png"', $html );
		$this->assertStringNotContainsString( 'action="AVT"', $html );
		$this->assertStringNotContainsString( 'action="AVR"', $html );
		$this->assertStringNotContainsString( 'type="file"', $html );
	}
}
