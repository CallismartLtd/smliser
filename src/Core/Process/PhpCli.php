<?php
/**
 * PHP CLI locator class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Core\Process
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Core\Process;

/**
 * Finds a PHP command-line binary that can run the application's console.
 *
 * In a CLI process that is simply PHP_BINARY. Under PHP-FPM, LiteSpeed or
 * mod_php, PHP_BINARY is the server binary (or empty), so likely locations
 * are tried instead: next to this PHP's own binary, PHP_BINDIR, the layouts
 * of DirectAdmin, cPanel, Plesk, CloudLinux, CyberPanel, aaPanel, Webuzo,
 * Remi, Homebrew and common distributions, and finally the bare names
 * through PATH. SMLISER_PHP_BINARY in .env or the environment names the
 * binary outright when none of those find it.
 *
 * A candidate is accepted only when it reports itself as the CLI SAPI of
 * the same PHP major.minor version as this process, so the console never
 * runs on a PHP the application was not checked against. The path returned
 * is the one the candidate reports (its PHP_BINARY), so a name found
 * through PATH still becomes an absolute path usable in cron.
 *
 * Shared hosting panels often restrict PHP in ways that hide a binary that
 * exists, and each is handled:
 *
 * - open_basedir (on by default for DirectAdmin users) makes is_file()
 *   report false outside the site's directories. Starting a program is not
 *   limited by open_basedir, so candidates are then probed directly.
 * - Hosts that print startup warnings to the output (a module loaded twice)
 *   would spoil a plain version check, so the probe tags its answer and
 *   sends errors to stderr.
 * - Re-enabling proc_open alone is not enough when proc_close or
 *   proc_get_status are still in disable_functions; see Process::can_run().
 *
 * failure_reason() says why nothing was found.
 */
class PhpCli extends PHPBinaryLookup {

	/**
	 * Environment variable that names the PHP CLI binary to use.
	 */
	public const ENV_KEY = 'SMLISER_PHP_BINARY';

	/**
	 * A usable PHP CLI binary, or null when there is none (or programs cannot be started).
	 *
	 * @return string|null
	 */
	public static function find() : ?string {
		$cached = self::cached_result();

		if ( null !== $cached ) {
			return false === $cached['found'] ? null : $cached['found'];
		}

		return self::search();
	}

	/**
	 * Whether a new PHP process can be started at all.
	 *
	 * @return bool
	 */
	public static function can_spawn() : bool {
		return Process::can_run();
	}

	/**
	 * Forget the cached result, so the next find() searches again.
	 *
	 * @return void
	 */
	public static function reset() : void {
		parent::reset();
	}

	/**
	 * Why find() returned null, as a sentence for an administrator; null after a success.
	 *
	 * @return string|null
	 */
	public static function failure_reason() : ?string {
		self::find();
		$cached = self::cached_result();

		if ( null === $cached ) {
			return null;
		}

		return match ( $cached['failure'] ) {
			'configured' => sprintf(
				/* translators: 1: environment variable name, 2: configured path, 3: PHP version such as 8.4 */
				smliser__( '%1$s is set to "%2$s", but that is not a PHP %3$s command-line binary.' ),
				self::ENV_KEY,
				self::configured( self::ENV_KEY ),
				PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
			),
			'not_found'  => sprintf(
				/* translators: 1: PHP version such as 8.4, 2: environment variable name */
				smliser__( 'No PHP %1$s command-line binary was found. Set %2$s in .env to its full path, e.g. the path "which php" prints over SSH.' ),
				PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
				self::ENV_KEY
			),
			'no_spawn'   => sprintf(
				/* translators: %s: comma-separated PHP function names */
				smliser__( 'PHP cannot start programs on this server: enable %s in php.ini (disable_functions).' ),
				implode( ', ', Process::missing_functions() )
			),
			default      => null,
		};
	}

	/**
	 * Look through the candidates.
	 *
	 * @return string|null
	 */
	private static function search() : ?string {
		$configured = self::configured( self::ENV_KEY );

		if ( '' !== $configured ) {
			if ( ! self::is_executable_candidate( $configured ) ) {
				self::cache_result( false, self::STATUS_NOT_FOUND, 'configured' );
				return null;
			}

			if ( Process::can_run() ) {
				$found = self::probe( $configured );

				if ( null !== $found ) {
					self::cache_result( $found, self::STATUS_VERIFIED );
					return $found;
				}

				self::cache_result( false, self::STATUS_NOT_FOUND, 'configured' );
				return null;
			}

			$name = basename( str_replace( '\\', '/', $configured ) );
			if ( 1 !== preg_match( '/^php(?:[0-9.]*|\.exe)?$/i', $name ) ) {
				self::cache_result( false, self::STATUS_NOT_FOUND, 'configured' );
				return null;
			}

			self::cache_result( $configured, self::STATUS_UNVERIFIED );
			return $configured;
		}

		// The CLI SAPI's own binary. (Not phpdbg or a CGI run from cron.)
		if ( 'cli' === PHP_SAPI && '' !== PHP_BINARY ) {
			if ( ! self::is_executable_candidate( PHP_BINARY ) ) {
				$failure = Process::can_run() ? 'not_found' : 'no_spawn';
				self::cache_result( false, self::STATUS_NOT_FOUND, $failure );
				return null;
			}

			if ( Process::can_run() ) {
				$found = self::probe( PHP_BINARY );

				if ( null !== $found ) {
					self::cache_result( $found, self::STATUS_VERIFIED );
					return $found;
				}
			}

			self::cache_result( PHP_BINARY, self::STATUS_UNVERIFIED );
			return PHP_BINARY;
		}

		foreach ( self::candidates( PHP_BINARY, PHP_BINDIR, PHP_MAJOR_VERSION, PHP_MINOR_VERSION, DIRECTORY_SEPARATOR ) as $candidate ) {
			if ( ! self::is_executable_candidate( $candidate ) ) {
				continue;
			}

			if ( Process::can_run() ) {
				$found = self::probe( $candidate );

				if ( null !== $found ) {
					self::cache_result( $found, self::STATUS_VERIFIED );
					return $found;
				}
			} else {
				self::cache_result( $candidate, self::STATUS_UNVERIFIED );
				return $candidate;
			}
		}

		self::cache_result( false, self::STATUS_NOT_FOUND, 'not_found' );
		return null;
	}
}
