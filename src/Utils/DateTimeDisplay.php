<?php
/**
 * Date and time display class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Utils
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Utils;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * How dates and times are shown: the site's formats and timezone.
 *
 * Dates are stored in UTC. They are shown in the site's timezone (Settings
 * "timezone", an IANA name such as "Africa/Lagos") with its date and time
 * formats (PHP date() formats: one of DATE_FORMATS and TIME_FORMATS, or a
 * custom one that is_format() accepts).
 * smliser_format_datetime() and smliser_display_timezone() read the
 * settings and call this; nothing here touches the database.
 */
final class DateTimeDisplay {

	/**
	 * Timezone used when none is set, or the one set is unknown.
	 */
	public const DEFAULT_TIMEZONE = 'UTC';

	/**
	 * Date format used when none is set.
	 */
	public const DEFAULT_DATE_FORMAT = 'Y-m-d';

	/**
	 * Time format used when none is set.
	 */
	public const DEFAULT_TIME_FORMAT = 'g:i a';

	/**
	 * Date formats a site can choose.
	 *
	 * @var list<string>
	 */
	public const DATE_FORMATS = [ 'Y-m-d', 'F j, Y', 'j F Y', 'M j, Y', 'd/m/Y', 'm/d/Y', 'd.m.Y' ];

	/**
	 * Time formats a site can choose.
	 *
	 * @var list<string>
	 */
	public const TIME_FORMATS = [ 'g:i a', 'g:i A', 'H:i', 'H:i:s' ];

	/**
	 * Longest custom format accepted.
	 */
	public const MAX_FORMAT_LENGTH = 40;

	/**
	 * A timezone from its setting.
	 *
	 * @param mixed $name IANA timezone name.
	 * @return DateTimeZone UTC when it is empty or unknown.
	 */
	public static function timezone( mixed $name ) : DateTimeZone {
		$name = is_string( $name ) ? trim( $name ) : '';

		if ( self::is_timezone( $name ) ) {
			return new DateTimeZone( $name );
		}

		return new DateTimeZone( self::DEFAULT_TIMEZONE );
	}

	/**
	 * Whether a name is a timezone this server knows.
	 *
	 * @param string $name
	 * @return bool
	 */
	public static function is_timezone( string $name ) : bool {
		return '' !== $name && in_array( $name, DateTimeZone::listIdentifiers(), true );
	}

	/**
	 * A date format from its setting.
	 *
	 * @param mixed $format
	 * @return string DEFAULT_DATE_FORMAT when it is not a format is_format() accepts.
	 */
	public static function date_format( mixed $format ) : string {
		return self::is_format( $format ) ? $format : self::DEFAULT_DATE_FORMAT;
	}

	/**
	 * A time format from its setting.
	 *
	 * @param mixed $format
	 * @return string DEFAULT_TIME_FORMAT when it is not a format is_format() accepts.
	 */
	public static function time_format( mixed $format ) : string {
		return self::is_format( $format ) ? $format : self::DEFAULT_TIME_FORMAT;
	}

	/**
	 * Whether a PHP date() format can be saved and shown.
	 *
	 * The presets and any custom format of at most MAX_FORMAT_LENGTH
	 * printable characters, without markup characters, that writes at
	 * least one part of a date or time (an unescaped date() character).
	 *
	 * @param mixed $format
	 * @return bool
	 */
	public static function is_format( mixed $format ) : bool {
		if ( ! is_string( $format ) ) {
			return false;
		}

		if ( in_array( $format, self::DATE_FORMATS, true ) || in_array( $format, self::TIME_FORMATS, true ) ) {
			return true;
		}

		if ( '' === trim( $format ) || ! mb_check_encoding( $format, 'UTF-8' ) || mb_strlen( $format ) > self::MAX_FORMAT_LENGTH ) {
			return false;
		}

		if ( 0 !== preg_match( '/[\x00-\x1F\x7F<>"]/u', $format ) ) {
			return false;
		}

		// Drop escaped characters (a backslash and the next one), then look for a date() character.
		$unescaped = (string) preg_replace( '/\\\\./su', '', $format );

		return 1 === preg_match( '/[dDjlNSwzWFmMntLoXxYyaABgGhHisuveIOPpTZcrU]/', $unescaped );
	}

	/**
	 * Show a moment in a timezone.
	 *
	 * @param DateTimeInterface|int|string|null $moment A date, a Unix timestamp, or a date string read
	 *                                                  as UTC; null, 0 or an unreadable string shows $none.
	 * @param string                            $format PHP date() format.
	 * @param DateTimeZone                      $zone   Timezone to show it in.
	 * @param string                            $none   What to show for no date.
	 * @return string
	 */
	public static function format( DateTimeInterface|int|string|null $moment, string $format, DateTimeZone $zone, string $none = '' ) : string {
		$date = self::moment( $moment );

		return null === $date ? $none : $date->setTimezone( $zone )->format( $format );
	}

	/**
	 * A moment's calendar day in a timezone, for a date-only form field.
	 *
	 * @param DateTimeInterface|null $moment
	 * @param DateTimeZone           $zone
	 * @return string "Y-m-d", or "" for no date.
	 */
	public static function local_date( ?DateTimeInterface $moment, DateTimeZone $zone ) : string {
		return null === $moment ? '' : DateTimeImmutable::createFromInterface( $moment )->setTimezone( $zone )->format( 'Y-m-d' );
	}

	/**
	 * Read a date-only form value ("Y-m-d") as a day in a timezone.
	 *
	 * A date field shows a moment's day without its time, so saving the
	 * form must not lose the time:
	 *
	 *  - the same day as $current gives $current back, unchanged;
	 *  - another day keeps $current's time of day (in $zone);
	 *  - with no $current, the day starts at midnight in $zone.
	 *
	 * @param string                 $value   The submitted value.
	 * @param DateTimeZone           $zone    The timezone the form shows days in (the site's).
	 * @param DateTimeInterface|null $current The moment the field showed; null for none.
	 * @return DateTimeImmutable|null The moment in UTC; null when $value is not a valid "Y-m-d" date.
	 */
	public static function from_local_date( string $value, DateTimeZone $zone, ?DateTimeInterface $current = null ) : ?DateTimeImmutable {
		$value = trim( $value );

		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}

		$time = '00:00:00';

		if ( null !== $current ) {
			$local = DateTimeImmutable::createFromInterface( $current )->setTimezone( $zone );

			if ( $local->format( 'Y-m-d' ) === $value ) {
				return DateTimeImmutable::createFromInterface( $current )->setTimezone( new DateTimeZone( 'UTC' ) );
			}

			$time = $local->format( 'H:i:s' );
		}

		$local = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value . ' ' . $time, $zone );

		return false === $local ? null : $local->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Every timezone as a select option, labelled with its current offset.
	 *
	 * @param DateTimeInterface|null $at Moment the offsets are taken at; now when null.
	 * @return array<string, string> Name => "Africa/Lagos (UTC+01:00)", UTC first.
	 */
	public static function timezone_options( ?DateTimeInterface $at = null ) : array {
		$at      = $at ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$options = [ self::DEFAULT_TIMEZONE => self::DEFAULT_TIMEZONE ];

		foreach ( DateTimeZone::listIdentifiers() as $name ) {
			if ( self::DEFAULT_TIMEZONE === $name ) {
				continue;
			}

			$offset           = ( new DateTimeZone( $name ) )->getOffset( $at );
			$options[ $name ] = sprintf( '%s (UTC%s%02d:%02d)', str_replace( '_', ' ', $name ), $offset < 0 ? '-' : '+', intdiv( abs( $offset ), 3600 ), intdiv( abs( $offset ) % 3600, 60 ) );
		}

		return $options;
	}

	/**
	 * A moment as a UTC date.
	 *
	 * @param DateTimeInterface|int|string|null $moment
	 * @return DateTimeImmutable|null
	 */
	private static function moment( DateTimeInterface|int|string|null $moment ) : ?DateTimeImmutable {
		if ( $moment instanceof DateTimeInterface ) {
			return DateTimeImmutable::createFromInterface( $moment );
		}

		if ( is_int( $moment ) ) {
			return $moment > 0 ? ( new DateTimeImmutable( '@' . $moment ) ) : null;
		}

		if ( is_string( $moment ) && '' !== trim( $moment ) ) {
			try {
				return new DateTimeImmutable( $moment, new DateTimeZone( 'UTC' ) );
			} catch ( Throwable ) {
				return null;
			}
		}

		return null;
	}
}
