<?php
/**
 * Personal purchase actions.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ActionHandlers;

use SmartLicenseServer\ClientDashboard\ClientContext;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Security\Context\Guard;

final class PurchaseActions {
	public function __construct(
		private Guard $guard,
		private PurchaseRequestService $requests,
		private URLManager $urls
	) {}

	public function cancel( Request $request ) : Response {
		$context = new ClientContext( $this->guard );
		$user = $context->personal_user();
		if ( null === $user ) {
			return Response::json( [ 'success' => false, 'message' => ClientContext::personal_only_message() ], 403 )->set_header( 'Cache-Control', 'no-store' );
		}
		$result = $this->requests->cancel_by_buyer( (int) $request->get( 'purchase_id', 0 ), $user );
		if ( $result instanceof Exception ) {
			return Response::json( [
				'success' => false,
				'message' => $result->get_error_message(),
			], (int) ( $result->get_error_data()['status'] ?? 500 ) )->set_header( 'Cache-Control', 'no-store' );
		}
		return Response::json( [
			'success' => true,
			'message' => 'manual' === $result->get_purchase_method()
				? smliser__( 'Your review request was withdrawn. This does not cancel or refund any payment.' )
				: smliser__( 'This only changes the local record; it does not cancel, refund or verify a provider payment. A verified payment may still issue a license, and the buyer remains blocked from starting another checkout.' ),
			'redirect' => $this->urls->client_dashboard_url( 'purchases' )->url(),
		] )->set_header( 'Cache-Control', 'no-store' );
	}
}
