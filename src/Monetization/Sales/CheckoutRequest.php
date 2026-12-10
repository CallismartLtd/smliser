<?php
/**
 * Checkout request class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\PricingTier;

/**
 * A buyer asking to buy a tier: what a checkout provider needs to start a sale.
 *
 * Built by the core's checkout route (CheckoutActions) once it has checked
 * the tier is for sale; passed to a checkout provider's hosted or inline
 * checkout method.
 */
final class CheckoutRequest {

	/**
	 * @param PricingTier       $tier           The tier being bought.
	 * @param AbstractHostedApp $app            The app the tier belongs to.
	 * @param string            $provider_id    The tier's full provider ID ("<provider>[:<channel>]").
	 *                                          Report sales of this checkout with it (SaleEvent).
	 * @param string            $licensee_email The signed-in buyer's email; empty for a guest
	 *                                          (the provider's checkout then asks for it).
	 * @param string            $licensee_name  The signed-in buyer's name; empty for a guest.
	 * @param string            $success_url    Where to send the buyer after paying.
	 * @param string            $cancel_url     Where to send the buyer when they give up.
	 * @param string            $checkout_id   The core's opaque ledger ID; attach it to provider metadata and callbacks.
	 * @param int               $user_id       Signed-in buyer ID, or 0 for a guest.
	 * @param string            $price         The display price shown on the core checkout page.
	 * @param bool              $email_verified Whether the signed-in buyer verified their email.
	 * @param string            $browser_hash   Guest browser capability digest; never the cookie itself.
	 */
	public function __construct(
		public readonly PricingTier $tier,
		public readonly AbstractHostedApp $app,
		public readonly string $provider_id,
		public readonly string $licensee_email,
		public readonly string $licensee_name,
		public readonly string $success_url,
		public readonly string $cancel_url,
		public readonly string $checkout_id = '',
		public readonly int $user_id = 0,
		public readonly string $price = '',
		public readonly bool $email_verified = false,
		public readonly string $browser_hash = ''
	) {}
}
