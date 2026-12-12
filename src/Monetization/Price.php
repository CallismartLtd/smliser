<?php
/**
 * Price class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use InvalidArgumentException;

/**
 * An amount of money: a whole number of minor units (cents, kobo) in an
 * ISO 4217 currency. USD 49.00 is `new Price( 4900, 'USD' )`.
 *
 * Prices are never floats, so they compare and add exactly. Most currencies
 * have two decimals; MINOR_DIGITS lists the ones that do not.
 */
final class Price {

	/**
	 * Currencies whose minor unit is not 1/100: code => number of decimals.
	 *
	 * @var array<string, int>
	 */
	public const MINOR_DIGITS = [
		'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0,
		'KMF' => 0, 'KRW' => 0, 'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'VND' => 0,
		'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
		'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
	];

	/**
	 * @param int    $amount_minor The amount in minor units; zero or more.
	 * @param string $currency     An ISO 4217 code, three letters; stored upper case.
	 * @throws InvalidArgumentException When the amount is negative or the currency is not a code.
	 */
	public function __construct(
		public readonly int $amount_minor,
		public readonly string $currency
	) {
		if ( $amount_minor < 0 ) {
			throw new InvalidArgumentException( 'A price cannot be negative.' );
		}

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" is not an ISO 4217 currency code.', $currency ) );
		}
	}

	/**
	 * Build a price from a decimal amount as people write it: "49", "49.99", "75,000.00".
	 *
	 * @param string $amount   The amount; thousands separators (commas, spaces) are ignored.
	 * @param string $currency An ISO 4217 code, any case.
	 * @return static|null Null when the amount is not a number, is negative, or has more decimals than the currency.
	 */
	public static function from_decimal( string $amount, string $currency ) : ?static {
		$currency = strtoupper( trim( $currency ) );
		$amount   = str_replace( [ ',', ' ', "\u{00A0}" ], '', trim( $amount ) );

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) || 1 !== preg_match( '/^(\d+)(?:\.(\d+))?$/', $amount, $match ) ) {
			return null;
		}

		$digits   = static::digits( $currency );
		$fraction = rtrim( $match[2] ?? '', '0' );

		if ( strlen( $fraction ) > $digits || strlen( $match[1] ) > 15 ) {
			return null;
		}

		$minor = (int) $match[1] * ( 10 ** $digits ) + (int) str_pad( $fraction, $digits, '0' );

		return new static( $minor, $currency );
	}

	/**
	 * The number of decimals of a currency's minor unit.
	 *
	 * @param string $currency An ISO 4217 code.
	 * @return int
	 */
	public static function digits( string $currency ) : int {
		return self::MINOR_DIGITS[ strtoupper( $currency ) ] ?? 2;
	}

	/**
	 * The amount as a decimal string, without grouping: "49.00", "75000.00", "500".
	 *
	 * @return string
	 */
	public function to_decimal() : string {
		$digits = static::digits( $this->currency );

		if ( 0 === $digits ) {
			return (string) $this->amount_minor;
		}

		$whole    = intdiv( $this->amount_minor, 10 ** $digits );
		$fraction = $this->amount_minor % ( 10 ** $digits );

		return sprintf( '%d.%0' . $digits . 'd', $whole, $fraction );
	}

	/**
	 * The price as buyers read it: "USD 49.00", "NGN 75,000.00".
	 *
	 * @return string
	 */
	public function format() : string {
		$digits = static::digits( $this->currency );

		return $this->currency . ' ' . number_format( $this->amount_minor / ( 10 ** $digits ), $digits, '.', ',' );
	}

	/**
	 * Whether two prices are the same amount in the same currency.
	 *
	 * @param Price $other
	 * @return bool
	 */
	public function equals( Price $other ) : bool {
		return $this->amount_minor === $other->amount_minor && $this->currency === $other->currency;
	}

	/**
	 * Whether this is a zero amount.
	 *
	 * @return bool
	 */
	public function is_zero() : bool {
		return 0 === $this->amount_minor;
	}

	/**
	 * @return array{amount_minor: int, currency: string}
	 */
	public function to_array() : array {
		return [ 'amount_minor' => $this->amount_minor, 'currency' => $this->currency ];
	}

	/**
	 * Read a price stored by to_array().
	 *
	 * @param mixed $data
	 * @return static|null Null when it is not a valid price.
	 */
	public static function from_array( mixed $data ) : ?static {
		if ( ! is_array( $data ) || ! is_int( $data['amount_minor'] ?? null ) || ! is_string( $data['currency'] ?? null ) ) {
			return null;
		}

		try {
			return new static( $data['amount_minor'], $data['currency'] );
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}
}
