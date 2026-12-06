<?php
/**
 * Checkout session class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use InvalidArgumentException;

/**
 * A checkout a provider started: where the buyer goes to pay.
 *
 * Returned by CheckoutProviderInterface::create_checkout(); the core
 * redirects the buyer to $url.
 */
final class CheckoutSession {

	/**
	 * @param string $url       The provider's checkout page (https).
	 * @param string $reference The provider's reference for the sale, when it is known already; informational.
	 * @throws InvalidArgumentException When the URL is not an absolute http(s) URL.
	 */
	public function __construct(
		public readonly string $url,
		public readonly string $reference = ''
	) {
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );

		if ( ! in_array( $scheme, [ 'https', 'http' ], true ) || '' === (string) parse_url( $url, PHP_URL_HOST ) ) {
			throw new InvalidArgumentException( 'A checkout session needs an absolute http(s) URL.' );
		}
	}
}
