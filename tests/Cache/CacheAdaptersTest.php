<?php
/**
 * The built-in cache adapters: registered, with an icon, and reported correctly.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Cache;

use Callismart\Cache\Adapters\BinaryFileCacheAdapter;
use Callismart\Cache\Adapters\CacheAdapterInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SmartLicenseServer\Cache\CacheAdapterRegistry;
use SmartLicenseServer\Cache\CacheProviderIcons;
use SmartLicenseServer\Core\PhpRequirements;

final class CacheAdaptersTest extends TestCase {

	/**
	 * IDs of the built-in adapters, by class.
	 *
	 * @return array<class-string<CacheAdapterInterface>, string>
	 */
	private function core_adapters() : array {
		$classes = ( new ReflectionProperty( CacheAdapterRegistry::class, 'core_adapters' ) )->getValue();
		$ids     = [];

		foreach ( $classes as $class ) {
			$ids[ $class ] = $class::get_id();
		}

		return $ids;
	}

	public function test_the_binary_file_adapter_is_built_in() : void {
		$this->assertSame( 'binaryfile', $this->core_adapters()[ BinaryFileCacheAdapter::class ] ?? null );
	}

	public function test_every_built_in_adapter_has_an_icon_file() : void {
		$icons = ( new ReflectionProperty( CacheProviderIcons::class, 'core_icons' ) )->getDefaultValue();
		$root  = dirname( __DIR__, 2 ) . '/assets/';

		foreach ( $this->core_adapters() as $id ) {
			$this->assertArrayHasKey( $id, $icons, $id );
			$this->assertFileExists( $root . $icons[ $id ], $id );
		}
	}

	public function test_adapters_without_an_extension_are_built_in_and_persistent() : void {
		$ids = $this->core_adapters();

		foreach ( PhpRequirements::CACHE_WITHOUT_EXTENSION as $id ) {
			$class = array_search( $id, $ids, true );

			$this->assertIsString( $class, "{$id} is registered" );
			$this->assertArrayNotHasKey( $id, PhpRequirements::CACHE_EXTENSIONS, $id );

			$adapter = new $class( sys_get_temp_dir() );
			$this->assertTrue( $adapter->is_supported(), $id );
			$this->assertTrue( $adapter->is_persistent(), $id );
		}
	}

	public function test_the_binary_file_adapter_is_built_in_the_cache_directory() : void {
		$dir = sys_get_temp_dir() . '/smliser-cache-' . bin2hex( random_bytes( 4 ) );

		defined( 'SMLISER_CACHE_DIR' ) || define( 'SMLISER_CACHE_DIR', $dir );
		defined( 'SMLISER_DIR_PERMISSION' ) || define( 'SMLISER_DIR_PERMISSION', 0755 );

		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Environment.php' );

		$this->assertMatchesRegularExpression(
			'/BinaryFileCacheAdapter::class,\s*fn \(\) : BinaryFileCacheAdapter => new BinaryFileCacheAdapter\(\s*base_dir: \\\\SMLISER_CACHE_DIR,/',
			$source
		);

		$schema = ( new BinaryFileCacheAdapter( SMLISER_CACHE_DIR, 'smliser-cache.bin' ) )->get_settings_schema();

		$this->assertSame( 'smliser-cache.bin', $schema['filename']['default'] );
		$this->assertSame( rtrim( SMLISER_CACHE_DIR, '/' ) . '/', $schema['cache_dir']['default'] );
	}
}
