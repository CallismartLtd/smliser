<?php
/**
 * Greeter class file.
 *
 * @package Callismart\ExampleGreeter
 */

declare( strict_types = 1 );

namespace Callismart\ExampleGreeter;

/**
 * Text shared with extensions that depend on this one (see example-greeter-addon).
 */
final class Greeter {

	/**
	 * The greeting.
	 *
	 * @return string
	 */
	public static function greeting() : string {
		return 'Hello from the Example Greeter extension.';
	}
}
