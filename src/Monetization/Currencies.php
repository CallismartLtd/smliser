<?php
/**
 * Currencies class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Monetization
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Monetization;

use ResourceBundle;
use Throwable;
use SmartLicenseServer\I18n\TextDomain;

/**
 * The ISO 4217 currencies a price can be given in.
 *
 * Used for the currency pickers in the tier editors, so an admin picks a code
 * instead of typing one. Names come from the intl extension in the reader's
 * language when it is installed; otherwise only the codes are listed.
 */
final class Currencies {

	/**
	 * Current ISO 4217 currency codes, alphabetically.
	 *
	 * @var list<string>
	 */
	public const CODES = [
		'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN',
		'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BOV',
		'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHE', 'CHF',
		'CHW', 'CLF', 'CLP', 'CNY', 'COP', 'COU', 'CRC', 'CUC', 'CUP', 'CVE',
		'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD',
		'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD',
		'HNL', 'HRK', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK',
		'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD',
		'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL',
		'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN',
		'MXV', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR',
		'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD',
		'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE',
		'SLL', 'SOS', 'SRD', 'SSP', 'STN', 'SYP', 'SZL', 'THB', 'TJS', 'TMT',
		'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'USN',
		'UYI', 'UYU', 'UYW', 'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF',
		'XAG', 'XAU', 'XBA', 'XBB', 'XBC', 'XBD', 'XCD', 'XDR', 'XOF', 'XPD',
		'XPF', 'XPT', 'XSU', 'XTS', 'XUA', 'XXX', 'YER', 'ZAR', 'ZMW', 'ZWG',
		'ZWL',
	];

	/**
	 * The currencies for an html select: code => "CODE — Name".
	 *
	 * @return array<string, string>
	 */
	public static function options() : array {
		$names   = self::names();
		$options = [];

		foreach ( self::CODES as $code ) {
			$name            = $names[ $code ] ?? '';
			$options[ $code ] = '' !== $name ? sprintf( '%s — %s', $code, $name ) : $code;
		}

		return $options;
	}

	/**
	 * Currency names in the current language, from ICU data, when intl is
	 * installed.
	 *
	 * @return array<string, string> Code => name.
	 */
	public static function names() : array {
		if ( ! class_exists( ResourceBundle::class ) ) {
			return [];
		}

		$locale = 'en';

		try {
			$locale = TextDomain::translator()->get_locale()->to_bcp47();
		} catch ( Throwable ) {
			// Fall back to English.
		}

		try {
			$bundle     = ResourceBundle::create( $locale, 'ICUDATA-curr', true );
			$currencies = $bundle instanceof ResourceBundle ? $bundle->get( 'Currencies' ) : null;
		} catch ( Throwable ) {
			return [];
		}

		if ( ! $currencies instanceof ResourceBundle ) {
			return [];
		}

		$names = [];

		foreach ( self::CODES as $code ) {
			$entry = $currencies->get( $code );

			if ( $entry instanceof ResourceBundle ) {
				$name = $entry->get( 1 );
			} else {
				$name = $entry;
			}

			if ( is_string( $name ) && '' !== trim( $name ) ) {
				$names[ $code ] = trim( $name );
			}
		}

		return $names;
	}
}
