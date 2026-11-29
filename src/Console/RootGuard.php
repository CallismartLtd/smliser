<?php
/**
 * Root guard class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console;

use Closure;

/**
 * Refuses to run the console as root unless explicitly allowed.
 *
 * Files the console creates as root (cache, logs, uploads, sessions,
 * .env, extensions) belong to root, so the web server can no longer
 * read or replace them, and every command runs with full control of
 * the machine. The console therefore stops when the effective user is
 * root, unless the operator opts in with the `--allow-root` flag or
 * the `SMLISER_ALLOW_ROOT` environment variable (for cron and service
 * units, where adding a flag to every line is impractical). Running as
 * root with that opt-in still prints a warning.
 *
 * Root is detected through the effective user ID, so `sudo smliser`
 * counts as root while `sudo -u www-data smliser` does not. Windows has
 * no equivalent check and is never treated as root.
 */
final class RootGuard {

	/**
	 * Command line flag that allows running as root.
	 */
	public const FLAG = '--allow-root';

	/**
	 * Environment variable that allows running as root.
	 */
	public const ENV = 'SMLISER_ALLOW_ROOT';

	/**
	 * Exit code when running as root is refused (EX_NOPERM, sysexits.h).
	 */
	public const EXIT_REFUSED = 77;

	/**
	 * Returns the effective user ID, or null when it cannot be known.
	 *
	 * @var Closure(): ?int
	 */
	private Closure $euid;

	/**
	 * Reads an environment variable, or returns false when unset.
	 *
	 * @var Closure(string): (string|false)
	 */
	private Closure $env;

	/**
	 * @param Closure(): ?int|null              $euid Effective user ID resolver; the process's own by default.
	 * @param Closure(string): (string|false)|null $env  Environment reader; getenv() by default.
	 */
	public function __construct( ?Closure $euid = null, ?Closure $env = null ) {
		$this->euid = $euid ?? static fn() : ?int => self::process_euid();
		$this->env  = $env ?? static fn( string $name ) : string|false => getenv( $name );
	}

	/**
	 * Whether the process runs as root.
	 *
	 * @return bool
	 */
	public function is_root() : bool {
		return 0 === ( $this->euid )();
	}

	/**
	 * Whether running as root was explicitly allowed.
	 *
	 * @param array<int, mixed> $tokens Raw CLI tokens.
	 * @return bool
	 */
	public function is_allowed( array $tokens ) : bool {
		if ( in_array( self::FLAG, $tokens, true ) ) {
			return true;
		}

		$value = ( $this->env )( self::ENV );

		return is_string( $value ) && in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
	}

	/**
	 * Check the process, and tell the operator why it stops or what it risks.
	 *
	 * @param array<int, mixed> $tokens Raw CLI tokens.
	 * @param resource          $stderr Stream for the error or warning.
	 * @return bool True to continue, false to stop with EXIT_REFUSED.
	 */
	public function check( array $tokens, $stderr ) : bool {
		if ( ! $this->is_root() ) {
			return true;
		}

		if ( $this->is_allowed( $tokens ) ) {
			fwrite( $stderr, self::warning_message() . PHP_EOL );
			return true;
		}

		fwrite( $stderr, self::refusal_message() . PHP_EOL );

		return false;
	}

	/**
	 * Remove the allow-root flag so commands never see it as an option.
	 *
	 * @param array<int, mixed> $tokens
	 * @return array<int, mixed> Reindexed tokens.
	 */
	public static function strip_flag( array $tokens ) : array {
		return array_values( array_filter( $tokens, static fn( $token ) : bool => self::FLAG !== $token ) );
	}

	/**
	 * The message printed when running as root is refused.
	 *
	 * @return string
	 */
	public static function refusal_message() : string {
		return implode( PHP_EOL, [
			smliser__( 'Error: do not run this console as root.' ),
			smliser__( 'Files it creates would belong to root, and the web server could no longer read or update them.' ),
			sprintf(
				/* translators: 1: example command, e.g. sudo -u www-data php smliser. 2: the --allow-root flag. 3: the SMLISER_ALLOW_ROOT environment variable. */
				smliser__( 'Run it as the user that owns the application files (for example: %1$s), or pass %2$s or set %3$s=1 if you really must.' ),
				'sudo -u www-data php smliser',
				self::FLAG,
				self::ENV
			),
		] );
	}

	/**
	 * The warning printed when running as root is allowed.
	 *
	 * @return string
	 */
	public static function warning_message() : string {
		return smliser__( 'Warning: running as root. Files created now belong to root; give them back to the web server user afterwards.' );
	}

	/**
	 * The effective user ID of this process.
	 *
	 * Uses the posix extension when present, otherwise the Linux
	 * /proc/self/status "Uid:" line (real, effective, saved, fs).
	 *
	 * @return int|null Null on Windows or when neither source is available.
	 */
	private static function process_euid() : ?int {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			return null;
		}

		if ( function_exists( 'posix_geteuid' ) ) {
			return posix_geteuid();
		}

		$status = @file_get_contents( '/proc/self/status' );

		if ( is_string( $status ) && preg_match( '/^Uid:\s+\d+\s+(\d+)/m', $status, $matches ) ) {
			return (int) $matches[1];
		}

		return null;
	}
}
