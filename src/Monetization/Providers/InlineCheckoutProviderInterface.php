<?php
/**
 * Inline checkout provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Sales\CheckoutRequest;

/**
 * A checkout provider that uses an application-hosted, themed payment page.
 *
 * The core creates the View and its common checkout fields. The provider
 * adds its scripts and public configuration to that View; the active theme
 * renders the page. A provider may set a `provider_fields` array on the View
 * to add fields to the shared buyer form, and a `provider_reference` string
 * to record its checkout reference before payment. The provider remains
 * responsible for verifying payment with its platform before reporting a sale.
 */
interface InlineCheckoutProviderInterface extends CheckoutProviderInterface {

	/**
	 * Prepare provider-specific fields, assets and configuration for the themed page.
	 *
	 * @param CheckoutRequest $request The tier, buyer when signed in, and return URLs.
	 * @param View            $view    The checkout page created by the core.
	 * @return Exception|null Why the checkout cannot start, or null when ready.
	 */
	public function prepare_inline_checkout( CheckoutRequest $request, View $view ) : ?Exception;
}
