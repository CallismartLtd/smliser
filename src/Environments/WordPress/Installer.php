<?php
/**
 * Installation management class file
 * Handles plugin activation actions.
 *
 * @author Callistus Nwachukwu
 * @package Smliser\classes
 * @since 0.2.0
 */
namespace SmartLicenseServer\Environments\WordPress;

use SmartLicenseServer\Cache\Cache;
use SmartLicenseServer\Environments\Application\Installation\AppInstaller;
use SmartLicenseServer\Exceptions\Exception;

/**
 * Installs and upgrades the plugin's directories, tables and default roles.
 *
 * The steps are the standalone installer's (AppInstaller): the required
 * directories, the tables (with the migration ledger) and the default
 * roles. Upgrades run the registered migrations (MigrationRegistry). Each
 * step leaves what exists alone, so running it again is safe.
 */
class Installer {

	/**
	 * @param AppInstaller    $installer The standalone installer, for its steps.
	 * @param IdentityService $identity  Federates the WordPress administrator.
	 * @param Cache           $cache     Cleared after an upgrade.
	 */
	public function __construct(
		protected AppInstaller $installer,
		protected IdentityService $identity,
		protected Cache $cache
	) {}

	/**
	 * Install the plugin. Hooked to the plugin's activation.
	 *
	 * @return Exception|true
	 */
	public function install() : Exception|true {
		wp_installing( true );
		$errors = new Exception();

		$this->installer->create_required_directories(
			null,
			function ( string $type, string $dir, string $message ) use ( $errors ) : void {
				if ( 'Exists' !== $message ) {
					$errors->add( 'directory_error', sprintf( '%s (%s): %s', $type, $dir, $message ) );
				}
			}
		);

		try {
			$this->installer->create_tables(
				null,
				function ( string $table, string $message ) use ( $errors ) : void {
					if ( 'Exists' !== $message ) {
						$errors->add( 'unable_to_create_table', sprintf( '%s: %s', $table, $message ) );
					}
				}
			);

			$this->installer->install_default_roles();
		} catch ( \Throwable $e ) {
			$errors->add( 'installation_error', $e->getMessage() );
		}

		wp_installing( false );

		$this->identity->auto_provision();

		return $errors->has_errors() ? $errors : true;
	}

	/**
	 * Run the database migrations not applied yet.
	 *
	 * @return Exception|true
	 */
	public function db_migrate() : Exception|true {
		try {
			$this->installer->migrator()->migrate();
		} catch ( \Throwable $e ) {
			return new Exception( 'migration_error', $e->getMessage() );
		}

		try {
			$this->cache->clear();
		} catch ( \Throwable ) {
			// A stale cache expires on its own.
		}

		return true;
	}
}
