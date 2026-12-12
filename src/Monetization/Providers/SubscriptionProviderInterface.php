<?php
/**
 * Subscription provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Exceptions\Exception;

/**
 * An on-site provider that can stop a subscription it bills. Optional.
 *
 * With it, buyers can stop automatic renewal from My licenses. The license
 * keeps working to its end.
 */
interface SubscriptionProviderInterface extends OnsiteProviderInterface {

	/**
	 * Stop billing a subscription.
	 *
	 * @param string $subscription_reference The provider's ID of the subscription.
	 * @return true|Exception
	 */
	public function cancel_subscription( string $subscription_reference ) : true|Exception;
}
