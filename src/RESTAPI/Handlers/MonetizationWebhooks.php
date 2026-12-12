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
use SmartLicenseServer\Monetization\Sales\SalesService;

/**
 * POST /smliser/v1/monetization/webhooks/{provider}: a payment platform reports payments.
 *
 * Public: the provider verifies the request itself
 * (WebhookProviderInterface::handle_webhook(), usually a signature) and turns
 * it into PaymentEvent objects; SalesService::apply_events() applies them to
 * the purchases they name.
 *
 * Answers:
 *   200      Every event applied or skipped, or failed in a way a retry cannot fix.
 *   400/401  The provider rejected the webhook.
 *   404      No such provider, or it does not receive webhooks.
 *   503      An event failed in a way a retry may fix; the platform should deliver it again.
 */
class MonetizationWebhooks {

	/**
	 * @param MonetizationRegistry $providers The monetization providers.
	 * @param SalesService         $sales     Applies payment events.
	 */
	public function __construct(
		protected MonetizationRegistry $providers,
		protected SalesService $sales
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

		$summary = $this->sales->apply_events( $provider, $events );

		return Response::json(
			[
				'success' => 0 === $summary['failed'],
				'applied' => $summary['applied'],
				'skipped' => $summary['skipped'],
				'failed'  => $summary['failed'],
			],
			$summary['retry'] ? 503 : 200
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
