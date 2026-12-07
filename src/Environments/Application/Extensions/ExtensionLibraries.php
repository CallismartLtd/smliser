<?php
/**
 * Extension libraries class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use Composer\ClassMapGenerator\ClassMapGenerator;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use SmartLicenseServer\FileSystem\FileSystem;
use Throwable;

/**
 * Decides which copy of each library the enabled extensions load, and
 * compiles the result into one class map the app's class loader reads.
 *
 * Philosophy:
 *
 *  - The app loads every class. An extension ships its libraries in vendor/,
 *    built with Composer, but never loads vendor/autoload.php: a second class
 *    loader would put its copies in front of the app's.
 *  - One copy of each library. PHP holds one class of each name per request,
 *    so two versions of a library cannot both load. A library the app ships
 *    is always the app's copy; a library several extensions ship is the copy
 *    of the first extension that loads (dependencies first, then the order
 *    they were enabled). Another extension shares that copy when its version
 *    fits what it asks for (composer.json "require", and the requirements of
 *    the libraries it keeps), and is refused otherwise.
 *  - Refused early. Enabling or installing an extension checks this, so a
 *    conflict is a clear message then, not a fatal error on some later
 *    request. An app update or a change to another extension can still make
 *    an enabled extension's libraries unusable: that extension is left out of
 *    the request, with the reason logged.
 *  - Compiled once. The result (class => file, files to load, namespaces) is
 *    cached in a PHP file named after what it was compiled from (the
 *    extensions, their versions and Composer files, and the app's
 *    libraries), so any change compiles again on the next request and a
 *    stale cache is never read.
 *
 * Within an extension, a library outside its vendor/ folder, a file outside
 * the extension folder and a class the app already loads are refused.
 * Classes of libraries cannot be inside another extension's namespace, and
 * an extension's namespace cannot overlap one the app uses.
 */
final class ExtensionLibraries {

	/**
	 * Folder of the compiled class maps, inside the cache folder.
	 */
	public const CACHE_FOLDER = 'extension-autoload';

	/**
	 * Constructor.
	 *
	 * @param FileSystem    $fs        Filesystem API.
	 * @param CoreLibraries $core      The app's libraries.
	 * @param string        $cache_dir Absolute path of the folder for compiled class maps.
	 */
	public function __construct(
		private FileSystem $fs,
		private CoreLibraries $core,
		private string $cache_dir
	) {
		$this->cache_dir = rtrim( $cache_dir, '/\\' );
	}

	/**
	 * The libraries of this installation.
	 *
	 * @param FileSystem $fs
	 * @return self
	 */
	public static function from_runtime( FileSystem $fs ) : self {
		return new self( $fs, new ComposerCoreLibraries( $fs ), rtrim( \SMLISER_CACHE_DIR, '/\\' ) . '/' . self::CACHE_FOLDER );
	}

	/*
	|-----------
	| RESOLVING
	|-----------
	*/

	/**
	 * The class map of extensions, from the cache when it is up to date.
	 *
	 * @param Extension[] $extensions In load order.
	 * @return ExtensionClassMap
	 */
	public function map( array $extensions ) : ExtensionClassMap {
		$fingerprint = $this->fingerprint( $extensions );
		$file        = $this->cache_dir . '/' . $fingerprint . '.php';

		if ( $this->fs->is_file( $file ) ) {
			try {
				$data = ( static fn ( string $path ) : mixed => include $path )( $file );
				$map  = is_array( $data ) ? ExtensionClassMap::from_array( $data ) : null;

				if ( null !== $map && $map->fingerprint === $fingerprint ) {
					return $map;
				}
			} catch ( Throwable ) {
				// Compile again below.
			}
		}

		$map = $this->compile( $extensions, $fingerprint );
		$this->write( $file, $map );

		return $map;
	}

	/**
	 * Refuse an extension whose libraries cannot load beside the app and other extensions.
	 *
	 * @param Extension[] $extensions In load order, the one to check included.
	 * @param string      $slug       The extension to check.
	 * @return void
	 * @throws ExtensionException With the reason, when it is refused.
	 */
	public function check( array $extensions, string $slug ) : void {
		$map = $this->compile( $extensions );

		if ( isset( $map->rejected[ $slug ] ) ) {
			throw new ExtensionException( $map->rejected[ $slug ] );
		}
	}

	/**
	 * Compile the class map of extensions, without the cache.
	 *
	 * An extension whose libraries cannot load is in "rejected", and nothing
	 * of it is in the map; the others are resolved again without it, so none
	 * shares a library with it.
	 *
	 * @param Extension[] $extensions  In load order.
	 * @param string      $fingerprint What the map is compiled from.
	 * @return ExtensionClassMap
	 */
	public function compile( array $extensions, string $fingerprint = '' ) : ExtensionClassMap {
		$rejected = [];
		$vendors  = [];

		foreach ( $extensions as $extension ) {
			try {
				$vendors[ $extension->slug ] = [ $extension, ExtensionVendor::of( $this->fs, $extension ) ];
			} catch ( ExtensionException $e ) {
				$rejected[ $extension->slug ] = $e->getMessage();
			}
		}

		do {
			$attempt   = $this->attempt( array_diff_key( $vendors, $rejected ) );
			$rejected += $attempt['rejected'];
		} while ( [] !== $attempt['rejected'] );

		return new ExtensionClassMap(
			$fingerprint,
			$attempt['classes'],
			$attempt['files'],
			$attempt['namespaces'],
			$attempt['libraries'],
			$rejected
		);
	}

	/**
	 * Resolve extensions in order; an extension that fails is rejected and adds nothing.
	 *
	 * @param array<string, array{0: Extension, 1: ExtensionVendor}> $vendors
	 * @return array{classes: array<string, string>, files: array<string, string>, namespaces: array<string, string[]>, libraries: array<string, array<string, array{version: string, from: string}>>, rejected: array<string, string>}
	 */
	private function attempt( array $vendors ) : array {
		$state = [
			'owners'      => [],
			'class_owner' => [],
			'namespaces'  => [],
		];

		$classes    = [];
		$files      = [];
		$namespaces = [];
		$libraries  = [];
		$rejected   = [];

		foreach ( $vendors as $slug => [ $extension, $vendor ] ) {
			try {
				$result = $this->resolve_one( $extension, $vendor, $state );
			} catch ( ExtensionException $e ) {
				$rejected[ $slug ] = $e->getMessage();
				continue;
			}

			foreach ( $result['own'] as $name => $library ) {
				$state['owners'][ $name ] = [ $slug, $library ];
			}

			foreach ( $result['classes'] as $class => $file ) {
				$classes[ $class ]                             = $file;
				$state['class_owner'][ strtolower( $class ) ] = $slug;
			}

			foreach ( $result['namespaces'] as $prefix => $dirs ) {
				$namespaces[ $prefix ]                            = array_values( array_unique( array_merge( $namespaces[ $prefix ] ?? [], $dirs ) ) );
				$state['namespaces'][ strtolower( $prefix ) ] = $slug;
			}

			$state['namespaces'][ strtolower( $extension->namespace ) ] = $slug;

			$files += $result['files'];

			if ( [] !== $result['libraries'] ) {
				$libraries[ $slug ] = $result['libraries'];
			}
		}

		return [
			'classes'    => $classes,
			'files'      => $files,
			'namespaces' => $namespaces,
			'libraries'  => $libraries,
			'rejected'   => $rejected,
		];
	}

	/**
	 * Resolve one extension against the app and the extensions before it.
	 *
	 * @param Extension       $extension
	 * @param ExtensionVendor $vendor
	 * @param array{owners: array<string, array{0: string, 1: ExtensionLibrary}>, class_owner: array<string, string>, namespaces: array<string, string>} $state
	 * @return array{own: array<string, ExtensionLibrary>, classes: array<string, string>, files: array<string, string>, namespaces: array<string, string[]>, libraries: array<string, array{version: string, from: string}>}
	 * @throws ExtensionException When its libraries cannot load.
	 */
	private function resolve_one( Extension $extension, ExtensionVendor $vendor, array $state ) : array {
		$slug = $extension->slug;
		$root = ExtensionVendor::normalize_path( $extension->path );

		$this->assert_namespace_free( $extension->namespace, $slug, $state );

		// Which libraries it keeps, and which it shares.
		$vendor_dir = $root . '/' . ExtensionVendor::VENDOR_DIR . '/';
		$own        = [];
		$shared     = [];
		$libraries  = [];

		foreach ( $vendor->libraries as $name => $library ) {
			if ( ! str_starts_with( $library->path . '/', $vendor_dir ) ) {
				/* translators: 1: package name, e.g. guzzlehttp/guzzle, 2: extension slug */
				throw new ExtensionException( sprintf( smliser__( 'The library %1$s of the extension "%2$s" is outside its vendor folder.' ), $name, $slug ) );
			}

			if ( null !== $this->core->version( $name ) ) {
				$shared[ $name ] = ExtensionClassMap::FROM_APP;
			} elseif ( isset( $state['owners'][ $name ] ) ) {
				$shared[ $name ] = $state['owners'][ $name ][0];
			} else {
				$own[ $name ] = $library;
			}
		}

		foreach ( $shared as $name => $from ) {
			$library  = $vendor->libraries[ $name ];
			$provider = ExtensionClassMap::FROM_APP === $from ? (string) $this->core->version( $name ) : $state['owners'][ $name ][1]->version;

			foreach ( $this->constraints( $name, $library, $vendor, $own ) as $constraint ) {
				$fits = ExtensionClassMap::FROM_APP === $from
					? $this->core->satisfies( $name, $constraint )
					: $this->satisfies( $state['owners'][ $name ][1]->normalized, $constraint );

				if ( $fits ) {
					continue;
				}

				if ( ExtensionClassMap::FROM_APP === $from ) {
					/* translators: 1: extension slug, 2: package name, 3: version constraint, e.g. ^8.0, 4: version */
					throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" needs %2$s %3$s, but the app ships %4$s. Use a version that fits, or prefix the library into the extension\'s namespace.' ), $slug, $name, $constraint, $provider ) );
				}

				/* translators: 1: extension slug, 2: package name, 3: version constraint, e.g. ^8.0, 4: another extension's slug, 5: version */
				throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" needs %2$s %3$s, but the extension "%4$s" already loads %5$s. Use a version that fits, or prefix the library into the extension\'s namespace.' ), $slug, $name, $constraint, $from, $provider ) );
			}

			$libraries[ $name ] = [
				'version' => $provider,
				'from'    => $from,
			];
		}

		foreach ( $own as $name => $library ) {
			$libraries[ $name ] = [
				'version' => $library->version,
				'from'    => $slug,
			];
		}

		ksort( $libraries );

		// Classes of the libraries it keeps, then of its composer.json.
		$classes = [];

		foreach ( $own as $name => $library ) {
			foreach ( $this->scan( $library->path, $library->autoload, $slug, true ) as $class => $file ) {
				$this->assert_class_free( $class, $name, $slug, $state );
				$classes[ $class ] ??= $file;
			}
		}

		$namespaces = [];

		foreach ( (array) ( $vendor->root_autoload['psr-4'] ?? [] ) as $prefix => $dirs ) {
			$prefix = (string) $prefix;

			if ( 1 !== preg_match( Extension::NAMESPACE_PATTERN, $prefix ) ) {
				throw new ExtensionException( sprintf( smliser__( 'The namespace "%s" of the extension "%s" is invalid: it must end with a backslash.' ), $prefix, $slug ) );
			}

			if ( 0 === stripos( $prefix, Extension::RESERVED_NAMESPACE ) ) {
				throw new ExtensionException( sprintf( smliser__( 'The namespace "%s" of the extension "%s" is reserved by the app.' ), $prefix, $slug ) );
			}

			$this->assert_namespace_free( $prefix, $slug, $state );

			foreach ( (array) $dirs as $dir ) {
				$namespaces[ $prefix ][] = $this->inside( $root, (string) $dir, $slug );
			}
		}

		$root_classmap = [ 'classmap' => (array) ( $vendor->root_autoload['classmap'] ?? [] ) ];

		if ( isset( $vendor->root_autoload['exclude-from-classmap'] ) ) {
			$root_classmap['exclude-from-classmap'] = $vendor->root_autoload['exclude-from-classmap'];
		}

		foreach ( $this->scan( $root, $root_classmap, $slug, false ) as $class => $file ) {
			$this->assert_class_free( $class, 'composer.json', $slug, $state );
			$classes[ $class ] ??= $file;
		}

		// Files to load: the libraries' in dependency order, then composer.json's.
		$files = [];

		foreach ( $this->dependency_order( $own ) as $library ) {
			foreach ( (array) ( $library->autoload['files'] ?? [] ) as $file ) {
				$files[ self::file_identifier( $library->name, (string) $file ) ] = $this->existing_file( $library->path, (string) $file, $slug );
			}
		}

		foreach ( (array) ( $vendor->root_autoload['files'] ?? [] ) as $file ) {
			$files[ self::file_identifier( $vendor->root_name, (string) $file ) ] = $this->existing_file( $root, (string) $file, $slug );
		}

		return [
			'own'        => $own,
			'classes'    => $classes,
			'files'      => $files,
			'namespaces' => $namespaces,
			'libraries'  => $libraries,
		];
	}

	/**
	 * The version constraints an extension puts on a library it shares.
	 *
	 * What its composer.json requires, and what the libraries it keeps
	 * require. Without a composer.json "require", a library no kept library
	 * asks for must fit the version shipped (^ that version).
	 *
	 * @param string                          $name
	 * @param ExtensionLibrary                $library The extension's copy.
	 * @param ExtensionVendor                 $vendor
	 * @param array<string, ExtensionLibrary> $own     The libraries it keeps.
	 * @return string[]
	 */
	private function constraints( string $name, ExtensionLibrary $library, ExtensionVendor $vendor, array $own ) : array {
		$constraints = [];

		if ( isset( $vendor->root_requires[ $name ] ) ) {
			$constraints[] = $vendor->root_requires[ $name ];
		}

		foreach ( $own as $kept ) {
			if ( isset( $kept->requires[ $name ] ) ) {
				$constraints[] = $kept->requires[ $name ];
			}
		}

		if ( [] === $constraints && [] === $vendor->root_requires && 1 === preg_match( '/^v?\d/', $library->version ) ) {
			$constraints[] = '^' . ltrim( $library->version, 'v' );
		}

		return array_values( array_unique( $constraints ) );
	}

	/**
	 * Whether a normalized version satisfies a constraint.
	 *
	 * @param string $normalized
	 * @param string $constraint
	 * @return bool False also when either cannot be parsed.
	 */
	private function satisfies( string $normalized, string $constraint ) : bool {
		try {
			return ( new VersionParser() )->parseConstraints( $constraint )->matches( new Constraint( '==', $normalized ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Refuse a namespace that overlaps the app's, or equals or holds another extension's.
	 *
	 * @param string $prefix
	 * @param string $slug
	 * @param array{owners: array<string, array{0: string, 1: ExtensionLibrary}>, class_owner: array<string, string>, namespaces: array<string, string>} $state
	 * @return void
	 * @throws ExtensionException
	 */
	private function assert_namespace_free( string $prefix, string $slug, array $state ) : void {
		$overlap = $this->core->overlapping_namespace( $prefix );

		if ( null !== $overlap ) {
			/* translators: 1: namespace, 2: extension slug, 3: namespace of the app */
			throw new ExtensionException( sprintf( smliser__( 'The namespace "%1$s" of the extension "%2$s" overlaps "%3$s", which the app uses.' ), $prefix, $slug, $overlap ) );
		}

		$lower = strtolower( $prefix );
		$other = $state['namespaces'][ $lower ] ?? null;

		if ( null !== $other && $other !== $slug ) {
			throw new ExtensionException( sprintf( smliser__( 'The namespace "%s" of the extension "%s" is already used by "%s".' ), $prefix, $slug, $other ) );
		}

		foreach ( $state['class_owner'] as $class => $owner ) {
			if ( $owner !== $slug && str_starts_with( $class, $lower ) ) {
				/* translators: 1: namespace, 2: extension slug, 3: another extension's slug */
				throw new ExtensionException( sprintf( smliser__( 'The namespace "%1$s" of the extension "%2$s" holds classes the extension "%3$s" loads.' ), $prefix, $slug, $owner ) );
			}
		}
	}

	/**
	 * Refuse a class the app or an earlier extension loads, or inside an earlier extension's namespace.
	 *
	 * @param string $class
	 * @param string $source       The package, or "composer.json".
	 * @param string $slug
	 * @param array{owners: array<string, array{0: string, 1: ExtensionLibrary}>, class_owner: array<string, string>, namespaces: array<string, string>} $state
	 * @return void
	 * @throws ExtensionException
	 */
	private function assert_class_free( string $class, string $source, string $slug, array $state ) : void {
		if ( $this->core->has_class( $class ) ) {
			/* translators: 1: extension slug, 2: class name, 3: package name or composer.json */
			throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" declares the class %2$s (in %3$s), which the app already loads. Prefix the library into the extension\'s namespace.' ), $slug, $class, $source ) );
		}

		$lower = strtolower( $class );
		$owner = $state['class_owner'][ $lower ] ?? null;

		if ( null !== $owner && $owner !== $slug ) {
			/* translators: 1: extension slug, 2: class name, 3: package name or composer.json, 4: another extension's slug */
			throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" declares the class %2$s (in %3$s), which the extension "%4$s" already loads.' ), $slug, $class, $source, $owner ) );
		}

		foreach ( $state['namespaces'] as $namespace => $other ) {
			if ( $other !== $slug && str_starts_with( $lower, $namespace ) ) {
				/* translators: 1: extension slug, 2: class name, 3: package name or composer.json, 4: another extension's slug */
				throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" declares the class %2$s (in %3$s), inside the namespace of the extension "%4$s".' ), $slug, $class, $source, $other ) );
			}
		}
	}

	/*
	|----------
	| SCANNING
	|----------
	*/

	/**
	 * The classes an autoload section declares.
	 *
	 * @param string               $base     Absolute folder the paths are relative to.
	 * @param array<string, mixed> $autoload "psr-4", "psr-0", "classmap", "exclude-from-classmap".
	 * @param string               $slug
	 * @param bool                 $psr      Whether to read "psr-4" and "psr-0" (libraries) or only "classmap" (composer.json).
	 * @return array<string, string> Class => absolute file.
	 * @throws ExtensionException When a path is outside the folder, or a file cannot be read.
	 */
	private function scan( string $base, array $autoload, string $slug, bool $psr ) : array {
		$generator = new ClassMapGenerator();
		$excluded  = $this->exclusion_pattern( $base, (array) ( $autoload['exclude-from-classmap'] ?? [] ) );

		try {
			foreach ( $psr ? [ 'psr-4', 'psr-0' ] : [] as $type ) {
				foreach ( (array) ( $autoload[ $type ] ?? [] ) as $prefix => $dirs ) {
					foreach ( (array) $dirs as $dir ) {
						$path = $this->inside( $base, (string) $dir, $slug );

						if ( $this->fs->is_dir( $path ) ) {
							$generator->scanPaths( $path, $excluded, $type, (string) $prefix );
						}
					}
				}
			}

			foreach ( (array) ( $autoload['classmap'] ?? [] ) as $entry ) {
				$path = $this->inside( $base, (string) $entry, $slug );

				if ( $this->fs->exists( $path ) ) {
					$generator->scanPaths( $path, $excluded );
				}
			}
		} catch ( ExtensionException $e ) {
			throw $e;
		} catch ( Throwable $e ) {
			/* translators: 1: extension slug, 2: error message */
			throw new ExtensionException( sprintf( smliser__( 'The classes of the extension "%1$s" could not be read: %2$s' ), $slug, $e->getMessage() ), 0, $e );
		}

		return $generator->getClassMap()->getMap();
	}

	/**
	 * A regular expression of the "exclude-from-classmap" paths, as Composer builds it.
	 *
	 * @param string   $base
	 * @param string[] $paths Relative paths; "*" matches within a folder, "**" across folders.
	 * @return non-empty-string|null
	 */
	private function exclusion_pattern( string $base, array $paths ) : ?string {
		$real     = realpath( $base );
		$patterns = [];

		foreach ( $paths as $path ) {
			$path = trim( strtr( (string) $path, '\\', '/' ), '/' );

			if ( '' === $path ) {
				continue;
			}

			foreach ( array_unique( [ strtr( $base, '\\', '/' ), false === $real ? '' : strtr( $real, '\\', '/' ) ] ) as $root ) {
				if ( '' === $root ) {
					continue;
				}

				$pattern    = preg_quote( rtrim( $root, '/' ) . '/' . $path );
				$patterns[] = strtr( $pattern, [ '\\*\\*' => '.+?', '\\*' => '[^/]+?' ] );
			}
		}

		return [] === $patterns ? null : '{^(' . implode( '|', $patterns ) . ')}';
	}

	/**
	 * An absolute path inside a folder.
	 *
	 * @param string $base     Absolute folder.
	 * @param string $relative Path relative to it.
	 * @param string $slug
	 * @return string
	 * @throws ExtensionException When the path leaves the folder.
	 */
	private function inside( string $base, string $relative, string $slug ) : string {
		$base = ExtensionVendor::normalize_path( $base );
		$path = ExtensionVendor::normalize_path( $base . '/' . $relative );

		if ( $path !== $base && ! str_starts_with( $path, $base . '/' ) ) {
			/* translators: 1: extension slug, 2: a path */
			throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" points its class loading outside its folder: %2$s' ), $slug, $relative ) );
		}

		return $path;
	}

	/**
	 * An absolute path of a file to load, which must exist.
	 *
	 * @param string $base
	 * @param string $relative
	 * @param string $slug
	 * @return string
	 * @throws ExtensionException
	 */
	private function existing_file( string $base, string $relative, string $slug ) : string {
		$path = $this->inside( $base, $relative, $slug );

		if ( ! $this->fs->is_file( $path ) ) {
			/* translators: 1: extension slug, 2: a path */
			throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" asks to load the file %2$s, which does not exist.' ), $slug, $relative ) );
		}

		return $path;
	}

	/**
	 * The identifier Composer gives a file to load, so that it never loads twice.
	 *
	 * Composer's own autoload.php skips a file whose identifier is set in
	 * $GLOBALS['__composer_autoload_files']; Autoloader::require_files() sets it.
	 *
	 * @param string $package Package name ("__root__" for a composer.json without a name).
	 * @param string $file    The path as the package lists it.
	 * @return string
	 */
	public static function file_identifier( string $package, string $file ) : string {
		return hash( 'md5', $package . ':' . $file );
	}

	/**
	 * Libraries ordered so that each comes after the libraries it requires.
	 *
	 * @param array<string, ExtensionLibrary> $libraries
	 * @return ExtensionLibrary[]
	 */
	private function dependency_order( array $libraries ) : array {
		$ordered = [];
		$visited = [];

		$visit = function ( string $name ) use ( &$visit, &$ordered, &$visited, $libraries ) : void {
			if ( isset( $visited[ $name ] ) || ! isset( $libraries[ $name ] ) ) {
				return;
			}

			$visited[ $name ] = true;

			foreach ( array_keys( $libraries[ $name ]->requires ) as $required ) {
				$visit( $required );
			}

			$ordered[] = $libraries[ $name ];
		};

		foreach ( array_keys( $libraries ) as $name ) {
			$visit( $name );
		}

		return $ordered;
	}

	/*
	|---------
	| CACHING
	|---------
	*/

	/**
	 * What a class map of extensions depends on.
	 *
	 * The extensions in order, their versions, folders and Composer files
	 * (by time and size), and the app's libraries. It reads no file.
	 *
	 * @param Extension[] $extensions
	 * @return string
	 */
	public function fingerprint( array $extensions ) : string {
		$parts = [ $this->core->fingerprint() ];

		foreach ( $extensions as $extension ) {
			$parts[] = $extension->slug . '@' . $extension->version . ':' . $extension->path . ':' . $extension->namespace;

			foreach ( [ Extension::MANIFEST, 'composer.json', ExtensionVendor::VENDOR_DIR . '/composer/installed.json' ] as $file ) {
				$path    = $extension->path . '/' . $file;
				$parts[] = $file . '=' . (string) $this->fs->filemtime( $path ) . '/' . (string) $this->fs->filesize( $path );
			}
		}

		return hash( 'sha256', implode( "\n", $parts ) );
	}

	/**
	 * Cache a class map, and delete the ones it replaces.
	 *
	 * The cache is a speed-up: when it cannot be written, every request compiles again.
	 *
	 * @param string            $file
	 * @param ExtensionClassMap $map
	 * @return void
	 */
	private function write( string $file, ExtensionClassMap $map ) : void {
		if ( ! $this->fs->is_dir( $this->cache_dir ) && ! $this->fs->mkdir( $this->cache_dir, false, true ) ) {
			return;
		}

		$entries = $this->fs->list_dir( $this->cache_dir );

		foreach ( is_array( $entries ) ? $entries : [] as $entry ) {
			if ( ! $entry['is_dir'] && $entry['path'] !== $file && str_ends_with( $entry['path'], '.php' ) ) {
				$this->fs->delete( $entry['path'] );
			}
		}

		$code = "<?php\n// Compiled by SmartLicenseServer\\Environments\\Application\\Extensions\\ExtensionLibraries. Do not edit.\nreturn " . var_export( $map->to_array(), true ) . ";\n";
		$temp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';

		if ( $this->fs->put_contents( $temp, $code ) && ! $this->fs->rename( $temp, $file ) ) {
			$this->fs->delete( $temp );
		}
	}
}
