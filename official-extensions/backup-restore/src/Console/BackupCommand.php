<?php
/**
 * Console command for backup / restore operations.
 *
 * @package Callismart\BackupRestore\Console
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Console;

use Callismart\BackupRestore\BackupManager;
use SmartLicenseServer\Console\Commands\AbstractCommand;
use SmartLicenseServer\Console\CommandInput;
use SmartLicenseServer\Console\Contracts\InputInterface;
use SmartLicenseServer\Console\Contracts\OutputInterface;
use SmartLicenseServer\Console\ScriptName;

/**
 * CLI commands: backup create/list/restore/verify.
 *
 * Runs in a fresh process, so it can be used to finish a restore after the
 * file swap under maintenance mode.
 */
final class BackupCommand extends AbstractCommand {

	public function __construct(
		private BackupManager $backupManager,
		InputInterface $io,
		OutputInterface $output,
		ScriptName $script_name
	) {
		parent::__construct( $io, $output, $script_name );
	}

	public static function name() : string {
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

	public function synopsis() : string {
		return 'smliser backups <subcommand> [options]';
	}

	public function definition() : array {
		return [];
	}

	public function get_subcommands() : array {
		return [
			'create'   => [ $this, 'handle_create' ],
			'list'     => [ $this, 'handle_list' ],
			'verify'   => [ $this, 'handle_verify' ],
			'restore'  => [ $this, 'handle_restore' ],
			'storage'  => [ $this, 'handle_storage' ],
			'help'     => [ $this, 'handle_help' ],
		];
	}

	public function run( CommandInput $input ) : int {
		return $this->handle_help( $input );
	}

	private function handle_create( CommandInput $input ) : int {
		$type      = (string) $input->get_argument( 0, 'full' );
		$dest      = (string) $input->get_argument( 1, '' );
		$encrypt   = true === $input->get_option( 'encrypt' );
		$passphrase = $input->get_option( 'passphrase', null );

		if ( '' === $dest ) {
			$this->output->error( smliser__( 'Destination is required.' ) );
			return 1;
		}

		try {
			$result = $this->backupManager->createBackup( $type, $dest, $encrypt, $passphrase );
			$this->output->info( smliser__( 'Backup created: %s', $result['file'] ) );
			return 0;
		} catch ( \Throwable $e ) {
			$this->output->error( smliser__( 'Backup failed: %s', $e->getMessage() ) );
			return 1;
		}
	}

	private function handle_list( CommandInput $input ) : int {
		$backups = $this->backupManager->listBackups();
		foreach ( $backups as $providerId => $info ) {
			$this->output->writeln( $info['provider'] . ':' );
			foreach ( $info['files'] as $file ) {
				$this->output->writeln( '  ' . $file );
			}
			if ( isset( $info['error'] ) ) {
				$this->output->error( '  ' . smliser__( 'Error: %s', $info['error'] ) );
			}
		}
		return 0;
	}

	private function handle_verify( CommandInput $input ) : int {
		$source = (string) $input->get_argument( 0, '' );
		if ( '' === $source ) {
			$this->output->error( smliser__( 'Source is required.' ) );
			return 1;
		}

		try {
			$result = $this->backupManager->verifyBackup( $source );
			$this->output->info( $result['valid'] ? smliser__( 'Backup is valid.' ) : smliser__( 'Backup is invalid.' ) );
			return $result['valid'] ? 0 : 1;
		} catch ( \Throwable $e ) {
			$this->output->error( smliser__( 'Verification failed: %s', $e->getMessage() ) );
			return 1;
		}
	}

	private function handle_restore( CommandInput $input ) : int {
		$source = (string) $input->get_argument( 0, '' );
		$type   = (string) $input->get_argument( 1, 'full' );

		if ( '' === $source ) {
			$this->output->error( smliser__( 'Source is required.' ) );
			return 1;
		}

		try {
			$result = $this->backupManager->restoreBackup( $source, $type );
			$this->output->info( smliser__( 'Restore staged: %s (stage: %s)', $result['id'], $result['stage'] ) );
			return 0;
		} catch ( \Throwable $e ) {
			$this->output->error( smliser__( 'Restore failed: %s', $e->getMessage() ) );
			return 1;
		}
	}

	private function handle_storage( CommandInput $input ) : int {
		$action  = (string) $input->get_argument( 0, '' );
		$provider = (string) $input->get_argument( 1, '' );

		if ( 'test' !== $action ) {
			$this->output->error( smliser__( 'Unknown storage action.' ) );
			return 1;
		}

		try {
			$result = $this->backupManager->testStorage( $provider );
			if ( $result['ok'] ) {
				$this->output->success( smliser__( 'Connection OK.' ) );
				return 0;
			}

			$this->output->error( smliser__( 'Connection failed: %s', $result['message'] ?? '' ) );
			return 1;
		} catch ( \Throwable $e ) {
			$this->output->error( smliser__( 'Test failed: %s', $e->getMessage() ) );
			return 1;
		}
	}
}
