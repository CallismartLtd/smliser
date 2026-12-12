<?php
/**
 * Flutterwave checkout script.
 */

declare( strict_types = 1 );

namespace SmliserFlutterwave;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;

/**
 * Serves the widget script the checkout page loads for Flutterwave.
 *
 * Verifying payments needs no route of its own: the checkout posts the
 * modal's transaction ID to the server's verify action, which calls
 * FlutterwaveProvider::verify_payment().
 */
final class FlutterwaveCheckoutActions {

	/**
	 * @param Request $request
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
				'Cache-Control' => 'public, max-age=3600',
			]
		);
	}
}
