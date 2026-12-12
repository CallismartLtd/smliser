<?php
/**
 * Tests for the worker's code change detector: application versions and modules.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Tests\Background
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Background;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Background\Workers\CodeChangeDetector;
use SmartLicenseServer\Background\Workers\ModulesFingerprint;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Boot\MaintenanceFlag;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\Environments\Application\Modules\ModuleInstaller;
use SmartLicenseServer\Environments\Application\Theming\ThemeManager;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

/**
 * Modules are written straight to a temporary folder, as an installer
 * would leave them.
 */
class CodeChangeDetectorTest extends TestCase {

	private string $dir;

	private FileSystem $fs;

	private ExtensionManager $extensions;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-codechange-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/extensions', 0755, true );
		mkdir( $this->dir . '/themes', 0755, true );
		mkdir( $this->dir . '/default-theme', 0755, true );

		$this->fs         = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
		$this->extensions = new ExtensionManager( $this->fs, $this->dir . '/extensions', $this->dir . '/extensions.json', '1.0.0' );

		$this->write( 'state.json', [ 'versions' => [ 'app' => '1.0.0' ] ] );
		$this->extension( 'shop', '1.0.0' );
		$this->extensions->record_enabled( 'shop' );
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	/**
	 * A detector started now, as a worker starting on the code on disk.
	 */
	private function detector( bool $watch_modules = true ) : CodeChangeDetector {
		$themes = new ThemeManager( $this->fs, $this->dir . '/default-theme', $this->dir . '/themes', $this->dir . '/theme.json', '1.0.0' );

		return new CodeChangeDetector(
			new InstallationState( $this->fs, $this->dir . '/state.json' ),
			new MaintenanceFlag( $this->fs, $this->dir . '/maintenance.json' ),
			'1.0.0',
			$watch_modules ? new ModulesFingerprint( $this->fs, $this->extensions, $themes ) : null
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function write( string $file, array $data ) : void {
		$path = $this->dir . '/' . $file;
		is_dir( dirname( $path ) ) || mkdir( dirname( $path ), 0755, true );
		file_put_contents( $path, json_encode( $data ) );
	}

	/**
	 * Install an extension as the installer does: its manifest and package record.
	 */
	private function extension( string $slug, string $version, string $installed_at = '2026-01-01T00:00:00+00:00' ) : void {
		$this->write( "extensions/$slug/extension.json", [ 'slug' => $slug, 'name' => ucfirst( $slug ), 'version' => $version, 'namespace' => 'Ext\\' . ucfirst( $slug ) ] );
		$this->write( "extensions/$slug/" . ModuleInstaller::PACKAGE_RECORD, [ 'version' => $version, 'installed_at' => $installed_at ] );
	}

	/**
	 * Install a theme, optionally with a parent.
	 */
	private function theme( string $slug, string $version, ?string $parent = null ) : void {
		$this->write( "themes/$slug/theme.json", array_filter( [ 'slug' => $slug, 'name' => ucfirst( $slug ), 'version' => $version, 'parent' => $parent ] ) );
	}

	public function test_nothing_changed() : void {
		$this->assertNull( $this->detector()->reason() );
	}

	public function test_installing_an_extension_without_enabling_it_changes_nothing() : void {
		$detector = $this->detector();
		$this->extension( 'blog', '1.0.0' );

		$this->assertNull( $detector->reason() );
	}

	public function test_enabling_an_extension_is_a_code_change() : void {
		$detector = $this->detector();
		$this->extension( 'blog', '1.0.0' );
		$this->extensions->record_enabled( 'blog' );

		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );
		$this->assertTrue( $detector->modules_changed() );
		$this->assertFalse( $detector->version_changed() );
	}

	public function test_disabling_an_extension_is_a_code_change() : void {
		$detector = $this->detector();
		$this->extensions->disable( 'shop' );

		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );
	}

	public function test_updating_an_enabled_extension_is_a_code_change() : void {
		$detector = $this->detector();
		$this->extension( 'shop', '1.1.0', '2026-02-01T00:00:00+00:00' );

		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );
	}

	public function test_reinstalling_the_same_version_is_a_code_change() : void {
		$detector = $this->detector();
		$this->extension( 'shop', '1.0.0', '2026-03-01T00:00:00+00:00' );

		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );
	}

	public function test_activating_or_updating_a_theme_is_a_code_change() : void {
		$this->theme( 'base', '1.0.0' );
		$this->theme( 'child', '1.0.0', 'base' );

		$detector = $this->detector();
		$this->write( 'theme.json', [ 'active' => 'child' ] );
		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );

		// The parent theme's code runs too.
		$detector = $this->detector();
		$this->theme( 'base', '1.1.0' );
		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );
	}

	public function test_without_a_fingerprint_only_the_version_counts() : void {
		$detector = $this->detector( false );
		$this->extensions->disable( 'shop' );
		$this->assertNull( $detector->reason() );
		$this->assertFalse( $detector->modules_changed() );

		$this->write( 'state.json', [ 'versions' => [ 'app' => '1.1.0' ] ] );
		$this->assertSame( CodeChangeDetector::REASON_CHANGED, $detector->reason() );
		$this->assertTrue( $detector->version_changed() );
	}

	public function test_an_unreadable_state_file_is_not_a_version_change() : void {
		$detector = $this->detector();
		unlink( $this->dir . '/state.json' );

		$this->assertFalse( $detector->version_changed() );
		$this->assertNull( $detector->reason() );
	}
}
