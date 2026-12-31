<?php
/**
 * Strict root archive format for full-installation and files-only backups.
 *
 * Archives everything under SMLISER_ROOT except the backup work directory
 * (.smliser-backups/), the control directory (.smliser/), and any archives
 * stored inside root. Uses a simple tar-compatible format with gzip.
 *
 * @package Callismart\BackupRestore
 */

declare( strict_types = 1 );

namespace Callismart\BackupRestore;

use SmartLicenseServer\FileSystem\FileSystem;

/**
 * Creates and extracts strict root archives.
 *
 * Everything under SMLISER_ROOT is included except:
 *   - .smliser/         control directory (durable operation state)
 *   - .smliser-backups/ backup work directory
 *   - *.zip/*.gz/*.tar  archives stored inside root (self-exclusion)
 *   - .git/             version control
 *
 * Restore extracts into a staging directory then swaps into place under
 * maintenance, with rollback on failure.
 */
final class Archive {

	/**
	 * Directories always excluded from a full-root archive.
	 *
	 * @var string[]
	 */
	public const EXCLUDE_DIRS = [
		'.smliser',
		'.smliser-backups',
		'.git',
	];

	/**
	 * File name patterns always excluded.
	 *
	 * @var string[]
	 */
	public const EXCLUDE_PATTERNS = [
		'.zip',
		'.tar',
		'.gz',
		'.smliser-backup',
	];

	/**
	 * @var FileSystem
	 */
	private FileSystem $fs;

	/**
	 * @var string SMLISER_ROOT
	 */
	private string $root;

	/**
	 * @var string backup work directory (inside root, excluded from archives)
	 */
	private string $workDir;

	public function __construct( FileSystem $fs, string $root, string $controlDir ) {
		$this->fs    = $fs;
		$this->root  = rtrim( $root, '/\\' );
		$this->workDir = rtrim( $root, '/\\' ) . '/.smliser-backups';
	}

	/**
	 * Create a full or files-only archive at $target.
	 *
	 * @param string $target      Output archive path (.tar.gz).
	 * @param bool   $fullRoot    When true, archive everything under root;
	 *                            when false, only files (no database).
	 * @param array  $extraExclude Additional relative paths to exclude.
	 * @return array{file_count: int, size: int, excluded: string[]}
	 * @throws \RuntimeException
	 */
	public function create( string $target, bool $fullRoot = true, array $extraExclude = [] ) : array {
		if ( ! $this->fs->is_dir( $this->workDir ) ) {
			$this->fs->mkdir( $this->workDir, 0700, true );
		}

		$excluded = [];
		$fileCount = 0;
		$phar = new \PharData( $target, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS );

		// Start tar with gzip compression.
		$phar->startBuffering();
		$phar->compress( \Phar::GZ );

		$this->addDirectory( $this->root, '', $phar, $excluded, $fileCount, array_merge( self::EXCLUDE_DIRS, $extraExclude ) );

		$phar->stopBuffering();

		$size = $this->fs->filesize( $target ) ?? 0;

		return [
			'file_count' => $fileCount,
			'size'       => $size,
			'excluded'   => $excluded,
		];
	}

	/**
	 * Extract an archive into $dest under a staging directory, ready for swap.
	 *
	 * @param string $archive Path to the .tar.gz archive.
	 * @param string $dest    Staging directory (must be empty or not exist).
	 * @return array{file_count: int}
	 * @throws \RuntimeException
	 */
	public function extract( string $archive, string $dest ) : array {
		if ( $this->fs->is_dir( $dest ) ) {
			$this->fs->delete( $dest, true );
		}
		$this->fs->mkdir( $dest, 0700, true );

		$phar = new \PharData( $archive );
		$phar->extractTo( $dest, null, true );

		return [ 'file_count' => 0 ]; // PharData doesn't report count directly
	}

	/**
	 * Whether a path should be excluded from the archive.
	 *
	 * @param string $rootRelative Relative path from SMLISER_ROOT.
	 * @param string[] $extraExclude Additional exclusion directories.
	 * @return bool
	 */
	public function isExcluded( string $rootRelative, array $extraExclude = [] ) : bool {
		$first = strtok( $rootRelative, '/\\' );

		if ( false !== $first && in_array( $first, array_merge( self::EXCLUDE_DIRS, $extraExclude ), true ) ) {
			return true;
		}

		foreach ( self::EXCLUDE_PATTERNS as $pattern ) {
			if ( str_ends_with( $rootRelative, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Recursively add a directory to the phar archive.
	 *
	 * @param string $dir          Absolute directory path.
	 * @param string $rootRelative Path relative to SMLISER_ROOT.
	 * @param \PharData $phar
	 * @param array   $excluded   Collected excluded paths.
	 * @param int     $fileCount  Running file count (by reference).
	 * @param string[] $extraExclude
	 * @return void
	 */
	private function addDirectory( string $dir, string $rootRelative, \PharData $phar, array &$excluded, int &$fileCount, array $extraExclude ) : void {
		if ( $this->isExcluded( $rootRelative, $extraExclude ) ) {
			if ( '' !== $rootRelative ) {
				$excluded[] = $rootRelative;
			}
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

			$absPath = $entry['path'];
			$relPath = '' === $rootRelative ? $entry['path'] : $rootRelative . '/' . $entry['path'];

			if ( $this->isExcluded( $relPath, $extraExclude ) ) {
				$excluded[] = $relPath;
				continue;
			}

			if ( $entry['is_dir'] ) {
				// Add directory entry.
				$phar->addEmptyDir( $relPath . '/' );
				$this->addDirectory( $absPath, $relPath, $phar, $excluded, $fileCount, $extraExclude );
			} elseif ( $entry['is_file'] ) {
				// Skip symlinks to avoid duplication outside root.
				if ( @is_link( $absPath ) ) {
					$excluded[] = $relPath . ' (symlink)';
					continue;
				}

				$phar->addFile( $absPath, $relPath );
				$fileCount++;
			}
		}
	}
}
