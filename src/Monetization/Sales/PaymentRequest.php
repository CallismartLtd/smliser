<?php
/**
 * Payment request class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\TierOffer;

/**
 * What an on-site provider knows about the purchase it is paid for.
 *
 * Built by the server from the purchase (from_purchase()); providers only
 * read it.
 */
final class PaymentRequest {

	/**
	 * @param string               $checkout_id            The server's ID of the purchase (32 hex characters). Send it to the platform.
	 * @param int                  $amount_minor           What to charge, in minor units.
	 * @param string               $currency               In this ISO 4217 currency.
	 * @param bool                 $recurring              Whether to set up a subscription billed every term.
	 * @param string               $term_unit              The billing interval: "day", "month", "year" ("lifetime" when not recurring).
	 * @param int                  $term_length            Units per interval.
	 * @param int                  $tier_id                The tier being bought.
	 * @param string               $tier_name
	 * @param string               $app_name
	 * @param string               $buyer_email
	 * @param string               $buyer_name
	 * @param array<string, mixed> $offer                  This provider's fields for the tier (prepare_offer_data()).
	 * @param string               $return_url             The purchase page: where a redirect provider sends the buyer back.
	 * @param string               $payment_reference      The provider's payment reference saved so far; empty at start.
	 * @param string               $subscription_reference The provider's subscription reference saved so far.
	 * @param int                  $renews_license_id      The license being renewed by hand; 0 for a new license.
	 * @param array<string, mixed> $app_settings           The app's settings for this provider (AppSettingsProviderInterface); [] for none.
	 */
	public function __construct(
		public readonly string $checkout_id,
		public readonly int $amount_minor,
		public readonly string $currency,
		public readonly bool $recurring,
		public readonly string $term_unit,
		public readonly int $term_length,
		public readonly int $tier_id,
		public readonly string $tier_name,
		public readonly string $app_name,
		public readonly string $buyer_email,
		public readonly string $buyer_name,
		public readonly array $offer,
		public readonly string $return_url,
		public readonly string $payment_reference = '',
		public readonly string $subscription_reference = '',
		public readonly int $renews_license_id = 0,
		public readonly array $app_settings = []
	) {}

	/**
	 * The request for a purchase.
	 *
	 * @param Purchase       $purchase
	 * @param TierOffer|null $offer      The provider's offer on the tier.
	 * @param string         $return_url The purchase page.
	 * @param array<string, mixed> $app_settings The app's settings for the provider.
	 * @return self
	 */
	public static function from_purchase( Purchase $purchase, ?TierOffer $offer, string $return_url, array $app_settings = [] ) : self {
		$terms = $purchase->get_terms();

		return new self(
			checkout_id: $purchase->get_checkout_id(),
			amount_minor: (int) $purchase->get_amount_minor(),
			currency: $purchase->get_currency(),
			recurring: $purchase->is_recurring(),
			term_unit: (string) ( $terms['term_unit'] ?? 'lifetime' ),
			term_length: (int) ( $terms['term_length'] ?? 1 ),
			tier_id: $purchase->get_tier_id(),
			tier_name: $purchase->get_tier_name(),
			app_name: $purchase->get_app_name(),
			buyer_email: $purchase->get_buyer_email(),
			buyer_name: $purchase->get_buyer_name(),
			offer: $offer?->get_data() ?? [],
			return_url: $return_url,
			payment_reference: $purchase->get_provider_reference(),
			subscription_reference: $purchase->get_subscription_reference(),
			renews_license_id: $purchase->get_renews_license_id(),
			app_settings: $app_settings
		);
	}
}
