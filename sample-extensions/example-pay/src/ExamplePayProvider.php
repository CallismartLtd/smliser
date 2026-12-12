<?php
/**
 * Example Pay: the monetization provider.
 */

declare( strict_types = 1 );

namespace ExamplePay;

use Callismart\Http\HttpClient;
use DateTimeImmutable;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\Providers\SubscriptionProviderInterface;
use SmartLicenseServer\Monetization\Providers\PaymentWebhookInterface;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

/**
 * An on-site provider for a (pretend) payment platform with a hosted
 * payment page, an API and signed webhooks. Swap the marked platform calls
 * for a real platform's API.
 *
 * The server owns the price: the tier's price in the chosen currency is in
 * the PaymentRequest. The provider charges it and reports what was paid;
 * the server checks the amount and issues the license.
 *
 * Webhook body (JSON), signed with HMAC-SHA256 of the raw body and the
 * webhook secret, in the header "X-Example-Signature: sha256=<hex>":
 *   { "id": "evt_1", "type": "payment.succeeded", "checkout_id": "<server checkout ID>",
 *     "payment": "pay_1", "amount_minor": 4900, "currency": "USD", "subscription": "sub_1" }
 * Other types: payment.failed (checkout_id), subscription.charged
 * (subscription, payment, amount_minor, currency, paid_until),
 * payment.refunded (payment), subscription.cancelled (subscription).
 */
final class ExamplePayProvider implements PaymentWebhookInterface, SubscriptionProviderInterface {

	private const API = 'https://api.example.com/v1/';

	private string $secret   = '';
	private string $base_url = '';
	private string $api_key  = '';

	public function __construct( private SalesUrls $urls, private HttpClient $http, private URLManager $urlmanager ) {}

	public static function get_id() : string {
		return 'example-pay';
	}

	public static function get_name() : string {
		return 'Example Pay';
	}

	/**
	 * The icon in assets/, which the server publishes to the public
	 * extensions folder. Returning null shows the generic payment icon.
	 */
	public function get_icon() : ?URL {
		return $this->urlmanager->extensions_url( 'example-pay/icon.svg', [ 'version' => '1.1.0' ] );
	}

	/**
	 * One short line under the name at checkout. Translate it in a real
	 * provider.
	 */
	public function get_description() : string {
		return 'Pay on Example Pay’s secure payment page';
	}

	public function get_settings_schema() : array {
		return [
			'checkout_base_url' => [
				'type'        => 'url',
				'label'       => 'Payment page',
				'default'     => 'https://pay.example.com/checkout',
				'description' => 'Where buyers pay.',
				'required'    => true,
			],
			'api_key' => [
				'type'        => 'text',
				'label'       => 'API key',
				'default'     => '',
				'description' => 'Used to look payments up.',
				'required'    => true,
			],
			'webhook_secret' => [
				'type'        => 'text',
				'label'       => 'Webhook secret',
				'default'     => '',
				'description' => sprintf( 'Signs the webhooks. Point the platform at %s.', $this->urls->webhook_url( self::get_id() )->url() ),
				'required'    => true,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->base_url = (string) ( $settings['checkout_base_url'] ?? '' );
		$this->api_key  = (string) ( $settings['api_key'] ?? '' );
		$this->secret   = (string) ( $settings['webhook_secret'] ?? '' );
	}

	/**
	 * What the provider needs per tier besides its price. Here: an optional
	 * statement descriptor.
	 */
	public function get_offer_schema( HostedAppsInterface $app ) : array {
		return [
			'descriptor' => [
				'type'        => 'text',
				'label'       => 'Statement text',
				'default'     => '',
				'description' => 'Shown on the buyer’s card statement (up to 22 characters).',
			],
		];
	}

	public function prepare_offer_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$descriptor = trim( (string) ( $input['descriptor'] ?? '' ) );

		if ( strlen( $descriptor ) > 22 ) {
			return new Exception( 'invalid_descriptor', 'Use at most 22 characters.', [ 'status' => 400, 'field_id' => 'descriptor' ] );
		}

		return [ 'descriptor' => $descriptor ];
	}

	public function is_ready() : bool {
		return '' !== $this->base_url && '' !== $this->api_key && '' !== $this->secret;
	}

	public function get_currencies() : array {
		return []; // Any currency.
	}

	public function supports_recurring() : bool {
		return true;
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		if ( ! $this->is_ready() ) {
			return new Exception( 'not_configured', 'Example Pay is not set up.', [ 'status' => 503 ] );
		}

		// Platform call: a real provider creates the payment session through its API
		// and redirects to the URL it returns. Pass the checkout ID so webhooks report it.
		$url = $this->base_url . '?' . http_build_query( [
			'checkout_id' => $request->checkout_id,
			'amount'      => $request->amount_minor,
			'currency'    => $request->currency,
			'email'       => $request->buyer_email,
			'description' => sprintf( '%s: %s', $request->app_name, $request->tier_name ),
			'descriptor'  => (string) ( $request->offer['descriptor'] ?? '' ),
			'interval'    => $request->recurring ? sprintf( '%d %s', $request->term_length, $request->term_unit ) : '',
			'return_url'  => $request->return_url,
		] );

		return PaymentStep::redirect( $url );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
		if ( '' === $this->api_key ) {
			return new Exception( 'not_configured', 'Example Pay is not set up.', [ 'status' => 503 ] );
		}

		// Platform call: look the payment up by the server's checkout ID. Never trust the hint.
		try {
			$response = $this->http->get( self::API . 'payments?checkout_id=' . rawurlencode( $request->checkout_id ), [
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
			], [ 'timeout' => 15, 'max_redirects' => 0 ] );
		} catch ( \Throwable $e ) {
			return new Exception( 'platform_unreachable', 'Example Pay could not be reached.', [ 'status' => 503 ] );
		}

		$data = $response->json();

		if ( ! $response->is_success() || ! is_array( $data ) || $request->checkout_id !== ( $data['checkout_id'] ?? null ) ) {
			return new Exception( 'lookup_failed', 'The payment could not be looked up.', [ 'status' => 502 ] );
		}

		return match ( $data['status'] ?? '' ) {
			'succeeded' => PaymentResult::paid( (string) ( $data['payment'] ?? '' ), (int) ( $data['amount_minor'] ?? -1 ), (string) ( $data['currency'] ?? '' ), (string) ( $data['subscription'] ?? '' ) ),
			'failed'    => PaymentResult::failed( 'The payment was declined.' ),
			default     => PaymentResult::pending(),
		};
	}

	public function handle_webhook( Request $request ) : array|Exception {
		$body     = $request->getContent();
		$expected = 'sha256=' . hash_hmac( 'sha256', $body, $this->secret );

		if ( '' === $this->secret || ! hash_equals( $expected, (string) $request->get_header( 'X-Example-Signature' ) ) ) {
			return new Exception( 'bad_signature', 'The webhook signature does not match.', [ 'status' => 401 ] );
		}

		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			return new Exception( 'bad_body', 'The webhook body is not JSON.', [ 'status' => 400 ] );
		}

		$id      = (string) ( $data['id'] ?? '' );
		$string = static fn ( string $key ) : string => is_scalar( $data[ $key ] ?? null ) ? (string) $data[ $key ] : '';
		$amount = is_int( $data['amount_minor'] ?? null ) ? $data['amount_minor'] : -1;

		try {
			$until = '' !== $string( 'paid_until' ) ? new DateTimeImmutable( $string( 'paid_until' ) ) : null;
		} catch ( \Exception $e ) {
			return new Exception( 'bad_body', 'paid_until is not a date.', [ 'status' => 400 ] );
		}

		return match ( $string( 'type' ) ) {
			'payment.succeeded'      => [ PaymentEvent::paid( $string( 'checkout_id' ), $string( 'payment' ), $amount, $string( 'currency' ), $string( 'subscription' ), $id ) ],
			'payment.failed'         => [ PaymentEvent::failed( $string( 'checkout_id' ), $id ) ],
			'subscription.charged'   => [ PaymentEvent::renewed( $string( 'subscription' ), $string( 'payment' ), $amount, $string( 'currency' ), $id, $until ) ],
			'payment.refunded'       => [ PaymentEvent::refunded( $string( 'payment' ), $id ) ],
			'subscription.cancelled' => [ PaymentEvent::cancelled( $string( 'subscription' ), $id ) ],
			default                  => [], // Not about a payment: acknowledged, nothing to do.
		};
	}

	public function cancel_subscription( string $subscription_reference ) : true|Exception {
		// Platform call: cancel at the end of the paid term.
		try {
			$response = $this->http->post( self::API . 'subscriptions/' . rawurlencode( $subscription_reference ) . '/cancel', '', [
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
			], [ 'timeout' => 15, 'max_redirects' => 0 ] );
		} catch ( \Throwable $e ) {
			return new Exception( 'platform_unreachable', 'Example Pay could not be reached.', [ 'status' => 503 ] );
		}

		return $response->is_success() ? true : new Exception( 'not_cancelled', 'The subscription was not cancelled.', [ 'status' => 502 ] );
	}
}
