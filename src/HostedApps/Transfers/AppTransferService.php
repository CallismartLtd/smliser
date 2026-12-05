<?php
/**
 * App transfer service class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\AppActivityLog;
use SmartLicenseServer\Security\Accounts\PasswordConfirmation;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\OwnerSubjects\Organization;

/**
 * Offering an app to another owner, and answering the offer.
 *
 * An app changes owner only when its recipient accepts:
 *
 *   request()  The owner offers the app to an existing person (by email
 *              address) or organization (by slug), confirming with their
 *              password. One pending offer per app; it lapses after
 *              AppTransferPolicy::TTL_DAYS days.
 *   cancel()   The owner withdraws a pending offer.
 *   decline()  The recipient turns it down.
 *   accept()   The recipient takes the app. In one transaction the offer
 *              is closed, the recipient's owner record is made if they
 *              have none, the app gets its new owner, and a licensee who
 *              accepts for themselves becomes a resource owner.
 *   expire_overdue()  Closes offers nobody answered (scheduled).
 *
 * Who may do each is AppTransferPolicy's. A request answers "not found"
 * (404) to anyone the offer does not concern, "not allowed" (403) to a
 * sender or recipient whose role does not allow it, and "conflict" (409)
 * when the offer is no longer open. Emails and logging are
 * AppTransferEvents', after each change is stored.
 */
final class AppTransferService {

	/**
	 * The recipient kinds a request names.
	 */
	public const RECIPIENT_USER         = 'user';
	public const RECIPIENT_ORGANIZATION = 'organization';

	/**
	 * Gives the current time; tests set it.
	 *
	 * @var (\Closure(): DateTimeImmutable)|null
	 */
	private ?\Closure $clock = null;

	/**
	 * @param AppTransferRepository $repository The offers, apps, owners and roles.
	 * @param AppTransferEvents     $events     Emails and logs.
	 * @param AppActivityLog|null   $activity   The apps' activity logs; the site's when null.
	 */
	public function __construct(
		private AppTransferRepository $repository,
		private AppTransferEvents $events,
		private ?AppActivityLog $activity = null
	) {}

	/**
	 * Use another clock (tests).
	 *
	 * @param callable(): DateTimeImmutable $clock
	 * @return void
	 */
	public function set_clock( callable $clock ) : void {
		$this->clock = \Closure::fromCallable( $clock );
	}

	/**
	 * The current time, in UTC.
	 *
	 * @return DateTimeImmutable
	 */
	public function now() : DateTimeImmutable {
		return null !== $this->clock ? ( $this->clock )() : new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/*
	|---------
	| ACTIONS
	|---------
	*/

	/**
	 * Offer an app to another owner.
	 *
	 * @param Principal|null    $principal      Who asks.
	 * @param AbstractHostedApp $app            The app, as stored.
	 * @param string            $recipient_type RECIPIENT_USER or RECIPIENT_ORGANIZATION.
	 * @param string            $recipient      An email address, or an organization's slug.
	 * @param string            $password       The asker's current password.
	 * @return AppTransfer|RequestException
	 */
	public function request( ?Principal $principal, AbstractHostedApp $app, string $recipient_type, string $recipient, #[\SensitiveParameter] string $password ) : AppTransfer|RequestException {
		if ( ! AppTransferPolicy::acts_for_owner( $principal, $app ) ) {
			return self::app_not_found();
		}

		if ( ! AppTransferPolicy::can_request( $principal, $app ) ) {
			return self::forbidden();
		}

		$user = AppTransferPolicy::user( $principal );

		// Before anything is looked up, so a stolen session cannot probe who has an account.
		if ( null === $user || ! PasswordConfirmation::matches( $user, $password ) ) {
			return new RequestException( 'wrong_password', smliser__( 'Your current password is incorrect.' ), [ 'status' => 403, 'field_id' => 'password' ] );
		}

		$problem = AppTransferPolicy::app_problem( $app );

		if ( null !== $problem ) {
			return new RequestException(
				$problem,
				'app_suspended' === $problem
					? smliser__( 'This app is suspended, so it cannot be transferred. Contact the site\'s administrators.' )
					: smliser__( 'This app is in the trash. Restore it before transferring it.' ),
				[ 'status' => 409 ]
			);
		}

		$from = $principal?->get_owner();

		if ( null === $from ) {
			return self::app_not_found();
		}

		$target = $this->find_recipient( $recipient_type, $recipient );

		if ( $target instanceof RequestException ) {
			return $target;
		}

		[ $to_type, $to_subject_id ] = $target;

		if ( AppTransferPolicy::is_same_owner( $from, $to_type, $to_subject_id ) ) {
			return new RequestException( 'same_owner', smliser__( 'The app already belongs to this owner. Choose someone else.' ), [ 'status' => 400, 'field_id' => 'recipient' ] );
		}

		$now     = $this->now();
		$pending = $this->repository->pending_for_app( $app->get_id() );

		if ( null !== $pending && $pending->is_overdue( $now ) ) {
			$this->close_overdue( $pending, $now );
			$pending = null;
		}

		if ( null !== $pending ) {
			return self::already_pending();
		}

		$token    = bin2hex( random_bytes( 32 ) );
		$transfer = $this->repository->insert(
			new AppTransfer(
				0,
				$app->get_type(),
				$app->get_id(),
				$from->get_id(),
				$to_type,
				$to_subject_id,
				$user->get_id(),
				hash( 'sha256', $token ),
				AppTransfer::STATUS_PENDING,
				$now,
				$now->modify( sprintf( '+%d days', AppTransferPolicy::TTL_DAYS ) )
			)
		);

		if ( null === $transfer ) {
			return self::already_pending();
		}

		$this->events->requested( $transfer, $token );

		return $transfer;
	}

	/**
	 * Withdraw a pending offer.
	 *
	 * @param Principal|null $principal
	 * @param int            $transfer_id
	 * @return AppTransfer|RequestException
	 */
	public function cancel( ?Principal $principal, int $transfer_id ) : AppTransfer|RequestException {
		$transfer = $this->repository->find( $transfer_id );

		if ( null === $transfer || ! AppTransferPolicy::is_sender( $principal, $transfer ) ) {
			return self::transfer_not_found();
		}

		if ( ! AppTransferPolicy::can_cancel( $principal, $transfer ) ) {
			return self::forbidden();
		}

		return $this->close( $transfer, AppTransfer::STATUS_CANCELLED, $principal );
	}

	/**
	 * Turn an offer down.
	 *
	 * @param Principal|null $principal
	 * @param int            $transfer_id
	 * @return AppTransfer|RequestException
	 */
	public function decline( ?Principal $principal, int $transfer_id ) : AppTransfer|RequestException {
		$transfer = $this->repository->find( $transfer_id );

		if ( null === $transfer || ! AppTransferPolicy::is_recipient( $principal, $transfer ) ) {
			return self::transfer_not_found();
		}

		if ( ! AppTransferPolicy::can_respond( $principal, $transfer ) ) {
			return self::forbidden();
		}

		return $this->close( $transfer, AppTransfer::STATUS_DECLINED, $principal );
	}

	/**
	 * Take the app.
	 *
	 * @param Principal|null $principal
	 * @param int            $transfer_id
	 * @return AppTransfer|RequestException
	 */
	public function accept( ?Principal $principal, int $transfer_id ) : AppTransfer|RequestException {
		$transfer = $this->repository->find( $transfer_id );

		if ( null === $transfer || ! AppTransferPolicy::is_recipient( $principal, $transfer ) ) {
			return self::transfer_not_found();
		}

		if ( ! AppTransferPolicy::can_respond( $principal, $transfer ) ) {
			return self::forbidden();
		}

		$now = $this->now();

		if ( ! $transfer->is_open( $now ) ) {
			if ( $transfer->is_overdue( $now ) ) {
				$this->close_overdue( $transfer, $now );
			}

			return self::closed();
		}

		$app = $this->repository->app( $transfer->app_type, $transfer->app_id );

		// Deleted, or given to someone else meanwhile (an administrator can): the offer is void.
		if ( null === $app || $app->get_owner_id() !== $transfer->from_owner_id ) {
			$void = $this->repository->resolve( $transfer, AppTransfer::STATUS_CANCELLED, 0, $now );

			if ( null !== $void ) {
				$this->events->cancelled( $void, 'app_changed' );
			}

			return new RequestException( 'transfer_void', smliser__( 'This app was deleted or changed owner after it was offered, so the transfer was cancelled.' ), [ 'status' => 409 ] );
		}

		if ( null !== AppTransferPolicy::app_problem( $app ) ) {
			return new RequestException( 'app_unavailable', smliser__( 'This app is suspended or in the trash, so it cannot change owner now. Try again once its owner or the site\'s administrators have restored it.' ), [ 'status' => 409 ] );
		}

		$user = AppTransferPolicy::user( $principal );

		try {
			$outcome = $this->repository->transaction( function () use ( $transfer, $app, $user, $now ) : ?array {
				$accepted = $this->repository->resolve( $transfer, AppTransfer::STATUS_ACCEPTED, (int) $user?->get_id(), $now );

				if ( null === $accepted ) {
					return null;
				}

				$owner = $this->repository->ensure_owner( $transfer->to_type, $transfer->to_subject_id );

				$this->repository->move_app( $app, $owner->get_id() );

				// A licensee who accepts for themselves now owns a resource.
				$new_role = null;

				if ( $transfer->is_for_individual() && null !== $user ) {
					$new_role = AppTransferPolicy::role_after_accept( $transfer, $this->repository->personal_role( $user ) );

					if ( null !== $new_role ) {
						$this->repository->set_personal_role( $user, $new_role );
					}
				}

				return [ $accepted, $owner->get_id(), $new_role ];
			} );
		} catch ( \Throwable ) {
			return new RequestException( 'transfer_failed', smliser__( 'The transfer could not be completed. Nothing was changed; please try again.' ), [ 'status' => 500 ] );
		}

		if ( null === $outcome ) {
			return self::closed();
		}

		[ $accepted, $new_owner_id, $new_role ] = $outcome;

		$this->events->accepted( $accepted, $app, $new_owner_id, $new_role );

		$this->activity ??= new AppActivityLog();
		$this->activity->record( $app, AppActivityLog::OWNER_CHANGED, [ 'from' => $transfer->from_owner_id, 'to' => $new_owner_id ], $principal );

		return $accepted;
	}

	/**
	 * Close every offer nobody answered in time.
	 *
	 * @param int $limit Most to close in one run.
	 * @return int How many were closed.
	 */
	public function expire_overdue( int $limit = 100 ) : int {
		$now    = $this->now();
		$closed = 0;

		foreach ( $this->repository->overdue( $now, $limit ) as $transfer ) {
			$closed += $this->close_overdue( $transfer, $now ) ? 1 : 0;
		}

		return $closed;
	}

	/*
	|---------
	| READING
	|---------
	*/

	/**
	 * Open offers to whoever the user acts for: themselves, or their organization.
	 *
	 * @param Principal|null $principal
	 * @return list<AppTransfer>
	 */
	public function incoming( ?Principal $principal ) : array {
		$user  = AppTransferPolicy::user( $principal );
		$owner = $principal?->get_owner();

		if ( null === $user ) {
			return [];
		}

		[ $type, $id ] = null !== $owner && $owner->is_organization()
			? [ Owner::TYPE_ORGANIZATION, $owner->get_subject_id() ]
			: [ Owner::TYPE_INDIVIDUAL, $user->get_id() ];

		return $this->open_only(
			array_filter(
				$this->repository->pending_to( $type, $id ),
				static fn ( AppTransfer $transfer ) : bool => AppTransferPolicy::is_recipient( $principal, $transfer )
			)
		);
	}

	/**
	 * Open offers the owner the user acts for has made.
	 *
	 * @param Principal|null $principal
	 * @return list<AppTransfer>
	 */
	public function outgoing( ?Principal $principal ) : array {
		$owner = $principal?->get_owner();

		if ( null === AppTransferPolicy::user( $principal ) || null === $owner || $owner->get_id() < 1 || $owner->is_platform() ) {
			return [];
		}

		return $this->open_only( $this->repository->pending_from( $owner->get_id() ) );
	}

	/**
	 * The open offer of an app, if any.
	 *
	 * @param AbstractHostedApp $app
	 * @return AppTransfer|null
	 */
	public function open_for_app( AbstractHostedApp $app ) : ?AppTransfer {
		$pending = $this->repository->pending_for_app( $app->get_id() );

		return null !== $pending && $pending->is_open( $this->now() ) ? $pending : null;
	}

	/**
	 * The open offer an emailed link names; null when it is used, closed or unknown.
	 *
	 * The token only finds the offer: answering it still needs the
	 * recipient signed in (AppTransferPolicy::can_respond()).
	 *
	 * @param string $token
	 * @return AppTransfer|null
	 */
	public function find_by_token( string $token ) : ?AppTransfer {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}

		$transfer = $this->repository->find_by_token_hash( hash( 'sha256', $token ) );

		return null !== $transfer && $transfer->is_open( $this->now() ) ? $transfer : null;
	}

	/**
	 * The display name of the offering owner.
	 *
	 * @param AppTransfer $transfer
	 * @return string
	 */
	public function sender_name( AppTransfer $transfer ) : string {
		return (string) $this->repository->owner( $transfer->from_owner_id )?->get_name();
	}

	/**
	 * The display name of the recipient.
	 *
	 * @param AppTransfer $transfer
	 * @return string
	 */
	public function recipient_name( AppTransfer $transfer ) : string {
		$subject = $transfer->is_for_individual()
			? $this->repository->user( $transfer->to_subject_id )
			: $this->repository->organization( $transfer->to_subject_id );

		return (string) $subject?->get_display_name();
	}

	/**
	 * The app an offer is about.
	 *
	 * @param AppTransfer $transfer
	 * @return AbstractHostedApp|null
	 */
	public function app( AppTransfer $transfer ) : ?AbstractHostedApp {
		return $this->repository->app( $transfer->app_type, $transfer->app_id );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * The recipient a request names, if it exists and can own apps.
	 *
	 * Unknown, inactive and malformed recipients get the same answer, so the
	 * form says no more about who has an account than signing up does.
	 *
	 * @param string $type
	 * @param string $recipient
	 * @return array{0: string, 1: int}|RequestException The subject's owner type and ID.
	 */
	private function find_recipient( string $type, string $recipient ) : array|RequestException {
		$recipient = trim( $recipient );

		if ( self::RECIPIENT_USER === $type ) {
			$email = strtolower( $recipient );

			if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				return new RequestException( 'invalid_email', smliser__( 'Enter a valid email address.' ), [ 'status' => 400, 'field_id' => 'recipient' ] );
			}

			$user = $this->repository->user_by_email( $email );

			return null !== $user && $user->get_id() > 0 && User::STATUS_ACTIVE === $user->get_status()
				? [ Owner::TYPE_INDIVIDUAL, $user->get_id() ]
				: self::recipient_not_found();
		}

		if ( self::RECIPIENT_ORGANIZATION === $type ) {
			$organization = '' !== $recipient ? $this->repository->organization_by_slug( $recipient ) : null;

			return null !== $organization && $organization->get_id() > 0 && Organization::STATUS_ACTIVE === $organization->get_status()
				? [ Owner::TYPE_ORGANIZATION, $organization->get_id() ]
				: self::recipient_not_found();
		}

		return new RequestException( 'invalid_recipient_type', smliser__( 'Choose whether to transfer the app to a person or an organization.' ), [ 'status' => 400, 'field_id' => 'recipient_type' ] );
	}

	/**
	 * Close an open offer for the user, then tell the other side.
	 *
	 * @param AppTransfer    $transfer
	 * @param string         $status Cancelled or declined.
	 * @param Principal|null $principal
	 * @return AppTransfer|RequestException
	 */
	private function close( AppTransfer $transfer, string $status, ?Principal $principal ) : AppTransfer|RequestException {
		$now = $this->now();

		if ( ! $transfer->is_open( $now ) ) {
			if ( $transfer->is_overdue( $now ) ) {
				$this->close_overdue( $transfer, $now );
			}

			return self::closed();
		}

		$closed = $this->repository->resolve( $transfer, $status, (int) AppTransferPolicy::user( $principal )?->get_id(), $now );

		if ( null === $closed ) {
			return self::closed();
		}

		if ( AppTransfer::STATUS_DECLINED === $status ) {
			$this->events->declined( $closed );
		} else {
			$this->events->cancelled( $closed, 'sender' );
		}

		return $closed;
	}

	/**
	 * Mark an overdue offer expired.
	 *
	 * @param AppTransfer       $transfer
	 * @param DateTimeImmutable $now
	 * @return bool Whether this call closed it.
	 */
	private function close_overdue( AppTransfer $transfer, DateTimeImmutable $now ) : bool {
		if ( ! $transfer->is_overdue( $now ) ) {
			return false;
		}

		$expired = $this->repository->resolve( $transfer, AppTransfer::STATUS_EXPIRED, 0, $now );

		if ( null === $expired ) {
			return false;
		}

		$this->events->expired( $expired );

		return true;
	}

	/**
	 * @param iterable<AppTransfer> $transfers
	 * @return list<AppTransfer>
	 */
	private function open_only( iterable $transfers ) : array {
		$now  = $this->now();
		$open = [];

		foreach ( $transfers as $transfer ) {
			if ( $transfer->is_open( $now ) ) {
				$open[] = $transfer;
			}
		}

		return $open;
	}

	/*
	|---------
	| ANSWERS
	|---------
	*/

	private static function app_not_found() : RequestException {
		return new RequestException( 'resource_not_found', smliser__( 'This app does not exist.' ), [ 'status' => 404 ] );
	}

	private static function transfer_not_found() : RequestException {
		return new RequestException( 'transfer_not_found', smliser__( 'This transfer does not exist, or it is not addressed to who you act for.' ), [ 'status' => 404 ] );
	}

	private static function forbidden() : RequestException {
		return new RequestException( 'unauthorized_scope', smliser__( 'Your role here does not allow this.' ), [ 'status' => 403 ] );
	}

	private static function already_pending() : RequestException {
		return new RequestException( 'transfer_pending', smliser__( 'This app already has a pending transfer. Cancel it before offering the app to someone else.' ), [ 'status' => 409 ] );
	}

	private static function closed() : RequestException {
		return new RequestException( 'transfer_closed', smliser__( 'This transfer is no longer pending: it was accepted, declined, cancelled or it expired.' ), [ 'status' => 409 ] );
	}

	private static function recipient_not_found() : RequestException {
		return new RequestException( 'recipient_not_found', smliser__( 'No active account or organization matches this recipient. Check the email address or organization slug; they need an account here before an app can be transferred to them.' ), [ 'status' => 404, 'field_id' => 'recipient' ] );
	}
}
