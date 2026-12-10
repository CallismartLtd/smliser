<?php
/**
 * Webhook provider interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\SaleEvent;

/**
 * A provider whose payment platform reports sales with webhooks.
 *
 * Optional: implement it next to MonetizationProviderInterface. The core
 * receives the provider's webhooks at one fixed URL,
 * SalesUrls::webhook_url( $provider_id ) (POST /smliser/v1/monetization/webhooks/<provider ID>),
 * and calls handle_webhook() with the request. The provider:
 *   1. verifies the request came from its platform (a signature over
 *      $request->getContent(), with a secret from its settings);
 *   2. turns the notification into zero or more SaleEvents or
 *      CheckoutStatusEvents, with its own provider ID (and channel).
 * The core then issues, extends, revokes or marks the license
 * (SaleFulfillment), idempotently, and fires a SaleProcessed event.
 *
 * Notifications the provider does not care about return an empty list.
 * The answer to the platform is 200 once every event is applied, or once
 * the failures are ones a retry cannot fix (an unknown tier); 503 when a
 * retry could succeed, so the platform delivers the webhook again.
 */
interface WebhookProviderInterface extends MonetizationProviderInterface {

	/**
	 * Verify a webhook and turn it into sale events.
	 *
	 * @param Request $request The webhook as received; the raw body is $request->getContent().
	 * @return list<SaleEvent|CheckoutStatusEvent>|Exception The events, or why the webhook is rejected:
	 *                                                       status 401 for a bad signature, 400 for a body it cannot read.
	 */
	public function handle_webhook( Request $request ) : array|Exception;
}
