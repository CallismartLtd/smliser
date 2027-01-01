<?php
/**
 * Backup / Restore manager: orchestrates backup creation, restore, verify,
 * storage upload/download, encryption, and scheduling.
 *
 * @package Callismart\BackupRestore
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore;

use SmartLicenseServer\Environments\Application\Boot\OperationState;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * Types of backup.
 */
const BACKUP_FULL      = 'full';
const BACKUP_FILES     = 'files';
const BACKUP_DATABASE  = 'database';

/**
 * Stages of an operation.
 */
const STAGE_STARTED    = 'started';
const STAGE_BACKING_UP = 'backing_up';
const STAGE_RESTORING  = 'restoring';
const STAGE_SWAPPING   = 'swapping';
const STAGE_FINISHED   = 'finished';
const STAGE_ROLLED_BACK = 'rolled_back';
const STAGE_FAILED     = 'failed';

/**
 * Orchestrates backup and restore operations.
 *
 * Coordinates Archive, DatabaseBackup, Encryption, StorageRegistry and
 * OperationState. Web-initiated long operations are dispatched to a detached
 * CLI child process so they can outlive the HTTP request and run under
 * maintenance mode.
 */
final class BackupManager {

	/**
	 * @var FileSystem
	 */
	private FileSystem $fs;

	/**
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * @var string
	 */
	private string $root;

	/**
	 * @var string
	 */
	private string $controlDir;

	/**
	 * @var string
	 */
	private string $storageDir;

	/**
	 * @var string Work directory inside root (excluded from archives).
	 */
	private string $workDir;

	/**
	 * @var OperationState|null
	 */
	private ?OperationState $operationState = null;

	/**
	 * @var DatabaseBackup|null
	 */
	private ?DatabaseBackup $databaseBackup = null;

	/**
	 * @var Archive|null
	 */
	private ?Archive $archive = null;

	/**
	 * @var Encryption|null
	 */
	private ?Encryption $encryption = null;

	/**
	 * @var StorageRegistry|null
	 */
	private ?StorageRegistry $storageRegistry = null;

	public function __construct(
		FileSystem $fs,
		Settings $settings,
		string $root,
		string $controlDir,
		string $storageDir
	) {
		$this->fs       = $fs;
		$this->settings = $settings;
		$this->root     = rtrim( $root, '/\\' );
		$this->controlDir = rtrim( $controlDir, '/\\' );
		$this->storageDir = rtrim( $storageDir, '/\\' );
		$this->workDir   = $this->root . '/.smliser-backups';
	}

	/**
	 * @param DatabaseBackup $db
	 * @return void
	 */
	public function setDatabaseBackup( DatabaseBackup $db ) : void {
		$this->databaseBackup = $db;
	}

	/**
	 * @param Archive $archive
	 * @return void
	 */
	public function setArchive( Archive $archive ) : void {
		$this->archive = $archive;
	}

	/**
	 * @param Encryption $encryption
	 * @return void
	 */
	public function setEncryption( Encryption $encryption ) : void {
		$this->encryption = $encryption;
	}

	/**
	 * @param StorageRegistry $registry
	 * @return void
	 */
	public function setStorageRegistry( StorageRegistry $registry ) : void {
		$this->storageRegistry = $registry;
	}

	/**
	 * Set the operation state (bound by ApplicationEnvironment when active).
	 *
	 * @param OperationState|null $state
	 * @return void
	 */
	public function setOperationState( ?OperationState $state ) : void {
		$this->operationState = $state;
	}

	/**
	 * Create a backup.
	 *
	 * @param string $type        one of BACKUP_* constants
	 * @param string $destination local path or remote://provider/path
	 * @param bool   $encrypt     whether to encrypt
	 * @param string|null $passphrase per-backup passphrase (when not using install key)
	 * @return array{id: string, file: string, size: int, type: string}
	 * @throws \RuntimeException
	 */
	public function createBackup( string $type, string $destination, bool $encrypt = false, ?string $passphrase = null ) : array {
		$id = 'backup_' . bin2hex( random_bytes( 8 ) );

		if ( null !== $this->operationState ) {
			$this->operationState->begin( [
				'id'      => $id,
				'type'    => 'backup',
				'stage'   => STAGE_BACKING_UP,
				'message' => smliser__( 'Creating backup…' ),
			] );
		}

		try {
			$archivePath = $this->workDir . '/' . $id . '.tar.gz';

			if ( null === $this->archive ) {
				throw new \RuntimeException( smliser__( 'Archive component is not available.' ) );
			}

			$fullRoot = BACKUP_FULL === $type || BACKUP_FILES === $type;

			$result = $this->archive->create( $archivePath, $fullRoot );

			if ( BACKUP_DATABASE === $type || BACKUP_FULL === $type ) {
				if ( null === $this->databaseBackup ) {
					throw new \RuntimeException( smliser__( 'Database backup component is not available.' ) );
				}

				$dbPath = $this->workDir . '/' . $id . '.db.tar.gz';
				$dbResult = $this->databaseBackup->backup( $dbPath );

				if ( BACKUP_DATABASE === $type ) {
					$archivePath = $dbPath;
					$result['db_tables'] = $dbResult['tables'];
				}
			}

			if ( $encrypt ) {
				if ( null === $this->encryption ) {
					throw new \RuntimeException( smliser__( 'Encryption component is not available.' ) );
				}

				if ( null !== $passphrase ) {
					$this->encryption->usePassphrase( $passphrase );
				} else {
					$this->encryption->useInstallationKey();
				}

				$encryptedPath = $archivePath . '.enc';
				$this->encryption->encryptFile( $archivePath, $encryptedPath );
				@unlink( $archivePath );
				$archivePath = $encryptedPath;
			}

			// Upload to destination.
			$this->uploadToDestination( $archivePath, $destination );

			// Get the size before cleaning up work files.
			$size = 0;
			$stat = $this->fs->stat( $archivePath );
			if ( false !== $stat ) {
				$size = $stat['size'];
			}

			// Clean up work files.
			@unlink( $archivePath );

			if ( null !== $this->operationState ) {
				$this->operationState->update( $id, [ 'stage' => STAGE_FINISHED ] );
				$this->operationState->end( $id );
			}

			return [
				'id'      => $id,
				'file'    => $destination,
				'size'    => $size,
				'type'    => $type,
			];
		} catch ( \Throwable $e ) {
			if ( null !== $this->operationState ) {
				$this->operationState->update( $id, [ 'stage' => STAGE_FAILED, 'message' => $e->getMessage() ] );
				$this->operationState->end( $id );
			}
			throw $e;
		}
	}

	/**
	 * Restore a backup from a source.
	 *
	 * @param string $source local path or remote://provider/path
	 * @param string $type   one of BACKUP_* constants
	 * @return array{id: string, type: string, stage: string, staging?: string}
	 * @throws \RuntimeException
	 */
	public function restoreBackup( string $source, string $type ) : array {
		$id = 'restore_' . bin2hex( random_bytes( 8 ) );

		if ( null !== $this->operationState ) {
			$this->operationState->begin( [
				'id'      => $id,
				'type'    => 'restore',
				'stage'   => STAGE_STARTED,
				'message' => smliser__( 'Restore started.' ),
				'retry_after' => 600,
			] );
		}

		// Download to work dir if remote.
		$localSource = $this->downloadFromDestination( $source );

		try {
			if ( null === $this->archive ) {
				throw new \RuntimeException( smliser__( 'Archive component is not available.' ) );
			}

			$staging = $this->workDir . '/restore-' . $id;
			$this->archive->extract( $localSource, $staging );

			if ( null !== $this->operationState ) {
				$this->operationState->update( $id, [ 'stage' => STAGE_RESTORING ] );
			}

			if ( null !== $this->operationState ) {
				$this->operationState->update( $id, [
					'stage'   => STAGE_SWAPPING,
					'message' => smliser__( 'Staging complete, ready to swap.' ),
				] );
			}

			@unlink( $localSource );

			return [
				'id'      => $id,
				'type'    => $type,
				'stage'   => STAGE_SWAPPING,
				'staging' => $staging,
			];
		} catch ( \Throwable $e ) {
			if ( null !== $this->operationState ) {
				$this->operationState->update( $id, [ 'stage' => STAGE_FAILED, 'message' => $e->getMessage() ] );
				$this->operationState->end( $id );
			}
			throw $e;
		}
	}

	/**
	 * Verify a backup archive without restoring.
	 *
	 * @param string $source
	 * @return array{valid: bool, tables?: string[]}
	 * @throws \RuntimeException
	 */
	public function verifyBackup( string $source ) : array {
		$localSource = $this->downloadFromDestination( $source );

		try {
			$valid = false;

			if ( null !== $this->archive ) {
				$phar = new \PharData( $localSource );
				$valid = $phar->isValid();
			}

			return [ 'valid' => $valid ];
		} finally {
			@unlink( $localSource );
		}
	}

	/**
	 * List available backups from all configured storage providers.
	 *
	 * @return array<string, array{provider: string, files: string[]}>
	 */
	public function listBackups() : array {
		$out = [];

		if ( null === $this->storageRegistry ) {
			return $out;
		}

		foreach ( $this->storageRegistry->ids() as $id ) {
			$provider = $this->storageRegistry->get( $id );
			if ( null === $provider ) {
				continue;
			}

			try {
				$files = $provider->list();
				$out[ $id ] = [ 'provider' => $provider->name(), 'files' => $files ];
			} catch ( \Throwable $e ) {
				$out[ $id ] = [ 'provider' => $provider->name(), 'files' => [], 'error' => $e->getMessage() ];
			}
		}

		return $out;
	}

	/**
	 * Test a storage provider connection.
	 *
	 * @param string $providerId
	 * @return array{ok: bool, message?: string}
	 */
	public function testStorage( string $providerId ) : array {
		if ( null === $this->storageRegistry ) {
			return [ 'ok' => false, 'message' => smliser__( 'Storage registry is not available.' ) ];
		}

		$provider = $this->storageRegistry->get( $providerId );
		if ( null === $provider ) {
			return [ 'ok' => false, 'message' => smliser__( 'Unknown storage provider.' ) ];
		}

		return $provider->testConnection();
	}

	/**
	 * Upload a local file to the destination.
	 *
	 * @param string $localPath
	 * @param string $destination
	 * @return void
	 * @throws \RuntimeException
	 */
	private function uploadToDestination( string $localPath, string $destination ) : void {
		if ( str_starts_with( $destination, 'remote://' ) ) {
			$parts = parse_url( substr( $destination, 9 ) );
			$providerId = $parts['host'] ?? 'local';
			$remotePath = $parts['path'] ?? '/';

			if ( null === $this->storageRegistry ) {
				throw new \RuntimeException( smliser__( 'Storage registry is not available.' ) );
			}

			$provider = $this->storageRegistry->get( $providerId );
			if ( null === $provider ) {
				throw new \RuntimeException( sprintf( smliser__( 'Unknown storage provider: %s' ), $providerId ) );
			}

			$provider->upload( $localPath, $remotePath );
		} else {
			$destDir = dirname( $destination );
			$this->fs->mkdir( $destDir, 0700, true );
			$this->fs->copy( $localPath, $destination, true, 0600 );
		}
	}

	/**
	 * Download a source to a local temp file if remote.
	 *
	 * @param string $source
	 * @return string Local path to the file.
	 * @throws \RuntimeException
	 */
	private function downloadFromDestination( string $source ) : string {
		if ( str_starts_with( $source, 'remote://' ) ) {
			$parts = parse_url( substr( $source, 9 ) );
			$providerId = $parts['host'] ?? 'local';
			$remotePath = $parts['path'] ?? '/';

			if ( null === $this->storageRegistry ) {
				throw new \RuntimeException( smliser__( 'Storage registry is not available.' ) );
			}

			$provider = $this->storageRegistry->get( $providerId );
			if ( null === $provider ) {
				throw new \RuntimeException( sprintf( smliser__( 'Unknown storage provider: %s' ), $providerId ) );
			}

			$localPath = $this->workDir . '/download_' . bin2hex( random_bytes( 8 ) ) . '.tar.gz';
			$this->fs->mkdir( $this->workDir, 0700, true );
			$provider->download( $remotePath, $localPath );

			return $localPath;
		}

		return $source;
	}
}
