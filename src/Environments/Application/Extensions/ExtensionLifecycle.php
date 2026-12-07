<?php
/**
 * Extension lifecycle class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Extensions
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Environments\Application\Extensions;

use SmartLicenseServer\Autoloader;
use SmartLicenseServer\Core\Container\Container;
use Throwable;

/**
 * Enables, disables and removes extensions, and runs their lifecycle hooks.
 *
 * The admin dashboard and the console go through this class; the manager
 * and the installer only record and move files.
 *
 *  - enable(): the manager's checks, then before_activation(), the record,
 *    then after_activation() (ExtensionActivationInterface). A refusal keeps
 *    the extension disabled; a failure after the record disables it again.
 *  - disable(): the record, then after_deactivation()
 *    (ExtensionDeactivationInterface). A failure is a warning.
 *  - remove(): uninstall() (ExtensionUninstallInterface), then the files. A
 *    failure keeps the files, so the admin can try again.
 *
 * A hook runs only when the entry class implements its interface. The entry
 * class is built through the container when a hook runs, after the
 * extension's classes and libraries, and those of the extensions it depends
 * on, are made loadable the way ExtensionBootstrapper does on boot.
 */
final class ExtensionLifecycle {

	/**
	 * Class constructor.
	 *
	 * @param Container          $container  Builds the entry classes; passed to the hooks.
	 * @param ExtensionManager   $extensions The installed extensions and the enabled ones.
	 * @param ExtensionInstaller $installer  Removes extensions.
	 */
	public function __construct(
		private Container $container,
		private ExtensionManager $extensions,
		private ExtensionInstaller $installer
	) {}

	/**
	 * Enable an extension, running its activation hooks.
	 *
	 * @param string $slug
	 * @return Extension The enabled extension.
	 * @throws ExtensionException When it cannot be enabled, a hook refused it, or after_activation() failed
	 *                            (it is disabled again).
	 */
	public function enable( string $slug ) : Extension {
		// Enabled already: its classes may be loaded in this request, so it is not checked again.
		if ( $this->extensions->is_enabled( $slug ) ) {
			return $this->extensions->find( $slug );
		}

		$extension = $this->extensions->assert_can_enable( $slug );
		$hooks     = $this->hooks( $extension, ExtensionActivationInterface::class );

		if ( null !== $hooks ) {
			try {
				$hooks->before_activation( $this->container );
			} catch ( Throwable $e ) {
				/* translators: 1: extension slug, 2: the reason */
				throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" was not enabled: %2$s' ), $slug, $e->getMessage() ), 0, $e );
			}
		}

		// Checked above: checking again would see the classes loaded for the hooks as the app's.
		$this->extensions->record_enabled( $slug );

		if ( null !== $hooks ) {
			try {
				$hooks->after_activation( $this->container );
			} catch ( Throwable $e ) {
				try {
					$this->extensions->disable( $slug );
				} catch ( Throwable $disable ) {
					\smliser_log_error( sprintf( '[Extension] "%s" failed after activation and could not be disabled again: %s', $slug, $disable->getMessage() ) );
				}

				/* translators: 1: extension slug, 2: the error */
				throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" failed to activate and was disabled again: %2$s' ), $slug, $e->getMessage() ), 0, $e );
			}
		}

		return $extension;
	}

	/**
	 * Disable an extension, then run its deactivation hook.
	 *
	 * @param string $slug
	 * @return string[] Warnings: the hook's failure.
	 * @throws ExtensionException When it cannot be disabled (see ExtensionManager::disable()).
	 */
	public function disable( string $slug ) : array {
		if ( ! $this->extensions->is_enabled( $slug ) ) {
			$this->extensions->disable( $slug );
			return [];
		}

		$this->extensions->disable( $slug );

		try {
			$hooks = $this->hooks( $this->extensions->find( $slug ), ExtensionDeactivationInterface::class );

			$hooks?->after_deactivation( $this->container );
		} catch ( Throwable $e ) {
			\smliser_log_error( sprintf( '[Extension] "%s" failed after deactivation: %s', $slug, $e->getMessage() ) );

			/* translators: 1: extension slug, 2: the error */
			return [ sprintf( smliser__( 'The extension "%1$s" is disabled, but its deactivation step failed: %2$s' ), $slug, $e->getMessage() ) ];
		}

		return [];
	}

	/**
	 * Run an extension's uninstall hook, then remove it.
	 *
	 * An extension that cannot be loaded (an invalid manifest, a dependency
	 * or library that is not there) is removed without its hook, with a
	 * warning: what it created may remain.
	 *
	 * @param string $slug
	 * @return string[] Warnings.
	 * @throws ExtensionException When it is enabled, or the uninstall hook failed (nothing is removed).
	 * @throws \RuntimeException When the files cannot be removed (see ExtensionInstaller::remove_extension()).
	 */
	public function remove( string $slug ) : array {
		if ( $this->extensions->is_enabled( $slug ) ) {
			/* translators: %s: extension slug */
			throw new ExtensionException( sprintf( smliser__( 'Disable the extension "%s" before removing it.' ), $slug ) );
		}

		$warnings = [];

		if ( $this->extensions->is_installed( $slug ) ) {
			try {
				$hooks = $this->hooks( $this->extensions->find( $slug ), ExtensionUninstallInterface::class );
			} catch ( Throwable $e ) {
				$hooks      = null;
				/* translators: 1: extension slug, 2: the reason */
				$warnings[] = sprintf( smliser__( 'The uninstall step of the extension "%1$s" did not run, so what it created may remain: %2$s' ), $slug, $e->getMessage() );
			}

			if ( null !== $hooks ) {
				try {
					$hooks->uninstall( $this->container );
				} catch ( Throwable $e ) {
					/* translators: 1: extension slug, 2: the error */
					throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" was not removed: its uninstall step failed: %2$s' ), $slug, $e->getMessage() ), 0, $e );
				}
			}
		}

		return [ ...$warnings, ...$this->installer->remove_extension( $slug ) ];
	}

	/**
	 * The entry instance of an extension when its entry class implements a hook interface.
	 *
	 * @template T of object
	 * @param Extension       $extension
	 * @param class-string<T> $interface
	 * @return T|null Null when the entry class does not implement it.
	 * @throws ExtensionException When the extension cannot be loaded.
	 */
	private function hooks( Extension $extension, string $interface ) : ?object {
		try {
			return $this->build_hooks( $extension, $interface );
		} catch ( ExtensionException $e ) {
			throw $e;
		} catch ( Throwable $e ) {
			/* translators: 1: extension slug, 2: the error */
			throw new ExtensionException( sprintf( smliser__( 'The extension "%1$s" could not be loaded: %2$s' ), $extension->slug, $e->getMessage() ), 0, $e );
		}
	}

	/**
	 * See hooks().
	 *
	 * @template T of object
	 * @param Extension       $extension
	 * @param class-string<T> $interface
	 * @return T|null
	 */
	private function build_hooks( Extension $extension, string $interface ) : ?object {
		$this->load( $extension );

		if ( ! class_exists( $extension->entry ) ) {
			/* translators: 1: class name, 2: extension slug */
			throw new ExtensionException( sprintf( smliser__( 'The entry class "%1$s" of the extension "%2$s" could not be loaded.' ), $extension->entry, $extension->slug ) );
		}

		if ( ! is_subclass_of( $extension->entry, $interface ) ) {
			return null;
		}

		$instance = $this->container->get( $extension->entry );

		if ( ! $instance instanceof ExtensionInterface ) {
			throw new ExtensionException( sprintf( smliser__( 'The entry class "%s" of the extension "%s" does not implement %s.' ), $extension->entry, $extension->slug, ExtensionInterface::class ) );
		}

		/** @var T $instance */
		return $instance;
	}

	/**
	 * Make an extension's classes and libraries loadable, with those of the
	 * enabled extensions and of the extensions it depends on.
	 *
	 * @param Extension $extension
	 * @return void
	 * @throws ExtensionException When it cannot load beside them.
	 */
	private function load( Extension $extension ) : void {
		$slugs  = $this->extensions->enabled_slugs();
		$queue  = [ $extension->slug ];
		$needed = [];

		while ( [] !== $queue ) {
			$slug = array_shift( $queue );

			if ( isset( $needed[ $slug ] ) ) {
				continue;
			}

			$needed[ $slug ] = true;

			try {
				array_push( $queue, ...$this->extensions->find( $slug )->depends );
			} catch ( ExtensionException ) {
				continue;
			}
		}

		// Its dependencies first, so they come before it where they are not enabled.
		$slugs = array_values( array_unique( [ ...$slugs, ...array_reverse( array_keys( $needed ) ) ] ) );
		$order = $this->extensions->resolve_slugs( $slugs );

		if ( isset( $order['skipped'][ $extension->slug ] ) ) {
			throw new ExtensionException( $order['skipped'][ $extension->slug ] );
		}

		$libraries = $this->extensions->libraries();

		if ( null !== $libraries ) {
			$map = $libraries->map( $order['load'] );

			if ( isset( $map->rejected[ $extension->slug ] ) ) {
				throw new ExtensionException( $map->rejected[ $extension->slug ] );
			}

			Autoloader::add_class_map( $map->classes );

			foreach ( $map->namespaces as $prefix => $dirs ) {
				foreach ( $dirs as $dir ) {
					Autoloader::add_namespace( $prefix, $dir );
				}
			}

			Autoloader::require_files( $map->files );
		}

		foreach ( $order['load'] as $loaded ) {
			Autoloader::add_namespace( $loaded->namespace, $loaded->source_dir() );
		}
	}
}
