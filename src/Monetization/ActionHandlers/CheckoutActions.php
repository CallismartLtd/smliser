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
use SmartLicenseServer\Exceptions\DatabaseException;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\Monetization;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseDeletion;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\CheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\InlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\RecoverableHostedCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\RecoverableInlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\LocalProvider;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\PurchaseRequestService;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;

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
		private PurchaseLedger $purchases,
		private CSRF $csrf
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
	 * Persist inline-checkout buyer details before the payment provider opens.
	 * Guest checkouts are authorized by the browser binding recorded at start.
	 */
	public function save_buyer_details( Request $request ) : Response {
		$tier_id = (int) $request->route_param( 'tier_id', 0 );
		$checkout_id = $request->json( 'checkout_id' );
		$name = $request->json( 'licensee_name' );
		$email = $request->json( 'licensee_email' );
		$failure = smliser__( 'The checkout details could not be saved. Please try again.' );

		if ( ! is_string( $checkout_id ) || 1 !== preg_match( '/^[a-f0-9]{32}$/', $checkout_id )
			|| ! is_string( $name ) || ! is_string( $email ) ) {
			return Response::json( [ 'success' => false, 'message' => $failure ], 400 );
		}

		$name = trim( $name );
		$email = trim( $email );
		if ( '' === $name || strlen( $name ) > 191 || strlen( $email ) > 254
			|| false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return Response::json( [ 'success' => false, 'message' => $failure ], 422 );
		}

		try {
			$purchase = Purchase::get_by_checkout_id( $checkout_id );
			$tier = PricingTier::get_by_id( $tier_id );
			$provider = $purchase ? $this->providers->get_provider( $purchase->get_provider_id() ) : null;
			if ( ! $purchase || $purchase->get_tier_id() !== $tier_id
				|| ! $tier || $purchase->get_provider_id() !== $tier->get_provider_id()
				|| 'provider' !== $purchase->get_purchase_method()
				|| ! $provider instanceof InlineCheckoutProviderInterface ) {
				return Response::json( [ 'success' => false, 'message' => $failure ], 404 );
			}

			$browser_hash = hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );
			$principal = $this->guard->get_principal();
			$user = $principal?->get_actor();
			if ( $purchase->get_user_id() > 0 ) {
				if ( ! $user instanceof User || $user->get_id() !== $purchase->get_user_id()
					|| 0 !== strcasecmp( $purchase->get_buyer_email(), $email ) ) {
					return Response::json( [ 'success' => false, 'message' => $failure ], 404 );
				}
			} elseif ( ! $purchase->is_bound_to_browser( $browser_hash ) ) {
				return Response::json( [ 'success' => false, 'message' => $failure ], 404 );
			}

			$updated = $this->purchases->update_buyer_details( $purchase, $browser_hash, $name, $email );
			if ( $updated instanceof Exception ) {
				return Response::json( [ 'success' => false, 'message' => $failure ], $this->provider_error_status( $updated, 500 ) );
			}
		} catch ( \Throwable $e ) {
			return Response::json( [ 'success' => false, 'message' => $failure ], 500 );
		}

		return Response::json( [ 'success' => true ] );
	}

	/**
	 * Start the checkout of the tier in the URL.
	 *
	 * @param Request $request
	 * @return CheckoutSession|View|array{message: string, status: int, data?: array<string, mixed>} The session/page, or why there is none.
	 */
	public function begin( Request $request ) : CheckoutSession|View|array {
		$tier_id = (int) $request->route_param( 'tier_id', 0 );
		$tier = PricingTier::get_by_id( $tier_id );

		if ( null === $tier ) {
			return $this->unavailable_hosted_recovery( $request, $tier_id ) ?? $this->unavailable_manual_recovery( $tier_id ) ?? $this->failure( smliser__( 'This product is not sold here.' ), 404 );
		}

		if ( ! $tier->is_active() ) {
			$app = Monetization::get_by_id( $tier->get_monetization_id() )?->get_app();
			return $this->unavailable_hosted_recovery( $request, $tier_id, $app instanceof AbstractHostedApp ? $app : null ) ?? $this->unavailable_manual_recovery( $tier_id ) ?? $this->failure( smliser__( 'This option is no longer sold.' ), 410 );
		}

		$monetization = Monetization::get_by_id( $tier->get_monetization_id() );
		$app          = $monetization?->get_app();

		if ( ! $monetization || ! $monetization->is_enabled() || ! ( $app instanceof AbstractHostedApp ) || ! $app->is_active() ) {
			return $this->unavailable_hosted_recovery( $request, $tier_id, $app instanceof AbstractHostedApp ? $app : null ) ?? $this->unavailable_manual_recovery( $tier_id ) ?? $this->failure( smliser__( 'This product is not for sale at the moment.' ), 410 );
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
			'downloads_url'  => $this->urlmanager->downloads_url( $app->get_type() )->append_path( $app->get_slug() )->url(),
		];

		$provider = $this->providers->get_provider( $tier->get_provider_id() );

		if ( $provider instanceof LocalProvider ) {
			$browser_hash = $user ? '' : hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );
			try {
				$unresolved = $user
					? Purchase::unresolved_for_user( $tier->get_id(), $user->get_id(), $user->is_email_verified() ? $user->get_email() : '' )
					: Purchase::unresolved_for_browser( $tier->get_id(), $browser_hash );
				$blocked = null !== $unresolved || PurchaseDeletion::buyer_retry_blocked( $tier->get_id(), $user?->get_id() ?? 0, $user?->is_email_verified() ? $user->get_email() : '', $browser_hash );
				$manual = $user ? null : Purchase::latest_manual_for_browser( $tier->get_id(), $browser_hash );
				if ( $blocked && null === $manual ) {
					return $this->failure( smliser__( 'An earlier purchase for this option is unresolved. Contact the seller before trying to pay again.' ), 409, $data );
				}
			} catch ( DatabaseException $e ) {
				return $this->failure( smliser__( 'The checkout could not be started. Please contact us for help.' ), 500, $data );
			}
			$offer                 = $provider->get_offer( $tier );
			$data['price']         = (string) ( $offer['price'] ?? '' );
			$data['provider_name'] = $provider::get_name();
			$data['manual_payment'] = true;
			if ( null !== $manual ) {
				$data['manual_recovery'] = $this->manual_recovery_data( $manual, $tier->get_id() );
				$data['manual_recovery_blocked'] = $blocked;
			}
			$data['instructions']  = $provider->get_payment_instructions( $tier );
			$data['action']        = $provider->get_checkout_submit_url( $tier )->url();
			$data['accept']        = implode( ',', array_keys( PurchaseRequestService::RECEIPT_TYPES ) );
			$data['max_bytes']     = PurchaseRequestService::MAX_RECEIPT_BYTES;

			if ( $blocked ) {
				return $this->checkout_view( $data )->set_status_code( 409 )
					->add_script( View::FORMS_SCRIPT )
					->add_script( 'modal' )
					->add_style( 'modal' );
			}
			return $this->checkout_view( $data )
				->add_script( View::FORMS_SCRIPT )
				->add_script( View::UPLOADER_ASSET )
				->add_style( View::UPLOADER_ASSET )
				->add_script( 'modal' )
				->add_style( 'modal' )
				->add_script( 'checkout-result', $this->urlmanager->assets_url( 'js/checkout-result.js' ), [ 'modal' ] )
				->add_script( 'manual-checkout-result', $this->urlmanager->assets_url( 'js/manual-checkout-result.js' ), [ 'checkout-result', View::FORMS_SCRIPT ] );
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
		$browser_hash = $user ? '' : hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );

		if ( Request::POST !== $request->method() ) {
			try {
				$unresolved = $user
					? Purchase::unresolved_for_user( $tier->get_id(), $user->get_id(), $user->is_email_verified() ? $user->get_email() : '' )
					: Purchase::unresolved_for_browser( $tier->get_id(), $browser_hash );
				$blocked = null !== $unresolved || PurchaseDeletion::buyer_retry_blocked( $tier->get_id(), $user?->get_id() ?? 0, $user?->is_email_verified() ? $user->get_email() : '', $browser_hash );
			} catch ( DatabaseException $e ) {
				return $this->failure( smliser__( 'The checkout could not be started. Please contact us for help.' ), 500, $data );
			}

			$data['start_url'] = $this->urlmanager->url( sprintf( '%s/%d/start', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $tier->get_id() ) )->url();
			$data['start_token'] = $this->csrf->token();
			$data['recovery_tier'] = $tier->get_id();
			$data['checkout_blocked'] = $blocked;
			$data['collect_hosted_buyer'] = ! $user && ! $provider instanceof InlineCheckoutProviderInterface;
			if ( $provider instanceof RecoverableHostedCheckoutProviderInterface && ! $provider instanceof InlineCheckoutProviderInterface ) {
				$checkout_id = $request->query( 'checkout_id' );
				try {
					$recovery = is_string( $checkout_id ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $checkout_id )
						? Purchase::get_by_checkout_id( $checkout_id )
						: ( $unresolved ?? Purchase::latest_completed_provider_for_browser( $tier->get_id(), $tier->get_provider_id(), hash( 'sha256', $this->csrf->token( 'checkout-browser' ) ) ) );
					if ( $recovery && $recovery->get_tier_id() === $tier->get_id()
						&& $recovery->get_provider_id() === $tier->get_provider_id()
						&& 'provider' === $recovery->get_purchase_method()
						&& ( $user ? $recovery->belongs_to_buyer( $user ) : $recovery->is_bound_to_browser( hash( 'sha256', $this->csrf->token( 'checkout-browser' ) ) ) ) ) {
						$data['hosted_checkout_id'] = $recovery->get_checkout_id();
						$data['hosted_verify_url'] = $this->urlmanager->url( sprintf( '%s/%d/verify', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $tier->get_id() ) )->url();
						$data['hosted_auto_verify'] = is_string( $checkout_id ) && $checkout_id === $recovery->get_checkout_id();
						$data['checkout_blocked'] = $blocked || $data['hosted_auto_verify'];
					}
				} catch ( DatabaseException $e ) {
					return $this->failure( smliser__( 'The checkout could not be started. Please contact us for help.' ), 500, $data );
				}
			}
			if ( $provider instanceof RecoverableInlineCheckoutProviderInterface ) {
				try {
					$requested_id = $request->query( 'checkout_id' );
					$recovery = is_string( $requested_id ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $requested_id )
						? Purchase::get_by_checkout_id( $requested_id ) : $unresolved;
					if ( $recovery && $recovery->get_tier_id() === $tier->get_id()
						&& $recovery->get_provider_id() === $tier->get_provider_id()
						&& 'provider' === $recovery->get_purchase_method()
						&& '' !== $recovery->get_provider_reference()
						&& ( $user ? $recovery->belongs_to_buyer( $user ) : $recovery->is_bound_to_browser( hash( 'sha256', $this->csrf->token( 'checkout-browser' ) ) ) ) ) {
						$recovery_data = $provider->checkout_recovery( $recovery );
						$data['hosted_checkout_id'] = $recovery->get_checkout_id();
						$data['hosted_verify_url'] = $recovery_data['url'];
						$data['hosted_verify_payload'] = $recovery_data['payload'];
						$data['hosted_auto_verify'] = is_string( $requested_id ) && $requested_id === $recovery->get_checkout_id();
						$data['checkout_blocked'] = true;
					}
				} catch ( DatabaseException $e ) {
					return $this->failure( smliser__( 'The checkout could not be started. Please contact us for help.' ), 500, $data );
				}
			}

			return $this->checkout_view( $data )
				->add_script( 'modal' )
				->add_style( 'modal' )
				->add_script( 'checkout-result', $this->urlmanager->assets_url( 'js/checkout-result.js' ), [ 'modal' ] )
				->add_script( 'checkout-recovery', $this->urlmanager->assets_url( 'js/checkout-recovery.js' ), [ 'checkout-result' ] );
		}

		if ( ! $user && ! $provider instanceof InlineCheckoutProviderInterface ) {
			$name = $request->post( 'buyer_name' );
			$email = $request->post( 'buyer_email' );
			if ( ! is_string( $name ) || ! is_string( $email )
				|| '' === trim( $name ) || strlen( trim( $name ) ) > 191
				|| strlen( trim( $email ) ) > 254 || false === filter_var( trim( $email ), FILTER_VALIDATE_EMAIL ) ) {
				return $this->failure( smliser__( 'The checkout details could not be saved. Please try again.' ), 422, $data );
			}
			$data['buyer_name'] = trim( $name );
			$data['buyer_email'] = trim( $email );
		}

		$checkout_id = bin2hex( random_bytes( 16 ) );
		$recoverable_hosted = $provider instanceof RecoverableHostedCheckoutProviderInterface && ! $provider instanceof InlineCheckoutProviderInterface;
		$expected_payment = null;
		if ( $recoverable_hosted ) {
			$expected_payment = $provider->expected_hosted_payment( $tier );
			if ( $expected_payment instanceof Exception || ! is_array( $expected_payment )
				|| ! is_int( $expected_payment['amount_minor'] ?? null ) || $expected_payment['amount_minor'] < 0
				|| ! is_string( $expected_payment['currency'] ?? null ) || 1 !== preg_match( '/^[A-Z]{3}$/', $expected_payment['currency'] ) ) {
				return $this->failure( smliser__( 'The checkout could not be started. Please contact us for help.' ), 503, $data );
			}
		}
		$return_url = $recoverable_hosted
			? $this->urlmanager->url( sprintf( '%s/%d', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $tier->get_id() ) )->add_query_param( 'checkout_id', $checkout_id )->url()
			: '';
		$checkout_request = new CheckoutRequest(
			$tier,
			$app,
			$tier->get_provider_id(),
			$data['buyer_email'],
			$data['buyer_name'],
			$recoverable_hosted ? $return_url : $this->urlmanager->client_dashboard_url( 'licenses' )->url(),
			$recoverable_hosted ? $return_url : $this->urlmanager->app_repository_url( $app->get_type(), $app->get_slug() )->url(),
			$checkout_id,
			$user?->get_id() ?? 0,
			$data['price'],
			(bool) $user?->is_email_verified(),
			$browser_hash
		);

		$purchase = $this->purchases->start_checkout( $checkout_request );

		if ( $purchase instanceof Exception ) {
			\smliser_log_error( sprintf( 'Could not record checkout of tier %d with "%s": %s', $tier->get_id(), $tier->get_provider_id(), $purchase->get_error_message() ) );

			return $this->failure( $purchase->get_error_message(), $this->provider_error_status( $purchase, 500 ), $data );
		}
		if ( $recoverable_hosted ) {
			try {
				Purchase::transactional( function () use ( $purchase, $expected_payment, $user ) : void {
					$current = Purchase::get_by_id_for_update( $purchase->get_id() );
					if ( ! $current || $current->get_checkout_id() !== $purchase->get_checkout_id() ) {
						throw new \RuntimeException( 'The checkout was removed.' );
					}
					PurchaseEvent::record( $current, 'hosted_checkout_expected_payment', body: $expected_payment['amount_minor'] . '|' . $expected_payment['currency'] );
					if ( $user ) {
						PurchaseEvent::record( $current, 'checkout_browser_binding', body: hash( 'sha256', $this->csrf->token( 'checkout-browser' ) ) );
					}
				} );
			} catch ( \Throwable $e ) {
				return $this->failure( smliser__( 'The checkout could not be recorded.' ), 500, $data );
			}
		}

		if ( $provider instanceof InlineCheckoutProviderInterface ) {
			$view  = $this->checkout_view( $data )
				->add_script( 'modal' )
				->add_style( 'modal' )
				->add_script( 'checkout-result', $this->urlmanager->assets_url( 'js/checkout-result.js' ), [ 'modal' ] );
			$error = $provider->prepare_inline_checkout( $checkout_request, $view );

			if ( $error instanceof Exception ) {
				\smliser_log_error( sprintf( 'Checkout of tier %d with "%s" failed: %s', $tier->get_id(), $tier->get_provider_id(), $error->get_error_message() ) );
				$recorded = $this->purchases->update_checkout( $purchase, Purchase::STATUS_PROCESSING, 'checkout_initialization_uncertain' );

				if ( $recorded instanceof Exception ) {
					\smliser_log_error( sprintf( 'Could not record failed checkout %s: %s', $checkout_request->checkout_id, $recorded->get_error_message() ) );
				}

				return $this->failure(
					smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ),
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
					smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ),
					500,
					$data
				);
			}

			return $view;
		}

		$session = $provider->create_checkout( $checkout_request );

		if ( $session instanceof Exception ) {
			\smliser_log_error( sprintf( 'Checkout of tier %d with "%s" failed: %s', $tier->get_id(), $tier->get_provider_id(), $session->get_error_message() ) );
			$recorded = $this->purchases->update_checkout( $purchase, Purchase::STATUS_PROCESSING, 'checkout_initialization_uncertain' );

			if ( $recorded instanceof Exception ) {
				\smliser_log_error( sprintf( 'Could not record failed checkout %s: %s', $checkout_request->checkout_id, $recorded->get_error_message() ) );
			}
			return $this->failure(
				smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ),
				$this->provider_error_status( $session, 502 ),
				$data
			);
		}

		if ( $recoverable_hosted && '' === $session->reference ) {
			$this->purchases->update_checkout( $purchase, Purchase::STATUS_PROCESSING, 'checkout_initialization_uncertain' );
			return $this->failure( smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ), 502, $data );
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
				smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ),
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
			->set_header( 'Cache-Control', 'no-store' )
			->set_header( 'Referrer-Policy', 'no-referrer' );
	}

	/**
	 * Allow an existing checkout to be verified even after it stops being sold.
	 */
	private function unavailable_hosted_recovery( Request $request, int $tier_id, ?AbstractHostedApp $app = null ) : ?View {
		if ( Request::GET !== $request->method() || $tier_id <= 0 ) {
			return null;
		}
		try {
			$user = $this->guard->get_principal()?->get_actor();
			$user = $user instanceof User ? $user : null;
			$hash = hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );
			$id = $request->query( 'checkout_id' );
			$purchase = is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $id )
				? Purchase::get_by_checkout_id( $id )
				: ( $user ? Purchase::unresolved_for_user( $tier_id, $user->get_id(), $user->is_email_verified() ? $user->get_email() : '' ) : Purchase::unresolved_for_browser( $tier_id, $hash ) );
			$purchase ??= Purchase::latest_completed_provider_for_browser( $tier_id, '', $hash );
			if ( ! $purchase || $purchase->get_tier_id() !== $tier_id || 'provider' !== $purchase->get_purchase_method()
				|| ! ( $user ? $purchase->belongs_to_buyer( $user ) : $purchase->is_bound_to_browser( $hash ) ) ) {
				return null;
			}
			$provider = $this->providers->get_provider( $purchase->get_provider_id() );
			$inline = $provider instanceof RecoverableInlineCheckoutProviderInterface;
			if ( ! $inline && ( ! $provider instanceof RecoverableHostedCheckoutProviderInterface || $provider instanceof InlineCheckoutProviderInterface ) ) {
				return null;
			}
			$path = sprintf( '%s/%d', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $tier_id );
			$recovery_data = $inline ? $provider->checkout_recovery( $purchase ) : null;
			return $this->checkout_view( [
				'unavailable' => '',
				'app_name' => $purchase->get_app_name(),
				'tier_name' => $purchase->get_tier_name(),
				'term' => '',
				'max_sites' => 0,
				'features' => [],
				'price' => $purchase->get_price(),
				'provider_name' => $provider::get_name(),
				'start_url' => $this->urlmanager->url( $path . '/start' )->url(),
				'start_token' => $this->csrf->token(),
				'recovery_tier' => $tier_id,
				'checkout_blocked' => true,
				'hosted_checkout_id' => $purchase->get_checkout_id(),
				'hosted_verify_url' => $inline ? $recovery_data['url'] : $this->urlmanager->url( $path . '/verify' )->url(),
				'hosted_verify_payload' => $inline ? $recovery_data['payload'] : [],
				'hosted_auto_verify' => is_string( $id ) && $id === $purchase->get_checkout_id(),
				'downloads_url' => $app
					? $this->urlmanager->downloads_url( $app->get_type() )->append_path( $app->get_slug() )->url()
					: $this->urlmanager->repository_url()->url(),
			] )->add_script( 'modal' )->add_style( 'modal' )
				->add_script( 'checkout-result', $this->urlmanager->assets_url( 'js/checkout-result.js' ), [ 'modal' ] )
				->add_script( 'checkout-recovery', $this->urlmanager->assets_url( 'js/checkout-recovery.js' ), [ 'checkout-result' ] );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Keep withdrawal available after the product or tier stops being sold.
	 */
	private function unavailable_manual_recovery( int $tier_id ) : ?View {
		if ( $tier_id <= 0 || $this->guard->has_principal() ) {
			return null;
		}
		try {
			$manual = Purchase::latest_manual_for_browser( $tier_id, hash( 'sha256', $this->csrf->token( 'checkout-browser' ) ) );
		} catch ( DatabaseException $e ) {
			return null;
		}
		if ( null === $manual || ! in_array( $manual->get_status(), [ Purchase::STATUS_PENDING, Purchase::STATUS_CANCELLED, Purchase::STATUS_REJECTED ], true ) ) {
			return null;
		}
		return $this->checkout_view( [
			'unavailable' => '',
			'app_name' => $manual->get_app_name(),
			'tier_name' => $manual->get_tier_name(),
			'provider_name' => '',
			'manual_recovery_only' => true,
			'manual_recovery' => $this->manual_recovery_data( $manual, $tier_id ),
			'manual_recovery_blocked' => Purchase::STATUS_CANCELLED !== $manual->get_status(),
		] )->set_status_code( 409 )
			->add_script( View::FORMS_SCRIPT )
			->add_script( 'modal' )
			->add_style( 'modal' );
	}

	/**
	 * @return array{id:int,status:string,withdraw_url:string,withdraw_token:string}
	 */
	private function manual_recovery_data( Purchase $manual, int $tier_id ) : array {
		return [
			'id' => $manual->get_id(),
			'status' => Purchase::STATUS_CANCELLED === $manual->get_status()
				? smliser__( 'Request withdrawn' )
				: Purchase::status_label( $manual->get_status(), 'manual' ),
			'withdraw_url' => $manual->is_pending()
				? $this->urlmanager->url( sprintf( '%s/%d/withdraw', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $tier_id ) )->url()
				: '',
			'withdraw_token' => $manual->is_pending() ? $this->csrf->token() : '',
		];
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
