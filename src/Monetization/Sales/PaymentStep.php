<?php
/**
 * Payment step class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

use InvalidArgumentException;

/**
 * What the buyer does next to pay, as an on-site provider's start_payment()
 * answers it. Build it with one of the three named constructors:
 *
 *   redirect( $url, $reference )                 Send the buyer to the provider's payment page.
 *   widget( $script_url, $config, $reference )   Open the provider's widget on the checkout page.
 *   review( $instructions )                      The buyer pays outside any system and sends a receipt.
 */
final class PaymentStep {

	public const REDIRECT = 'redirect';
	public const WIDGET   = 'widget';
	public const REVIEW   = 'review';

	/**
	 * @param array<string, mixed> $config
	 */
	private function __construct(
		public readonly string $type,
		public readonly string $url = '',
		public readonly array $config = [],
		public readonly string $reference = '',
		public readonly string $instructions = ''
	) {}

	/**
	 * Send the buyer to the provider's payment page.
	 *
	 * The provider sends them back to PaymentRequest::$return_url.
	 *
	 * @param string $url       An https URL (http only for localhost).
	 * @param string $reference The provider's ID of the payment, when it has one now.
	 * @return self
	 * @throws InvalidArgumentException When the URL is not http(s).
	 */
	public static function redirect( string $url, string $reference = '' ) : self {
		return new self( self::REDIRECT, self::check_url( $url ), [], $reference );
	}

	/**
	 * Open the provider's payment widget on the checkout page.
	 *
	 * The page loads $script_url and calls the handler the script registered
	 * under the provider's ID with $config (see docs/monetization.md, Widgets).
	 *
	 * @param string               $script_url The provider's script.
	 * @param array<string, mixed> $config     Passed to the script as is. Never put secrets in it.
	 * @param string               $reference  The provider's ID of the payment, when it has one now.
	 * @return self
	 * @throws InvalidArgumentException When the URL is not http(s).
	 */
	public static function widget( string $script_url, array $config, string $reference = '' ) : self {
		return new self( self::WIDGET, self::check_url( $script_url ), $config, $reference );
	}

	/**
	 * The buyer pays outside any system following the instructions, then
	 * uploads a receipt for an administrator to review.
	 *
	 * @param string $instructions Plain text: how to pay (bank details, references to quote).
	 * @return self
	 */
	public static function review( string $instructions ) : self {
		return new self( self::REVIEW, instructions: $instructions );
	}

	/**
	 * @param string $url
	 * @return string
	 * @throws InvalidArgumentException
	 */
	private static function check_url( string $url ) : string {
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) parse_url( $url, PHP_URL_HOST );

		if ( '' === $host || ! ( 'https' === $scheme || ( 'http' === $scheme && in_array( $host, [ 'localhost', '127.0.0.1' ], true ) ) ) ) {
			throw new InvalidArgumentException( 'A payment step URL must be an https URL.' );
		}

		return $url;
	}
}
