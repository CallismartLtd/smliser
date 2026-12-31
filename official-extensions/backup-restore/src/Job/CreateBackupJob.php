<?php
/**
 * Background job: create a backup.
 *
 * @package Callismart\BackupRestore\Job
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Job;

use Callismart\Background\Jobs\JobHandlerInterface;
use Callismart\BackupRestore\BackupManager;

/**
 * Creates a backup in the background.
 *
 * Payload: [ 'type' => 'full|files|database', 'destination' => '...', 'encrypt' => bool, 'passphrase' => string|null ]
 */
final class CreateBackupJob implements JobHandlerInterface {

	public function __construct( private BackupManager $backupManager ) {}

	public function handle( array $payload = [] ) : mixed {
		$type      = $payload['type'] ?? 'full';
		$dest      = $payload['destination'] ?? '';
		$encrypt   = $payload['encrypt'] ?? false;
		$passphrase = $payload['passphrase'] ?? null;

		$this->backupManager->createBackup( $type, $dest, $encrypt, $passphrase );

		return [ 'status' => 'completed', 'type' => $type, 'destination' => $dest ];
	}

	public static function get_job_name() : string {
		return smliser__( 'Create backup' );
	}

	public static function get_job_description() : string {
		return smliser__( 'Creates a full, files-only or database backup.' );
	}
}
