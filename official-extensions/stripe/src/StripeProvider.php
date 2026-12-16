<?php
/**
 * Stripe Checkout monetization provider.
 */

declare( strict_types = 1 );

namespace SmliserStripe;

use Callismart\Http\Exceptions\HttpRequestException;
use Callismart\Http\Exceptions\HttpTimeoutException;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpRequest;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\Providers\PaymentWebhookInterface;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

final class StripeProvider implements PaymentWebhookInterface, SubscriptionProviderInterface {

	private const API_URL = 'https://api.stripe.com/v1';
	private const WEBHOOK_TOLERANCE = 300;
	private const CURRENCIES = [ 'AUD', 'CAD', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'INR', 'JPY', 'MXN', 'NOK', 'NZD', 'PLN', 'SEK', 'SGD', 'USD', 'ZAR' ];

	private string $secret_key = '';
	private string $webhook_secret = '';

	public function __construct(
		private HttpClient $http,
		private URLManager $urlmanager,
		private SalesUrls $urls
	) {}

	public static function get_id() : string {
		return 'stripe';
	}

	public static function get_name() : string {
		return 'Stripe';
	}

	public function get_icon() : ?URL {
		return null;
	}

	public function get_description() : string {
		return smliser__( 'Cards, wallets and local payment methods' );
	}

	public function get_settings_schema() : array {
		return [
			'secret_key' => [
				'type' => 'password',
				'label' => smliser__( 'Stripe Secret Key' ),
				'description' => smliser__( 'The secret API key from your Stripe dashboard.' ),
				'default' => '',
				'required' => true,
			],
			'webhook_secret' => [
				'type' => 'password',
				'label' => smliser__( 'Stripe Webhook Signing Secret' ),
				/* translators: %s: webhook URL. */
				'description' => sprintf( smliser__( 'Use the signing secret for this endpoint: %s' ), $this->urls->webhook_url( self::get_id() )->url() ),
				'default' => '',
				'required' => true,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->secret_key     = trim( $this->text( $settings['secret_key'] ?? '' ) );
		$this->webhook_secret = trim( $this->text( $settings['webhook_secret'] ?? '' ) );
	}

	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		return [];
	}

	public function is_ready() : bool {
		return '' !== $this->secret_key && '' !== $this->webhook_secret;
	}

	public function get_currencies() : array {
		return self::CURRENCIES;
	}

	public function supports_recurring() : bool {
		return true;
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		if ( ! $this->is_ready() ) {
			return $this->error( 'not_configured', smliser__( 'Stripe is not configured.' ), 503 );
		}

		try {
			$price = new Price( $request->amount_minor, $request->currency );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'invalid_amount', smliser__( 'The amount cannot be charged with Stripe.' ), 422 );
		}

		$body = [
			'mode' => $request->recurring ? 'subscription' : 'payment',
			'customer_email' => $request->buyer_email,
			'success_url' => $this->return_url( $request->return_url, 'stripe_session_id={CHECKOUT_SESSION_ID}' ),
			'cancel_url' => $request->return_url,
			'line_items[0][price_data][currency]' => strtolower( $price->currency ),
			'line_items[0][price_data][unit_amount]' => (string) $price->amount_minor,
			'line_items[0][price_data][product_data][name]' => $request->tier_name,
			'line_items[0][quantity]' => '1',
			'metadata[smliser_checkout_id]' => $request->checkout_id,
			'metadata[smliser_tier_id]' => (string) $request->tier_id,
		];

		if ( $request->recurring ) {
			$interval = $this->interval( $request->term_unit, $request->term_length );

			if ( null === $interval ) {
				return $this->error( 'unsupported_interval', smliser__( 'Stripe cannot bill this license term automatically.' ), 422 );
			}

			$body['line_items[0][price_data][recurring][interval]']       = $interval[0];
			$body['line_items[0][price_data][recurring][interval_count]'] = (string) $interval[1];
		}

		$session = $this->api( 'POST', '/checkout/sessions', $body );

		if ( $session instanceof Exception ) {
			return $session;
		}

		$url = $this->text( $session['url'] ?? '' );
		$id  = $this->text( $session['id'] ?? '' );

		return '' === $url || '' === $id
			? $this->error( 'stripe_error', smliser__( 'Stripe did not return a checkout session.' ), 502 )
			: PaymentStep::redirect( $url, $id );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		$session_id = $this->text( $hint['stripe_session_id'] ?? $request->payment_reference );

		if ( 1 !== preg_match( '/^cs_[A-Za-z0-9_]+$/', $session_id ) ) {
			return PaymentResult::pending();
		}

		$session = $this->api( 'GET', '/checkout/sessions/' . rawurlencode( $session_id ) . '?expand[]=subscription' );

		if ( $session instanceof Exception ) {
			return $session;
		}

		if ( $this->text( $session['metadata']['smliser_checkout_id'] ?? '' ) !== $request->checkout_id ) {
			return $this->error( 'transaction_mismatch', smliser__( 'This Stripe checkout belongs to another purchase.' ), 409 );
		}

		if ( 'unpaid' === $this->text( $session['payment_status'] ?? '' ) ) {
			return PaymentResult::pending();
		}

		if ( 'paid' !== $this->text( $session['payment_status'] ?? '' ) ) {
			return PaymentResult::failed( smliser__( 'Stripe reports that the payment was not completed.' ) );
		}

		$amount   = (int) ( $session['amount_total'] ?? 0 );
		$currency = strtoupper( $this->text( $session['currency'] ?? '' ) );

		try {
			new Price( $amount, $currency );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'bad_transaction', smliser__( 'Stripe returned an unreadable payment amount.' ), 502 );
		}

		$subscription = is_string( $session['subscription'] ?? null ) ? $session['subscription'] : $this->text( $session['subscription']['id'] ?? '' );

		return PaymentResult::paid( $session_id, $amount, $currency, $subscription );
	}

	public function handle_webhook( Request $request ) : array|Exception {
		if ( ! $this->valid_signature( $request->getContent(), $request->get_header( 'stripe-signature', '' ) ) ) {
			return $this->error( 'bad_signature', smliser__( 'The Stripe webhook signature is invalid.' ), 401 );
		}

		try {
			$event = json_decode( $request->getContent(), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $this->error( 'bad_body', smliser__( 'The Stripe webhook body is invalid JSON.' ), 400 );
		}

		$type = $this->text( $event['type'] ?? '' );
		$data = is_array( $event['data']['object'] ?? null ) ? $event['data']['object'] : [];
		$id   = $this->text( $event['id'] ?? '' );

		return match ( $type ) {
			'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->checkout_event( $data, $id ),
			'invoice.paid' => $this->invoice_event( $data, $id ),
			'charge.refunded' => $this->refund_event( $data, $id ),
			'customer.subscription.deleted' => $this->cancel_event( $data, $id ),
			default => [],
		};
	}

	public function cancel_subscription( string $subscription_reference ) : true|Exception {
		if ( 1 !== preg_match( '/^sub_[A-Za-z0-9]+$/', $subscription_reference ) ) {
			return $this->error( 'unknown_subscription', smliser__( 'The Stripe subscription is unknown.' ), 404 );
		}

		$response = $this->api( 'DELETE', '/subscriptions/' . rawurlencode( $subscription_reference ) );

		return $response instanceof Exception ? $response : true;
	}

	private function checkout_event( array $session, string $event_id ) : array|Exception {
		$checkout = $this->text( $session['metadata']['smliser_checkout_id'] ?? '' );

		if ( '' === $checkout ) {
			return [];
		}

		$result = $this->session_result( $session );

		return $result instanceof Exception
			? $result
			: ( $result->is_paid() ? [ PaymentEvent::paid( $checkout, $result->reference, $result->amount_minor, $result->currency, $result->subscription_reference, $event_id ) ] : [] );
	}

	private function invoice_event( array $invoice, string $event_id ) : array {
		$subscription = $this->text( $invoice['subscription'] ?? '' );
		$payment      = $this->text( $invoice['payment_intent'] ?? $invoice['id'] ?? '' );
		$amount       = (int) ( $invoice['amount_paid'] ?? 0 );
		$currency     = strtoupper( $this->text( $invoice['currency'] ?? '' ) );

		return '' === $subscription || $amount < 1 || '' === $currency
			? []
			: [ PaymentEvent::renewed( $subscription, $payment, $amount, $currency, $event_id ) ];
	}

	private function refund_event( array $charge, string $event_id ) : array {
		return true === ( $charge['refunded'] ?? false ) && '' !== ( $reference = $this->text( $charge['payment_intent'] ?? $charge['id'] ?? '' ) )
			? [ PaymentEvent::refunded( $reference, $event_id ) ]
			: [];
	}

	private function cancel_event( array $subscription, string $event_id ) : array {
		$id = $this->text( $subscription['id'] ?? '' );
		return '' === $id ? [] : [ PaymentEvent::cancelled( $id, $event_id ) ];
	}

	private function session_result( array $session ) : PaymentResult|Exception {
		if ( 'paid' !== $this->text( $session['payment_status'] ?? '' ) ) {
			return PaymentResult::pending();
		}

		$amount   = (int) ( $session['amount_total'] ?? 0 );
		$currency = strtoupper( $this->text( $session['currency'] ?? '' ) );

		try {
			new Price( $amount, $currency );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error( 'bad_transaction', smliser__( 'Stripe returned an unreadable payment amount.' ), 502 );
		}

		$subscription = is_string( $session['subscription'] ?? null ) ? $session['subscription'] : $this->text( $session['subscription']['id'] ?? '' );
		return PaymentResult::paid( $this->text( $session['id'] ?? '' ), $amount, $currency, $subscription );
	}

	private function api( string $method, string $path, array $data = [] ) : array|Exception {
		if ( '' === $this->secret_key ) {
			return $this->error( 'not_configured', smliser__( 'Stripe is not configured.' ), 503 );
		}

		$url     = self::API_URL . $path;
		$headers = [ 'Authorization' => 'Bearer ' . $this->secret_key, 'Accept' => 'application/json' ];
		$body    = '';

		if ( 'GET' !== $method && 'DELETE' !== $method ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
			$body = http_build_query( $data );
		}

		try {
			$response = $this->http->send( new HttpRequest( $method, $url, $headers, $body, 30, true, 0 ) );
		} catch ( HttpTimeoutException|HttpRequestException $e ) {
			return $this->error( 'stripe_unreachable', smliser__( 'Could not reach Stripe. Try again later.' ), 503 );
		}

		$json = $response->json();

		if ( ! $response->is_success() || ! is_array( $json ) ) {
			$message = is_array( $json ) ? $this->text( $json['error']['message'] ?? '' ) : '';
			return $this->error( 'stripe_api_error', '' !== $message ? $message : smliser__( 'Stripe rejected the request.' ), $response->is_server_error() ? 503 : 400 );
		}

		return $json;
	}

	private function valid_signature( string $payload, string $header ) : bool {
		$timestamp = 0;
		$signatures = [];

		foreach ( explode( ',', $header ) as $part ) {
			[ $key, $value ] = array_pad( explode( '=', $part, 2 ), 2, '' );
			if ( 't' === $key ) {
				$timestamp = (int) $value;
			} elseif ( 'v1' === $key ) {
				$signatures[] = $value;
			}
		}

		if ( 0 === $timestamp || abs( time() - $timestamp ) > self::WEBHOOK_TOLERANCE || '' === $this->webhook_secret ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $this->webhook_secret );
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, trim( $signature ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function interval( string $unit, int $length ) : ?array {
		return in_array( $unit, [ 'day', 'month', 'year' ], true ) && $length > 0 && $length <= 36 ? [ $unit, $length ] : null;
	}

	private function return_url( string $url, string $query ) : string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $query;
	}

	private function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	private function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
