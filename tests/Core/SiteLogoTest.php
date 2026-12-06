<?php
declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\SiteFavicon;
use SmartLicenseServer\Core\SiteLogo;
use SmartLicenseServer\Core\UploadedFile;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * The site logo (SiteLogo): what it accepts, and that without an upload the
 * site has no logo at all, rather than a made-up one.
 */
final class SiteLogoTest extends TestCase {

	private static string $root;

	private static FileSystem $fs;

	private static Settings $settings;

	private SiteLogo $logo;

	private SiteFavicon $favicon;

	public static function setUpBeforeClass() : void {
		if ( ! function_exists( 'imagepng' ) || ! function_exists( 'imagejpeg' ) ) {
			self::markTestSkipped( 'The GD extension (PNG and JPEG) is needed to build test images.' );
		}

		self::$root = sys_get_temp_dir() . '/smliser-logo-test-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( self::$root . 'uploads', 0755, true );

		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) . '/' );
		defined( 'SMLISER_UPLOAD_TMP_PREFIX' ) || define( 'SMLISER_UPLOAD_TMP_PREFIX', 'smliser_tmp_' );
		defined( 'SMLISER_FILE_PERMISSION' ) || define( 'SMLISER_FILE_PERMISSION', 0644 );
		defined( 'SMLISER_DIR_PERMISSION' ) || define( 'SMLISER_DIR_PERMISSION', 0755 );
		defined( 'SMLISER_UPLOADS_DIR' ) || define( 'SMLISER_UPLOADS_DIR', self::$root . 'uploads/' );

		self::$fs       = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
		self::$settings = Settings::instance( new SiteLogoTestStorage() );
	}

	public static function tearDownAfterClass() : void {
		if ( isset( self::$root ) && is_dir( self::$root ) ) {
			exec( 'rm -rf ' . escapeshellarg( self::$root ) );
		}
	}

	protected function setUp() : void {
		self::$settings->delete( Settings::SITE_LOGO );
		self::$settings->delete( Settings::SITE_FAVICON );

		$urls = $this->createStub( URLManagerInterface::class );
		$urls->method( 'uploads_url' )->willReturnCallback( static fn ( string $path = '' ) => new URL( 'https://example.test/uploads/' . $path ) );
		$urls->method( 'assets_url' )->willReturnCallback( static fn ( string $path = '', array $query = [] ) => new URL( 'https://example.test/assets/' . $path ) );

		$this->logo    = new SiteLogo( self::$settings, self::$fs, new URLManager( $urls ) );
		$this->favicon = new SiteFavicon( self::$settings, self::$fs, new URLManager( $urls ) );
	}

	public function test_no_logo_without_an_upload() : void {
		$this->assertFalse( $this->logo->is_custom() );
		$this->assertNull( $this->logo->url() );
	}

	public function test_accepts_png_and_jpeg() : void {
		$this->assertNull( $this->logo->validate( $this->upload( $this->image( 'png', 256, 256 ), 'logo.png' ) ) );
		$this->assertNull( $this->logo->validate( $this->upload( $this->image( 'jpeg', 256, 128 ), 'logo.jpg' ) ) );
		$this->assertSame( [ 'PNG', 'JPEG' ], $this->logo->type_labels() );
		$this->assertStringContainsString( '.jpeg', $this->logo->accept() );
	}

	public function test_rejects_svg_and_other_types() : void {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><script>alert(1)</script></svg>';

		$this->assertRejected( $this->upload( $svg, 'logo.svg' ), 415 );
		$this->assertRejected( $this->upload( $this->image( 'gif', 64, 64 ), 'logo.png', 'image/png' ), 415 );
	}

	public function test_rejects_sizes_out_of_range() : void {
		$this->assertRejected( $this->upload( $this->image( 'png', 16, 16 ), 'logo.png' ), 422 );
		$this->assertRejected( $this->upload( $this->image( 'png', SiteLogo::MAX_SIDE + 1, 64 ), 'logo.png' ), 422 );
	}

	public function test_stores_replaces_and_removes_the_logo() : void {
		$first = $this->logo->store( $this->upload( $this->image( 'png', 128, 128 ), 'logo.png' ) );

		$this->assertMatchesRegularExpression( '/^logo-[a-f0-9]{16}\.png$/', $first );
		$this->assertSame( 'https://example.test/uploads/site/' . $first, $this->logo->url()?->url() );

		$second = $this->logo->store( $this->upload( $this->image( 'jpeg', 200, 100 ), 'logo.jpeg' ) );

		$this->assertMatchesRegularExpression( '/^logo-[a-f0-9]{16}\.jpg$/', $second );
		$this->assertFileDoesNotExist( $this->logo->directory() . $first );
		$this->assertSame( 'image/jpeg', $this->logo->uploaded_mime_type() );

		$this->logo->remove();

		$this->assertFileDoesNotExist( $this->logo->directory() . $second );
		$this->assertNull( $this->logo->url() );
	}

	public function test_logo_and_favicon_are_kept_apart() : void {
		$logo    = $this->logo->store( $this->upload( $this->image( 'png', 128, 128 ), 'logo.png' ) );
		$favicon = $this->favicon->store( $this->upload( $this->image( 'png', 32, 32 ), 'icon.png' ) );

		// A favicon file name is not a logo, and the other way round.
		self::$settings->set( Settings::SITE_LOGO, $favicon );
		$this->assertNull( $this->logo->url() );

		self::$settings->set( Settings::SITE_LOGO, $logo );
		$this->favicon->remove();
		$this->assertFileExists( $this->logo->directory() . $logo );
		$this->assertTrue( $this->logo->is_custom() );
	}

	private function assertRejected( UploadedFile $file, int $status ) : void {
		$problem = $this->logo->validate( $file );

		$this->assertInstanceOf( RequestException::class, $problem );
		$this->assertSame( $status, $problem->get_error_data()['status'] ?? null, $problem->getMessage() );
	}

	private function upload( string $contents, string $name, string $type = 'application/octet-stream' ) : UploadedFile {
		$path = tempnam( self::$root, SMLISER_UPLOAD_TMP_PREFIX );
		file_put_contents( $path, $contents );

		return UploadedFile::from_array(
			[ 'name' => $name, 'type' => $type, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $contents ) ],
			'logo',
			self::$fs
		);
	}

	private function image( string $format, int $width, int $height ) : string {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 200, 80, 40 ) );
		imagesetpixel( $image, 0, 0, (int) imagecolorallocate( $image, $width % 256, $height % 256, 9 ) );

		ob_start();
		match ( $format ) {
			'jpeg'  => imagejpeg( $image ),
			'gif'   => imagegif( $image ),
			default => imagepng( $image ),
		};

		return (string) ob_get_clean();
	}
}

/**
 * Settings kept in memory for the test.
 */
final class SiteLogoTestStorage implements SettingsStorageInterface {

	/** @var array<string, mixed> */
	private array $values = [];

	public function get( string $key, $default = null ) {
		return $this->values[ $key ] ?? $default;
	}

	public function set( string $key, mixed $value ) : bool {
		$this->values[ $key ] = $value;
		return true;
	}

	public function delete( string $key ) : bool {
		unset( $this->values[ $key ] );
		return true;
	}

	public function has( string $key ) : bool {
		return array_key_exists( $key, $this->values );
	}

	public function all( int $page = 1, int $limit = 20 ) : array {
		return $this->values;
	}

	public function search( string $query, int $page, int $limit = 50 ) : array {
		return [];
	}
}
