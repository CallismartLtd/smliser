<?php
/**
 * PHP CLI locator tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core\Process;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Process\PhpCli;
use SmartLicenseServer\Core\Process\PHPBinary;
use SmartLicenseServer\Core\Process\PHPBinaryLookup;
use SmartLicenseServer\Core\Process\PHPWeb;
use SmartLicenseServer\Core\Process\Process;

final class PhpCliTest extends TestCase {

	protected function tearDown() : void {
		unset( $_ENV[ PhpCli::ENV_KEY ] );
		putenv( PhpCli::ENV_KEY );
		PhpCli::reset();
	}

	public function test_directadmin_fpm_finds_the_cli_next_to_it() : void {
		$candidates = PhpCli::candidates( '/usr/local/php84/sbin/php-fpm84', '/usr/local/php84/bin', 8, 4 );

		$this->assertSame( '/usr/local/php84/sbin/php8.4', $candidates[0] );
		$this->assertContains( '/usr/local/php84/bin/php', $candidates );
		$this->assertContains( '/usr/local/php84/bin/php84', $candidates );

		// Its own installation comes before the shared /usr/local/bin/php, which can be another version.
		$this->assertLessThan(
			array_search( '/usr/local/bin/php', $candidates, true ),
			array_search( '/usr/local/php84/bin/php', $candidates, true )
		);
	}

	public function test_panel_layouts_are_tried() : void {
		$candidates = PhpCli::candidates( '', '/usr/bin', 8, 3 );

		foreach ( [
			'/usr/local/php83/bin/php',
			'/opt/cpanel/ea-php83/root/usr/bin/php',
			'/opt/plesk/php/8.3/bin/php',
			'/opt/alt/php83/usr/bin/php',
			'/usr/local/lsws/lsphp83/bin/php',
			'/www/server/php/83/bin/php',
			'/usr/bin/php8.3',
		] as $path ) {
			$this->assertContains( $path, $candidates );
		}

		// Bare names, found through PATH, come last.
		$this->assertSame( [ 'php8.3', 'php83', 'php' ], array_slice( $candidates, -3 ) );
		$this->assertSame( $candidates, array_values( array_unique( $candidates ) ) );
	}

	public function test_windows_looks_for_php_exe_beside_php_cgi() : void {
		$candidates = PhpCli::candidates( 'C:\\php\\php-cgi.exe', 'C:\\php', 8, 4, '\\' );

		$this->assertSame( 'C:\\php\\php.exe', $candidates[0] );
		$this->assertNotContains( '/usr/bin/php', $candidates );
	}

	public function test_probe_output_survives_startup_warnings() : void {
		$output = "PHP Warning:  Module \"imagick\" is already loaded in Unknown on line 0\n"
			. "SMLISER-PHP-PROBE:cli|8.4|/usr/local/php84/bin/php\n";

		$this->assertSame( '/usr/local/php84/bin/php', PhpCli::parse_probe( $output, '8.4' ) );
	}

	public function test_probe_rejects_other_versions_and_sapis() : void {
		$this->assertNull( PhpCli::parse_probe( "SMLISER-PHP-PROBE:cli|8.3|/usr/bin/php\n", '8.4' ) );
		$this->assertNull( PhpCli::parse_probe( "SMLISER-PHP-PROBE:cgi-fcgi|8.4|/usr/bin/php-cgi\n", '8.4' ) );
		$this->assertNull( PhpCli::parse_probe( "PHP 8.4.1 (cli)\n", '8.4' ) );
		$this->assertSame( '', PhpCli::parse_probe( "SMLISER-PHP-PROBE:cli|8.4|\n", '8.4' ) );
	}

	public function test_finds_this_php_in_the_cli() : void {
		if ( ! Process::can_run() ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}

		$this->assertSame( PHP_BINARY, PhpCli::find() );
		$this->assertNull( PhpCli::failure_reason() );
	}

	public function test_configured_binary_is_used_when_it_matches() : void {
		if ( ! Process::can_run() ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}

		$_ENV[ PhpCli::ENV_KEY ] = PHP_BINARY;

		$this->assertSame( realpath( PHP_BINARY ), realpath( (string) PhpCli::find() ) );
	}

	public function test_configured_binary_that_is_not_php_is_reported() : void {
		if ( ! Process::can_run() ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}

		$_ENV[ PhpCli::ENV_KEY ] = '/bin/true';

		$this->assertNull( PhpCli::find() );
		$this->assertStringContainsString( PhpCli::ENV_KEY, (string) PhpCli::failure_reason() );
		$this->assertStringContainsString( '/bin/true', (string) PhpCli::failure_reason() );
	}

	public function test_facade_selects_cli_in_cli_sapi_and_exposes_status() : void {
		if ( ! Process::can_run() ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}

		PHPBinary::reset();

		$this->assertSame( PHP_BINARY, PHPBinary::cli() );
		$this->assertSame( PHPBinaryLookup::STATUS_VERIFIED, PHPBinary::status() );
		$this->assertSame( PHPBinary::cli(), PhpCli::find() );
	}

	public function test_web_lookup_identifies_php_binary_without_cli_verification() : void {
		PHPBinary::reset();

		$found = PHPWeb::find();

		$this->assertNotNull( $found );
		$this->assertSame( PHPBinaryLookup::STATUS_UNVERIFIED, PHPWeb::status() );
		$this->assertNotSame( 'cli', PHPWeb::find() );
	}

	public function test_cached_lookup_can_be_reset() : void {
		PHPBinary::reset();

		$_ENV[ PhpCli::ENV_KEY ] = PHP_BINARY;
		$this->assertNotNull( PhpCli::find() );

		PhpCli::reset();
		$_ENV[ PhpCli::ENV_KEY ] = '/bin/true';

		if ( Process::can_run() ) {
			$this->assertNull( PhpCli::find() );
		} else {
			$this->assertNull( PhpCli::find() );
		}
	}
}
