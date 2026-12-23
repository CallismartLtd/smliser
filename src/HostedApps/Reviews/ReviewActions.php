<?php
/**
 * Public review actions class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Reviews
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Reviews;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;

/**
 * The review form on an app's public repository page: one POST route under
 * the repository prefix, guarded by CSRFMiddleware (a signed-in visitor's
 * session token, or a guest's token from the guest cookie).
 *
 *   POST <repository prefix>/{app_type}/{app_slug}/reviews
 *       "rating" (1-5), optional "title" and "content", and for guests
 *       "author_name" and "author_email".
 *
 * Signed-in visitors review under their account; guests only when the
 * site allows guest reviews (Settings::ALLOW_GUEST_REVIEWS). Submitting
 * again replaces the visitor's own review of the app. The answer is
 * { success, message, redirect? } for page-forms.js; the redirect reloads
 * the app's page, so the review shows up with its moderation state.
 */
final class ReviewActions {

	/**
	 * @param Guard            $guard   The signed-in principal, when there is one.
	 * @param AppReviewService $reviews The reviews.
	 */
	public function __construct(
		private Guard $guard,
		private AppReviewService $reviews
	) {}

	/**
	 * Store the visitor's review of the app the route names.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function submit( Request $request ) : Response {
		$app_type = (string) $request->route_param( 'app_type', '' );
		$app_slug = (string) $request->route_param( 'app_slug', '' );
		$app      = HostedApplicationService::get_app_by_slug( $app_type, $app_slug );

		// An app that does not exist, or is not shown publicly, is not found.
		if ( null === $app || ! $app->is_active() || ! $app->is_listed_on_repository() ) {
			return $this->failure( new RequestException( 'resource_not_found', smliser__( 'This app does not exist.' ), [ 'status' => 404 ] ) );
		}

		$principal = $this->guard->get_principal();
		$actor     = null !== $principal ? $principal->get_actor() : null;

		// Only people review: a service account is not a reviewer.
		$by_user = $actor instanceof User;

		try {
			$review = $this->reviews->submit(
				$app,
				[
					'rating'       => $request->get( 'rating' ),
					'title'        => $request->get( 'title' ),
					'content'      => $request->get( 'content' ),
					'author_name'  => $request->get( 'author_name' ),
					'author_email' => $request->get( 'author_email' ),
				],
				$by_user ? (int) $principal->get_id() : null,
				$by_user ? (string) $principal->get_display_name() : ''
			);
		} catch ( RequestException $e ) {
			return $this->failure( $e );
		}

		$message = $review->is_pending()
			? smliser__( 'Thank you! Your review is waiting to be approved.' )
			: smliser__( 'Thank you! Your review is published.' );

		// Return to the app's page on the tab the visitor was on, defaulting
		// to the description tab.
		$redirect = $app->get_url();

		$tab = \trim( (string) $request->get( 'tab', '' ) );

		if ( '' !== $tab ) {
			$redirect = $redirect->add_query_params( [ 'tab' => $tab ] );
		}

		return Response::json(
			[
				'success'  => true,
				'message'  => $message,
				'redirect' => $redirect->url(),
			],
			200
		);
	}

	/**
	 * The answer for a submission that was refused.
	 *
	 * @param RequestException $e With a "status" in its data.
	 * @return Response
	 */
	private function failure( RequestException $e ) : Response {
		$data   = $e->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400;

		return Response::json(
			[
				'success' => false,
				'message' => $e->get_error_message(),
			],
			$status >= 400 ? $status : 400
		);
	}
}
