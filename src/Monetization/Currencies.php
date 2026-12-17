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
 * language when it is installed, and from English names otherwise.
 */
final class Currencies {

	/**
	 * Currency codes a price can be given in, alphabetically: the circulating
	 * ISO 4217 currencies, without funds, precious metals, test codes and
	 * codes that have been replaced.
	 *
	 * @var list<string>
	 */
	public const CODES = [
		'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN',
		'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BRL',
		'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY',
		'COP', 'CRC', 'CUP', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP',
		'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD',
		'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR',
		'IQD', 'IRR', 'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF',
		'KPW', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL',
		'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR',
		'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR',
		'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR',
		'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD',
		'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB',
		'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX',
		'USD', 'UYU', 'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD',
		'XCG', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
	];

	/**
	 * English names, for installs without the intl extension.
	 *
	 * @var array<string, string>
	 */
	private const NAMES = [
		'AED' => 'UAE Dirham', 'AFN' => 'Afghan Afghani', 'ALL' => 'Albanian Lek',
		'AMD' => 'Armenian Dram', 'ANG' => 'Netherlands Antillean Guilder', 'AOA' => 'Angolan Kwanza',
		'ARS' => 'Argentine Peso', 'AUD' => 'Australian Dollar', 'AWG' => 'Aruban Florin',
		'AZN' => 'Azerbaijani Manat', 'BAM' => 'Bosnia-Herzegovina Convertible Mark', 'BBD' => 'Barbadian Dollar',
		'BDT' => 'Bangladeshi Taka', 'BGN' => 'Bulgarian Lev', 'BHD' => 'Bahraini Dinar',
		'BIF' => 'Burundian Franc', 'BMD' => 'Bermudian Dollar', 'BND' => 'Brunei Dollar',
		'BOB' => 'Bolivian Boliviano', 'BRL' => 'Brazilian Real', 'BSD' => 'Bahamian Dollar',
		'BTN' => 'Bhutanese Ngultrum', 'BWP' => 'Botswana Pula', 'BYN' => 'Belarusian Ruble',
		'BZD' => 'Belize Dollar', 'CAD' => 'Canadian Dollar', 'CDF' => 'Congolese Franc',
		'CHF' => 'Swiss Franc', 'CLP' => 'Chilean Peso', 'CNY' => 'Chinese Yuan',
		'COP' => 'Colombian Peso', 'CRC' => 'Costa Rican Colón', 'CUP' => 'Cuban Peso',
		'CVE' => 'Cape Verdean Escudo', 'CZK' => 'Czech Koruna', 'DJF' => 'Djiboutian Franc',
		'DKK' => 'Danish Krone', 'DOP' => 'Dominican Peso', 'DZD' => 'Algerian Dinar',
		'EGP' => 'Egyptian Pound', 'ERN' => 'Eritrean Nakfa', 'ETB' => 'Ethiopian Birr',
		'EUR' => 'Euro', 'FJD' => 'Fijian Dollar', 'FKP' => 'Falkland Islands Pound',
		'GBP' => 'British Pound', 'GEL' => 'Georgian Lari', 'GHS' => 'Ghanaian Cedi',
		'GIP' => 'Gibraltar Pound', 'GMD' => 'Gambian Dalasi', 'GNF' => 'Guinean Franc',
		'GTQ' => 'Guatemalan Quetzal', 'GYD' => 'Guyanese Dollar', 'HKD' => 'Hong Kong Dollar',
		'HNL' => 'Honduran Lempira', 'HTG' => 'Haitian Gourde', 'HUF' => 'Hungarian Forint',
		'IDR' => 'Indonesian Rupiah', 'ILS' => 'Israeli New Shekel', 'INR' => 'Indian Rupee',
		'IQD' => 'Iraqi Dinar', 'IRR' => 'Iranian Rial', 'ISK' => 'Icelandic Króna',
		'JMD' => 'Jamaican Dollar', 'JOD' => 'Jordanian Dinar', 'JPY' => 'Japanese Yen',
		'KES' => 'Kenyan Shilling', 'KGS' => 'Kyrgyzstani Som', 'KHR' => 'Cambodian Riel',
		'KMF' => 'Comorian Franc', 'KPW' => 'North Korean Won', 'KRW' => 'South Korean Won',
		'KWD' => 'Kuwaiti Dinar', 'KYD' => 'Cayman Islands Dollar', 'KZT' => 'Kazakhstani Tenge',
		'LAK' => 'Lao Kip', 'LBP' => 'Lebanese Pound', 'LKR' => 'Sri Lankan Rupee',
		'LRD' => 'Liberian Dollar', 'LSL' => 'Lesotho Loti', 'LYD' => 'Libyan Dinar',
		'MAD' => 'Moroccan Dirham', 'MDL' => 'Moldovan Leu', 'MGA' => 'Malagasy Ariary',
		'MKD' => 'Macedonian Denar', 'MMK' => 'Myanmar Kyat', 'MNT' => 'Mongolian Tögrög',
		'MOP' => 'Macanese Pataca', 'MRU' => 'Mauritanian Ouguiya', 'MUR' => 'Mauritian Rupee',
		'MVR' => 'Maldivian Rufiyaa', 'MWK' => 'Malawian Kwacha', 'MXN' => 'Mexican Peso',
		'MYR' => 'Malaysian Ringgit', 'MZN' => 'Mozambican Metical', 'NAD' => 'Namibian Dollar',
		'NGN' => 'Nigerian Naira', 'NIO' => 'Nicaraguan Córdoba', 'NOK' => 'Norwegian Krone',
		'NPR' => 'Nepalese Rupee', 'NZD' => 'New Zealand Dollar', 'OMR' => 'Omani Rial',
		'PAB' => 'Panamanian Balboa', 'PEN' => 'Peruvian Sol', 'PGK' => 'Papua New Guinean Kina',
		'PHP' => 'Philippine Peso', 'PKR' => 'Pakistani Rupee', 'PLN' => 'Polish Złoty',
		'PYG' => 'Paraguayan Guaraní', 'QAR' => 'Qatari Riyal', 'RON' => 'Romanian Leu',
		'RSD' => 'Serbian Dinar', 'RUB' => 'Russian Ruble', 'RWF' => 'Rwandan Franc',
		'SAR' => 'Saudi Riyal', 'SBD' => 'Solomon Islands Dollar', 'SCR' => 'Seychellois Rupee',
		'SDG' => 'Sudanese Pound', 'SEK' => 'Swedish Krona', 'SGD' => 'Singapore Dollar',
		'SHP' => 'Saint Helena Pound', 'SLE' => 'Sierra Leonean Leone', 'SOS' => 'Somali Shilling',
		'SRD' => 'Surinamese Dollar', 'SSP' => 'South Sudanese Pound', 'STN' => 'São Tomé and Príncipe Dobra',
		'SVC' => 'Salvadoran Colón', 'SYP' => 'Syrian Pound', 'SZL' => 'Eswatini Lilangeni',
		'THB' => 'Thai Baht', 'TJS' => 'Tajikistani Somoni', 'TMT' => 'Turkmenistani Manat',
		'TND' => 'Tunisian Dinar', 'TOP' => 'Tongan Paʻanga', 'TRY' => 'Turkish Lira',
		'TTD' => 'Trinidad and Tobago Dollar', 'TWD' => 'New Taiwan Dollar', 'TZS' => 'Tanzanian Shilling',
		'UAH' => 'Ukrainian Hryvnia', 'UGX' => 'Ugandan Shilling', 'USD' => 'US Dollar',
		'UYU' => 'Uruguayan Peso', 'UZS' => 'Uzbekistani Som', 'VED' => 'Venezuelan Digital Bolívar', 'VES' => 'Venezuelan Bolívar',
		'VND' => 'Vietnamese Dong', 'VUV' => 'Vanuatu Vatu', 'WST' => 'Samoan Tala',
		'XAF' => 'Central African CFA Franc', 'XCD' => 'East Caribbean Dollar', 'XCG' => 'Caribbean Guilder',
		'XOF' => 'West African CFA Franc', 'XPF' => 'CFP Franc', 'YER' => 'Yemeni Rial',
		'ZAR' => 'South African Rand', 'ZMW' => 'Zambian Kwacha', 'ZWG' => 'Zimbabwe Gold',
	];

	/**
	 * The currencies for an html select: code => "CODE — Name".
	 *
	 * @return array<string, string>
	 */
	public static function options() : array {
		$names   = self::names() + self::NAMES; // ICU names win.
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
