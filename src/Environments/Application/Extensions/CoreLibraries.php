<?php
/**
 * Core libraries interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

/**
 * The libraries and classes the app itself loads, which extensions share and
 * can never replace.
 */
interface CoreLibraries {

	/**
	 * The version of a package the app ships (not a development package).
	 *
	 * A package the app replaces or provides counts as shipped.
	 *
	 * @param string $name Package name, e.g. "psr/log".
	 * @return string|null The version, or null when the app does not ship it.
	 */
	public function version( string $name ) : ?string;

	/**
	 * Whether the package the app ships satisfies a version constraint.
	 *
	 * @param string $name       Package name.
	 * @param string $constraint Composer constraint, e.g. "^3.0".
	 * @return bool False also when the constraint cannot be parsed.
	 */
	public function satisfies( string $name, string $constraint ) : bool;

	/**
	 * Whether the app's class loader finds a class.
	 *
	 * @param string $class Fully qualified class, interface, trait or enum name.
	 * @return bool
	 */
	public function has_class( string $class ) : bool;

	/**
	 * Whether a namespace overlaps one the app's classes use.
	 *
	 * @param string $prefix Namespace prefix, ending with a backslash.
	 * @return string|null A namespace of the app that overlaps it, or null.
	 */
	public function overlapping_namespace( string $prefix ) : ?string;

	/**
	 * Changes whenever the app's libraries change (an app update).
	 *
	 * @return string
	 */
	public function fingerprint() : string;
}
