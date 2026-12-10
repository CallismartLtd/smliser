<?php
/**
 * Example Pay: the monetization provider.
 */

declare( strict_types = 1 );

namespace ExamplePay;

use DateTimeImmutable;
use Callismart\Http\HttpClient;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Providers\RecoverableHostedCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Providers\WebhookProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SalesUrls;

/**
 * Sells tiers through a (pretend) hosted checkout and turns its signed
 * webhooks into sale events. Swap the two marked parts for a real payment
 * platform's API.
 *
 * Webhook body (JSON), signed with HMAC-SHA256 of the raw body and the
 * webhook secret, in the header "X-Example-Signature: sha256=<hex>":
 *   { "id": "evt_1", "type": "order.paid", "order": "ord_1", "tier_id": 4,
 *     "checkout_id": "<core checkout ID>", "amount_minor": 4900, "currency": "USD",
 *     "email": "buyer@example.com", "name": "Ada" }
 * Subsequent renewal, refund and cancellation events also include checkout_id.
 */
final class ExamplePayProvider implements RecoverableHostedCheckoutProviderInterface, WebhookProviderInterface {

	private string $secret   = '';
	private string $base_url = '';
	private string $api_key = '';

	public function __construct( private SalesUrls $urls, private HttpClient $http ) {}

	public static function get_id() : string {
		return 'example-pay';
	}

	public static function get_name() : string {
		return 'Example Pay';
	}

	public function get_settings_schema() : array {
		return [
			'checkout_base_url' => [
				'type'        => 'url',
				'label'       => 'Checkout page',
				'default'     => 'https://pay.example.com/checkout',
				'description' => 'Where buyers pay.',
				'required'    => true,
			],
			'webhook_secret' => [
				'type'        => 'text',
				'label'       => 'Webhook secret',
				'default'     => '',
				'description' => sprintf( 'Signs the webhooks. Point the platform at %s.', $this->urls->webhook_url( self::get_id() )->url() ),
				'required'    => true,
			],
			'api_key' => [
				'type'        => 'text',
				'label'       => 'API key',
				'default'     => '',
				'description' => 'Used for server-side checkout verification.',
				'required'    => true,
			],
		];
	}

	public function set_settings( array $settings ) : void {
		$this->secret   = (string) ( $settings['webhook_secret'] ?? '' );
		$this->base_url = (string) ( $settings['checkout_base_url'] ?? '' );
		$this->api_key  = (string) ( $settings['api_key'] ?? '' );
	}

	public function get_tier_schema( HostedAppsInterface $app ) : array {
		return [
			'price' => [
				'type'        => 'text',
				'label'       => 'Price',
				'default'     => '',
				'description' => 'As buyers read it, e.g. "$49 / year".',
				'required'    => true,
			],
			'amount_minor' => [
				'type'        => 'number',
				'label'       => 'Amount in minor units',
				'default'     => '',
				'description' => 'The exact amount to verify, in the currency’s minor units.',
				'required'    => true,
			],
			'currency' => [
				'type'        => 'text',
				'label'       => 'Currency',
				'default'     => '',
				'description' => 'Three-letter ISO currency code.',
				'required'    => true,
			],
		];
	}

	public function prepare_tier_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$price = trim( (string) ( $input['price'] ?? '' ) );

		if ( '' === $price ) {
			return new Exception( 'missing_price', 'Enter the price.', [ 'status' => 400, 'field_id' => 'price' ] );
		}
		$amount = filter_var( $input['amount_minor'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		$currency = strtoupper( trim( is_string( $input['currency'] ?? null ) ? $input['currency'] : '' ) );
		if ( false === $amount || 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return new Exception( 'invalid_amount', 'Enter a valid amount and currency.', [ 'status' => 400 ] );
		}
		return [ 'price' => $price, 'amount_minor' => $amount, 'currency' => $currency ];
	}

	public function get_channel( array $data ) : string {
		return ''; // One seller: no channels.
	}

	public function get_offer( PricingTier $tier ) : array {
		return [
			'price'        => (string) ( $tier->get_provider_data()['price'] ?? '' ),
			'checkout_url' => $this->urls->checkout_url( $tier )->url(),
		];
	}

	public function create_checkout( CheckoutRequest $request ) : CheckoutSession|Exception {
		$expected = $this->expected_hosted_payment( $request->tier );
		if ( '' === $this->base_url || '' === $this->api_key || 1 !== preg_match( '/^[a-f0-9]{32}$/', $request->checkout_id ) || $expected instanceof Exception ) {
			return new Exception( 'not_configured', 'Example Pay has no checkout page set.', [ 'status' => 503 ] );
		}

		// A real provider calls its platform here to create the payment page,
		// passing the tier ID and provider ID along so its webhook can report them.
		$url = $this->base_url . '?' . http_build_query( [
			'tier'     => $request->tier->get_id(),
			'provider' => $request->provider_id,
			'email'    => $request->licensee_email,
			'success'  => $request->success_url,
			'cancel'   => $request->cancel_url,
			'checkout_id' => $request->checkout_id,
			'amount_minor' => $expected['amount_minor'],
			'currency' => $expected['currency'],
		] );

		return new CheckoutSession( $url, $request->checkout_id );
	}

	public function expected_hosted_payment( PricingTier $tier ) : array|Exception {
		$data = $tier->get_provider_data();
		if ( ! is_int( $data['amount_minor'] ?? null ) || $data['amount_minor'] < 0
			|| ! is_string( $data['currency'] ?? null ) || 1 !== preg_match( '/^[A-Z]{3}$/', $data['currency'] ) ) {
			return new Exception( 'invalid_amount', 'Enter a valid amount and currency.', [ 'status' => 400 ] );
		}
		return [ 'amount_minor' => $data['amount_minor'], 'currency' => $data['currency'] ];
	}

	/**
	 * Illustrative API: replace the example endpoint with the real provider's
	 * authenticated lookup, and verify its checkout, tier and payment state.
	 */
	public function verify_hosted_checkout( Purchase $purchase ) : SaleEvent|CheckoutSession|Exception {
		$id = $purchase->get_checkout_id();
		$expected = $purchase->hosted_checkout_expected_payment();
		if ( '' === $this->api_key || 1 !== preg_match( '/^[a-f0-9]{32}$/', $id ) || $purchase->get_provider_reference() !== $id || null === $expected ) {
			return new Exception( 'verification_unavailable', 'Checkout verification is unavailable.', [ 'status' => 503 ] );
		}
		try {
			$response = $this->http->get( 'https://api.example.com/v1/checkouts/' . $id, [
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept' => 'application/json',
			], [ 'timeout' => 15, 'max_redirects' => 0 ] );
			$data = $response->json();
			if ( ! $response->is_success() || ! is_array( $data ) || $id !== ( $data['checkout_id'] ?? null )
				|| $purchase->get_provider_id() !== ( $data['provider_id'] ?? null )
				|| $purchase->get_tier_id() !== ( $data['tier_id'] ?? null )
				|| $expected['amount_minor'] !== ( $data['amount_minor'] ?? null ) || $expected['currency'] !== ( $data['currency'] ?? null ) ) {
				return new Exception( 'verification_failed', 'Checkout could not be verified.', [ 'status' => 409 ] );
			}
			if ( 'pending' === ( $data['status'] ?? null ) && is_string( $data['checkout_url'] ?? null ) ) {
				return new CheckoutSession( $data['checkout_url'], $id );
			}
			if ( 'paid' !== ( $data['status'] ?? null ) || ! is_string( $data['email'] ?? null )
				|| ! filter_var( $data['email'], FILTER_VALIDATE_EMAIL ) ) {
				return new Exception( 'sale_not_confirmed', 'Checkout could not be verified.', [ 'status' => 409 ] );
			}
			return SaleEvent::purchased(
				$purchase->get_provider_id(), $id, $purchase->get_tier_id(), $data['email'],
				is_string( $data['name'] ?? null ) ? $data['name'] : '', checkout_id: $id,
				amount_minor: $expected['amount_minor'], currency: $expected['currency']
			);
		} catch ( \Throwable $e ) {
			return new Exception( 'verification_unavailable', 'Checkout verification is unavailable.', [ 'status' => 503 ] );
		}
	}

	public function handle_webhook( Request $request ) : array|Exception {
		$body     = $request->getContent();
		$expected = 'sha256=' . hash_hmac( 'sha256', $body, $this->secret );

		if ( '' === $this->secret || ! hash_equals( $expected, $request->get_header( 'X-Example-Signature' ) ) ) {
			return new Exception( 'bad_signature', 'The webhook signature does not match.', [ 'status' => 401 ] );
		}

		$data = json_decode( $body, true );

		if ( ! is_array( $data ) || empty( $data['order'] ) ) {
			return new Exception( 'bad_body', 'The webhook body is not a sale.', [ 'status' => 400 ] );
		}

		$id = (string) ( $data['id'] ?? '' );
		$checkout_id = is_string( $data['checkout_id'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $data['checkout_id'] )
			? $data['checkout_id'] : '';
		$type = (string) ( $data['type'] ?? '' );
		if ( in_array( $type, [ 'order.paid', 'subscription.renewed', 'order.refunded', 'subscription.cancelled' ], true ) && '' === $checkout_id ) {
			return new Exception( 'verification_failed', 'Checkout could not be verified.', [ 'status' => 409 ] );
		}
		$reference = $checkout_id;
		$amount = null;
		$currency = '';
		if ( 'order.paid' === ( $data['type'] ?? null ) && '' !== $checkout_id ) {
			$purchase = Purchase::get_by_checkout_id( $checkout_id );
			$expected = $purchase?->hosted_checkout_expected_payment();
			if ( ! $purchase || self::get_id() !== $purchase->get_provider_id() || $purchase->get_tier_id() !== ( $data['tier_id'] ?? null )
				|| null === $expected || $expected['amount_minor'] !== ( $data['amount_minor'] ?? null ) || $expected['currency'] !== ( $data['currency'] ?? null ) ) {
				return new Exception( 'verification_failed', 'Checkout could not be verified.', [ 'status' => 409 ] );
			}
			$amount = $expected['amount_minor'];
			$currency = $expected['currency'];
		}

		return match ( (string) ( $data['type'] ?? '' ) ) {
			'order.paid'             => [ SaleEvent::purchased( self::get_id(), $reference, (int) ( $data['tier_id'] ?? 0 ), (string) ( $data['email'] ?? '' ), (string) ( $data['name'] ?? '' ), $id, $checkout_id, $amount, $currency ) ],
			'subscription.renewed'   => [ SaleEvent::renewed( self::get_id(), $reference, empty( $data['ends_at'] ) ? null : new DateTimeImmutable( (string) $data['ends_at'] ), $id, $checkout_id ) ],
			'order.refunded'         => [ SaleEvent::refunded( self::get_id(), $reference, $id, $checkout_id ) ],
			'subscription.cancelled' => [ SaleEvent::cancelled( self::get_id(), $reference, $id, $checkout_id ) ],
			default                  => [], // Not about a sale: acknowledged, nothing to do.
		};
	}
}
