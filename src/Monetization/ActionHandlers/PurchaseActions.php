<?php
/**
 * PurchaseActions class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\ActionHandlers
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Monetization\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;

/**
 * The action of the purchase page (PurchasePages): a POST answering JSON.
 *
 *   POST /purchase/{tier_id}/submit  Record a purchase request with its receipt.
 *
 * The answer is { success, message } for the page-forms.js script, plus
 * "field_id" when one field is at fault.
 */
class PurchaseActions {

	/**
	 * @param PurchaseRequestService $requests
	 * @param Guard                  $guard
	 */
	public function __construct(
		private PurchaseRequestService $requests,
		private Guard $guard,
		private CSRF $csrf,
		private URLManager $urls
	) {}

	/**
	 * POST /purchase/{tier_id}/submit
	 *
	 * Fields: buyer_name, buyer_email (guests), payment_reference, note,
	 * create_account (guests), and the file "receipt".
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function submit( Request $request ) : Response {
		$user = $this->guard->get_principal()?->get_actor();

		$result = $this->requests->submit(
			(int) $request->route_param( 'tier_id', 0 ),
			[
				'buyer_name'        => (string) $request->get( 'buyer_name', '' ),
				'buyer_email'       => (string) $request->get( 'buyer_email', '' ),
				'payment_reference' => (string) $request->get( 'payment_reference', '' ),
				'note'              => (string) $request->get( 'note', '' ),
				'create_account'    => $request->has( 'create_account' ),
			],
			$request->get_file( 'receipt' ),
			$user instanceof User ? $user : null,
			(string) $request->ip(),
			$user instanceof User ? '' : hash( 'sha256', $this->csrf->token( 'checkout-browser' ) )
		);

		if ( $result instanceof Exception ) {
			$data = $result->get_error_data();

			return Response::json(
				array_filter(
					[
						'success'  => false,
						'code'     => $result->get_error_code(),
						'message'  => $result->get_error_message(),
						'field_id' => $data['field_id'] ?? null,
					],
					static fn ( $value ) : bool => null !== $value
				),
				(int) ( $data['status'] ?? 400 )
			);
		}

		return Response::json(
			[
				'success' => true,
				'message' => sprintf(
					smliser__( 'Thank you. Your purchase request #%d has been received and will be reviewed shortly; the license will be sent to %s once your payment is confirmed.' ),
					$result->get_id(),
					$result->get_buyer_email()
				),
			],
			200
		);
	}

	/**
	 * Withdraw a guest's manual request from its bound browser.
	 */
	public function withdraw( Request $request ) : Response {
		if ( $this->guard->has_principal() ) {
			return Response::json( [ 'success' => false, 'message' => smliser__( 'The purchase could not be found.' ) ], 404 )->set_header( 'Cache-Control', 'no-store' );
		}
		$tier_id = (int) $request->route_param( 'tier_id', 0 );
		$result = $this->requests->cancel_by_browser(
			(int) $request->get( 'purchase_id', 0 ),
			$tier_id,
			hash( 'sha256', $this->csrf->token( 'checkout-browser' ) )
		);
		if ( $result instanceof Exception ) {
			return Response::json( [
				'success' => false,
				'message' => $result->get_error_message(),
			], (int) ( $result->get_error_data()['status'] ?? 500 ) )->set_header( 'Cache-Control', 'no-store' );
		}
		return Response::json( [
			'success' => true,
			'message' => smliser__( 'Your review request was withdrawn. This does not cancel or refund any payment.' ),
			'redirect' => $this->urls->url( sprintf( '%s/%d', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $tier_id ) )->url(),
		] )->set_header( 'Cache-Control', 'no-store' );
	}
}
