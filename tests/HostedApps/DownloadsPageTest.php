<?php
/**
 * The public downloads page lists the package and artifacts through the existing download routes.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\HostedApps\ContentHandlers\RepositoryPages;

final class DownloadsPageTest extends TestCase {

	public function test_package_and_artifacts_become_rows() : void {
		$files = RepositoryPages::download_files(
			[
				[ 'slug' => 'main', 'size' => 2048, 'filename' => 'demo.zip' ],
				[ 'slug' => 'demo-cli', 'size' => 1536, 'filename' => 'demo-cli.tar.gz' ],
			],
			'https://example.test/downloads/software/demo.zip',
			static fn ( string $name ) : string => 'https://example.test/downloads/software/demo/artifacts/' . $name
		);

		$this->assertCount( 2, $files );
		$this->assertTrue( $files[0]['main'] );
		$this->assertSame( 'demo.zip', $files[0]['name'] );
		$this->assertSame( '2 KB', $files[0]['size'] );
		$this->assertSame( 'https://example.test/downloads/software/demo.zip', $files[0]['url'] );

		$this->assertFalse( $files[1]['main'] );
		$this->assertSame( 'demo-cli', $files[1]['label'] );
		$this->assertSame( '1.5 KB', $files[1]['size'] );
		$this->assertSame( 'https://example.test/downloads/software/demo/artifacts/demo-cli.tar.gz', $files[1]['url'] );
	}

	public function test_no_files_no_rows() : void {
		$this->assertSame( [], RepositoryPages::download_files( [], 'x', static fn ( string $n ) : string => $n ) );
	}
}
