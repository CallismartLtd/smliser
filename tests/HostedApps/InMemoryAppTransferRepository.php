<?php
/**
 * An in-memory AppTransferRepository for the transfer tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use DateTimeImmutable;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\Transfers\AppTransfer;
use SmartLicenseServer\HostedApps\Transfers\AppTransferRepository;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\OwnerSubjects\Organization;
use SmartLicenseServer\Security\Permission\Role;

/**
 * Keeps everything in arrays; transaction() rolls back what the callback changed when it throws.
 */
final class InMemoryAppTransferRepository implements AppTransferRepository {

	/** @var array<int, AppTransfer> */
	public array $transfers = [];

	/** @var array<int, AbstractHostedApp> */
	public array $apps = [];

	/** @var array<int, Owner> */
	public array $owners = [];

	/** @var array<int, User> */
	public array $users = [];

	/** @var array<int, Organization> */
	public array $organizations = [];

	/** @var array<int, Role> Personal roles by user ID. */
	public array $roles = [];

	/** @var list<string> Calls that look people up, in order. */
	public array $lookups = [];

	/** @var list<array{0: int, 1: string}> Every personal role change. */
	public array $role_changes = [];

	/** When set, move_app() throws it. */
	public ?\Throwable $fail_move = null;

	private int $next_owner_id = 100;

	public function transaction( callable $callback ) : mixed {
		$transfers = $this->transfers;
		$owners    = $this->owners;
		$roles     = $this->roles;
		$changes   = $this->role_changes;
		$app_owner = array_map( static fn ( AbstractHostedApp $app ) : int => $app->get_owner_id(), $this->apps );

		try {
			return $callback();
		} catch ( \Throwable $e ) {
			$this->transfers    = $transfers;
			$this->owners       = $owners;
			$this->roles        = $roles;
			$this->role_changes = $changes;

			foreach ( $app_owner as $id => $owner_id ) {
				$this->apps[ $id ]->set_owner_id( $owner_id );
			}

			throw $e;
		}
	}

	public function insert( AppTransfer $transfer ) : ?AppTransfer {
		if ( null !== $this->pending_for_app( $transfer->app_id ) ) {
			return null;
		}

		$stored = $transfer->with_id( count( $this->transfers ) + 1 );

		$this->transfers[ $stored->id ] = $stored;

		return $stored;
	}

	public function find( int $id ) : ?AppTransfer {
		return $this->transfers[ $id ] ?? null;
	}

	public function find_by_token_hash( string $token_hash ) : ?AppTransfer {
		foreach ( $this->transfers as $transfer ) {
			if ( $transfer->token_hash === $token_hash ) {
				return $transfer;
			}
		}

		return null;
	}

	public function pending_for_app( int $app_id ) : ?AppTransfer {
		foreach ( $this->transfers as $transfer ) {
			if ( $transfer->app_id === $app_id && AppTransfer::STATUS_PENDING === $transfer->status ) {
				return $transfer;
			}
		}

		return null;
	}

	public function pending_to( string $to_type, int $to_subject_id ) : array {
		return array_values( array_filter(
			$this->transfers,
			static fn ( AppTransfer $t ) : bool => AppTransfer::STATUS_PENDING === $t->status && $t->to_type === $to_type && $t->to_subject_id === $to_subject_id
		) );
	}

	public function pending_from( int $owner_id ) : array {
		return array_values( array_filter(
			$this->transfers,
			static fn ( AppTransfer $t ) : bool => AppTransfer::STATUS_PENDING === $t->status && $t->from_owner_id === $owner_id
		) );
	}

	public function overdue( DateTimeImmutable $now, int $limit ) : array {
		return array_slice( array_values( array_filter(
			$this->transfers,
			static fn ( AppTransfer $t ) : bool => $t->is_overdue( $now )
		) ), 0, $limit );
	}

	public function resolve( AppTransfer $transfer, string $status, int $by, DateTimeImmutable $at ) : ?AppTransfer {
		$stored = $this->transfers[ $transfer->id ] ?? null;

		if ( null === $stored || AppTransfer::STATUS_PENDING !== $stored->status ) {
			return null;
		}

		return $this->transfers[ $transfer->id ] = $stored->with_outcome( $status, $by, $at );
	}

	public function app( string $type, int $id ) : ?AbstractHostedApp {
		return $this->apps[ $id ] ?? null;
	}

	public function move_app( AbstractHostedApp $app, int $owner_id ) : void {
		$app->set_owner_id( $owner_id );

		if ( null !== $this->fail_move ) {
			throw $this->fail_move;
		}
	}

	public function owner( int $id ) : ?Owner {
		return $this->owners[ $id ] ?? null;
	}

	public function ensure_owner( string $to_type, int $to_subject_id ) : Owner {
		foreach ( $this->owners as $owner ) {
			if ( $owner->get_type() === $to_type && $owner->get_subject_id() === $to_subject_id ) {
				return $owner;
			}
		}

		$owner = ( new Owner() )->set_id( $this->next_owner_id++ )->set_type( $to_type )->set_subject_id( $to_subject_id )->set_name( 'New owner' );

		return $this->owners[ $owner->get_id() ] = $owner;
	}

	public function user( int $id ) : ?User {
		return $this->users[ $id ] ?? null;
	}

	public function user_by_email( string $email ) : ?User {
		$this->lookups[] = 'user:' . $email;

		foreach ( $this->users as $user ) {
			if ( strtolower( $user->get_email() ) === strtolower( $email ) ) {
				return $user;
			}
		}

		return null;
	}

	public function organization( int $id ) : ?Organization {
		return $this->organizations[ $id ] ?? null;
	}

	public function organization_by_slug( string $slug ) : ?Organization {
		$this->lookups[] = 'organization:' . $slug;

		foreach ( $this->organizations as $organization ) {
			if ( $organization->get_slug() === $slug ) {
				return $organization;
			}
		}

		return null;
	}

	public function personal_role( User $user ) : ?Role {
		return $this->roles[ $user->get_id() ] ?? null;
	}

	public function set_personal_role( User $user, string $role_slug ) : void {
		$this->role_changes[]            = [ $user->get_id(), $role_slug ];
		$this->roles[ $user->get_id() ] = ( new Role() )->set_slug( $role_slug );
	}
}
