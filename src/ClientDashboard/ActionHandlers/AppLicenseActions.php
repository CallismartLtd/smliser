<?php
/**
 * Client app license actions class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ActionHandlers;

use SmartLicenseServer\ClientDashboard\AppOwnerScope;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\Controller as MonetizationController;
use SmartLicenseServer\Monetization\LicensingService;

/**
 * The client dashboard's actions on the licenses of the current owner's
 * apps (<client dashboard prefix>/json/app-licenses/…).
 *
 *   POST app-licenses/free-site   monetization.license.uninstall_domain   ("license_id", "domain")
 *   POST app-licenses/status      monetization.license.update             ("license_id", "license_action":
 *                                 reactivate (a deactivated license), suspend, unsuspend (a suspended one));
 *                                 monetization.license.revoke for "revoke" (ends it for good)
 *   POST app-licenses/issue       monetization.license.issue and .create  ("app": "<type>/<slug>" of one of the
 *                                 owner's apps, "licensee_fullname", "licensee_email", optional "service_id",
 *                                 "max_allowed_domains", "start_date", "end_date", "features")
 *   POST app-licenses/save        monetization.license.update             ("license_id", the same details; its app
 *                                 and status stay as they are)
 *   POST app-licenses/delete      monetization.license.delete             ("license_id")
 *
 * Every action looks the license up by ID and its app by the license's own
 * app properties, never by app IDs or types in the request, and acts only
 * when that app is the current owner's (AppOwnerScope): 404 otherwise, and
 * 403 when the role lacks the capability. A license holder cannot free a
 * site or reactivate their license here: freeing sites is the app owner's
 * call, which is what stops a license being passed from site to site.
 *
 * The rules are LicensingService's, shared with the admin dashboard. The
 * answer is { success, message, redirect? } for page-forms.js.
 */
final class AppLicenseActions {

	/**
	 * @param AppOwnerScope    $scope      The current owner's licenses.
	 * @param LicensingService $licensing  The Licensing API.
	 * @param URLManager       $urlmanager Redirects.
	 */
	public function __construct(
		private AppOwnerScope $scope,
		private LicensingService $licensing,
		private URLManager $urlmanager,
		private MonetizationController $monetization
	) {}

	/**
	 * Free a site: remove a domain from the license's activations.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function free_site( Request $request ) : Response {
		$license = $this->scope->license( (int) $request->get( 'license_id', 0 ), AppOwnerScope::CAP_FREE_SITE );

		if ( ! $license instanceof License ) {
			return $this->failure( $license );
		}

		$domain = trim( (string) $request->get( 'domain', '' ) );
		$result = $this->licensing->free_site( $license, $domain, $this->activity( $request ) );

		if ( $result instanceof Exception ) {
			return $this->failure( $result );
		}

		/* translators: %s: the site's domain. */
		return $this->success( sprintf( smliser__( '%s is freed. It can no longer use this license, and the license can be activated on another site.' ), License::activation_host( $domain ) ), $this->license_url( $license ) );
	}

	/**
	 * Reactivate, suspend or unsuspend a license.
	 *
	 * Reactivating and unsuspending return the license to the status its
	 * dates give (active, lifetime, expired, ...).
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function status( Request $request ) : Response {
		$action  = (string) $request->get( 'license_action', '' );
		$license = $this->scope->license( (int) $request->get( 'license_id', 0 ), 'revoke' === $action ? AppOwnerScope::CAP_REVOKE : AppOwnerScope::CAP_CHANGE_STATUS );

		if ( ! $license instanceof License ) {
			return $this->failure( $license );
		}

		$stored = $license->get_status( 'edit' );

		[ $status, $message, $error ] = match ( $action ) {
			'reactivate' => License::STATUS_DEACTIVATED === $license->get_status()
				? [ '', smliser__( 'The license is reactivated.' ), null ]
				: [ null, null, smliser__( 'Only a deactivated license can be reactivated.' ) ],
			'suspend'    => ! in_array( $stored, [ License::STATUS_SUSPENDED, License::STATUS_REVOKED ], true )
				? [ License::STATUS_SUSPENDED, smliser__( 'The license is suspended. It cannot be validated or used to download the app until you unsuspend it.' ), null ]
				: [ null, null, smliser__( 'This license cannot be suspended.' ) ],
			'unsuspend'  => License::STATUS_SUSPENDED === $stored
				? [ '', smliser__( 'The license is unsuspended.' ), null ]
				: [ null, null, smliser__( 'Only a suspended license can be unsuspended.' ) ],
			'revoke'     => License::STATUS_REVOKED !== $stored
				? [ License::STATUS_REVOKED, smliser__( 'The license is revoked. It can no longer be activated, validated or used to download the app.' ), null ]
				: [ null, null, smliser__( 'This license is already revoked.' ) ],
			default      => [ null, null, smliser__( 'Choose what to do with the license.' ) ],
		};

		if ( null === $status ) {
			return $this->failure( new RequestException( 'invalid_license_action', (string) $error, [ 'status' => 409 ] ) );
		}

		$result = $this->licensing->set_status( $license, $status, $this->activity( $request ) );

		if ( $result instanceof Exception ) {
			return $this->failure( $result );
		}

		return $this->success( (string) $message, $this->license_url( $license ) );
	}

	/**
	 * Issue a license for one of the owner's apps.
	 *
	 * The app is chosen from the owner's apps by "type/slug"; a license
	 * without an app is the platform's, issued in the admin dashboard.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function issue( Request $request ) : Response {
		$owned = $this->scope->owned_apps();
		$app   = $owned[ (string) $request->get( 'app', '' ) ] ?? null;

		if ( null === $app ) {
			return $this->failure( new RequestException( 'invalid_app', smliser__( 'Choose one of your apps.' ), [ 'status' => 400 ] ) );
		}

		if ( ! $this->scope->can( AppOwnerScope::CAP_ISSUE ) || ! $this->scope->can( 'monetization.license.create' ) ) {
			return $this->failure( new RequestException( 'unauthorized_scope', smliser__( 'Your role here does not allow this.' ), [ 'status' => 403 ] ) );
		}

		$request->remove( 'license_id' );
		$request->set( 'app_type', $app->get_type() );
		$request->set( 'app_slug', $app->get_slug() );
		$request->set( 'status', '' );

		$response = $this->monetization->save_license( $request );

		if ( $response->has_errors() ) {
			return $this->relay_failure( $response );
		}

		// The controller leaves the saved license on the request.
		$issued = $request->get( 'license', null, false );
		$id     = $issued instanceof License ? (int) $issued->get_id() : 0;
		$url  = $id > 0
			? $this->urlmanager->client_dashboard_url( 'app-licenses', [ 'license' => $id ] )->url()
			: $this->urlmanager->client_dashboard_url( 'app-licenses' )->url();

		return $this->success( smliser__( 'The license is issued.' ), $url );
	}

	/**
	 * Edit a license's details; its app and status stay as they are.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function save( Request $request ) : Response {
		$license = $this->scope->license( (int) $request->get( 'license_id', 0 ), AppOwnerScope::CAP_EDIT );

		if ( ! $license instanceof License ) {
			return $this->failure( $license );
		}

		// Its own app, so the controller does not unassign it; its own status, changed only by status().
		$prop = (array) $license->get_app_prop( 'edit' );
		$request->set( 'app_type', (string) ( $prop['type'] ?? '' ) );
		$request->set( 'app_slug', (string) ( $prop['slug'] ?? '' ) );
		$request->set( 'status', $license->get_status( 'edit' ) );

		$response = $this->monetization->save_license( $request );

		return $response->has_errors()
			? $this->relay_failure( $response )
			: $this->success( smliser__( 'The license is saved.' ), $this->license_url( $license ) );
	}

	/**
	 * Delete a license.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function delete( Request $request ) : Response {
		$license = $this->scope->license( (int) $request->get( 'license_id', 0 ), AppOwnerScope::CAP_DELETE );

		if ( ! $license instanceof License ) {
			return $this->failure( $license );
		}

		$response = $this->monetization->delete_license( $request );

		return $response->has_errors()
			? $this->relay_failure( $response )
			: $this->success( smliser__( 'The license is deleted.' ), $this->urlmanager->client_dashboard_url( 'app-licenses' )->url() );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Turn a Monetization\Controller error into page-forms.js's answer.
	 *
	 * @param Response $response
	 * @return Response
	 */
	private function relay_failure( Response $response ) : Response {
		$data = $response->get_error_data();
		$data = is_array( $data ) ? $data : [];

		return $this->failure( new RequestException( (string) $response->get_error_code(), (string) $response->get_error_message(), [ 'status' => (int) ( $data['status'] ?? $response->get_status_code() ) ] ) );
	}

	/**
	 * The request's details for the license activity log.
	 *
	 * @param Request $request
	 * @return array{ip_address: string, user_agent: string, duration: float}
	 */
	private function activity( Request $request ) : array {
		return [
			'ip_address' => $request->ip(),
			'user_agent' => (string) $request->userAgent(),
			'duration'   => microtime( true ) - $request->startTime(),
		];
	}

	/**
	 * The license's page.
	 *
	 * @param License $license
	 * @return string
	 */
	private function license_url( License $license ) : string {
		return $this->urlmanager->client_dashboard_url( 'app-licenses', [ 'license' => $license->get_id() ] )->url();
	}

	/**
	 * @param string $message
	 * @param string $redirect
	 * @return Response
	 */
	private function success( string $message, string $redirect ) : Response {
		return Response::json( [ 'success' => true, 'message' => $message, 'redirect' => $redirect ], 200 );
	}

	/**
	 * @param Exception $e With a "status".
	 * @return Response
	 */
	private function failure( Exception $e ) : Response {
		$data   = $e->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400;

		return Response::json( [ 'success' => false, 'message' => $e->get_error_message() ], $status >= 400 ? $status : 400 );
	}
}
