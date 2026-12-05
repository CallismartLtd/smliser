<?php
/**
 * PHP requirements class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Core
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Core;

use Callismart\DBPrism\Adapters\MysqliAdapter;
use Callismart\DBPrism\Adapters\PdoAdapter;
use Callismart\DBPrism\Adapters\PostgresAdapter;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Closure;

/**
 * The PHP extensions this application needs, and what each one is for.
 *
 * The one list the installers (AppInstaller::verify_environment_sanity()),
 * Site Health (SystemHealth) and the database binding at boot
 * (Environment) read, so they always agree. The required
 * extensions are also declared in composer.json, which the build uses for
 * the single-file installer's checks and the release manifest; a test
 * keeps the two lists equal.
 *
 * Found by scanning the code: the required ones are used without a
 * fallback (or are required by a dependency that is); the recommended
 * ones are checked before use and degrade a feature when missing.
 * Extensions every PHP 8.4 build contains (json, hash, random, pcre, ...)
 * are not listed.
 *
 * Database extensions depend on the engine: only the extensions of the
 * adapter the application would actually use are needed, see
 * database_extensions().
 */
final class PhpRequirements {

	/**
	 * Severity of a missing recommended extension: a warning.
	 */
	public const LEVEL_WARNING = 'WARNING';

	/**
	 * Severity of a missing recommended extension: a recommendation.
	 */
	public const LEVEL_RECOMMENDATION = 'RECOMMENDATION';

	/**
	 * Required extensions, in the order they are reported.
	 *
	 * @var string[]
	 */
	public const REQUIRED = [ 'dom', 'filter', 'iconv', 'mbstring', 'openssl', 'sodium', 'zip' ];

	/**
	 * Recommended extensions, in the order they are reported.
	 *
	 * The keys are extension names as extension_loaded() takes them.
	 *
	 * @var array<string, string> Extension => self::LEVEL_*.
	 */
	public const RECOMMENDED = [
		'fileinfo'     => self::LEVEL_WARNING,
		'intl'         => self::LEVEL_RECOMMENDATION,
		'curl'         => self::LEVEL_RECOMMENDATION,
		'gd'           => self::LEVEL_RECOMMENDATION,
		'imagick'      => self::LEVEL_RECOMMENDATION,
		'Zend OPcache' => self::LEVEL_RECOMMENDATION,
		'posix'        => self::LEVEL_RECOMMENDATION,
		'pcntl'        => self::LEVEL_RECOMMENDATION,
	];

	/**
	 * Extension each persistent cache adapter needs, by adapter ID.
	 *
	 * @var array<string, string>
	 */
	public const CACHE_EXTENSIONS = [
		'redis'       => 'redis',
		'memcached'   => 'memcached',
		'apcu'        => 'apcu',
		'sqlitecache' => 'sqlite3',
	];

	/**
	 * Persistent cache adapters that need no PHP extension, by adapter ID.
	 *
	 * @var list<string>
	 */
	public const CACHE_WITHOUT_EXTENSION = [
		'binaryfile',
	];

	/**
	 * PDO driver extension of each engine, for adapters that connect through PDO.
	 *
	 * @var array<string, string>
	 */
	private const PDO_DRIVERS = [
		'mysql'  => 'pdo_mysql',
		'pgsql'  => 'pdo_pgsql',
		'sqlite' => 'pdo_sqlite',
	];

	/**
	 * Tells whether an extension is loaded.
	 *
	 * @var Closure(string): bool
	 */
	/**
	 * Recommended extensions only the command line uses: pcntl serves the
	 * queue worker and the interactive shell. Most builds leave it out of
	 * PHP-FPM, LiteSpeed and mod_php on purpose, so checking it in a web
	 * request reports it missing even where the command line has it; it is
	 * checked in the PHP command-line binary instead (see PhpCli).
	 *
	 * @var list<string>
	 */
	public const COMMAND_LINE_ONLY = [ 'pcntl' ];

	/**
	 * Recommended extensions that only help web requests: OPcache matters
	 * where the site is served, and the command line normally runs without
	 * it (opcache.enable_cli=0), so it is not judged from there.
	 *
	 * @var list<string>
	 */
	public const WEB_ONLY = [ 'Zend OPcache' ];

	/**
	 * Functions an extension must also offer to be usable: hosts disable
	 * them in disable_functions while leaving the extension loaded.
	 *
	 * @var array<string, list<string>>
	 */
	private const FUNCTIONS = [
		'pcntl' => [ 'pcntl_signal', 'pcntl_async_signals' ],
	];

	/**
	 * Result of the command-line probe, by extension; null before probing.
	 *
	 * @var array<string, bool>|false|null
	 */
	private static array|false|null $command_line = null;

	private Closure $loaded;

	/**
	 * The SAPI of this process.
	 *
	 * @var string
	 */
	private string $sapi;

	/**
	 * Asks the PHP command-line binary which extensions are usable there.
	 *
	 * @var Closure(list<string>): (array<string, bool>|null)
	 */
	private Closure $command_line_probe;

	/**
	 * Reads a php.ini setting.
	 *
	 * @var Closure(string): (string|false)
	 */
	private Closure $ini;

	/**
	 * @param Closure(string): bool|null $loaded Extension check; extension_loaded() by default.
	 */
	public function __construct(
		?Closure $loaded = null,
		?string $sapi = null,
		?Closure $command_line_probe = null,
		?Closure $ini = null
	) {
		$this->loaded             = $loaded ?? static fn( string $extension ) : bool => \extension_loaded( $extension );
		$this->sapi               = $sapi ?? PHP_SAPI;
		$this->command_line_probe = $command_line_probe ?? static fn( array $extensions ) : ?array => self::probe_command_line( $extensions );
		$this->ini                = $ini ?? static fn( string $option ) : string|false => \ini_get( $option );
	}

	/**
	 * Whether an extension is loaded.
	 *
	 * @param string $extension
	 * @return bool
	 */
	public function is_loaded( string $extension ) : bool {
		return ( $this->loaded )( $extension );
	}

	/**
	 * The given extensions that are not loaded.
	 *
	 * @param string[] $extensions
	 * @return string[]
	 */
	public function missing( array $extensions ) : array {
		return array_values( array_filter( $extensions, fn( string $extension ) : bool => ! $this->is_loaded( $extension ) ) );
	}

	/**
	 * Whether a recommended extension does its job where the application uses it.
	 *
	 * - pcntl is checked in the PHP command-line binary, which the queue
	 *   worker and the shell run on, also when asked from a web request.
	 * - OPcache must be loaded and switched on (opcache.enable). From the
	 *   command line the web server's setting cannot be seen, so the
	 *   answer is null there.
	 * - Others must be loaded in this process, and functions the
	 *   application calls must not be disabled.
	 *
	 * @param string $extension
	 * @return bool|null Null when it cannot be told from here.
	 */
	public function is_available( string $extension ) : ?bool {
		if ( in_array( $extension, self::COMMAND_LINE_ONLY, true ) && 'cli' !== $this->sapi ) {
			$result = ( $this->command_line_probe )( self::COMMAND_LINE_ONLY );

			return null === $result ? null : (bool) ( $result[ $extension ] ?? false );
		}

		if ( in_array( $extension, self::WEB_ONLY, true ) && 'cli' === $this->sapi ) {
			return null;
		}

		if ( ! $this->is_loaded( $extension ) ) {
			return false;
		}

		if ( 'Zend OPcache' === $extension ) {
			return self::ini_on( ( $this->ini )( 'opcache.enable' ) );
		}

		foreach ( self::FUNCTIONS[ $extension ] ?? [] as $function ) {
			if ( ! self::function_usable( $function ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Where is_available() checks an extension, for labels: "command line", "web" or "".
	 *
	 * @param string $extension
	 * @return string
	 */
	public function checked_in( string $extension ) : string {
		if ( in_array( $extension, self::COMMAND_LINE_ONLY, true ) ) {
			return 'command line';
		}

		return in_array( $extension, self::WEB_ONLY, true ) ? 'web' : '';
	}

	/**
	 * Ask the PHP command-line binary which of the extensions it can use.
	 *
	 * Runs once per process. Null when there is no command-line binary to ask.
	 *
	 * @param list<string> $extensions
	 * @return array<string, bool>|null
	 */
	private static function probe_command_line( array $extensions ) : ?array {
		if ( null === self::$command_line ) {
			self::$command_line = false;
			$php                = Process\PhpCli::find();

			if ( null !== $php ) {
				$functions = array_intersect_key( self::FUNCTIONS, array_flip( $extensions ) );
				$code      = sprintf(
					'$f = %s; $d = array_map( "trim", explode( ",", (string) ini_get( "disable_functions" ) ) ); $r = []; foreach ( %s as $e ) { $r[ $e ] = extension_loaded( $e ); foreach ( $f[ $e ] ?? [] as $fn ) { $r[ $e ] = $r[ $e ] && function_exists( $fn ) && ! in_array( $fn, $d, true ); } } echo "SMLISER-EXT:", json_encode( $r ), "\n";',
					var_export( $functions, true ),
					var_export( array_values( $extensions ), true )
				);

				$run = Process\Process::run( [ $php, '-d', 'display_errors=stderr', '-r', $code ], 10 );

				if ( 1 === preg_match( '/^SMLISER-EXT:(\{.*\})$/m', $run['output'], $match ) ) {
					$decoded            = json_decode( $match[1], true );
					self::$command_line = is_array( $decoded ) ? array_map( 'boolval', $decoded ) : false;
				}
			}
		}

		return false === self::$command_line ? null : self::$command_line;
	}

	/**
	 * Whether a function exists and is not in disable_functions.
	 *
	 * @param string $function
	 * @return bool
	 */
	private static function function_usable( string $function ) : bool {
		$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );

		return function_exists( $function ) && ! in_array( strtolower( $function ), $disabled, true );
	}

	/**
	 * Whether a php.ini flag is on ("1", "On", "yes", "true").
	 *
	 * @param string|false $value
	 * @return bool
	 */
	public static function ini_on( string|false $value ) : bool {
		return in_array( strtolower( trim( (string) $value ) ), [ '1', 'on', 'yes', 'true' ], true );
	}

	/**
	 * What a required extension is used for, in the current language.
	 *
	 * @param string $extension One of self::REQUIRED.
	 * @return string
	 */
	public static function required_purpose( string $extension ) : string {
		return match ( $extension ) {
			'dom'      => smliser__( 'Cleans the HTML of rich text, such as app descriptions and emails.' ),
			'filter'   => smliser__( 'Validates email addresses, URLs, IP addresses and numbers.' ),
			'iconv'    => smliser__( 'Converts text encodings, for example in two-factor QR codes and file names.' ),
			'mbstring' => smliser__( 'Handles text in every language, including Markdown and passkeys.' ),
			'openssl'  => smliser__( 'Verifies passkeys and makes secure (HTTPS) connections to other servers.' ),
			'sodium'   => smliser__( 'Encrypts sessions and two-factor secrets, and checks the signatures of updates and packages.' ),
			'zip'      => smliser__( 'Opens uploaded packages, themes, extensions and updates.' ),
			default    => '',
		};
	}

	/**
	 * What is lost without a recommended extension, in the current language.
	 *
	 * @param string $extension One of the keys of self::RECOMMENDED.
	 * @return string
	 */
	public static function recommended_purpose( string $extension ) : string {
		return match ( $extension ) {
			'fileinfo'     => smliser__( 'Without it, the type of an uploaded file is guessed from its name instead of its contents.' ),
			'intl'         => smliser__( 'Without it, international domain names cannot be checked and languages are listed by their English names.' ),
			'curl'         => smliser__( 'Without it, requests to other servers (updates, email providers, payment platforms) use slower fallbacks.' ),
			'gd'           => smliser__( 'Without it, uploaded avatars are not fully decoded to check they are real images.' ),
			'imagick'      => smliser__( 'Without it (or Ghostscript or Poppler), PDF receipts cannot be previewed as images.' ),
			'Zend OPcache' => smliser__( 'Without it, PHP compiles the application on every request, which is much slower.' ),
			'posix'        => smliser__( 'Without it, the command line cannot tell which user it runs as, so it cannot refuse root or check file ownership.' ),
			'pcntl'        => smliser__( 'Without it, the queue worker and the interactive shell cannot stop cleanly when interrupted.' ),
			default        => '',
		};
	}

	/**
	 * The extensions a database adapter needs.
	 *
	 * @param string $adapter_class Adapter class, as DatabaseAdapterRegistry::select() returns it.
	 * @param string $driver        Database engine: "mysql", "pgsql" or "sqlite".
	 * @return string[]|null The extensions, or null for an adapter this class does not know
	 *                       (one added by an extension), whose needs cannot be told.
	 */
	public static function database_extensions( string $adapter_class, string $driver ) : ?array {
		return match ( true ) {
			is_a( $adapter_class, MysqliAdapter::class, true )   => [ 'mysqli' ],
			is_a( $adapter_class, SqliteAdapter::class, true )   => [ 'sqlite3' ],
			is_a( $adapter_class, PostgresAdapter::class, true ) => [ 'pdo', 'pdo_pgsql' ],
			is_a( $adapter_class, PdoAdapter::class, true )      => isset( self::PDO_DRIVERS[ $driver ] ) ? [ 'pdo', self::PDO_DRIVERS[ $driver ] ] : [ 'pdo' ],
			default                                              => null,
		};
	}
}
