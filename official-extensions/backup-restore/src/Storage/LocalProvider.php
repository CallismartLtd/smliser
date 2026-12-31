<?php
/**
 * Local filesystem storage provider.
 *
 * @package Callismart\BackupRestore\Storage
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Storage;

use SmartLicenseServer\FileSystem\FileSystem;

/**
 * Stores backups in a directory on the local filesystem, outside
 * SMLISER_ROOT when possible so a full-root restore does not delete them.
 */
final class LocalProvider implements StorageProviderInterface {

	public function id() : string {
		return 'local';
	}

	public function name() : string {
		return smliser__( 'Local storage' );
	}

	/**
	 * @var FileSystem
	 */
	private FileSystem $fs;

	/**
	 * Base directory for local backups.
	 *
	 * @var string
	 */
	private string $baseDir;

	public function __construct( FileSystem $fs, string $baseDir ) {
		$this->fs     = $fs;
		$this->baseDir = rtrim( $baseDir, '/\\' );
	}

	public function upload( string $localPath, string $remotePath ) : void {
		$dest = $this->baseDir . '/' . ltrim( $remotePath, '/\\' );
		$this->fs->mkdir( dirname( $dest ), 0700, true );
		$this->fs->copy( $localPath, $dest, true, 0600 );
	}

	public function download( string $remotePath, string $localPath ) : void {
		$source = $this->baseDir . '/' . ltrim( $remotePath, '/\\' );
		$this->fs->copy( $source, $localPath, true, 0644 );
	}

	public function list() : array {
		$files = [];
		$this->listDir( $this->baseDir, '', $files );
		sort( $files );
		return $files;
	}

	public function delete( string $remotePath ) : void {
		$file = $this->baseDir . '/' . ltrim( $remotePath, '/\\' );
		if ( $this->fs->is_file( $file ) ) {
			$this->fs->delete( $file );
		}
	}

	public function testConnection() : array {
		$ok = $this->fs->is_dir( $this->baseDir )
			|| $this->fs->mkdir( $this->baseDir, 0700, true );

		return [ 'ok' => $ok, 'message' => $ok ? smliser__( 'Local storage is writable.' ) : smliser__( 'Local storage directory cannot be created.' ) ];
	}

	public function configFields() : array {
		return [
			'path' => [
				'label'     => smliser__( 'Backup directory' ),
				'type'      => 'text',
				'required'  => true,
			],
		];
	}

	/**
	 * Recursively list files under a directory.
	 *
	 * @param string $dir     Directory to scan.
	 * @param string $prefix  Path prefix to prepend to entries.
	 * @param array  $files   Collected relative paths.
	 * @return void
	 */
	private function listDir( string $dir, string $prefix, array &$files ) : void {
		if ( ! $this->fs->is_dir( $dir ) ) {
			return;
		}

		$entries = $this->fs->list_dir( $dir );
		if ( false === $entries ) {
			return;
		}

		foreach ( $entries as $entry ) {
			if ( ! $entry['exists'] ) {
				continue;
			}

			$name = basename( $entry['path'] );
			$relPath = '' === $prefix ? $name : $prefix . '/' . $name;

			if ( $entry['is_dir'] ) {
				$this->listDir( $entry['path'], $relPath, $files );
			} elseif ( $entry['is_file'] ) {
				$files[] = $relPath;
			}
		}
	}
}
