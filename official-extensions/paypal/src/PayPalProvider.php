<?php
/**
 * PayPal monetization provider.
 */

declare( strict_types = 1 );

namespace SmliserPayPal;

use Callismart\Http\Exceptions\HttpRequestException;
use Callismart\Http\Exceptions\HttpTimeoutException;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpRequest;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\Providers\PaymentWebhookInterface;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

final class PayPalProvider implements PaymentWebhookInterface, SubscriptionProviderInterface {

	private const LIVE_URL = 'https://api-m.paypal.com';
	private const SANDBOX_URL = 'https://api-m.sandbox.paypal.com';
	private const PLANS_OPTION = 'plans';

	/**
	 * Currencies PayPal charges. INR was dropped: PayPal limits it to
	 * India-based accounts and it is no longer on the global list. CNY, MYR and
	 * PHP were added (CNY and MYR are accepted for in-country accounts). Every
	 * code here is in Currencies::CODES.
	 *
	 * @var list<string>
	 */
	private const CURRENCIES = [ 'AUD', 'BRL', 'CAD', 'CNY', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'JPY', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'SEK', 'SGD', 'THB', 'TWD', 'USD' ];

	private string $client_id = '';
	private string $client_secret = '';
	private string $webhook_id = '';
	private bool $sandbox = true;
	private string $token = '';

	public function __construct(
		private HttpClient $http,
		private URLManager $urlmanager,
		private SalesUrls $urls
	) {}

	public static function get_id() : string {
		return 'paypal';
	}

	public static function get_name() : string {
		return 'PayPal';
	}

	public function get_icon() : ?URL {
		return null;
	}

	public function get_description() : string {
		return smliser__( 'PayPal, cards and local payment methods' );
	}

	public function get_settings_schema() : array {
		return [
			'client_id' => [
				'type' => 'text',
				'label' => smliser__( 'PayPal Client ID' ),
				'description' => smliser__( 'The REST app client ID from your PayPal developer dashboard.' ),
				'default' => '',
				'required' => true,
			],
			'client_secret' => [
				'type' => 'password',
				'label' => smliser__( 'PayPal Client Secret' ),
				'default' => '',
				'required' => true,
			],
			'webhook_id' => [
				'type' => 'text',
				'label' => smliser__( 'PayPal Webhook ID' ),
				/* translators: %s: webhook URL. */
				'description' => sprintf( smliser__( 'Register this webhook URL in PayPal: %s' ), $this->urls->webhook_url( self::get_id() )->url() ),
				'default' => '',
				'required' => true,
			],
			'sandbox' => [
				'type' => 'checkbox',
				'label' => smliser__( 'Sandbox mode' ),
				'description' => smliser__( 'Use PayPal sandbox instead of live payments.' ),
				'default' => true,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->client_id     = trim( $this->text( $settings['client_id'] ?? '' ) );
		$this->client_secret = trim( $this->text( $settings['client_secret'] ?? '' ) );
		$this->webhook_id    = trim( $this->text( $settings['webhook_id'] ?? '' ) );
		$this->sandbox       = $this->sandbox_mode( $settings['sandbox'] ?? null );
		$this->token         = '';
	}

	/**
	 * The sandbox flag as a bool. Core saves an unchecked checkbox as '' and a
	 * checked one as '1'; a setting that was never saved is null and keeps the
	 * schema's default (true). '' / '0' / false must not read as true (P11).
	 */
	private function sandbox_mode( mixed $value ) : bool {
		if ( null === $value ) {
			return true;
		}

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return ! in_array( strtolower( trim( $value ) ), [ '', '0', 'false', 'off', 'no' ], true );
		}

		return (bool) $value;
	}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		return [];
	}

	public function is_ready() : bool {
		return '' !== $this->client_id && '' !== $this->client_secret && '' !== $this->webhook_id;
	}

	public function get_currencies() : array {
		return self::CURRENCIES;
	}

	public function supports_recurring() : bool {
		return true;
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		if ( ! $this->is_ready() ) {
			return $this->error( 'not_configured', smliser__( 'PayPal is not configured.' ), 503 );
		}

		try {
			$price = new Price( $request->amount_minor, $request->currency );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'invalid_amount', smliser__( 'The amount cannot be charged with PayPal.' ), 422 );
		}

		$amount = $this->format_amount( $price );

		if ( $amount instanceof Exception ) {
			return $amount;
		}

		if ( $request->recurring ) {
			$plan = $this->plan( $price, $amount, $request->term_unit, $request->term_length, $request->tier_name );

			if ( $plan instanceof Exception ) {
				return $plan;
			}

			$body = [
				'plan_id' => $plan,
				'quantity' => '1',
				'application_context' => [
					'brand_name' => $request->app_name,
					'user_action' => 'SUBSCRIBE_NOW',
					'return_url' => $request->return_url,
					'cancel_url' => $request->return_url,
				],
				'custom_id' => $request->checkout_id,
			];
			$response = $this->api( 'POST', '/v1/billing/subscriptions', $body );
		} else {
			$response = $this->api( 'POST', '/v2/checkout/orders', [
				'intent' => 'CAPTURE',
				'purchase_units' => [ [
					'custom_id' => $request->checkout_id,
					'description' => $request->tier_name,
					'amount' => [ 'currency_code' => $price->currency, 'value' => $amount ],
				] ],
				'application_context' => [
					'brand_name' => $request->app_name,
					'user_action' => 'PAY_NOW',
					'return_url' => $request->return_url,
					'cancel_url' => $request->return_url,
				],
			] );
		}

		if ( $response instanceof Exception ) {
			return $response;
		}

		$id   = $this->text( $response['id'] ?? '' );
		$link = $this->approval_link( $response['links'] ?? [] );

		if ( '' === $id || '' === $link ) {
			return $this->error( 'paypal_error', smliser__( 'PayPal did not return an approval link.' ), 502 );
		}

		// The buyer pays in the panel (assets/checkout.js); the approval URL is
		// the fallback when there is no panel or the SDK will not load (P10).
		return PaymentStep::widget(
			$this->urlmanager->extensions_url( 'paypal/checkout.js' )->url(),
			[
				'client_id'    => $this->client_id,
				'currency'     => $price->currency,
				'kind'         => $request->recurring ? 'subscription' : 'order',
				( $request->recurring ? 'subscription_id' : 'order_id' ) => $id,
				'approval_url' => $link,
			],
			$id
		);
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		// The purchase's own reference first; the widget's hint is only a fallback (P6).
		$reference = $this->text( $request->payment_reference );

		if ( '' === $reference ) {
			$reference = $this->text( $hint['paypal_order_id'] ?? $hint['paypal_subscription_id'] ?? '' );
		}

		if ( '' === $reference ) {
			return PaymentResult::pending();
		}

		if ( str_starts_with( $reference, 'I-' ) ) {
			$response = $this->api( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $reference ) );

			if ( $response instanceof Exception ) {
				return $response;
			}

			// Subscriptions belong to this checkout, as orders do (P6).
			if ( $request->checkout_id !== $this->text( $response['custom_id'] ?? '' ) ) {
				return $this->error( 'transaction_mismatch', smliser__( 'This PayPal subscription belongs to another purchase.' ), 409 );
			}

			return $this->subscription_result( $response );
		}

		$response = $this->api( 'GET', '/v2/checkout/orders/' . rawurlencode( $reference ) );

		if ( $response instanceof Exception ) {
			return $response;
		}

		if ( ! $this->order_matches( $response, $request->checkout_id ) ) {
			return $this->error( 'transaction_mismatch', smliser__( 'This PayPal order belongs to another purchase.' ), 409 );
		}

		if ( 'APPROVED' === $this->text( $response['status'] ?? '' ) ) {
			$captured = $this->api(
				'POST',
				'/v2/checkout/orders/' . rawurlencode( $reference ) . '/capture',
				[],
				[ 'PayPal-Request-Id' => 'smliser-capture-' . $reference ],
				'{}'
			);

			if ( ! $captured instanceof Exception ) {
				$response = $captured;
			} elseif ( 422 === ( $captured->get_error_data()['status'] ?? 0 ) ) {
				// Already captured (ORDER_ALREADY_CAPTURED, or a reused idempotency
				// key): re-read the order instead of trusting the stale response (P5).
				$reread = $this->api( 'GET', '/v2/checkout/orders/' . rawurlencode( $reference ) );

				if ( $reread instanceof Exception ) {
					return $reread;
				}

				$response = $reread;
			} else {
				return $captured;
			}
		}

		return $this->order_result( $response );
	}

	public function handle_webhook( Request $request ) : array|Exception {
		try {
			$payload = json_decode( $request->getContent(), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $this->error( 'bad_body', smliser__( 'The PayPal webhook body is invalid JSON.' ), 400 );
		}

		if ( ! is_array( $payload ) || ! $this->verify_webhook( $request ) ) {
			return $this->error( 'bad_signature', smliser__( 'The PayPal webhook signature is invalid.' ), 401 );
		}

		$type = $this->text( $payload['event_type'] ?? '' );
		$id   = $this->text( $payload['id'] ?? '' );
		$data = is_array( $payload['resource'] ?? null ) ? $payload['resource'] : [];

		return match ( $type ) {
			'CHECKOUT.ORDER.APPROVED', 'CHECKOUT.ORDER.COMPLETED' => $this->order_event( $data ),
			'PAYMENT.CAPTURE.COMPLETED' => $this->capture_event( $data ),
			'PAYMENT.SALE.COMPLETED' => $this->sale_event( $data, $id ),
			'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.SALE.REFUNDED' => $this->refund_event( $data, $id ),
			'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.EXPIRED' => $this->cancel_event( $data, $id ),
			default => [],
		};
	}

	public function cancel_subscription( string $subscription_reference ) : true|Exception {
		if ( 1 !== preg_match( '/^I-[A-Z0-9]+$/', $subscription_reference ) ) {
			return $this->error( 'unknown_subscription', smliser__( 'The PayPal subscription is unknown.' ), 404 );
		}

		$response = $this->api( 'POST', '/v1/billing/subscriptions/' . rawurlencode( $subscription_reference ) . '/cancel', [ 'reason' => 'Customer requested cancellation.' ] );
		return $response instanceof Exception ? $response : true;
	}

	private function plan( Price $price, string $amount, string $unit, int $length, string $name ) : string|Exception {
		$interval = $this->interval( $unit, $length );
		if ( null === $interval ) {
			return $this->error( 'unsupported_interval', smliser__( 'PayPal cannot bill this license term automatically.' ), 422 );
		}

		$key   = implode( '|', [ $this->sandbox ? 'sandbox' : 'live', $price->currency, $price->amount_minor, $unit, $length ] );
		$plans = MonetizationRegistry::get_option( self::get_id(), self::PLANS_OPTION );
		$plans = is_array( $plans ) ? $plans : [];
		if ( is_string( $plans[ $key ] ?? null ) && '' !== $plans[ $key ] ) {
			return $plans[ $key ];
		}

		$product = $this->api( 'POST', '/v1/catalogs/products', [ 'name' => $name, 'type' => 'SERVICE', 'category' => 'SOFTWARE' ] );
		if ( $product instanceof Exception ) {
			return $product;
		}
		$product_id = $this->text( $product['id'] ?? '' );
		if ( '' === $product_id ) {
			return $this->error( 'paypal_error', smliser__( 'PayPal did not create a billing product.' ), 502 );
		}

		$plan = $this->api( 'POST', '/v1/billing/plans', [
			'product_id' => $product_id,
			'name' => $name . ' ' . $amount . ' ' . $price->currency,
			'description' => $name,
			'status' => 'ACTIVE',
			'billing_cycles' => [ [
				'frequency' => $interval[0],
				'frequency_interval' => (string) $interval[1],
				'tenure_type' => 'REGULAR',
				'total_cycles' => 0,
				'pricing_scheme' => [ 'fixed_price' => [ 'value' => $amount, 'currency_code' => $price->currency ] ],
			] ],
			'payment_preferences' => [ 'auto_bill_outstanding' => true, 'payment_failure_threshold' => 1 ],
		] );
		if ( $plan instanceof Exception ) {
			return $plan;
		}
		$id = $this->text( $plan['id'] ?? '' );
		if ( '' === $id ) {
			return $this->error( 'paypal_error', smliser__( 'PayPal did not create a billing plan.' ), 502 );
		}
		$plans[ $key ] = $id;
		MonetizationRegistry::update_option( self::get_id(), self::PLANS_OPTION, $plans );
		return $id;
	}

	/**
	 * An order was approved or completed: ask the server to verify it, so it is
	 * captured even if the buyer never returns (P1).
	 *
	 * @param array<string, mixed> $order
	 * @return list<PaymentEvent>
	 */
	private function order_event( array $order ) : array {
		$custom = $this->text( $order['purchase_units'][0]['custom_id'] ?? '' );
		return '' === $custom ? [] : [ PaymentEvent::check( $custom ) ];
	}

	/**
	 * A capture completed. Its resource is the capture, so custom_id sits at the
	 * top level, not under purchase_units (P1).
	 *
	 * @param array<string, mixed> $capture
	 * @return list<PaymentEvent>
	 */
	private function capture_event( array $capture ) : array {
		$custom = $this->text( $capture['custom_id'] ?? '' );
		return '' === $custom ? [] : [ PaymentEvent::check( $custom ) ];
	}

	/**
	 * A subscription's recurring payment completed (P2). The sale ID is the
	 * payment's reference and billing_agreement_id the subscription; the amount
	 * is in amount.total / amount.currency. The subscription's first payment is
	 * its purchase, not a renewal, so it is skipped.
	 *
	 * @param array<string, mixed> $resource
	 * @return list<PaymentEvent>|Exception
	 */
	private function sale_event( array $resource, string $event_id ) : array|Exception {
		$subscription = $this->text( $resource['billing_agreement_id'] ?? '' );
		$sale         = $this->text( $resource['id'] ?? '' );
		$amount       = $this->text( $resource['amount']['total'] ?? '' );
		$currency     = strtoupper( $this->text( $resource['amount']['currency'] ?? '' ) );

		if ( '' === $subscription || '' === $sale || '' === $amount || '' === $currency ) {
			return [];
		}

		$price = $this->price_of( $amount, $currency );

		if ( $price instanceof Exception ) {
			return $price;
		}

		// PayPal counts the billing cycles that have completed; one (or none) is
		// the first payment, which is the purchase itself, not a renewal.
		$current = $this->api( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $subscription ) );

		if ( $current instanceof Exception ) {
			return $current;
		}

		$cycle   = $current['billing_info']['cycle_executions'][0] ?? [];
		$completed = (int) ( is_array( $cycle ) ? ( $cycle['cycles_completed'] ?? 0 ) : 0 );

		return $completed <= 1
			? []
			: [ PaymentEvent::renewed( $subscription, $sale, $price->amount_minor, $price->currency, $event_id ) ];
	}

	/**
	 * A payment was refunded. The refund resource links "up" to the payment it
	 * refunds (links[0] is the refund itself); read that capture and revoke the
	 * license only when the whole capture was refunded (P3). Subscription sales
	 * are handled the same way, although their refund shape is unconfirmed, so
	 * an unreadable payment is skipped rather than guessed.
	 *
	 * @param array<string, mixed> $resource
	 * @return list<PaymentEvent>
	 */
	private function refund_event( array $resource, string $event_id ) : array {
		$payment_id = $this->link_target_id( $resource['links'] ?? [], 'up' );

		if ( '' === $payment_id ) {
			return [];
		}

		$payment = $this->api( 'GET', '/v2/payments/captures/' . rawurlencode( $payment_id ) );

		if ( $payment instanceof Exception ) {
			return [];
		}

		return 'REFUNDED' === $this->text( $payment['status'] ?? '' )
			? [ PaymentEvent::refunded( $payment_id, $event_id ) ]
			: [];
	}

	private function cancel_event( array $resource, string $event_id ) : array {
		$id = $this->text( $resource['id'] ?? $resource['billing_agreement_id'] ?? '' );
		return '' === $id ? [] : [ PaymentEvent::cancelled( $id, $event_id ) ];
	}

	/**
	 * What a subscription means for its purchase (P4).
	 *
	 * @param array<string, mixed> $subscription
	 */
	private function subscription_result( array $subscription ) : PaymentResult|Exception {
		$status = $this->text( $subscription['status'] ?? '' );

		if ( 'APPROVAL_PENDING' === $status ) {
			return PaymentResult::none();
		}

		if ( 'APPROVED' === $status ) {
			return PaymentResult::pending();
		}

		if ( in_array( $status, [ 'SUSPENDED', 'CANCELLED', 'EXPIRED' ], true ) ) {
			return PaymentResult::failed( smliser__( 'PayPal reports that the subscription is not active.' ) );
		}

		if ( 'ACTIVE' !== $status ) {
			return PaymentResult::pending();
		}

		// Active means paid only once there has been a payment.
		$last = $subscription['billing_info']['last_payment'] ?? null;

		if ( ! is_array( $last ) || [] === $last ) {
			return PaymentResult::pending();
		}

		$amount   = $this->text( $last['amount']['value'] ?? '' );
		$currency = strtoupper( $this->text( $last['amount']['currency_code'] ?? '' ) );
		$price    = $this->price_of( $amount, $currency );

		if ( $price instanceof Exception ) {
			return $price;
		}

		$id = $this->text( $subscription['id'] ?? '' );

		return PaymentResult::paid( $id, $price->amount_minor, $price->currency, $id );
	}

	/**
	 * What an order means for its purchase (P4).
	 *
	 * @param array<string, mixed> $order
	 */
	private function order_result( array $order ) : PaymentResult|Exception {
		$status = $this->text( $order['status'] ?? '' );

		// Nothing has happened yet: the buyer has not approved, or must act.
		if ( in_array( $status, [ 'CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED' ], true ) ) {
			return PaymentResult::none();
		}

		if ( 'VOIDED' === $status ) {
			return PaymentResult::failed( smliser__( 'PayPal reports that the payment was not completed.' ) );
		}

		if ( 'COMPLETED' !== $status ) {
			// APPROVED is captured before this runs; anything else is still settling.
			return PaymentResult::pending();
		}

		$capture        = $order['purchase_units'][0]['payments']['captures'][0] ?? [];
		$capture_status = $this->text( is_array( $capture ) ? ( $capture['status'] ?? '' ) : '' );

		if ( 'PENDING' === $capture_status ) {
			return PaymentResult::pending();
		}

		if ( in_array( $capture_status, [ 'DECLINED', 'FAILED' ], true ) ) {
			return PaymentResult::failed( smliser__( 'PayPal reports that the payment was not completed.' ) );
		}

		if ( 'COMPLETED' !== $capture_status ) {
			return PaymentResult::pending();
		}

		$amount   = $this->text( $capture['amount']['value'] ?? $order['purchase_units'][0]['amount']['value'] ?? '' );
		$currency = strtoupper( $this->text( $capture['amount']['currency_code'] ?? $order['purchase_units'][0]['amount']['currency_code'] ?? '' ) );
		$price    = $this->price_of( $amount, $currency );

		if ( $price instanceof Exception ) {
			return $price;
		}

		return PaymentResult::paid( $this->text( $capture['id'] ?? $order['id'] ?? '' ), $price->amount_minor, $price->currency );
	}

	private function order_matches( array $order, string $checkout ) : bool {
		return $checkout === $this->text( $order['purchase_units'][0]['custom_id'] ?? '' );
	}

	/**
	 * PayPal signs the RAW webhook body, so the decoded payload must not be
	 * re-encoded: the request is built by splicing the raw body in verbatim as
	 * "webhook_event" (P7).
	 */
	private function verify_webhook( Request $request ) : bool {
		$verification = $this->api( 'POST', '/v1/notifications/verify-webhook-signature', [], [], $this->verification_body( $request ) );

		return ! ( $verification instanceof Exception ) && 'SUCCESS' === $this->text( $verification['verification_status'] ?? '' );
	}

	private function verification_body( Request $request ) : string {
		$encoded = json_encode( [
			'auth_algo'         => $request->get_header( 'paypal-auth-algo', '' ),
			'cert_url'          => $request->get_header( 'paypal-cert-url', '' ),
			'transmission_id'   => $request->get_header( 'paypal-transmission-id', '' ),
			'transmission_sig'  => $request->get_header( 'paypal-transmission-sig', '' ),
			'transmission_time' => $request->get_header( 'paypal-transmission-time', '' ),
			'webhook_id'        => $this->webhook_id,
		] );

		$prefix = is_string( $encoded ) ? substr( $encoded, 0, -1 ) : '{}';

		return $prefix . ',"webhook_event":' . $request->getContent() . '}';
	}

	/**
	 * @param array<string, string> $extra_headers
	 * @param string|null           $encoded A pre-encoded JSON body; when null, $data is encoded.
	 */
	private function api( string $method, string $path, array $data = [], array $extra_headers = [], ?string $encoded = null ) : array|Exception {
		$token = $this->access_token();
		if ( $token instanceof Exception ) {
			return $token;
		}
		$url = $this->base_url() . $path;
		$headers = [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json' ];

		foreach ( $extra_headers as $name => $value ) {
			$headers[ $name ] = $value;
		}

		$body = 'GET' === $method ? '' : ( $encoded ?? json_encode( $data ) );

		try {
			$response = $this->http->send( new HttpRequest( $method, $url, $headers, $body ?: '', 30, true, 0 ) );
		} catch ( HttpTimeoutException|HttpRequestException $e ) {
			return $this->error( 'paypal_unreachable', smliser__( 'Could not reach PayPal. Try again later.' ), 503 );
		}
		$json = $response->json();
		if ( ! $response->is_success() || ! is_array( $json ) ) {
			$message = is_array( $json ) ? $this->text( $json['message'] ?? $json['name'] ?? '' ) : '';
			// Keep the provider's own status (a 422 ORDER_ALREADY_CAPTURED must stay
			// a 422) so callers can react to it; only server errors are folded to 503.
			$status = $response->is_server_error() ? 503 : $response->status_code;
			return $this->error( 'paypal_api_error', '' !== $message ? $message : smliser__( 'PayPal rejected the request.' ), $status );
		}
		return $json;
	}

	private function access_token() : string|Exception {
		if ( '' !== $this->token ) {
			return $this->token;
		}
		if ( '' === $this->client_id || '' === $this->client_secret ) {
			return $this->error( 'not_configured', smliser__( 'PayPal is not configured.' ), 503 );
		}
		try {
			$response = $this->http->send( new HttpRequest( 'POST', $this->base_url() . '/v1/oauth2/token', [
				'Authorization' => 'Basic ' . base64_encode( $this->client_id . ':' . $this->client_secret ),
				'Accept' => 'application/json',
				'Content-Type' => 'application/x-www-form-urlencoded',
			], 'grant_type=client_credentials', 30, true, 0 ) );
		} catch ( HttpTimeoutException|HttpRequestException $e ) {
			return $this->error( 'paypal_unreachable', smliser__( 'Could not reach PayPal. Try again later.' ), 503 );
		}
		$json = $response->json();
		$token = is_array( $json ) ? $this->text( $json['access_token'] ?? '' ) : '';
		return $response->is_success() && '' !== $token ? ( $this->token = $token ) : $this->error( 'paypal_auth_error', smliser__( 'PayPal authentication failed.' ), 503 );
	}

	private function base_url() : string {
		return $this->sandbox ? self::SANDBOX_URL : self::LIVE_URL;
	}

	private function approval_link( mixed $links ) : string {
		foreach ( is_array( $links ) ? $links : [] as $link ) {
			if ( is_array( $link ) && 'approve' === $this->text( $link['rel'] ?? '' ) ) {
				return $this->text( $link['href'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * The last path segment of a link with the given rel, e.g. the capture ID an
	 * "up" link points at.
	 *
	 * @param mixed  $links
	 * @param string $rel
	 */
	private function link_target_id( mixed $links, string $rel ) : string {
		foreach ( is_array( $links ) ? $links : [] as $link ) {
			if ( ! is_array( $link ) || $rel !== $this->text( $link['rel'] ?? '' ) ) {
				continue;
			}

			$path = (string) parse_url( $this->text( $link['href'] ?? '' ), PHP_URL_PATH );
			$parts = array_values( array_filter( explode( '/', $path ), static fn ( string $part ) : bool => '' !== $part ) );

			return (string) ( $parts ? end( $parts ) : '' );
		}

		return '';
	}

	/**
	 * An amount as PayPal's API takes it: a decimal string. HUF, JPY and TWD are
	 * charged without decimals; HUF and TWD must be a whole major unit (Price
	 * stores them with two decimals), so a fraction is refused (P8).
	 */
	private function format_amount( Price $price ) : string|Exception {
		switch ( $price->currency ) {
			case 'JPY':
				// Price already stores JPY as a whole unit.
				return (string) $price->amount_minor;

			case 'HUF':
			case 'TWD':
				if ( 0 !== $price->amount_minor % 100 ) {
					/* translators: %s: price, such as "HUF 5000.50". */
					return $this->error( 'invalid_amount', sprintf( smliser__( 'PayPal cannot charge %s exactly; round it to a whole unit.' ), $price->format() ), 422 );
				}

				return (string) intdiv( $price->amount_minor, 100 );

			default:
				return $price->to_decimal();
		}
	}

	/**
	 * An amount as PayPal's API returns it, as a Price.
	 */
	private function price_of( string $amount, string $currency ) : Price|Exception {
		$price = Price::from_decimal( $amount, $currency );

		return null === $price
			? $this->error( 'bad_transaction', smliser__( 'PayPal returned an unreadable payment amount.' ), 502 )
			: $price;
	}

	/**
	 * PayPal's plan frequency limits: DAY up to 365, MONTH up to 12, YEAR only 1
	 * (P9). The old "<= 12 for every unit" blocked 30-day terms and accepted
	 * invalid multi-year terms.
	 */
	private function interval( string $unit, int $length ) : ?array {
		$frequencies = [ 'day' => 'DAY', 'month' => 'MONTH', 'year' => 'YEAR' ];
		$frequency   = $frequencies[ $unit ] ?? null;

		if ( null === $frequency ) {
			return null;
		}

		$max = [ 'DAY' => 365, 'MONTH' => 12, 'YEAR' => 1 ][ $frequency ];

		return $length >= 1 && $length <= $max ? [ $frequency, $length ] : null;
	}

	private function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	private function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
