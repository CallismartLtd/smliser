<?php
/**
 * Security aware trait file.
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Security
 */

namespace SmartLicenseServer\Security;

use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Context\Guard;

/**
 * Shared security check trait.
 */
trait SecurityAwareTrait {
	protected Guard $guard;

	/**
	 * Check minimum required permissions.
	 * 
	 * @param string[] $perms
	 * @throws RequestException When actor is unauthenticated.
	 */
	private function check_permissions( ...$perms ) {
		$principal = $this->guard->get_principal();

		if ( ! $principal ) {
			throw new RequestException( 'missing_auth' );
		}

		if ( ! empty( $perms ) && ! $principal->can_any( $perms ) ) {
			throw new RequestException( 'unauthorized_scope' );
		}
	}

	/**
	 * Tells whether the current principal owns or has permission to work on the app.
	 *
	 * A new app has no owner yet, so it passes. A platform app (owner 0)
	 * belongs to no one but the platform, so only a principal acting for
	 * every owner (Principal::acts_for_every_owner(): the system
	 * administrator, or a platform role holding admin.all_owners) may work
	 * on it, the same as on an app another owner holds.
	 *
	 * A service account whose API key is limited to some apps works only on
	 * those, whatever its role: another app does not exist for it (404), and
	 * it creates no apps (403).
	 *
	 * @param HostedAppsInterface $app.
	 * @throws RequestException On failure.
	 */
	private function check_app_ownership( HostedAppsInterface $app ) : void {
		$principal = $this->guard->get_principal();
		$account   = $principal?->get_actor();

		if ( ! $app->exists() ) {
			if ( $account instanceof ServiceAccount && $account->is_app_scoped() ) {
				throw new RequestException(
					'unauthorized_scope',
					smliser__( 'This API key is limited to certain apps and cannot create new ones.' ),
					[ 'status' => 403 ]
				);
			}

			return;
		}

		if ( ! $principal ) {
			throw new RequestException( 'missing_auth' );
		}

		if ( $account instanceof ServiceAccount && ! $account->may_work_on_app( $app->get_id() ) ) {
			throw new RequestException( 'resource_not_found', smliser__( 'This resource does not exist.' ), [ 'status' => 404 ] );
		}

		if ( $principal->acts_for_every_owner() ) {
			return;
		}

		if ( ! $principal->get_owner()?->owns_app( $app ) ) {
			throw new RequestException( 'unuathorized_app_access' );
		}
	}

	/**
	 * Check ownership of the app an existing record (license, monetization,
	 * file) belongs to, failing closed.
	 *
	 * Unlike check_app_ownership(), an app that does not resolve (deleted,
	 * never assigned) does not pass: only a principal acting for every owner
	 * may work on a record whose app is gone; everyone else is told it does
	 * not exist.
	 *
	 * @param HostedAppsInterface|null $app
	 * @throws RequestException On failure.
	 */
	private function check_record_app_ownership( ?HostedAppsInterface $app ) : void {
		if ( null !== $app && $app->exists() ) {
			$this->check_app_ownership( $app );
			return;
		}

		$principal = $this->guard->get_principal();

		if ( ! $principal ) {
			throw new RequestException( 'missing_auth' );
		}

		if ( ! $principal->acts_for_every_owner() ) {
			throw new RequestException( 'resource_not_found', smliser__( 'This resource does not exist.' ), [ 'status' => 404 ] );
		}
	}

	/**
	 * Require an area of the admin dashboard (AdminAreas) and, when given,
	 * one of the capabilities the action itself needs.
	 *
	 * The system administrator passes. Anyone else needs admin.access and
	 * the area capability, which organizations never honour.
	 *
	 * @param string $area   The area's capability, e.g. "admin.licenses".
	 * @param string ...$any_of Capabilities, any one of which allows the action.
	 * @throws RequestException missing_auth, or unauthorized_scope (403).
	 */
	private function require_admin_area( string $area, string ...$any_of ) : void {
		$principal = $this->guard->get_principal();

		if ( ! $principal ) {
			throw new RequestException( 'missing_auth' );
		}

		if ( $principal->is( 'system_admin' ) ) {
			return;
		}

		if ( ! $principal->can( 'admin.access' ) || ! $principal->can( $area ) || ( [] !== $any_of && ! $principal->can_any( $any_of ) ) ) {
			throw new RequestException( 'unauthorized_scope' );
		}
	}

	/**
	 * Tells whether the principal is a system administrator.
	 * 
	 * @throws RequestException On failure.
	 */
	private function is_system_admin() : bool {
		$principal = $this->guard->get_principal();

		if ( ! $principal ) {
			throw new RequestException( 'missing_auth' );
		}

		if ( ! $principal->is( 'system_admin' ) ) {
			throw new RequestException( 'unauthorized_scope' );
		}

		return true;
	}
}
