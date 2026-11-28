<?php
/**
 * Client context class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard;

use SmartLicenseServer\ClientDashboard\Contracts\PersonalOnlyPageInterface;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Owner;

/**
 * Who the signed-in user acts for in the client dashboard, and what that
 * keeps apart.
 *
 * The user acts for themselves (the personal context) or for one of their
 * organizations (an organization context), chosen with ContextSwitch and
 * kept in the session's owner claim. The two never mix:
 *
 *   - What the owner holds (apps, the licenses of its apps) follows the
 *     current owner: OwnerAppScope and AppOwnerScope.
 *   - What the person holds as a buyer (their licenses, their purchases)
 *     exists in the personal context only. Pages for it implement
 *     PersonalOnlyPageInterface: hidden from the menu in an organization
 *     context, their URLs redirect to the overview with a notice offering
 *     to switch back (ClientDashboard\Page\Dispatcher), and their actions
 *     and downloads answer 403 there (deny_outside_personal()).
 *   - The account itself (profile, security, settings, memberships) is the
 *     person's in every context.
 *
 * Nothing is taken from the request: the context is the session principal's.
 */
final class ClientContext {

	/**
	 * Query argument of the overview's notice after a redirect.
	 */
	public const NOTICE_ARG = 'notice';

	/**
	 * Its value when a personal page was asked for in an organization context.
	 */
	public const NOTICE_PERSONAL_ONLY = 'personal-only';

	/**
	 * @param Guard $guard The signed-in principal.
	 */
	public function __construct( private Guard $guard ) {}

	/**
	 * The signed-in user, in any context; null for anyone else.
	 *
	 * @return User|null
	 */
	public function user() : ?User {
		$actor = $this->guard->get_principal()?->get_actor();

		return $actor instanceof User ? $actor : null;
	}

	/**
	 * Whether the user acts for an organization.
	 *
	 * @return bool
	 */
	public function in_organization() : bool {
		return (bool) $this->guard->get_principal()?->in_organization();
	}

	/**
	 * Whether a signed-in user acts for themselves.
	 *
	 * @return bool
	 */
	public function is_personal() : bool {
		return null !== $this->user() && ! $this->in_organization();
	}

	/**
	 * The signed-in user while they act for themselves; null in an
	 * organization context, or for anyone else.
	 *
	 * Personal pages and actions read the user through this, so nothing
	 * personal is ever reached from an organization context.
	 *
	 * @return User|null
	 */
	public function personal_user() : ?User {
		return $this->is_personal() ? $this->user() : null;
	}

	/**
	 * Whether the current context hides a page: a personal page while the
	 * user acts for an organization.
	 *
	 * @param object|null $page A page handler.
	 * @return bool
	 */
	public function hides( ?object $page ) : bool {
		return $page instanceof PersonalOnlyPageInterface && $this->in_organization();
	}

	/**
	 * The refusal of a personal action or download outside the personal
	 * context; null when the user acts for themselves.
	 *
	 * It answers 403 before any record is looked up, so it reveals nothing
	 * about the record named. Without a signed-in user it is null too: the
	 * caller's own check refuses them.
	 *
	 * @return RequestException|null
	 */
	public function deny_outside_personal() : ?RequestException {
		if ( ! $this->in_organization() ) {
			return null;
		}

		return new RequestException(
			'personal_context_required',
			self::personal_only_message(),
			[ 'status' => 403 ]
		);
	}

	/**
	 * The context switcher's value for the user themselves, e.g. "individual:7"; "" for anyone else.
	 *
	 * @return string
	 */
	public function personal_switch_value() : string {
		$user = $this->user();

		return $user && $user->get_id() ? sprintf( '%s:%d', Owner::TYPE_INDIVIDUAL, $user->get_id() ) : '';
	}

	/**
	 * Why something personal is not available here.
	 *
	 * @return string
	 */
	public static function personal_only_message() : string {
		return smliser__( 'This belongs to your personal account. Switch back to your personal account to use it.' );
	}
}
