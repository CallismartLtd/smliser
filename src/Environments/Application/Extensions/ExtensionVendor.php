<?php
/**
 * Extension vendor class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use SmartLicenseServer\FileSystem\FileSystem;

/**
 * What an extension asks the class loader for: the libraries in its vendor/
 * folder and the "require" and "autoload" of its composer.json.
 *
 * An extension builds vendor/ with Composer as usual but never loads
 * vendor/autoload.php: the app reads the files Composer writes and decides
 * which copy of each library loads (see ExtensionLibraries). Read from:
 *
 *  - composer.json (optional): "require" (the versions the extension
 *    accepts) and "autoload" ("psr-4", "classmap" and "files"; relative to
 *    the extension folder).
 *  - vendor/composer/installed.json: every package in vendor/, its version,
 *    its own requirements and its autoload rules. Packages Composer lists
 *    as development packages are left out.
 *
 * Never loads any of the extension's PHP.
 */
final class ExtensionVendor {

	/**
	 * The vendor folder, relative to the extension folder.
	 */
	public const VENDOR_DIR = 'vendor';

	/**
	 * Constructor.
	 *
	 * @param string                        $slug          The extension slug.
	 * @param string                        $path          Absolute path of the extension folder.
	 * @param array<string, ExtensionLibrary> $libraries   Packages in vendor/, by name.
	 * @param array<string, string>         $root_requires What composer.json requires: package => constraint.
	 * @param array<string, mixed>          $root_autoload The "autoload" of composer.json.
	 * @param string                        $root_name     The "name" of composer.json; "__root__" without one, as Composer names it.
	 */
	public function __construct(
		public readonly string $slug,
		public readonly string $path,
		public readonly array $libraries,
		public readonly array $root_requires,
		public readonly array $root_autoload,
		public readonly string $root_name = '__root__'
	) {}

	/**
	 * Read an extension's composer.json and vendor/composer/installed.json.
	 *
	 * @param FileSystem $fs
	 * @param Extension  $extension
	 * @return self
	 * @throws ExtensionException When a file is not valid JSON, or vendor/ was not built by Composer.
	 */
	public static function of( FileSystem $fs, Extension $extension ) : self {
		$path     = $extension->path;
		$composer = self::read_json( $fs, $path . '/composer.json', $extension->slug );
		$vendor   = $path . '/' . self::VENDOR_DIR;
		$installed = null;

		if ( $fs->is_dir( $vendor ) ) {
			$installed = self::read_json( $fs, $vendor . '/composer/installed.json', $extension->slug );

			if ( null === $installed && $fs->is_file( $vendor . '/autoload.php' ) ) {
				throw new ExtensionException( sprintf( smliser__( 'The extension "%s" has a vendor folder without vendor/composer/installed.json. Build it with Composer 2.' ), $extension->slug ) );
			}
		}

		return new self(
			$extension->slug,
			$path,
			null === $installed ? [] : self::libraries( $installed, $vendor ),
			self::package_map( $composer['require'] ?? [] ),
			is_array( $composer['autoload'] ?? null ) ? $composer['autoload'] : [],
			is_string( $composer['name'] ?? null ) && '' !== $composer['name'] ? $composer['name'] : '__root__'
		);
	}

	/**
	 * Whether the extension asks for nothing beyond its own namespace.
	 *
	 * @return bool
	 */
	public function is_empty() : bool {
		return [] === $this->libraries && [] === $this->root_autoload;
	}

	/**
	 * The packages of an installed.json, without development packages.
	 *
	 * @param array<mixed> $installed The decoded installed.json (Composer 2, or Composer 1's plain list).
	 * @param string       $vendor    Absolute path of the vendor folder.
	 * @return array<string, ExtensionLibrary>
	 */
	private static function libraries( array $installed, string $vendor ) : array {
		$packages  = array_is_list( $installed ) ? $installed : ( $installed['packages'] ?? [] );
		$dev       = is_array( $installed['dev-package-names'] ?? null ) ? $installed['dev-package-names'] : [];
		$libraries = [];

		foreach ( is_array( $packages ) ? $packages : [] as $package ) {
			if ( ! is_array( $package ) || ! is_string( $package['name'] ?? null ) || ! ExtensionLibrary::is_package_name( $package['name'] ) ) {
				continue;
			}

			$name = strtolower( $package['name'] );

			if ( in_array( $name, $dev, true ) ) {
				continue;
			}

			$install_path = is_string( $package['install-path'] ?? null )
				? $vendor . '/composer/' . $package['install-path']
				: $vendor . '/' . $name;

			$version = is_string( $package['version'] ?? null ) ? $package['version'] : '';

			$libraries[ $name ] = new ExtensionLibrary(
				name: $name,
				version: $version,
				normalized: is_string( $package['version_normalized'] ?? null ) ? $package['version_normalized'] : $version,
				path: self::normalize_path( $install_path ),
				autoload: is_array( $package['autoload'] ?? null ) ? $package['autoload'] : [],
				requires: self::package_map( $package['require'] ?? [] )
			);
		}

		ksort( $libraries );

		return $libraries;
	}

	/**
	 * Requirements on packages, without platform requirements (php, ext-*, lib-*, composer-*).
	 *
	 * @param mixed $require
	 * @return array<string, string> Lowercase package name => constraint.
	 */
	private static function package_map( mixed $require ) : array {
		$map = [];

		foreach ( is_array( $require ) ? $require : [] as $name => $constraint ) {
			if ( is_string( $name ) && is_string( $constraint ) && ExtensionLibrary::is_package_name( $name ) ) {
				$map[ strtolower( $name ) ] = $constraint;
			}
		}

		return $map;
	}

	/**
	 * Decode a JSON file.
	 *
	 * @param FileSystem $fs
	 * @param string     $file
	 * @param string     $slug
	 * @return array<mixed>|null Null when the file does not exist.
	 * @throws ExtensionException When it is not valid JSON.
	 */
	private static function read_json( FileSystem $fs, string $file, string $slug ) : ?array {
		if ( ! $fs->is_file( $file ) ) {
			return null;
		}

		$json = $fs->get_contents( $file );
		$data = false === $json ? null : json_decode( $json, true );

		if ( ! is_array( $data ) ) {
			throw new ExtensionException( sprintf( smliser__( 'The %s of the extension "%s" is not valid JSON.' ), basename( $file ), $slug ) );
		}

		return $data;
	}

	/**
	 * Resolve "." and ".." in a path without touching the disk.
	 *
	 * @param string $path
	 * @return string
	 */
	public static function normalize_path( string $path ) : string {
		$path     = str_replace( '\\', '/', $path );
		$absolute = str_starts_with( $path, '/' );
		$parts    = [];

		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}

			if ( '..' === $part ) {
				array_pop( $parts );
				continue;
			}

			$parts[] = $part;
		}

		$prefix = $absolute ? '/' : '';

		// Keep a Windows drive letter as it was.
		if ( ! $absolute && isset( $parts[0] ) && 1 === preg_match( '/^[A-Za-z]:$/', $parts[0] ) ) {
			return implode( '/', $parts );
		}

		return $prefix . implode( '/', $parts );
	}
}
