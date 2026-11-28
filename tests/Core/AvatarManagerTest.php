<?php
declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\AvatarManager;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\Security\Owner;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';

/**
 * Validation and storage of avatars (AvatarManager::validate(), store(), remove()),
 * as used for organization avatars in the client dashboard.
 *
 * Uploads are simulated with temporary files carrying SMLISER_UPLOAD_TMP_PREFIX,
 * the marker UploadedFile accepts for uploads parsed by the application itself.
 */
final class AvatarManagerTest extends TestCase {

	/** An organization's unique identifier (md5 of its slug). */
	private const ID = 'a3c65c2974270fd093ee8a9bf8ae7d0b';

	private static string $tmp;

	private static FileSystem $fs;

	private AvatarManager $avatars;

	public static function setUpBeforeClass() : void {
		if ( ! function_exists( 'imagepng' ) ) {
			self::markTestSkipped( 'The GD extension is needed to build test images.' );
		}

		self::$tmp = sys_get_temp_dir() . '/smliser-avatar-test-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( self::$tmp, 0755, true );

		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) . '/' );
		defined( 'SMLISER_UPLOAD_TMP_PREFIX' ) || define( 'SMLISER_UPLOAD_TMP_PREFIX', 'smliser_tmp_' );
		defined( 'SMLISER_FILE_PERMISSION' ) || define( 'SMLISER_FILE_PERMISSION', 0644 );
		defined( 'SMLISER_DIR_PERMISSION' ) || define( 'SMLISER_DIR_PERMISSION', 0755 );
		defined( 'SMLISER_UPLOADS_DIR' ) || define( 'SMLISER_UPLOADS_DIR', self::$tmp . 'uploads/' );

		self::$fs = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
	}

	public static function tearDownAfterClass() : void {
		foreach ( [ self::$tmp ?? '', defined( 'SMLISER_UPLOADS_DIR' ) ? SMLISER_UPLOADS_DIR . 'avatars' : '' ] as $dir ) {
			if ( '' !== $dir && is_dir( $dir ) ) {
				exec( 'rm -rf ' . escapeshellarg( $dir ) );
			}
		}
	}

	protected function setUp() : void {
		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'uploads_url' )->willReturnCallback( static fn ( string $path = '' ) => new URL( 'https://example.test/uploads/' . $path ) );
		$urls->method( 'assets_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) => new URL( 'https://example.test/assets/' . $path ) );

		$this->avatars = new AvatarManager( self::$fs, new URLManager( $urls ) );

		exec( 'rm -rf ' . escapeshellarg( $this->avatars->directory() ) );
		mkdir( $this->avatars->full_path( Owner::TYPE_ORGANIZATION ), 0755, true );
	}

	/*
	|------------
	| VALIDATION
	|------------
	*/

	public function test_accepts_png_jpeg_and_webp() : void {
		$this->assertNull( $this->avatars->validate( $this->upload( $this->image( 'png', 64, 64 ), 'logo.png' ) ) );
		$this->assertNull( $this->avatars->validate( $this->upload( $this->image( 'jpeg', 64, 64 ), 'logo.jpg' ) ) );

		if ( function_exists( 'imagewebp' ) ) {
			$this->assertNull( $this->avatars->validate( $this->upload( $this->image( 'webp', 64, 64 ), 'logo.webp' ) ) );
		}
	}

	public function test_rejects_an_svg_with_a_script() : void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><script>alert(document.cookie)</script><rect width="64" height="64"/></svg>';

		$this->assertRejected( $this->upload( $svg, 'logo.svg', 'image/svg+xml' ), 415 );
		// Named and typed like a PNG makes no difference.
		$this->assertRejected( $this->upload( $svg, 'logo.png', 'image/png' ), 415 );
	}

	public function test_rejects_other_types_by_content_not_by_name() : void {
		$this->assertRejected( $this->upload( '<!doctype html><script>alert(1)</script>', 'logo.png', 'image/png' ), 415 );
		$this->assertRejected( $this->upload( $this->image( 'gif', 64, 64 ), 'logo.png', 'image/png' ), 415 );
	}

	public function test_rejects_a_damaged_image() : void {
		$png = $this->image( 'png', 64, 64, true );

		// Cut off inside the header.
		$this->assertRejected( $this->upload( substr( $png, 0, 20 ), 'logo.png' ), 422 );
		// A valid header, but the pixel data is cut off.
		$this->assertRejected( $this->upload( substr( $png, 0, (int) ( strlen( $png ) * 0.6 ) ), 'logo.png' ), 422 );
	}

	public function test_rejects_a_damaged_jpeg() : void {
		$jpeg = $this->image( 'jpeg', 64, 64, true );

		$this->assertRejected( $this->upload( substr( $jpeg, 0, (int) ( strlen( $jpeg ) * 0.5 ) ), 'logo.jpg' ), 422 );
	}

	public function test_rejects_a_file_over_the_size_cap() : void {
		// Measured on disk, whatever size the client reports.
		$contents = $this->image( 'png', 64, 64 ) . random_bytes( AvatarManager::MAX_BYTES );

		$this->assertRejected( $this->upload( $contents, 'logo.png', 'image/png', 1024 ), 413 );
	}

	public function test_rejects_images_too_small_or_too_large() : void {
		$this->assertRejected( $this->upload( $this->image( 'png', 16, 16 ), 'logo.png' ), 422 );
		$this->assertRejected( $this->upload( $this->image( 'png', AvatarManager::MAX_SIDE + 1, 40 ), 'logo.png' ), 422 );
	}

	public function test_rejects_a_failed_upload_and_a_path_that_is_not_an_upload() : void {
		$failed = UploadedFile::from_array( [ 'name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0 ], 'avatar', self::$fs );
		$this->assertRejected( $failed, 400 );

		$path = self::$tmp . 'not-an-upload.png';
		file_put_contents( $path, $this->image( 'png', 64, 64 ) );
		$slipped = UploadedFile::from_array( [ 'name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize( $path ) ], 'avatar', self::$fs );
		$this->assertRejected( $slipped, 400 );
	}

	/*
	|---------
	| STORAGE
	|---------
	*/

	public function test_default_avatar_without_an_upload() : void {
		$this->assertFalse( $this->avatars->is_custom( Owner::TYPE_ORGANIZATION, self::ID ) );
		$this->assertSame( $this->avatars->default_url()->url(), $this->avatars->url( self::ID, Owner::TYPE_ORGANIZATION )->url() );
	}

	public function test_stores_replaces_and_removes_the_avatar() : void {
		$first = $this->avatars->store( $this->upload( $this->image( 'png', 64, 64 ), 'logo.png' ), Owner::TYPE_ORGANIZATION, self::ID );

		$this->assertMatchesRegularExpression( '/^' . self::ID . '-[a-f0-9]{16}\.png$/', $first );
		$this->assertFileExists( $this->path( $first ) );
		$this->assertTrue( $this->avatars->is_custom( Owner::TYPE_ORGANIZATION, self::ID ) );
		$this->assertSame( 'https://example.test/uploads/avatars/organizations/' . $first, $this->avatars->url( self::ID, Owner::TYPE_ORGANIZATION )->url() );

		$second = $this->avatars->store( $this->upload( $this->image( 'jpeg', 80, 80 ), 'logo.jpg' ), Owner::TYPE_ORGANIZATION, self::ID );

		$this->assertMatchesRegularExpression( '/^' . self::ID . '-[a-f0-9]{16}\.jpg$/', $second );
		$this->assertNotSame( $first, $second );
		$this->assertFileDoesNotExist( $this->path( $first ) );
		$this->assertSame( 'https://example.test/uploads/avatars/organizations/' . $second, $this->avatars->url( self::ID, Owner::TYPE_ORGANIZATION )->url() );

		$this->assertTrue( $this->avatars->remove( Owner::TYPE_ORGANIZATION, self::ID ) );
		$this->assertFileDoesNotExist( $this->path( $second ) );
		$this->assertFalse( $this->avatars->is_custom( Owner::TYPE_ORGANIZATION, self::ID ) );
		$this->assertSame( $this->avatars->default_url()->url(), $this->avatars->url( self::ID, Owner::TYPE_ORGANIZATION )->url() );
		$this->assertFalse( $this->avatars->remove( Owner::TYPE_ORGANIZATION, self::ID ) );
	}

	public function test_storing_the_same_image_again_keeps_it() : void {
		$png   = $this->image( 'png', 64, 64 );
		$first = $this->avatars->store( $this->upload( $png, 'logo.png' ), Owner::TYPE_ORGANIZATION, self::ID );
		$again = $this->avatars->store( $this->upload( $png, 'logo.png' ), Owner::TYPE_ORGANIZATION, self::ID );

		$this->assertSame( $first, $again );
		$this->assertFileExists( $this->path( $first ) );
	}

	public function test_a_refused_upload_keeps_the_current_avatar() : void {
		$stored = $this->avatars->store( $this->upload( $this->image( 'png', 64, 64 ), 'logo.png' ), Owner::TYPE_ORGANIZATION, self::ID );

		try {
			$this->avatars->store( $this->upload( '<svg xmlns="http://www.w3.org/2000/svg"/>', 'logo.svg' ), Owner::TYPE_ORGANIZATION, self::ID );
			$this->fail( 'An SVG was stored.' );
		} catch ( RequestException $e ) {
			$this->assertSame( 415, $e->get_error_data()['status'] ?? null );
		}

		$this->assertFileExists( $this->path( $stored ) );
		$this->assertSame( [ $stored ], $this->files() );
	}

	public function test_storing_replaces_an_avatar_uploaded_from_the_admin_dashboard() : void {
		// The admin dashboard keeps the avatar under the bare identifier.
		file_put_contents( $this->path( self::ID ), $this->image( 'png', 64, 64 ) );
		$this->assertSame( 'https://example.test/uploads/avatars/organizations/' . self::ID, $this->avatars->url( self::ID, Owner::TYPE_ORGANIZATION )->url() );

		$stored = $this->avatars->store( $this->upload( $this->image( 'png', 70, 70 ), 'logo.png' ), Owner::TYPE_ORGANIZATION, self::ID );

		$this->assertSame( [ $stored ], $this->files() );

		$this->avatars->remove( Owner::TYPE_ORGANIZATION, self::ID );
		$this->assertSame( [], $this->files() );
	}

	public function test_renaming_moves_a_stored_avatar() : void {
		$to     = md5( 'renamed' );
		$stored = $this->avatars->store( $this->upload( $this->image( 'png', 64, 64 ), 'logo.png' ), Owner::TYPE_ORGANIZATION, self::ID );

		$this->assertTrue( $this->avatars->rename( Owner::TYPE_ORGANIZATION, self::ID, $to ) );
		$this->assertFalse( $this->avatars->is_custom( Owner::TYPE_ORGANIZATION, self::ID ) );
		$this->assertSame( [ $to . substr( $stored, strlen( self::ID ) ) ], $this->files() );
	}

	public function test_refuses_an_identifier_that_is_not_one() : void {
		$this->expectException( RequestException::class );

		$this->avatars->store( $this->upload( $this->image( 'png', 64, 64 ), 'logo.png' ), Owner::TYPE_ORGANIZATION, '../users/x' );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	private function assertRejected( UploadedFile $file, int $status ) : void {
		$problem = $this->avatars->validate( $file );

		$this->assertInstanceOf( RequestException::class, $problem );
		$this->assertSame( $status, $problem->get_error_data()['status'] ?? null, $problem->getMessage() );
		$this->assertSame( AvatarManager::UPLOAD_FIELD, $problem->get_error_data()['field_id'] ?? null );
	}

	private function path( string $name ) : string {
		return $this->avatars->full_path( Owner::TYPE_ORGANIZATION, $name );
	}

	/**
	 * @return list<string> The organization avatar files on disk.
	 */
	private function files() : array {
		return array_values( array_diff( scandir( $this->avatars->full_path( Owner::TYPE_ORGANIZATION ) ) ?: [], [ '.', '..' ] ) );
	}

	private function upload( string $contents, string $name, string $type = 'application/octet-stream', ?int $reported_size = null ) : UploadedFile {
		$path = tempnam( self::$tmp, SMLISER_UPLOAD_TMP_PREFIX );
		file_put_contents( $path, $contents );

		return UploadedFile::from_array(
			[
				'name'     => $name,
				'type'     => $type,
				'tmp_name' => $path,
				'error'    => UPLOAD_ERR_OK,
				'size'     => $reported_size ?? strlen( $contents ),
			],
			'avatar',
			self::$fs
		);
	}

	/**
	 * An image of a format, optionally full of noise (so it compresses badly
	 * and its pixel data is most of the file).
	 */
	private function image( string $format, int $width, int $height, bool $noise = false ) : string {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 30, 120, 200 ) );
		// A pixel that depends on the size, so different sizes have different checksums.
		imagesetpixel( $image, 0, 0, (int) imagecolorallocate( $image, $width % 256, $height % 256, 7 ) );

		if ( $noise ) {
			for ( $x = 0; $x < $width; $x++ ) {
				for ( $y = 0; $y < $height; $y++ ) {
					imagesetpixel( $image, $x, $y, (int) imagecolorallocate( $image, random_int( 0, 255 ), random_int( 0, 255 ), random_int( 0, 255 ) ) );
				}
			}
		}

		ob_start();
		match ( $format ) {
			'jpeg'  => imagejpeg( $image, null, 95 ),
			'webp'  => imagewebp( $image ),
			'gif'   => imagegif( $image ),
			default => imagepng( $image ),
		};

		return (string) ob_get_clean();
	}
}
