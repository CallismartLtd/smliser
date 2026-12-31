<?php
/**
 * Operation state class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Boot
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Boot;

use SmartLicenseServer\FileSystem\FileSystem;

/**
 * A durable offline-operation state outside the installation's storage directory.
 *
 * Operations that replace storage/ (or the whole application root), such as a
 * full backup restore, cannot keep their journal and maintenance flag in
 * storage/: the files they are replacing include those. This file lives in
 * SMLISER_CONTROL_DIR (the root .smliser/ directory), which updates and
 * full-root restores must leave alone.
 *
 * While an operation record exists with an id, BootModeResolver resolves the
 * application to Maintenance whatever storage/maintenance.json says. The
 * operation's owner updates its stage and progress and removes the record when
 * it finishes. A damaged record fails closed to Maintenance.
 *
 * Shape:
 *   {
 *     "id": "...",
 *     "type": "restore",
 *     "stage": "applying",
 *     "message": "...",
 *     "retry_after": 300,
 *     "started_at": "...",
 *     "updated_at": "..."
 *   }
 *
 * @package SmartLicenseServer\Environments\Application\Boot
 */
final class OperationState {
	use JsonFileTrait;

	/**
	 * File name inside the control directory.
	 */
	public const FILE = 'operation.json';

	/**
	 * Absolute path of the operation record.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Handle of a held operation lock.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/**
	 * Constructor.
	 *
	 * @param FileSystem $fs   Filesystem API.
	 * @param string     $file Absolute path to the operation record.
	 */
	public function __construct( FileSystem $fs, string $file ) {
		$this->fs   = $fs;
		$this->file = $file;
	}

	/**
	 * Create the state for the standard runtime layout.
	 *
	 * @param FileSystem $fs Filesystem API.
	 * @return self
	 */
	public static function from_runtime( FileSystem $fs ) : self {
		return new self( $fs, rtrim( \SMLISER_CONTROL_DIR, '/\\' ) . '/' . self::FILE );
	}

	/**
	 * Absolute path of the operation record.
	 *
	 * @return string
	 */
	public function path() : string {
		return $this->file;
	}

	/**
	 * Read the operation record.
	 *
	 * @return array<string, mixed>|false|null Decoded record; false when the file exists but is unreadable or invalid; null when there is none.
	 */
	public function read() : array|false|null {
		return $this->read_json( $this->file );
	}

	/**
	 * Whether an operation is active.
	 *
	 * Any existing record — even one that is unreadable, invalid or missing
	 * fields — counts as active, so the site fails closed to Maintenance
	 * instead of exposing a half-restored installation.
	 *
	 * @return bool
	 */
	public function active() : bool {
		return null !== $this->read();
	}

	/**
	 * Visitor-facing message for an active operation.
	 *
	 * @return string
	 */
	public function message() : string {
		$record = $this->read();

		if ( is_array( $record ) && is_string( $record['message'] ?? null ) && '' !== $record['message'] ) {
			return $record['message'];
		}

		return sprintf( smliser__( '%s is temporarily unavailable while maintenance work runs. Please try again shortly.' ), \SMLISER_APP_NAME );
	}

	/**
	 * Retry-After seconds for an active operation.
	 *
	 * @return int
	 */
	public function retry_after() : int {
		$record = $this->read();

		if ( is_array( $record ) && is_numeric( $record['retry_after'] ?? null ) ) {
			return max( 0, (int) $record['retry_after'] );
		}

		return 300;
	}

	/**
	 * Begin (or replace) the active operation.
	 *
	 * Takes the operation lock when it is not already held by this process.
	 *
	 * @param array<string, mixed> $record Operation fields; must hold a non-empty string id and type.
	 * @return array<string, mixed> The written record.
	 * @throws \RuntimeException When the lock cannot be taken or the record cannot be written.
	 */
	public function begin( array $record ) : array {
		$id = $record['id'] ?? null;

		if ( ! is_string( $id ) || '' === $id || '' === ( $record['type'] ?? '' ) ) {
			throw new \InvalidArgumentException( 'An operation record needs a non-empty id and type.' );
		}

		if ( ! $this->holds_lock() && ! $this->lock() ) {
			throw new \RuntimeException( 'Another maintenance operation is already running.' );
		}

		$now = gmdate( DATE_ATOM );

		$record = array_merge(
			[
				'stage'       => 'started',
				'message'     => sprintf( smliser__( '%s is temporarily unavailable while maintenance work runs. Please try again shortly.' ), \SMLISER_APP_NAME ),
				'retry_after' => 300,
				'started_at'  => $now,
				'updated_at'  => $now,
			],
			$record
		);

		try {
			$this->write_json( $this->file, $record );
		} catch ( \Throwable $e ) {
			$this->unlock();
			throw $e;
		}

		return $record;
	}

	/**
	 * Update fields of the active operation, keeping its id.
	 *
	 * @param string               $id      Operation id the caller owns.
	 * @param array<string, mixed> $changes Fields to replace; null values are removed.
	 * @return array<string, mixed> The written record.
	 * @throws \RuntimeException When the record is missing, another operation, or cannot be written.
	 */
	public function update( string $id, array $changes ) : array {
		$current = $this->read();

		if ( ! is_array( $current ) || ( $current['id'] ?? null ) !== $id ) {
			throw new \RuntimeException( 'The maintenance operation is no longer active.' );
		}

		foreach ( $changes as $key => $value ) {
			if ( null === $value ) {
				unset( $current[ $key ] );
			} else {
				$current[ $key ] = $value;
			}
		}

		$current['id']         = $id;
		$current['updated_at'] = gmdate( DATE_ATOM );

		$this->write_json( $this->file, $current );

		return $current;
	}

	/**
	 * End the operation and release its lock.
	 *
	 * @param string|null $id Only remove a record with this id; null removes any.
	 * @return bool Whether a record was removed.
	 */
	public function end( ?string $id = null ) : bool {
		$current = $this->read();

		if ( null === $current ) {
			$this->unlock();
			return false;
		}

		if ( null !== $id && ( ! is_array( $current ) || ( $current['id'] ?? null ) !== $id ) ) {
			return false;
		}

		$this->delete_file( $this->file );
		$this->unlock();

		return true;
	}

	/*
	|-------
	| Lock
	|-------
	*/

	/**
	 * Take the operation lock (non-blocking).
	 *
	 * @return bool False when another process holds it.
	 */
	public function lock() : bool {
		if ( $this->holds_lock() ) {
			return true;
		}

		$file = $this->file . '.lock';
		$dir  = dirname( $file );

		if ( ! $this->fs->is_dir( $dir ) && ! $this->fs->mkdir( $dir, 0700 ) ) {
			return false;
		}

		$handle = @fopen( $file, 'c' );

		if ( false === $handle || ! @flock( $handle, LOCK_EX | LOCK_NB ) ) {
			false !== $handle && @fclose( $handle );
			return false;
		}

		$this->lock = $handle;

		return true;
	}

	/**
	 * Release the operation lock.
	 *
	 * @return void
	 */
	public function unlock() : void {
		if ( null === $this->lock ) {
			return;
		}

		@flock( $this->lock, LOCK_UN );
		@fclose( $this->lock );
		$this->lock = null;
	}

	/**
	 * Whether this object holds the operation lock.
	 *
	 * @return bool
	 */
	public function holds_lock() : bool {
		return null !== $this->lock;
	}
}
