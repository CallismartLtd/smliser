<?php
/**
 * Extension bootstrapper class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer
 * @since 0.2.0
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Boot;

use Composer\Autoload\ClassLoader;
use SmartLicenseServer\Autoloader;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Extensions\Extension;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionException;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInterface;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionLibraries;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionVendor;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * Class ExtensionBootstrapper
 *
 * Registers and boots the enabled extensions through the same two phases as
 * every other bootstrapper.
 *
 *  - register(): resolves the enabled extensions (ExtensionManager::resolve()),
 *    makes their libraries loadable (the class map ExtensionLibraries
 *    compiles, added to Composer's class loader, and their files) and their
 *    classes (Autoloader::add_namespace()), builds each entry class through
 *    the container and calls its register(), in dependency order.
 *
 * The app's class loader is the only one: an extension that registers a
 * class loader of its own (e.g. by loading its vendor/autoload.php) has it
 * removed and is left out.
 *  - boot(): calls each registered extension's boot(), in the same order.
 *
 * Added to BootManager after the context bootstrapper (CLI, Web, Cron), so
 * extensions boot after the core routes, registries and theme services
 * exist.
 *
 * Eligible in BootMode::Normal, and in BootMode::Maintenance for the
 * extensions whose manifest opts in with "maintenance": true (for example
 * a backup and restore extension that must keep working while the site is
 * quiet). Never eligible while the app is being installed. Extensions that
 * did not opt in never load during maintenance, when the schema may be
 * mid-upgrade.
 *
 * An extension that throws, or whose dependency failed, is left out for the
 * request and logged; the rest still load. Missing extensions are removed
 * from the enabled list by ExtensionManager.
 *
 * @package SmartLicenseServer\Environments\Application\Boot
 * @since 0.2.0
 */
final class ExtensionBootstrapper implements BootstrapperInterface {

	/**
	 * Extensions whose register() ran, by slug, in load order.
	 *
	 * @var array<string, Extension>
	 */
	private array $extensions = [];

	/**
	 * Entry instances of the extensions whose register() ran, by slug.
	 *
	 * @var array<string, ExtensionInterface>
	 */
	private array $instances = [];

	/**
	 * Slugs of the extensions that failed or were left out, by slug.
	 *
	 * @var array<string, true>
	 */
	private array $failed = [];

	/**
	 * Class constructor.
	 *
	 * @param BootModeResolver $resolver The request's boot mode resolver.
	 */
	public function __construct(
		private readonly BootModeResolver $resolver,
		private readonly ?Settings $settings = null
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function isEligible() : bool {
		return in_array( $this->resolver->resolve(), [ BootMode::Normal, BootMode::Maintenance ], true );
	}

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ) : void {
		$manager  = $container->get( ExtensionManager::class );
		$resolved = BootMode::Maintenance === $this->resolver->resolve()
			? $manager->resolve_for_maintenance()
			: $manager->resolve();

		foreach ( $resolved['skipped'] as $slug => $reason ) {
			$this->failed[ $slug ] = true;

			\smliser_log_error( sprintf( '[Extension] Left out "%s": %s', $slug, $reason ) );
		}

		$this->load_libraries( $manager->libraries(), $resolved['load'] );

		foreach ( $resolved['load'] as $extension ) {
			$blocker = $this->failed_dependency( $extension );

			if ( null !== $blocker ) {
				$this->failed[ $extension->slug ] = true;

				\smliser_log_error( sprintf( '[Extension] Left out "%s": its dependency "%s" failed.', $extension->slug, $blocker ) );
				continue;
			}

			$loaders = $this->class_loaders();

			try {
				Autoloader::add_namespace( $extension->namespace, $extension->source_dir() );

				$instance = $container->get( $extension->entry );

				if ( ! $instance instanceof ExtensionInterface ) {
					throw new ExtensionException( sprintf( smliser__( 'The entry class "%s" of the extension "%s" does not implement %s.' ), $extension->entry, $extension->slug, ExtensionInterface::class ) );
				}

				$instance->register( $container );
				$this->refuse_new_class_loaders( $loaders, $extension );

				$this->extensions[ $extension->slug ] = $extension;
				$this->instances[ $extension->slug ]  = $instance;
			} catch ( \Throwable $e ) {
				$this->failed[ $extension->slug ] = true;
				$this->remove_new_class_loaders( $loaders );

				if ( $this->is_development() ) {
					throw $e;
				}

				\smliser_log_error( sprintf( '[Extension] "%s" failed to register: %s', $extension->slug, $e->getMessage() ) );
			}
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ) : void {
		foreach ( $this->instances as $slug => $instance ) {
			$blocker = $this->failed_dependency( $this->extensions[ $slug ] );

			if ( null !== $blocker ) {
				$this->failed[ $slug ] = true;

				\smliser_log_error( sprintf( '[Extension] Not booting "%s": its dependency "%s" failed.', $slug, $blocker ) );
				continue;
			}

			$loaders = $this->class_loaders();

			try {
				$instance->boot( $container );
				$this->refuse_new_class_loaders( $loaders, $this->extensions[ $slug ] );
			} catch ( \Throwable $e ) {
				$this->failed[ $slug ] = true;
				$this->remove_new_class_loaders( $loaders );

				if ( $this->is_development() ) {
					throw $e;
				}

				\smliser_log_error( sprintf( '[Extension] "%s" failed to boot: %s', $slug, $e->getMessage() ) );
			}
		}
	}

	/**
	 * Make the enabled extensions' libraries loadable, and leave out the extensions whose libraries cannot load.
	 *
	 * @param ExtensionLibraries|null $libraries
	 * @param Extension[]             $extensions In load order.
	 * @return void
	 */
	private function load_libraries( ?ExtensionLibraries $libraries, array $extensions ) : void {
		if ( null === $libraries || [] === $extensions ) {
			return;
		}

		try {
			$map = $libraries->map( $extensions );
		} catch ( \Throwable $e ) {
			if ( $this->is_development() ) {
				throw $e;
			}

			\smliser_log_error( sprintf( '[Extension] The extensions\' libraries could not be resolved: %s', $e->getMessage() ) );
			return;
		}

		foreach ( $map->rejected as $slug => $reason ) {
			$this->failed[ $slug ] = true;

			\smliser_log_error( sprintf( '[Extension] Left out "%s": %s', $slug, $reason ) );
		}

		try {
			Autoloader::add_class_map( $map->classes );

			foreach ( $map->namespaces as $prefix => $dirs ) {
				foreach ( $dirs as $dir ) {
					Autoloader::add_namespace( $prefix, $dir );
				}
			}

			Autoloader::require_files( $map->files );
		} catch ( \Throwable $e ) {
			if ( $this->is_development() ) {
				throw $e;
			}

			\smliser_log_error( sprintf( '[Extension] The extensions\' libraries could not be loaded: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Whether module failures should be surfaced to the developer.
	 *
	 * @return bool
	 */
	private function is_development() : bool {
		return null !== $this->settings
			&& 'development' === $this->settings->get( Settings::ENVIRONMENT_MODE, 'production' );
	}

	/**
	 * The class loaders registered now.
	 *
	 * @return array<int, callable>
	 */
	private function class_loaders() : array {
		return spl_autoload_functions();
	}

	/**
	 * Refuse class loaders an extension registered: the app loads every class.
	 *
	 * Composer's class loader of the extension's own vendor folder (an
	 * extension written before the app loaded libraries, which still loads
	 * its vendor/autoload.php) is removed with a notice, and the extension
	 * keeps working: the app already loads the same libraries. Any other
	 * class loader is removed and the extension is refused.
	 *
	 * @param array<int, callable> $before    The class loaders before the extension ran.
	 * @param Extension            $extension
	 * @return void
	 * @throws ExtensionException When it registered another class loader (after removing it).
	 */
	private function refuse_new_class_loaders( array $before, Extension $extension ) : void {
		$own   = 0;
		$other = 0;
		$root  = $this->real_path( $extension->path );

		foreach ( $this->remove_new_class_loaders( $before ) as $vendor ) {
			null !== $vendor && str_starts_with( $this->real_path( $vendor ) . '/', $root . '/' ) ? ++$own : ++$other;
		}

		if ( 0 < $other ) {
			throw new ExtensionException( sprintf( smliser__( 'The extension "%s" registered its own class loader. The app loads extension classes and libraries itself; remove it.' ), $extension->slug ) );
		}

		if ( 0 < $own ) {
			\smliser_log_error( sprintf( '[Extension] "%s" loads its own vendor/autoload.php. The app loads its libraries now, so the extension should stop loading it; its class loader was removed.', $extension->slug ) );
		}
	}

	/**
	 * A path with symbolic links resolved when it exists, normalized otherwise.
	 *
	 * @param string $path
	 * @return string
	 */
	private function real_path( string $path ) : string {
		$real = realpath( $path );

		return ExtensionVendor::normalize_path( false === $real ? $path : $real );
	}

	/**
	 * Unregister the class loaders added since a snapshot.
	 *
	 * @param array<int, callable> $before
	 * @return array<int, string|null> For each removed class loader, the vendor folder of a Composer
	 *                                 class loader, or null for any other.
	 */
	private function remove_new_class_loaders( array $before ) : array {
		$removed = [];

		foreach ( spl_autoload_functions() as $loader ) {
			if ( in_array( $loader, $before, true ) ) {
				continue;
			}

			if ( is_array( $loader ) && $loader[0] instanceof ClassLoader ) {
				$vendor    = array_search( $loader[0], ClassLoader::getRegisteredLoaders(), true );
				$removed[] = is_string( $vendor ) ? $vendor : null;

				// Also forgets it as a registered loader (InstalledVersions reads those).
				$loader[0]->unregister();
				continue;
			}

			$removed[] = null;
			spl_autoload_unregister( $loader );
		}

		return $removed;
	}

	/**
	 * The first dependency of an extension that failed or was left out.
	 *
	 * @param Extension $extension
	 * @return string|null Its slug, or null when none failed.
	 */
	private function failed_dependency( Extension $extension ) : ?string {
		foreach ( $extension->depends as $dependency ) {
			if ( isset( $this->failed[ $dependency ] ) ) {
				return $dependency;
			}
		}

		return null;
	}
}
