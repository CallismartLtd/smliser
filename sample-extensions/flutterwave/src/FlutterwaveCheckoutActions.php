<?php
/**
 * Flutterwave checkout action handlers.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Providers\InlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;

/**
 * Verifies modal callbacks with Flutterwave and applies the resulting sale.
 */
final class FlutterwaveCheckoutActions {

	public function __construct(
		private MonetizationRegistry $providers,
		private SaleFulfillment $fulfillment,
		private LicenseDelivery $delivery,
		private PurchaseLedger $purchases
	) {}

	/**
	 * Serve the checkout controller registered as a themed page asset.
	 *
	 * @return Response
	 */
	public function script( Request $request ) : Response {
		$script = file_get_contents( dirname( __DIR__ ) . '/assets/checkout.js' );

		if ( false === $script ) {
			throw new \RuntimeException( 'Could not read the Flutterwave checkout script.' );
		}

		return Response::make(
			$script,
			200,
			[
				'Content-Type'  => 'application/javascript; charset=utf-8',
				'Cache-Control' => 'no-store',
			]
		);
	}

	/**
	 * Verify a browser callback and issue the corresponding license.
	 *
	 * @param Request $request
	 * @return Response
	 */
	public function complete( Request $request ) : Response {
		$transaction_id = $request->json( 'transaction_id' );
		$tx_ref         = $request->json( 'tx_ref' );

		if ( ( ! is_string( $transaction_id ) && ! is_int( $transaction_id ) ) || ! is_string( $tx_ref ) ) {
			return $this->error( 'invalid_checkout_response', smliser__( 'The Flutterwave payment response is invalid.' ), 400 );
		}

		$provider = $this->providers->get_provider( FlutterwaveProvider::get_id() );

		if ( ! $provider instanceof FlutterwaveProvider || ! $provider instanceof InlineCheckoutProviderInterface ) {
			return $this->error( 'provider_not_found', smliser__( 'The Flutterwave checkout is not available.' ), 404 );
		}

		$events = $provider->verify_checkout( (string) $transaction_id, $tx_ref );

		if ( $events instanceof Exception ) {
			return $this->error(
				$events->get_error_code(),
				$events->get_error_message(),
				(int) ( $events->get_error_data()['status'] ?? 400 )
			);
		}

		$license = null;

		foreach ( $events as $event ) {
			if ( $event instanceof CheckoutStatusEvent && FlutterwaveProvider::get_id() === $event->provider_id ) {
				$recorded = $this->purchases->record_checkout_status( $event );

				if ( $recorded instanceof Exception ) {
					return $this->error( $recorded->get_error_code(), $recorded->get_error_message(), (int) ( $recorded->get_error_data()['status'] ?? 500 ) );
				}

				continue;
			}

			if ( ! $event instanceof SaleEvent || FlutterwaveProvider::get_id() !== $event->provider_id ) {
				continue;
			}

			$result = $this->fulfillment->process( $event );

			if ( $result instanceof Exception ) {
				\smliser_log_error( sprintf( 'Flutterwave browser-confirmed sale "%s" failed: %s', $event->reference, $result->get_error_message() ) );

				return $this->error(
					$result->get_error_code(),
					$result->get_error_message(),
					(int) ( $result->get_error_data()['status'] ?? 500 )
				);
			}

			$license = $result['license'];
		}

		if ( null === $license ) {
			return $this->error( 'sale_not_confirmed', smliser__( 'Flutterwave did not confirm a license purchase.' ), 400 );
		}

		$delivery = $this->delivery->prepare( $license );

		if ( $delivery instanceof Exception ) {
			return $this->error(
				$delivery->get_error_code(),
				$delivery->get_error_message(),
				(int) ( $delivery->get_error_data()['status'] ?? 500 )
			);
		}

		return Response::json(
			[
				'success'                => true,
				'license_key'            => $delivery['license_key'],
				'service_id'             => $delivery['service_id'],
				'license_document_url'   => $delivery['license_document_url'],
				'app_download_url'       => $delivery['app_download_url'],
				'account_signup_url'     => $delivery['account_signup_url'],
				'download_links_expires' => $delivery['expires_at'],
			]
		)->set_header( 'Cache-Control', 'no-store' );
	}

	/**
	 * A JSON error response.
	 *
	 * @param string $code
	 * @param string $message
	 * @param int    $status
	 * @return Response
	 */
	private function error( string $code, string $message, int $status ) : Response {
		return Response::json( [ 'success' => false, 'code' => $code, 'message' => $message ], $status )
			->set_header( 'Cache-Control', 'no-store' );
	}
}
