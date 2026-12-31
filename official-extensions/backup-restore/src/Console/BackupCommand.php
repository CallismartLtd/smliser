<?php
/**
 * Console command for backup / restore operations.
 *
 * @package Callismart\BackupRestore\Console
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Console;

use Callismart\BackupRestore\BackupManager;
use SmartLicenseServer\Console\AbstractCommand;
use SmartLicenseServer\Console\Contracts\CommandInterface;
use SmartLicenseServer\Core\Container\Container;

/**
 * CLI commands: backup create/list/restore/verify.
 *
 * Runs in a fresh process, so it can be used to finish a restore after the
 * file swap under maintenance mode.
 */
final class BackupCommand implements CommandInterface {

	public function __construct( private BackupManager $backupManager ) {}

	public function name() : string {
		return 'backups';
	}

	public function description() : string {
		return smliser__( 'Create, list, verify and restore backups.' );
	}

	public function help() : string {
		return <<<'HELP'
Usage: php smliser backups <command> [options]

Commands:
  create <type> <destination>   Create a backup (full|files|database)
  list                          List available backups
  verify <source>               Verify a backup archive
  restore <source> <type>       Restore a backup (full|files|database)
  storage test <provider>       Test a storage provider connection

Options:
  --encrypt                     Encrypt the backup
  --passphrase=<passphrase>     Per-backup passphrase for encryption

Examples:
  php smliser backups create full /backups/full.tar.gz
  php smliser backups create full remote://s3/mybucket/full.tar.gz --encrypt
  php smliser backups restore /backups/full.tar.gz full
  php smliser backups list
HELP;
	}

	public function run( array $argv, Container $container ) : int {
		$command = $argv[0] ?? '';

		switch ( $command ) {
			case 'create':
				return $this->cmdCreate( $argv );
			case 'list':
				return $this->cmdList();
			case 'verify':
				return $this->cmdVerify( $argv );
			case 'restore':
				return $this->cmdRestore( $argv );
			case 'storage':
				return $this->cmdStorage( $argv );
			default:
				echo $this->help() . "\n";
				return 1;
		}
	}

	private function cmdCreate( array $argv ) : int {
		$type     = $argv[1] ?? 'full';
		$dest     = $argv[2] ?? '';
		$encrypt  = in_array( '--encrypt', $argv, true );
		$passphrase = null;

		foreach ( $argv as $arg ) {
			if ( str_starts_with( $arg, '--passphrase=' ) ) {
				$passphrase = substr( $arg, strlen( '--passphrase=' ) );
			}
		}

		if ( '' === $dest ) {
			echo smliser__( 'Destination is required.' ) . "\n";
			return 1;
		}

		try {
			$result = $this->backupManager->createBackup( $type, $dest, $encrypt, $passphrase );
			echo smliser__( 'Backup created: %s', $result['file'] ) . "\n";
			return 0;
		} catch ( \Throwable $e ) {
			echo smliser__( 'Backup failed: %s', $e->getMessage() ) . "\n";
			return 1;
		}
	}

	private function cmdList() : int {
		$backups = $this->backupManager->listBackups();
		foreach ( $backups as $providerId => $info ) {
			echo $info['provider'] . ":\n";
			foreach ( $info['files'] as $file ) {
				echo "  " . $file . "\n";
			}
			if ( isset( $info['error'] ) ) {
				echo "  Error: " . $info['error'] . "\n";
			}
		}
		return 0;
	}

	private function cmdVerify( array $argv ) : int {
		$source = $argv[1] ?? '';
		if ( '' === $source ) {
			echo smliser__( 'Source is required.' ) . "\n";
			return 1;
		}

		try {
			$result = $this->backupManager->verifyBackup( $source );
			echo $result['valid'] ? smliser__( 'Backup is valid.' ) : smliser__( 'Backup is invalid.' );
			echo "\n";
			return $result['valid'] ? 0 : 1;
		} catch ( \Throwable $e ) {
			echo smliser__( 'Verification failed: %s', $e->getMessage() ) . "\n";
			return 1;
		}
	}

	private function cmdRestore( array $argv ) : int {
		$source = $argv[1] ?? '';
		$type   = $argv[2] ?? 'full';

		if ( '' === $source ) {
			echo smliser__( 'Source is required.' ) . "\n";
			return 1;
		}

		try {
			$result = $this->backupManager->restoreBackup( $source, $type );
			echo smliser__( 'Restore staged: %s (stage: %s)', $result['id'], $result['stage'] ) . "\n";
			return 0;
		} catch ( \Throwable $e ) {
			echo smliser__( 'Restore failed: %s', $e->getMessage() ) . "\n";
			return 1;
		}
	}

	private function cmdStorage( array $argv ) : int {
		$action = $argv[1] ?? '';
		$provider = $argv[2] ?? '';

		if ( 'test' !== $action ) {
			echo smliser__( 'Unknown storage action.' ) . "\n";
			return 1;
		}

		try {
			$result = $this->backupManager->testStorage( $provider );
			echo $result['ok'] ? smliser__( 'Connection OK.' ) : smliser__( 'Connection failed: %s', $result['message'] ?? '' );
			echo "\n";
			return $result['ok'] ? 0 : 1;
		} catch ( \Throwable $e ) {
			echo smliser__( 'Test failed: %s', $e->getMessage() ) . "\n";
			return 1;
		}
	}
}
