<?php
/**
 * Review moderation actions class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Admin\ActionHandlers
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Admin\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\Reviews\AppReview;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\SecurityAwareTrait;

/**
 * The admin actions on app reviews: POST routes answering JSON.
 *
 *   POST <admin>/admin/json/review-approve   Approve a review (field "review_id").
 *   POST <admin>/admin/json/review-reject    Reject a review (field "review_id").
 *   POST <admin>/admin/json/review-delete    Delete a review for good (field "review_id").
 *   POST <admin>/admin/json/review-bulk      Approve, reject or delete several reviews
 *                                            at once (fields "bulk_action" and "ids[]").
 *
 * An optional "redirect" field sends the admin back to a same-origin page
 * (the reviews list); without a safe one, the answer returns to the app's
 * admin page.
 *
 * Each action needs the admin Repository area and
 * hosted_apps.manage_reviews, and the review's app must be one the
 * reviewer may work on (check_record_app_ownership: fail closed). The
 * answer is { success, message, redirect } for page-forms.js, back on the
 * reviews list or the app's admin page.
 */
class ReviewModeration {
	use SecurityAwareTrait;

	/**
	 * @param AppReviewService $reviews    The reviews.
	 * @param URLManager       $urlmanager Redirects.
	 * @param Guard            $guard
	 */
	public function __construct(
		protected AppReviewService $reviews,
		protected URLManager $urlmanager,
		Guard $guard
	) {
		$this->guard = $guard;
	}

	/**
	 * Approve a review: it is published and counted in the app's rating.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_approve( Request $request ) : Response {
		return $this->run( $request, AppReview::STATUS_APPROVED, smliser__( 'The review is approved and published.' ) );
	}

	/**
	 * Reject a review: it is kept as a record, but never shown or counted.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_reject( Request $request ) : Response {
		return $this->run( $request, AppReview::STATUS_REJECTED, smliser__( 'The review is rejected.' ) );
	}

	/**
	 * Delete a review for good.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_delete( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.repository', 'hosted_apps.manage_reviews' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$review = $this->review( $request );

		if ( null === $review ) {
			return $this->not_found();
		}

		if ( ! $this->reviews->delete( $review ) ) {
			return $this->failure( new Exception( 'review_not_deleted', smliser__( 'The review could not be deleted. Please try again.' ), [ 'status' => 500 ] ) );
		}

		return Response::json( [
			'success'  => true,
			'message'  => smliser__( 'The review is deleted.' ),
			'redirect' => $this->redirect_url( $review, $request ),
		] );
	}

	/**
	 * Approve, reject or delete several reviews at once.
	 *
	 * Fields: "bulk_action" (approved|rejected|delete) and "ids[]" (review IDs).
	 * Every review is checked for ownership before it is touched (fail closed).
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function handle_bulk( Request $request ) : Response {
		try {
			$this->require_admin_area( 'admin.repository', 'hosted_apps.manage_reviews' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$action = (string) $request->get( 'bulk_action', '' );

		if ( ! in_array( $action, [ AppReview::STATUS_APPROVED, AppReview::STATUS_REJECTED, 'delete' ], true ) ) {
			return $this->failure( new Exception( 'invalid_bulk_action', smliser__( 'Choose a bulk action.' ), [ 'status' => 400 ] ) );
		}

		$ids = $request->get( 'ids', [] );
		$ids = is_array( $ids ) ? $ids : [];
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ) : bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return $this->failure( new Exception( 'no_reviews_selected', smliser__( 'Choose at least one review.' ), [ 'status' => 400 ] ) );
		}

		$processed = 0;
		$errors    = [];

		foreach ( $ids as $id ) {
			$review = $this->reviews->find( $id );

			if ( null === $review ) {
				$errors[] = sprintf( '#%d: %s', $id, smliser__( 'This review does not exist.' ) );
				continue;
			}

			$app = HostedApplicationService::get_app_by_id( $review->app_type, $review->app_id );

			try {
				$this->check_record_app_ownership( $app );
			} catch ( RequestException ) {
				$errors[] = sprintf( '#%d: %s', $id, smliser__( 'You may not moderate this review.' ) );
				continue;
			}

			if ( 'delete' === $action ) {
				if ( ! $this->reviews->delete( $review ) ) {
					$errors[] = sprintf( '#%d: %s', $id, smliser__( 'The review could not be deleted.' ) );
					continue;
				}
			} else {
				$saved = $this->reviews->set_status( $review, $action );

				if ( null === $saved ) {
					$errors[] = sprintf( '#%d: %s', $id, smliser__( 'The review could not be updated.' ) );
					continue;
				}
			}

			$processed++;
		}

		if ( 0 === $processed ) {
			return $this->failure( new Exception( 'bulk_nothing_processed', [] !== $errors ? implode( ' ', $errors ) : smliser__( 'No reviews were processed.' ), [ 'status' => [] === $ids ? 400 : 409 ] ) );
		}

		/* translators: 1: "Processed 2 reviews.", 2: the reviews kept and why. */
		$message = sprintf( smliser_n( 'Processed %d review.', 'Processed %d reviews.', $processed ), $processed );

		if ( [] !== $errors ) {
			$message = sprintf( smliser__( '%1$s Not processed: %2$s' ), $message, implode( ' ', $errors ) );
		}

		return Response::json( [
			'success'  => true,
			'message'  => $message,
			'redirect' => $this->bulk_redirect_url( $request ),
		] );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Set a review's status and answer with where the admin returns to.
	 *
	 * @param Request $request
	 * @param string  $status  AppReview::STATUS_APPROVED or AppReview::STATUS_REJECTED.
	 * @param string  $message The message on success.
	 * @return Response
	 */
	protected function run( Request $request, string $status, string $message ) : Response {
		try {
			$this->require_admin_area( 'admin.repository', 'hosted_apps.manage_reviews' );
		} catch ( RequestException $e ) {
			return Response::error( $e )->set_header( 'Content-Type', 'application/json; charset=utf-8' );
		}

		$review = $this->review( $request );

		if ( null === $review ) {
			return $this->not_found();
		}

		$saved = $this->reviews->set_status( $review, $status );

		if ( null === $saved ) {
			return $this->failure( new Exception( 'review_not_updated', smliser__( 'The review could not be updated. Please try again.' ), [ 'status' => 500 ] ) );
		}

		return Response::json( [
			'success'  => true,
			'message'  => $message,
			'redirect' => $this->redirect_url( $saved, $request ),
		] );
	}

	/**
	 * The review the request names, when it exists and its app is one the
	 * reviewer may work on (fail closed: another app does not exist).
	 *
	 * @param Request $request
	 * @return AppReview|null
	 */
	protected function review( Request $request ) : ?AppReview {
		$review = $this->reviews->find( (int) $request->get( 'review_id', 0 ) );

		if ( null === $review ) {
			return null;
		}

		$app = HostedApplicationService::get_app_by_id( $review->app_type, $review->app_id );

		try {
			$this->check_record_app_ownership( $app );
		} catch ( RequestException ) {
			return null;
		}

		return $review;
	}

	/**
	 * Where to send the admin next: the same-origin return URL the form sent,
	 * or the review's app page.
	 *
	 * @param AppReview $review
	 * @param Request   $request
	 * @return string
	 */
	protected function redirect_url( AppReview $review, Request $request ) : string {
		$posted = $request->get( 'redirect', '', false );

		if ( is_string( $posted ) && '' !== trim( $posted ) ) {
			$url    = URL::from( trim( $posted ) );
			$origin = $this->urlmanager->url()->get_origin();

			if ( null !== $origin && $url->is_valid() && $url->get_origin() === $origin ) {
				return $url->url();
			}
		}

		return $this->app_url( $review );
	}

	/**
	 * The admin page of the review's app.
	 *
	 * @param AppReview $review
	 * @return string
	 */
	protected function app_url( AppReview $review ) : string {
		return $this->urlmanager->admin_repo_url( 'view', [
			'app_id' => $review->app_id,
			'type'   => $review->app_type,
		] )->url();
	}

	/**
	 * Where to send the admin after a bulk action: the same-origin return URL
	 * the form sent (the reviews list, filters intact), or the reviews page.
	 *
	 * @param Request $request
	 * @return string
	 */
	protected function bulk_redirect_url( Request $request ) : string {
		$posted = $request->get( 'redirect', '', false );

		if ( is_string( $posted ) && '' !== trim( $posted ) ) {
			$url    = URL::from( trim( $posted ) );
			$origin = $this->urlmanager->url()->get_origin();

			if ( null !== $origin && $url->is_valid() && $url->get_origin() === $origin ) {
				return $url->url();
			}
		}

		return $this->urlmanager->admin_reviews_page_url()->url();
	}

	/**
	 * The answer for a review that does not exist, or whose app the
	 * reviewer may not work on.
	 *
	 * @return Response
	 */
	protected function not_found() : Response {
		return $this->failure( new Exception( 'review_not_found', smliser__( 'This review does not exist.' ), [ 'status' => 404 ] ) );
	}

	/**
	 * A failure as JSON.
	 *
	 * @param Exception $e With a "status".
	 * @return Response
	 */
	protected function failure( Exception $e ) : Response {
		$data   = $e->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400;

		return Response::json( [ 'success' => false, 'message' => $e->get_error_message() ], $status >= 400 ? $status : 400 );
	}
}
