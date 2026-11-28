<?php
/**
 * App ownership transfers: who may request, cancel, accept and decline,
 * expiry, one pending offer per app, and the licensee role upgrade.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\HostedApps\Transfers\AppTransfer;
use SmartLicenseServer\HostedApps\Transfers\AppTransferEvents;
use SmartLicenseServer\HostedApps\Transfers\AppTransferPolicy;
use SmartLicenseServer\HostedApps\Transfers\AppTransferService;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\OwnerSubjects\Organization;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;

require_once __DIR__ . '/InMemoryAppTransferRepository.php';

final class AppTransferServiceTest extends TestCase {

	private const PASSWORD = 'correct horse';

	private InMemoryAppTransferRepository $repo;

	/** @var list<array{0: string, 1: AppTransfer, 2: mixed}> */
	private array $events = [];

	private AppTransferService $service;

	private DateTimeImmutable $now;

	/** The sender: user 1, owner 10, owns app 3. */
	private User $sender;

	/** A licensee: user 2, no owner record. */
	private User $licensee;

	/** A resource owner: user 4, owner 40. */
	private User $resource_owner;

	/** An organization administrator: user 5; organization 20, owner 50. */
	private User $org_admin;

	private Organization $organization;

	private WPPlugin $app;

	protected function setUp() : void {
		$hash       = password_hash( self::PASSWORD, PASSWORD_BCRYPT, [ 'cost' => 4 ] );
		$user       = static fn ( int $id, string $email, string $status = User::STATUS_ACTIVE ) : User => ( new User() )
			->set_id( $id )->set_email( $email )->set_display_name( 'User ' . $id )->set_password_hash( $hash )->set_status( $status );
		$this->repo = new InMemoryAppTransferRepository();
		$this->now  = new DateTimeImmutable( '2026-01-01 12:00:00', new DateTimeZone( 'UTC' ) );

		$this->sender         = $user( 1, 'sender@example.com' );
		$this->licensee       = $user( 2, 'licensee@example.com' );
		$this->resource_owner = $user( 4, 'owner@example.com' );
		$this->org_admin      = $user( 5, 'admin@example.com' );

		foreach ( [ $this->sender, $this->licensee, $this->resource_owner, $this->org_admin, $user( 6, 'gone@example.com', User::STATUS_SUSPENDED ) ] as $u ) {
			$this->repo->users[ $u->get_id() ] = $u;
		}

		$this->repo->roles = [
			1 => $this->role( 'resource_owner' ),
			2 => $this->role( 'viewer' ),
			4 => $this->role( 'resource_owner' ),
			5 => $this->role( 'resource_owner' ),
		];

		$this->organization = ( new Organization() )->set_id( 20 )->set_slug( 'acme' )->set_display_name( 'Acme' )->set_status( Organization::STATUS_ACTIVE );
		$this->repo->organizations[20] = $this->organization;
		$this->repo->organizations[21] = ( new Organization() )->set_id( 21 )->set_slug( 'frozen' )->set_display_name( 'Frozen' )->set_status( Organization::STATUS_SUSPENDED );

		$this->repo->owners = [
			10 => $this->owner( 10, Owner::TYPE_INDIVIDUAL, 1 ),
			40 => $this->owner( 40, Owner::TYPE_INDIVIDUAL, 4 ),
			50 => $this->owner( 50, Owner::TYPE_ORGANIZATION, 20 ),
		];

		$this->app = ( new WPPlugin() )->set_id( 3 )->set_owner_id( 10 )->set_name( 'Demo' )->set_status( AbstractHostedApp::STATUS_ACTIVE );
		$this->repo->apps[3] = $this->app;

		$events        = &$this->events;
		$this->service = new AppTransferService( $this->repo, new class( $events ) implements AppTransferEvents {
			public function __construct( private array &$log ) {}
			public function requested( AppTransfer $transfer, string $token ) : void {
				$this->log[] = [ 'requested', $transfer, $token ];
			}
			public function accepted( AppTransfer $transfer, AbstractHostedApp $app, int $new_owner_id, ?string $new_role ) : void {
				$this->log[] = [ 'accepted', $transfer, [ $new_owner_id, $new_role ] ];
			}
			public function declined( AppTransfer $transfer ) : void {
				$this->log[] = [ 'declined', $transfer, null ];
			}
			public function cancelled( AppTransfer $transfer, string $reason ) : void {
				$this->log[] = [ 'cancelled', $transfer, $reason ];
			}
			public function expired( AppTransfer $transfer ) : void {
				$this->log[] = [ 'expired', $transfer, null ];
			}
		} );
		$this->service->set_clock( fn () : DateTimeImmutable => $this->now );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	private function role( string $slug ) : Role {
		$capabilities = DefaultRoles::exists( $slug ) ? DefaultRoles::get( $slug )['capabilities'] : [];

		return ( new Role() )->set_slug( $slug )->set_capabilities( $capabilities );
	}

	private function owner( int $id, string $type, int $subject_id ) : Owner {
		return ( new Owner() )->set_id( $id )->set_type( $type )->set_subject_id( $subject_id )->set_name( 'Owner ' . $id );
	}

	private function as_sender( string $role = 'resource_owner' ) : Principal {
		return new Principal( $this->sender, $this->role( $role ), $this->repo->owners[10] );
	}

	/** A user acting for themselves; their owner record when they have one. */
	private function personal( User $user, ?string $role = null ) : Principal {
		$role ??= $this->repo->roles[ $user->get_id() ]->get_slug();

		foreach ( $this->repo->owners as $owner ) {
			if ( $owner->is_individual() && $owner->get_subject_id() === $user->get_id() ) {
				return new Principal( $user, $this->role( $role ), $owner );
			}
		}

		return new Principal( $user, $this->role( $role ), null );
	}

	private function in_organization( User $user, string $role ) : Principal {
		return new Principal( $user, $this->role( $role ), $this->repo->owners[50] );
	}

	private function offer( string $type = AppTransferService::RECIPIENT_USER, string $recipient = 'licensee@example.com' ) : AppTransfer {
		$result = $this->service->request( $this->as_sender(), $this->app, $type, $recipient, self::PASSWORD );

		$this->assertInstanceOf( AppTransfer::class, $result );

		return $result;
	}

	private function assertRefused( int $status, mixed $result, ?string $code = null ) : void {
		$this->assertInstanceOf( RequestException::class, $result );
		$this->assertSame( $status, $result->get_error_data()['status'] ?? null, (string) $result->get_error_code() );

		if ( null !== $code ) {
			$this->assertSame( $code, $result->get_error_code() );
		}
	}

	/*
	|---------
	| REQUEST
	|---------
	*/

	public function test_transfer_capability_is_granted_to_full_owners_only() : void {
		$this->assertSame( [ 'any', [ AppTransferPolicy::CAPABILITY ] ], OwnerAppScope::ACTIONS['transfer'] );

		foreach ( DefaultRoles::all() as $slug => $role ) {
			$expected = in_array( $slug, [ 'system_admin', 'resource_owner', 'organization_admin' ], true );
			$this->assertSame( $expected, in_array( AppTransferPolicy::CAPABILITY, $role['capabilities'], true ), $slug );
		}
	}

	public function test_the_owner_offers_an_app() : void {
		$transfer = $this->offer();

		$this->assertSame( AppTransfer::STATUS_PENDING, $transfer->status );
		$this->assertSame( Owner::TYPE_INDIVIDUAL, $transfer->to_type );
		$this->assertSame( 2, $transfer->to_subject_id );
		$this->assertSame( 10, $transfer->from_owner_id );
		$this->assertSame( 1, $transfer->requested_by );
		$this->assertEquals( $this->now->modify( '+14 days' ), $transfer->expires_at );
		$this->assertSame( 10, $this->app->get_owner_id(), 'Nothing moves before acceptance.' );

		[ $event, , $token ] = $this->events[0];
		$this->assertSame( 'requested', $event );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $token );
		$this->assertSame( hash( 'sha256', $token ), $transfer->token_hash );
		$this->assertSame( [], $this->repo->role_changes );
	}

	public function test_an_organization_can_be_the_recipient() : void {
		$transfer = $this->offer( AppTransferService::RECIPIENT_ORGANIZATION, 'acme' );

		$this->assertSame( Owner::TYPE_ORGANIZATION, $transfer->to_type );
		$this->assertSame( 20, $transfer->to_subject_id );
	}

	public function test_requesting_needs_the_transfer_capability() : void {
		$result = $this->service->request( $this->as_sender( 'app_manager' ), $this->app, 'user', 'licensee@example.com', self::PASSWORD );

		$this->assertRefused( 403, $result );
		$this->assertSame( [], $this->repo->transfers );
	}

	public function test_another_owners_app_is_not_found() : void {
		$app    = ( new WPPlugin() )->set_id( 8 )->set_owner_id( 40 )->set_status( AbstractHostedApp::STATUS_ACTIVE );
		$result = $this->service->request( $this->as_sender(), $app, 'user', 'licensee@example.com', self::PASSWORD );

		$this->assertRefused( 404, $result );

		// Acting for another context (an organization) does not reach the person's app either.
		$result = $this->service->request( $this->in_organization( $this->sender, 'organization_admin' ), $this->app, 'user', 'licensee@example.com', self::PASSWORD );
		$this->assertRefused( 404, $result );
	}

	public function test_a_wrong_password_stops_before_any_lookup() : void {
		foreach ( [ '', 'wrong' ] as $password ) {
			$this->assertRefused( 403, $this->service->request( $this->as_sender(), $this->app, 'user', 'licensee@example.com', $password ), 'wrong_password' );
		}

		$this->assertSame( [], $this->repo->lookups );
		$this->assertSame( [], $this->repo->transfers );
	}

	public function test_unknown_and_inactive_recipients_get_the_same_answer() : void {
		$unknown   = $this->service->request( $this->as_sender(), $this->app, 'user', 'nobody@example.com', self::PASSWORD );
		$suspended = $this->service->request( $this->as_sender(), $this->app, 'user', 'gone@example.com', self::PASSWORD );
		$no_org    = $this->service->request( $this->as_sender(), $this->app, 'organization', 'nope', self::PASSWORD );
		$frozen    = $this->service->request( $this->as_sender(), $this->app, 'organization', 'frozen', self::PASSWORD );

		foreach ( [ $unknown, $suspended, $no_org, $frozen ] as $result ) {
			$this->assertRefused( 404, $result, 'recipient_not_found' );
			$this->assertSame( $unknown->get_error_message(), $result->get_error_message() );
		}

		$this->assertRefused( 400, $this->service->request( $this->as_sender(), $this->app, 'user', 'not-an-email', self::PASSWORD ), 'invalid_email' );
		$this->assertRefused( 400, $this->service->request( $this->as_sender(), $this->app, 'robot', 'x', self::PASSWORD ), 'invalid_recipient_type' );
		$this->assertSame( [], $this->repo->transfers );
	}

	public function test_an_app_cannot_go_to_its_current_owner() : void {
		$this->assertRefused( 400, $this->service->request( $this->as_sender(), $this->app, 'user', 'SENDER@example.com', self::PASSWORD ), 'same_owner' );
	}

	public function test_suspended_and_trashed_apps_cannot_be_offered() : void {
		$this->app->set_status( AbstractHostedApp::STATUS_SUSPENDED );
		$this->assertRefused( 409, $this->service->request( $this->as_sender(), $this->app, 'user', 'licensee@example.com', self::PASSWORD ), 'app_suspended' );

		$this->app->set_status( AbstractHostedApp::STATUS_TRASH );
		$this->assertRefused( 409, $this->service->request( $this->as_sender(), $this->app, 'user', 'licensee@example.com', self::PASSWORD ), 'app_in_trash' );
	}

	public function test_one_pending_transfer_per_app() : void {
		$first = $this->offer();

		$this->assertRefused( 409, $this->service->request( $this->as_sender(), $this->app, 'user', 'owner@example.com', self::PASSWORD ), 'transfer_pending' );

		// Once cancelled, the app can be offered again.
		$this->assertInstanceOf( AppTransfer::class, $this->service->cancel( $this->as_sender(), $first->id ) );
		$this->assertInstanceOf( AppTransfer::class, $this->service->request( $this->as_sender(), $this->app, 'user', 'owner@example.com', self::PASSWORD ) );
	}

	public function test_an_expired_offer_does_not_block_a_new_one() : void {
		$first     = $this->offer();
		$this->now = $this->now->modify( '+15 days' );

		$second = $this->service->request( $this->as_sender(), $this->app, 'user', 'owner@example.com', self::PASSWORD );

		$this->assertInstanceOf( AppTransfer::class, $second );
		$this->assertSame( AppTransfer::STATUS_EXPIRED, $this->repo->transfers[ $first->id ]->status );
		$this->assertContains( 'expired', array_column( $this->events, 0 ) );
	}

	/*
	|--------
	| CANCEL
	|--------
	*/

	public function test_who_may_cancel() : void {
		$transfer = $this->offer();

		// The recipient and strangers do not see it; a sender role without the capability may not.
		$this->assertRefused( 404, $this->service->cancel( $this->personal( $this->licensee ), $transfer->id ) );
		$this->assertRefused( 404, $this->service->cancel( $this->personal( $this->resource_owner ), $transfer->id ) );
		$this->assertRefused( 403, $this->service->cancel( $this->as_sender( 'app_manager' ), $transfer->id ) );
		$this->assertRefused( 404, $this->service->cancel( $this->as_sender(), 999 ) );

		$cancelled = $this->service->cancel( $this->as_sender(), $transfer->id );

		$this->assertInstanceOf( AppTransfer::class, $cancelled );
		$this->assertSame( AppTransfer::STATUS_CANCELLED, $cancelled->status );
		$this->assertSame( [ 'cancelled', 'sender' ], [ end( $this->events )[0], end( $this->events )[2] ] );
		$this->assertRefused( 409, $this->service->cancel( $this->as_sender(), $transfer->id ), 'transfer_closed' );
		$this->assertRefused( 409, $this->service->accept( $this->personal( $this->licensee ), $transfer->id ), 'transfer_closed' );
	}

	/*
	|---------
	| DECLINE
	|---------
	*/

	public function test_who_may_decline() : void {
		$transfer = $this->offer();

		$this->assertRefused( 404, $this->service->decline( $this->as_sender(), $transfer->id ) );
		$this->assertRefused( 404, $this->service->decline( $this->personal( $this->resource_owner ), $transfer->id ) );

		$declined = $this->service->decline( $this->personal( $this->licensee ), $transfer->id );

		$this->assertInstanceOf( AppTransfer::class, $declined );
		$this->assertSame( AppTransfer::STATUS_DECLINED, $declined->status );
		$this->assertSame( 'declined', end( $this->events )[0] );
		$this->assertSame( 10, $this->app->get_owner_id() );
		$this->assertSame( [], $this->repo->role_changes, 'Declining changes no role.' );
	}

	public function test_an_organization_offer_is_answered_by_its_administrators() : void {
		$transfer = $this->offer( 'organization', 'acme' );

		// The person in their own context is not the recipient; a member without the capability may not answer.
		$this->assertRefused( 404, $this->service->decline( $this->personal( $this->org_admin ), $transfer->id ) );
		$this->assertRefused( 403, $this->service->decline( $this->in_organization( $this->org_admin, 'viewer' ), $transfer->id ) );
		$this->assertRefused( 403, $this->service->accept( $this->in_organization( $this->org_admin, 'resource_admin' ), $transfer->id ) );

		$this->assertInstanceOf( AppTransfer::class, $this->service->decline( $this->in_organization( $this->org_admin, 'organization_admin' ), $transfer->id ) );
	}

	/*
	|--------
	| ACCEPT
	|--------
	*/

	public function test_a_licensee_who_accepts_becomes_a_resource_owner() : void {
		$transfer = $this->offer();
		$accepted = $this->service->accept( $this->personal( $this->licensee ), $transfer->id );

		$this->assertInstanceOf( AppTransfer::class, $accepted );
		$this->assertSame( AppTransfer::STATUS_ACCEPTED, $accepted->status );
		$this->assertSame( 2, $accepted->resolved_by );

		// A personal owner record was made, and owns the app.
		$owner = $this->repo->owners[ $this->app->get_owner_id() ];
		$this->assertTrue( $owner->is_individual() );
		$this->assertSame( 2, $owner->get_subject_id() );

		$this->assertSame( [ [ 2, 'resource_owner' ] ], $this->repo->role_changes );
		$this->assertSame( [ 'accepted', [ $owner->get_id(), 'resource_owner' ] ], [ end( $this->events )[0], end( $this->events )[2] ] );
	}

	public function test_no_role_changes_until_the_offer_is_accepted() : void {
		$transfer = $this->offer();

		$this->service->decline( $this->as_sender(), $transfer->id );
		$this->service->cancel( $this->personal( $this->licensee ), $transfer->id );
		$this->service->accept( $this->as_sender(), $transfer->id );
		$this->service->accept( $this->personal( $this->resource_owner ), $transfer->id );

		$this->assertSame( [], $this->repo->role_changes );
		$this->assertSame( 'viewer', $this->repo->roles[2]->get_slug() );
	}

	public function test_other_roles_are_not_changed() : void {
		$transfer = $this->offer( 'user', 'owner@example.com' );

		$this->assertInstanceOf( AppTransfer::class, $this->service->accept( $this->personal( $this->resource_owner ), $transfer->id ) );
		$this->assertSame( 40, $this->app->get_owner_id(), 'Their existing owner record gets the app.' );
		$this->assertSame( [], $this->repo->role_changes );
		$this->assertNull( end( $this->events )[2][1] );

		// A custom personal role is left alone too.
		$this->assertNull( AppTransferPolicy::role_after_accept( $transfer, $this->role( 'license_manager' ) ) );
		$this->assertNull( AppTransferPolicy::role_after_accept( $transfer, null ) );
	}

	public function test_an_organization_accepts_without_touching_anyones_role() : void {
		$transfer = $this->offer( 'organization', 'acme' );
		$accepted = $this->service->accept( $this->in_organization( $this->org_admin, 'organization_admin' ), $transfer->id );

		$this->assertInstanceOf( AppTransfer::class, $accepted );
		$this->assertSame( 50, $this->app->get_owner_id() );
		$this->assertSame( [], $this->repo->role_changes );

		// Even a licensee administrator acting for the organization keeps their own role.
		$this->assertNull( AppTransferPolicy::role_after_accept( $transfer, $this->role( 'viewer' ) ) );
	}

	public function test_the_recipient_must_act_for_themselves() : void {
		$transfer = $this->offer( 'user', 'admin@example.com' );

		// User 5 is the recipient, but acting for their organization.
		$this->assertRefused( 404, $this->service->accept( $this->in_organization( $this->org_admin, 'organization_admin' ), $transfer->id ) );
		$this->assertSame( 10, $this->app->get_owner_id() );
	}

	public function test_an_expired_offer_cannot_be_accepted() : void {
		$transfer  = $this->offer();
		$this->now = $this->now->modify( '+14 days' );

		$this->assertRefused( 409, $this->service->accept( $this->personal( $this->licensee ), $transfer->id ), 'transfer_closed' );
		$this->assertSame( AppTransfer::STATUS_EXPIRED, $this->repo->transfers[ $transfer->id ]->status );
		$this->assertSame( 10, $this->app->get_owner_id() );
		$this->assertSame( [], $this->repo->role_changes );
	}

	public function test_overdue_offers_are_expired_once() : void {
		$this->offer();
		$this->now = $this->now->modify( '+13 days' );
		$this->assertSame( 0, $this->service->expire_overdue() );

		$this->now = $this->now->modify( '+2 days' );
		$this->assertSame( 1, $this->service->expire_overdue() );
		$this->assertSame( 0, $this->service->expire_overdue() );
		$this->assertSame( 1, count( array_keys( array_column( $this->events, 0 ), 'expired', true ) ) );
	}

	public function test_a_failed_accept_changes_nothing() : void {
		$transfer              = $this->offer();
		$this->repo->fail_move = new \RuntimeException( 'disk full' );

		$this->assertRefused( 500, $this->service->accept( $this->personal( $this->licensee ), $transfer->id ), 'transfer_failed' );
		$this->assertSame( AppTransfer::STATUS_PENDING, $this->repo->transfers[ $transfer->id ]->status );
		$this->assertSame( 10, $this->app->get_owner_id() );
		$this->assertSame( 'viewer', $this->repo->roles[2]->get_slug() );
		$this->assertNotContains( 'accepted', array_column( $this->events, 0 ) );
	}

	public function test_an_app_that_changed_owner_voids_the_offer() : void {
		$transfer = $this->offer();
		$this->app->set_owner_id( 40 );

		$this->assertRefused( 409, $this->service->accept( $this->personal( $this->licensee ), $transfer->id ), 'transfer_void' );
		$this->assertSame( AppTransfer::STATUS_CANCELLED, $this->repo->transfers[ $transfer->id ]->status );
		$this->assertSame( 40, $this->app->get_owner_id() );
	}

	public function test_the_link_token_finds_an_open_offer_only() : void {
		$this->offer();
		$token = $this->events[0][2];

		$this->assertNotNull( $this->service->find_by_token( $token ) );
		$this->assertNull( $this->service->find_by_token( str_repeat( 'a', 64 ) ) );
		$this->assertNull( $this->service->find_by_token( 'short' ) );

		$this->service->accept( $this->personal( $this->licensee ), $this->events[0][1]->id );

		$this->assertNull( $this->service->find_by_token( $token ), 'Used once.' );
	}

	public function test_lists_show_each_side_its_open_offers() : void {
		$transfer = $this->offer();

		$this->assertSame( [ $transfer->id ], array_map( static fn ( AppTransfer $t ) : int => $t->id, $this->service->incoming( $this->personal( $this->licensee ) ) ) );
		$this->assertSame( [], $this->service->incoming( $this->personal( $this->resource_owner ) ) );
		$this->assertSame( [ $transfer->id ], array_map( static fn ( AppTransfer $t ) : int => $t->id, $this->service->outgoing( $this->as_sender() ) ) );

		$this->now = $this->now->modify( '+15 days' );

		$this->assertSame( [], $this->service->incoming( $this->personal( $this->licensee ) ) );
		$this->assertSame( [], $this->service->outgoing( $this->as_sender() ) );
	}
}
