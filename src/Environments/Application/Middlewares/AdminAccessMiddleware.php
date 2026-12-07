<?php
/**
 * Admin access middleware class file.
 * 
 * @author Callistus Nwachukwu
 */
declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Middlewares;

use SmartLicenseServer\Admin\AdminAreas;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Security\Context\Guard;

/**
 * Guards against unauthenticated and unauthorized access to the admin dashboard.
 *
 * Only platform roles get in (AdminAreas::may_enter()); everyone else goes to
 * the client dashboard. An admin JSON action also needs its area
 * (AdminAreas::action_capability()); an action no area lists is the system
 * administrator's. Pages are checked by the admin page dispatcher, which
 * knows which page was asked for.
 */
class AdminAccessMiddleware implements MiddlewareInterface {

	/**
	 * Class constructor
	 */
	public function __construct( protected Guard $guard, protected URLManager $urlmanager ) {}

	/**
	 * {@inheritdoc}
	 * 
	 * Perform authentication and authorization checks.
	 */
	public function handle( Request $request, callable $next ) : mixed {
		
		// Handle unauthenticated state
		if ( ! $this->guard->has_principal() ) {
			if ( $request->wantsJson() ) {
				return Response::json( [
					'success' => false,
					'message' => smliser__( 'Unauthenticated access. Please log in to continue.' ),
					'code'    => 'UNAUTHENTICATED',
				], 401 );
			}

			$is_mutation = in_array( $request->method(), [ Request::POST, Request::PATCH, Request::PUT, Request::DELETE ], true );
			$return_url  = \smliser_get_current_url();

			// Form submission after logged out? Preserve original referer if valid
			if ( $is_mutation && $request->referer() ) {
				$referer_url = URL::from( $request->referer() );
				if ( $referer_url->is_valid() ) {
					$return_url = $referer_url;
				}
			}

			// Prevent open redirect attack.
			$app_origin = $this->urlmanager->url( '/' )->get_origin();
			if ( ! $return_url->is_valid() || $return_url->get_origin() !== $app_origin ) {
				$return_url = \smliser_get_current_url();
			}

			$location = $this->urlmanager->login_url()->add_query_param( 'redirect_url', $return_url->url() );
			
			// Use 307 for POST/PUT/PATCH/DELETE to preserve method + body payload; use 302 for GET/HEAD
			$status_code = $is_mutation ? 307 : 302;

			return Response::make( '', $status_code )
				->set_header( 'Location', $location->url() );
		}

		$principal = $this->guard->get_principal();

		// Signed in, but without a platform role: the client dashboard is theirs.
		if ( ! AdminAreas::may_enter( $principal ) ) {
			if ( $request->wantsJson() ) {
				return Response::json( [
					'success' => false,
					'message' => smliser__( 'Unauthorized access. Administrator privileges required.' ),
					'code'    => 'UNAUTHORIZED',
				], 403 );
			}

			return Response::make( '', 302 )
				->set_header( 'Location', $this->urlmanager->client_dashboard_url()->url() );
		}

		$action = $this->json_action( $request );

		if ( null !== $action && ! AdminAreas::allows( $principal, AdminAreas::action_capability( $action ) ) ) {
			return Response::json( [
				'success' => false,
				'message' => smliser__( 'You do not have permission to do this.' ),
				'code'    => 'UNAUTHORIZED',
			], 403 );
		}

		return $next( $request );
	}

	/**
	 * The admin JSON action a request asks for: the path after "admin/json/".
	 *
	 * @param Request $request
	 * @return string|null Null for a page request.
	 */
	private function json_action( Request $request ) : ?string {
		$marker = '/' . trim( $this->urlmanager->admin_url_prefix(), '/' ) . '/admin/json';
		$path   = '/' . ltrim( $request->path(), '/' );
		$at     = strpos( $path, $marker );

		if ( false === $at ) {
			return null;
		}

		return trim( substr( $path, $at + strlen( $marker ) ), '/' );
	}
}
