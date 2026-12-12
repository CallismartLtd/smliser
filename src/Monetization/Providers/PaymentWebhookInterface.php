<?php
/**
 * Payment webhook interface file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Providers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Providers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Sales\PaymentEvent;

/**
 * An on-site provider whose payment platform sends webhooks. Optional.
 *
 * This is for payment notifications only: what it returns are payment
 * events (paid, failed, renewed, refunded, cancelled) that the server
 * applies to purchases and licenses. An extension that receives other
 * webhooks registers a route of its own (Router::post()) and verifies them
 * itself; it does not need to be a monetization provider.
 *
 * The server receives them at SalesUrls::webhook_url( $provider_id )
 * (POST /smliser/v1/monetization/webhooks/<provider ID>) and calls
 * handle_webhook(). The provider verifies the request came from its
 * platform and turns it into PaymentEvents; the server applies them
 * (SalesService::apply_events()).
 *
 * The platform gets 200 when every event was applied, or failed for a
 * reason a retry cannot fix; 503 when a retry could succeed.
 */
interface PaymentWebhookInterface extends OnsiteProviderInterface {

	/**
	 * Verify a webhook and read its events.
	 *
	 * @param Request $request The webhook as received; the raw body is $request->getContent().
	 * @return list<PaymentEvent>|Exception The events ([] for notifications that need nothing),
	 *                                      or why the webhook is refused: status 401 for a bad
	 *                                      signature, 400 for a body it cannot read.
	 */
	public function handle_webhook( Request $request ) : array|Exception;
}
