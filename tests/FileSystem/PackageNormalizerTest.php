<?php
/**
 * Package normalizer tests.
 *
 * @package SmartLicenseServer\Tests
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\FileSystem;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\FileSystem\PackageNormalizer;
use ZipArchive;

final class PackageNormalizerTest extends TestCase {

	private string $dir;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-normalizer-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tearDown() : void {
		foreach ( glob( $this->dir . '/*' ) ?: [] as $file ) {
			unlink( $file );
		}

		rmdir( $this->dir );
	}

	public function test_a_package_already_right_is_left_as_it_is() : void {
		$zip    = $this->zip( [ 'acme/' => null, 'acme/readme.txt' => 'hi', 'acme/src/a.php' => '<?php' ] );
		$before = hash_file( 'sha256', $zip );
		$result = PackageNormalizer::normalize( $zip, 'acme', $this->dir );

		$this->assertFalse( $result['rebuilt'] );
		$this->assertSame( $zip, $result['path'] );
		$this->assertSame( 'acme', $result['from'] );
		$this->assertSame( $before, hash_file( 'sha256', $zip ) );
	}

	public function test_a_top_folder_with_another_name_is_renamed() : void {
		$zip    = $this->zip( [ 'acme-1.2.0/' => null, 'acme-1.2.0/readme.txt' => 'hi', 'acme-1.2.0/src/a.php' => '<?php echo 1;' ] );
		$result = PackageNormalizer::normalize( $zip, 'acme', $this->dir );

		$this->assertTrue( $result['rebuilt'] );
		$this->assertSame( 'acme-1.2.0', $result['from'] );
		$this->assertSame( [ 'acme/', 'acme/readme.txt', 'acme/src/', 'acme/src/a.php' ], $this->names( $result['path'] ) );
		$this->assertSame( '<?php echo 1;', $this->read( $result['path'], 'acme/src/a.php' ) );
	}

	public function test_files_at_the_root_are_moved_into_a_slug_folder() : void {
		$result = PackageNormalizer::normalize( $this->zip( [ 'readme.txt' => 'hi', 'src/a.php' => '<?php' ] ), 'acme', $this->dir );

		$this->assertTrue( $result['rebuilt'] );
		$this->assertNull( $result['from'] );
		$this->assertSame( [ 'acme/', 'acme/readme.txt', 'acme/src/', 'acme/src/a.php' ], $this->names( $result['path'] ) );
	}

	public function test_several_top_folders_are_moved_into_a_slug_folder() : void {
		$result = PackageNormalizer::normalize( $this->zip( [ 'src/a.php' => '<?php', 'assets/a.css' => 'a{}' ] ), 'acme', $this->dir );

		$this->assertSame( [ 'acme/', 'acme/src/', 'acme/src/a.php', 'acme/assets/', 'acme/assets/a.css' ], $this->names( $result['path'] ) );
	}

	public function test_archiver_clutter_is_dropped() : void {
		$zip = $this->zip( [
			'acme/readme.txt'               => 'hi',
			'acme/.DS_Store'                => 'x',
			'__MACOSX/acme/._readme.txt'    => 'x',
			'acme/assets/Thumbs.db'         => 'x',
			'acme/assets/logo.svg'          => '<svg/>',
		] );
		$result = PackageNormalizer::normalize( $zip, 'acme', $this->dir );

		$this->assertTrue( $result['rebuilt'] );
		$this->assertSame( [ 'acme/', 'acme/readme.txt', 'acme/assets/', 'acme/assets/logo.svg' ], $this->names( $result['path'] ) );
	}

	public function test_unix_permissions_survive_a_rebuild() : void {
		$zip = $this->zip( [ 'build/bin/run' => '#!/bin/sh' ] );
		$z   = new ZipArchive();
		$z->open( $zip );
		$z->setExternalAttributesName( 'build/bin/run', ZipArchive::OPSYS_UNIX, ( 0100755 << 16 ) );
		$z->close();

		$result = PackageNormalizer::normalize( $zip, 'acme', $this->dir );
		$out    = new ZipArchive();
		$out->open( $result['path'] );
		$out->getExternalAttributesName( 'acme/bin/run', $opsys, $attributes );
		$out->close();

		$this->assertSame( ZipArchive::OPSYS_UNIX, $opsys );
		$this->assertSame( 0755, ( $attributes >> 16 ) & 0777 );
	}

	public function test_a_path_leaving_the_package_is_refused() : void {
		$this->expect_code( 'zip_unsafe_path', fn() => PackageNormalizer::normalize( $this->zip( [ 'acme/../../evil.php' => '<?php' ] ), 'acme', $this->dir ) );
	}

	public function test_a_link_is_refused() : void {
		$zip = $this->zip( [ 'acme/link' => '/etc/passwd' ] );
		$z   = new ZipArchive();
		$z->open( $zip );
		$z->setExternalAttributesName( 'acme/link', ZipArchive::OPSYS_UNIX, ( 0120777 << 16 ) );
		$z->close();

		$this->expect_code( 'zip_link', fn() => PackageNormalizer::normalize( $zip, 'acme', $this->dir ) );
	}

	public function test_a_package_of_only_clutter_is_refused() : void {
		$this->expect_code( 'zip_empty', fn() => PackageNormalizer::normalize( $this->zip( [ '__MACOSX/x' => 'x', '.DS_Store' => 'x' ] ), 'acme', $this->dir ) );
	}

	/**
	 * @param array<string, ?string> $entries Name => contents; null for a folder.
	 */
	private function zip( array $entries ) : string {
		$path = $this->dir . '/in-' . bin2hex( random_bytes( 4 ) ) . '.zip';
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE );

		foreach ( $entries as $name => $contents ) {
			null === $contents ? $zip->addEmptyDir( rtrim( $name, '/' ) ) : $zip->addFromString( $name, $contents );
		}

		$zip->close();

		return $path;
	}

	/**
	 * @return list<string>
	 */
	private function names( string $path ) : array {
		$zip   = new ZipArchive();
		$zip->open( $path );
		$names = [];

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$names[] = (string) $zip->getNameIndex( $i );
		}

		$zip->close();

		return $names;
	}

	private function read( string $path, string $name ) : string {
		$zip = new ZipArchive();
		$zip->open( $path );
		$contents = (string) $zip->getFromName( $name );
		$zip->close();

		return $contents;
	}

	private function expect_code( string $code, callable $run ) : void {
		try {
			$run();
			$this->fail( 'Expected ' . $code );
		} catch ( Exception $e ) {
			$this->assertSame( $code, $e->get_error_code() );
			$this->assertSame( 400, $e->get_error_data()['status'] ?? null );
		}
	}
}
