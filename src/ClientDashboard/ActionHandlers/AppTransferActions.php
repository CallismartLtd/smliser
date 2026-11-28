<?php
/**
 * Client app transfer actions class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\HostedApps\Transfers\AppTransfer;
use SmartLicenseServer\HostedApps\Transfers\AppTransferService;
use SmartLicenseServer\Security\Context\Guard;

/**
 * The client dashboard's app transfer actions (<client dashboard prefix>/json/…).
 *
 * For the owner the user acts for (OwnerAppScope):
 *   POST apps/transfer/request  "app_type", "app_slug", "recipient_type" (user|organization),
 *                               "recipient" (an email address or an organization slug),
 *                               "password" (the user's current one).
 *   POST apps/transfer/cancel   "transfer_id".
 *
 * For the recipient the user acts for (themselves, or an organization):
 *   POST transfers/accept       "transfer_id".
 *   POST transfers/decline      "transfer_id".
 *
 * Nothing about the owner comes from the request: the sender is who the
 * user acts for, and an offer is answered only by its recipient
 * (AppTransferPolicy). The routes sit behind the CSRF middleware. The
 * answer is { success, message, redirect?, field_id? } for page-forms.js.
 */
final class AppTransferActions {

	/**
	 * @param Guard              $guard      The signed-in principal.
	 * @param OwnerAppScope      $scope      The current owner's apps.
	 * @param AppTransferService $transfers  The transfer rules.
	 * @param URLManager         $urlmanager Redirects.
	 */
	public function __construct(
		private Guard $guard,
		private OwnerAppScope $scope,
		private AppTransferService $transfers,
		private URLManager $urlmanager
	) {}

	/**
	 * Offer an app of the current owner to another owner.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function request( Request $request ) : Response {
		$app = $this->scope->find_by_slug( (string) $request->get( 'app_type', '' ), (string) $request->get( 'app_slug', '' ) );

		if ( null === $app ) {
			return $this->failure( new RequestException( 'resource_not_found', smliser__( 'This app does not exist.' ), [ 'status' => 404 ] ) );
		}

		$result = $this->transfers->request(
			$this->guard->get_principal(),
			$app,
			(string) $request->post( 'recipient_type', '' ),
			(string) $request->post( 'recipient', '' ),
			(string) $request->post( 'password', '' )
		);

		if ( $result instanceof RequestException ) {
			return $this->failure( $result );
		}

		return $this->success(
			/* translators: %s: who the app is offered to. */
			sprintf( smliser__( 'The transfer is offered to %s. The app stays yours until they accept it.' ), $this->transfers->recipient_name( $result ) ),
			$this->urlmanager->client_dashboard_url( 'apps', [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )->url()
		);
	}

	/**
	 * Withdraw a pending offer of the current owner.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function cancel( Request $request ) : Response {
		$result = $this->transfers->cancel( $this->guard->get_principal(), (int) $request->post( 'transfer_id', 0 ) );

		if ( $result instanceof RequestException ) {
			return $this->failure( $result );
		}

		return $this->success( smliser__( 'The transfer is cancelled. The app stays yours.' ), $this->back_to( $result ) );
	}

	/**
	 * Accept an offer to who the user acts for.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function accept( Request $request ) : Response {
		$result = $this->transfers->accept( $this->guard->get_principal(), (int) $request->post( 'transfer_id', 0 ) );

		if ( $result instanceof RequestException ) {
			return $this->failure( $result );
		}

		$app = $this->transfers->app( $result );

		return $this->success(
			null !== $app
				/* translators: %s: app name. */
				? sprintf( smliser__( '%s is now yours.' ), $app->get_name() )
				: smliser__( 'The app is now yours.' ),
			null !== $app
				? $this->urlmanager->client_dashboard_url( 'apps', [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )->url()
				: $this->urlmanager->client_dashboard_url( 'transfers' )->url()
		);
	}

	/**
	 * Decline an offer to who the user acts for.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function decline( Request $request ) : Response {
		$result = $this->transfers->decline( $this->guard->get_principal(), (int) $request->post( 'transfer_id', 0 ) );

		if ( $result instanceof RequestException ) {
			return $this->failure( $result );
		}

		return $this->success( smliser__( 'The transfer is declined.' ), $this->urlmanager->client_dashboard_url( 'transfers' )->url() );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * The app's page after cancelling, when the user still sees it; the transfers otherwise.
	 *
	 * @param AppTransfer $transfer
	 * @return string
	 */
	private function back_to( AppTransfer $transfer ) : string {
		$app = $this->scope->find( $transfer->app_type, $transfer->app_id );

		return null !== $app
			? $this->urlmanager->client_dashboard_url( 'apps', [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )->url()
			: $this->urlmanager->client_dashboard_url( 'transfers' )->url();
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
	 * @param RequestException $e With a "status", and maybe a "field_id".
	 * @return Response
	 */
	private function failure( RequestException $e ) : Response {
		$data   = $e->get_error_data();
		$data   = is_array( $data ) ? $data : [];
		$status = (int) ( $data['status'] ?? 400 );
		$body   = [ 'success' => false, 'message' => $e->get_error_message() ];

		if ( isset( $data['field_id'] ) ) {
			$body['field_id'] = (string) $data['field_id'];
		}

		return Response::json( $body, $status >= 400 ? $status : 400 );
	}
}
