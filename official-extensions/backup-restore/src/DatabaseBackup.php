<?php
/**
 * Database backup and restore using callismart/dbprism.
 *
 * @package Callismart\BackupRestore
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore;

use Callismart\DBPrism\Backup\BackupManager as DBPrismBackupManager;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\Inspection\Inspector;
use SmartLicenseServer\FileSystem\FileSystem;

/**
 * Database backup/restore through DBPrism.
 *
 * Backs up all tables matching SMLISER_DB_PREFIX (or all tables when the
 * prefix is empty). Restore uses existing => replace, leaving extra tables
 * untouched.
 */
final class DatabaseBackup {

	/**
	 * @var DBPrismBackupManager
	 */
	private DBPrismBackupManager $dbprism;

	/**
	 * @var Database
	 */
	private Database $db;

	/**
	 * @var string
	 */
	private string $dbPrefix;

	public function __construct( FileSystem $fs, Database $db, string $dbPrefix = '' ) {
		$this->dbprism = new DBPrismBackupManager();
		$this->db      = $db;
		$this->dbPrefix = $dbPrefix;
	}

	/**
	 * Create a database backup archive at $target.
	 *
	 * @param string|resource $target File path or open writable stream.
	 * @param array<string, mixed> $options DBPrism backup options.
	 * @return array{size: int, tables: string[]} Backup metadata.
	 * @throws \RuntimeException
	 */
	public function backup( $target, array $options = [] ) : array {
		$tables = $this->resolveTables( $options['tables'] ?? null );

		$result = $this->dbprism->backup( $target, array_merge( [
			'tables'   => $tables,
			'compress' => true,
		], $options ) );

		$size = is_array( $result ) ? ( $result['size'] ?? 0 ) : (int) $result;

		return [
			'size'   => $size,
			'tables' => $tables,
		];
	}

	/**
	 * Restore a database backup from $source.
	 *
	 * @param string|resource $source File path or open readable stream.
	 * @param array<string, mixed> $options DBPrism restore options.
	 * @return array{restored: string[]} Restored table names.
	 * @throws \RuntimeException
	 */
	public function restore( $source, array $options = [] ) : array {
		$tables = $this->resolveTables( $options['tables'] ?? null );

		$this->dbprism->restore( $source, array_merge( [
			'existing' => 'replace',
			'tables'   => $tables,
		], $options ) );

		return [ 'restored' => $tables ];
	}

	/**
	 * Verify a database backup archive without touching the database.
	 *
	 * @param string|resource $source File path or open readable stream.
	 * @return bool True when the archive is valid.
	 * @throws \RuntimeException
	 */
	public function verify( $source ) : bool {
		return $this->dbprism->verify( $source );
	}

	/**
	 * Get the database driver name.
	 *
	 * @return string
	 */
	public function driver() : string {
		return $this->db->get_driver();
	}

	/**
	 * Resolve the table list: prefix filter or all tables.
	 *
	 * @param string[]|null $tables Explicit table list, or null for prefix-based.
	 * @return string[]
	 */
	private function resolveTables( ?array $tables ) : array {
		if ( null !== $tables && [] !== $tables ) {
			return array_values( $tables );
		}

		if ( '' !== $this->dbPrefix ) {
			return $this->tablesWithPrefix( $this->dbPrefix );
		}

		return $this->allTables();
	}

	/**
	 * List tables with the given prefix.
	 *
	 * @param string $prefix
	 * @return string[]
	 */
	private function tablesWithPrefix( string $prefix ) : array {
		$inspector = new Inspector( $this->db );
		$all       = $inspector->get_all_tables();

		return array_values( array_filter( $all, static fn ( string $table ) : bool => str_starts_with( $table, $prefix ) ) );
	}

	/**
	 * List all tables (public for BackupManager).
	 *
	 * @return string[]
	 */
	public function allTables() : array {
		$inspector = new Inspector( $this->db );
		return $inspector->get_all_tables();
	}
}
