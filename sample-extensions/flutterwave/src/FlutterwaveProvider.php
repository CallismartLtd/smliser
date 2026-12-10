<?php
/**
 * Flutterwave monetization provider.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use Callismart\Http\HttpClient;
use DateTimeImmutable;
use DateTimeZone;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Providers\AdminPurchaseAttestationInterface;
use SmartLicenseServer\Monetization\Providers\AdminPurchaseVerificationInterface;
use SmartLicenseServer\Monetization\Providers\RecoverableInlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\WebhookProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Security\CSRF\CSRF;
use Throwable;

/**
 * Sells one-time and recurring license tiers through Flutterwave.
 */
final class FlutterwaveProvider implements AdminPurchaseAttestationInterface, AdminPurchaseVerificationInterface, RecoverableInlineCheckoutProviderInterface, WebhookProviderInterface {

	private const API_URL = 'https://api.flutterwave.com/v3';
	private const REQUEST_TIMEOUT = 15;
	private const TRANSACTION_PAGE_SIZE = 100;
	private const TRANSACTION_MAX_PAGES = 100;

	private string $secret_key  = '';
	private string $public_key  = '';
	private string $secret_hash = '';
	private SalesUrls $urls;

	public function __construct(
		private HttpClient $http,
		private SubscriptionStore $subscriptions,
		private URLManager $urlmanager,
		private CSRF $csrf
	) {
		$this->urls = new SalesUrls( $this->urlmanager );
	}

	public static function get_id() : string {
		return 'flutterwave';
	}

	public static function get_name() : string {
		return 'Flutterwave';
	}

	public function get_settings_schema() : array {
		return [
			'public_key' => [
				'type'        => 'text',
				'label'       => smliser__( 'Flutterwave Public Key' ),
				'default'     => '',
				'description' => smliser__( 'The public key from your Flutterwave dashboard, used to open the payment modal.' ),
				'required'    => true,
			],
			'secret_key' => [
				'type'        => 'password',
				'label'       => smliser__( 'Flutterwave Secret Key' ),
				'default'     => '',
				'description' => smliser__( 'The secret API key from your Flutterwave dashboard.' ),
				'required'    => true,
			],
			'secret_hash' => [
				'type'        => 'password',
				'label'       => smliser__( 'Flutterwave Webhook Secret Hash' ),
				'default'     => '',
				/* translators: %s: webhook URL. */
				'description' => sprintf(
					smliser__( 'Set this same value as the webhook secret hash in Flutterwave. Webhook URL: %s' ),
					$this->urls->webhook_url( self::get_id() )->url()
				),
				'required'    => true,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->public_key  = trim( $this->text( $settings['public_key'] ?? '' ) );
		$this->secret_key  = trim( $this->text( $settings['secret_key'] ?? '' ) );
		$this->secret_hash = trim( $this->text( $settings['secret_hash'] ?? '' ) );
	}

	public function get_tier_schema( HostedAppsInterface $app ) : array {
		return [
			'payment_type' => [
				'type'        => 'select',
				'label'       => smliser__( 'Payment type' ),
				'default'     => 'one_time',
				'description' => smliser__( 'Choose a single payment or a Flutterwave payment plan.' ),
				'required'    => true,
				'options'     => [
					'one_time'     => smliser__( 'One-time payment' ),
					'subscription' => smliser__( 'Recurring subscription' ),
				],
			],
			'amount' => [
				'type'        => 'number',
				'label'       => smliser__( 'Amount' ),
				'default'     => '',
				'description' => smliser__( 'The amount to charge in the selected currency.' ),
				'required'    => true,
			],
			'currency' => [
				'type'        => 'text',
				'label'       => smliser__( 'Currency' ),
				'default'     => 'NGN',
				'description' => smliser__( 'Three-letter currency code, for example NGN or USD.' ),
				'required'    => true,
			],
			'payment_plan_id' => [
				'type'        => 'text',
				'label'       => smliser__( 'Flutterwave Payment Plan ID' ),
				'default'     => '',
				'description' => smliser__( 'Required for recurring tiers. Create the plan in Flutterwave first.' ),
				'required'    => false,
			],
		];
	}

	public function prepare_tier_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$payment_type = trim( $this->text( $input['payment_type'] ?? '' ) );
		$amount       = $this->normalize_amount( trim( $this->text( $input['amount'] ?? '' ) ) );
		$currency     = strtoupper( trim( $this->text( $input['currency'] ?? '' ) ) );

		if ( ! in_array( $payment_type, [ 'one_time', 'subscription' ], true ) ) {
			return $this->input_error( 'payment_type', smliser__( 'Choose a supported payment type.' ) );
		}

		if ( null === $amount || strlen( $amount ) > 32 || 0 >= $this->compare_amounts( $amount, '0' ) ) {
			return $this->input_error( 'amount', smliser__( 'Enter an amount greater than zero.' ) );
		}

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return $this->input_error( 'currency', smliser__( 'Enter a three-letter currency code.' ) );
		}

		$data = [
			'payment_type' => $payment_type,
			'amount'       => $amount,
			'currency'     => $currency,
		];

		if ( 'one_time' === $payment_type ) {
			return $data;
		}

		$plan_id = trim( $this->text( $input['payment_plan_id'] ?? '' ) );

		if ( '' === $plan_id || 1 !== preg_match( '/^[0-9]+$/', $plan_id ) ) {
			return $this->input_error( 'payment_plan_id', smliser__( 'Enter an active Flutterwave payment plan ID.' ) );
		}

		$numeric_plan_id = filter_var( $plan_id, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );

		if ( false === $numeric_plan_id ) {
			return $this->input_error( 'payment_plan_id', smliser__( 'Enter an active Flutterwave payment plan ID.' ) );
		}

		$plan_id = (string) $numeric_plan_id;
		$plan = $this->api( 'GET', '/payment-plans/' . rawurlencode( $plan_id ) );

		if ( $plan instanceof Exception ) {
			return $plan;
		}

		$details = $plan['data'] ?? null;

		if (
			! is_array( $details )
			|| 'active' !== strtolower( $this->text( $details['status'] ?? '' ) )
			|| strtoupper( $this->text( $details['currency'] ?? '' ) ) !== $currency
			|| 0 !== $this->compare_amounts( $this->text( $details['amount'] ?? '' ), $amount )
		) {
			return $this->input_error( 'payment_plan_id', smliser__( 'The payment plan must be active and match the tier amount and currency.' ) );
		}

		$data['payment_plan_id'] = $plan_id;
		$data['interval']        = strtolower( $this->text( $details['interval'] ?? '' ) );
		$data['duration']        = is_numeric( $details['duration'] ?? null ) ? (int) $details['duration'] : 0;

		if ( ! in_array( $data['interval'], [ 'daily', 'weekly', 'monthly', 'quarterly', 'yearly' ], true ) ) {
			return $this->input_error( 'payment_plan_id', smliser__( 'This payment plan interval is not supported.' ) );
		}

		return $data;
	}

	public function get_channel( array $data ) : string {
		return '';
	}

	public function get_offer( PricingTier $tier ) : array {
		$data  = $tier->get_provider_data();
		$price = sprintf( '%s %s', $this->text( $data['currency'] ?? '' ), $this->text( $data['amount'] ?? '' ) );

		if ( 'subscription' === ( $data['payment_type'] ?? '' ) ) {
			$price .= ' / ' . $this->text( $data['interval'] ?? '' );
		}

		return [
			'price'        => trim( $price ),
			'checkout_url' => $this->urls->checkout_url( $tier )->url(),
		];
	}

	public function checkout_recovery( Purchase $purchase ) : array {
		return [
			'url' => $this->urlmanager->url( 'flutterwave/checkout/complete' )->url(),
			'payload' => [
				'checkout_id' => $purchase->get_checkout_id(),
				'tx_ref' => $purchase->get_provider_reference(),
			],
		];
	}

	public function prepare_inline_checkout( CheckoutRequest $request, View $view ) : ?Exception {
		$data         = $request->tier->get_provider_data();
		$payment_type = $this->text( $data['payment_type'] ?? '' );
		$amount       = $this->normalize_amount( $this->text( $data['amount'] ?? '' ) );
		$currency     = strtoupper( $this->text( $data['currency'] ?? '' ) );

		if ( '' === $this->secret_key || '' === $this->public_key ) {
			return $this->error( 'not_configured', smliser__( 'Flutterwave is not configured.' ), 503 );
		}

		if ( ! in_array( $payment_type, [ 'one_time', 'subscription' ], true ) || null === $amount || 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return $this->error( 'invalid_tier_data', smliser__( 'This Flutterwave tier is not configured correctly.' ), 422 );
		}

		if ( 'subscription' === $payment_type && ! $this->tier_term_matches_interval( $request->tier, $this->text( $data['interval'] ?? '' ) ) ) {
			return $this->error( 'subscription_term_mismatch', smliser__( 'The license term must match the Flutterwave billing interval.' ), 422 );
		}

		try {
			$tx_ref = 'smliser-' . bin2hex( random_bytes( 20 ) );
		} catch ( Throwable $e ) {
			return $this->error( 'reference_unavailable', smliser__( 'Could not create a checkout reference.' ), 503 );
		}

		$checkout = [
			'public_key'     => $this->public_key,
			'tx_ref'         => $tx_ref,
			'amount'         => $amount,
			'currency'       => $currency,
			'meta'           => [
				'smliser_provider'     => self::get_id(),
				'smliser_tier_id'      => $request->tier->get_id(),
				'smliser_checkout_id'  => $request->checkout_id,
				'smliser_payment_type' => $payment_type,
				'smliser_plan_id'      => $this->text( $data['payment_plan_id'] ?? '' ),
			],
			'customizations' => [
				'title' => $request->tier->get_name(),
			],
			'callback_url'   => $this->urlmanager->url( 'flutterwave/checkout/complete' )->url(),
			'buyer_details_url' => $this->urlmanager->url( sprintf( '%s/%d/buyer-details', \SmartLicenseServer\Monetization\Sales\SalesUrls::CHECKOUT_PATH, $request->tier->get_id() ) )->url(),
			'checkout_id'    => $request->checkout_id,
			'tier_id'        => $request->tier->get_id(),
			'csrf_token'     => $this->csrf->token(),
			'failure_message' => smliser__( 'The checkout could not be started. Please contact us for help.' ),
		];

		if ( 'subscription' === $payment_type ) {
			$plan_id = filter_var( $data['payment_plan_id'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );

			if ( false === $plan_id ) {
				return $this->error( 'invalid_tier_data', smliser__( 'This Flutterwave tier is not configured correctly.' ), 422 );
			}

			$checkout['payment_plan'] = $plan_id;
		}

		$view
			->set( 'provider_reference', $tx_ref )
			->add_js_constant( 'SMLISER_FLUTTERWAVE_CHECKOUT', $checkout )
			->add_script( 'flutterwave-sdk', new URL( 'https://checkout.flutterwave.com/v3.js' ), version: 'v3' )
			->add_script(
				'flutterwave-checkout',
				$this->urlmanager->url( 'flutterwave/checkout.js' ),
				[ 'flutterwave-sdk', 'checkout-result' ],
				'1.1.7'
			);

		return null;
	}

	public function create_checkout( CheckoutRequest $request ) : CheckoutSession|Exception {
		$data         = $request->tier->get_provider_data();
		$payment_type = $this->text( $data['payment_type'] ?? '' );
		$amount       = $this->normalize_amount( $this->text( $data['amount'] ?? '' ) );
		$currency     = strtoupper( $this->text( $data['currency'] ?? '' ) );

		if ( '' === $this->secret_key ) {
			return $this->error( 'not_configured', smliser__( 'Flutterwave is not configured.' ), 503 );
		}

		if ( ! in_array( $payment_type, [ 'one_time', 'subscription' ], true ) || null === $amount || 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return $this->error( 'invalid_tier_data', smliser__( 'This Flutterwave tier is not configured correctly.' ), 422 );
		}

		if ( '' === $request->licensee_email ) {
			return $this->error( 'email_required', smliser__( 'Sign in before starting Flutterwave checkout.' ), 422 );
		}

		if ( 'subscription' === $payment_type && ! $this->tier_term_matches_interval( $request->tier, $this->text( $data['interval'] ?? '' ) ) ) {
			return $this->error( 'subscription_term_mismatch', smliser__( 'The license term must match the Flutterwave billing interval.' ), 422 );
		}

		try {
			$tx_ref = 'smliser-' . bin2hex( random_bytes( 20 ) );
		} catch ( Throwable $e ) {
			return $this->error( 'reference_unavailable', smliser__( 'Could not create a checkout reference.' ), 503 );
		}

		$payload = [
			'tx_ref'       => $tx_ref,
			'amount'       => $amount,
			'currency'     => $currency,
			'redirect_url' => $request->success_url,
			'customer'     => [
				'email' => $request->licensee_email,
				'name'  => $request->licensee_name,
			],
			'customizations' => [
				'title' => $request->tier->get_name(),
			],
			'meta' => [
				'smliser_provider'     => self::get_id(),
				'smliser_tier_id'      => $request->tier->get_id(),
				'smliser_checkout_id'  => $request->checkout_id,
				'smliser_payment_type' => $payment_type,
				'smliser_plan_id'      => $this->text( $data['payment_plan_id'] ?? '' ),
			],
		];

		if ( 'subscription' === $payment_type ) {
			$plan_id = filter_var( $data['payment_plan_id'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );

			if ( false === $plan_id ) {
				return $this->error( 'invalid_tier_data', smliser__( 'This Flutterwave tier is not configured correctly.' ), 422 );
			}

			$payload['payment_plan'] = $plan_id;
		}

		$response = $this->api( 'POST', '/payments', $payload );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$url = $this->text( $response['data']['link'] ?? '' );

		if ( 'https' !== strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return $this->error( 'invalid_checkout_url', smliser__( 'Flutterwave did not return a valid checkout URL.' ), 502 );
		}

		try {
			return new CheckoutSession( $url, $tx_ref );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'invalid_checkout_url', smliser__( 'Flutterwave did not return a valid checkout URL.' ), 502 );
		}
	}

	/**
	 * Verify a browser-returned transaction with Flutterwave before fulfillment.
	 *
	 * The browser data only identifies the transaction; the payment status,
	 * metadata, amount, currency and licensee are read from Flutterwave's API.
	 *
	 * @param string $tx_ref
	 * @return list<SaleEvent|CheckoutStatusEvent>|Exception
	 */
	public function verify_checkout_reference( string $tx_ref ) : array|Exception {
		if ( 1 !== preg_match( '/^smliser-[a-f0-9]{40}$/', $tx_ref ) ) {
			return $this->error( 'invalid_checkout_response', smliser__( 'The Flutterwave payment response is invalid.' ), 400 );
		}
		$response = $this->api( 'GET', '/transactions/verify_by_reference?tx_ref=' . rawurlencode( $tx_ref ) );
		if ( $response instanceof Exception ) {
			return $this->error( 'transaction_unconfirmed', smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ), 503 );
		}
		$transaction = $response['data'] ?? null;
		$id = is_array( $transaction ) ? $this->text( $transaction['id'] ?? '' ) : '';
		if ( '' === $id || ! is_array( $transaction ) || $this->text( $transaction['tx_ref'] ?? '' ) !== $tx_ref ) {
			return $this->error( 'transaction_unconfirmed', smliser__( 'We could not confirm whether checkout started. Contact the seller before trying to pay again.' ), 503 );
		}
		return $this->verify_checkout( $id, $tx_ref );
	}

	/**
	 * Verify an administrator-reviewed checkout using its saved Flutterwave reference.
	 *
	 * The transaction listing is paginated completely before any candidate is
	 * trusted. Each matching transaction is then independently verified by ID.
	 */
	public function verify_admin_purchase( Purchase $purchase ) : SaleEvent|Exception {
		$reference = $purchase->get_provider_reference();

		if (
			! $purchase->can_confirm_provider_payment()
			|| self::get_id() !== $purchase->get_provider_id()
			|| 1 !== preg_match( '/^smliser-[a-f0-9]{40}$/', $reference )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/', $purchase->get_checkout_id() )
		) {
			return $this->admin_verification_error();
		}

		$date_range = $this->admin_transaction_date_range( $purchase );
		if ( null === $date_range ) {
			return $this->admin_verification_error();
		}

		$tier = $purchase->get_tier();

		if ( null === $tier || self::get_id() !== $tier->get_provider_id() || ! $tier->is_active() || $tier->get_id() !== $purchase->get_tier_id() ) {
			return $this->admin_verification_error();
		}

		$transaction_ids = $this->transaction_ids_for_reference( $reference, $date_range );

		if ( $transaction_ids instanceof Exception || [] === $transaction_ids ) {
			return $transaction_ids instanceof Exception ? $transaction_ids : $this->admin_verification_error();
		}

		$settled = [];

		foreach ( $transaction_ids as $transaction_id ) {
			$response = $this->api( 'GET', '/transactions/' . rawurlencode( $transaction_id ) . '/verify' );

			if ( $response instanceof Exception ) {
				return $this->admin_verification_error();
			}

			$transaction = $response['data'] ?? null;

			if (
				! is_array( $transaction )
				|| $this->text( $transaction['id'] ?? '' ) !== $transaction_id
				|| $this->text( $transaction['tx_ref'] ?? '' ) !== $reference
			) {
				return $this->admin_verification_error();
			}

			$status = strtolower( $this->text( $transaction['status'] ?? '' ) );

			if ( 'successful' === $status ) {
				$settled[] = $transaction;
			} elseif ( ! in_array( $status, [ 'failed', 'pending', 'processing', 'reversed', 'cancelled', 'canceled' ], true ) ) {
				return $this->admin_verification_error();
			}
		}

		if ( 1 !== count( $settled ) ) {
			return $this->admin_verification_error();
		}

		return $this->admin_sale_for_purchase( $settled[0], $purchase, $tier );
	}

	/**
	 * Only one-time checkouts with a saved reference and buyer identity can be
	 * safely attested without Flutterwave: subscription IDs are not recoverable
	 * from the local checkout record alone.
	 */
	public function can_attest_admin_purchase( Purchase $purchase, string $buyer_email = '' ) : bool {
		if (
			! $purchase->can_confirm_provider_payment()
			|| self::get_id() !== $purchase->get_provider_id()
			|| 1 !== preg_match( '/^smliser-[a-f0-9]{40}$/', $purchase->get_provider_reference() )
			|| 1 !== preg_match( '/^[a-f0-9]{32}$/', $purchase->get_checkout_id() )
		) {
			return false;
		}

		$tier = $purchase->get_tier();
		$saved_email = strtolower( trim( $purchase->get_buyer_email() ) );
		$email = '' !== $saved_email ? $saved_email : strtolower( trim( $buyer_email ) );
		$amount = $tier ? $this->normalize_amount( $this->text( $tier->get_provider_data()['amount'] ?? '' ) ) : null;
		$currency = $tier ? strtoupper( $this->text( $tier->get_provider_data()['currency'] ?? '' ) ) : '';

		return null !== $tier
			&& self::get_id() === $tier->get_provider_id()
			&& $tier->is_active()
			&& 'one_time' === ( $tier->get_provider_data()['payment_type'] ?? '' )
			&& null !== $amount
			&& 0 < $this->compare_amounts( $amount, '0' )
			&& null !== $this->amount_to_minor( $amount )
			&& 1 === preg_match( '/^[A-Z]{3}$/', $currency )
			&& ( '' === $email || false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) )
			&& ( '' === $saved_email || '' === $buyer_email || hash_equals( $saved_email, strtolower( trim( $buyer_email ) ) ) );
	}

	/**
	 * Build a purchase event from saved checkout facts after the administrator
	 * attests they independently confirmed settlement.
	 */
	public function attest_admin_purchase( Purchase $purchase, string $buyer_email = '' ) : SaleEvent|Exception {
		if ( ! $this->can_attest_admin_purchase( $purchase, $buyer_email ) ) {
			return $this->error( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), 409 );
		}

		$tier = $purchase->get_tier();
		if ( null === $tier ) {
			return $this->error( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), 409 );
		}

		$data = $tier->get_provider_data();
		$amount = $this->normalize_amount( $this->text( $data['amount'] ?? '' ) );
		$currency = strtoupper( $this->text( $data['currency'] ?? '' ) );
		$amount_minor = null === $amount ? null : $this->amount_to_minor( $amount );

		if ( null === $amount_minor ) {
			return $this->error( 'purchase_not_confirmable', smliser__( 'This provider purchase cannot be confirmed here.' ), 409 );
		}

		return SaleEvent::purchased(
			self::get_id(),
			$purchase->get_provider_reference(),
			$tier->get_id(),
			strtolower( trim( '' !== $purchase->get_buyer_email() ? $purchase->get_buyer_email() : $buyer_email ) ),
			$purchase->get_buyer_name(),
			checkout_id: $purchase->get_checkout_id(),
			amount_minor: $amount_minor,
			currency: $currency
		);
	}

	public function verify_checkout( string $transaction_id, string $tx_ref ) : array|Exception {
		if ( 1 !== preg_match( '/^[0-9]+$/', $transaction_id ) || 1 !== preg_match( '/^smliser-[a-f0-9]{40}$/', $tx_ref ) ) {
			return $this->error( 'invalid_checkout_response', smliser__( 'The Flutterwave payment response is invalid.' ), 400 );
		}

		$events = $this->handle_charge( [ 'id' => $transaction_id, 'tx_ref' => $tx_ref ] );

		if ( [] === $events ) {
			return $this->error( 'payment_not_completed', smliser__( 'Flutterwave has not confirmed this payment.' ), 400 );
		}

		return $events;
	}

	public function handle_webhook( Request $request ) : array|Exception {
		if ( '' === $this->secret_hash || ! hash_equals( $this->secret_hash, $request->get_header( 'verif-hash', '' ) ) ) {
			return $this->error( 'bad_signature', smliser__( 'The Flutterwave webhook signature is invalid.' ), 401 );
		}

		try {
			$payload = json_decode( $request->getContent(), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $this->error( 'bad_body', smliser__( 'The Flutterwave webhook body is invalid JSON.' ), 400 );
		}

		if ( ! is_array( $payload ) ) {
			return $this->error( 'bad_body', smliser__( 'The Flutterwave webhook payload is invalid.' ), 400 );
		}

		$event = $this->text( $payload['event'] ?? '' );

		if ( isset( $payload['TransactionId'] ) ) {
			return str_starts_with( strtolower( $this->text( $payload['status'] ?? '' ) ), 'completed' )
				? $this->handle_refund( $payload )
				: [];
		}

		if ( ! is_array( $payload['data'] ?? null ) ) {
			return $this->error( 'bad_body', smliser__( 'The Flutterwave webhook payload is invalid.' ), 400 );
		}

		return match ( $event ) {
			'charge.completed'       => $this->handle_charge( $payload['data'] ),
			'subscription.cancelled' => $this->handle_subscription_cancelled( $payload['data'] ),
			default                  => [],
		};
	}

	/**
	 * Confirm a completed transaction with Flutterwave before issuing or renewing.
	 *
	 * @param array<string, mixed> $webhook_data
	 * @return list<SaleEvent|CheckoutStatusEvent>|Exception
	 */
	private function handle_charge( array $webhook_data ) : array|Exception {
		$transaction_id = $this->text( $webhook_data['id'] ?? '' );
		$webhook_ref    = $this->text( $webhook_data['tx_ref'] ?? '' );

		if ( '' === $transaction_id || '' === $webhook_ref ) {
			return $this->error( 'bad_charge', smliser__( 'The charge webhook is missing its transaction ID or reference.' ), 400 );
		}

		$verified_response = $this->api( 'GET', '/transactions/' . rawurlencode( $transaction_id ) . '/verify' );

		if ( $verified_response instanceof Exception ) {
			return $verified_response;
		}

		$transaction = $verified_response['data'] ?? null;

		if ( ! is_array( $transaction ) || $this->text( $transaction['id'] ?? '' ) !== $transaction_id || $this->text( $transaction['tx_ref'] ?? '' ) !== $webhook_ref ) {
			return $this->error( 'transaction_mismatch', smliser__( 'The verified Flutterwave transaction does not match the webhook.' ), 400 );
		}

		$meta = $this->transaction_meta( $transaction['meta'] ?? null );
		$transaction_status = strtolower( $this->text( $transaction['status'] ?? '' ) );

		if ( 'failed' === $transaction_status ) {
			$checkout_id = $this->text( $meta['smliser_checkout_id'] ?? '' );

			if ( '' !== $checkout_id && self::get_id() === ( $meta['smliser_provider'] ?? '' ) ) {
				return [ new CheckoutStatusEvent( self::get_id(), $checkout_id, CheckoutStatusEvent::FAILED, $webhook_ref, 'charge-failed-' . $transaction_id ) ];
			}

			return [];
		}

		if ( 'successful' !== $transaction_status ) {
			return $this->error( 'transaction_pending', smliser__( 'Flutterwave has not finalized this transaction.' ), 503 );
		}

		$subscription_matches = [];

		if ( 'one_time' !== ( $meta['smliser_payment_type'] ?? '' ) ) {
			$subscription_matches = $this->subscriptions_for_transaction( $transaction_id );

			if ( $subscription_matches instanceof Exception ) {
				return $subscription_matches;
			}

			if ( 'subscription' === ( $meta['smliser_payment_type'] ?? '' ) && [] === $subscription_matches ) {
				return $this->error( 'subscription_pending', smliser__( 'Flutterwave has not returned the subscription for this payment yet.' ), 503 );
			}
		}

		if ( count( $subscription_matches ) > 1 ) {
			return $this->error( 'subscription_ambiguous', smliser__( 'Flutterwave returned multiple subscriptions for one transaction.' ), 503 );
		}

		if ( [] !== $subscription_matches ) {
			$subscription_id = $this->text( $subscription_matches[0]['id'] ?? '' );

			if ( '' === $subscription_id ) {
				return $this->error( 'bad_subscription_response', smliser__( 'Flutterwave returned a subscription without an ID.' ), 503 );
			}

			$mapping         = $this->subscriptions->find( $subscription_id );

			if ( null !== $mapping ) {
				if ( ! $this->matches_amount_currency( $transaction, (string) $mapping['amount'], (string) $mapping['currency'] ) ) {
					return $this->error( 'renewal_mismatch', smliser__( 'The recurring charge does not match the recorded subscription.' ), 400 );
				}

				if ( $this->text( $mapping['initial_transaction_id'] ) === $transaction_id ) {
					$tier_id = (int) $mapping['tier_id'];
					$email   = strtolower( trim( $this->text( $mapping['customer_email'] ) ) );

					if ( $tier_id < 1 || '' === $email ) {
						return $this->error( 'subscription_mapping_invalid', smliser__( 'The Flutterwave subscription mapping is incomplete.' ), 503 );
					}

					$customer = is_array( $transaction['customer'] ?? null ) ? $transaction['customer'] : [];

					return [
						SaleEvent::purchased(
							self::get_id(),
							$this->text( $mapping['external_ref'] ),
							$tier_id,
							$email,
							$this->text( $customer['name'] ?? '' ),
							'charge-' . $transaction_id,
							$this->text( $meta['smliser_checkout_id'] ?? '' )
						),
					];
				}

				return [
					SaleEvent::renewed(
						self::get_id(),
						(string) $mapping['external_ref'],
						event_id: 'charge-' . $transaction_id
					),
				];
			}

			$tier = $this->tier_from_meta( $meta, 'subscription' );

			if ( $tier instanceof Exception ) {
				return $tier;
			}

			$tier_data = $tier->get_provider_data();
			$plan_id   = $this->subscription_plan_id( $subscription_matches[0] );

			if ( $plan_id !== $this->text( $tier_data['payment_plan_id'] ?? '' ) || ! $this->matches_amount_currency( $transaction, $this->text( $tier_data['amount'] ?? '' ), $this->text( $tier_data['currency'] ?? '' ) ) ) {
				return $this->error( 'subscription_mismatch', smliser__( 'The Flutterwave subscription does not match its pricing tier.' ), 400 );
			}

			$customer = is_array( $transaction['customer'] ?? null ) ? $transaction['customer'] : [];
			$email    = strtolower( trim( $this->text( $customer['email'] ?? '' ) ) );

			if ( '' === $email ) {
				return $this->error( 'missing_customer_email', smliser__( 'Flutterwave did not provide the licensee email.' ), 400 );
			}

			$reference = $this->subscription_reference( $subscription_id );
			$saved     = $this->subscriptions->remember( [
				'subscription_id' => $subscription_id,
				'initial_transaction_id' => $transaction_id,
				'external_ref'    => $reference,
				'customer_email'  => $email,
				'plan_id'         => $plan_id,
				'tier_id'         => $tier->get_id(),
				'amount'          => $this->text( $tier_data['amount'] ?? '' ),
				'currency'        => $this->text( $tier_data['currency'] ?? '' ),
			] );

			if ( ! $saved ) {
				return $this->error( 'subscription_mapping_failed', smliser__( 'The Flutterwave subscription could not be recorded.' ), 503 );
			}

			return [
				SaleEvent::purchased(
					self::get_id(),
					$reference,
					$tier->get_id(),
					$email,
					$this->text( $customer['name'] ?? '' ),
					'charge-' . $transaction_id,
					$this->text( $meta['smliser_checkout_id'] ?? '' )
				),
			];
		}

		if ( 'one_time' !== ( $meta['smliser_payment_type'] ?? '' ) ) {
			return [];
		}

		$tier = $this->tier_from_meta( $meta, 'one_time' );

		if ( $tier instanceof Exception ) {
			return $tier;
		}

		$tier_data = $tier->get_provider_data();

		if ( ! $this->matches_amount_currency( $transaction, $this->text( $tier_data['amount'] ?? '' ), $this->text( $tier_data['currency'] ?? '' ) ) ) {
			return $this->error( 'payment_mismatch', smliser__( 'The paid amount or currency does not match the pricing tier.' ), 400 );
		}

		$customer = is_array( $transaction['customer'] ?? null ) ? $transaction['customer'] : [];
		$email    = strtolower( trim( $this->text( $customer['email'] ?? '' ) ) );

		if ( '' === $email ) {
			return $this->error( 'missing_customer_email', smliser__( 'Flutterwave did not provide the licensee email.' ), 400 );
		}

		return [
			SaleEvent::purchased(
				self::get_id(),
				$webhook_ref,
				$tier->get_id(),
				$email,
				$this->text( $customer['name'] ?? '' ),
				'charge-' . $transaction_id,
				$this->text( $meta['smliser_checkout_id'] ?? '' )
			),
		];
	}

	/**
	 * Reconcile a cancellation notification against Flutterwave's subscription list.
	 *
	 * @param array<string, mixed> $webhook_data
	 * @return list<SaleEvent>|Exception
	 */
	private function handle_subscription_cancelled( array $webhook_data ) : array|Exception {
		$customer = is_array( $webhook_data['customer'] ?? null ) ? $webhook_data['customer'] : [];
		$plan     = is_array( $webhook_data['plan'] ?? null ) ? $webhook_data['plan'] : [];
		$email    = strtolower( trim( $this->text( $customer['email'] ?? '' ) ) );
		$plan_id  = $this->text( $plan['id'] ?? '' );

		if ( '' === $email || '' === $plan_id ) {
			return $this->error( 'bad_subscription', smliser__( 'The cancellation webhook is missing the customer email or plan ID.' ), 400 );
		}

		$subscriptions = $this->api( 'GET', '/subscriptions', [ 'email' => $email, 'plan' => $plan_id ] );

		if ( $subscriptions instanceof Exception ) {
			return $subscriptions;
		}

		$data = $subscriptions['data'] ?? [];

		if ( ! is_array( $data ) ) {
			return $this->error( 'bad_subscription_response', smliser__( 'Flutterwave returned an invalid subscription list.' ), 503 );
		}

		$events = [];

		foreach ( $this->records( $data ) as $subscription ) {
			if ( ! is_array( $subscription ) || ! in_array( strtolower( $this->text( $subscription['status'] ?? '' ) ), [ 'cancelled', 'deactivated' ], true ) ) {
				continue;
			}

			$id      = $this->text( $subscription['id'] ?? '' );
			$mapping = '' === $id ? null : $this->subscriptions->find( $id );

			if (
				null === $mapping
				|| (string) $mapping['plan_id'] !== $plan_id
				|| strtolower( (string) $mapping['customer_email'] ) !== $email
			) {
				continue;
			}

			$events[] = SaleEvent::cancelled( self::get_id(), (string) $mapping['external_ref'] );
		}

		return $events;
	}

	/**
	 * Revoke a license only for a full refund.
	 *
	 * @param array<string, mixed> $webhook_data
	 * @return list<SaleEvent>|Exception
	 */
	private function handle_refund( array $webhook_data ) : array|Exception {
		$transaction_id = $this->text( $webhook_data['TransactionId'] ?? '' );

		if ( '' === $transaction_id ) {
			return $this->error( 'bad_refund', smliser__( 'The refund webhook is missing its transaction ID.' ), 400 );
		}

		$verified_response = $this->api( 'GET', '/transactions/' . rawurlencode( $transaction_id ) . '/verify' );

		if ( $verified_response instanceof Exception ) {
			return $verified_response;
		}

		$transaction = $verified_response['data'] ?? null;

		if ( ! is_array( $transaction ) || '' === $this->text( $transaction['tx_ref'] ?? '' ) ) {
			return $this->error( 'transaction_not_found', smliser__( 'The refunded transaction could not be verified.' ), 400 );
		}

		if ( 'successful' !== strtolower( $this->text( $transaction['status'] ?? '' ) ) ) {
			return 'failed' === strtolower( $this->text( $transaction['status'] ?? '' ) )
				? []
				: $this->error( 'transaction_pending', smliser__( 'Flutterwave has not finalized this transaction.' ), 503 );
		}

		$refunded = $this->text( $webhook_data['AmountRefunded'] ?? '' );
		$amount   = $this->text( $transaction['charged_amount'] ?? $transaction['amount'] ?? '' );

		if ( null === $this->normalize_amount( $refunded ) || null === $this->normalize_amount( $amount ) || 0 > $this->compare_amounts( $refunded, $amount ) ) {
			return [];
		}

		$meta = $this->transaction_meta( $transaction['meta'] ?? null );

		if ( 'one_time' === ( $meta['smliser_payment_type'] ?? '' ) && self::get_id() === ( $meta['smliser_provider'] ?? '' ) ) {
			return [
				SaleEvent::refunded(
					self::get_id(),
					$this->text( $transaction['tx_ref'] ),
					'refund-' . $this->text( $webhook_data['id'] ?? $transaction_id )
				),
			];
		}

		$subscription_matches = $this->subscriptions_for_transaction( $transaction_id );

		if ( $subscription_matches instanceof Exception ) {
			return $subscription_matches;
		}

		if ( 1 === count( $subscription_matches ) ) {
			$mapping = $this->subscriptions->find( $this->text( $subscription_matches[0]['id'] ?? '' ) );

			if ( null !== $mapping ) {
				return [ SaleEvent::refunded( self::get_id(), $this->text( $mapping['external_ref'] ), 'refund-' . $this->text( $webhook_data['id'] ?? $transaction_id ) ) ];
			}
		}

		if ( 'subscription' === ( $meta['smliser_payment_type'] ?? '' ) && self::get_id() === ( $meta['smliser_provider'] ?? '' ) ) {
			return $this->error( 'subscription_mapping_pending', smliser__( 'The Flutterwave subscription mapping is not available yet.' ), 503 );
		}

		return [];
	}

	/**
	 * Find every Flutterwave transaction associated with the saved checkout reference.
	 *
	 * Missing or inconsistent pagination metadata is not treated as a complete
	 * result, because an unseen transaction could make the payment ambiguous.
	 *
	 * @return list<string>|Exception
	 */
	private function transaction_ids_for_reference( string $reference, array $date_range ) : array|Exception {
		$transaction_ids = [];
		$total_pages     = null;
		$total_records   = null;
		$page_size       = null;
		$listed_records  = 0;

		for ( $page = 1; $page <= self::TRANSACTION_MAX_PAGES; $page++ ) {
			$response = $this->api( 'GET', '/transactions', [
				'tx_ref'  => $reference,
				'from'    => $date_range['from'],
				'to'      => $date_range['to'],
				'page'    => $page,
				'perPage' => self::TRANSACTION_PAGE_SIZE,
			] );

			if ( $response instanceof Exception ) {
				return $this->admin_verification_error();
			}

			$data = $response['data'] ?? null;
			$meta = is_array( $response['meta'] ?? null ) ? $response['meta'] : [];
			$page_info = $meta['page_info'] ?? null;

			if ( ! is_array( $data ) || ! is_array( $page_info ) ) {
				return $this->admin_verification_error();
			}

			$current_page = $this->positive_integer( $page_info['current_page'] ?? null );
			$page_count   = $this->nonnegative_integer( $page_info['total_pages'] ?? null );
			$reported_total = array_key_exists( 'total', $page_info ) ? $this->nonnegative_integer( $page_info['total'] ) : null;
			$reported_page_size = array_key_exists( 'page_size', $page_info ) ? $this->positive_integer( $page_info['page_size'] ) : null;

			if (
				( array_key_exists( 'total', $page_info ) && null === $reported_total )
				|| ( array_key_exists( 'page_size', $page_info ) && null === $reported_page_size )
				|| ( null !== $total_records && $total_records !== $reported_total )
				|| ( null !== $page_size && $page_size !== $reported_page_size )
			) {
				return $this->admin_verification_error();
			}

			$total_records ??= $reported_total;
			$page_size ??= $reported_page_size;

			if ( null === $page_count ) {
				if ( null === $total_records || null === $page_size ) {
					return $this->admin_verification_error();
				}

				$page_count = (int) ceil( $total_records / $page_size );
			}

			if (
				( 0 === $page_count && ( 1 !== $page || [] !== $data || ! in_array( $current_page, [ null, 0, 1 ], true ) ) )
				|| ( 0 < $page_count && $current_page !== $page )
				|| $page_count > self::TRANSACTION_MAX_PAGES
				|| ( null !== $total_records && null !== $page_size && $page_count !== (int) ceil( $total_records / $page_size ) )
				|| ( null !== $total_pages && $total_pages !== $page_count )
			) {
				return $this->admin_verification_error();
			}

			$total_pages ??= $page_count;

			$records = isset( $data['id'] ) ? [ $data ] : ( array_is_list( $data ) ? $data : null );

			if ( ! is_array( $records ) ) {
				return $this->admin_verification_error();
			}
			$listed_records += count( $records );

			if ( null !== $total_records && null !== $page_size && 0 < $page_count ) {
				$expected_rows = min( $page_size, max( 0, $total_records - ( ( $page - 1 ) * $page_size ) ) );

				if ( count( $records ) !== $expected_rows ) {
					return $this->admin_verification_error();
				}
			}

			foreach ( $records as $record ) {
				if ( ! is_array( $record ) ) {
					return $this->admin_verification_error();
				}

				$record_reference = $this->text( $record['tx_ref'] ?? '' );

				if ( '' === $record_reference ) {
					return $this->admin_verification_error();
				}

				if ( $reference !== $record_reference ) {
					continue;
				}

				$id = $this->text( $record['id'] ?? '' );

				if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $id ) || isset( $transaction_ids[ $id ] ) ) {
					return $this->admin_verification_error();
				}

				$transaction_ids[ $id ] = $id;
			}

			if ( 0 === $page_count || $page === $page_count ) {
				if ( null !== $total_records && $listed_records !== $total_records ) {
					return $this->admin_verification_error();
				}
				return array_values( $transaction_ids );
			}
		}

		return $this->admin_verification_error();
	}

	/**
	 * Flutterwave requires date bounds for the transaction listing. Use a
	 * small UTC margin around the saved checkout date for provider timezones.
	 *
	 * @return array{from:string,to:string}|null
	 */
	private function admin_transaction_date_range( Purchase $purchase ) : ?array {
		$created_at = $purchase->get_created_at();
		if ( null === $created_at ) {
			return null;
		}

		try {
			$utc = new DateTimeZone( 'UTC' );
			$from = $created_at->setTimezone( $utc )->modify( '-2 days' );
			$to = ( new DateTimeImmutable( 'now', $utc ) )->modify( '+2 days' );
		} catch ( Throwable $e ) {
			return null;
		}

		if ( $from > $to ) {
			return null;
		}

		return [ 'from' => $from->format( 'Y-m-d' ), 'to' => $to->format( 'Y-m-d' ) ];
	}

	/**
	 * Validate one verified transaction against the saved checkout and tier.
	 */
	private function admin_sale_for_purchase( array $transaction, Purchase $purchase, PricingTier $tier ) : SaleEvent|Exception {
		$meta        = $this->transaction_meta( $transaction['meta'] ?? null );
		$tier_data   = $tier->get_provider_data();
		$payment_type = $this->text( $tier_data['payment_type'] ?? '' );
		$currency    = strtoupper( $this->text( $tier_data['currency'] ?? '' ) );
		$amount      = $this->normalize_amount( $this->text( $tier_data['amount'] ?? '' ) );
		$paid_amount = $this->normalize_amount( $this->text( $transaction['amount'] ?? '' ) );
		$amount_minor = null === $paid_amount ? null : $this->amount_to_minor( $paid_amount );
		$transaction_currency = strtoupper( $this->text( $transaction['currency'] ?? '' ) );
		$transaction_id = $this->text( $transaction['id'] ?? '' );

		if (
			self::get_id() !== ( $meta['smliser_provider'] ?? '' )
			|| (string) $purchase->get_tier_id() !== $this->text( $meta['smliser_tier_id'] ?? '' )
			|| $purchase->get_checkout_id() !== $this->text( $meta['smliser_checkout_id'] ?? '' )
			|| ! in_array( $payment_type, [ 'one_time', 'subscription' ], true )
			|| $payment_type !== ( $meta['smliser_payment_type'] ?? '' )
			|| null === $amount
			|| null === $amount_minor
			|| $amount_minor < 0
			|| 0 !== $this->compare_amounts( $paid_amount, $amount )
			|| $transaction_currency !== $currency
			|| 1 !== preg_match( '/^[A-Z]{3}$/', $currency )
			|| 1 !== preg_match( '/^[1-9][0-9]*$/', $transaction_id )
			|| ( 'subscription' === $payment_type && ! $this->tier_term_matches_interval( $tier, $this->text( $tier_data['interval'] ?? '' ) ) )
		) {
			return $this->admin_verification_error();
		}

		$customer = is_array( $transaction['customer'] ?? null ) ? $transaction['customer'] : [];
		$email    = strtolower( trim( $this->text( $customer['email'] ?? '' ) ) );

		if ( '' === $email || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $this->admin_verification_error();
		}

		$reference = $purchase->get_provider_reference();

		if ( 'subscription' === $payment_type ) {
			$plan_id = $this->text( $tier_data['payment_plan_id'] ?? '' );

			if ( '' === $plan_id || $plan_id !== $this->text( $meta['smliser_plan_id'] ?? '' ) ) {
				return $this->admin_verification_error();
			}

			$subscriptions = $this->admin_subscriptions_for_transaction( $transaction_id );

			if ( $subscriptions instanceof Exception || 1 !== count( $subscriptions ) ) {
				return $this->admin_verification_error();
			}

			$subscription_id = $this->text( $subscriptions[0]['id'] ?? '' );

			if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $subscription_id ) || $plan_id !== $this->subscription_plan_id( $subscriptions[0] ) ) {
				return $this->admin_verification_error();
			}

			$mapping = $this->subscriptions->find( $subscription_id );

			if ( null !== $mapping ) {
				if (
					$this->text( $mapping['initial_transaction_id'] ?? '' ) !== $transaction_id
					|| (int) ( $mapping['tier_id'] ?? 0 ) !== $tier->get_id()
					|| $this->text( $mapping['plan_id'] ?? '' ) !== $plan_id
					|| $this->text( $mapping['amount'] ?? '' ) !== $amount
					|| strtoupper( $this->text( $mapping['currency'] ?? '' ) ) !== $currency
					|| strtolower( trim( $this->text( $mapping['customer_email'] ?? '' ) ) ) !== $email
					|| 1 !== preg_match( '/^flwsub_[1-9][0-9]*$/', $this->text( $mapping['external_ref'] ?? '' ) )
				) {
					return $this->admin_verification_error();
				}
				$reference = $this->text( $mapping['external_ref'] );
			} else {
				$reference = $this->subscription_reference( $subscription_id );
				$saved = $this->subscriptions->remember( [
					'subscription_id' => $subscription_id,
					'initial_transaction_id' => $transaction_id,
					'external_ref' => $reference,
					'customer_email' => $email,
					'plan_id' => $plan_id,
					'tier_id' => $tier->get_id(),
					'amount' => $amount,
					'currency' => $currency,
				] );

				if ( ! $saved ) {
					return $this->admin_verification_error();
				}
			}
		}

		return SaleEvent::purchased(
			self::get_id(),
			$reference,
			$tier->get_id(),
			$email,
			$this->text( $customer['name'] ?? '' ),
			'charge-' . $transaction_id,
			$purchase->get_checkout_id(),
			$amount_minor,
			$currency
		);
	}

	private function amount_to_minor( string $amount ) : ?int {
		[ $whole, $fraction ] = array_pad( explode( '.', $amount, 2 ), 2, '' );

		if ( strlen( $fraction ) > 2 ) {
			return null;
		}

		$minor = filter_var(
			ltrim( $whole . str_pad( $fraction, 2, '0' ), '0' ) ?: '0',
			FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 0 ] ]
		);

		return false === $minor ? null : $minor;
	}

	private function admin_verification_error() : Exception {
		return $this->error( 'provider_verification_failed', smliser__( 'Flutterwave has not confirmed this payment.' ), 503 );
	}

	/**
	 * Query the subscription associated with an initial payment and require a complete,
	 * single-page response. More than one page is ambiguous for this transaction.
	 *
	 * @return list<array<string, mixed>>|Exception
	 */
	private function admin_subscriptions_for_transaction( string $transaction_id ) : array|Exception {
		$response = $this->api( 'GET', '/subscriptions', [
			'transaction_id' => $transaction_id,
			'page' => 1,
			'perPage' => self::TRANSACTION_PAGE_SIZE,
		] );

		if ( $response instanceof Exception ) {
			return $this->admin_verification_error();
		}

		$data = $response['data'] ?? null;
		$meta = is_array( $response['meta'] ?? null ) ? $response['meta'] : [];
		$page_info = $meta['page_info'] ?? null;

		if ( ! is_array( $data ) || ! is_array( $page_info ) ) {
			return $this->admin_verification_error();
		}

		$current_page = $this->positive_integer( $page_info['current_page'] ?? null );
		$page_count = $this->positive_integer( $page_info['total_pages'] ?? null );

		if ( 1 !== $current_page || 1 !== $page_count ) {
			return $this->admin_verification_error();
		}

		$records = isset( $data['id'] ) ? [ $data ] : ( array_is_list( $data ) ? $data : null );

		if ( ! is_array( $records ) ) {
			return $this->admin_verification_error();
		}

		foreach ( $records as $record ) {
			if ( ! is_array( $record ) || '' === $this->text( $record['id'] ?? '' ) ) {
				return $this->admin_verification_error();
			}
		}

		return $records;
	}

	private function positive_integer( mixed $value ) : ?int {
		$integer = $this->nonnegative_integer( $value );

		return null !== $integer && 0 < $integer ? $integer : null;
	}

	private function nonnegative_integer( mixed $value ) : ?int {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]+$/', $value ) ) ) {
			return null;
		}

		$integer = filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );

		return false === $integer ? null : $integer;
	}

	/**
	 * Query Flutterwave subscriptions created by a transaction.
	 *
	 * @param string $transaction_id
	 * @return list<array<string, mixed>>|Exception
	 */
	private function subscriptions_for_transaction( string $transaction_id ) : array|Exception {
		$response = $this->api( 'GET', '/subscriptions', [ 'transaction_id' => $transaction_id ] );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$data = $response['data'] ?? [];

		return is_array( $data ) ? $this->records( $data ) : [];
	}

	/**
	 * Normalize a single record or a list of records from a Flutterwave response.
	 *
	 * @param array<string|int, mixed> $data
	 * @return list<array<string, mixed>>
	 */
	private function records( array $data ) : array {
		if ( isset( $data['id'] ) ) {
			return [ $data ];
		}

		return array_values( array_filter( $data, 'is_array' ) );
	}

	/**
	 * Read a plan ID from the scalar or nested shapes used by Flutterwave.
	 *
	 * @param array<string, mixed> $subscription
	 * @return string
	 */
	private function subscription_plan_id( array $subscription ) : string {
		$plan = $subscription['plan'] ?? null;

		if ( is_array( $plan ) ) {
			return $this->text( $plan['id'] ?? '' );
		}

		return $this->text( $plan ?? $subscription['plan_id'] ?? '' );
	}

	/**
	 * The metadata from the verified transaction, which Flutterwave returns as JSON text.
	 *
	 * @param mixed $meta
	 * @return array<string, mixed>
	 */
	private function transaction_meta( mixed $meta ) : array {
		if ( is_array( $meta ) ) {
			return $meta;
		}

		if ( ! is_string( $meta ) || '' === $meta ) {
			return [];
		}

		$decoded = json_decode( $meta, true );

		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Find and validate the tier identified by verified transaction metadata.
	 *
	 * @param array<string, mixed> $meta
	 * @param string               $payment_type
	 * @return PricingTier|Exception
	 */
	private function tier_from_meta( array $meta, string $payment_type ) : PricingTier|Exception {
		if (
			self::get_id() !== ( $meta['smliser_provider'] ?? '' )
			|| $payment_type !== ( $meta['smliser_payment_type'] ?? '' )
		) {
			return $this->error( 'invalid_payment_metadata', smliser__( 'The verified transaction is not for a Smliser Flutterwave tier.' ), 400 );
		}

		$tier_id = $this->text( $meta['smliser_tier_id'] ?? '' );
		$tier    = 1 === preg_match( '/^[1-9][0-9]*$/', $tier_id ) ? PricingTier::get_by_id( $tier_id ) : null;

		if ( null === $tier || self::get_id() !== $tier->get_provider_id() || ! $tier->is_active() ) {
			return $this->error( 'tier_not_found', smliser__( 'The Smliser pricing tier is unavailable.' ), 404 );
		}

		return $tier;
	}

	/**
	 * Whether a Flutterwave charge covers the tier's required amount and currency.
	 *
	 * @param array<string, mixed> $transaction
	 * @param string               $amount
	 * @param string               $currency
	 * @return bool
	 */
	private function matches_amount_currency( array $transaction, string $amount, string $currency ) : bool {
		return strtoupper( $this->text( $transaction['currency'] ?? '' ) ) === strtoupper( $currency )
			&& 0 <= $this->compare_amounts( $this->text( $transaction['amount'] ?? '' ), $amount );
	}

	/**
	 * Normalize a non-negative decimal amount without relying on floating-point math.
	 *
	 * @param string $amount
	 * @return string|null
	 */
	private function normalize_amount( string $amount ) : ?string {
		if ( 1 !== preg_match( '/^[0-9]+(?:\.[0-9]+)?$/', $amount ) ) {
			return null;
		}

		[ $whole, $fraction ] = array_pad( explode( '.', $amount, 2 ), 2, '' );
		$whole                 = ltrim( $whole, '0' );
		$whole                 = '' === $whole ? '0' : $whole;
		$fraction              = rtrim( $fraction, '0' );

		return '' === $fraction ? $whole : $whole . '.' . $fraction;
	}

	/**
	 * Compare non-negative decimal amounts.
	 *
	 * @param string $left
	 * @param string $right
	 * @return int -1, 0 or 1; invalid values compare as less than valid values.
	 */
	private function compare_amounts( string $left, string $right ) : int {
		$left  = $this->normalize_amount( $left );
		$right = $this->normalize_amount( $right );

		if ( null === $left || null === $right ) {
			return -1;
		}

		[ $left_whole, $left_fraction ]   = array_pad( explode( '.', $left, 2 ), 2, '' );
		[ $right_whole, $right_fraction ] = array_pad( explode( '.', $right, 2 ), 2, '' );

		if ( strlen( $left_whole ) !== strlen( $right_whole ) ) {
			return strlen( $left_whole ) <=> strlen( $right_whole );
		}

		$whole_comparison = strcmp( $left_whole, $right_whole );

		if ( 0 !== $whole_comparison ) {
			return $whole_comparison <=> 0;
		}

		$scale = max( strlen( $left_fraction ), strlen( $right_fraction ) );

		return strcmp(
			str_pad( $left_fraction, $scale, '0' ),
			str_pad( $right_fraction, $scale, '0' )
		) <=> 0;
	}

	/**
	 * Whether a recurring tier's license term matches Flutterwave's billing interval.
	 *
	 * @param PricingTier $tier
	 * @param string      $interval
	 * @return bool
	 */
	private function tier_term_matches_interval( PricingTier $tier, string $interval ) : bool {
		$term = match ( $interval ) {
			'daily'     => [ PricingTier::TERM_DAY, 1 ],
			'weekly'    => [ PricingTier::TERM_DAY, 7 ],
			'monthly'   => [ PricingTier::TERM_MONTH, 1 ],
			'quarterly' => [ PricingTier::TERM_MONTH, 3 ],
			'yearly'    => [ PricingTier::TERM_YEAR, 1 ],
			default     => null,
		};

		return null !== $term
			&& $tier->get_term_unit() === $term[0]
			&& $tier->get_term_length() === $term[1];
	}

	/**
	 * Stable core sale reference for a Flutterwave subscription.
	 *
	 * @param string $subscription_id
	 * @return string
	 */
	private function subscription_reference( string $subscription_id ) : string {
		return 'flwsub_' . $subscription_id;
	}

	/**
	 * Call the Flutterwave v3 API.
	 *
	 * @param string               $method
	 * @param string               $path
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>|Exception
	 */
	private function api( string $method, string $path, array $data = [] ) : array|Exception {
		if ( '' === $this->secret_key ) {
			return $this->error( 'not_configured', smliser__( 'Flutterwave is not configured.' ), 503 );
		}

		$headers = [
			'Authorization' => 'Bearer ' . $this->secret_key,
			'Accept'        => 'application/json',
		];
		$options = [ 'timeout' => self::REQUEST_TIMEOUT, 'max_redirects' => 0 ];
		$url     = self::API_URL . $path;

		try {
			$response = match ( strtoupper( $method ) ) {
				'GET'   => $this->http->get( $url . ( [] === $data ? '' : '?' . http_build_query( $data ) ), $headers, $options ),
				'POST'  => $this->http->post_json( $url, $data, $headers, $options ),
				default => throw new \InvalidArgumentException( 'Unsupported Flutterwave API method.' ),
			};
		} catch ( Throwable $e ) {
			return $this->error( 'flutterwave_unreachable', smliser__( 'Could not reach Flutterwave. Try again later.' ), 503 );
		}

		$body = $response->json();

		if ( ! $response->is_success() || ! is_array( $body ) || 'success' !== strtolower( $this->text( $body['status'] ?? '' ) ) ) {
			$status  = $response->is_server_error() ? 503 : 400;
			$message = is_array( $body ) ? $this->text( $body['message'] ?? '' ) : '';

			return $this->error(
				'flutterwave_api_error',
				'' !== $message ? $message : smliser__( 'Flutterwave rejected the request.' ),
				$status
			);
		}

		return $body;
	}

	/**
	 * A provider validation or API error.
	 *
	 * @param string $code
	 * @param string $message
	 * @param int    $status
	 * @return Exception
	 */
	private function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	/**
	 * Safely convert scalar values to strings.
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A tier field validation error.
	 *
	 * @param string $field_id
	 * @param string $message
	 * @return Exception
	 */
	private function input_error( string $field_id, string $message ) : Exception {
		return new Exception( 'invalid_tier_data', $message, [ 'status' => 400, 'field_id' => $field_id ] );
	}
}
