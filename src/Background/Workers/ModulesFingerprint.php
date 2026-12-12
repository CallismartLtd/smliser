<?php
/**
 * Modules fingerprint class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Workers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Workers;

use SmartLicenseServer\Environments\Application\Extensions\Extension;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\Environments\Application\Modules\ModuleInstaller;
use SmartLicenseServer\Environments\Application\Theming\Theme;
use SmartLicenseServer\Environments\Application\Theming\ThemeManager;
use SmartLicenseServer\FileSystem\FileSystem;

/**
 * A short hash of the module code a process runs: the enabled extensions
 * and the active theme (with its parent), each by its manifest and package
 * record.
 *
 * It changes when an extension is enabled, disabled, installed over or
 * removed, and when a theme is activated or replaced: the installer writes
 * a new package record (with its install time) on every install, so even
 * reinstalling the same version changes it. Installing an extension
 * without enabling it changes nothing, since it does not run.
 *
 * Read from disk on every call, never from the managers' caches: a
 * long-running process compares the value it started with
 * (CodeChangeDetector).
 */
final class ModulesFingerprint {

	/**
	 * Constructor.
	 *
	 * @param FileSystem       $fs         Filesystem API.
	 * @param ExtensionManager $extensions Where extensions live and which are enabled.
	 * @param ThemeManager     $themes     Where themes live and which is active.
	 */
	public function __construct(
		private FileSystem $fs,
		private ExtensionManager $extensions,
		private ThemeManager $themes
	) {}

	/**
	 * The fingerprint of the module code on disk now.
	 *
	 * Reads a few small files per enabled extension; cheap enough to call
	 * every second.
	 *
	 * @return string
	 */
	public function compute() : string {
		clearstatcache();

		$parts = [];

		foreach ( $this->extensions->enabled_slugs() as $slug ) {
			$parts[ 'extension:' . $slug ] = $this->module_files( $this->extensions->installed_dir() . '/' . $slug, Extension::MANIFEST );
		}

		$theme = $this->themes->active_slug();

		for ( $depth = 0; '' !== $theme && $depth < 2; $depth++ ) {
			$files                       = $this->module_files( $this->themes->installed_dir() . '/' . $theme, Theme::MANIFEST );
			$parts[ 'theme:' . $theme ] = $files;
			$manifest                    = json_decode( (string) ( $files[0] ?? '' ), true );
			$theme                       = is_array( $manifest ) && is_string( $manifest['parent'] ?? null ) ? $manifest['parent'] : '';
		}

		return hash( 'sha256', (string) json_encode( $parts ) );
	}

	/**
	 * A module's manifest and package record, as on disk ("" when missing).
	 *
	 * @param string $dir      The module's folder.
	 * @param string $manifest The manifest file name.
	 * @return array{0: string, 1: string}
	 */
	private function module_files( string $dir, string $manifest ) : array {
		return [ $this->read( $dir . '/' . $manifest ), $this->read( $dir . '/' . ModuleInstaller::PACKAGE_RECORD ) ];
	}

	/**
	 * A file's contents, or "" when it is missing or unreadable.
	 *
	 * @param string $file
	 * @return string
	 */
	private function read( string $file ) : string {
		if ( ! $this->fs->is_file( $file ) ) {
			return '';
		}

		$contents = $this->fs->get_contents( $file );

		return false === $contents ? '' : (string) $contents;
	}
}
