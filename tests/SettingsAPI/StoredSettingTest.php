<?php
/**
 * AbstractSettings::stored() tells a saved setting from a cached default.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\SettingsAPI;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\SettingsAPI\Providers\AbstractSettings;

final class StoredSettingTest extends TestCase {

	private function storage() : AbstractSettings {
		return new class() extends AbstractSettings {
			/** @var array<string, mixed> */
			public array $rows = [];

			protected function do_get( string $key, $default = null ) {
				return $this->rows[ $key ] ?? $default;
			}

			protected function do_set( string $key, $value ) : bool {
				$this->rows[ $key ] = $value;
				return true;
			}

			protected function do_delete( string $key ) : bool {
				unset( $this->rows[ $key ] );
				return true;
			}

			protected function do_has( string $key ) : bool {
				return array_key_exists( $key, $this->rows );
			}

			protected function do_all( int $page, int $limit ) : array {
				return $this->rows;
			}

			protected function do_search( string $query, int $page, int $limit ) : array {
				return [];
			}
		};
	}

	public function test_a_cached_default_is_not_stored() : void {
		$storage = $this->storage();

		$this->assertSame( 'runtime', $storage->get( 'cache_default_adapter', 'runtime' ) );
		$this->assertTrue( $storage->has( 'cache_default_adapter' ), 'has() answers from the cache' );
		$this->assertFalse( $storage->stored( 'cache_default_adapter' ) );
	}

	public function test_a_saved_setting_is_stored() : void {
		$storage = $this->storage();

		$storage->get( 'cache_default_adapter', 'runtime' );
		$storage->set( 'cache_default_adapter', 'binaryfile' );

		$this->assertTrue( $storage->stored( 'cache_default_adapter' ) );
		$this->assertSame( 'binaryfile', $storage->get( 'cache_default_adapter', 'runtime' ) );

		$storage->delete( 'cache_default_adapter' );

		$this->assertFalse( $storage->stored( 'cache_default_adapter' ) );
	}
}
