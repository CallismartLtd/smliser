<?php
/**
 * Process runner tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core\Process;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Process\Process;

final class ProcessTest extends TestCase {

	protected function setUp() : void {
		if ( ! Process::can_run() ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}
	}

	public function test_run_returns_output_error_and_exit_code() : void {
		$result = Process::run( [ PHP_BINARY, '-r', 'echo "out"; fwrite( STDERR, "err" ); exit( 3 );' ], 10 );

		$this->assertSame( 'out', $result['output'] );
		$this->assertSame( 'err', $result['error'] );
		$this->assertSame( 3, $result['exit_code'] );
		$this->assertFalse( $result['timed_out'] );
	}

	public function test_arguments_are_not_interpreted_by_a_shell() : void {
		$result = Process::run( [ PHP_BINARY, '-r', 'echo $argv[1];', '$(echo injected); ls' ], 10 );

		$this->assertSame( '$(echo injected); ls', $result['output'] );
	}

	public function test_a_program_past_its_time_limit_is_stopped() : void {
		$started = microtime( true );
		$result  = Process::run( [ PHP_BINARY, '-r', 'sleep( 30 );' ], 1 );

		$this->assertTrue( $result['timed_out'] );
		$this->assertSame( -1, $result['exit_code'] );
		$this->assertLessThan( 10, microtime( true ) - $started );
	}

	public function test_large_output_does_not_block() : void {
		$result = Process::run( [ PHP_BINARY, '-r', 'echo str_repeat( "x", 1000000 );' ], 20 );

		$this->assertSame( 1000000, strlen( $result['output'] ) );
		$this->assertSame( 0, $result['exit_code'] );
	}

	public function test_find_executable_finds_a_program_on_path() : void {
		$found = Process::find_executable( 'definitely-not-a-program-' . bin2hex( random_bytes( 4 ) ), basename( PHP_BINARY ) );

		$this->assertNotNull( $found );
		$this->assertSame( basename( PHP_BINARY ), basename( (string) $found ) );
	}

	public function test_nothing_is_missing_here() : void {
		$this->assertSame( [], Process::missing_functions() );
	}

	public function test_disabled_proc_open_is_detected_in_a_subprocess() : void {
		$result = Process::run( [
			PHP_BINARY,
			'-d',
			'disable_functions=proc_open',
			'-r',
			'require "vendor/autoload.php"; echo implode(",", SmartLicenseServer\\Core\\Process\\Process::missing_functions());',
		], 10 );

		$this->assertSame( 'proc_open', $result['output'] );
		$this->assertFalse( Process::can_run() && str_contains( $result['output'], 'proc_open' ) && 'proc_open' === ini_get( 'disable_functions' ) );
	}

	public function test_run_is_safe_when_proc_open_is_disabled_in_a_subprocess() : void {
		$result = Process::run( [
			PHP_BINARY,
			'-d',
			'disable_functions=proc_open',
			'-r',
			'function smliser__($text){return $text;} require "vendor/autoload.php"; $r=SmartLicenseServer\\Core\\Process\\Process::run(["/bin/true"]); echo $r["exit_code"]."|".$r["error"];',
		], 10 );

		$this->assertStringStartsWith( '-1|', $result['output'] );
	}
}
