<?php
/**
 * App transfer repository interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use DateTimeImmutable;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\OwnerSubjects\Organization;
use SmartLicenseServer\Security\Permission\Role;

/**
 * What AppTransferService reads and writes: the offers, and the apps,
 * owners and roles an accepted offer changes.
 *
 * DatabaseAppTransferRepository is the real one; tests use an in-memory one.
 */
interface AppTransferRepository {

	/**
	 * Run a unit of work atomically: all of it is kept, or none of it.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 * @throws \Throwable What the callback threw, after rolling back.
	 */
	public function transaction( callable $callback ) : mixed;

	/*
	|-----------
	| Transfers
	|-----------
	*/

	/**
	 * Store a new pending offer.
	 *
	 * @param AppTransfer $transfer With ID 0.
	 * @return AppTransfer|null The stored offer; null when the app already has a pending one.
	 */
	public function insert( AppTransfer $transfer ) : ?AppTransfer;

	/**
	 * @param int $id
	 * @return AppTransfer|null
	 */
	public function find( int $id ) : ?AppTransfer;

	/**
	 * @param string $token_hash
	 * @return AppTransfer|null
	 */
	public function find_by_token_hash( string $token_hash ) : ?AppTransfer;

	/**
	 * The app's pending offer, expired or not.
	 *
	 * @param int $app_id
	 * @return AppTransfer|null
	 */
	public function pending_for_app( int $app_id ) : ?AppTransfer;

	/**
	 * Pending offers to a person or an organization, newest first.
	 *
	 * @param string $to_type
	 * @param int    $to_subject_id
	 * @return list<AppTransfer>
	 */
	public function pending_to( string $to_type, int $to_subject_id ) : array;

	/**
	 * Pending offers an owner made, newest first.
	 *
	 * @param int $owner_id
	 * @return list<AppTransfer>
	 */
	public function pending_from( int $owner_id ) : array;

	/**
	 * Pending offers whose time ran out before a moment, oldest first.
	 *
	 * @param DateTimeImmutable $now
	 * @param int               $limit
	 * @return list<AppTransfer>
	 */
	public function overdue( DateTimeImmutable $now, int $limit ) : array;

	/**
	 * Record an offer's outcome, if it is still pending.
	 *
	 * The check and the write are one statement, so of two answers given
	 * at once only one wins.
	 *
	 * @param AppTransfer       $transfer
	 * @param string            $status One of AppTransfer::STATUSES other than pending.
	 * @param int               $by     The user who answered; 0 for none.
	 * @param DateTimeImmutable $at
	 * @return AppTransfer|null The resolved offer; null when it was no longer pending.
	 */
	public function resolve( AppTransfer $transfer, string $status, int $by, DateTimeImmutable $at ) : ?AppTransfer;

	/*
	|----------------------------------------
	| Apps, owners and roles the offers touch
	|----------------------------------------
	*/

	/**
	 * @param string $type
	 * @param int    $id
	 * @return AbstractHostedApp|null
	 */
	public function app( string $type, int $id ) : ?AbstractHostedApp;

	/**
	 * Give the app to another owner, the way the admin dashboard's owner change does.
	 *
	 * @param AbstractHostedApp $app
	 * @param int               $owner_id
	 * @return void
	 * @throws \Throwable When it cannot be saved.
	 */
	public function move_app( AbstractHostedApp $app, int $owner_id ) : void;

	/**
	 * @param int $id
	 * @return Owner|null
	 */
	public function owner( int $id ) : ?Owner;

	/**
	 * The owner record of a person or an organization, made when missing.
	 *
	 * @param string $to_type
	 * @param int    $to_subject_id
	 * @return Owner
	 * @throws \Throwable When the subject does not exist or the record cannot be made.
	 */
	public function ensure_owner( string $to_type, int $to_subject_id ) : Owner;

	/**
	 * @param int $id
	 * @return User|null
	 */
	public function user( int $id ) : ?User;

	/**
	 * @param string $email
	 * @return User|null
	 */
	public function user_by_email( string $email ) : ?User;

	/**
	 * @param int $id
	 * @return Organization|null
	 */
	public function organization( int $id ) : ?Organization;

	/**
	 * @param string $slug
	 * @return Organization|null
	 */
	public function organization_by_slug( string $slug ) : ?Organization;

	/**
	 * A person's own role (not one held in an organization).
	 *
	 * @param User $user
	 * @return Role|null
	 */
	public function personal_role( User $user ) : ?Role;

	/**
	 * Change a person's own role.
	 *
	 * @param User   $user
	 * @param string $role_slug
	 * @return void
	 * @throws \Throwable When the role does not exist or cannot be saved.
	 */
	public function set_personal_role( User $user, string $role_slug ) : void;
}
