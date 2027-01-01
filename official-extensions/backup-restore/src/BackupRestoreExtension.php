<?php
/**
 * Backup / Restore extension entry class file.
 *
 * @package Callismart\BackupRestore
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore;

use Callismart\BackupRestore\Admin\BackupActions;
use Callismart\BackupRestore\Admin\BackupPage;
use Callismart\BackupRestore\Console\BackupCommand;
use Callismart\BackupRestore\Job\CreateBackupJob;
use Callismart\BackupRestore\Maintenance\RestoreStatusHandler;
use Callismart\DBPrism\Database as DBPrismDatabase;
use SmartLicenseServer\Admin\AdminAreas;
use SmartLicenseServer\Admin\AdminDashboardRegistry;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Router;
use SmartLicenseServer\Environments\Application\Boot\OperationState;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceHandlers;
use SmartLicenseServer\Environments\Application\Middlewares\AdminAccessMiddleware;
use SmartLicenseServer\Environments\Application\Middlewares\CSRFMiddleware;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Permission\Capability;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Templates\TemplateLocator;

/**
 * Backup / Restore extension entry point.
 *
 * register() binds services; boot() registers admin pages, actions, routes,
 * schedules, the maintenance status handler and the console command.
 *
 * The manifest opts in with "maintenance": true so the extension loads during
 * Maintenance mode and can serve a restore status endpoint while the site is
 * otherwise unavailable.
 */
final class BackupRestoreExtension implements ExtensionInterface {

	public const DOMAIN = 'backups';
	public const CAPABILITY = 'backups.manage';
	public const PAGE = 'backups';

	public function register( Container $container ) : void {
		Capability::register(
			self::DOMAIN,
			self::CAPABILITY,
			smliser__( 'Manage backups and restores' )
		);

		AdminAreas::register_page( self::PAGE, self::CAPABILITY );
		AdminAreas::register_actions(
			[
				'backups/create',
				'backups/list',
				'backups/download',
				'backups/restore',
				'backups/verify',
				'backups/storage',
				'backups/schedule',
				'backups/delete',
			],
			self::CAPABILITY
		);

		$fs       = $container->get( FileSystem::class );
		$settings = $container->get( Settings::class );
		$root     = \SMLISER_ROOT;
		$control  = \SMLISER_CONTROL_DIR;
		$storage  = \SMLISER_STORAGE_DIR;

		$container->singleton(
			Encryption::class,
			fn () : Encryption => new Encryption( $control )
		);

		$container->singleton(
			Archive::class,
			fn () : Archive => new Archive( $fs, $root, $control )
		);

		$container->singleton(
			StorageRegistry::class,
			fn () : StorageRegistry => new StorageRegistry( $settings, $fs, $root )
		);

		// BackupManager: wire database-dependent components when available.
		$hasDatabase = $container->has( DBPrismDatabase::class );

		$container->singleton(
			BackupManager::class,
			function ( Container $c ) use ( $fs, $settings, $root, $control, $storage, $hasDatabase ) : BackupManager {
				$bm = new BackupManager( $fs, $settings, $root, $control, $storage );

				if ( $hasDatabase && $c->has( DBPrismDatabase::class ) ) {
					$dbPrefix = $settings->get( 'db_table_prefix', '' );
					$dbBackup = new DatabaseBackup( $c->get( DBPrismDatabase::class ), $dbPrefix );
					$bm->setDatabaseBackup( $dbBackup );
				}

				$bm->setArchive( $c->get( Archive::class ) );
				$bm->setEncryption( $c->get( Encryption::class ) );
				$bm->setStorageRegistry( $c->get( StorageRegistry::class ) );

				if ( $c->has( OperationState::class ) ) {
					$bm->setOperationState( $c->get( OperationState::class ) );
				}

				return $bm;
			}
		);

		// Register the local storage provider (already registered by StorageRegistry constructor).
	}

	public function boot( Container $container ) : void {
		if ( \is_cli() ) {
			\SmartLicenseServer\Console\CommandRegistry::instance()->add( BackupCommand::class );
			return;
		}

		$guard = $container->get( Guard::class );

		if ( null === $guard->get_principal() ) {
			// Maintenance mode: register the restore status handler only.
			if ( $container->has( MaintenanceHandlers::class ) ) {
				$container->get( MaintenanceHandlers::class )->add( new RestoreStatusHandler(
					$container->get( BackupManager::class ),
					\SMLISER_CONTROL_DIR
				) );
			}
			return;
		}

		$this->registerAdminPage( $container );
		$this->registerRoutes( $container );
		$this->registerSchedules( $container );
	}

	/**
	 * Register the admin menu page.
	 */
	private function registerAdminPage( Container $container ) : void {
		$admin = $container->get( AdminDashboardRegistry::class );
		$admin->register( self::PAGE, [
			'title'      => smliser__( 'Backups' ),
			'slug'       => self::PAGE,
			'handler'    => new BackupPage( $container->get( TemplateLocator::class ) ),
			'icon'       => 'ti ti-hard-drive',
			'visibility' => static fn() : bool => null !== $container->get( Guard::class )->get_principal(),
		], 100 );
	}

	/**
	 * Register JSON API routes under admin/json/backups-*.
	 */
	private function registerRoutes( Container $container ) : void {
		$router = $container->get( Router::class );

		$actions = [
			'backups/create'     => [ BackupActions::class, 'handleCreate' ],
			'backups/list'       => [ BackupActions::class, 'handleList' ],
			'backups/download'   => [ BackupActions::class, 'handleDownload' ],
			'backups/restore'    => [ BackupActions::class, 'handleRestore' ],
			'backups/verify'     => [ BackupActions::class, 'handleVerify' ],
			'backups/storage'    => [ BackupActions::class, 'handleStorage' ],
			'backups/schedule'   => [ BackupActions::class, 'handleSchedule' ],
			'backups/delete'     => [ BackupActions::class, 'handleDelete' ],
		];

		foreach ( $actions as $pattern => $handler ) {
			$router->post(
				pattern: $pattern,
				handler: $handler,
				middleware: [ AdminAccessMiddleware::class, CSRFMiddleware::class ]
			);
		}
	}

	/**
	 * Register scheduled backup tasks.
	 */
	private function registerSchedules( Container $container ) : void {
		$registry = $container->get( \Callismart\Background\Schedule\ScheduleRegistry::class );

		$registry->add( static function ( \Callismart\Background\Schedule\Scheduler $scheduler ) : void {
			$scheduler->dispatch( CreateBackupJob::class )->daily_at( '03:00' );
		} );
	}
}
