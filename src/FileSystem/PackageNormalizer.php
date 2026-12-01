<?php
/**
 * Package normalizer class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\FileSystem
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\FileSystem;

use SmartLicenseServer\Exceptions\Exception;
use ZipArchive;

/**
 * Gives an uploaded app package exactly one top folder, named after the app slug.
 *
 * Every hosted app's main ZIP holds its files in one folder named after
 * its slug ("acme/readme.txt"): WordPress needs it, the app's own updater
 * and the module installer refuse anything else. Instead of sending a
 * developer back to fix a valid ZIP, an upload is rebuilt when:
 *
 *  - its one top folder has another name ("acme-1.2.0/..."): it is renamed;
 *  - its files sit at the root, or in several top folders: they are moved
 *    into a new top folder named after the slug;
 *  - it carries archiver clutter (__MACOSX/, .DS_Store, Thumbs.db,
 *    desktop.ini): the clutter is dropped.
 *
 * A ZIP already shaped right is left as it is, byte for byte. Paths that
 * leave the package, absolute paths and links are refused, as is a ZIP
 * with nothing in it but clutter. Entries keep their contents, modification
 * times and Unix permissions.
 */
final class PackageNormalizer {

	/**
	 * File names archivers add that are never part of an app.
	 *
	 * @var list<string>
	 */
	public const CLUTTER_FILES = [ '.ds_store', 'thumbs.db', 'desktop.ini' ];

	/**
	 * Top folder some archivers add with resource forks.
	 *
	 * @var string
	 */
	public const CLUTTER_FOLDER = '__MACOSX';

	/**
	 * Give a package one top folder named after the slug.
	 *
	 * @param string $zip_path Absolute path of the uploaded ZIP.
	 * @param string $slug     The app slug.
	 * @param string $work_dir Existing, writable folder for the rebuilt ZIP.
	 * @return array{path: string, rebuilt: bool, from: ?string} The package to store
	 *         (the original when it was already right), whether it was rebuilt, and
	 *         its former top folder (null when it had none, or several).
	 * @throws Exception 400 for a ZIP that cannot be read, is empty or holds an unsafe
	 *                   path; 500 when the rebuilt ZIP cannot be written.
	 */
	public static function normalize( string $zip_path, string $slug, string $work_dir ) : array {
		$zip = new ZipArchive();

		if ( true !== $zip->open( $zip_path ) ) {
			throw new Exception( 'zip_invalid', smliser__( 'Uploaded ZIP could not be opened.' ), [ 'status' => 400 ] );
		}

		try {
			$plan = self::plan( $zip, $slug );

			if ( null === $plan['map'] ) {
				return [ 'path' => $zip_path, 'rebuilt' => false, 'from' => $plan['from'] ];
			}

			$target = rtrim( $work_dir, '/\\' ) . '/' . $slug . '-' . bin2hex( random_bytes( 6 ) ) . '.zip';

			self::rebuild( $zip, $plan['map'], $target );

			return [ 'path' => $target, 'rebuilt' => true, 'from' => $plan['from'] ];
		} finally {
			$zip->close();
		}
	}

	/**
	 * Work out how a ZIP must change.
	 *
	 * @param ZipArchive $zip  An open ZIP.
	 * @param string     $slug The app slug.
	 * @return array{map: array<int, string>|null, from: ?string} New name of each
	 *         entry to keep, by index; null when the ZIP is already right.
	 * @throws Exception 400 for an unsafe path, a link, or no app files at all.
	 */
	public static function plan( ZipArchive $zip, string $slug ) : array {
		$entries = [];
		$clutter = false;

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );

			self::assert_safe( $zip, $i, $name );

			if ( self::is_clutter( $name ) ) {
				$clutter = true;
				continue;
			}

			$entries[ $i ] = $name;
		}

		$files = array_filter( $entries, static fn( string $name ) : bool => ! str_ends_with( $name, '/' ) );

		if ( [] === $files ) {
			throw new Exception( 'zip_empty', smliser__( 'The ZIP holds no files.' ), [ 'status' => 400 ] );
		}

		$tops = [];
		$root = false;

		foreach ( $entries as $name ) {
			$parts = explode( '/', $name, 2 );

			if ( 1 === count( $parts ) ) {
				$root = true; // A file at the root.
			}

			$tops[ $parts[0] ] = true;
		}

		$single = ! $root && 1 === count( $tops ) ? (string) array_key_first( $tops ) : null;

		if ( $slug === $single && ! $clutter ) {
			return [ 'map' => null, 'from' => $single ];
		}

		$map = [];

		foreach ( $entries as $index => $name ) {
			$inner = null === $single ? $name : (string) substr( $name, strlen( $single ) + 1 );

			if ( '' === $inner ) {
				continue; // The old top folder's own entry.
			}

			$map[ $index ] = $slug . '/' . $inner;
		}

		return [ 'map' => $map, 'from' => $single ];
	}

	/**
	 * Whether an entry is archiver clutter.
	 *
	 * @param string $name Entry name.
	 * @return bool
	 */
	public static function is_clutter( string $name ) : bool {
		$first = explode( '/', $name, 2 )[0];
		$base  = strtolower( basename( rtrim( $name, '/' ) ) );

		return self::CLUTTER_FOLDER === $first || in_array( $base, self::CLUTTER_FILES, true );
	}

	/**
	 * Refuse an entry that could leave the package or is a link.
	 *
	 * @param ZipArchive $zip   An open ZIP.
	 * @param int        $index Entry index.
	 * @param string     $name  Entry name.
	 * @return void
	 * @throws Exception 400
	 */
	private static function assert_safe( ZipArchive $zip, int $index, string $name ) : void {
		$parts = explode( '/', rtrim( $name, '/' ) );

		if (
			'' === $name
			|| str_starts_with( $name, '/' )
			|| str_contains( $name, '\\' )
			|| str_contains( $name, "\0" )
			|| 1 === preg_match( '/^[A-Za-z]:/', $name )
			|| in_array( '..', $parts, true )
			|| in_array( '', $parts, true )
		) {
			throw new Exception(
				'zip_unsafe_path',
				/* translators: %s: path inside the ZIP. */
				sprintf( smliser__( 'The ZIP holds a path that is not allowed: %s' ), $name ),
				[ 'status' => 400 ]
			);
		}

		if ( $zip->getExternalAttributesIndex( $index, $opsys, $attributes )
			&& ZipArchive::OPSYS_UNIX === $opsys
			&& 0120000 === ( ( $attributes >> 16 ) & 0170000 )
		) {
			throw new Exception(
				'zip_link',
				/* translators: %s: path inside the ZIP. */
				sprintf( smliser__( 'The ZIP holds a link, which is not allowed: %s' ), $name ),
				[ 'status' => 400 ]
			);
		}
	}

	/**
	 * Write the rebuilt ZIP.
	 *
	 * Each file is streamed through a temporary file, so a large package is
	 * never held in memory whole.
	 *
	 * @param ZipArchive         $zip    The open original.
	 * @param array<int, string> $map    New name of each entry to keep, by index.
	 * @param string             $target Path of the new ZIP.
	 * @return void
	 * @throws Exception 500 when it cannot be written.
	 */
	private static function rebuild( ZipArchive $zip, array $map, string $target ) : void {
		$out   = new ZipArchive();
		$temps = [];

		if ( true !== $out->open( $target, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
			throw new Exception( 'zip_rebuild_failed', smliser__( 'The package could not be rearranged: the new ZIP could not be created.' ), [ 'status' => 500 ] );
		}

		$closed = false;

		try {
			$folders = [];

			foreach ( $map as $index => $name ) {
				$stat = $zip->statIndex( $index );

				// Every parent folder gets its own entry, as archivers write them.
				$parts = explode( '/', rtrim( $name, '/' ) );

				for ( $depth = 1; $depth < count( $parts ); $depth++ ) {
					$folder = implode( '/', array_slice( $parts, 0, $depth ) ) . '/';

					if ( ! isset( $folders[ $folder ] ) ) {
						$folders[ $folder ] = true;
						$out->addEmptyDir( rtrim( $folder, '/' ) );
					}
				}

				if ( str_ends_with( $name, '/' ) ) {
					if ( ! isset( $folders[ $name ] ) ) {
						$folders[ $name ] = true;
						$out->addEmptyDir( rtrim( $name, '/' ) );
					}

					continue;
				}

				$temp = self::copy_entry( $zip, $index, $target );
				$temps[] = $temp;

				if ( ! $out->addFile( $temp, $name ) ) {
					throw new Exception( 'zip_rebuild_failed', smliser__( 'The package could not be rearranged: a file could not be added.' ), [ 'status' => 500 ] );
				}

				if ( is_array( $stat ) ) {
					$out->setMtimeName( $name, (int) $stat['mtime'] );
				}

				if ( $zip->getExternalAttributesIndex( $index, $opsys, $attributes ) ) {
					$out->setExternalAttributesName( $name, $opsys, $attributes );
				}
			}

			$closed = $out->close();

			if ( ! $closed ) {
				throw new Exception( 'zip_rebuild_failed', smliser__( 'The package could not be rearranged: the new ZIP could not be written.' ), [ 'status' => 500 ] );
			}
		} catch ( Exception $e ) {
			if ( ! $closed ) {
				@$out->close();
			}

			@unlink( $target );

			throw $e;
		} finally {
			foreach ( $temps as $temp ) {
				@unlink( $temp );
			}
		}
	}

	/**
	 * Copy one entry of the original to a temporary file beside the target.
	 *
	 * @param ZipArchive $zip    The open original.
	 * @param int        $index  Entry index.
	 * @param string     $target Path of the new ZIP.
	 * @return string Path of the temporary file.
	 * @throws Exception 500
	 */
	private static function copy_entry( ZipArchive $zip, int $index, string $target ) : string {
		$temp   = $target . '.' . $index . '.part';
		$source = $zip->getStreamIndex( $index );
		$sink   = false === $source ? false : fopen( $temp, 'xb' );

		if ( false === $source || false === $sink ) {
			if ( is_resource( $source ) ) {
				fclose( $source );
			}

			throw new Exception( 'zip_rebuild_failed', smliser__( 'The package could not be rearranged: a file could not be read.' ), [ 'status' => 500 ] );
		}

		$copied = stream_copy_to_stream( $source, $sink );

		fclose( $source );
		fclose( $sink );

		if ( false === $copied ) {
			@unlink( $temp );
			throw new Exception( 'zip_rebuild_failed', smliser__( 'The package could not be rearranged: a file could not be read.' ), [ 'status' => 500 ] );
		}

		return $temp;
	}
}
