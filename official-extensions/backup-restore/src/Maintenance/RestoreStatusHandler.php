<?php
/**
 * Maintenance-mode restore status endpoint.
 *
 * Served by DowntimeExecutionHandler via MaintenanceHandlers when the site is
 * in Maintenance mode (e.g. during a full-root restore). Validates a
 * high-entropy token stored in SMLISER_CONTROL_DIR before answering.
 *
 * @package Callismart\BackupRestore\Maintenance
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore\Maintenance;

use Callismart\BackupRestore\BackupManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceRequestHandlerInterface;

/**
 * Status endpoint for a restore operation running under maintenance.
 *
 * The initiating browser polls this endpoint while the detached restore
 * child process works. Authentication is via a token stored in
 * SMLISER_CONTROL_DIR/restore-token at the start of the restore.
 */
final class RestoreStatusHandler implements MaintenanceRequestHandlerInterface {

	public function __construct(
		private BackupManager $backupManager,
		private string $controlDir
	) {}

	public function handle_maintenance_request( Request $request ) : ?Response {
		$path = $request->path();

		// Only handle our status endpoint.
		if ( ! str_starts_with( $path, '/smliser-admin/backups/restore-status' ) ) {
			return null;
		}

		// Authenticate via token query parameter.
		$token = $request->query( 'token', '' );
		if ( ! $this->validateToken( $token ) ) {
			return new Response( 403, [ 'Content-Type' => 'application/json' ], $this->json( [
				'success' => false,
				'error'   => smliser__( 'Invalid or missing restore token.' ),
			] ) );
		}

		$operationId = $request->query( 'id', '' );
		if ( '' === $operationId ) {
			return new Response( 400, [ 'Content-Type' => 'application/json' ], $this->json( [
				'success' => false,
				'error'   => smliser__( 'Restore id is required.' ),
			] ) );
		}

		$status = $this->readStatus( $operationId );

		return new Response( 200, [ 'Content-Type' => 'application/json' ], $this->json( $status ) );
	}

	/**
	 * Validate the restore token against the stored one.
	 *
	 * @param string $token
	 * @return bool
	 */
	private function validateToken( string $token ) : bool {
		if ( '' === $token ) {
			return false;
		}

		$stored = rtrim( $this->controlDir, '/\\' ) . '/restore-token';
		if ( ! is_file( $stored ) ) {
			return false;
		}

		$storedToken = trim( file_get_contents( $stored ) );
		if ( '' === $storedToken ) {
			return false;
		}

		return hash_equals( $storedToken, $token );
	}

	/**
	 * Read the operation status from the operation state file.
	 *
	 * @param string $operationId
	 * @return array<string, mixed>
	 */
	private function readStatus( string $operationId ) : array {
		$file = rtrim( $this->controlDir, '/\\' ) . '/operation.json';

		if ( ! is_file( $file ) ) {
			return [
				'success' => true,
				'active'  => false,
				'stage'   => 'idle',
				'message' => smliser__( 'No restore operation in progress.' ),
			];
		}

		$raw = file_get_contents( $file );
		if ( false === $raw ) {
			return [
				'success' => false,
				'error'   => smliser__( 'Cannot read operation state.' ),
			];
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ( $data['id'] ?? null ) !== $operationId ) {
			return [
				'success' => false,
				'error'   => smliser__( 'Restore operation not found.' ),
			];
		}

		return [
			'success' => true,
			'active'  => true,
			'id'      => $data['id'] ?? null,
			'type'    => $data['type'] ?? null,
			'stage'   => $data['stage'] ?? 'unknown',
			'message' => $data['message'] ?? '',
			'updated' => $data['updated_at'] ?? null,
		];
	}

	/**
	 * Safely encode data to JSON, falling back to '{}' on failure.
	 *
	 * @param array $data
	 * @return string
	 */
	private function json( array $data ) : string {
		$json = smliser_safe_json_encode( $data );
		return false === $json ? '{}' : $json;
	}
}
