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
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\CheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\InlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\LocalProvider;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;

/**
 * GET /checkout/{tier_id}: start the checkout of a tier's provider.
 *
 * The tier must be active and its app on sale and active. A signed-in buyer's
 * email and name are passed to the provider. Each provider checkout gets a
 * core-generated ID and a purchase-ledger record before it is initialized.
 *
 * The route redirects to hosted checkouts or renders the shared checkout
 * page for inline and manual-payment providers.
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
		private Guard $guard,
		private PurchaseLedger $purchases
	) {}

	/**
	 * Route attribute holding the themed checkout error.
	 */
	private const ERROR_ATTRIBUTE = '_smliser_checkout_error';

	/**
	 * Middleware of GET /checkout/{tier_id}: start the provider's checkout.
	 *
	 * @param Request  $request
	 * @param callable $next    The page, which shows why the checkout could not start.
	 * @return mixed A redirect, the themed checkout page, or the unavailable page.
	 */
	public function redirect( Request $request, callable $next ) : mixed {
		$checkout = $this->begin( $request );

		if ( $checkout instanceof View ) {
			return $checkout;
		}

		if ( $checkout instanceof CheckoutSession ) {
			return Response::redirect( $checkout->url, 303 )->set_header( 'Cache-Control', 'no-store' );
		}

		$request->set( self::ERROR_ATTRIBUTE, $checkout );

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
		$error = is_array( $error )
			? $error
			: [
				'message' => smliser__( 'This product is not sold here.' ),
				'status'  => 404,
				'data'    => [],
			];
		$data  = is_array( $error['data'] ?? null ) ? $error['data'] : [];

		return View::make(
			'checkout',
			[
				'unavailable'  => (string) ( $error['message'] ?? smliser__( 'This product is not sold here.' ) ),
				'app_name'     => (string) ( $data['app_name'] ?? '' ),
				'tier_name'    => (string) ( $data['tier_name'] ?? '' ),
				'term'         => (string) ( $data['term'] ?? '' ),
				'max_sites'    => (int) ( $data['max_sites'] ?? 0 ),
				'features'     => is_array( $data['features'] ?? null ) ? $data['features'] : [],
				'price'        => (string) ( $data['price'] ?? '' ),
				'buyer_name'   => (string) ( $data['buyer_name'] ?? '' ),
				'buyer_email'  => (string) ( $data['buyer_email'] ?? '' ),
				'provider_name' => (string) ( $data['provider_name'] ?? '' ),
			],
			(int) ( $error['status'] ?? 404 )
		)
			->set_title( smliser__( 'Payment' ) )
			->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * Start the checkout of the tier in the URL.
	 *
	 * @param Request $request
	 * @return CheckoutSession|View|array{message: string, status: int, data?: array<string, mixed>} The session/page, or why there is none.
	 */
	public function begin( Request $request ) : CheckoutSession|View|array {
		$tier = PricingTier::get_by_id( (int) $request->route_param( 'tier_id', 0 ) );

		if ( null === $tier ) {
			return $this->failure( smliser__( 'This product is not sold here.' ), 404 );
		}

		if ( ! $tier->is_active() ) {
			return $this->failure( smliser__( 'This option is no longer sold.' ), 410 );
		}

		$monetization = Monetization::get_by_id( $tier->get_monetization_id() );
		$app          = $monetization?->get_app();

		if ( ! $monetization || ! $monetization->is_enabled() || ! ( $app instanceof AbstractHostedApp ) || ! $app->is_active() ) {
			return $this->failure( smliser__( 'This product is not for sale at the moment.' ), 410 );
		}

		$user = $this->guard->get_principal()?->get_actor();
		$user = $user instanceof User ? $user : null;

		$data = [
			'unavailable'   => '',
			'app_name'      => $app->get_name(),
			'tier_name'     => $tier->get_name(),
			'term'          => $tier->get_term_label(),
			'max_sites'     => $tier->get_max_sites(),
			'features'      => $tier->get_features(),
			'price'         => '',
			'buyer_name'    => (string) $user?->get_display_name(),
			'buyer_email'   => (string) $user?->get_email(),
			'provider_name' => '',
			'provider_fields' => [],
			'manual_payment' => false,
			'instructions'   => '',
			'action'         => '',
			'accept'         => '',
			'max_bytes'      => 0,
		];

		$provider = $this->providers->get_provider( $tier->get_provider_id() );

		if ( $provider instanceof LocalProvider ) {
			$offer                 = $provider->get_offer( $tier );
			$data['price']         = (string) ( $offer['price'] ?? '' );
			$data['provider_name'] = $provider::get_name();
			$data['manual_payment'] = true;
			$data['instructions']  = $provider->get_payment_instructions( $tier );
			$data['action']        = $provider->get_checkout_submit_url( $tier )->url();
			$data['accept']        = implode( ',', array_keys( PurchaseRequestService::RECEIPT_TYPES ) );
			$data['max_bytes']     = PurchaseRequestService::MAX_RECEIPT_BYTES;

			return $this->checkout_view( $data )
				->add_script( View::FORMS_SCRIPT )
				->add_script( View::UPLOADER_ASSET )
				->add_style( View::UPLOADER_ASSET );
		}

		if ( ! $provider instanceof CheckoutProviderInterface ) {
			return $this->failure(
				smliser__( 'The checkout could not be started. Please contact us for help.' ),
				503,
				$data
			);
		}

		$offer                = $provider->get_offer( $tier );
		$data['price']        = (string) ( $offer['price'] ?? '' );
		$data['provider_name'] = $provider::get_name();

		$checkout_request = new CheckoutRequest(
			$tier,
			$app,
			$tier->get_provider_id(),
			$data['buyer_email'],
			$data['buyer_name'],
			$this->urlmanager->client_dashboard_url( 'licenses' )->url(),
			$this->urlmanager->app_repository_url( $app->get_type(), $app->get_slug() )->url(),
			bin2hex( random_bytes( 16 ) ),
			$user?->get_id() ?? 0,
			$data['price']
		);

		$purchase = $this->purchases->start_checkout( $checkout_request );

		if ( $purchase instanceof Exception ) {
			\smliser_log_error( sprintf( 'Could not record checkout of tier %d with "%s": %s', $tier->get_id(), $tier->get_provider_id(), $purchase->get_error_message() ) );

			return $this->failure(
				smliser__( 'The checkout could not be started. Please contact us for help.' ),
				500,
				$data
			);
		}

		if ( $provider instanceof InlineCheckoutProviderInterface ) {
			$view  = $this->checkout_view( $data );
			$error = $provider->prepare_inline_checkout( $checkout_request, $view );

			if ( $error instanceof Exception ) {
				\smliser_log_error( sprintf( 'Checkout of tier %d with "%s" failed: %s', $tier->get_id(), $tier->get_provider_id(), $error->get_error_message() ) );
				$recorded = $this->purchases->update_checkout( $purchase, Purchase::STATUS_FAILED, 'checkout_initialization_failed' );

				if ( $recorded instanceof Exception ) {
					\smliser_log_error( sprintf( 'Could not record failed checkout %s: %s', $checkout_request->checkout_id, $recorded->get_error_message() ) );
				}

				return $this->failure(
					smliser__( 'The checkout could not be started. Please contact us for help.' ),
					$this->provider_error_status( $error, 503 ),
					$data
				);
			}

			$provider_reference = $view->get( 'provider_reference', '' );
			$updated = $this->purchases->update_checkout(
				$purchase,
				Purchase::STATUS_PENDING,
				'inline_checkout_ready',
				is_string( $provider_reference ) ? $provider_reference : ''
			);

			if ( $updated instanceof Exception ) {
				\smliser_log_error( sprintf( 'Could not update checkout %s before rendering payment: %s', $checkout_request->checkout_id, $updated->get_error_message() ) );

				return $this->failure(
					smliser__( 'The checkout could not be started. Please contact us for help.' ),
					500,
					$data
				);
			}

			return $view;
		}

		$session = $provider->create_checkout( $checkout_request );

		if ( $session instanceof Exception ) {
			\smliser_log_error( sprintf( 'Checkout of tier %d with "%s" failed: %s', $tier->get_id(), $tier->get_provider_id(), $session->get_error_message() ) );
			$recorded = $this->purchases->update_checkout( $purchase, Purchase::STATUS_FAILED, 'checkout_initialization_failed' );

			if ( $recorded instanceof Exception ) {
				\smliser_log_error( sprintf( 'Could not record failed checkout %s: %s', $checkout_request->checkout_id, $recorded->get_error_message() ) );
			}

			return $this->failure(
				smliser__( 'The checkout could not be started. Please contact us for help.' ),
				$this->provider_error_status( $session, 502 ),
				$data
			);
		}

		$updated = $this->purchases->update_checkout(
			$purchase,
			Purchase::STATUS_PENDING,
			'hosted_checkout_ready',
			$session->reference
		);

		if ( $updated instanceof Exception ) {
			\smliser_log_error( sprintf( 'Could not update checkout %s after provider initialization: %s', $checkout_request->checkout_id, $updated->get_error_message() ) );

			return $this->failure(
				smliser__( 'The checkout could not be started. Please contact us for help.' ),
				500,
				$data
			);
		}

		return $session;
	}

	/**
	 * Build the base page the active theme renders for an inline provider.
	 *
	 * @param array<string, mixed> $data
	 * @return View
	 */
	private function checkout_view( array $data ) : View {
		return View::make( 'checkout', $data )
			->set_title( smliser__( 'Payment' ) )
			->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * An error to show through the themed checkout page.
	 *
	 * @param string               $message
	 * @param int                  $status
	 * @param array<string, mixed> $data
	 * @return array{message: string, status: int, data: array<string, mixed>}
	 */
	private function failure( string $message, int $status, array $data = [] ) : array {
		return [ 'message' => $message, 'status' => $status, 'data' => $data ];
	}

	/**
	 * Use a provider's HTTP status only when it is a valid error status.
	 *
	 * @param Exception $error
	 * @param int       $default
	 * @return int
	 */
	private function provider_error_status( Exception $error, int $default ) : int {
		$status = filter_var( $error->get_error_data()['status'] ?? null, FILTER_VALIDATE_INT );

		return is_int( $status ) && 400 <= $status && 599 >= $status ? $status : $default;
	}

}
