<?php
/**
 * WordPress web identity provider class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\WordPress
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\WordPress;

use SmartLicenseServer\Environments\Application\Auth\WebIdentityProvider;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\Security\Authentication\Session\SessionManager;
use SmartLicenseServer\Security\Authentication\Session\UserSessionCutoff;
use SmartLicenseServer\Security\Authentication\UserAccounts;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\OwnerSubjects\OwnerSubjectInterface;

/**
 * The web identity provider the client dashboard actions use, under WordPress.
 *
 * The client dashboard actions (ContextSwitch, OrganizationActions,
 * SecurityManagement, AccountManagement) depend on WebIdentityProvider,
 * which keeps its state in Smart License Server sessions. WordPress owns
 * the sessions here, so the session-bound operations go to the WordPress
 * IdentityService instead. Bound in place of WebIdentityProvider
 * (WordPressEnvironment).
 */
final class WPWebIdentityProvider extends WebIdentityProvider {

	/**
	 * @param SessionManager    $sessions    Unused under WordPress; required by the parent.
	 * @param Guard             $guard       The security guard.
	 * @param UserSessionCutoff $cutoff      Unused under WordPress; required by the parent.
	 * @param UserAccounts      $accounts    Shared account operations.
	 * @param IdentityService   $wp_identity The WordPress identity service.
	 */
	public function __construct(
		SessionManager $sessions,
		Guard $guard,
		UserSessionCutoff $cutoff,
		UserAccounts $accounts,
		protected IdentityService $wp_identity
	) {
		parent::__construct( $sessions, $guard, $cutoff, $accounts );
	}

	/**
	 * {@inheritdoc}
	 */
	public function authenticate() : ?Principal {
		return $this->wp_identity->authenticate();
	}

	/**
	 * {@inheritdoc}
	 *
	 * Kept for this WordPress session (IdentityService::switch_context()).
	 */
	public function switch_context( OwnerSubjectInterface $subject ) : RequestException|Principal {
		return $this->wp_identity->switch_context( $subject );
	}

	/**
	 * {@inheritdoc}
	 */
	public function logout() : void {
		$this->wp_identity->logout();
	}

	/**
	 * {@inheritdoc}
	 */
	public function logout_everywhere() : void {
		$this->wp_identity->logout_everywhere();
	}

	/**
	 * {@inheritdoc}
	 *
	 * Ends the user's other WordPress sessions, keeping this one.
	 */
	public function logout_other_sessions() : bool {
		if ( ! \is_user_logged_in() ) {
			return false;
		}

		\wp_destroy_other_sessions();

		return true;
	}
}
