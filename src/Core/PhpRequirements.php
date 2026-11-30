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
	private Closure $loaded;

	/**
	 * @param Closure(string): bool|null $loaded Extension check; extension_loaded() by default.
	 */
	public function __construct( ?Closure $loaded = null ) {
		$this->loaded = $loaded ?? static fn( string $extension ) : bool => \extension_loaded( $extension );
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
