<?php
/**
 * Payment result class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization\Sales
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization\Sales;

/**
 * What a provider found when it looked up a payment (verify_payment()).
 *
 *   paid( $reference, $amount_minor, $currency, $subscription_reference )
 *       The platform has the payment. Report the amount and currency it
 *       actually received; the server checks them against the quote.
 *   pending()  Not settled yet.
 *   failed()   It did not go through.
 */
final class PaymentResult {
	public const NONE		= 'none';
	public const PAID		= 'paid';
	public const PENDING	= 'pending';
	public const FAILED		= 'failed';

	private function __construct(
		public readonly string $status,
		public readonly string $reference = '',
		public readonly int $amount_minor = 0,
		public readonly string $currency = '',
		public readonly string $subscription_reference = '',
		public readonly string $message = ''
	) {}

	/**
	 * @param string $reference              The provider's ID of the payment; required.
	 * @param int    $amount_minor           The amount received, in minor units.
	 * @param string $currency               The currency received (ISO 4217).
	 * @param string $subscription_reference The provider's ID of the subscription, when it recurs.
	 * @return self
	 */
	public static function paid( string $reference, int $amount_minor, string $currency, string $subscription_reference = '' ) : self {
		return new self( self::PAID, trim( $reference ), $amount_minor, strtoupper( trim( $currency ) ), trim( $subscription_reference ) );
	}

	/**
	 * @param string $message Optional, for the purchase history.
	 * @return self
	 */
	public static function pending( string $message = '' ) : self {
		return new self( self::PENDING, message: $message );
	}

	/**
	 * @param string $message Optional, for the purchase history.
	 * @return self
	 */
	public static function failed( string $message = '' ) : self {
		return new self( self::FAILED, message: $message );
	}

	public function is_paid() : bool {
		return self::PAID === $this->status;
	}

	public static function none() : self {
		return new self( self::NONE );
	}
}
