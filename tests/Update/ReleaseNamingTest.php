<?php
/**
 * Release naming tests.
 *
 * Releases have no build targets: the update package is
 * "<slug>-<version>.zip", and a manifest's "target" may only be the
 * legacy "standalone" (still written for installations of 0.4.9 and
 * older) or absent.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Update;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Environments\Application\Release\ReleaseManifest;
use SmartLicenseServer\Environments\Application\Update\UpdateServer;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

final class ReleaseNamingTest extends TestCase {

	private string $dir;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-manifest-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir );
	}

	protected function tearDown() : void {
		@unlink( $this->dir . '/' . ReleaseManifest::FILE );
		@rmdir( $this->dir );
	}

	private function manifest( array $data ) : ReleaseManifest {
		file_put_contents( $this->dir . '/' . ReleaseManifest::FILE, json_encode( $data + [ 'name' => 'smart-license-server', 'version' => '1.0.0', 'files' => [] ] ) );

		$fs = ( new \ReflectionClass( FileSystem::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( FileSystem::class, 'adapter' ) )->setValue( $fs, new DirectFileSystem() );

		return ReleaseManifest::load( $fs, $this->dir );
	}

	public function test_package_name_has_no_target() : void {
		$this->assertSame( 'smart-license-server-1.2.0', UpdateServer::package_base( '1.2.0' ) );
	}

	public function test_legacy_target_is_supported() : void {
		$this->assertTrue( $this->manifest( [ 'target' => 'standalone' ] )->has_supported_target() );
	}

	public function test_missing_target_is_supported() : void {
		$manifest = $this->manifest( [] );

		$this->assertSame( '', $manifest->target );
		$this->assertTrue( $manifest->has_supported_target() );
	}

	public function test_other_targets_are_refused() : void {
		$this->assertFalse( $this->manifest( [ 'target' => 'wordpress' ] )->has_supported_target() );
	}
}
