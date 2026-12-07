<?php
/**
 * Terminal behavior tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Console\Terminal;

final class TerminalTest extends TestCase {

	public function test_window_title_is_written_to_a_tty_with_controls_removed() : void {
		$terminal = new class () extends Terminal {
			public function is_tty( $stream = STDIN ) : bool {
				return true;
			}
		};
		$stream = fopen( 'php://memory', 'w+' );

		$this->assertTrue( $terminal->set_window_title( "smliser\x1b]evil\ncommand", $stream ) );

		rewind( $stream );
		$this->assertSame( "\033]0;smliser]evilcommand\007", stream_get_contents( $stream ) );
		fclose( $stream );
	}

	public function test_window_title_is_not_written_when_stream_is_not_a_tty() : void {
		$terminal = new class () extends Terminal {
			public function is_tty( $stream = STDIN ) : bool {
				return false;
			}
		};
		$stream = fopen( 'php://memory', 'w+' );

		$this->assertFalse( $terminal->set_window_title( 'smliser: app list', $stream ) );
		$this->assertSame( 0, fstat( $stream )['size'] );
		fclose( $stream );
	}
}
