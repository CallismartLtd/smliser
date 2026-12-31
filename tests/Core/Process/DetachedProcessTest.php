<?php
/**
 * Detached process tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core\Process;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Process\DetachedProcess;
use SmartLicenseServer\Core\Process\Process;

final class DetachedProcessTest extends TestCase {

	protected function setUp() : void {
		if ( ! Process::can_run() ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}
	}

	public function test_no_command_returns_error() : void {
		$result = DetachedProcess::spawn( [], sys_get_temp_dir() );

		$this->assertFalse( $result['started'] );
		$this->assertStringContainsString( 'No command', $result['error'] ?? '' );
	}

	public function test_spawn_returns_started_true() : void {
		$log = sys_get_temp_dir() . '/smliser-detached-' . bin2hex( random_bytes( 2 ) ) . '.log';

		$result = DetachedProcess::spawn(
			[ PHP_BINARY, '-r', 'file_put_contents( $argv[1], "done" );', $log ],
			sys_get_temp_dir(),
			$log
		);

		$this->assertTrue( $result['started'] );
		$this->assertArrayNotHasKey( 'error', $result );

		// Wait up to 2 seconds for the child to write its log.
		$written = false;
		for ( $i = 0; $i < 100; $i++ ) {
			if ( is_file( $log ) && '' !== file_get_contents( $log ) ) {
				$written = true;
				break;
			}
			usleep( 20000 );
		}

		$this->assertTrue( $written, 'The detached child should write its log file.' );
		$this->assertSame( 'done', file_get_contents( $log ) );

		@unlink( $log );
	}

	public function test_spawn_without_log_discards_output() : void {
		$result = DetachedProcess::spawn(
			[ PHP_BINARY, '-r', 'echo "hello";' ],
			sys_get_temp_dir()
		);

		$this->assertTrue( $result['started'] );
		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_spawn_with_nonexistent_binary_returns_error() : void {
		$result = DetachedProcess::spawn(
			[ '/nonexistent/php' ],
			sys_get_temp_dir()
		);

		$this->assertFalse( $result['started'] );
		$this->assertStringContainsString( 'could not be started', $result['error'] ?? '' );
	}
}
