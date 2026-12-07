<?php
/**
 * Active PHP web-runtime binary lookup.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Core\Process
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Core\Process;

/**
 * Identifies PHP's executable in the current web runtime.
 *
 * This lookup is deliberately separate from PhpCli: PHP_BINARY may be an
 * FPM executable and PHP_BINDIR may identify only the installation layout.
 * Filesystem checks and the runtime's own constants are used; PHPWeb never
 * starts a process to verify or identify the web executable.
 */
class PHPWeb extends PHPBinaryLookup {

	/**
	 * The executable associated with this web runtime, or null.
	 *
	 * @return string|null
	 */
	public static function find() : ?string {
		$cached = self::cached_result();

		if ( null !== $cached ) {
			return false === $cached['found'] ? null : $cached['found'];
		}

		$binary = trim( PHP_BINARY );

		if ( '' !== $binary ) {
			if ( str_contains( $binary, '/' ) || str_contains( $binary, '\\' ) ) {
				if ( @is_file( $binary ) && @is_executable( $binary ) ) {
					self::cache_result( $binary, self::STATUS_UNVERIFIED );
					return $binary;
				}

				// PHP_BINARY is supplied by the runtime itself.  It may be outside
				// open_basedir, so it can identify the runtime without claiming
				// that filesystem checks proved the executable.
				if ( '' === (string) ini_get( 'open_basedir' ) ) {
					self::cache_result( false, self::STATUS_NOT_FOUND, 'not_found' );
					return null;
				}

				self::cache_result( $binary, self::STATUS_UNVERIFIED );
				return $binary;
			}
		}

		$bindir = trim( PHP_BINDIR );

		if ( '' !== $bindir ) {
			$names = '\\' === DIRECTORY_SEPARATOR
				? [ 'php-cgi.exe', 'php.exe' ]
				: [ 'php-fpm', 'php-fpm' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION, 'lsphp', 'php-cgi', 'php' ];

			foreach ( $names as $name ) {
				$candidate = rtrim( $bindir, '/\\' ) . DIRECTORY_SEPARATOR . $name;

				if ( @is_file( $candidate ) && @is_executable( $candidate ) ) {
					self::cache_result( $candidate, self::STATUS_UNVERIFIED );
					return $candidate;
				}
			}
		}

		self::cache_result( false, self::STATUS_NOT_FOUND, 'not_found' );
		return null;
	}
}
