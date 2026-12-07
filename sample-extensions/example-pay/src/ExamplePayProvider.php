<?php
/**
 * Example Pay: the monetization provider.
 */

declare( strict_types = 1 );

namespace ExamplePay;

use DateTimeImmutable;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Providers\CheckoutProviderInterface;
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
 *     "email": "buyer@example.com", "name": "Ada" }
 *   { "id": "evt_2", "type": "subscription.renewed", "order": "ord_1", "ends_at": "2027-06-01" }
 *   { "id": "evt_3", "type": "order.refunded", "order": "ord_1" }
 *   { "id": "evt_4", "type": "subscription.cancelled", "order": "ord_1" }
 */
final class ExamplePayProvider implements CheckoutProviderInterface, WebhookProviderInterface {

	private string $secret   = '';
	private string $base_url = '';

	public function __construct( private SalesUrls $urls ) {}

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
		];
	}

	public function set_settings( array $settings ) : void {
		$this->secret   = (string) ( $settings['webhook_secret'] ?? '' );
		$this->base_url = (string) ( $settings['checkout_base_url'] ?? '' );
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
		];
	}

	public function prepare_tier_data( array $input, HostedAppsInterface $app ) : array|Exception {
		$price = trim( (string) ( $input['price'] ?? '' ) );

		if ( '' === $price ) {
			return new Exception( 'missing_price', 'Enter the price.', [ 'status' => 400, 'field_id' => 'price' ] );
		}

		return [ 'price' => $price ];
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
		if ( '' === $this->base_url ) {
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
		] );

		return new CheckoutSession( $url );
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

		$id    = (string) ( $data['id'] ?? '' );
		$order = (string) $data['order'];

		return match ( (string) ( $data['type'] ?? '' ) ) {
			'order.paid'             => [ SaleEvent::purchased( self::get_id(), $order, (int) ( $data['tier_id'] ?? 0 ), (string) ( $data['email'] ?? '' ), (string) ( $data['name'] ?? '' ), $id ) ],
			'subscription.renewed'   => [ SaleEvent::renewed( self::get_id(), $order, empty( $data['ends_at'] ) ? null : new DateTimeImmutable( (string) $data['ends_at'] ), $id ) ],
			'order.refunded'         => [ SaleEvent::refunded( self::get_id(), $order, $id ) ],
			'subscription.cancelled' => [ SaleEvent::cancelled( self::get_id(), $order, $id ) ],
			default                  => [], // Not about a sale: acknowledged, nothing to do.
		};
	}
}
