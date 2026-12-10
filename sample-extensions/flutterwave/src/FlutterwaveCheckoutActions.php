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
use SmartLicenseServer\Monetization\Purchase;
use SmartLicenseServer\Monetization\Providers\InlineCheckoutProviderInterface;
use SmartLicenseServer\Monetization\Sales\CheckoutStatusEvent;
use SmartLicenseServer\Monetization\Sales\PurchaseLedger;
use SmartLicenseServer\Monetization\Sales\SaleEvent;
use SmartLicenseServer\Monetization\Sales\SaleFulfillment;
use SmartLicenseServer\Monetization\Sales\LicenseDelivery;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\CSRF\CSRF;

/**
 * Verifies modal callbacks with Flutterwave and applies the resulting sale.
 */
final class FlutterwaveCheckoutActions {

	public function __construct(
		private MonetizationRegistry $providers,
		private SaleFulfillment $fulfillment,
		private LicenseDelivery $delivery,
		private PurchaseLedger $purchases,
		private Guard $guard,
		private CSRF $csrf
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
		$checkout_id    = $request->json( 'checkout_id' );

		if ( ( null !== $transaction_id && ! is_string( $transaction_id ) && ! is_int( $transaction_id ) ) || ! is_string( $tx_ref ) || ! is_string( $checkout_id ) || 1 !== preg_match( '/^[a-f0-9]{32}$/', $checkout_id ) ) {
			return $this->error( 'invalid_checkout_response', smliser__( 'The Flutterwave payment response is invalid.' ), 400 );
		}

		try {
			$purchase = Purchase::get_by_checkout_id( $checkout_id );
			$user = $this->guard->get_principal()?->get_actor();
			$owned = $purchase && $user instanceof User && (
				$purchase->get_user_id() > 0
					? $purchase->get_user_id() === $user->get_id()
					: $user->is_email_verified() && '' !== $purchase->get_buyer_email() && hash_equals( strtolower( trim( $user->get_email() ) ), strtolower( trim( $purchase->get_buyer_email() ) ) )
			);
			$browser = $purchase && ! $user instanceof User && $purchase->is_bound_to_browser( hash( 'sha256', $this->csrf->token( 'checkout-browser' ) ) );
			if ( ! $purchase || FlutterwaveProvider::get_id() !== $purchase->get_provider_id() || ( ! $owned && ! $browser )
				|| ! $purchase->is_bound_to_provider_reference( $tx_ref ) || Purchase::STATUS_REFUNDED === $purchase->get_status() ) {
				return $this->error( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), 404 );
			}
		} catch ( \Throwable $e ) {
			return $this->error( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), 404 );
		}

		$provider = $this->providers->get_provider( FlutterwaveProvider::get_id() );

		if ( ! $provider instanceof FlutterwaveProvider || ! $provider instanceof InlineCheckoutProviderInterface ) {
			return $this->error( 'provider_not_found', smliser__( 'The Flutterwave checkout is not available.' ), 404 );
		}

		$events = null === $transaction_id
			? $provider->verify_checkout_reference( $tx_ref )
			: $provider->verify_checkout( (string) $transaction_id, $tx_ref );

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
				if ( $checkout_id !== $event->checkout_id ) {
					return $this->error( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), 404 );
				}
				$recorded = $this->purchases->record_checkout_status( $event );

				if ( $recorded instanceof Exception ) {
					return $this->error( $recorded->get_error_code(), $recorded->get_error_message(), (int) ( $recorded->get_error_data()['status'] ?? 500 ) );
				}

				continue;
			}

			if ( ! $event instanceof SaleEvent || FlutterwaveProvider::get_id() !== $event->provider_id ) {
				continue;
			}
			if ( $checkout_id !== $event->checkout_id || $purchase->get_tier_id() !== $event->tier_id ) {
				return $this->error( 'checkout_not_found', smliser__( 'The checkout could not be found.' ), 404 );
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

		return $this->delivery_response( $delivery );
	}

	/**
	 * Return only the delivery links intended for the checkout page.
	 *
	 * @param array<string, mixed> $delivery
	 */
	private function delivery_response( array $delivery ) : Response {
		return Response::json(
			[
				'success'                => true,
				'license_document_url'   => $delivery['license_document_url'],
				'app_download_url'       => $delivery['app_download_url'],
				'account_signup_url'     => $this->guard->has_principal() ? '' : $delivery['account_signup_url'],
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
