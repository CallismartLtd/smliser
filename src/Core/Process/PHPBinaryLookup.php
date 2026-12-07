<?php
/**
 * PHP binary lookup abstraction.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Core\Process
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Core\Process;

/**
 * Shared candidate generation and lookup status for PHP runtime binaries.
 */
abstract class PHPBinaryLookup {

	public const STATUS_VERIFIED = 'verified';
	public const STATUS_UNVERIFIED = 'unverified';
	public const STATUS_NOT_FOUND = 'not_found';

	private const PROBE_MARKER = 'SMLISER-PHP-PROBE:';
	private const PROBE_TIMEOUT = 5;

	/**
	 * Cached lookup results, keyed by the concrete lookup class.
	 *
	 * @var array<class-string, array{found: string|false, status: string, failure: ?string}>
	 */
	private static array $cache = [];

	abstract public static function find() : ?string;

	/**
	 * Clear the cached lookup result for this concrete class.
	 *
	 * @return void
	 */
	public static function reset() : void {
		unset( self::$cache[ static::class ] );
	}

	/**
	 * Reset every PHP binary lookup implementation.
	 *
	 * @return void
	 */
	public static function reset_all() : void {
		self::$cache = [];
	}

	/**
	 * Return the verification status of the latest lookup.
	 *
	 * @return string
	 */
	public static function status() : string {
		static::find();
		return self::$cache[ static::class ]['status'] ?? self::STATUS_NOT_FOUND;
	}

	/**
	 * Return a sentence explaining a failed lookup.
	 *
	 * @return string|null
	 */
	public static function failure_reason() : ?string {
		static::find();
		return self::$cache[ static::class ]['failure'] ?? null;
	}

	/**
	 * Store a lookup result in the shared cache.
	 *
	 * @param string|false $found
	 * @param string       $status
	 * @param string|null  $failure
	 * @return void
	 */
	protected static function cache_result( string|false $found, string $status, ?string $failure = null ) : void {
		self::$cache[ static::class ] = [
			'found'   => $found,
			'status'  => $status,
			'failure' => $failure,
		];
	}

	/**
	 * Read a cached lookup result.
	 *
	 * @return array{found: string|false, status: string, failure: ?string}|null
	 */
	protected static function cached_result() : ?array {
		return self::$cache[ static::class ] ?? null;
	}

	/**
	 * Return the configured binary named by an environment variable.
	 *
	 * @param string $environment_key
	 * @return string
	 */
	protected static function configured( string $environment_key ) : string {
		$value = $_ENV[ $environment_key ] ?? getenv( $environment_key );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Check a candidate without spawning a process.
	 *
	 * @param string $candidate
	 * @return bool
	 */
	public static function is_executable_candidate( string $candidate ) : bool {
		if ( '' === $candidate ) {
			return false;
		}

		if ( str_contains( $candidate, '/' ) || str_contains( $candidate, '\\' ) ) {
			return @is_file( $candidate ) && @is_executable( $candidate );
		}

		return null !== Process::find_executable( $candidate );
	}

	/**
	 * Paths (and, last, bare names looked up through PATH) to try.
	 *
	 * @param string $php_binary
	 * @param string $bindir
	 * @param int    $major
	 * @param int    $minor
	 * @param string $separator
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

		if ( '' !== $php_binary ) {
			$parent = static fn ( string $path ) : string => (string) preg_replace( '#[/\\\\][^/\\\\]*$#', '', $path );
			$dir    = $parent( $php_binary );
			$dirs[] = $dir;
			$dirs[] = $parent( $dir ) . $separator . 'bin';
		}

		$dirs[] = $bindir;
		$paths  = [];

		foreach ( $dirs as $dir ) {
			if ( '' === $dir ) {
				continue;
			}

			foreach ( $names as $name ) {
				$paths[] = rtrim( $dir, '/\\' ) . $separator . $name;
			}
		}

		if ( '\\' !== $separator ) {
			$paths = array_merge( $paths, [
				"/usr/local/php{$compact}/bin/php",
				"/usr/local/php{$compact}/bin/php{$compact}",
				"/usr/local/bin/php{$compact}",
				"/opt/cpanel/ea-php{$compact}/root/usr/bin/php",
				"/usr/local/bin/ea-php{$compact}",
				"/opt/plesk/php/{$dotted}/bin/php",
				"/opt/alt/php{$compact}/usr/bin/php",
				"/usr/local/lsws/lsphp{$compact}/bin/php",
				"/www/server/php/{$compact}/bin/php",
				"/usr/local/apps/php{$compact}/bin/php",
				"/opt/remi/php{$compact}/root/usr/bin/php",
				"/usr/bin/php{$dotted}",
				"/usr/bin/php{$compact}",
				"/usr/local/bin/php{$dotted}",
				"/opt/homebrew/opt/php@{$dotted}/bin/php",
				"/usr/local/opt/php@{$dotted}/bin/php",
				'/usr/local/bin/php',
				'/usr/bin/php',
				'/opt/homebrew/bin/php',
			] );
		}

		return array_values( array_unique( array_merge( $paths, $names ) ) );
	}

	/**
	 * Probe a candidate for CLI SAPI and compatible version.
	 *
	 * @param string $binary
	 * @return string|null
	 */
	public static function probe( string $binary ) : ?string {
		if ( ! Process::can_run() ) {
			return null;
		}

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

		return '' !== $path ? $path : $binary;
	}

	/**
	 * Parse a tagged runtime probe result.
	 *
	 * @param string $output
	 * @param string $expected
	 * @return string|null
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
