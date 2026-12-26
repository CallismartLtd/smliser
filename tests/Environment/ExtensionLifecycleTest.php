<?php
/**
 * Extension lifecycle hook tests.
 *
 * @package SmartLicenseServer\Tests\Environment
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Assets\PublicAssets;
use SmartLicenseServer\Environments\Application\Extensions\ComposerCoreLibraries;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionException;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionInstaller;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionLibraries;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionLifecycle;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\Environments\Application\Update\PackageVerifier;
use SmartLicenseServer\Environments\Application\Update\UpdateServer;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

/**
 * Activation, deactivation and uninstall hooks run in the request that
 * enables, disables or removes an extension, and their failures leave the
 * extension in a state the admin can act on.
 */
final class ExtensionLifecycleTest extends TestCase {

	private string $dir;

	private string $id;

	private FileSystem $fs;

	private ExtensionManager $manager;

	private ExtensionLifecycle $lifecycle;

	protected function setUp() : void {
		$this->id  = bin2hex( random_bytes( 4 ) );
		$this->dir = sys_get_temp_dir() . '/smliser-extlife-' . $this->id;
		mkdir( $this->dir . '/extensions', 0755, true );

		$this->fs      = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
		// The app's real libraries: the classes loaded for a hook must not count as the app's.
		$libraries     = new ExtensionLibraries( $this->fs, new ComposerCoreLibraries( $this->fs ), $this->dir . '/cache' );
		$this->manager = new ExtensionManager( $this->fs, $this->dir . '/extensions', $this->dir . '/extensions.json', '9.9.9', $libraries );

		$installer = new ExtensionInstaller(
			$this->fs,
			$this->manager,
			new PublicAssets( $this->fs, $this->dir . '/public' ),
			( new ReflectionClass( PackageVerifier::class ) )->newInstanceWithoutConstructor(),
			( new ReflectionClass( UpdateServer::class ) )->newInstanceWithoutConstructor(),
			new InstallationState( $this->fs, $this->dir . '/state.json' )
		);

		$this->lifecycle = new ExtensionLifecycle( new Container(), $this->manager, $installer );
		$GLOBALS['smliser_lifecycle'] = [];
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
		unset( $GLOBALS['smliser_lifecycle'] );
	}

	public function test_enabling_runs_the_activation_hooks_around_the_record() : void {
		$this->extension( 'hooked', [
			'before_activation'  => "\$GLOBALS['smliser_lifecycle'][] = 'before:' . json_encode( \$this->enabled() );",
			'after_activation'   => "\$GLOBALS['smliser_lifecycle'][] = 'after:' . json_encode( \$this->enabled() );",
		] );

		$this->lifecycle->enable( 'hooked' );

		$this->assertSame( [ 'before:false', 'after:true' ], $GLOBALS['smliser_lifecycle'] );
		$this->assertTrue( $this->manager->is_enabled( 'hooked' ) );

		$this->lifecycle->enable( 'hooked' );
		$this->assertCount( 2, $GLOBALS['smliser_lifecycle'], 'Enabling an enabled extension runs no hook.' );
	}

	public function test_before_activation_can_refuse() : void {
		$this->extension( 'picky', [
			'before_activation' => "throw new \\RuntimeException( 'needs ext-gmp' );",
			'after_activation'  => "\$GLOBALS['smliser_lifecycle'][] = 'after';",
		] );

		try {
			$this->lifecycle->enable( 'picky' );
			$this->fail( 'The refusal is reported.' );
		} catch ( ExtensionException $e ) {
			$this->assertStringContainsString( 'needs ext-gmp', $e->getMessage() );
		}

		$this->assertFalse( $this->manager->is_enabled( 'picky' ) );
		$this->assertSame( [], $GLOBALS['smliser_lifecycle'] );
	}

	public function test_a_failing_after_activation_disables_the_extension_again() : void {
		$this->extension( 'broken', [
			'before_activation' => '',
			'after_activation'  => "throw new \\RuntimeException( 'table not created' );",
		] );

		try {
			$this->lifecycle->enable( 'broken' );
			$this->fail( 'The failure is reported.' );
		} catch ( ExtensionException $e ) {
			$this->assertStringContainsString( 'table not created', $e->getMessage() );
		}

		$this->assertFalse( $this->manager->is_enabled( 'broken' ) );
	}

	public function test_an_extension_without_hooks_is_enabled_without_building_its_entry() : void {
		$this->extension( 'plain', [], "\tpublic function __construct() { \$GLOBALS['smliser_lifecycle'][] = 'built'; }\n" );

		$this->lifecycle->enable( 'plain' );
		$this->lifecycle->disable( 'plain' );

		$this->assertFalse( $this->manager->is_enabled( 'plain' ) );
		$this->assertSame( [], $GLOBALS['smliser_lifecycle'] );
	}

	public function test_disabling_runs_the_deactivation_hook_after_the_record() : void {
		$this->extension( 'stoppable', [
			'after_deactivation' => "\$GLOBALS['smliser_lifecycle'][] = 'deactivated:' . json_encode( \$this->enabled() );",
		] );
		$this->manager->enable( 'stoppable' );

		$this->assertSame( [], $this->lifecycle->disable( 'stoppable' ) );
		$this->assertSame( [ 'deactivated:false' ], $GLOBALS['smliser_lifecycle'] );

		$this->lifecycle->disable( 'stoppable' );
		$this->assertCount( 1, $GLOBALS['smliser_lifecycle'], 'Disabling a disabled extension runs no hook.' );
	}

	public function test_a_failing_deactivation_hook_is_a_warning() : void {
		$this->extension( 'messy', [
			'after_deactivation' => "throw new \\RuntimeException( 'job still queued' );",
		] );
		$this->manager->enable( 'messy' );

		$warnings = $this->lifecycle->disable( 'messy' );

		$this->assertFalse( $this->manager->is_enabled( 'messy' ) );
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'job still queued', $warnings[0] );
	}

	public function test_removing_runs_the_uninstall_hook_before_the_files_go() : void {
		$this->extension( 'tidy', [
			'uninstall' => "\$GLOBALS['smliser_lifecycle'][] = 'uninstall:' . json_encode( is_file( __FILE__ ) );",
		] );

		$this->assertSame( [], $this->lifecycle->remove( 'tidy' ) );
		$this->assertSame( [ 'uninstall:true' ], $GLOBALS['smliser_lifecycle'] );
		$this->assertDirectoryDoesNotExist( $this->dir . '/extensions/tidy' );
	}

	public function test_a_failing_uninstall_hook_keeps_the_files() : void {
		$this->extension( 'stuck', [
			'uninstall' => "throw new \\RuntimeException( 'database is read-only' );",
		] );

		try {
			$this->lifecycle->remove( 'stuck' );
			$this->fail( 'The failure is reported.' );
		} catch ( ExtensionException $e ) {
			$this->assertStringContainsString( 'database is read-only', $e->getMessage() );
		}

		$this->assertDirectoryExists( $this->dir . '/extensions/stuck' );
	}

	public function test_an_enabled_extension_is_not_removed_and_its_hook_does_not_run() : void {
		$this->extension( 'busy', [ 'uninstall' => "\$GLOBALS['smliser_lifecycle'][] = 'uninstall';" ] );
		$this->manager->enable( 'busy' );

		$this->expectException( ExtensionException::class );

		try {
			$this->lifecycle->remove( 'busy' );
		} finally {
			$this->assertSame( [], $GLOBALS['smliser_lifecycle'] );
			$this->assertDirectoryExists( $this->dir . '/extensions/busy' );
		}
	}

	public function test_an_extension_that_cannot_load_is_removed_with_a_warning() : void {
		$this->extension( 'orphan', [ 'uninstall' => "\$GLOBALS['smliser_lifecycle'][] = 'uninstall';" ], '', [ 'missing-base' ] );

		$warnings = $this->lifecycle->remove( 'orphan' );

		$this->assertSame( [], $GLOBALS['smliser_lifecycle'] );
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'missing-base', $warnings[0] );
		$this->assertDirectoryDoesNotExist( $this->dir . '/extensions/orphan' );
	}

	public function test_a_disabled_dependency_is_loaded_for_the_uninstall_hook() : void {
		$base = $this->extension( 'base', [] );
		$this->write( $this->dir . '/extensions/base/src/Helper.php', "<?php\nnamespace " . rtrim( $base, '\\' ) . ";\nfinal class Helper { public static function name() : string { return 'base helper'; } }\n" );

		$this->extension( 'addon', [ 'uninstall' => "\$GLOBALS['smliser_lifecycle'][] = \\{$base}Helper::name();" ], '', [ 'base' ] );

		$this->lifecycle->remove( 'addon' );

		$this->assertSame( [ 'base helper' ], $GLOBALS['smliser_lifecycle'] );
	}

	/**
	 * Install an extension whose entry class implements the given hooks.
	 *
	 * @param string                $slug
	 * @param array<string, string> $hooks   Hook method => body.
	 * @param string                $extra   More class members.
	 * @param string[]              $depends
	 * @return string Its namespace.
	 */
	private function extension( string $slug, array $hooks, string $extra = '', array $depends = [] ) : string {
		$namespace = 'Lifecycle' . $this->id . '\\' . str_replace( '-', '', ucwords( $slug, '-' ) ) . '\\';
		$path      = $this->dir . '/extensions/' . $slug;

		$this->write( $path . '/extension.json', (string) json_encode( array_filter( [
			'slug'      => $slug,
			'name'      => ucfirst( $slug ),
			'version'   => '1.0.0',
			'entry'     => $namespace . 'Entry',
			'namespace' => $namespace,
			'depends'   => $depends,
		] ) ) );

		$interfaces = [ '\\SmartLicenseServer\\Environments\\Application\\Extensions\\ExtensionInterface' ];
		$methods    = '';
		$signatures = [
			'before_activation'  => 'ExtensionActivationInterface',
			'after_activation'   => 'ExtensionActivationInterface',
			'after_deactivation' => 'ExtensionDeactivationInterface',
			'uninstall'          => 'ExtensionUninstallInterface',
		];

		foreach ( $hooks as $method => $body ) {
			$interfaces[] = '\\SmartLicenseServer\\Environments\\Application\\Extensions\\' . $signatures[ $method ];
			$methods .= "\tpublic function {$method}( Container \$container ) : void { {$body} }\n";
		}

		$manager = var_export( $this->dir . '/extensions.json', true );

		$this->write(
			$path . '/src/Entry.php',
			"<?php\nnamespace " . rtrim( $namespace, '\\' ) . ";\nuse SmartLicenseServer\\Core\\Container\\Container;\n"
			. 'final class Entry implements ' . implode( ', ', array_unique( $interfaces ) ) . " {\n"
			. $extra
			. "\tpublic function register( Container \$container ) : void {}\n"
			. "\tpublic function boot( Container \$container ) : void {}\n"
			. "\tprivate function enabled() : bool { return in_array( '{$slug}', json_decode( (string) @file_get_contents( {$manager} ), true )['enabled'] ?? [], true ); }\n"
			. $methods
			. "}\n"
		);

		return $namespace;
	}

	private function write( string $file, string $contents ) : void {
		if ( ! is_dir( dirname( $file ) ) ) {
			mkdir( dirname( $file ), 0755, true );
		}

		file_put_contents( $file, $contents );
	}
}
