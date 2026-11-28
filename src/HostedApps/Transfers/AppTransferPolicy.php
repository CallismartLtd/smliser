<?php
/**
 * App transfer policy class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\Role;

/**
 * Who may do what with an app transfer. Pure rules; nothing is read or written.
 *
 *   Request   The signed-in user acts for the app's owner (the owner of
 *             their current context) and their role there holds CAPABILITY.
 *             Suspended and trashed apps cannot be offered: suspension is
 *             the platform's decision, and only a system administrator
 *             changes the owner of such an app (admin dashboard).
 *   Cancel    The same: acting for the offering owner, with CAPABILITY.
 *   Accept,   The intended recipient, acting for it: a person in their
 *   decline   own context, or a member acting for the recipient
 *             organization whose role there holds CAPABILITY
 *             (organization_admin).
 *
 * Nobody else learns that a transfer exists: is_sender() and
 * is_recipient() decide between "not found" and "not allowed".
 */
final class AppTransferPolicy {

	/**
	 * The capability to offer an app, cancel an offer, and answer one for an organization.
	 */
	public const CAPABILITY = 'hosted_apps.transfer';

	/**
	 * Days an offer stays open.
	 */
	public const TTL_DAYS = 14;

	/**
	 * The role of the signup account type "Licensee" (UserAccounts::SIGNUP_ACCOUNT_TYPES).
	 */
	public const LICENSEE_ROLE = 'viewer';

	/**
	 * The role a licensee gets when they accept an app: they now own a resource.
	 */
	public const OWNER_ROLE = 'resource_owner';

	/**
	 * Prevent instantiation.
	 */
	private function __construct() {}

	/**
	 * The user behind a principal; null for anyone else (a service account).
	 *
	 * @param Principal|null $principal
	 * @return User|null
	 */
	public static function user( ?Principal $principal ) : ?User {
		$actor = $principal?->get_actor();

		return $actor instanceof User && $actor->get_id() > 0 ? $actor : null;
	}

	/**
	 * The ID of the owner the user acts for; 0 for none.
	 *
	 * @param Principal|null $principal
	 * @return int
	 */
	private static function acting_owner_id( ?Principal $principal ) : int {
		$owner = $principal?->get_owner();

		return $owner && ! $owner->is_platform() ? max( 0, $owner->get_id() ) : 0;
	}

	/**
	 * Whether the user acts for the app's owner.
	 *
	 * @param Principal|null    $principal
	 * @param AbstractHostedApp $app
	 * @return bool
	 */
	public static function acts_for_owner( ?Principal $principal, AbstractHostedApp $app ) : bool {
		$owner_id = self::acting_owner_id( $principal );

		return null !== self::user( $principal ) && $owner_id > 0 && $app->exists() && $app->get_owner_id() === $owner_id;
	}

	/**
	 * Whether the user may offer the app to another owner.
	 *
	 * @param Principal|null    $principal
	 * @param AbstractHostedApp $app
	 * @return bool
	 */
	public static function can_request( ?Principal $principal, AbstractHostedApp $app ) : bool {
		return self::acts_for_owner( $principal, $app ) && (bool) $principal?->can( self::CAPABILITY );
	}

	/**
	 * Why the app cannot be offered whoever asks; null when it can.
	 *
	 * @param AbstractHostedApp $app
	 * @return string|null "app_suspended" or "app_in_trash".
	 */
	public static function app_problem( AbstractHostedApp $app ) : ?string {
		return match ( true ) {
			$app->is_suspended() => 'app_suspended',
			$app->is_trashed()   => 'app_in_trash',
			default              => null,
		};
	}

	/**
	 * Whether a recipient is the owner who offers: an app cannot go to its own owner.
	 *
	 * @param Owner  $from          The offering owner.
	 * @param string $to_type       Owner::TYPE_INDIVIDUAL or Owner::TYPE_ORGANIZATION.
	 * @param int    $to_subject_id
	 * @return bool
	 */
	public static function is_same_owner( Owner $from, string $to_type, int $to_subject_id ) : bool {
		return $from->get_type() === $to_type && $from->get_subject_id() === $to_subject_id;
	}

	/**
	 * Whether the user acts for the owner that made the offer.
	 *
	 * @param Principal|null $principal
	 * @param AppTransfer    $transfer
	 * @return bool
	 */
	public static function is_sender( ?Principal $principal, AppTransfer $transfer ) : bool {
		$owner_id = self::acting_owner_id( $principal );

		return null !== self::user( $principal ) && $owner_id > 0 && $owner_id === $transfer->from_owner_id;
	}

	/**
	 * Whether the user may cancel the offer.
	 *
	 * @param Principal|null $principal
	 * @param AppTransfer    $transfer
	 * @return bool
	 */
	public static function can_cancel( ?Principal $principal, AppTransfer $transfer ) : bool {
		return self::is_sender( $principal, $transfer ) && (bool) $principal?->can( self::CAPABILITY );
	}

	/**
	 * Whether the user acts for the offer's recipient.
	 *
	 * A person: the signed-in user is that person, acting for themselves
	 * (not for one of their organizations). An organization: the user acts
	 * for it.
	 *
	 * @param Principal|null $principal
	 * @param AppTransfer    $transfer
	 * @return bool
	 */
	public static function is_recipient( ?Principal $principal, AppTransfer $transfer ) : bool {
		$user  = self::user( $principal );
		$owner = $principal?->get_owner();

		if ( null === $user || $transfer->to_subject_id <= 0 ) {
			return false;
		}

		if ( $transfer->is_for_individual() ) {
			return $user->get_id() === $transfer->to_subject_id
				&& ( null === $owner || ( $owner->is_individual() && $owner->get_subject_id() === $user->get_id() ) );
		}

		return Owner::TYPE_ORGANIZATION === $transfer->to_type
			&& null !== $owner
			&& $owner->is_organization()
			&& $owner->get_subject_id() === $transfer->to_subject_id;
	}

	/**
	 * Whether the user may accept or decline the offer.
	 *
	 * A person answers for themselves whatever their role; for an
	 * organization, the role held there needs CAPABILITY.
	 *
	 * @param Principal|null $principal
	 * @param AppTransfer    $transfer
	 * @return bool
	 */
	public static function can_respond( ?Principal $principal, AppTransfer $transfer ) : bool {
		if ( ! self::is_recipient( $principal, $transfer ) ) {
			return false;
		}

		return $transfer->is_for_individual() || (bool) $principal?->can( self::CAPABILITY );
	}

	/**
	 * The personal role a person gets on accepting; null to keep theirs.
	 *
	 * Only a licensee becomes a resource owner. Every other role (a
	 * resource owner, an administrator, a custom role) stays as it is, and
	 * an organization's roles are never touched.
	 *
	 * @param AppTransfer $transfer
	 * @param Role|null   $current The person's own role.
	 * @return string|null A role slug.
	 */
	public static function role_after_accept( AppTransfer $transfer, ?Role $current ) : ?string {
		return $transfer->is_for_individual() && null !== $current && self::LICENSEE_ROLE === $current->get_slug()
			? self::OWNER_ROLE
			: null;
	}
}
