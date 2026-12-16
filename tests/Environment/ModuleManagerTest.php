<?php
/**
 * Module manager recovery and development-mode tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Boot\BootModeResolver;
use SmartLicenseServer\Environments\Application\Boot\ExtensionBootstrapper;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Boot\MaintenanceFlag;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\Environments\Application\Theming\ThemeException;
use SmartLicenseServer\Environments\Application\Theming\ThemeManager;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

final class ModuleManagerTest extends TestCase {

	private string $dir;

	private FileSystem $fs;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-modules-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/extensions', 0755, true );
		mkdir( $this->dir . '/themes/default/templates', 0755, true );

		$this->fs = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
		$this->write(
			$this->dir . '/themes/default/theme.json',
			(string) json_encode(
				[
					'slug'    => 'default',
					'name'    => 'Default',
					'version' => '1.0.0',
				]
			)
		);
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	public function test_missing_enabled_extensions_are_removed_before_resolution() : void {
		$this->write( $this->dir . '/extensions.json', "{\n    \"enabled\": [\"removed-extension\"]\n}\n" );

		$manager = new ExtensionManager(
			$this->fs,
			$this->dir . '/extensions',
			$this->dir . '/extensions.json',
			'1.0.0'
		);

		$this->assertSame( [ 'load' => [], 'skipped' => [] ], $manager->resolve() );
		$this->assertSame( [ 'enabled' => [] ], json_decode( file_get_contents( $this->dir . '/extensions.json' ), true ) );
	}

	public function test_extension_registration_errors_are_rethrown_in_development() : void {
		$this->write(
			$this->dir . '/extensions/broken/extension.json',
			(string) json_encode(
				[
					'slug'      => 'broken',
					'name'      => 'Broken',
					'version'   => '1.0.0',
					'entry'     => 'ModuleManagerTest\\BrokenEntry',
					'namespace' => 'ModuleManagerTest\\',
				]
			)
		);
		$this->write(
			$this->dir . '/extensions/broken/src/BrokenEntry.php',
			"<?php\nnamespace ModuleManagerTest;\nuse SmartLicenseServer\\Core\\Container\\Container;\nfinal class BrokenEntry implements \\SmartLicenseServer\\Environments\\Application\\Extensions\\ExtensionInterface {\n\tpublic function register( Container \$container ) : void { throw new \\RuntimeException( 'broken registration' ); }\n\tpublic function boot( Container \$container ) : void {}\n}\n"
		);
		$this->write( $this->dir . '/extensions.json', '{"enabled":["broken"]}' );
		$this->write( $this->dir . '/state.json', '{"installed_at":"2026-01-01T00:00:00+00:00"}' );

		$manager = new ExtensionManager(
			$this->fs,
			$this->dir . '/extensions',
			$this->dir . '/extensions.json',
			'1.0.0'
		);
		$container = new Container();
		$container->set( ExtensionManager::class, $manager );
		$bootstrapper = new ExtensionBootstrapper(
			new BootModeResolver(
				new InstallationState( $this->fs, $this->dir . '/state.json' ),
				new MaintenanceFlag( $this->fs, $this->dir . '/maintenance.json' )
			),
			$this->settings( 'development' )
		);

		$this->expectExceptionMessage( 'broken registration' );
		$bootstrapper->register( $container );
	}

	public function test_missing_active_themes_are_removed_even_when_development_rethrows() : void {
		$this->write( $this->dir . '/themes/theme.json', '{"active":"removed-theme"}' );

		$manager = new ThemeManager(
			$this->fs,
			$this->dir . '/themes/default',
			$this->dir . '/themes',
			$this->dir . '/themes/theme.json',
			'1.0.0',
			$this->settings( 'development' )
		);

		$this->expectException( ThemeException::class );

		try {
			$manager->active();
		} finally {
			$this->assertFileDoesNotExist( $this->dir . '/themes/theme.json' );
		}
	}

	private function settings( string $mode ) : Settings {
		$settings = ( new ReflectionClass( Settings::class ) )->newInstanceWithoutConstructor();
		$adapter  = new ReflectionProperty( Settings::class, 'adapter' );
		$storage  = new ModuleManagerTestStorage();
		$storage->values[ Settings::ENVIRONMENT_MODE ] = $mode;
		$adapter->setValue( $settings, $storage );

		return $settings;
	}

	private function write( string $file, string $contents ) : void {
		if ( ! is_dir( dirname( $file ) ) ) {
			mkdir( dirname( $file ), 0755, true );
		}

		file_put_contents( $file, $contents );
	}
}

final class ModuleManagerTestStorage implements SettingsStorageInterface {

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
