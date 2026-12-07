<?php
/**
 * Checkout actions class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\ActionHandlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\CheckoutProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;

/**
 * GET /checkout/{tier_id}: send a buyer to the checkout of a tier's provider.
 *
 * Only for tiers sold by a provider that implements
 * CheckoutProviderInterface. The tier must be active and its app on sale and
 * active. A signed-in buyer's email and name are passed to the provider.
 * Nothing is stored here: the provider's webhook reports the sale.
 *
 * The route is a themed page: its middleware (redirect()) sends the buyer
 * to the provider; when it cannot, the page (unavailable_page()) shows why,
 * with the purchase page's "not available" view.
 */
class CheckoutActions {

	/**
	 * @param MonetizationRegistry $providers  The monetization providers.
	 * @param URLManager           $urlmanager The application's URLs.
	 * @param Guard                $guard      The signed-in buyer, if any.
	 */
	public function __construct(
		private MonetizationRegistry $providers,
		private URLManager $urlmanager,
		private Guard $guard
	) {}

	/**
	 * Route attribute holding why the checkout could not start: [message, status].
	 */
	private const ERROR_ATTRIBUTE = '_smliser_checkout_error';

	/**
	 * Middleware of GET /checkout/{tier_id}: redirect the buyer to the provider's checkout.
	 *
	 * @param Request  $request
	 * @param callable $next    The page, which shows why the checkout could not start.
	 * @return mixed A redirect, or the page.
	 */
	public function redirect( Request $request, callable $next ) : mixed {
		$session = $this->begin( $request );

		if ( $session instanceof CheckoutSession ) {
			return Response::redirect( $session->url, 303 )->set_header( 'Cache-Control', 'no-store' );
		}

		$request->set( self::ERROR_ATTRIBUTE, $session );

		return $next( $request );
	}

	/**
	 * Page of GET /checkout/{tier_id} when the checkout could not start.
	 *
	 * @param Request $request
	 * @return View
	 */
	public function unavailable_page( Request $request ) : View {
		$error = $request->get( self::ERROR_ATTRIBUTE, null, false );
		$error = is_array( $error ) ? $error : [ smliser__( 'This product is not sold here.' ), 404 ];

		return View::make( 'purchase', [ 'unavailable' => (string) $error[0] ], (int) $error[1] )
			->set_title( smliser__( 'Not available' ) )
			->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * Start the checkout of the tier in the URL.
	 *
	 * @param Request $request
	 * @return CheckoutSession|array{0: string, 1: int} The session, or why there is none and the HTTP status.
	 */
	public function begin( Request $request ) : CheckoutSession|array {
		$tier = PricingTier::get_by_id( (int) $request->route_param( 'tier_id', 0 ) );

		if ( null === $tier ) {
			return [ smliser__( 'This product is not sold here.' ), 404 ];
		}

		$provider = $this->providers->get_provider( $tier->get_provider_id() );

		if ( ! $provider instanceof CheckoutProviderInterface ) {
			return [ smliser__( 'This product is not sold here.' ), 404 ];
		}

		if ( ! $tier->is_active() ) {
			return [ smliser__( 'This option is no longer sold.' ), 410 ];
		}

		$monetization = Monetization::get_by_id( $tier->get_monetization_id() );
		$app          = $monetization?->get_app();

		if ( ! $monetization || ! $monetization->is_enabled() || ! ( $app instanceof AbstractHostedApp ) || ! $app->is_active() ) {
			return [ smliser__( 'This product is not for sale at the moment.' ), 410 ];
		}

		$user = $this->guard->get_principal()?->get_actor();
		$user = $user instanceof User ? $user : null;

		$session = $provider->create_checkout( new CheckoutRequest(
			$tier,
			$app,
			$tier->get_provider_id(),
			(string) $user?->get_email(),
			(string) $user?->get_display_name(),
			$this->urlmanager->client_dashboard_url( 'licenses' )->url(),
			$this->urlmanager->app_repository_url( $app->get_type(), $app->get_slug() )->url()
		) );

		if ( $session instanceof Exception ) {
			\smliser_log_error( sprintf( 'Checkout of tier %d with "%s" failed: %s', $tier->get_id(), $tier->get_provider_id(), $session->get_error_message() ) );

			return [ smliser__( 'The checkout could not be started. Try again in a moment.' ), 502 ];
		}

		return $session;
	}

}
