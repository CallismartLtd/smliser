<?php
/**
 * Optional provider support for administrator-attested payment confirmation.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Sales\SaleEvent;

/**
 * Providers may opt in when saved checkout data can safely identify a sale
 * and its later lifecycle events without a provider lookup or admin IDs.
 */
interface AdminPurchaseAttestationInterface extends MonetizationProviderInterface {

	public function can_attest_admin_purchase( Purchase $purchase, string $buyer_email = '' ) : bool;

	public function attest_admin_purchase( Purchase $purchase, string $buyer_email = '' ) : SaleEvent|Exception;
}
