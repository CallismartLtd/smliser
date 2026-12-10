<?php
/**
 * Optional provider-side verification for administrator-reviewed checkouts.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\SaleEvent;

/**
 * Lets the core request an authoritative, server-to-server verification when
 * an administrator reviews an unresolved provider checkout.
 *
 * Return one purchased event only when the provider identifies exactly one
 * settled payment for this saved checkout. Check the provider's checkout
 * reference, tier and paid amount/currency against its authoritative records.
 * If the lookup is absent, ambiguous, or cannot establish the payment, return
 * an Exception; never infer payment from a browser callback or administrator
 * supplied transaction identifier.
 */
interface AdminPurchaseVerificationInterface extends MonetizationProviderInterface {

	public function verify_admin_purchase( Purchase $purchase ) : SaleEvent|Exception;
}
