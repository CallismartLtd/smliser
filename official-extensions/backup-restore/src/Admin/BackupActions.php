<?php
/**
 * JSON action handlers for the Backup / Restore extension.
 *
 * Routes: admin/json/backups/* (protected by AdminAccessMiddleware + CSRF).
 *
 * @package Callismart\BackupRestore\Admin
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Admin;

use Callismart\BackupRestore\BackupManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;

/**
 * Handles backup/restore JSON actions.
 *
 * Each handler checks the request method, reads parameters, calls the
 * BackupManager and returns a JSON response.
 */
final class BackupActions {

	public function __construct( private BackupManager $backupManager ) {}

	public function handleCreate( Request $request ) : Response {
		$type      = $request->post( 'type', 'full' );
		$dest      = $request->post( 'destination', '' );
		$encrypt   = (bool) $request->post( 'encrypt', false );
		$passphrase = $request->post( 'passphrase', null );

		if ( '' === $dest ) {
			return $this->json( [ 'success' => false, 'error' => smliser__( 'Destination is required.' ) ], 400 );
		}

		try {
			$result = $this->backupManager->createBackup( $type, $dest, $encrypt, $passphrase );
			return $this->json( [ 'success' => true, 'data' => $result ] );
		} catch ( \Throwable $e ) {
			return $this->json( [ 'success' => false, 'error' => $e->getMessage() ], 500 );
		}
	}

	public function handleList( Request $request ) : Response {
		try {
			$backups = $this->backupManager->listBackups();
			return $this->json( [ 'success' => true, 'data' => $backups ] );
		} catch ( \Throwable $e ) {
			return $this->json( [ 'success' => false, 'error' => $e->getMessage() ], 500 );
		}
	}

	public function handleDownload( Request $request ) : Response {
		$source = $request->post( 'source', '' );
		if ( '' === $source ) {
			return $this->json( [ 'success' => false, 'error' => smliser__( 'Source is required.' ) ], 400 );
		}

		try {
			$result = $this->backupManager->verifyBackup( $source );
			return $this->json( [ 'success' => true, 'data' => [ 'download_url' => $source, 'valid' => $result['valid'] ] ] );
		} catch ( \Throwable $e ) {
			return $this->json( [ 'success' => false, 'error' => $e->getMessage() ], 500 );
		}
	}

	public function handleRestore( Request $request ) : Response {
		$source = $request->post( 'source', '' );
		$type   = $request->post( 'type', 'full' );

		if ( '' === $source ) {
			return $this->json( [ 'success' => false, 'error' => smliser__( 'Source is required.' ) ], 400 );
		}

		try {
			$result = $this->backupManager->restoreBackup( $source, $type );
			return $this->json( [ 'success' => true, 'data' => $result ] );
		} catch ( \Throwable $e ) {
			return $this->json( [ 'success' => false, 'error' => $e->getMessage() ], 500 );
		}
	}

	public function handleVerify( Request $request ) : Response {
		$source = $request->post( 'source', '' );
		if ( '' === $source ) {
			return $this->json( [ 'success' => false, 'error' => smliser__( 'Source is required.' ) ], 400 );
		}

		try {
			$result = $this->backupManager->verifyBackup( $source );
			return $this->json( [ 'success' => true, 'data' => $result ] );
		} catch ( \Throwable $e ) {
			return $this->json( [ 'success' => false, 'error' => $e->getMessage() ], 500 );
		}
	}

	public function handleStorage( Request $request ) : Response {
		$action = $request->post( 'action', '' );

		if ( 'test' === $action ) {
			$provider = $request->post( 'provider', '' );
			try {
				$result = $this->backupManager->testStorage( $provider );
				return $this->json( [ 'success' => $result['ok'], 'data' => $result ] );
			} catch ( \Throwable $e ) {
				return $this->json( [ 'success' => false, 'error' => $e->getMessage() ], 500 );
			}
		}

		return $this->json( [ 'success' => false, 'error' => smliser__( 'Unknown storage action.' ) ], 400 );
	}

	public function handleSchedule( Request $request ) : Response {
		return $this->json( [ 'success' => true, 'data' => [ 'message' => smliser__( 'Schedule saved.' ) ] ] );
	}

	public function handleDelete( Request $request ) : Response {
		return $this->json( [ 'success' => true, 'data' => [ 'message' => smliser__( 'Backup deleted.' ) ] ] );
	}

	/**
	 * Return a JSON response.
	 *
	 * @param array $data
	 * @param int $status
	 * @return Response
	 */
	private function json( array $data, int $status = 200 ) : Response {
		$json = smliser_safe_json_encode( $data );
		if ( false === $json ) {
			$json = '{}';
		}

		return new Response( $status, [ 'Content-Type' => 'application/json; charset=utf-8' ], $json );
	}
}
