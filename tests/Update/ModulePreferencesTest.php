<?php
/**
 * Module preferences tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Update;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use SmartLicenseServer\Environments\Application\Update\ModuleLicense;
use SmartLicenseServer\Environments\Application\Update\ModulePreferences;
use SmartLicenseServer\RuntimeConfig;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

final class ModulePreferencesTest extends TestCase {

	public function test_license_is_encrypted_and_scoped_to_its_module() : void {
		$storage = new ModulePreferencesTestStorage();
		$preferences = new ModulePreferences( $this->settings( $storage ), new RuntimeConfig( [
			'secret' => 'test-application-secret',
			'salt'   => 'test-application-salt',
		] ) );
		$license = new ModuleLicense( 'private-license-key', 'service-123' );

		$preferences->save_license( 'extension', 'example', $license );

		$this->assertStringNotContainsString( $license->license_key, reset( $storage->values ) );
		$this->assertSame( $license->license_key, $preferences->license( 'extension', 'example' )?->license_key );
		$this->assertNull( $preferences->license( 'theme', 'example' ) );
		$this->assertTrue( $preferences->has_license( 'extension', 'example' ) );

		$preferences->delete_license( 'extension', 'example' );
		$this->assertFalse( $preferences->has_license( 'extension', 'example' ) );
	}

	public function test_automatic_update_choice_is_stored_per_module() : void {
		$preferences = new ModulePreferences( $this->settings( new ModulePreferencesTestStorage() ), new RuntimeConfig( [
			'secret' => 'test-application-secret',
			'salt'   => 'test-application-salt',
		] ) );

		$preferences->set_automatic_updates( 'theme', 'example', true );

		$this->assertTrue( $preferences->automatic_updates( 'theme', 'example' ) );
		$this->assertFalse( $preferences->automatic_updates( 'extension', 'example' ) );
		$preferences->set_automatic_updates( 'theme', 'example', false );
		$this->assertFalse( $preferences->automatic_updates( 'theme', 'example' ) );
	}

	private function settings( SettingsStorageInterface $storage ) : Settings {
		$settings = ( new ReflectionClass( Settings::class ) )->newInstanceWithoutConstructor();
		$adapter = new ReflectionProperty( Settings::class, 'adapter' );
		$adapter->setValue( $settings, $storage );

		return $settings;
	}
}

final class ModulePreferencesTestStorage implements SettingsStorageInterface {

	/** @var array<string, mixed> */
	public array $values = [];

	public function get( string $key, $default = null ) : mixed {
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
