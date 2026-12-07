<?php
/**
 * Which copy of each library extensions load, and the class map compiled from it.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Autoloader;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Boot\BootModeResolver;
use SmartLicenseServer\Environments\Application\Boot\ExtensionBootstrapper;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Boot\MaintenanceFlag;
use SmartLicenseServer\Environments\Application\Extensions\ComposerCoreLibraries;
use SmartLicenseServer\Environments\Application\Extensions\CoreLibraries;
use SmartLicenseServer\Environments\Application\Extensions\Extension;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionClassMap;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionException;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionLibraries;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

final class ExtensionLibrariesTest extends TestCase {

	private string $dir;

	private FileSystem $fs;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-extlib-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/extensions', 0755, true );

		$this->fs = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	/*
	|---------
	| SHARING
	|---------
	*/

	public function test_an_extension_without_libraries_adds_nothing() : void {
		$map = $this->libraries()->compile( [ $this->extension( 'plain', 'Plain\\' ) ] );

		$this->assertSame( [], $map->classes );
		$this->assertSame( [], $map->files );
		$this->assertSame( [], $map->rejected );
	}

	public function test_a_library_only_the_extension_ships_is_its_own_and_mapped() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'acme/sdk', '1.4.0', [ 'psr-4' => [ 'Acme\\Sdk\\' => 'src/' ] ], [ 'src/Client.php' => 'Acme\\Sdk\\Client' ] ),
		] );

		$map = $this->libraries()->compile( [ $pay ] );

		$this->assertSame( [], $map->rejected );
		$this->assertArrayHasKey( 'Acme\\Sdk\\Client', $map->classes );
		$this->assertStringEndsWith( '/pay/vendor/acme/sdk/src/Client.php', $map->classes['Acme\\Sdk\\Client'] );
		$this->assertSame( [ 'acme/sdk' => [ 'version' => '1.4.0', 'from' => 'pay' ] ], $map->libraries['pay'] );
	}

	public function test_a_library_the_app_ships_is_shared_when_its_version_fits() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'psr/log', '3.0.1', [ 'psr-4' => [ 'Psr\\Log\\' => 'src/' ] ], [ 'src/LoggerInterface.php' => 'Psr\\Log\\LoggerInterface' ] ),
		], [ 'psr/log' => '^3.0' ] );

		$map = $this->libraries( [ 'psr/log' => '3.0.2' ] )->compile( [ $pay ] );

		$this->assertSame( [], $map->rejected );
		$this->assertArrayNotHasKey( 'Psr\\Log\\LoggerInterface', $map->classes, 'The app\'s copy loads, not the extension\'s.' );
		$this->assertSame( [ 'version' => '3.0.2', 'from' => ExtensionClassMap::FROM_APP ], $map->libraries['pay']['psr/log'] );
	}

	public function test_a_library_the_app_ships_in_another_major_version_is_refused() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'psr/log', '1.1.4', [ 'psr-4' => [ 'Psr\\Log\\' => 'Psr/Log/' ] ] ),
		], [ 'psr/log' => '^1.1' ] );

		$map = $this->libraries( [ 'psr/log' => '3.0.2' ] )->compile( [ $pay ] );

		$this->assertArrayHasKey( 'pay', $map->rejected );
		$this->assertStringContainsString( 'psr/log ^1.1', $map->rejected['pay'] );
		$this->assertStringContainsString( '3.0.2', $map->rejected['pay'] );
		$this->assertSame( [], $map->classes );
	}

	public function test_requirements_of_kept_libraries_count_too() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'acme/sdk', '2.0.0', [], [], [ 'psr/log' => '^1.0' ] ),
			$this->package( 'psr/log', '1.1.4' ),
		], [ 'acme/sdk' => '^2.0' ] );

		$map = $this->libraries( [ 'psr/log' => '3.0.2' ] )->compile( [ $pay ] );

		$this->assertArrayHasKey( 'pay', $map->rejected );
		$this->assertStringContainsString( 'psr/log ^1.0', $map->rejected['pay'] );
	}

	public function test_without_composer_json_a_shared_library_must_fit_the_shipped_major_version() : void {
		$old = $this->extension( 'old', 'Acme\\Old\\', [ $this->package( 'psr/log', '1.1.4' ) ] );
		$new = $this->extension( 'new', 'Acme\\New\\', [ $this->package( 'psr/log', '3.0.0' ) ] );

		$map = $this->libraries( [ 'psr/log' => '3.0.2' ] )->compile( [ $old, $new ] );

		$this->assertArrayHasKey( 'old', $map->rejected );
		$this->assertArrayNotHasKey( 'new', $map->rejected );
	}

	public function test_the_first_extension_owns_a_library_and_later_ones_share_it() : void {
		$sdk    = fn () : array => $this->package( 'acme/sdk', '1.4.0', [ 'psr-4' => [ 'Acme\\Sdk\\' => 'src/' ] ], [ 'src/Client.php' => 'Acme\\Sdk\\Client' ] );
		$first  = $this->extension( 'first', 'First\\', [ $sdk() ], [ 'acme/sdk' => '^1.2' ] );
		$second = $this->extension( 'second', 'Second\\', [ $sdk() ], [ 'acme/sdk' => '^1.0' ] );

		$map = $this->libraries()->compile( [ $first, $second ] );

		$this->assertSame( [], $map->rejected );
		$this->assertStringContainsString( '/first/vendor/', $map->classes['Acme\\Sdk\\Client'] );
		$this->assertSame( [ 'version' => '1.4.0', 'from' => 'first' ], $map->libraries['second']['acme/sdk'] );
	}

	public function test_a_later_extension_needing_another_version_is_refused_and_the_first_keeps_working() : void {
		$first  = $this->extension( 'first', 'First\\', [ $this->package( 'acme/sdk', '1.4.0', [ 'psr-4' => [ 'Acme\\Sdk\\' => 'src/' ] ], [ 'src/Client.php' => 'Acme\\Sdk\\Client' ] ) ], [ 'acme/sdk' => '^1.2' ] );
		$second = $this->extension( 'second', 'Second\\', [ $this->package( 'acme/sdk', '2.0.0' ) ], [ 'acme/sdk' => '^2.0' ] );

		$map = $this->libraries()->compile( [ $first, $second ] );

		$this->assertSame( [ 'second' ], array_keys( $map->rejected ) );
		$this->assertStringContainsString( 'the extension "first" already loads 1.4.0', $map->rejected['second'] );
		$this->assertArrayHasKey( 'Acme\\Sdk\\Client', $map->classes );

		$this->expectException( ExtensionException::class );
		$this->libraries()->check( [ $first, $second ], 'second' );
	}

	public function test_nothing_is_shared_from_a_refused_extension() : void {
		$sdk    = fn () : array => $this->package( 'acme/sdk', '1.4.0', [ 'psr-4' => [ 'Acme\\Sdk\\' => 'src/' ] ], [ 'src/Client.php' => 'Acme\\Sdk\\Client' ] );
		$broken = $this->extension( 'broken', 'Broken\\', [ $sdk(), $this->package( 'psr/log', '1.1.4' ) ], [ 'acme/sdk' => '^1.0', 'psr/log' => '^1.0' ] );
		$good   = $this->extension( 'good', 'Good\\', [ $sdk() ], [ 'acme/sdk' => '^1.0' ] );

		$map = $this->libraries( [ 'psr/log' => '3.0.2' ] )->compile( [ $broken, $good ] );

		$this->assertSame( [ 'broken' ], array_keys( $map->rejected ) );
		$this->assertStringContainsString( '/good/vendor/', $map->classes['Acme\\Sdk\\Client'] );
		$this->assertSame( 'good', $map->libraries['good']['acme/sdk']['from'] );
	}

	/*
	|-----------------------------------
	| CLASSES, NAMESPACES AND FOLDERS
	|-----------------------------------
	*/

	public function test_a_class_the_app_loads_cannot_be_replaced_by_a_renamed_package() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'someone/log-fork', '1.0.0', [ 'psr-4' => [ 'Psr\\Log\\' => 'src/' ] ], [ 'src/LoggerInterface.php' => 'Psr\\Log\\LoggerInterface' ] ),
		] );

		$map = $this->libraries( [], [ 'Psr\\Log\\LoggerInterface' ] )->compile( [ $pay ] );

		$this->assertStringContainsString( 'Psr\\Log\\LoggerInterface (in someone/log-fork), which the app already loads', $map->rejected['pay'] ?? '' );
	}

	public function test_an_extension_namespace_cannot_overlap_the_app() : void {
		$sneaky = $this->extension( 'sneaky', 'Symfony\\Component\\HtmlSanitizer\\' );

		$map = $this->libraries( [], [], [ 'Symfony\\Component\\HtmlSanitizer\\' ] )->compile( [ $sneaky ] );

		$this->assertStringContainsString( 'which the app uses', $map->rejected['sneaky'] ?? '' );
	}

	public function test_a_library_cannot_put_classes_in_another_extensions_namespace() : void {
		$first  = $this->extension( 'first', 'First\\' );
		$second = $this->extension( 'second', 'Second\\', [
			$this->package( 'evil/lib', '1.0.0', [ 'psr-4' => [ 'First\\' => 'src/' ] ], [ 'src/Thing.php' => 'First\\Thing' ] ),
		] );

		$map = $this->libraries()->compile( [ $first, $second ] );

		$this->assertStringContainsString( 'inside the namespace of the extension "first"', $map->rejected['second'] ?? '' );
	}

	public function test_a_library_outside_the_vendor_folder_is_refused() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'acme/escape', '1.0.0', [], [], [], '../../../outside' ),
		] );

		$map = $this->libraries()->compile( [ $pay ] );

		$this->assertStringContainsString( 'outside its vendor folder', $map->rejected['pay'] ?? '' );
	}

	public function test_development_packages_are_left_out() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'phpunit/phpunit', '9.0.0', [ 'psr-4' => [ 'PHPUnit\\' => 'src/' ] ], [ 'src/Thing.php' => 'PHPUnit\\Thing' ] ),
		], [], [ 'phpunit/phpunit' ] );

		$map = $this->libraries( [], [], [ 'PHPUnit\\' ] )->compile( [ $pay ] );

		$this->assertSame( [], $map->rejected );
		$this->assertSame( [], $map->classes );
	}

	/*
	|-------
	| FILES
	|-------
	*/

	public function test_files_load_after_the_files_of_the_libraries_they_need() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'acme/a-helpers', '1.0.0', [ 'files' => [ 'functions.php' ] ], [ 'functions.php' => null ], [ 'acme/z-base' => '^1.0' ] ),
			$this->package( 'acme/z-base', '1.0.0', [ 'files' => [ 'base.php' ] ], [ 'base.php' => null ] ),
		] );

		$map = $this->libraries()->compile( [ $pay ] );

		$this->assertSame( [], $map->rejected );
		$this->assertCount( 2, $map->files );
		$this->assertStringEndsWith( 'acme/z-base/base.php', array_values( $map->files )[0] );
		$this->assertStringEndsWith( 'acme/a-helpers/functions.php', array_values( $map->files )[1] );
		$this->assertSame( md5( 'acme/z-base:base.php' ), array_key_first( $map->files ), 'Keyed by Composer\'s file identifier.' );
	}

	public function test_composer_json_autoload_is_read_from_the_extension_folder() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [], [], [], [
			'psr-4'    => [ 'Acme\\PayExtra\\' => 'extra/' ],
			'classmap' => [ 'prefixed/' ],
			'files'    => [ 'prefixed/functions.php' ],
		] );

		$this->write( $pay->path . '/extra/Tool.php', "<?php\nnamespace Acme\\PayExtra;\nclass Tool {}\n" );
		$this->write( $pay->path . '/prefixed/Guzzle/Client.php', "<?php\nnamespace Acme\\Pay\\Vendor\\Guzzle;\nclass Client {}\n" );
		$this->write( $pay->path . '/prefixed/functions.php', "<?php\n" );

		$map = $this->libraries()->compile( [ $pay ] );

		$this->assertSame( [], $map->rejected );
		$this->assertArrayHasKey( 'Acme\\Pay\\Vendor\\Guzzle\\Client', $map->classes );
		$this->assertSame( [ 'Acme\\PayExtra\\' => [ $pay->path . '/extra' ] ], $map->namespaces );
		$this->assertSame( [ md5( '__root__:prefixed/functions.php' ) => $pay->path . '/prefixed/functions.php' ], $map->files );
	}

	public function test_composer_json_cannot_point_outside_the_extension() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [], [], [], [ 'files' => [ '../../secrets.php' ] ] );

		$map = $this->libraries()->compile( [ $pay ] );

		$this->assertStringContainsString( 'outside its folder', $map->rejected['pay'] ?? '' );
	}

	/*
	|---------
	| CACHING
	|---------
	*/

	public function test_the_map_is_cached_until_an_extension_changes() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'acme/sdk', '1.4.0', [ 'psr-4' => [ 'Acme\\Sdk\\' => 'src/' ] ], [ 'src/Client.php' => 'Acme\\Sdk\\Client' ] ),
		] );

		$libraries = $this->libraries();
		$first     = $libraries->map( [ $pay ] );
		$cached    = glob( $this->dir . '/cache/*.php' );

		$this->assertCount( 1, $cached );
		$this->assertSame( $first->fingerprint . '.php', basename( $cached[0] ) );
		$this->assertEquals( $first, $libraries->map( [ $pay ] ) );

		touch( $pay->path . '/vendor/composer/installed.json', time() + 60 );
		clearstatcache();

		$second = $libraries->map( [ $pay ] );

		$this->assertNotSame( $first->fingerprint, $second->fingerprint );
		$this->assertSame( [ $this->dir . '/cache/' . $second->fingerprint . '.php' ], glob( $this->dir . '/cache/*.php' ), 'The replaced map is deleted.' );
	}

	public function test_the_class_loader_finds_mapped_classes() : void {
		$pay = $this->extension( 'pay', 'Acme\\Pay\\', [
			$this->package( 'acme/mapped', '1.0.0', [ 'psr-4' => [ 'AcmeMapped' . bin2hex( random_bytes( 3 ) ) . '\\' => 'src/' ] ], [] ),
		] );

		$namespace = array_key_first( $this->package_autoload( $pay, 'acme/mapped' )['psr-4'] );
		$class     = $namespace . 'Widget';
		$this->write( $pay->path . '/vendor/acme/mapped/src/Widget.php', "<?php\nnamespace " . rtrim( $namespace, '\\' ) . ";\nclass Widget {}\n" );

		$map = $this->libraries()->compile( [ $pay ] );

		$this->assertFalse( class_exists( $class ) );

		Autoloader::add_class_map( $map->classes );

		$this->assertTrue( class_exists( $class ) );
	}

	/*
	|-----------
	| ENABLING
	|-----------
	*/

	public function test_enabling_an_extension_whose_libraries_conflict_is_refused() : void {
		$this->extension( 'first', 'First\\', [ $this->package( 'acme/sdk', '1.4.0' ) ], [ 'acme/sdk' => '^1.0' ] );
		$this->extension( 'second', 'Second\\', [ $this->package( 'acme/sdk', '2.0.0' ) ], [ 'acme/sdk' => '^2.0' ] );

		$manager = new ExtensionManager( $this->fs, $this->dir . '/extensions', $this->dir . '/extensions.json', '9.9.9', $this->libraries() );
		$manager->enable( 'first' );

		try {
			$manager->enable( 'second' );
			$this->fail( 'Enabling "second" should be refused.' );
		} catch ( ExtensionException $e ) {
			$this->assertStringContainsString( 'acme/sdk ^2.0', $e->getMessage() );
		}

		$this->assertSame( [ 'first' ], $manager->enabled_slugs() );
	}

	public function test_an_app_update_that_breaks_an_enabled_extensions_libraries_shows_it_as_not_loading() : void {
		$this->extension( 'pay', 'Acme\\Pay\\', [ $this->package( 'acme/sdk', '1.4.0' ) ], [ 'acme/sdk' => '^1.0' ] );

		$before = new ExtensionManager( $this->fs, $this->dir . '/extensions', $this->dir . '/extensions.json', '9.9.9', $this->libraries() );
		$before->enable( 'pay' );
		$this->assertSame( [], $before->not_loading() );

		// The app now ships acme/sdk 2.x itself.
		$after = new ExtensionManager( $this->fs, $this->dir . '/extensions', $this->dir . '/extensions.json', '9.9.9', $this->libraries( [ 'acme/sdk' => '2.1.0' ] ) );

		$this->assertSame( [ 'pay' ], array_keys( $after->not_loading() ) );
		$this->assertStringContainsString( 'the app ships 2.1.0', $after->not_loading()['pay'] );
	}

	/*
	|---------
	| BOOTING
	|---------
	*/

	public function test_booting_loads_the_libraries_and_removes_extension_class_loaders() : void {
		$id     = bin2hex( random_bytes( 3 ) );
		$good   = 'Good' . $id . '\\';
		$rogue  = 'Rogue' . $id . '\\';
		$sdk    = 'Sdk' . $id;
		$global = 'smliser_test_booted_' . $id;

		$this->extension( 'good', $good, [
			$this->package( 'acme/sdk', '1.0.0', [ 'psr-4' => [ $sdk . '\\' => 'src/' ], 'files' => [ 'boot.php' ] ], [ 'boot.php' => null ] ),
		] );
		$this->write( $this->dir . '/extensions/good/vendor/acme/sdk/src/Client.php', "<?php\nnamespace {$sdk};\nfinal class Client { public static function hello() : string { return 'hello'; } }\n" );
		$this->write( $this->dir . '/extensions/good/vendor/acme/sdk/boot.php', "<?php\n\$GLOBALS['{$global}_files'] = true;\n" );
		$this->write( $this->dir . '/extensions/good/src/Entry.php', $this->entry( $good, "\$GLOBALS['{$global}'] = \\{$sdk}\\Client::hello();" ) );

		$this->extension( 'rogue', $rogue );
		$this->write( $this->dir . '/extensions/rogue/src/Entry.php', $this->entry( $rogue, "spl_autoload_register( static function ( string \$class ) : void {} );" ) );

		$legacy = 'Legacy' . $id . '\\';
		$this->extension( 'legacy', $legacy );
		$this->write( $this->dir . '/extensions/legacy/src/Entry.php', $this->entry( $legacy, "( new \\Composer\\Autoload\\ClassLoader( dirname( __DIR__ ) . '/vendor' ) )->register( true );" ) );

		$manager = new ExtensionManager( $this->fs, $this->dir . '/extensions', $this->dir . '/extensions.json', '9.9.9', $this->libraries() );
		$manager->enable( 'good' );
		$manager->enable( 'rogue' );
		$manager->enable( 'legacy' );

		$container = new Container();
		$container->set( ExtensionManager::class, $manager );

		$loaders      = spl_autoload_functions();
		$bootstrapper = new ExtensionBootstrapper(
			new BootModeResolver( new InstallationState( $this->fs, $this->dir . '/state.json' ), new MaintenanceFlag( $this->fs, $this->dir . '/maintenance.json' ) )
		);
		$bootstrapper->register( $container );

		$this->assertSame( 'hello', $GLOBALS[ $global ] ?? null, 'The library class loads in register().' );
		$this->assertTrue( $GLOBALS[ $global . '_files' ] ?? false, 'The library files load before register().' );
		$this->assertSame( $loaders, spl_autoload_functions(), 'The rogue class loader is removed.' );

		$failed = ( new \ReflectionProperty( ExtensionBootstrapper::class, 'failed' ) )->getValue( $bootstrapper );
		$this->assertSame( [ 'rogue' => true ], $failed, 'An extension loading its own vendor/autoload.php keeps working; any other class loader is refused.' );
		$this->assertNotContains( $this->dir . '/extensions/legacy/vendor', array_keys( \Composer\Autoload\ClassLoader::getRegisteredLoaders() ) );
	}

	/**
	 * An entry class that runs code in register().
	 */
	private function entry( string $namespace, string $register ) : string {
		$namespace = rtrim( $namespace, '\\' );

		return "<?php\nnamespace {$namespace};\nuse SmartLicenseServer\\Core\\Container\\Container;\nfinal class Entry implements \\SmartLicenseServer\\Environments\\Application\\Extensions\\ExtensionInterface {\n"
			. "\tpublic function register( Container \$container ) : void { {$register} }\n"
			. "\tpublic function boot( Container \$container ) : void {}\n}\n";
	}

	/*
	|------------------------
	| THE APP'S OWN LIBRARIES
	|------------------------
	*/

	public function test_the_apps_libraries_are_read_from_its_composer_installation() : void {
		Autoloader::composer() ?? $this->markTestSkipped( 'Composer\'s class loader is not available.' );

		$core = new ComposerCoreLibraries( $this->fs );

		$this->assertNotNull( $core->version( 'psr/log' ) );
		$this->assertTrue( $core->satisfies( 'psr/log', '>=1.0' ) );
		$this->assertFalse( $core->satisfies( 'psr/log', '<1.0' ) );
		$this->assertFalse( $core->satisfies( 'psr/log', 'not a constraint' ) );
		$this->assertNull( $core->version( 'phpunit/phpunit' ), 'Development packages are not the app\'s.' );
		$this->assertNull( $core->version( 'acme/nothing' ) );
		$this->assertTrue( $core->has_class( \Psr\Log\LoggerInterface::class ) );
		$this->assertFalse( $core->has_class( 'Acme\\Nothing\\Here' ) );
		$this->assertNotNull( $core->overlapping_namespace( 'Psr\\Log\\' ) );
		$this->assertNotNull( $core->overlapping_namespace( 'Psr\\Log\\Sub\\' ) );
		$this->assertNull( $core->overlapping_namespace( 'Acme\\Invoices\\' ) );
	}

	public function test_what_extensions_added_in_this_process_is_not_the_apps() : void {
		Autoloader::composer() ?? $this->markTestSkipped( 'Composer\'s class loader is not available.' );

		// An enabled extension already loaded, as when an admin updates or enables one.
		$id = 'Loaded' . bin2hex( random_bytes( 3 ) );
		$this->write( $this->dir . '/loaded/src/Thing.php', "<?php\nnamespace {$id};\nclass Thing {}\n" );
		$this->write( $this->dir . '/loaded/vendor/lib/Client.php', "<?php\nnamespace {$id}Lib;\nclass Client {}\n" );
		Autoloader::add_namespace( $id . '\\', $this->dir . '/loaded/src' );
		Autoloader::add_class_map( [ $id . 'Lib\\Client' => $this->dir . '/loaded/vendor/lib/Client.php' ] );

		$core = new ComposerCoreLibraries( $this->fs );

		$this->assertNull( $core->overlapping_namespace( $id . '\\' ) );
		$this->assertNull( $core->overlapping_namespace( $id . 'Lib\\' ) );
		$this->assertFalse( $core->has_class( $id . '\\Thing' ) );
		$this->assertFalse( $core->has_class( $id . 'Lib\\Client' ) );
		$this->assertTrue( $core->has_class( \Psr\Log\LoggerInterface::class ), 'The app\'s own classes still count.' );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Libraries resolved against a fake app.
	 *
	 * @param array<string, string> $versions   Packages the app ships => version.
	 * @param string[]              $classes    Classes the app loads.
	 * @param string[]              $namespaces Namespaces the app uses.
	 */
	private function libraries( array $versions = [], array $classes = [], array $namespaces = [] ) : ExtensionLibraries {
		$core = new class( $versions, $classes, $namespaces ) implements CoreLibraries {

			public function __construct( private array $versions, private array $classes, private array $namespaces ) {}

			public function version( string $name ) : ?string {
				return $this->versions[ $name ] ?? null;
			}

			public function satisfies( string $name, string $constraint ) : bool {
				return isset( $this->versions[ $name ] ) && \Composer\Semver\Semver::satisfies( $this->versions[ $name ], $constraint );
			}

			public function has_class( string $class ) : bool {
				return in_array( $class, $this->classes, true );
			}

			public function overlapping_namespace( string $prefix ) : ?string {
				foreach ( $this->namespaces as $namespace ) {
					if ( str_starts_with( $prefix, $namespace ) || str_starts_with( $namespace, $prefix ) ) {
						return $namespace;
					}
				}

				return null;
			}

			public function fingerprint() : string {
				// Changes with the app's libraries, as an app update changes Composer's installed.php.
				return md5( (string) json_encode( [ $this->versions, $this->classes, $this->namespaces ] ) );
			}
		};

		return new ExtensionLibraries( $this->fs, $core, $this->dir . '/cache' );
	}

	/**
	 * A package for extension(): its installed.json entry and files.
	 *
	 * @param array<string, mixed>       $autoload
	 * @param array<string, string|null> $files    Path in the package => class it declares (null: an empty PHP file).
	 * @param array<string, string>      $requires
	 * @return array{entry: array<string, mixed>, files: array<string, string|null>}
	 */
	private function package( string $name, string $version, array $autoload = [], array $files = [], array $requires = [], ?string $install_path = null ) : array {
		return [
			'entry' => [
				'name'               => $name,
				'version'            => $version,
				'version_normalized' => $version . '.0',
				'require'            => [ 'php' => '>=8.1' ] + $requires,
				'autoload'           => $autoload,
				'install-path'       => $install_path ?? '../' . $name,
			],
			'files' => $files,
		];
	}

	/**
	 * An installed extension with a vendor folder and a composer.json.
	 *
	 * @param array<int, array{entry: array<string, mixed>, files: array<string, string|null>}> $packages
	 * @param array<string, string> $requires     composer.json "require"; none: no composer.json (unless $autoload).
	 * @param string[]              $dev          Development package names.
	 * @param array<string, mixed>  $autoload     composer.json "autoload".
	 */
	private function extension( string $slug, string $namespace, array $packages = [], array $requires = [], array $dev = [], array $autoload = [] ) : Extension {
		$path = $this->dir . '/extensions/' . $slug;
		$this->write( $path . '/extension.json', (string) json_encode( [
			'slug'      => $slug,
			'name'      => ucfirst( $slug ),
			'version'   => '1.0.0',
			'entry'     => $namespace . 'Entry',
			'namespace' => $namespace,
		] ) );
		$this->write( $path . '/src/Entry.php', "<?php\n" );

		if ( [] !== $requires || [] !== $autoload ) {
			$this->write( $path . '/composer.json', (string) json_encode( array_filter( [ 'require' => $requires, 'autoload' => $autoload ] ) ) );
		}

		if ( [] !== $packages ) {
			$this->write( $path . '/vendor/composer/installed.json', (string) json_encode( [
				'packages'          => array_column( $packages, 'entry' ),
				'dev'               => [] !== $dev,
				'dev-package-names' => $dev,
			] ) );

			foreach ( $packages as $package ) {
				foreach ( $package['files'] as $file => $class ) {
					$code = "<?php\n";

					if ( null !== $class ) {
						$short = substr( (string) strrchr( '\\' . $class, '\\' ), 1 );
						$code .= 'namespace ' . substr( $class, 0, -strlen( $short ) - 1 ) . ";\ninterface " . $short . " {}\n";
					}

					$this->write( $path . '/vendor/composer/' . $package['entry']['install-path'] . '/' . $file, $code );
				}
			}
		}

		return Extension::from_directory( $this->fs, $path );
	}

	/**
	 * The autoload of a package of an extension, as written.
	 *
	 * @return array<string, mixed>
	 */
	private function package_autoload( Extension $extension, string $name ) : array {
		$installed = json_decode( (string) file_get_contents( $extension->path . '/vendor/composer/installed.json' ), true );

		foreach ( $installed['packages'] as $package ) {
			if ( $name === $package['name'] ) {
				return $package['autoload'];
			}
		}

		return [];
	}

	private function write( string $file, string $contents ) : void {
		if ( ! is_dir( dirname( $file ) ) ) {
			mkdir( dirname( $file ), 0755, true );
		}

		file_put_contents( $file, $contents );
	}
}
