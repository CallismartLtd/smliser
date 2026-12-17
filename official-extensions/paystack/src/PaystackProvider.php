<?php
/**
 * Paystack monetization provider class file.
 *
 * @author Callistus Nwachukwu
 * @package SmliserPaystack
 */
declare( strict_types=1 );
namespace SmliserPaystack;

use Callismart\Cache\Cache;
use Callismart\Http\Exceptions\HttpRequestException;
use Callismart\Http\Exceptions\HttpTimeoutException;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpRequest;
use DateTimeImmutable;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\Providers\PaymentWebhookInterface;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

/**
 * The Paystack monetization provider class.
 *
 * - start_payment() opens Paystack's inline checkout for an access code. A
 *   recurring purchase adds a Paystack plan (created the first time an amount,
 *   currency and interval is needed), so the first payment also creates the
 *   subscription.
 * - verify_payment() asks Paystack about the purchase's own reference.
 * - handle_webhook() checks the x-paystack-signature header, verifies each
 *   payment with the API and reports payments, renewals, refunds and
 *   cancelled subscriptions as PaymentEvents.
 * - cancel_subscription() disables a buyer's subscription.
 */
final class PaystackProvider extends MonetizationSupport implements PaymentWebhookInterface, SubscriptionProviderInterface {

	/** Option holding the plans created so far: "mode|currency|amount|interval" => {code, id}. */
	private const PLANS_OPTION = 'payment_plans';

	/** Paystack intervals for license terms: "<unit>:<length>" => interval. */
	private const INTERVALS = [
		'day:1'   => 'daily',
		'day:7'   => 'weekly',
		'month:1' => 'monthly',
		'month:3' => 'quarterly',
		'month:6' => 'biannually',
		'year:1'  => 'annually',
	];

	/** The references start_payment() makes: "<checkout ID>-<8 hex>". */
	private const CHECKOUT_REFERENCE = '/^([a-f0-9]{32})-[a-f0-9]{8}$/';

	/** How long a paid recurring purchase waits for Paystack to create its subscription. */
	private const SUBSCRIPTION_WAIT = '10 minutes';

	public function __construct(
		protected HttpClient $http_client,
		protected Cache $cache,
		URLManager $urlmanager,
		SalesUrls $urls
	) {
		parent::__construct( $urlmanager, $urls );
	}

	/*
	|----------
	| PAYMENTS
	|----------
	*/

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		if ( ! $this->is_ready() ) {
			return $this->error( 'not_configured', smliser__( 'Paystack is not configured.' ), 503 );
		}

		try {
			$price  = new Price( $request->amount_minor, $request->currency );
			$tx_ref = sprintf( '%s-%s', $request->checkout_id, bin2hex( random_bytes( 4 ) ) );
		} catch ( \Throwable $e ) {
			return $this->error( 'reference_unavailable', smliser__( 'Could not create a checkout reference.' ), 503 );
		}

		$amount = $this->to_paystack_amount( $price );
		$body   = [
			'email'     => $request->buyer_email,
			'amount'    => $amount,
			'currency'  => $request->currency,
			'reference' => $tx_ref,
			'metadata'  => [
				'smliser_checkout_id' => $request->checkout_id,
				'smliser_tier_id'     => $request->tier_id,
				'smliser_tier_name'   => $request->tier_name,
				'smliser_app_name'    => $request->app_name,
			],
		];

		$interval = self::INTERVALS[ $request->term_unit . ':' . $request->term_length ] ?? null;
		$plan     = null;

		// A term Paystack cannot bill is charged once; the buyer renews by hand.
		if ( $request->recurring && null !== $interval ) {
			$plan = $this->plan( $price, $interval, $request->tier_name );

			if ( $plan instanceof Exception ) {
				return $plan;
			}

			$body['plan']                          = $plan['code'];
			$body['metadata']['smliser_recurring'] = 1;
			$body['metadata']['smliser_plan_id']   = $plan['id'];
		}

		$data = $this->api( 'POST', 'transaction/initialize', $body );

		if ( $data instanceof Exception ) {
			// The plan may have been deleted in the dashboard: make the next try create it again.
			if ( null !== $plan && 400 === ( $data->get_error_data()['status'] ?? 0 ) && str_contains( strtolower( $data->get_error_message() ), 'plan' ) ) {
				$this->forget_plan( $price, (string) $interval );
			}

			return $data;
		}

		$access_code = $this->text( $data['data']['access_code'] ?? '' );

		if ( '' === $access_code ) {
			return $this->error( 'paystack_error', smliser__( 'Paystack did not return a payment session.' ), 502 );
		}

		return PaymentStep::widget(
			script_url: $this->urlmanager->extensions_url( "{$this->get_id()}/checkout.js" )->url(),
			config: [
				'amount'      => $amount,
				'currency'    => $request->currency,
				'tx_ref'      => $tx_ref,
				'customer'    => [
					'name'  => $request->buyer_name,
					'email' => $request->buyer_email,
				],
				'access_code' => $access_code,
			],
			reference: $tx_ref
		);
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		$reference = (string) $request->payment_reference;

		if ( ! str_starts_with( $reference, $request->checkout_id . '-' ) ) {
			return PaymentResult::pending();
		}

		$transaction = $this->fetch_transaction( $reference );

		if ( $transaction instanceof Exception ) {
			return $transaction;
		}

		if ( $reference !== $this->text( $transaction['reference'] ?? '' ) || $request->checkout_id !== $this->checkout_id( $transaction ) ) {
			return $this->error( 'transaction_mismatch', smliser__( 'This transaction does not match the checkout.' ), 409 );
		}

		return $this->result( $transaction );
	}

	/*
	|----------
	| WEBHOOKS
	|----------
	*/

	public function handle_webhook( Request $request ) : array|Exception {
		$secret    = $this->get_credentials()['secret_key'];
		$signature = strtolower( $request->get_header( 'x-paystack-signature', '' ) );

		if ( '' === $secret || '' === $signature || ! hash_equals( hash_hmac( 'sha512', $request->getContent(), $secret ), $signature ) ) {
			return $this->error( 'bad_signature', smliser__( 'The Paystack webhook signature is invalid.' ), 401 );
		}

		try {
			$payload = json_decode( $request->getContent(), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $this->error( 'bad_body', smliser__( 'The Paystack webhook body is invalid JSON.' ), 400 );
		}

		if ( ! is_array( $payload ) || ! is_array( $payload['data'] ?? null ) ) {
			return $this->error( 'bad_body', smliser__( 'The Paystack webhook payload is invalid.' ), 400 );
		}

		$data = $payload['data'];

		return match ( $this->text( $payload['event'] ?? '' ) ) {
			'charge.success'         => $this->charge( $data ),
			'invoice.update'         => $this->invoice( $data ),
			'subscription.not_renew',
			'subscription.disable'   => $this->cancellation( $data ),
			'refund.processed'       => $this->refund( $data ),
			default                  => [],
		};
	}

	/**
	 * A successful charge: the first payment of a checkout.
	 *
	 * A subscription's later charges have Paystack's own references; their
	 * invoice.update webhook reports the renewal.
	 *
	 * @param array<string, mixed> $data
	 * @return list<PaymentEvent>|Exception
	 */
	private function charge( array $data ) : array|Exception {
		$reference = $this->text( $data['reference'] ?? '' );

		if ( 1 !== preg_match( self::CHECKOUT_REFERENCE, $reference ) ) {
			return [];
		}

		// Never trust the webhook body: read the transaction from the API.
		$transaction = $this->fetch_transaction( $reference );

		if ( $transaction instanceof Exception ) {
			return $transaction;
		}

		$checkout_id = $this->checkout_id( $transaction );

		if ( '' === $checkout_id ) {
			return [];
		}

		$result = $this->result( $transaction );

		if ( $result instanceof Exception ) {
			return $result;
		}

		return $result->is_paid()
			? [ PaymentEvent::paid( $checkout_id, $result->reference, $result->amount_minor, $result->currency, $result->subscription_reference, 'charge-' . $result->reference ) ]
			: [];
	}

	/**
	 * A subscription's invoice was settled: the buyer was charged again.
	 *
	 * @param array<string, mixed> $data
	 * @return list<PaymentEvent>|Exception
	 */
	private function invoice( array $data ) : array|Exception {
		$subscription = $this->text( is_array( $data['subscription'] ?? null ) ? ( $data['subscription']['subscription_code'] ?? '' ) : '' );
		$invoice      = $this->text( $data['invoice_code'] ?? '' );
		$reference    = $this->text( is_array( $data['transaction'] ?? null ) ? ( $data['transaction']['reference'] ?? '' ) : '' );

		if ( '' === $subscription || '' === $invoice || '' === $reference || true !== (bool) ( $data['paid'] ?? false ) ) {
			return [];
		}

		// The references of start_payment() are first payments, reported by charge.success.
		if ( 1 === preg_match( self::CHECKOUT_REFERENCE, $reference ) ) {
			return [];
		}

		$transaction = $this->fetch_transaction( $reference );

		if ( $transaction instanceof Exception ) {
			return $transaction;
		}

		if ( 'success' !== $this->text( $transaction['status'] ?? '' ) || '' === $this->text( $transaction['id'] ?? '' ) ) {
			return [];
		}

		$price = $this->price( $transaction );

		if ( $price instanceof Exception ) {
			return $price;
		}

		return [ PaymentEvent::renewed( $subscription, $this->text( $transaction['id'] ), $price->amount_minor, $price->currency, 'invoice-' . $invoice ) ];
	}

	/**
	 * A subscription will not renew (cancelled, or its last cycle is done).
	 *
	 * @param array<string, mixed> $data
	 * @return list<PaymentEvent>
	 */
	private function cancellation( array $data ) : array {
		$code = $this->text( $data['subscription_code'] ?? ( is_array( $data['subscription'] ?? null ) ? ( $data['subscription']['subscription_code'] ?? '' ) : '' ) );

		// Both webhooks share an event ID: the second is skipped.
		return '' === $code ? [] : [ PaymentEvent::cancelled( $code, 'subscription-cancelled-' . $code ) ];
	}

	/**
	 * A refund: revoke the license only when the whole charge was refunded.
	 *
	 * @param array<string, mixed> $data
	 * @return list<PaymentEvent>|Exception
	 */
	private function refund( array $data ) : array|Exception {
		$reference = $this->text( $data['transaction_reference'] ?? '' );

		if ( '' === $reference ) {
			return [];
		}

		$transaction = $this->fetch_transaction( $reference );

		if ( $transaction instanceof Exception ) {
			return $transaction;
		}

		$id       = $this->text( $transaction['id'] ?? '' );
		$charged  = (int) ( $transaction['amount'] ?? 0 );
		$refunded = (int) ( $data['amount'] ?? 0 );
		$whole    = 'reversed' === $this->text( $transaction['status'] ?? '' ) || ( $charged > 0 && $refunded >= $charged );

		return ( '' === $id || ! $whole )
			? []
			: [ PaymentEvent::refunded( $id, 'refund-' . $this->text( $data['refund_reference'] ?? $reference ) ) ];
	}

	/*
	|---------------
	| SUBSCRIPTIONS
	|---------------
	*/

	public function cancel_subscription( string $subscription_reference ) : true|Exception {
		if ( 1 !== preg_match( '/^SUB_[A-Za-z0-9]{1,40}$/', $subscription_reference ) ) {
			return $this->error( 'unknown_subscription', smliser__( 'The Paystack subscription is unknown.' ), 404 );
		}

		$response = $this->api( 'GET', 'subscription/' . $subscription_reference );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$subscription = is_array( $response['data'] ?? null ) ? $response['data'] : [];

		// Already stopped, or about to be: nothing to do.
		if ( in_array( $this->text( $subscription['status'] ?? '' ), [ 'cancelled', 'completed', 'non-renewing' ], true ) ) {
			return true;
		}

		$token = $this->text( $subscription['email_token'] ?? '' );

		if ( '' === $token ) {
			return $this->error( 'subscription_token_missing', smliser__( 'Paystack did not return the subscription token.' ), 502 );
		}

		$response = $this->api( 'POST', 'subscription/disable', [ 'code' => $subscription_reference, 'token' => $token ] );

		return $response instanceof Exception ? $response : true;
	}

	/**
	 * A Paystack plan for an amount, currency and interval; created once per mode.
	 *
	 * @return array{code: string, id: int}|Exception
	 */
	private function plan( Price $price, string $interval, string $name ) : array|Exception {
		$key   = $this->plan_key( $price, $interval );
		$plans = MonetizationRegistry::get_option( self::get_id(), self::PLANS_OPTION );
		$plans = is_array( $plans ) ? $plans : [];
		$known = $plans[ $key ] ?? null;

		if ( is_array( $known ) && is_string( $known['code'] ?? null ) && is_int( $known['id'] ?? null ) ) {
			return [ 'code' => $known['code'], 'id' => $known['id'] ];
		}

		$response = $this->api( 'POST', 'plan', [
			'name'     => sprintf( '%s (%s %s / %s)', $name, $price->currency, $price->to_decimal(), $interval ),
			'interval' => $interval,
			'amount'   => $this->to_paystack_amount( $price ),
			'currency' => $price->currency,
		] );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$code = $this->text( $response['data']['plan_code'] ?? '' );
		$id   = (int) ( $response['data']['id'] ?? 0 );

		if ( '' === $code || $id < 1 ) {
			return $this->error( 'plan_not_created', smliser__( 'Paystack did not create the plan.' ), 502 );
		}

		$plans[ $key ] = [ 'code' => $code, 'id' => $id ];
		MonetizationRegistry::update_option( self::get_id(), self::PLANS_OPTION, $plans );

		return [ 'code' => $code, 'id' => $id ];
	}

	private function forget_plan( Price $price, string $interval ) : void {
		$plans = MonetizationRegistry::get_option( self::get_id(), self::PLANS_OPTION );

		if ( is_array( $plans ) && isset( $plans[ $this->plan_key( $price, $interval ) ] ) ) {
			unset( $plans[ $this->plan_key( $price, $interval ) ] );
			MonetizationRegistry::update_option( self::get_id(), self::PLANS_OPTION, $plans );
		}
	}

	/** Test and live mode have separate plans. */
	private function plan_key( Price $price, string $interval ) : string {
		return sprintf( '%s|%s|%d|%s', $this->test_mode ? 'test' : 'live', $price->currency, $price->amount_minor, $interval );
	}

	/**
	 * The subscription a plan payment created.
	 *
	 * Paystack creates it just after the charge. It is found by customer and
	 * plan, among those created since the payment.
	 *
	 * @param array<string, mixed> $transaction
	 * @return string|Exception|null The subscription code; null when it does not exist yet.
	 */
	private function subscription_for( array $transaction ) : string|Exception|null {
		$customer = (int) ( is_array( $transaction['customer'] ?? null ) ? ( $transaction['customer']['id'] ?? 0 ) : 0 );
		$plan_id  = (int) ( $this->meta( $transaction )['smliser_plan_id'] ?? 0 );

		if ( $customer < 1 || $plan_id < 1 ) {
			return $this->error( 'subscription_unknown', smliser__( 'Paystack did not say which subscription this payment started.' ), 502 );
		}

		$response = $this->api( 'GET', 'subscription', [ 'customer' => $customer, 'plan' => $plan_id, 'perPage' => 10 ] );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$since = $this->time( $this->text( $transaction['paid_at'] ?? ( $transaction['paidAt'] ?? '' ) ) )?->modify( '-5 minutes' );
		$found = null;
		$at    = null;

		foreach ( is_array( $response['data'] ?? null ) ? $response['data'] : [] as $subscription ) {
			$code    = is_array( $subscription ) ? $this->text( $subscription['subscription_code'] ?? '' ) : '';
			$created = is_array( $subscription ) ? $this->time( $this->text( $subscription['createdAt'] ?? '' ) ) : null;

			if ( '' === $code || null === $created || ( null !== $since && $created < $since ) ) {
				continue;
			}

			if ( null === $at || $created > $at ) {
				$found = $code;
				$at    = $created;
			}
		}

		return $found;
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * What Paystack knows about a transaction.
	 *
	 * @return array<string, mixed>|Exception
	 */
	private function fetch_transaction( string $reference ) : array|Exception {
		$response = $this->api( 'GET', 'transaction/verify/' . $reference );

		if ( $response instanceof Exception ) {
			return $response;
		}

		return is_array( $response['data'] ?? null )
			? $response['data']
			: $this->error( 'paystack_error', smliser__( 'An unexpected error has occurred' ), 503 );
	}

	/**
	 * What a verified transaction means for its purchase.
	 *
	 * @param array<string, mixed> $transaction
	 */
	private function result( array $transaction ) : PaymentResult|Exception {
		$status = $this->text( $transaction['status'] ?? '' );

		if ( 'abandoned' === $status ) {
			return PaymentResult::none();
		}

		if ( in_array( $status, [ 'failed', 'reversed' ], true ) ) {
			return PaymentResult::failed( $this->text( $transaction['gateway_response'] ?? '' ) ?: smliser__( 'Transaction was not successful.' ) );
		}

		if ( 'success' !== $status ) {
			return PaymentResult::pending();
		}

		$price = $this->price( $transaction );

		if ( $price instanceof Exception ) {
			return $price;
		}

		$subscription = '';

		if ( 1 === (int) ( $this->meta( $transaction )['smliser_recurring'] ?? 0 ) ) {
			$subscription = $this->subscription_for( $transaction );

			if ( $subscription instanceof Exception ) {
				return $subscription;
			}

			if ( null === $subscription ) {
				$paid_at = $this->time( $this->text( $transaction['paid_at'] ?? ( $transaction['paidAt'] ?? '' ) ) );

				// Paystack is slow to create it: ask again. After a while, issue the license
				// anyway; the buyer renews by hand.
				if ( null === $paid_at || new DateTimeImmutable() < $paid_at->modify( '+' . self::SUBSCRIPTION_WAIT ) ) {
					return $this->error( 'subscription_pending', smliser__( 'Paystack has not created the subscription for this payment yet.' ), 503 );
				}

				$subscription = '';
			}
		}

		return PaymentResult::paid( $this->text( $transaction['id'] ?? '' ), $price->amount_minor, $price->currency, $subscription );
	}

	/**
	 * What a transaction charged, as the purchase's price.
	 *
	 * With fees passed to the buyer, `amount` includes them; `requested_amount`
	 * is the price. Renewals may not have a `requested_amount`.
	 *
	 * @param array<string, mixed> $transaction
	 */
	private function price( array $transaction ) : Price|Exception {
		$charged   = (int) ( $transaction['amount'] ?? 0 );
		$requested = (int) ( $transaction['requested_amount'] ?? 0 );

		return $this->from_paystack_amount( $requested > 0 ? min( $requested, $charged ) : $charged, strtoupper( $this->text( $transaction['currency'] ?? '' ) ) );
	}

	/**
	 * The checkout a transaction belongs to, or '' when it is not one start_payment() made.
	 *
	 * @param array<string, mixed> $transaction
	 */
	private function checkout_id( array $transaction ) : string {
		if ( 1 !== preg_match( self::CHECKOUT_REFERENCE, $this->text( $transaction['reference'] ?? '' ), $match ) ) {
			return '';
		}

		$from_meta = $this->text( $this->meta( $transaction )['smliser_checkout_id'] ?? '' );

		return '' === $from_meta || $from_meta === $match[1] ? $match[1] : '';
	}

	/**
	 * A transaction's metadata, which Paystack may return as JSON text.
	 *
	 * @param array<string, mixed> $transaction
	 * @return array<string, mixed>
	 */
	private function meta( array $transaction ) : array {
		$meta = $transaction['metadata'] ?? null;

		if ( is_string( $meta ) ) {
			$meta = json_decode( $meta, true );
		}

		return is_array( $meta ) ? $meta : [];
	}

	private function time( string $value ) : ?DateTimeImmutable {
		try {
			return '' === $value ? null : new DateTimeImmutable( $value );
		} catch ( \Throwable ) {
			return null;
		}
	}

	private function api( string $method, string $path, array $data = [] ) : array|Exception {
		$credentials = $this->get_credentials();

		if ( '' === $credentials['secret_key'] ) {
			return $this->error( 'not_configured', smliser__( 'Paystack is not configured.' ), 503 );
		}

		$url = URL::from( static::API_URL )->append_path( $path );

		$http_request = new HttpRequest(
			method: $method,
			url: ( 'GET' === $method && [] !== $data ? $url->add_query_params( $data ) : $url )->url(),
			headers: [
				'Authorization' => \sprintf( 'Bearer %s', $credentials['secret_key'] ),
				'Cache-Control' => 'no-cache',
			],
			verify_ssl: true,
			timeout: 30
		);

		if ( 'GET' !== $method ) {
			$http_request = $http_request->with_json( $data );
		}

		try {
			$response = $this->http_client->send( $http_request );
		} catch ( HttpTimeoutException $e ) {
			return $this->error( 'http_timeout', smliser__( 'Provider API timed out' ), 503 );
		} catch ( HttpRequestException $e ) {
			\smliser_log_error( $e, true );
			return $this->error( 'unexpected_error', smliser__( 'An unexpected error occurred, contact us if this issue persists.' ), 503 );
		}

		$body = $response->json();

		if ( ! $response->is_success() || ! is_array( $body ) || true !== ( $body['status'] ?? false ) ) {
			$message = is_array( $body ) ? $this->text( $body['message'] ?? '' ) : '';

			return $this->error(
				'paystack_api_error',
				'' !== $message ? $message : smliser__( 'Paystack rejected the request.' ),
				$response->is_server_error() ? 503 : 400
			);
		}

		return $body;
	}

	/** Paystack takes the amount in the currency's subunit; XOF too, although it has none. */
	private function to_paystack_amount( Price $price ) : int {
		return 'XOF' === $price->currency ? $price->amount_minor * 100 : $price->amount_minor;
	}

	private function from_paystack_amount( int $amount, string $currency ) : Price|Exception {
		if ( 'XOF' === $currency ) {
			if ( 0 !== $amount % 100 ) {
				return $this->error( 'conversion_error', smliser__( 'Unexpected fractional XOF amount.' ), 503 );
			}

			$amount = intdiv( $amount, 100 );
		}

		try {
			return new Price( $amount, $currency );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'conversion_error', smliser__( 'Paystack returned an amount that cannot be read.' ), 502 );
		}
	}
}
