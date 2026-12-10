<?php
/**
 * Optional server-verified hosted checkout recovery contract.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;
use SmartLicenseServer\Monetization\Sales\SaleEvent;

/**
 * Implement alongside CheckoutProviderInterface to opt in to hosted recovery.
 *
 * create_checkout() must return a non-empty, stable sale reference, attach the
 * checkout ID to the provider's metadata and use that same reference in all
 * webhooks. Verification must query an authoritative server-side source, never
 * browser-supplied payment status. Snapshot the expected amount and currency
 * from the tier before checkout. Before returning a purchased event, compare
 * the authoritative provider's checkout ID, provider, tier, paid amount and
 * currency to that original snapshot, and require a confirmed payment. Include
 * the verified amount in minor units and ISO currency in the event. Never use
 * the current tier price, browser input or the provider's expected amount as
 * proof of what was actually paid. Return a session only when the existing
 * checkout can safely be continued without creating another payment.
 */
interface RecoverableHostedCheckoutProviderInterface extends CheckoutProviderInterface {

	/** @return array{amount_minor:int,currency:string}|Exception */
	public function expected_hosted_payment( PricingTier $tier ) : array|Exception;

	public function verify_hosted_checkout( Purchase $purchase ) : SaleEvent|CheckoutSession|Exception;
}
