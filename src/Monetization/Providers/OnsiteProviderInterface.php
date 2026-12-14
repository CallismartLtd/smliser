<?php
/**
 * On-site provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentResult;
use SmartLicenseServer\Monetization\Sales\PaymentStep;

/**
 * A provider that takes the payment on this server's checkout page.
 *
 * The server owns the checkout page, the purchase page, the confirmation
 * endpoint and the webhook URL, and enforces the sale guarantees
 * (SalesService). The provider only starts payments and looks them up.
 *
 * Methods that talk to the platform return an Exception (with an HTTP
 * "status" in its data) when they cannot answer; the buyer sees a generic
 * message and can try again.
 */
interface OnsiteProviderInterface extends MonetizationProviderInterface {

	/**
	 * Whether the provider is configured and can take payments. A provider
	 * that is not ready is not offered at checkout.
	 *
	 * @return bool
	 */
	public function is_ready() : bool;

	/**
	 * The provider's icon, shown beside its name at checkout and in the
	 * dashboards.
	 *
	 * An image the provider ships: for an extension, a file in its assets/
	 * folder, by URLManager::extensions_url(). SVG or PNG, square, readable
	 * at 150 pixels. Never markup: the URL is printed in an <img> tag.
	 *
	 * @return URL|null The image, or null for the generic payment icon.
	 */
	public function get_icon() : ?URL;

	/**
	 * One short line that tells buyers how they pay, shown under the name
	 * at checkout: "Cards, bank transfer and mobile money".
	 *
	 * Translated and plain text: it is escaped when printed. It may depend
	 * on the settings; "" for none.
	 *
	 * @return string
	 */
	public function get_description() : string;

	/**
	 * The currencies the provider can charge.
	 *
	 * @return list<string> ISO 4217 codes; [] for any currency.
	 */
	public function get_currencies() : array;

	/**
	 * Whether the provider can bill the buyer every term by itself.
	 *
	 * @return bool
	 */
	public function supports_recurring() : bool;

	/**
	 * Start paying for a purchase.
	 *
	 * Send $request->checkout_id to the platform (as metadata) so later
	 * lookups and webhooks can name the purchase.
	 *
	 * @param PaymentRequest $request
	 * @return PaymentStep|Exception What the buyer does next.
	 */
	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception;

	/**
	 * Look the payment for a purchase up with the platform, server to server.
	 *
	 * Report the amount and currency actually paid, as the platform has
	 * them. $hint holds what the buyer's browser sent (a transaction ID):
	 * use it only to find the payment, never as proof of it.
	 *
	 * @param PaymentRequest       $request
	 * @param array<string, mixed> $hint
	 * @return PaymentResult|Exception
	 */
	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception;
}
