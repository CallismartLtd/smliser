<?php
/**
 * Client secret provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;

/**
 * A provider whose embedded widget needs a client-side secret from the
 * platform in the buyer's browser — Stripe's embedded Checkout client secret,
 * say.
 *
 * The secret is never embedded in a checkout step or a page: the widget asks
 * the server for it (fetchClientSecret), and the server answers here only for
 * the buyer's own open purchase. That keeps the credential out of responses,
 * logs and history, and lets the server authorise every fetch.
 */
interface ClientSecretProviderInterface {

	/**
	 * A client-side secret for a payment, for the provider's own ID of it.
	 *
	 * @param string $provider_reference The provider's ID of the payment.
	 * @return string|Exception The secret, or an Exception (with an HTTP "status" in its data).
	 */
	public function client_secret( string $provider_reference ) : string|Exception;
}
