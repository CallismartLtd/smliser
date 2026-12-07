<?php
/**
 * PHP binary lookup facade.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Core\Process
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Core\Process;

/**
 * Selects the active runtime lookup or delegates explicitly to CLI/web lookup.
 */
final class PHPBinary {

	private static ?string $current = null;

	/**
	 * Locate the binary associated with the current runtime.
	 *
	 * @return string|null
	 */
	public static function find() : ?string {
		self::$current = 'cli';

		if ( ! is_cli() ) {
			self::$current = 'web';
			return PHPWeb::find();
		}

		return PhpCli::find();
	}

	/**
	 * Explicitly locate a CLI executable.
	 *
	 * @return string|null
	 */
	public static function cli() : ?string {
		self::$current = 'cli';
		return PhpCli::find();
	}

	/**
	 * Explicitly locate the active web runtime executable.
	 *
	 * @return string|null
	 */
	public static function web() : ?string {
		self::$current = 'web';
		return PHPWeb::find();
	}

	/**
	 * Return the verification status of the current lookup.
	 *
	 * @return string
	 */
	public static function status() : string {
		if ( null === self::$current ) {
			self::find();
		}

		return 'web' === self::$current ? PHPWeb::status() : PhpCli::status();
	}

	/**
	 * Return failure diagnostics for the current lookup.
	 *
	 * @return string|null
	 */
	public static function failure_reason() : ?string {
		if ( null === self::$current ) {
			self::find();
		}

		return 'web' === self::$current ? PHPWeb::failure_reason() : PhpCli::failure_reason();
	}

	/**
	 * Clear all PHP binary lookup caches.
	 *
	 * @return void
	 */
	public static function reset() : void {
		self::$current = null;
		PHPBinaryLookup::reset_all();
		PhpCli::reset();
		PHPWeb::reset();
	}
}
