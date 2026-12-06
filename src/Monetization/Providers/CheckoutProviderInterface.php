<?php
/**
 * Checkout provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;
use SmartLicenseServer\Monetization\Sales\CheckoutSession;

/**
 * A provider that sells through a hosted checkout (a payment page it creates per sale).
 *
 * Optional: implement it next to MonetizationProviderInterface. The core
 * then offers a "buy" link for each tier this provider sells,
 * SalesUrls::checkout_url( $tier ), which a provider returns as the
 * checkout_url of get_offer(). When a buyer follows it, the core checks the
 * tier is for sale (active tier, monetization on), builds a
 * CheckoutRequest and calls create_checkout(); the buyer is redirected to
 * the session's URL.
 *
 * The sale is completed by the provider's webhook (WebhookProviderInterface):
 * the checkout itself issues nothing. Pass the tier ID and the request's
 * provider ID to the payment platform (e.g. as metadata), so the webhook can
 * report the sale for the right tier.
 */
interface CheckoutProviderInterface extends MonetizationProviderInterface {

	/**
	 * Start a checkout for a tier.
	 *
	 * @param CheckoutRequest $request The tier, the buyer when signed in, and the return URLs.
	 * @return CheckoutSession|Exception Where the buyer pays, or why no checkout was started
	 *                                   (with an HTTP "status" in its data).
	 */
	public function create_checkout( CheckoutRequest $request ) : CheckoutSession|Exception;
}
