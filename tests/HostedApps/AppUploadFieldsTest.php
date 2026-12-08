<?php
/**
 * Publishing a new app asks only for what it needs; the version is asked for
 * unless the package carries it.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SmartLicenseServer\Admin\ContentHandlers\RepositoryPage;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\FileSystem\SoftwareRepository;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\HostedApps\WPTheme;

final class AppUploadFieldsTest extends TestCase {

	private const CUSTOM_TYPE = 'test-upload-fields';

	public static function setUpBeforeClass() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		defined( 'SMLISER_UPLOAD_TMP_PREFIX' ) || define( 'SMLISER_UPLOAD_TMP_PREFIX', 'smliser_tmp_' );
	}

	protected function setUp() : void {
		HostedAppsRegistry::instance( new Container() )->register(
			self::CUSTOM_TYPE,
			[ 'class' => Software::class, 'directory_class' => SoftwareRepository::class ]
		);
	}

	protected function tearDown() : void {
		HostedAppsRegistry::instance()->remove( self::CUSTOM_TYPE );
	}

	public function test_only_wordpress_packages_carry_their_version() : void {
		$this->assertTrue( WPPlugin::version_from_package() );
		$this->assertTrue( WPTheme::version_from_package() );
		$this->assertFalse( Software::version_from_package() );
	}

	public function test_publishing_a_custom_type_asks_for_its_version() : void {
		$fields = $this->fields( self::CUSTOM_TYPE );

		$this->assertSame(
			[ 'app_name', 'app_version', 'app_author', 'app_author_url', 'app_owner_id', 'app_listed_on_repository', 'app_public_in_rest' ],
			array_keys( $fields )
		);
		$this->assertSame( '1', $fields['app_listed_on_repository']['input']['value'] );
		$this->assertSame( '1', $fields['app_public_in_rest']['input']['value'] );

		$attr = $fields['app_version']['input']['attr'];
		$this->assertArrayNotHasKey( 'readonly', $attr );
		$this->assertTrue( $attr['required'] );
	}

	public function test_publishing_a_wordpress_plugin_takes_the_version_from_the_package() : void {
		if ( ! HostedAppsRegistry::instance()->is_app_type_registered( 'wpplugin' ) ) {
			HostedAppsRegistry::instance()->register( 'wpplugin', [ 'class' => WPPlugin::class, 'directory_class' => SoftwareRepository::class ] );
		}

		$fields = $this->fields( 'wpplugin' );

		$this->assertArrayNotHasKey( 'app_version', $fields );
		$this->assertArrayNotHasKey( 'app_status', $fields );
	}

	/**
	 * The essential fields of the upload (no app) or edit page, by input name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function fields( string $type, ?AbstractHostedApp $app = null ) : array {
		$page   = ( new ReflectionClass( RepositoryPage::class ) )->newInstanceWithoutConstructor();
		$method = new ReflectionMethod( RepositoryPage::class, 'prepare_essential_app_fields' );
		$fields = $method->invoke( $page, new Request( [ 'type' => $type ], [], 'GET', '/' ), $app );

		return array_combine(
			array_map( static fn( array $field ) : string => $field['input']['name'], $fields ),
			$fields
		);
	}
}
