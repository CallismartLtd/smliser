<?php
/**
 * Composer core libraries class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use SmartLicenseServer\Autoloader;
use SmartLicenseServer\FileSystem\FileSystem;
use Throwable;

/**
 * The app's libraries, read from its own Composer installation.
 */
final class ComposerCoreLibraries implements CoreLibraries {

	/**
	 * Package versions the app ships, lowercase name => normalized versions.
	 *
	 * @var array<string, string[]>|null
	 */
	private ?array $versions = null;

	/**
	 * Constructor.
	 *
	 * @param FileSystem       $fs     Filesystem API.
	 * @param ClassLoader|null $loader The app's class loader; Autoloader's when null.
	 */
	public function __construct( private FileSystem $fs, private ?ClassLoader $loader = null ) {}

	/**
	 * {@inheritdoc}
	 */
	public function version( string $name ) : ?string {
		$name = strtolower( $name );

		if ( ! isset( $this->versions()[ $name ] ) ) {
			return null;
		}

		$pretty = InstalledVersions::getPrettyVersion( $name );

		return is_string( $pretty ) ? $pretty : $this->versions()[ $name ][0];
	}

	/**
	 * {@inheritdoc}
	 */
	public function satisfies( string $name, string $constraint ) : bool {
		$name = strtolower( $name );

		if ( ! isset( $this->versions()[ $name ] ) ) {
			return false;
		}

		try {
			$parsed = ( new VersionParser() )->parseConstraints( $constraint );

			foreach ( $this->versions()[ $name ] as $version ) {
				if ( '*' === $version || $parsed->matches( ( new VersionParser() )->parseConstraints( '==' . $version ) ) ) {
					return true;
				}
			}
		} catch ( Throwable ) {
			return false;
		}

		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function has_class( string $class ) : bool {
		$loader = $this->loader();
		$file   = null === $loader ? false : $loader->findFile( $class );

		return false !== $file && ! $this->added_at_runtime( $file );
	}

	/**
	 * {@inheritdoc}
	 */
	public function overlapping_namespace( string $prefix ) : ?string {
		$loader = $this->loader();

		if ( null === $loader ) {
			return null;
		}

		$lower = strtolower( $prefix );

		$runtime_namespaces = Autoloader::runtime_namespaces();
		$runtime_classes    = Autoloader::runtime_classes();

		foreach ( $loader->getPrefixesPsr4() as $namespace => $dirs ) {
			$other = strtolower( $namespace );

			if ( ! str_starts_with( $lower, $other ) && ! str_starts_with( $other, $lower ) ) {
				continue;
			}

			// A namespace an extension added in this process is not the app's.
			if ( [] === array_diff( array_map( static fn ( string $dir ) : string => rtrim( $dir, '/\\' ), $dirs ), $runtime_namespaces[ $namespace ] ?? [] ) ) {
				continue;
			}

			return $namespace;
		}

		foreach ( $loader->getClassMap() as $class => $file ) {
			if ( str_starts_with( strtolower( $class ), $lower ) && ( $runtime_classes[ $class ] ?? null ) !== $file ) {
				return substr( $class, 0, strlen( $prefix ) );
			}
		}

		return null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function fingerprint() : string {
		$vendor = $this->vendor_dir();
		$file   = null === $vendor ? '' : $vendor . '/composer/installed.php';
		$stamp  = '' !== $file && $this->fs->is_file( $file ) ? (string) $this->fs->filemtime( $file ) . ':' . (string) $this->fs->filesize( $file ) : '';

		return $file . '|' . $stamp;
	}

	/**
	 * The app's class loader.
	 *
	 * @return ClassLoader|null
	 */
	private function loader() : ?ClassLoader {
		return $this->loader ?? Autoloader::composer();
	}

	/**
	 * Whether a class file comes from what extensions added in this process
	 * (their class map or namespaces), not from the app.
	 *
	 * Installing, updating and enabling an extension run after the enabled
	 * extensions loaded, so the app's class loader holds their classes too.
	 *
	 * @param string $file
	 * @return bool
	 */
	private function added_at_runtime( string $file ) : bool {
		if ( in_array( $file, Autoloader::runtime_classes(), true ) ) {
			return true;
		}

		$file = ExtensionVendor::normalize_path( $file );

		foreach ( Autoloader::runtime_namespaces() as $dirs ) {
			foreach ( $dirs as $dir ) {
				if ( str_starts_with( $file, ExtensionVendor::normalize_path( $dir ) . '/' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The vendor folder of the app's class loader.
	 *
	 * @return string|null
	 */
	private function vendor_dir() : ?string {
		$loader = $this->loader();

		if ( null === $loader ) {
			return null;
		}

		$vendor = array_search( $loader, ClassLoader::getRegisteredLoaders(), true );

		return is_string( $vendor ) ? $vendor : null;
	}

	/**
	 * Every package the app ships, replaced and provided ones included, without development packages.
	 *
	 * @return array<string, string[]> Lowercase name => normalized versions ("*" when any version).
	 */
	private function versions() : array {
		if ( null !== $this->versions ) {
			return $this->versions;
		}

		$this->versions = [];
		$vendor         = $this->vendor_dir();

		foreach ( InstalledVersions::getAllRawData() as $data ) {
			// Only the app's own installation; never another vendor folder that registered itself.
			if ( null !== $vendor && isset( $data['root']['install_path'] ) && ! $this->same_installation( (string) $data['root']['install_path'], $vendor ) ) {
				continue;
			}

			foreach ( $data['versions'] ?? [] as $name => $info ) {
				if ( ! empty( $info['dev_requirement'] ) ) {
					continue;
				}

				$name     = strtolower( (string) $name );
				$versions = [];

				if ( isset( $info['version'] ) && is_string( $info['version'] ) ) {
					$versions[] = $info['version'];
				}

				foreach ( [ 'replaced', 'provided' ] as $key ) {
					foreach ( (array) ( $info[ $key ] ?? [] ) as $version ) {
						$versions[] = is_string( $version ) && '' !== $version ? $this->normalize( $version ) : '*';
					}
				}

				if ( [] !== $versions ) {
					$this->versions[ $name ] = array_merge( $this->versions[ $name ] ?? [], $versions );
				}
			}
		}

		return $this->versions;
	}

	/**
	 * Whether a root install path belongs to a vendor folder.
	 *
	 * @param string $root_path   The root package's install path (the project folder, maybe with "..").
	 * @param string $vendor_dir  A vendor folder.
	 * @return bool
	 */
	private function same_installation( string $root_path, string $vendor_dir ) : bool {
		$root   = realpath( $root_path );
		$parent = realpath( dirname( $vendor_dir ) );

		return false === $root || false === $parent || $root === $parent;
	}

	/**
	 * Normalize a version, or a constraint such as "self.version", as best as possible.
	 *
	 * @param string $version
	 * @return string The normalized version, or "*" when it is not a plain version.
	 */
	private function normalize( string $version ) : string {
		try {
			return ( new VersionParser() )->normalize( $version );
		} catch ( Throwable ) {
			return '*';
		}
	}
}
