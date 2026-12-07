<?php
/**
 * Extension library class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

/**
 * One Composer package an extension ships in its vendor/ folder, as
 * vendor/composer/installed.json describes it.
 */
final class ExtensionLibrary {

	/**
	 * Constructor.
	 *
	 * @param string                $name       Package name, e.g. "guzzlehttp/guzzle".
	 * @param string                $version    The version as written, e.g. "7.9.2" or "v7.9.2".
	 * @param string                $normalized The normalized version, e.g. "7.9.2.0".
	 * @param string                $path       Absolute path of the package folder.
	 * @param array<string, mixed>  $autoload   The package's "autoload" rules.
	 * @param array<string, string> $requires   Packages it needs (platform packages left out) => version constraint.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $version,
		public readonly string $normalized,
		public readonly string $path,
		public readonly array $autoload,
		public readonly array $requires
	) {}

	/**
	 * Whether a requirement names a package (not PHP, an extension or a library of the platform).
	 *
	 * @param string $name
	 * @return bool
	 */
	public static function is_package_name( string $name ) : bool {
		return str_contains( $name, '/' );
	}
}
