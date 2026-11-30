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
final class PhpCli {

	/**
	 * Environment variable that names the PHP CLI binary to use.
	 */
	public const ENV_KEY = 'SMLISER_PHP_BINARY';

	/**
	 * Seconds allowed for a candidate to report its version.
	 *
	 * @var int
	 */
	private const PROBE_TIMEOUT = 5;

	/**
	 * Marker the probe prints before its answer.
	 */
	private const PROBE_MARKER = 'SMLISER-PHP-PROBE:';

	/**
	 * Result for this process: a path, false when none was found, null before looking.
	 *
	 * @var string|false|null
	 */
	private static string|false|null $found = null;

	/**
	 * Why the last search found nothing: 'no_spawn', 'configured' or 'not_found'.
	 *
	 * @var string|null
	 */
	private static ?string $failure = null;

	/**
	 * A usable PHP CLI binary, or null when there is none (or programs cannot be started).
	 *
	 * @return string|null
	 */
	public static function find() : ?string {
		if ( null === self::$found ) {
			self::$found = self::search() ?? false;
		}

		return false === self::$found ? null : self::$found;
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
		self::$found   = null;
		self::$failure = null;
	}

	/**
	 * Why find() returned null, as a sentence for an administrator; null after a success.
	 *
	 * @return string|null
	 */
	public static function failure_reason() : ?string {
		self::find();

		return match ( self::$failure ) {
			'no_spawn'   => sprintf(
				/* translators: %s: comma-separated PHP function names */
				smliser__( 'PHP cannot start programs on this server: enable %s in php.ini (disable_functions).' ),
				implode( ', ', Process::missing_functions() )
			),
			'configured' => sprintf(
				/* translators: 1: environment variable name, 2: configured path, 3: PHP version such as 8.4 */
				smliser__( '%1$s is set to "%2$s", but that is not a PHP %3$s command-line binary.' ),
				self::ENV_KEY,
				self::configured(),
				PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
			),
			'not_found'  => sprintf(
				/* translators: 1: PHP version such as 8.4, 2: environment variable name */
				smliser__( 'No PHP %1$s command-line binary was found. Set %2$s in .env to its full path, e.g. the path "which php" prints over SSH.' ),
				PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
				self::ENV_KEY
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
		if ( ! Process::can_run() ) {
			self::$failure = 'no_spawn';
			return null;
		}

		$configured = self::configured();

		if ( '' !== $configured ) {
			$found = self::probe( $configured );

			if ( null === $found ) {
				self::$failure = 'configured';
			}

			return $found;
		}

		// The CLI SAPI's own binary. (Not phpdbg or a CGI run from cron.)
		if ( 'cli' === PHP_SAPI && '' !== PHP_BINARY ) {
			return PHP_BINARY;
		}

		// open_basedir makes file checks outside the site fail for files that
		// exist; starting a program is not restricted, so probe regardless.
		$check_files = '' === (string) ini_get( 'open_basedir' );

		foreach ( self::candidates( PHP_BINARY, PHP_BINDIR, PHP_MAJOR_VERSION, PHP_MINOR_VERSION, DIRECTORY_SEPARATOR ) as $candidate ) {
			$is_path = str_contains( $candidate, '/' ) || str_contains( $candidate, '\\' );

			if ( $is_path && $check_files && ( ! @is_file( $candidate ) || ! @is_executable( $candidate ) ) ) {
				continue;
			}

			$found = self::probe( $candidate );

			if ( null !== $found ) {
				return $found;
			}
		}

		self::$failure = 'not_found';

		return null;
	}

	/**
	 * The binary named by SMLISER_PHP_BINARY, or ''.
	 *
	 * @return string
	 */
	private static function configured() : string {
		$value = $_ENV[ self::ENV_KEY ] ?? getenv( self::ENV_KEY );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Paths (and, last, bare names looked up through PATH) to try, most likely first.
	 *
	 * @param string $php_binary This process's PHP_BINARY (php-fpm, lsphp, php-cgi, httpd or '').
	 * @param string $bindir     PHP_BINDIR.
	 * @param int    $major      PHP major version.
	 * @param int    $minor      PHP minor version.
	 * @param string $separator  DIRECTORY_SEPARATOR.
	 * @return list<string>
	 */
	public static function candidates( string $php_binary, string $bindir, int $major, int $minor, string $separator = '/' ) : array {
		$dotted  = "{$major}.{$minor}";
		$compact = "{$major}{$minor}";
		$names   = [ "php{$dotted}", "php{$compact}", 'php' ];

		if ( '\\' === $separator ) {
			$names = [ 'php.exe' ];
		}

		$dirs = [];

		// Next to this PHP's own binary: /usr/local/php84/sbin/php-fpm84 has
		// its CLI in /usr/local/php84/bin; lsphp and php-cgi sit beside it.
		if ( '' !== $php_binary ) {
			// Split on either separator, so a Windows path is read the same on any system.
			$parent = static fn ( string $path ) : string => (string) preg_replace( '#[/\\\\][^/\\\\]*$#', '', $path );
			$dir    = $parent( $php_binary );
			$dirs[] = $dir;
			$dirs[] = $parent( $dir ) . $separator . 'bin';
		}

		$dirs[] = $bindir;

		$paths = [];

		foreach ( $dirs as $dir ) {
			foreach ( $names as $name ) {
				$paths[] = rtrim( $dir, '/\\' ) . $separator . $name;
			}
		}

		if ( '\\' !== $separator ) {
			$paths = array_merge( $paths, [
				"/usr/local/php{$compact}/bin/php",                  // DirectAdmin CustomBuild.
				"/usr/local/php{$compact}/bin/php{$compact}",        // DirectAdmin CustomBuild.
				"/usr/local/bin/php{$compact}",                      // DirectAdmin.
				"/opt/cpanel/ea-php{$compact}/root/usr/bin/php",     // cPanel EasyApache.
				"/usr/local/bin/ea-php{$compact}",                   // cPanel EasyApache.
				"/opt/plesk/php/{$dotted}/bin/php",                  // Plesk.
				"/opt/alt/php{$compact}/usr/bin/php",                // CloudLinux alt-php.
				"/usr/local/lsws/lsphp{$compact}/bin/php",           // CyberPanel, OpenLiteSpeed.
				"/www/server/php/{$compact}/bin/php",                // aaPanel.
				"/usr/local/apps/php{$compact}/bin/php",             // Webuzo.
				"/opt/remi/php{$compact}/root/usr/bin/php",          // Remi (RHEL, Virtualmin).
				"/usr/bin/php{$dotted}",                             // Debian, Ubuntu, HestiaCP.
				"/usr/bin/php{$compact}",                            // Remi, Alpine.
				"/usr/local/bin/php{$dotted}",
				"/opt/homebrew/opt/php@{$dotted}/bin/php",           // Homebrew (Apple silicon).
				"/usr/local/opt/php@{$dotted}/bin/php",              // Homebrew (Intel).
				'/usr/local/bin/php',
				'/usr/bin/php',
				'/opt/homebrew/bin/php',
			] );
		}

		// Bare names last: proc_open() finds them through PATH.
		$paths = array_merge( $paths, $names );

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Run a candidate and return its real path when it is this PHP's CLI.
	 *
	 * @param string $binary Path, or a name found through PATH.
	 * @return string|null
	 */
	private static function probe( string $binary ) : ?string {
		$code = sprintf(
			'echo "%s", PHP_SAPI, "|", PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION, "|", PHP_BINARY, "\n";',
			self::PROBE_MARKER
		);

		$result = Process::run(
			[ $binary, '-d', 'display_errors=stderr', '-d', 'display_startup_errors=0', '-r', $code ],
			self::PROBE_TIMEOUT
		);

		$path = self::parse_probe( $result['output'], PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION );

		if ( null === $path ) {
			return null;
		}

		// A binary found through PATH may not report a path; keep what worked.
		return '' !== $path ? $path : $binary;
	}

	/**
	 * Read a probe's answer.
	 *
	 * @param string $output   The probe's standard output (other lines are ignored).
	 * @param string $expected Expected major.minor version.
	 * @return string|null The binary's own path ('' when it did not say), or null when it is not a matching CLI.
	 */
	public static function parse_probe( string $output, string $expected ) : ?string {
		$pattern = '/^' . preg_quote( self::PROBE_MARKER, '/' ) . '([^|\r\n]*)\|([^|\r\n]*)\|([^\r\n]*)$/m';

		if ( 1 !== preg_match( $pattern, $output, $match ) ) {
			return null;
		}

		if ( 'cli' !== $match[1] || $expected !== $match[2] ) {
			return null;
		}

		return trim( $match[3] );
	}
}
