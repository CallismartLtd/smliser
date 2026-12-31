<?php
/**
 * Storage registry for the Backup / Restore extension.
 *
 * Holds the configured storage providers and instantiates them on demand.
 *
 * @package Callismart\BackupRestore
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore;

use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\SettingsAPI\Settings;
use Callismart\BackupRestore\Storage\StorageProviderInterface;
use Callismart\BackupRestore\Storage\LocalProvider;

/**
 * Registry of available storage providers.
 *
 * Providers are keyed by their id(). The local provider is always available;
 * remote providers (S3, WebDAV, FTP, Google Drive, Dropbox) are added as
 * separate classes when their dependencies are present.
 */
final class StorageRegistry {

	/**
	 * @var array<string, class-string<StorageProviderInterface>>
	 */
	private array $providers = [];

	/**
	 * @var array<string, StorageProviderInterface|null>
	 */
	private array $instances = [];

	public function __construct(
		private Settings $settings,
		private FileSystem $fs,
		private string $root
	) {
		$this->providers['local'] = LocalProvider::class;
	}

	/**
	 * Register a provider class (called by remote provider classes at load time).
	 *
	 * @param string $id
	 * @param class-string<StorageProviderInterface> $class
	 * @return void
	 */
	public function register( string $id, string $class ) : void {
		$this->providers[ $id ] = $class;
	}

	/**
	 * List registered provider ids.
	 *
	 * @return string[]
	 */
	public function ids() : array {
		return array_keys( $this->providers );
	}

	/**
	 * Get a provider instance by id.
	 *
	 * @param string $id
	 * @return StorageProviderInterface|null
	 */
	public function get( string $id ) : ?StorageProviderInterface {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		$class = $this->providers[ $id ] ?? null;
		if ( null === $class || ! class_exists( $class ) ) {
			return null;
		}

		$instance = $this->instantiate( $class, $id );
		$this->instances[ $id ] = $instance;

		return $instance;
	}

	/**
	 * Instantiate a provider, passing its constructor arguments based on id.
	 *
	 * @param class-string<StorageProviderInterface> $class
	 * @param string                                 $id
	 * @return StorageProviderInterface
	 */
	private function instantiate( string $class, string $id ) : StorageProviderInterface {
		$ref = new \ReflectionClass( $class );
		$ctor = $ref->getConstructor();

		if ( null === $ctor ) {
			return $ref->newInstanceWithoutConstructor();
		}

		$params = $ctor->getParameters();
		$args   = [];

		foreach ( $params as $param ) {
			$name = $param->getName();

			if ( FileSystem::class === $param->getType() ) {
				$args[] = $this->fs;
				continue;
			}

			if ( Settings::class === $param->getType() ) {
				$args[] = $this->settings;
				continue;
			}

			// String parameters: infer from parameter name.
			if ( 'path' === $name && 'local' === $id ) {
				$args[] = $this->root . '/backups';
				continue;
			}

			if ( $param->isDefaultValueAvailable() ) {
				$args[] = $param->getDefaultValue();
				continue;
			}

			throw new \RuntimeException( sprintf( 'Cannot resolve parameter "$%s" for provider "%s".', $name, $id ) );
		}

		return $ref->newInstanceArgs( $args );
	}
}
