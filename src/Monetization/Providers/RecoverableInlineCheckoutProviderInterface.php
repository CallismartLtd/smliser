<?php
/**
 * Inline checkout verification recovery contract.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Monetization\Purchase;

/**
 * Supplies a same-origin, CSRF-protected endpoint which verifies the existing
 * checkout with the provider and fulfills only an authoritative payment.
 */
interface RecoverableInlineCheckoutProviderInterface extends InlineCheckoutProviderInterface {

	/** @return array{url:string, payload:array<string, string>} */
	public function checkout_recovery( Purchase $purchase ) : array;
}
