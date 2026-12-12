<?php
/**
 * Sales URLs class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\PricingTier;
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\RESTAPI\RESTProviderInterface;

/**
 * The fixed URLs the server serves for sales.
 *
 *   checkout_url( $tier )        GET  /checkout/<tier ID>: the tier's checkout page.
 *   purchase_url( $purchase )    GET  /checkout/purchase/<checkout ID>: one purchase's page, where
 *                                     redirect providers send the buyer back.
 *   webhook_url( $provider_id )  POST /smliser/v1/monetization/webhooks/<provider ID>: receives
 *                                     the provider's webhooks (WebhookProviderInterface).
 *
 * Give the webhook URL to the payment platform (show it on the provider's
 * settings, for example).
 */
final class SalesUrls {

	/**
	 * Path of the checkout route.
	 */
	public const CHECKOUT_PATH = 'checkout';

	/**
	 * Route of the webhooks, inside the REST API version.
	 */
	public const WEBHOOK_ROUTE = 'monetization/webhooks';

	/**
	 * @param URLManager $urlmanager The application's URLs.
	 */
	public function __construct(
		private URLManager $urlmanager
	) {}

	/**
	 * Where buyers start buying a tier.
	 *
	 * @param PricingTier $tier
	 * @return URL
	 */
	public function checkout_url( PricingTier $tier ) : URL {
		return $this->urlmanager->url( sprintf( '%s/%d', self::CHECKOUT_PATH, $tier->get_id() ) );
	}

	/**
	 * A purchase's page.
	 *
	 * @param Purchase $purchase
	 * @return URL
	 */
	public function purchase_url( Purchase $purchase ) : URL {
		return $this->urlmanager->url( sprintf( '%s/purchase/%s', self::CHECKOUT_PATH, $purchase->get_checkout_id() ) );
	}

	/**
	 * Where a provider's payment platform posts its webhooks.
	 *
	 * @param string $provider_id The provider ID; a channel, if given, is left out
	 *                            (one URL per provider; the events carry the channel).
	 * @return URL
	 */
	public function webhook_url( string $provider_id ) : URL {
		return $this->urlmanager->url( sprintf(
			'%s/v1/%s/%s',
			RESTProviderInterface::PREFIX,
			self::WEBHOOK_ROUTE,
			MonetizationRegistry::parse_provider_id( $provider_id )['provider']
		) );
	}
}
