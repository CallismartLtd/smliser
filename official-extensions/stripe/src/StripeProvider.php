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
use SmartLicenseServer\Monetization\Providers\ClientSecretProviderInterface;
use SmartLicenseServer\Monetization\Providers\PaymentWebhookInterface;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

final class StripeProvider implements PaymentWebhookInterface, SubscriptionProviderInterface, ClientSecretProviderInterface {

	private const API_URL = 'https://api.stripe.com/v1';
	private const WEBHOOK_TOLERANCE = 300;

	/**
	 * The Stripe API version every request is pinned to. The embedded checkout
	 * (ui_mode=embedded_page, return_url, redirect_on_completion) needs
	 * 2026-03-25.dahlia or newer; without this header Stripe answers with
	 * "Invalid ui_mode" when the account default is older.
	 */
	private const API_VERSION = '2026-03-25.dahlia';

	/**
	 * A conservative subset of Stripe's supported currencies: the common ones
	 * whose minor unit matches this server's Price (two decimals, or the
	 * zero-decimal codes Price already knows). Expanding it needs Stripe's
	 * special cases — ISK and UGX are charged as two-decimal values, three-
	 * decimal currencies must end in 0, MGA is zero-decimal — so the list stays
	 * small until those are implemented (see Part D). Every code here is in
	 * Currencies::CODES.
	 */
	private const CURRENCIES = [ 'AUD', 'CAD', 'CHF', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'INR', 'JPY', 'MXN', 'NOK', 'NZD', 'PLN', 'SEK', 'SGD', 'USD', 'ZAR' ];

	private string $secret_key = '';
	private string $publishable_key = '';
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
			'publishable_key' => [
				'type' => 'text',
				'label' => smliser__( 'Stripe Publishable Key' ),
				'description' => smliser__( 'Optional. The publishable key from your Stripe dashboard; when set, the checkout opens Stripe\'s embedded payment form on this page instead of redirecting.' ),
				'default' => '',
				'required' => false,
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
		$this->secret_key      = trim( $this->text( $settings['secret_key'] ?? '' ) );
		$this->publishable_key = trim( $this->text( $settings['publishable_key'] ?? '' ) );
		$this->webhook_secret  = trim( $this->text( $settings['webhook_secret'] ?? '' ) );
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

		// Inline (embedded) when a publishable key is set; otherwise the hosted
		// redirect. The embedded form needs a return_url and forbids the
		// success/cancel URLs (Stripe Checkout, embedded UI mode).
		$embedded = '' !== $this->publishable_key;

		$body = [
			'mode' => $request->recurring ? 'subscription' : 'payment',
			'customer_email' => $request->buyer_email,
			'line_items[0][price_data][currency]' => strtolower( $price->currency ),
			'line_items[0][price_data][unit_amount]' => (string) $price->amount_minor,
			'line_items[0][price_data][product_data][name]' => $request->tier_name,
			'line_items[0][quantity]' => '1',
			'metadata[smliser_checkout_id]' => $request->checkout_id,
			'metadata[smliser_tier_id]' => (string) $request->tier_id,
		];

		if ( $embedded ) {
			$body['ui_mode']                = 'embedded_page';
			$body['redirect_on_completion'] = 'if_required';
			$body['return_url']             = $request->return_url;
		} else {
			$body['success_url'] = $this->return_url( $request->return_url, 'stripe_session_id={CHECKOUT_SESSION_ID}' );
			$body['cancel_url']  = $request->return_url;
		}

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

		$id = $this->text( $session['id'] ?? '' );

		if ( '' === $id ) {
			return $this->error( 'stripe_error', smliser__( 'Stripe did not return a checkout session.' ), 502 );
		}

		if ( $embedded ) {
			// The client secret is deliberately not sent to the browser. The
			// widget fetches it on demand (fetchClientSecret -> secret_url), and
			// only the buyer's own open purchase can obtain it.
			return PaymentStep::widget(
				$this->urlmanager->extensions_url( 'stripe/checkout.js' )->url(),
				[
					'publishable_key' => $this->publishable_key,
					'session_id'      => $id,
					'secret_url'      => $this->secret_url( $request->checkout_id ),
				],
				$id
			);
		}

		$url = $this->text( $session['url'] ?? '' );

		return '' === $url
			? $this->error( 'stripe_error', smliser__( 'Stripe did not return a checkout session.' ), 502 )
			: PaymentStep::redirect( $url, $id );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		// The purchase's own reference first; the widget's hint is only a fallback.
		$session_id = $this->text( $request->payment_reference ) ?: $this->text( $hint['stripe_session_id'] ?? '' );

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

		return $this->session_result( $session );
	}

	/**
	 * The client secret of a checkout session, for the embedded widget to fetch
	 * on demand. The server has already authorised the purchase that owns the
	 * session (CheckoutActions::payment_secret()); this only reads the secret
	 * back from Stripe.
	 */
	public function client_secret( string $provider_reference ) : string|Exception {
		if ( 1 !== preg_match( '/^cs_[A-Za-z0-9_]+$/', $provider_reference ) ) {
			return $this->error( 'unknown_session', smliser__( 'The Stripe checkout session is unknown.' ), 404 );
		}

		$session = $this->api( 'GET', '/checkout/sessions/' . rawurlencode( $provider_reference ) );

		if ( $session instanceof Exception ) {
			return $session;
		}

		$secret = $this->text( $session['client_secret'] ?? '' );

		return '' === $secret
			? $this->error( 'stripe_error', smliser__( 'Stripe did not return a client secret for this checkout.' ), 502 )
			: $secret;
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
			'checkout.session.async_payment_failed' => $this->checkout_failed_event( $data, $id ),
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

	/**
	 * An async payment failed (S5): report the failure so the purchase is
	 * marked failed, once the purchase is not already paid.
	 *
	 * @param array<string, mixed> $session
	 * @return list<PaymentEvent>
	 */
	private function checkout_failed_event( array $session, string $event_id ) : array {
		$checkout = $this->text( $session['metadata']['smliser_checkout_id'] ?? '' );

		return '' === $checkout ? [] : [ PaymentEvent::failed( $checkout, $event_id ) ];
	}

	/**
	 * A subscription's invoice was paid. Only a renewal cycle (S1) extends a
	 * license; subscription_create is reported by checkout.session.completed,
	 * and every other reason is ignored. The subscription is read from
	 * parent.subscription_details.subscription, falling back to the legacy
	 * subscription field (S2).
	 *
	 * @param array<string, mixed> $invoice
	 * @return list<PaymentEvent>
	 */
	private function invoice_event( array $invoice, string $event_id ) : array {
		if ( 'subscription_cycle' !== $this->text( $invoice['billing_reason'] ?? '' ) ) {
			return [];
		}

		$subscription = $this->id_of( $invoice['parent']['subscription_details']['subscription'] ?? null )
			?: $this->id_of( $invoice['subscription'] ?? null );

		$amount   = (int) ( $invoice['amount_paid'] ?? 0 );
		$currency = strtoupper( $this->text( $invoice['currency'] ?? '' ) );

		if ( '' === $subscription || $amount < 1 || '' === $currency ) {
			return [];
		}

		return [ PaymentEvent::renewed( $subscription, $this->invoice_reference( $invoice ), $amount, $currency, $event_id ) ];
	}

	/**
	 * The PaymentIntent of an invoice, as a renewal's reference: Stripe returns
	 * it expanded as payments.data[].payment.payment_intent; fall back to the
	 * invoice ID when it is not there (S4).
	 *
	 * @param array<string, mixed> $invoice
	 */
	private function invoice_reference( array $invoice ) : string {
		$payments = $invoice['payments']['data'] ?? null;

		if ( is_array( $payments ) ) {
			foreach ( $payments as $payment ) {
				$intent = $this->id_of( is_array( $payment ) ? ( $payment['payment']['payment_intent'] ?? null ) : null );

				if ( '' !== $intent ) {
					return $intent;
				}
			}
		}

		return $this->id_of( $invoice['id'] ?? '' );
	}

	/**
	 * A charge was refunded. Revoke the license only for a full refund
	 * (charge.refunded is true), and report the PaymentIntent so it matches the
	 * reference paid() saved (S4).
	 *
	 * @param array<string, mixed> $charge
	 * @return list<PaymentEvent>
	 */
	private function refund_event( array $charge, string $event_id ) : array {
		$reference = $this->id_of( $charge['payment_intent'] ?? null );

		return true === ( $charge['refunded'] ?? false ) && '' !== $reference
			? [ PaymentEvent::refunded( $reference, $event_id ) ]
			: [];
	}

	private function cancel_event( array $subscription, string $event_id ) : array {
		$id = $this->text( $subscription['id'] ?? '' );
		return '' === $id ? [] : [ PaymentEvent::cancelled( $id, $event_id ) ];
	}

	/**
	 * What a checkout session means for its purchase (S3): an open or expired
	 * session that was never paid is abandoned (none), a completed session that
	 * is still unpaid is an async method still settling (pending), a paid
	 * session is paid, anything else failed.
	 *
	 * @param array<string, mixed> $session
	 */
	private function session_result( array $session ) : PaymentResult|Exception {
		$status         = $this->text( $session['status'] ?? '' );
		$payment_status = $this->text( $session['payment_status'] ?? '' );

		if ( 'paid' === $payment_status ) {
			$amount   = (int) ( $session['amount_total'] ?? 0 );
			$currency = strtoupper( $this->text( $session['currency'] ?? '' ) );

			try {
				new Price( $amount, $currency );
			} catch ( \InvalidArgumentException $e ) {
				return $this->error( 'bad_transaction', smliser__( 'Stripe returned an unreadable payment amount.' ), 502 );
			}

			$subscription = $this->id_of( $session['subscription'] ?? null );
			$reference    = $this->session_reference( $session );

			return PaymentResult::paid( $reference, $amount, $currency, $subscription );
		}

		if ( 'unpaid' === $payment_status && in_array( $status, [ 'open', 'expired' ], true ) ) {
			return PaymentResult::none();
		}

		if ( 'unpaid' === $payment_status && 'complete' === $status ) {
			return PaymentResult::pending();
		}

		return PaymentResult::failed( smliser__( 'Stripe reports that the payment was not completed.' ) );
	}

	/**
	 * The PaymentIntent of a checkout session: the session's own
	 * payment_intent for mode=payment. For mode=subscription the first invoice
	 * is created just after, so its PaymentIntent is not on the session; fall
	 * back to the session ID (the subscription reference drives renewals).
	 *
	 * @param array<string, mixed> $session
	 */
	private function session_reference( array $session ) : string {
		$intent = $this->id_of( $session['payment_intent'] ?? null );

		return '' !== $intent ? $intent : $this->id_of( $session['id'] ?? '' );
	}

	/**
	 * A PaymentIntent (or any Stripe object) as its ID: a bare string, or an
	 * expanded object with an "id".
	 */
	private function id_of( mixed $value ) : string {
		if ( is_string( $value ) ) {
			return $value;
		}

		return is_array( $value ) ? $this->text( $value['id'] ?? '' ) : '';
	}

	private function api( string $method, string $path, array $data = [] ) : array|Exception {
		if ( '' === $this->secret_key ) {
			return $this->error( 'not_configured', smliser__( 'Stripe is not configured.' ), 503 );
		}

		$url     = self::API_URL . $path;
		$headers = [
			'Authorization'  => 'Bearer ' . $this->secret_key,
			'Stripe-Version' => self::API_VERSION,
			'Accept'         => 'application/json',
		];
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

	/**
	 * Where the widget fetches this purchase's client secret on demand: the
	 * purchase's payment-secret action, which authorises the buyer.
	 */
	private function secret_url( string $checkout_id ) : string {
		return $this->urlmanager->url( sprintf( '%s/purchase/%s', SalesUrls::CHECKOUT_PATH, $checkout_id ) )
			->append_path( 'payment-secret' )
			->url();
	}

	private function error( string $code, string $message, int $status ) : Exception {
		return new Exception( $code, $message, [ 'status' => $status ] );
	}

	private function text( mixed $value ) : string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
