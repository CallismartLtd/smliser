<?php
/**
 * Module automatic updater class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Update
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Update;

use SmartLicenseServer\Environments\Application\Extensions\ExtensionInstaller;
use SmartLicenseServer\Environments\Application\Theming\ThemeInstaller;
use Throwable;

/**
 * Applies available updates for modules whose administrators opted in.
 */
final class ModuleAutoUpdater {

	public function __construct(
		private ThemeInstaller $themes,
		private ExtensionInstaller $extensions,
		private ModulePreferences $preferences
	) {}

	/**
	 * @return array{updated: int, skipped: int, errors: array<string, string>}
	 */
	public function run() : array {
		$updated = 0;
		$skipped = 0;
		$errors = [];

		if ( ! $this->preferences->has_automatic_updates() ) {
			return compact( 'updated', 'skipped', 'errors' );
		}

		foreach ( [
			'theme'     => $this->themes,
			'extension' => $this->extensions,
		] as $kind => $installer ) {
			foreach ( $installer->check_updates() as $slug => $update ) {
				if ( ! $update['update'] || ! $this->preferences->automatic_updates( $kind, (string) $slug ) ) {
					continue;
				}

				try {
					$license = $this->preferences->license( $kind, (string) $slug );

					if ( $update['paid'] && null === $license ) {
						++$skipped;
						continue;
					}

					if ( $update['marketplace'] ) {
						$result = $installer->update( (string) $slug, null, $license );
					} else {
						$result = $installer->install_from_marketplace( (string) $slug, null, $license );
					}

					if ( null !== $result ) {
						++$updated;
					}
				} catch ( Throwable $error ) {
					$errors[ $kind . ':' . $slug ] = $error->getMessage();
				}
			}
		}

		return compact( 'updated', 'skipped', 'errors' );
	}
}
