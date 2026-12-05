<?php
/**
 * Date and time display tests.
 *
 * @package SmartLicenseServer\Tests
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Utils;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Utils\DateTimeDisplay;

final class DateTimeDisplayTest extends TestCase {

	public function test_a_utc_moment_is_shown_in_the_site_timezone() : void {
		$moment = new DateTimeImmutable( '2026-10-26 12:48:00', new DateTimeZone( 'UTC' ) );

		$this->assertSame( '2026-10-26 13:48', DateTimeDisplay::format( $moment, 'Y-m-d H:i', new DateTimeZone( 'Africa/Lagos' ) ) );
		$this->assertSame( '2026-10-26 12:48', DateTimeDisplay::format( $moment, 'Y-m-d H:i', new DateTimeZone( 'UTC' ) ) );
	}

	public function test_timestamps_and_utc_strings_are_read_as_utc() : void {
		$zone = new DateTimeZone( 'Asia/Tokyo' );

		$this->assertSame( '1970-01-01 09:00', DateTimeDisplay::format( 1, 'Y-m-d H:i', $zone ) );
		$this->assertSame( '2026-01-01 09:00', DateTimeDisplay::format( '2026-01-01 00:00:00', 'Y-m-d H:i', $zone ) );
	}

	public function test_no_date_shows_the_fallback() : void {
		$zone = new DateTimeZone( 'UTC' );

		$this->assertSame( 'N/A', DateTimeDisplay::format( null, 'Y-m-d', $zone, 'N/A' ) );
		$this->assertSame( 'N/A', DateTimeDisplay::format( 0, 'Y-m-d', $zone, 'N/A' ) );
		$this->assertSame( 'N/A', DateTimeDisplay::format( 'not a date', 'Y-m-d', $zone, 'N/A' ) );
		$this->assertSame( '', DateTimeDisplay::format( '', 'Y-m-d', $zone ) );
	}

	public function test_unknown_settings_fall_back_to_the_defaults() : void {
		$this->assertSame( 'UTC', DateTimeDisplay::timezone( 'Mars/Olympus' )->getName() );
		$this->assertSame( 'UTC', DateTimeDisplay::timezone( null )->getName() );
		$this->assertSame( 'Europe/Berlin', DateTimeDisplay::timezone( 'Europe/Berlin' )->getName() );
		$this->assertSame( DateTimeDisplay::DEFAULT_DATE_FORMAT, DateTimeDisplay::date_format( 'Y-m-d <script>' ) );
		$this->assertSame( 'd/m/Y', DateTimeDisplay::date_format( 'd/m/Y' ) );
		$this->assertSame( DateTimeDisplay::DEFAULT_TIME_FORMAT, DateTimeDisplay::time_format( 'at' . "\n" ) );
		$this->assertSame( 'H:i', DateTimeDisplay::time_format( 'H:i' ) );
	}

	public function test_timezone_options_start_with_utc_and_show_offsets() : void {
		$options = DateTimeDisplay::timezone_options( new DateTimeImmutable( '2026-01-15', new DateTimeZone( 'UTC' ) ) );

		$this->assertSame( 'UTC', array_key_first( $options ) );
		$this->assertSame( 'Africa/Lagos (UTC+01:00)', $options['Africa/Lagos'] );
		$this->assertSame( 'America/New York (UTC-05:00)', $options['America/New_York'] );
		$this->assertSame( 'Asia/Kolkata (UTC+05:30)', $options['Asia/Kolkata'] );
	}

	public function test_custom_formats_are_accepted_when_they_write_a_date_or_time() : void {
		$this->assertTrue( DateTimeDisplay::is_format( 'l, jS F Y' ) );
		$this->assertTrue( DateTimeDisplay::is_format( 'H\\h i' ) );
		$this->assertTrue( DateTimeDisplay::is_format( 'D \\a\\t g:i A' ) );
		$this->assertTrue( DateTimeDisplay::is_format( 'Y年n月j日' ) );
		$this->assertSame( 'l, jS F Y', DateTimeDisplay::date_format( 'l, jS F Y' ) );
		$this->assertSame( 'Monday at 2:30 PM', DateTimeDisplay::format( '2026-11-30 14:30:00', DateTimeDisplay::time_format( 'l \\a\\t g:i A' ), new DateTimeZone( 'UTC' ) ) );
	}

	public function test_custom_formats_are_refused_when_they_cannot_be_shown_safely() : void {
		$this->assertFalse( DateTimeDisplay::is_format( '' ) );
		$this->assertFalse( DateTimeDisplay::is_format( '   ' ) );
		$this->assertFalse( DateTimeDisplay::is_format( '\\a\\t' ), 'Only escaped characters: no date in it.' );
		$this->assertFalse( DateTimeDisplay::is_format( '---' ) );
		$this->assertFalse( DateTimeDisplay::is_format( 'Y-m-d <b>' ) );
		$this->assertFalse( DateTimeDisplay::is_format( 'Y-m-d "x"' ) );
		$this->assertFalse( DateTimeDisplay::is_format( "Y\tm" ) );
		$this->assertFalse( DateTimeDisplay::is_format( "Y-m-d\xC3" ) );
		$this->assertFalse( DateTimeDisplay::is_format( str_repeat( 'Y', DateTimeDisplay::MAX_FORMAT_LENGTH + 1 ) ) );
		$this->assertFalse( DateTimeDisplay::is_format( [ 'Y' ] ) );
		$this->assertTrue( DateTimeDisplay::is_format( str_repeat( 'Y', DateTimeDisplay::MAX_FORMAT_LENGTH ) ) );
	}
}
