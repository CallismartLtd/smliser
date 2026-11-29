<?php
/**
 * Shared console test fixtures.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use SmartLicenseServer\Console\Contracts\InputInterface;
use SmartLicenseServer\Console\Terminal;

/**
 * A terminal that is always 80 columns wide and never shells out.
 */
final class FixedWidthTerminal extends Terminal {
	public function __construct() {}

	public function terminal_width( $stream = STDOUT ) : int {
		return 80;
	}
}

/**
 * Input that never reads anything.
 */
final class NullInput implements InputInterface {
	public function read_line( string $prompt = '' ) : ?string {
		return null;
	}

	public function prompt( string $question, string $default = '' ) : string {
		return $default;
	}

	public function confirm( string $question, bool $default = false ) : bool {
		return $default;
	}

	public function choice( string $question, array $choices, $default = null ) {
		return $default;
	}

	public function secret( string $prompt = '' ) : string {
		return '';
	}
}
