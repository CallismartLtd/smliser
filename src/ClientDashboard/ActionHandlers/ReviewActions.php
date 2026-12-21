<?php
/**
 * Client review actions class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\HostedApps\Reviews\AppReview;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;

/**
 * The client dashboard's review actions (<client dashboard prefix>/json/apps/reviews/…).
 *
 * The app is the current owner's (OwnerAppScope), and the action needs the
 * manage_reviews capability of OwnerAppScope::ACTIONS; a review of any
 * other app is not found here.
 *
 *   POST apps/reviews/reply   "app_type", "app_id", "review_id", "owner_reply":
 *                             the owner's official reply; empty clears it.
 *   POST apps/reviews/delete  "app_type", "app_id", "review_id": the review,
 *                             for good.
 *
 * The class answers { success, message, redirect? } for page-forms.js.
 */
final class ReviewActions {

	/**
	 * @param OwnerAppScope      $scope   The current owner's apps.
	 * @param AppReviewService   $reviews The reviews.
	 * @param URLManager         $urlmanager Redirects.
	 */
	public function __construct(
		private OwnerAppScope $scope,
		private AppReviewService $reviews,
		private URLManager $urlmanager
	) {}

	/**
	 * Write or clear the owner's official reply to a review.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function reply( Request $request ) : Response {
		$app = $this->owned_app( $request );

		if ( null === $app ) {
			return $this->not_found();
		}

		if ( ! $this->scope->can( 'manage_reviews' ) ) {
			return $this->forbidden();
		}

		$review = $this->review_of_app( $request, $app );

		if ( null === $review ) {
			return $this->not_found();
		}

		$saved = $this->reviews->reply( $review, (string) $request->get( 'owner_reply', '' ) );

		if ( null === $saved ) {
			return $this->failure( new RequestException( 'internal_server_error', smliser__( 'The reply could not be saved. Please try again.' ), [ 'status' => 500 ] ) );
		}

		return $this->success(
			'' !== $saved->owner_reply ? smliser__( 'Your reply is published.' ) : smliser__( 'Your reply is removed.' ),
			$this->app_url( $app )
		);
	}

	/**
	 * Delete a review of the app, for good.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function delete( Request $request ) : Response {
		$app = $this->owned_app( $request );

		if ( null === $app ) {
			return $this->not_found();
		}

		if ( ! $this->scope->can( 'manage_reviews' ) ) {
			return $this->forbidden();
		}

		$review = $this->review_of_app( $request, $app );

		if ( null === $review ) {
			return $this->not_found();
		}

		if ( ! $this->reviews->delete( $review ) ) {
			return $this->failure( new RequestException( 'internal_server_error', smliser__( 'The review could not be deleted. Please try again.' ), [ 'status' => 500 ] ) );
		}

		return $this->success( smliser__( 'The review is deleted.' ), $this->app_url( $app ) );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * An app of the current owner, by the request's "app_type" and "app_id".
	 *
	 * @param Request $request
	 * @return AbstractHostedApp|null Null for an app of any other owner.
	 */
	private function owned_app( Request $request ) : ?AbstractHostedApp {
		return $this->scope->find( (string) $request->get( 'app_type', '' ), (int) $request->get( 'app_id', 0 ) );
	}

	/**
	 * A review of that app, by the request's "review_id"; null when the
	 * review does not exist or belongs to another app.
	 *
	 * @param Request           $request
	 * @param AbstractHostedApp $app
	 * @return AppReview|null
	 */
	private function review_of_app( Request $request, AbstractHostedApp $app ) : ?AppReview {
		$review = $this->reviews->find( (int) $request->get( 'review_id', 0 ) );

		return null !== $review && $review->app_id === $app->get_id() ? $review : null;
	}

	/**
	 * The answer for an app or review outside the owner's apps: it does not exist.
	 *
	 * @return Response
	 */
	private function not_found() : Response {
		return $this->failure( new RequestException( 'resource_not_found', smliser__( 'This review does not exist.' ), [ 'status' => 404 ] ) );
	}

	/**
	 * The answer for an action the user's role does not allow.
	 *
	 * @return Response
	 */
	private function forbidden() : Response {
		return $this->failure( new RequestException( 'unauthorized_scope', smliser__( 'Your role here does not allow this.' ), [ 'status' => 403 ] ) );
	}

	/**
	 * @param string      $message
	 * @param string|null $redirect
	 * @return Response
	 */
	private function success( string $message, ?string $redirect ) : Response {
		return Response::json( array_filter( [ 'success' => true, 'message' => $message, 'redirect' => $redirect ], static fn ( $value ) : bool => null !== $value ), 200 );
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
