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
	private const CURRENCIES = [ 'AUD', 'BRL', 'CAD', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'INR', 'JPY', 'MXN', 'NOK', 'NZD', 'PLN', 'SEK', 'SGD', 'THB', 'TWD', 'USD' ];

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
		$this->sandbox       = (bool) ( $settings['sandbox'] ?? true );
		$this->token         = '';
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

		if ( $request->recurring ) {
			$plan = $this->plan( $price, $request->term_unit, $request->term_length, $request->tier_name );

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
					'amount' => [ 'currency_code' => $price->currency, 'value' => $price->to_decimal() ],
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

		return '' === $id || '' === $link
			? $this->error( 'paypal_error', smliser__( 'PayPal did not return an approval link.' ), 502 )
			: PaymentStep::redirect( $link, $id );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		$reference = $this->text( $hint['paypal_order_id'] ?? $hint['paypal_subscription_id'] ?? $request->payment_reference );

		if ( '' === $reference ) {
			return PaymentResult::pending();
		}

		if ( str_starts_with( $reference, 'I-' ) ) {
			$response = $this->api( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $reference ) );
			if ( $response instanceof Exception ) {
				return $response;
			}
			return $this->subscription_result( $response, $request );
		}

		$response = $this->api( 'GET', '/v2/checkout/orders/' . rawurlencode( $reference ) );
		if ( $response instanceof Exception ) {
			return $response;
		}

		if ( ! $this->order_matches( $response, $request->checkout_id ) ) {
			return $this->error( 'transaction_mismatch', smliser__( 'This PayPal order belongs to another purchase.' ), 409 );
		}

		if ( 'APPROVED' === $this->text( $response['status'] ?? '' ) ) {
			$captured = $this->api( 'POST', '/v2/checkout/orders/' . rawurlencode( $reference ) . '/capture', [] );
			if ( $captured instanceof Exception && 422 !== ( $captured->get_error_data()['status'] ?? 0 ) ) {
				return $captured;
			}
			$response = $captured instanceof Exception ? $response : $captured;
		}

		return $this->order_result( $response );
	}

	public function handle_webhook( Request $request ) : array|Exception {
		try {
			$payload = json_decode( $request->getContent(), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $this->error( 'bad_body', smliser__( 'The PayPal webhook body is invalid JSON.' ), 400 );
		}

		if ( ! is_array( $payload ) || ! $this->verify_webhook( $request, $payload ) ) {
			return $this->error( 'bad_signature', smliser__( 'The PayPal webhook signature is invalid.' ), 401 );
		}

		$type = $this->text( $payload['event_type'] ?? '' );
		$id   = $this->text( $payload['id'] ?? '' );
		$data = is_array( $payload['resource'] ?? null ) ? $payload['resource'] : [];

		return match ( $type ) {
			'CHECKOUT.ORDER.COMPLETED', 'PAYMENT.CAPTURE.COMPLETED' => $this->paypal_paid_event( $data, $id ),
			'BILLING.SUBSCRIPTION.PAYMENT.COMPLETED' => $this->subscription_payment_event( $data, $id ),
			'PAYMENT.CAPTURE.REFUNDED' => $this->refund_event( $data, $id ),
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

	private function plan( Price $price, string $unit, int $length, string $name ) : string|Exception {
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
			'name' => $name . ' ' . $price->to_decimal() . ' ' . $price->currency,
			'description' => $name,
			'status' => 'ACTIVE',
			'billing_cycles' => [ [
				'frequency' => $interval[0],
				'frequency_interval' => (string) $interval[1],
				'tenure_type' => 'REGULAR',
				'total_cycles' => 0,
				'pricing_scheme' => [ 'fixed_price' => [ 'value' => $price->to_decimal(), 'currency_code' => $price->currency ] ],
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

	private function paypal_paid_event( array $resource, string $event_id ) : array {
		$custom = $this->text( $resource['purchase_units'][0]['custom_id'] ?? '' );
		return '' === $custom ? [] : [ PaymentEvent::check( $custom ) ];
	}

	private function subscription_payment_event( array $resource, string $event_id ) : array {
		$subscription = $this->text( $resource['billing_agreement_id'] ?? $resource['id'] ?? '' );
		$amount       = $this->text( $resource['amount']['value'] ?? '' );
		$currency     = strtoupper( $this->text( $resource['amount']['currency_code'] ?? '' ) );
		$price        = Price::from_decimal( $amount, $currency );
		return null === $price || '' === $subscription ? [] : [ PaymentEvent::renewed( $subscription, $this->text( $resource['id'] ?? '' ), $price->amount_minor, $price->currency, $event_id ) ];
	}

	private function refund_event( array $resource, string $event_id ) : array {
		$id = $this->text( $resource['id'] ?? '' );
		$reference = $this->text( $resource['links'][0]['href'] ?? '' );
		return '' === $id ? [] : [ PaymentEvent::refunded( '' !== $reference ? basename( $reference ) : $id, $event_id ) ];
	}

	private function cancel_event( array $resource, string $event_id ) : array {
		$id = $this->text( $resource['id'] ?? $resource['billing_agreement_id'] ?? '' );
		return '' === $id ? [] : [ PaymentEvent::cancelled( $id, $event_id ) ];
	}

	private function subscription_result( array $subscription, PaymentRequest $request ) : PaymentResult|Exception {
		if ( ! in_array( $this->text( $subscription['status'] ?? '' ), [ 'ACTIVE', 'APPROVAL_PENDING' ], true ) ) {
			return PaymentResult::failed( smliser__( 'PayPal reports that the subscription is not active.' ) );
		}
		if ( 'APPROVAL_PENDING' === $subscription['status'] ) {
			return PaymentResult::pending();
		}
		$plan = $this->text( $subscription['plan_id'] ?? '' );
		$amount   = $this->text( $subscription['billing_info']['last_payment']['amount']['value'] ?? '' );
		$currency = strtoupper( $this->text( $subscription['billing_info']['last_payment']['amount']['currency_code'] ?? '' ) );
		$price    = Price::from_decimal( $amount, $currency );
		return '' === $plan || null === $price
			? PaymentResult::pending()
			: PaymentResult::paid( $this->text( $subscription['id'] ), $price->amount_minor, $price->currency, $this->text( $subscription['id'] ) );
	}

	private function order_result( array $order ) : PaymentResult|Exception {
		$status = $this->text( $order['status'] ?? '' );
		if ( 'COMPLETED' !== $status ) {
			return in_array( $status, [ 'VOIDED', 'PAYER_ACTION_REQUIRED' ], true ) ? PaymentResult::failed( smliser__( 'PayPal reports that the payment was not completed.' ) ) : PaymentResult::pending();
		}
		$capture = $order['purchase_units'][0]['payments']['captures'][0] ?? [];
		$amount  = $this->text( $capture['amount']['value'] ?? $order['purchase_units'][0]['amount']['value'] ?? '' );
		$currency = strtoupper( $this->text( $capture['amount']['currency_code'] ?? $order['purchase_units'][0]['amount']['currency_code'] ?? '' ) );
		$price = Price::from_decimal( $amount, $currency );
		return null === $price ? $this->error( 'bad_transaction', smliser__( 'PayPal returned an unreadable payment amount.' ), 502 ) : PaymentResult::paid( $this->text( $capture['id'] ?? $order['id'] ?? '' ), $price->amount_minor, $price->currency );
	}

	private function order_matches( array $order, string $checkout ) : bool {
		return $checkout === $this->text( $order['purchase_units'][0]['custom_id'] ?? '' );
	}

	private function verify_webhook( Request $request, array $payload ) : bool {
		$verification = $this->api( 'POST', '/v1/notifications/verify-webhook-signature', [
			'auth_algo' => $request->get_header( 'paypal-auth-algo', '' ),
			'cert_url' => $request->get_header( 'paypal-cert-url', '' ),
			'transmission_id' => $request->get_header( 'paypal-transmission-id', '' ),
			'transmission_sig' => $request->get_header( 'paypal-transmission-sig', '' ),
			'transmission_time' => $request->get_header( 'paypal-transmission-time', '' ),
			'webhook_id' => $this->webhook_id,
			'webhook_event' => $payload,
		] );
		return ! ( $verification instanceof Exception ) && 'SUCCESS' === $this->text( $verification['verification_status'] ?? '' );
	}

	private function api( string $method, string $path, array $data = [] ) : array|Exception {
		$token = $this->access_token();
		if ( $token instanceof Exception ) {
			return $token;
		}
		$url = $this->base_url() . $path;
		$headers = [ 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json' ];
		$body = 'GET' === $method ? '' : json_encode( $data );
		try {
			$response = $this->http->send( new HttpRequest( $method, $url, $headers, $body ?: '', 30, true, 0 ) );
		} catch ( HttpTimeoutException|HttpRequestException $e ) {
			return $this->error( 'paypal_unreachable', smliser__( 'Could not reach PayPal. Try again later.' ), 503 );
		}
		$json = $response->json();
		if ( ! $response->is_success() || ! is_array( $json ) ) {
			$message = is_array( $json ) ? $this->text( $json['message'] ?? $json['name'] ?? '' ) : '';
			return $this->error( 'paypal_api_error', '' !== $message ? $message : smliser__( 'PayPal rejected the request.' ), $response->is_server_error() ? 503 : 400 );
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

	private function interval( string $unit, int $length ) : ?array {
		$frequencies = [ 'day' => 'DAY', 'month' => 'MONTH', 'year' => 'YEAR' ];
		return isset( $frequencies[ $unit ] ) && $length > 0 && $length <= 12 ? [ $frequencies[ $unit ], $length ] : null;
	}

	private function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	private function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
