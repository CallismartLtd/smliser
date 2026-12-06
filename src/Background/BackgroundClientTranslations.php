<?php
/**
 * Translations for the callismart/background library.
 *
 * @package SmartLicenseServer\Background
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background;

use Callismart\Background\Translation;
use SmartLicenseServer\I18n\I18n;
use SmartLicenseServer\I18n\TranslatorInterface;

/**
 * Connects the background library's translation hook to the app translator
 * and lists the library's strings for the string extractor.
 *
 * The library passes English text to Translation::__(). Those calls are
 * not in the extractor's sources, so strings() repeats every one of them as
 * a literal smliser__() call; that keeps them in languages/smliser.pot.
 * BackgroundClientTranslationsTest fails when the list and the library drift apart.
 */
final class BackgroundClientTranslations {
	/**
	 * Translate the library's strings with the app translator, in the "smliser" domain.
	 *
	 * The translator is looked up on every call, so a locale switched later still applies.
	 *
	 * @return void
	 */
	public static function install() : void {
		Translation::set_translator(
			static fn ( string $text ) : string => I18n::translator()->translate( $text, TranslatorInterface::DEFAULT_DOMAIN )
		);
	}

	/**
	 * Every string the library translates. Never called at runtime; read by
	 * the string extractor and the drift test.
	 *
	 * @return string[]
	 */
	public static function strings() : array {
		return [
			/* translators: 1: exception class. 2: message. 3: file. 4: line number. */
			smliser__( '%1$s: %2$s in %3$s on line %4$d' ),
			/* translators: 1: day pattern, e.g. "Daily". 2: times, e.g. "08:00, 20:00". */
			smliser__( '%1$s at %2$s' ),
			/* translators: 1: day pattern, e.g. "Daily". 2: times, e.g. "08:00, 20:00". 3: time zone, e.g. "Africa/Lagos". */
			smliser__( '%1$s at %2$s (%3$s)' ),
			smliser__( 'Daily' ),
			/* translators: 1: number of months. 2: day of the month. */
			smliser__( 'Every %1$d month(s) on day %2$d' ),
			/* translators: %d: number of days. */
			smliser__( 'Every %d day(s)' ),
			/* translators: %d: number of hours. */
			smliser__( 'Every %d hours' ),
			/* translators: %d: number of minutes. */
			smliser__( 'Every %d minutes' ),
			smliser__( 'Every hour' ),
			smliser__( 'Every minute' ),
			smliser__( 'Friday' ),
			smliser__( 'Monday' ),
			/* translators: %d: day of the month. */
			smliser__( 'Monthly on day %d' ),
			/* translators: %s: days of the month, e.g. "1, 15". */
			smliser__( 'Monthly on day(s) %s' ),
			smliser__( 'No schedule defined.' ),
			smliser__( 'Saturday' ),
			smliser__( 'Sunday' ),
			smliser__( 'Thursday' ),
			smliser__( 'Tuesday' ),
			smliser__( 'Unknown callable' ),
			smliser__( 'Wednesday' ),
			/* translators: %s: weekday names, e.g. "Monday, Thursday". */
			smliser__( 'Weekly on %s' ),
		];
	}
}
