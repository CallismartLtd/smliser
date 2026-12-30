<?php
/**
 * Flutterwave monetization provider.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use Callismart\Http\HttpClient;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Currencies;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Providers\PaymentWebhookInterface;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use Throwable;

/**
 * Takes payments on the checkout page with Flutterwave's inline modal.
 *
 * - start_payment() answers a widget step: the extension's checkout.js
 *   (published from assets/ with the extension's other files) opens
 *   the modal with the tier's price in the chosen currency. Recurring
 *   purchases use a Flutterwave payment plan for that amount, currency and
 *   interval; the provider creates the plan the first time it is needed.
 * - verify_payment() asks Flutterwave's API about the transaction (by the
 *   ID the modal reported, or by the purchase's tx_ref) and reports what
 *   was paid. The server compares it with the quote.
 * - handle_webhook() checks the `verif-hash` header, verifies each charge
 *   with the API, and reports payments, renewals, full refunds and
 *   cancelled subscriptions as PaymentEvents.
 * - cancel_subscription() stops a buyer's payment plan.
 */
final class FlutterwaveProvider implements PaymentWebhookInterface, SubscriptionProviderInterface {

	private const API_URL = 'https://api.flutterwave.com/v3';

	/** The extension's version; busts browser caches of its published assets. */
	private const VERSION = '1.0.0';

	private const REQUEST_TIMEOUT = 15;

	/** The currencies Flutterwave can charge. */
	private const CURRENCIES = [ 'NGN', 'USD', 'GHS', 'KES', 'ZAR', 'EUR', 'GBP', 'UGX', 'TZS', 'RWF', 'XAF', 'XOF', 'ZMW', 'MWK', 'EGP' ];

	/** Option holding the payment plans created so far: "amount|currency|interval" => plan ID. */
	private const PLANS_OPTION = 'payment_plans';

	/** Flutterwave intervals for license terms: "<unit>:<length>" => interval. */
	private const INTERVALS = [
		'day:1'   => 'daily',
		'day:7'   => 'weekly',
		'month:1' => 'monthly',
		'month:3' => 'quarterly',
		'month:6' => 'bi-anually',
		'year:1'  => 'yearly',
	];

	private string $public_key  = '';
	private string $secret_key  = '';
	private string $secret_hash = '';

	/** @var list<string>|null The currencies chosen in the settings; null means all supported. */
	private ?array $currencies = null;

	public function __construct(
		private HttpClient $http,
		private URLManager $urlmanager,
		private SalesUrls $urls
	) {}

	public static function get_id() : string {
		return 'flutterwave';
	}

	public static function get_name() : string {
		return 'Flutterwave';
	}

	/**
	 * Published from assets/ to the public extensions folder.
	 */
	public function get_icon() : ?URL {
		return $this->urlmanager->extensions_url( 'flutterwave/icon.png', [ 'version' => self::VERSION ] );
	}

	public function get_description() : string {
		return smliser__( 'Cards, bank transfer and mobile money' );
	}

	/*
	|----------
	| SETTINGS
	|----------
	*/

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
			'currencies' => [
				'type'        => 'select',
				'label'       => smliser__( 'Flutterwave Currencies' ),
				'default'     => self::CURRENCIES,
				'description' => smliser__( 'The currencies buyers can pay in with Flutterwave. Leave all unselected to offer every supported currency.' ),
				'required'    => false,
				'options'     => self::currency_options(),
				'attr'        => [
					'multiple' => true,
				],
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->public_key  = trim( $this->text( $settings['public_key'] ?? '' ) );
		$this->secret_key  = trim( $this->text( $settings['secret_key'] ?? '' ) );
		$this->secret_hash = trim( $this->text( $settings['secret_hash'] ?? '' ) );

		$currencies       = $this->normalize_currencies( $settings['currencies'] ?? null );
		$this->currencies = [] === $currencies ? self::CURRENCIES : $currencies;
	}

	/**
	 * Flutterwave needs nothing per tier: the price is the tier's.
	 */
	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		return [];
	}

	public function is_ready() : bool {
		return '' !== $this->public_key && '' !== $this->secret_key && '' !== $this->secret_hash;
	}

	public function get_currencies() : array {
		return $this->currencies ?? self::CURRENCIES;
	}

	public function supports_recurring() : bool {
		return true;
	}

	/*
	|----------
	| PAYMENTS
	|----------
	*/

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		if ( ! $this->is_ready() ) {
			return $this->error( 'not_configured', smliser__( 'Flutterwave is not configured.' ), 503 );
		}

		$amount = $this->decimal( $request->amount_minor, $request->currency );

		if ( null === $amount ) {
			return $this->error( 'invalid_amount', smliser__( 'The amount cannot be charged with Flutterwave.' ), 422 );
		}

		try {
			// A new reference per attempt: Flutterwave refuses a tx_ref twice.
			$tx_ref = sprintf( '%s-%s', $request->checkout_id, bin2hex( random_bytes( 4 ) ) );
		} catch ( Throwable $e ) {
			return $this->error( 'reference_unavailable', smliser__( 'Could not create a checkout reference.' ), 503 );
		}

		$config = [
			'public_key'     => $this->public_key,
			'tx_ref'         => $tx_ref,
			'amount'         => $amount,
			'currency'       => $request->currency,
			'customer'       => [ 'email' => $request->buyer_email, 'name' => $request->buyer_name ],
			'customizations' => [ 'title' => $request->app_name, 'description' => $request->tier_name ],
			'meta'           => [ 'smliser_checkout_id' => $request->checkout_id ],
		];

		$interval = self::INTERVALS[ $request->term_unit . ':' . $request->term_length ] ?? null;

		// A term Flutterwave cannot bill is charged once; the buyer renews by hand.
		if ( $request->recurring && null !== $interval ) {
			$plan = $this->payment_plan( $amount, $request->currency, $interval, $request->tier_name );

			if ( $plan instanceof Exception ) {
				return $plan;
			}

			$config['payment_plan']              = $plan;
			$config['meta']['smliser_recurring'] = 1;
		}

		return PaymentStep::widget( $this->urlmanager->extensions_url( 'flutterwave/checkout.js', [ 'version' => self::VERSION ] )->url(), $config, $tx_ref );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		$transaction_id = $this->text( $hint['transaction_id'] ?? '' );

		if ( 1 === preg_match( '/^\d{1,20}$/', $transaction_id ) ) {
			$response = $this->api( 'GET', '/transactions/' . $transaction_id . '/verify' );
		} elseif ( str_starts_with( $request->payment_reference, $request->checkout_id . '-' ) ) {
			$response = $this->api( 'GET', '/transactions/verify_by_reference', [ 'tx_ref' => $request->payment_reference ] );
		} elseif ( 1 === preg_match( '/^\d{1,20}$/', $request->payment_reference ) ) {
			$response = $this->api( 'GET', '/transactions/' . $request->payment_reference . '/verify' );
		} else {
			return PaymentResult::pending();
		}

		if ( $response instanceof Exception ) {
			// No transaction yet for this reference: the buyer has not paid.
			return 400 === ( $response->get_error_data()['status'] ?? 0 ) ? PaymentResult::none() : $response;
		}

		$transaction = is_array( $response['data'] ?? null ) ? $response['data'] : [];

		if ( $this->checkout_id( $transaction ) !== $request->checkout_id ) {
			return $this->error( 'transaction_mismatch', smliser__( 'The Flutterwave transaction belongs to another checkout.' ), 409 );
		}

		return $this->result( $transaction );
	}

	/*
	|----------
	| WEBHOOKS
	|----------
	*/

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

		// Refund notifications have their own flat shape.
		if ( isset( $payload['TransactionId'] ) ) {
			return $this->refund( $payload );
		}

		$data = is_array( $payload['data'] ?? null ) ? $payload['data'] : null;

		if ( null === $data ) {
			return $this->error( 'bad_body', smliser__( 'The Flutterwave webhook payload is invalid.' ), 400 );
		}

		return match ( $this->text( $payload['event'] ?? '' ) ) {
			'charge.completed'       => $this->charge( $data ),
			'subscription.cancelled' => $this->cancellation( $data ),
			default                  => [],
		};
	}

	/**
	 * A charge: the first payment of a checkout, or a subscription's later charge.
	 *
	 * @param array<string, mixed> $data
	 * @return list<PaymentEvent>|Exception
	 */
	private function charge( array $data ) : array|Exception {
		$transaction_id = $this->text( $data['id'] ?? '' );

		if ( 1 !== preg_match( '/^\d{1,20}$/', $transaction_id ) ) {
			return $this->error( 'bad_charge', smliser__( 'The charge webhook is missing its transaction ID.' ), 400 );
		}

		// Never trust the webhook body: read the transaction from the API.
		$response = $this->api( 'GET', '/transactions/' . $transaction_id . '/verify' );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$transaction = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$status      = strtolower( $this->text( $transaction['status'] ?? '' ) );
		$checkout_id = $this->checkout_id( $transaction );
		$event_id    = 'charge-' . $transaction_id;

		if ( '' !== $checkout_id ) {
			if ( 'failed' === $status ) {
				return [ PaymentEvent::failed( $checkout_id, $event_id ) ];
			}

			$result = $this->result( $transaction );

			if ( $result instanceof Exception ) {
				return $result;
			}

			return $result->is_paid()
				? [ PaymentEvent::paid( $checkout_id, $result->reference, $result->amount_minor, $result->currency, $result->subscription_reference, $event_id ) ]
				: [];
		}

		// No checkout ID: a payment plan charging again.
		if ( 'successful' !== $status ) {
			return [];
		}

		$subscription = $this->subscription_for( $transaction_id );

		if ( $subscription instanceof Exception || '' === $subscription ) {
			return $subscription instanceof Exception ? $subscription : [];
		}

		$price = $this->price( $transaction );

		return null === $price ? [] : [ PaymentEvent::renewed( $subscription, $transaction_id, $price->amount_minor, $price->currency, $event_id ) ];
	}

	/**
	 * A subscription was cancelled at Flutterwave.
	 *
	 * @param array<string, mixed> $data
	 * @return list<PaymentEvent>
	 */
	private function cancellation( array $data ) : array {
		$id = $this->text( $data['id'] ?? '' );

		return '' === $id ? [] : [ PaymentEvent::cancelled( $id, 'subscription-cancelled-' . $id ) ];
	}

	/**
	 * A refund: revoke the license only when the whole charge was refunded.
	 *
	 * @param array<string, mixed> $payload
	 * @return list<PaymentEvent>|Exception
	 */
	private function refund( array $payload ) : array|Exception {
		$transaction_id = $this->text( $payload['TransactionId'] ?? '' );

		if ( ! str_starts_with( strtolower( $this->text( $payload['status'] ?? '' ) ), 'completed' ) ) {
			return [];
		}

		if ( 1 !== preg_match( '/^\d{1,20}$/', $transaction_id ) ) {
			return $this->error( 'bad_refund', smliser__( 'The refund webhook is missing its transaction ID.' ), 400 );
		}

		$response = $this->api( 'GET', '/transactions/' . $transaction_id . '/verify' );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$transaction = is_array( $response['data'] ?? null ) ? $response['data'] : [];
		$charged     = $this->price( $transaction );
		$refunded    = null === $charged ? null : Price::from_decimal( $this->text( $payload['AmountRefunded'] ?? '' ), $charged->currency );

		if ( null === $charged || null === $refunded || $refunded->amount_minor < $charged->amount_minor ) {
			return [];
		}

		return [ PaymentEvent::refunded( $transaction_id, 'refund-' . $this->text( $payload['id'] ?? $transaction_id ) ) ];
	}

	/*
	|---------------
	| SUBSCRIPTIONS
	|---------------
	*/

	public function cancel_subscription( string $subscription_reference ) : true|Exception {
		if ( 1 !== preg_match( '/^\d{1,20}$/', $subscription_reference ) ) {
			return $this->error( 'unknown_subscription', smliser__( 'The Flutterwave subscription is unknown.' ), 404 );
		}

		$response = $this->api( 'PUT', '/subscriptions/' . $subscription_reference . '/cancel' );

		return $response instanceof Exception ? $response : true;
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * The supported currencies with their names, for the admin picker.
	 *
	 * @return array<string, string>
	 */
	private static function currency_options() : array {
		$all     = Currencies::options();
		$options = [];

		foreach ( self::CURRENCIES as $code ) {
			$options[ $code ] = $all[ $code ] ?? $code;
		}

		return $options;
	}

	/**
	 * Keep only supported currency codes, uppercased and in supported order.
	 *
	 * @param mixed $value The saved currencies setting.
	 * @return list<string>
	 */
	private function normalize_currencies( mixed $value ) : array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		}

		if ( ! is_array( $value ) ) {
			return [];
		}

		$selected = [];

		foreach ( $value as $code ) {
			if ( ! is_scalar( $code ) ) {
				continue;
			}

			$code = strtoupper( trim( (string) $code ) );

			if ( in_array( $code, self::CURRENCIES, true ) ) {
				$selected[ $code ] = true;
			}
		}

		return array_values( array_intersect( self::CURRENCIES, array_keys( $selected ) ) );
	}

	/**
	 * What a verified transaction says was paid.
	 *
	 * @param array<string, mixed> $transaction
	 * @return PaymentResult|Exception
	 */
	private function result( array $transaction ) : PaymentResult|Exception {
		$status = strtolower( $this->text( $transaction['status'] ?? '' ) );

		if ( 'failed' === $status ) {
			return PaymentResult::failed( smliser__( 'Flutterwave reports the payment failed.' ) );
		}

		if ( 'successful' !== $status ) {
			return PaymentResult::pending();
		}

		$price = $this->price( $transaction );

		if ( null === $price ) {
			return $this->error( 'bad_transaction', smliser__( 'Flutterwave returned a transaction without a readable amount.' ), 502 );
		}

		$transaction_id = $this->text( $transaction['id'] ?? '' );
		$subscription   = $this->is_recurring( $transaction ) ? $this->subscription_for( $transaction_id ) : '';

		if ( $subscription instanceof Exception ) {
			return $subscription;
		}

		// Flutterwave creates the subscription shortly after the charge.
		if ( $this->is_recurring( $transaction ) && '' === $subscription ) {
			return $this->error( 'subscription_pending', smliser__( 'Flutterwave has not returned the subscription for this payment yet.' ), 503 );
		}

		return PaymentResult::paid( $transaction_id, $price->amount_minor, $price->currency, $subscription );
	}

	/**
	 * The amount a transaction charged.
	 *
	 * @param array<string, mixed> $transaction
	 * @return Price|null
	 */
	private function price( array $transaction ) : ?Price {
		return Price::from_decimal( $this->text( $transaction['amount'] ?? '' ), $this->text( $transaction['currency'] ?? '' ) );
	}

	/**
	 * Whether a transaction was started on a payment plan by start_payment().
	 *
	 * @param array<string, mixed> $transaction
	 * @return bool
	 */
	private function is_recurring( array $transaction ) : bool {
		$meta = $this->meta( $transaction );

		return 1 === (int) ( $meta['smliser_recurring'] ?? 0 );
	}

	/**
	 * A transaction's metadata, which Flutterwave may return as JSON text.
	 *
	 * @param array<string, mixed> $transaction
	 * @return array<string, mixed>
	 */
	private function meta( array $transaction ) : array {
		$meta = $transaction['meta'] ?? null;

		if ( is_string( $meta ) ) {
			$meta = json_decode( $meta, true );
		}

		return is_array( $meta ) ? $meta : [];
	}

	/**
	 * The server's checkout ID a transaction was made for; empty when none.
	 *
	 * @param array<string, mixed> $transaction
	 * @return string
	 */
	private function checkout_id( array $transaction ) : string {
		$from_meta = $this->text( $this->meta( $transaction )['smliser_checkout_id'] ?? '' );
		$tx_ref    = $this->text( $transaction['tx_ref'] ?? '' );

		// Only start_payment()'s references name a checkout: a payment plan's later
		// charges get references from Flutterwave and may copy the first charge's meta.
		if ( 1 !== preg_match( '/^([a-f0-9]{32})-[a-f0-9]{8}$/', $tx_ref, $match ) ) {
			return '';
		}

		return '' === $from_meta || $from_meta === $match[1] ? $match[1] : '';
	}

	/**
	 * The subscription a transaction started or charged, or '' when none.
	 *
	 * @param string $transaction_id
	 * @return string|Exception
	 */
	private function subscription_for( string $transaction_id ) : string|Exception {
		$response = $this->api( 'GET', '/subscriptions', [ 'transaction_id' => $transaction_id ] );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$data = $response['data'] ?? [];
		$list = is_array( $data ) ? ( isset( $data['id'] ) ? [ $data ] : array_values( array_filter( $data, 'is_array' ) ) ) : [];

		if ( count( $list ) > 1 ) {
			return $this->error( 'subscription_ambiguous', smliser__( 'Flutterwave returned multiple subscriptions for one transaction.' ), 503 );
		}

		return $this->text( $list[0]['id'] ?? '' );
	}

	/**
	 * A payment plan for an amount, currency and interval; created once.
	 *
	 * @return int|Exception The plan ID.
	 */
	private function payment_plan( string $amount, string $currency, string $interval, string $name ) : int|Exception {
		$key   = implode( '|', [ $amount, $currency, $interval ] );
		$plans = MonetizationRegistry::get_option( self::get_id(), self::PLANS_OPTION );
		$plans = is_array( $plans ) ? $plans : [];

		if ( isset( $plans[ $key ] ) && (int) $plans[ $key ] > 0 ) {
			return (int) $plans[ $key ];
		}

		$response = $this->api( 'POST', '/payment-plans', [
			'name'     => sprintf( '%s (%s %s %s)', $name, $amount, $currency, $interval ),
			'amount'   => $amount,
			'currency' => $currency,
			'interval' => $interval,
		] );

		if ( $response instanceof Exception ) {
			return $response;
		}

		$id = (int) ( $response['data']['id'] ?? 0 );

		if ( $id < 1 ) {
			return $this->error( 'plan_not_created', smliser__( 'Flutterwave did not create the payment plan.' ), 502 );
		}

		$plans[ $key ] = $id;
		MonetizationRegistry::update_option( self::get_id(), self::PLANS_OPTION, $plans );

		return $id;
	}

	/**
	 * An amount in minor units as Flutterwave reads it: a decimal string.
	 */
	private function decimal( int $amount_minor, string $currency ) : ?string {
		try {
			return ( new Price( $amount_minor, $currency ) )->to_decimal();
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Call Flutterwave's API.
	 *
	 * @param string               $method GET, POST or PUT.
	 * @param string               $path
	 * @param array<string, mixed> $data   Query (GET) or JSON body.
	 * @return array<string, mixed>|Exception Status 400 for a refused request, 503 when a retry could pass.
	 */
	private function api( string $method, string $path, array $data = [] ) : array|Exception {
		if ( '' === $this->secret_key ) {
			return $this->error( 'not_configured', smliser__( 'Flutterwave is not configured.' ), 503 );
		}

		$headers = [ 'Authorization' => 'Bearer ' . $this->secret_key, 'Accept' => 'application/json' ];
		$options = [ 'timeout' => self::REQUEST_TIMEOUT, 'max_redirects' => 0 ];
		$url     = self::API_URL . $path;

		try {
			$response = match ( $method ) {
				'GET'   => $this->http->get( $url . ( [] === $data ? '' : '?' . http_build_query( $data ) ), $headers, $options ),
				'POST'  => $this->http->post_json( $url, $data, $headers, $options ),
				'PUT'   => $this->http->put( $url, (string) json_encode( $data ), $headers + [ 'Content-Type' => 'application/json' ], $options ),
				default => throw new \InvalidArgumentException( 'Unsupported Flutterwave API method.' ),
			};
		} catch ( Throwable $e ) {
			return $this->error( 'flutterwave_unreachable', smliser__( 'Could not reach Flutterwave. Try again later.' ), 503 );
		}

		$body = $response->json();

		if ( ! $response->is_success() || ! is_array( $body ) || 'success' !== strtolower( $this->text( $body['status'] ?? '' ) ) ) {
			$message = is_array( $body ) ? $this->text( $body['message'] ?? '' ) : '';

			return $this->error(
				'flutterwave_api_error',
				'' !== $message ? $message : smliser__( 'Flutterwave rejected the request.' ),
				$response->is_server_error() ? 503 : 400
			);
		}

		return $body;
	}

	private function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	private function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
