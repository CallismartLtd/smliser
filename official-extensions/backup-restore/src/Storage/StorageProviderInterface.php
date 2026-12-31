<?php
/**
 * Storage provider interface for the Backup / Restore extension.
 *
 * @package Callismart\BackupRestore\Storage
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Storage;

/**
 * A storage provider can upload, download, list and delete backup archives,
 * and test its own credentials.
 *
 * Providers are stateless: credentials are passed per call (or resolved from
 * settings) and never stored inside backups.
 */
interface StorageProviderInterface {

	/**
	 * The provider's identifier, used in settings and UI.
	 *
	 * @return string
	 */
	public function id() : string;

	/**
	 * The provider's human-readable name.
	 *
	 * @return string
	 */
	public function name() : string;

	/**
	 * Upload a local file to remote storage.
	 *
	 * @param string $localPath  Path to the local file.
	 * @param string $remotePath Destination path in remote storage.
	 * @return void
	 * @throws \RuntimeException When the upload fails.
	 */
	public function upload( string $localPath, string $remotePath ) : void;

	/**
	 * Download a remote file to a local path.
	 *
	 * @param string $remotePath Path in remote storage.
	 * @param string $localPath  Destination local path.
	 * @return void
	 * @throws \RuntimeException When the download fails.
	 */
	public function download( string $remotePath, string $localPath ) : void;

	/**
	 * List available backup files.
	 *
	 * @return array<string> Remote paths of backup files.
	 * @throws \RuntimeException When the listing fails.
	 */
	public function list() : array;

	/**
	 * Delete a remote backup file.
	 *
	 * @param string $remotePath Path in remote storage.
	 * @return void
	 * @throws \RuntimeException When the deletion fails.
	 */
	public function delete( string $remotePath ) : void;

	/**
	 * Test whether the provider's credentials work.
	 *
	 * @return array{ok: bool, message?: string}
	 */
	public function testConnection() : array;

	/**
	 * Get the configuration fields this provider needs.
	 *
	 * @return array<string, array{label: string, type: string, secret?: bool, required?: bool}>
	 */
	public function configFields() : array;
}
