<?php
/**
 * REST monetization webhooks handler class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\RESTAPI\Handlers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\RESTAPI\Handlers;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Providers\WebhookProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;

/**
 * POST /smliser/v1/monetization/webhooks/{provider}: a payment platform reports sales.
 *
 * Public: the provider verifies the request itself
 * (WebhookProviderInterface::handle_webhook(), usually a signature). The
 * events it returns must be its own (their provider ID starts with the
 * provider in the URL); SaleFulfillment applies them.
 *
 * Answers:
 *   200  Every event applied, or failed in a way a retry cannot fix (listed in "errors").
 *   400/401  The provider rejected the webhook.
 *   404  No such provider, or it does not receive webhooks.
 *   503  An event failed in a way a retry may fix; the platform should deliver it again.
 */
class MonetizationWebhooks {

	/**
	 * @param MonetizationRegistry $providers   The monetization providers.
	 * @param SaleFulfillment      $fulfillment Applies sale events to licenses.
	 * @param PurchaseLedger       $purchases   Records checkout lifecycle updates.
	 */
	public function __construct(
		protected MonetizationRegistry $providers,
		protected SaleFulfillment $fulfillment,
		protected PurchaseLedger $purchases
	) {}

	/**
	 * Anyone may call it: the provider verifies the request.
	 *
	 * @param Request $request
	 * @return true
	 */
	public function guard( Request $request ) : true {
		return true;
	}

	/**
	 * Receive a webhook.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function receive( Request $request ) : Response {
		$provider_id = (string) $request->route_param( 'provider', '' );
		$provider    = $this->providers->get_provider( $provider_id );

		if ( ! $provider instanceof WebhookProviderInterface || $provider::get_id() !== $provider_id ) {
			return $this->error( 'provider_not_found', smliser__( 'No monetization provider receives webhooks here.' ), 404 );
		}

		$events = $provider->handle_webhook( $request );

		if ( $events instanceof Exception ) {
			return $this->error( $events->get_error_code(), $events->get_error_message(), (int) ( $events->get_error_data()['status'] ?? 400 ) );
		}

		$results = [];
		$errors  = [];
		$retry   = false;

		foreach ( $events as $event ) {
			if ( ( ! $event instanceof SaleEvent && ! $event instanceof CheckoutStatusEvent )
				|| MonetizationRegistry::parse_provider_id( $event->provider_id )['provider'] !== $provider_id
			) {
				$errors[] = [ 'code' => 'foreign_event', 'message' => smliser__( 'The provider reported a sale of another provider.' ) ];
				continue;
			}

			if ( $event instanceof CheckoutStatusEvent ) {
				$result = $this->purchases->record_checkout_status( $event );

				if ( $result instanceof Exception ) {
					$status   = (int) ( $result->get_error_data()['status'] ?? 500 );
					$retry    = $retry || $status >= 500;
					$errors[] = [ 'checkout_id' => $event->checkout_id, 'type' => $event->status, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ];

					\smliser_log_error( sprintf( 'Checkout event %s %s from "%s" failed: %s', $event->status, $event->checkout_id, $event->provider_id, $result->get_error_message() ) );
					continue;
				}

				$results[] = [ 'checkout_id' => $event->checkout_id, 'type' => $event->status, 'outcome' => 'recorded' ];
				continue;
			}

			$result = $this->fulfillment->process( $event );

			if ( $result instanceof Exception ) {
				$status   = (int) ( $result->get_error_data()['status'] ?? 500 );
				$retry    = $retry || $status >= 500;
				$errors[] = [ 'reference' => $event->reference, 'type' => $event->type, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ];

				\smliser_log_error( sprintf( 'Sale event %s %s from "%s" failed: %s', $event->type, $event->reference, $event->provider_id, $result->get_error_message() ) );
				continue;
			}

			$results[] = [ 'reference' => $event->reference, 'type' => $event->type, 'outcome' => $result['outcome'], 'license_id' => (int) $result['license']->get_id() ];
		}

		return Response::json(
			[
				'success'   => [] === $errors,
				'processed' => $results,
				'errors'    => $errors,
			],
			$retry ? 503 : 200
		);
	}

	/**
	 * A JSON error.
	 *
	 * @param string $code
	 * @param string $message
	 * @param int    $status
	 * @return Response
	 */
	private function error( string $code, string $message, int $status ) : Response {
		return Response::json( [ 'success' => false, 'code' => $code, 'message' => $message ], $status );
	}
}
