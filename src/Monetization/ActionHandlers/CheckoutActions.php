<?php
/**
 * Checkout actions class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\ActionHandlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\ActionHandlers;

use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\ManualPaymentProvider;
use SmartLicenseServer\Monetization\Providers\ClientSecretProviderInterface;
use SmartLicenseServer\Monetization\ProviderAppSettings;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\PurchaseEvent;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\Receipts;
use SmartLicenseServer\Monetization\Sales\SalesService;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\CSRF\CSRF;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * The checkout: the pages buyers see and the actions they take.
 *
 * Pages (themed, template "checkout"):
 *   GET  /checkout/{tier_id}                         The tier, its price and the ways to pay.
 *   GET  /checkout/purchase/{checkout_id}            One purchase: its status and what to do next.
 *
 * Actions (POST, CSRF, JSON):
 *   /checkout/{tier_id}/start                        Start a checkout with a provider.
 *   /checkout/{tier_id}/claim                        Get a free tier's license.
 *   /checkout/purchase/{checkout_id}/pay             Continue paying a started purchase.
 *   /checkout/purchase/{checkout_id}/verify          Ask the provider about the payment.
 *   /checkout/purchase/{checkout_id}/receipt         Send a manual payment's receipt.
 *   /checkout/purchase/{checkout_id}/cancel          Give up an unpaid purchase.
 *   /checkout/purchase/{checkout_id}/abandon         Record that the buyer closed the payment widget.
 *   /checkout/purchase/{checkout_id}/payment-secret  The embedded widget's on-demand client secret.
 *
 * A purchase is shown only to its buyer: the signed-in user who started it
 * (or whose verified email matches it), or the browser that started it for
 * a guest. Anyone else gets 404.
 */
class CheckoutActions {

	public function __construct(
		private SalesService $sales,
		private SalesUrls $sales_urls,
		private MonetizationRegistry $providers,
		private LicenseDelivery $delivery,
		private URLManager $urlmanager,
		private Guard $guard,
		private CSRF $csrf,
		private Settings $settings
	) {}

	/*
	|------- 
	| PAGES
	|-------
	*/

	/**
	 * GET /checkout/{tier_id}
	 *
	 * @param Request $request
	 * @return View
	 */
	public function checkout_page( Request $request ) : View {
		$sellable = $this->sales->get_sellable_tier( (int) $request->route_param( 'tier_id', 0 ) );

		if ( $sellable instanceof Exception ) {
			return $this->unavailable( $sellable );
		}

		$tier    = $sellable['tier'];
		$app     = $sellable['app'];
		$user    = $this->user();
		$options = $this->sales->get_payment_options( $tier );
		$renew   = $this->renewable_license( (int) $request->query( 'renew', 0 ), $tier, $user );

		// Guest checkout can be disabled by an administrator. When it is,
		// buyers must be signed in before purchasing a license.
		if ( null === $user && $this->is_guest_checkout_disabled() ) {
			return View::make( 'checkout', [
				'view'       => 'unavailable',
				'message'    => smliser__( 'Please sign in before purchasing a license.' ),
				'login_url'  => $this->urlmanager->login_url()
					->add_query_param( 'redirect_url', \smliser_get_current_url()->url() )->url(),
			], 403 )
				->set_title( smliser__( 'Not available' ) )
				->set_header( 'Cache-Control', 'no-store' );
		}

		if ( ! $tier->is_free() && [] === $options['onsite'] && [] === $options['remote'] ) {
			return $this->unavailable( new Exception( 'no_options', smliser__( 'This option cannot be bought at the moment.' ), [ 'status' => 410 ] ) );
		}

		return $this->page( [
			'view'          => 'checkout',
			'app_name'      => $app->get_name(),
			'tier'          => $this->tier_summary( $tier ),
			'free'          => $tier->is_free(),
			'onsite'        => $options['onsite'],
			'remote'        => $options['remote'],
			'signed_in'     => null !== $user,
			'email_verified' => (bool) $user?->is_email_verified(),
			'buyer_name'    => (string) $user?->get_display_name(),
			'buyer_email'   => (string) $user?->get_email(),
			'renew'         => $renew ? [ 'id' => (int) $renew->get_id(), 'end_date' => $renew->get_end_date() ] : null,
			'start_url'     => $this->urlmanager->url( sprintf( '%s/%d/start', SalesUrls::CHECKOUT_PATH, $tier->get_id() ) )->url(),
			'claim_url'     => $this->urlmanager->url( sprintf( '%s/%d/claim', SalesUrls::CHECKOUT_PATH, $tier->get_id() ) )->url(),
			'login_url'     => $this->urlmanager->login_url()->add_query_param( 'redirect_url', \smliser_get_current_url()->url() )->url(),
			'signup_url'    => $this->urlmanager->login_url( 'signup' )->add_query_param( 'redirect_url', \smliser_get_current_url()->url() )->url(),
			'registration_disabled' => $this->is_registration_disabled(),
			'guest_checkout_disabled' => $this->is_guest_checkout_disabled(),
		] )
			->set_title( sprintf( /* translators: %s: app name. */ smliser__( 'Buy %s' ), $app->get_name() ) );
	}

	/**
	 * GET /checkout/purchase/{checkout_id}
	 *
	 * @param Request $request
	 * @return View
	 */
	public function purchase_page( Request $request ) : View {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->unavailable( new Exception( 'purchase_not_found', smliser__( 'This purchase does not exist, or it was started in another browser. Sign in to see your purchases.' ), [ 'status' => 404 ] ) );
		}

		$data = [
			'view'          => 'purchase',
			'signed_in'     => null !== $this->user(),
			'app_name'      => $purchase->get_app_name(),
			'tier'          => $this->terms_summary( $purchase ),
			'purchase'      => [
				'checkout_id'   => $purchase->get_checkout_id(),
				'status'        => $purchase->get_status(),
				'status_label'  => Purchase::status_label( $purchase->get_status() ),
				'price'         => $purchase->get_price(),
				'provider_name' => $this->provider_name( $purchase->get_provider_id() ),
				'recurring'     => $purchase->is_recurring(),
				'renewal'       => $purchase->get_renews_license_id() > 0,
				'review_note'   => Purchase::STATUS_REJECTED === $purchase->get_status() ? $purchase->get_review_note() : '',
				'awaits_review' => $purchase->awaits_review(),
				'manual'        => ManualPaymentProvider::get_id() === $purchase->get_provider_id(),
				'cancellable'   => Purchase::STATUS_STARTED === $purchase->get_status() || $purchase->awaits_review(),
				'checkable'     => ManualPaymentProvider::get_id() !== $purchase->get_provider_id()
					&& ! in_array( $purchase->get_status(), [ Purchase::STATUS_COMPLETED, Purchase::STATUS_REFUNDED, Purchase::STATUS_CANCELLED ], true ),
			],
			'urls'          => [
				'pay'      => $this->purchase_action_url( $purchase, 'pay' ),
				'verify'   => $this->purchase_action_url( $purchase, 'verify' ),
				'receipt'  => $this->purchase_action_url( $purchase, 'receipt' ),
				'cancel'   => $this->purchase_action_url( $purchase, 'cancel' ),
				'checkout' => $this->urlmanager->url( sprintf( '%s/%d', SalesUrls::CHECKOUT_PATH, $purchase->get_tier_id() ) )->url(),
				'licenses' => $this->urlmanager->client_dashboard_url( 'licenses' )->url(),
			],
			'instructions'  => '',
			'accept'        => implode( ',', array_keys( Receipts::RECEIPT_TYPES ) ),
			'max_bytes'     => Receipts::MAX_RECEIPT_BYTES,
			'delivery'      => null,
			'license_end'   => null,
		];

		if ( $data['purchase']['manual'] && Purchase::STATUS_STARTED === $purchase->get_status() ) {
			$provider = $this->providers->get_provider( ManualPaymentProvider::get_id() );
			$tier     = $purchase->get_tier();
			$offer    = $tier?->get_offer( ManualPaymentProvider::get_id() );
			$settings = $tier ? ProviderAppSettings::for_tier( $tier, ManualPaymentProvider::get_id() ) : [];

			$data['instructions'] = $provider instanceof ManualPaymentProvider ? $provider->instructions( $offer?->get_data() ?? [], $settings ) : '';
		}

		if ( Purchase::STATUS_COMPLETED === $purchase->get_status() ) {
			$license = License::get_by_id( $purchase->get_license_id() ?: $purchase->get_renews_license_id() );

			if ( $license && $purchase->get_license_id() > 0 ) {
				$delivery = $this->delivery->prepare( $license );
				$data['delivery'] = is_array( $delivery ) ? [
					'license_document_url' => $delivery['license_document_url'],
					'app_download_url'     => $delivery['app_download_url'],
					'account_signup_url'   => null === $this->user() && ! $this->is_registration_disabled() ? $delivery['account_signup_url'] : '',
					'expires_at'           => $delivery['expires_at'],
				] : null;
			}

			$data['license_end'] = $license?->get_end_date();
		}

		$view = $this->page( $data )
			->set_title( smliser__( 'Your purchase' ) )
			->set_header( 'Referrer-Policy', 'no-referrer' );

		if ( $data['purchase']['manual'] && Purchase::STATUS_STARTED === $purchase->get_status() ) {
			$view->add_script( View::UPLOADER_ASSET )
				->add_style( View::UPLOADER_ASSET );
		}

		return $view;
	}

	/**
	 * Middleware of GET /purchase/{tier_id}, the old manual-payment URL: send
	 * the browser to the tier's checkout.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function legacy_redirect( Request $request ) : Response {
		return Response::redirect(
			$this->urlmanager->url( sprintf( '%s/%d', SalesUrls::CHECKOUT_PATH, (int) $request->route_param( 'tier_id', 0 ) ) )->url(),
			301
		);
	}

	/*
	|---------
	| ACTIONS
	|---------
	*/

	/**
	 * POST /checkout/{tier_id}/start
	 * Start a checkout with a provider.
	 *
	 * Body: provider_id, currency, buyer_name, buyer_email (guests), renew (a license ID).
	 *
	 * @param Request $request
	 * @return Response {success, purchase_url, step: {type, url?, script_url?, provider?, config?}}
	 */
	public function start( Request $request ) : Response {
		$tier = PricingTier::get_by_id( (int) $request->route_param( 'tier_id', 0 ) );

		if ( null === $tier ) {
			return $this->error( new Exception( 'tier_not_found', smliser__( 'This product is not sold here.' ), [ 'status' => 404 ] ) );
		}

		$user   = $this->user();

		// Guest checkout can be disabled by an administrator. When it is,
		// buyers must be signed in before starting a checkout.
		if ( null === $user && $this->is_guest_checkout_disabled() ) {
			return $this->error( new Exception( 'sign_in_required', smliser__( 'Please sign in before purchasing a license.' ), [ 'status' => 401 ] ) );
		}

		$result = $this->sales->start(
			$tier,
			$this->input_string( $request, 'provider_id' ),
			$this->input_string( $request, 'currency' ),
			$user,
			$this->input_string( $request, 'buyer_name' ),
			$this->input_string( $request, 'buyer_email' ),
			$user ? '' : $this->browser_hash(),
			(int) $this->input_string( $request, 'renew' )
		);

		if ( $result instanceof Exception ) {
			return $this->error( $result );
		}

		return $this->step_response( $result['purchase'], $result['step'] );
	}

	/**
	 * POST /checkout/{tier_id}/claim
	 * Get a free tier's license.
	 *
	 * @param Request $request
	 * @return Response {success, message, redirect}
	 */
	public function claim( Request $request ) : Response {
		$user = $this->user();

		if ( null === $user ) {
			return $this->error( new Exception( 'sign_in_required', smliser__( 'Sign in to get this license.' ), [ 'status' => 401 ] ) );
		}

		$tier    = PricingTier::get_by_id( (int) $request->route_param( 'tier_id', 0 ) );
		$license = null === $tier
			? new Exception( 'tier_not_found', smliser__( 'This product is not sold here.' ), [ 'status' => 404 ] )
			: $this->sales->claim_free( $tier, $user );

		if ( $license instanceof Exception ) {
			return $this->error( $license );
		}

		return Response::json( [
			'success'  => true,
			'message'  => smliser__( 'Your license is ready. It was also sent to your email address.' ),
			'redirect' => $this->urlmanager->client_dashboard_url( 'licenses' )->url(),
		] );
	}

	/**
	 * POST /checkout/purchase/{checkout_id}/pay
	 * Continue paying a started purchase.
	 *
	 * @param Request $request
	 * @return Response Like start().
	 */
	public function pay( Request $request ) : Response {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->not_found();
		}

		$step = $this->sales->pay( $purchase );

		return $step instanceof Exception ? $this->error( $step ) : $this->step_response( $purchase, $step );
	}

	/**
	 * POST /checkout/purchase/{checkout_id}/verify
	 * Ask the provider about the payment.
	 *
	 * Body: hint (an object the provider's widget gave; only used to find the payment).
	 *
	 * @param Request $request
	 * @return Response {success, status, status_label, completed}
	 */
	public function verify( Request $request ) : Response {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->not_found();
		}

		$hint = $request->json( 'hint', [] );
		$hint = is_array( $hint ) ? array_filter( $hint, static fn ( $value, $key ) : bool => is_string( $key ) && strlen( $key ) <= 64 && is_scalar( $value ) && strlen( (string) $value ) <= 255, ARRAY_FILTER_USE_BOTH ) : [];

		$result = $this->sales->verify( $purchase, array_slice( $hint, 0, 10, true ) );

		if ( $result instanceof Exception ) {
			return $this->error( $result );
		}

		return Response::json( [
			'success'      => true,
			'status'       => $result->get_status(),
			'status_label' => Purchase::status_label( $result->get_status() ),
			'completed'    => Purchase::STATUS_COMPLETED === $result->get_status(),
			'message'      => $this->status_message( $result ),
		] )->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * POST /checkout/purchase/{checkout_id}/receipt (multipart)
	 * Send a manual payment's receipt.
	 *
	 * Fields: receipt (file), payment_reference, note.
	 *
	 * @param Request $request
	 * @return Response {success, message, redirect}
	 */
	public function receipt( Request $request ) : Response {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->not_found();
		}

		$result = $this->sales->submit_receipt(
			$purchase,
			$request->get_file( 'receipt' ),
			(string) $request->post( 'payment_reference', '' ),
			(string) $request->post( 'note', '' ),
			$request->ip()
		);

		if ( $result instanceof Exception ) {
			return $this->error( $result );
		}

		return Response::json( [
			'success'  => true,
			'message'  => smliser__( 'Your receipt was sent. We will email you once the payment is reviewed.' ),
			'redirect' => $this->sales_urls->purchase_url( $result )->url(),
		] );
	}

	/**
	 * POST /checkout/purchase/{checkout_id}/cancel
	 * Give up an unpaid purchase.
	 *
	 * @param Request $request
	 * @return Response {success, message, redirect}
	 */
	public function cancel( Request $request ) : Response {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->not_found();
		}

		$result = $this->sales->cancel( $purchase );

		if ( $result instanceof Exception ) {
			return $this->error( $result );
		}

		return Response::json( [
			'success'  => true,
			'message'  => smliser__( 'The purchase was cancelled. This does not cancel or refund any payment you made.' ),
			'redirect' => $this->sales_urls->purchase_url( $result )->url(),
		] );
	}

	/**
	 * POST /checkout/purchase/{checkout_id}/abandon
	 * The buyer closed the payment widget before paying. Records one history
	 * entry without changing the purchase's status; at most one per 10 minutes.
	 *
	 * Body: reason ("dismissed" or "error").
	 *
	 * @param Request $request
	 * @return Response {success}
	 */
	public function abandon( Request $request ) : Response {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->not_found();
		}

		// A decided purchase has nothing to abandon; answer as if it were done.
		if ( ! $purchase->is_open() ) {
			return Response::json( [ 'success' => true ] );
		}

		$reason = $this->input_string( $request, 'reason' );
		$reason = in_array( $reason, [ 'dismissed', 'error' ], true ) ? $reason : 'dismissed';

		// At most one abandonment per purchase per 10 minutes.
		$since = new DateTimeImmutable( '-10 minutes', new DateTimeZone( 'UTC' ) );

		if ( PurchaseEvent::abandoned_since( $purchase->get_id(), $since ) ) {
			return Response::json( [ 'success' => true ] );
		}

		try {
			PurchaseEvent::record( $purchase, PurchaseEvent::PAYMENT_ABANDONED, body: $reason );
		} catch ( \Throwable $e ) {
			// The purchase is unchanged either way; the report is best-effort.
			return Response::json( [ 'success' => true ] );
		}

		return Response::json( [ 'success' => true ] );
	}

	/**
	 * POST /checkout/purchase/{checkout_id}/payment-secret
	 * The client-side secret the provider's embedded widget fetches on demand
	 * (Stripe's embedded Checkout client secret). It is never embedded in a
	 * step or a page; only the buyer's own open purchase can ask for it.
	 *
	 * @param Request $request
	 * @return Response {success, client_secret}
	 */
	public function payment_secret( Request $request ) : Response {
		$purchase = $this->authorized_purchase( $request );

		if ( null === $purchase ) {
			return $this->not_found();
		}

		$provider  = $this->providers->get_onsite_provider( $purchase->get_provider_id() );
		$reference = $purchase->get_provider_reference();

		// Only a provider that can issue a client secret, for its own payment.
		if ( ! $provider instanceof ClientSecretProviderInterface || '' === $reference ) {
			return $this->not_found();
		}

		$secret = $provider->client_secret( $reference );

		if ( $secret instanceof Exception ) {
			return $this->error( $secret );
		}

		return Response::json( [
			'success'       => true,
			'client_secret' => $secret,
		] )->set_header( 'Cache-Control', 'no-store' );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * The purchase in the URL, when the requester is its buyer.
	 *
	 * @param Request $request
	 * @return Purchase|null
	 */
	private function authorized_purchase( Request $request ) : ?Purchase {
		$purchase = Purchase::get_by_checkout_id( (string) $request->route_param( 'checkout_id', '' ) );

		if ( null === $purchase ) {
			return null;
		}

		$user = $this->user();

		if ( $user && $purchase->belongs_to_buyer( $user ) ) {
			return $purchase;
		}

		return $purchase->is_bound_to_browser( $this->browser_hash() ) ? $purchase : null;
	}

	/**
	 * The license the signed-in buyer asked to renew through a tier, if they may.
	 *
	 * @param int         $license_id
	 * @param PricingTier $tier
	 * @param User|null   $user
	 * @return License|null
	 */
	private function renewable_license( int $license_id, PricingTier $tier, ?User $user ) : ?License {
		if ( $license_id <= 0 || null === $user || $tier->is_free() || $tier->is_lifetime() ) {
			return null;
		}

		$license = License::get_by_id( $license_id );

		return $license && (int) $license->get_user_id() === $user->get_id() && $license->get_tier_id() === $tier->get_id() ? $license : null;
	}

	/**
	 * The answer to start() and pay().
	 *
	 * @param Purchase    $purchase
	 * @param PaymentStep $step
	 * @return Response
	 */
	private function step_response( Purchase $purchase, PaymentStep $step ) : Response {
		$data = [ 'type' => $step->type ];

		if ( PaymentStep::REDIRECT === $step->type ) {
			$data['url'] = $step->url;
		} elseif ( PaymentStep::WIDGET === $step->type ) {
			$data['script_url']  = $step->url;
			$data['provider']    = $purchase->get_provider_id();
			$data['config']      = $step->config;
			$data['verify_url']  = $this->purchase_action_url( $purchase, 'verify' );
			$data['pay_url']     = $this->purchase_action_url( $purchase, 'pay' );
			$data['cancel_url']  = $this->purchase_action_url( $purchase, 'cancel' );
			$data['abandon_url'] = $this->purchase_action_url( $purchase, 'abandon' );
		}

		return Response::json( [
			'success'      => true,
			'purchase_url' => $this->sales_urls->purchase_url( $purchase )->url(),
			'step'         => $data,
		] )->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * What the buyer reads about a purchase's status.
	 *
	 * @param Purchase $purchase
	 * @return string
	 */
	private function status_message( Purchase $purchase ) : string {
		return match ( $purchase->get_status() ) {
			Purchase::STATUS_COMPLETED => smliser__( 'Payment confirmed. Your license is ready.' ),
			Purchase::STATUS_PENDING   => smliser__( 'Your payment is still being processed. We will email your license once it is confirmed.' ),
			Purchase::STATUS_FAILED    => smliser__( 'The payment did not go through. You can try again.' ),
			Purchase::STATUS_STARTED   => smliser__( 'No payment was found yet. If you paid, check again in a moment.' ),
			default                    => Purchase::status_label( $purchase->get_status() ),
		};
	}

	/**
	 * The tier as the checkout page shows it.
	 *
	 * @param PricingTier $tier
	 * @return array<string, mixed>
	 */
	private function tier_summary( PricingTier $tier ) : array {
		return [
			'id'        => $tier->get_id(),
			'name'      => $tier->get_name(),
			'term'      => $tier->get_term_label(),
			'max_sites' => $tier->get_max_sites(),
			'features'  => $tier->get_features(),
			'prices'    => array_map( static fn ( $price ) : array => [ 'currency' => $price->currency, 'formatted' => $price->format() ], array_values( $tier->get_prices() ) ),
			'recurring' => $tier->is_recurring(),
			'starts_at' => $tier->get_starts_at(),
		];
	}

	/**
	 * The template a purchase was quoted with, as the purchase page shows it.
	 *
	 * @param Purchase $purchase
	 * @return array<string, mixed>
	 */
	private function terms_summary( Purchase $purchase ) : array {
		$tier  = $purchase->get_tier();
		$terms = $tier ? $tier->with_terms( $purchase->get_terms() ) : null;

		return [
			'id'        => $purchase->get_tier_id(),
			'name'      => $purchase->get_tier_name(),
			'term'      => $terms?->get_term_label() ?? '',
			'max_sites' => $terms?->get_max_sites() ?? 0,
			'features'  => $terms?->get_features() ?? [],
			'prices'    => [],
			'recurring' => $purchase->is_recurring(),
			'starts_at' => $terms?->get_starts_at(),
		];
	}

	/**
	 * @param string $provider_id
	 * @return string
	 */
	private function provider_name( string $provider_id ) : string {
		$provider = $this->providers->get_provider( $provider_id );

		return $provider ? $provider::get_name() : $provider_id;
	}

	/**
	 * @param Purchase $purchase
	 * @param string   $action
	 * @return string
	 */
	private function purchase_action_url( Purchase $purchase, string $action ) : string {
		return $this->sales_urls->purchase_url( $purchase )->append_path( $action )->url();
	}

	/**
	 * A string from the JSON or form body.
	 *
	 * @param Request $request
	 * @param string  $key
	 * @return string
	 */
	private function input_string( Request $request, string $key ) : string {
		$value = $request->isJson() ? $request->json( $key, '' ) : $request->post( $key, '' );

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * The signed-in user, if any.
	 *
	 * @return User|null
	 */
	private function user() : ?User {
		$actor = $this->guard->get_principal()?->get_actor();

		return $actor instanceof User ? $actor : null;
	}

	/**
	 * The guest browser's checkout binding: a hash of its own CSRF token.
	 *
	 * @return string
	 */
	private function browser_hash() : string {
		return hash( 'sha256', $this->csrf->token( 'checkout-browser' ) );
	}

	/**
	 * Whether guest checkout is disabled by an administrator.
	 *
	 * @return bool
	 */
	private function is_guest_checkout_disabled() : bool {
		return in_array(
			strtolower( (string) $this->settings->get( Settings::DISABLE_GUEST_CHECKOUT, '0' ) ),
			[ '1', 'true', 'yes', 'on' ],
			true
		);
	}

	/**
	 * Whether new account registration is disabled by an administrator.
	 *
	 * @return bool
	 */
	private function is_registration_disabled() : bool {
		return in_array(
			strtolower( (string) $this->settings->get( Settings::DISABLE_REGISTRATION, '0' ) ),
			[ '1', 'true', 'yes', 'on' ],
			true
		);
	}

	/**
	 * A checkout or purchase page, with the scripts its forms need.
	 *
	 * checkout.js drives the checkout; page-forms.js posts the other forms
	 * (free claim, receipt, cancel) and sends the CSRF token with them.
	 * Without it those forms post natively and are refused.
	 *
	 * @param array<string, mixed> $data The template's data; "view" is "checkout" or "purchase".
	 * @return View
	 */
	public function page( array $data ) : View {
		return View::make( 'checkout', $data )
			->set_header( 'Cache-Control', 'no-store' )
			->add_script( 'checkout' )
			->add_script( View::FORMS_SCRIPT );
	}

	/**
	 * The page shown when there is nothing to buy or see.
	 *
	 * @param Exception $error
	 * @return View
	 */
	private function unavailable( Exception $error ) : View {
		return View::make( 'checkout', [ 'view' => 'unavailable', 'message' => $error->get_error_message() ], (int) ( $error->get_error_data()['status'] ?? 404 ) )
			->set_title( smliser__( 'Not available' ) )
			->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * @return Response
	 */
	private function not_found() : Response {
		return $this->error( new Exception( 'purchase_not_found', smliser__( 'This purchase does not exist.' ), [ 'status' => 404 ] ) );
	}

	/**
	 * A JSON error.
	 *
	 * @param Exception $error
	 * @return Response
	 */
	private function error( Exception $error ) : Response {
		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : [];

		return Response::json( [
			'success'  => false,
			'message'  => $error->get_error_message(),
			'field_id' => (string) ( $data['field_id'] ?? '' ),
		], (int) ( $data['status'] ?? 400 ) )->set_header( 'Cache-Control', 'no-store' );
	}
}
