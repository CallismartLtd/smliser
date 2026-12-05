<?php
/**
 * Tests for the app health report.
 *
 * @package SmartLicenseServer\Tests\HostedApps
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\FileSystem\SoftwareRepository;
use SmartLicenseServer\FileSystem\WPPluginRepository;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\AppHealth;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\HostingAttestation;
use SmartLicenseServer\HostedApps\HostingController;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\HostedApps\Storage\AppStorage;
use SmartLicenseServer\HostedApps\Storage\DirectoryAppStorage;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\Utils\MDParser;
use ZipArchive;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/json-functions.php';

/**
 * Builds apps in a temporary repository and checks what the report finds.
 */
final class AppHealthTest extends TestCase {

	private string $root;

	private FileSystem $fs;

	private AppStorage $storage;

	private HostingAttestation $attestation;

	private ?string $previous_key;

	protected function setUp() : void {
		$this->root = sys_get_temp_dir() . '/smliser-app-health-' . bin2hex( random_bytes( 6 ) ) . '/';
		mkdir( $this->root . 'tmp', 0755, true );

		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) . '/' );
		defined( 'SMLISER_TMP_DIR' ) || define( 'SMLISER_TMP_DIR', sys_get_temp_dir() . '/' );

		$this->previous_key = $_ENV[ HostingAttestation::ENV_KEY ] ?? null;
		$_ENV[ HostingAttestation::ENV_KEY ] = base64_encode( sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) );

		HostedAppsRegistry::instance( new Container() );
		AppStorage::reset_instance();

		$this->fs          = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
		$this->storage     = AppStorage::instance( new DirectoryAppStorage( $this->fs, $this->root . 'repo', [ 'software' => 'software', 'wpplugin' => 'plugins' ] ) );
		$this->attestation = new HostingAttestation( $this->fs );
	}

	protected function tearDown() : void {
		AppStorage::reset_instance();

		if ( null === $this->previous_key ) {
			unset( $_ENV[ HostingAttestation::ENV_KEY ] );
		} else {
			$_ENV[ HostingAttestation::ENV_KEY ] = $this->previous_key;
		}

		exec( 'rm -rf ' . escapeshellarg( $this->root ) );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * A ZIP file with these entries under a top folder named after the slug.
	 *
	 * @param string                $slug
	 * @param array<string, string> $entries
	 * @return string Its path.
	 */
	private function zip( string $slug, array $entries ) : string {
		$path = $this->root . 'tmp/' . $slug . '-' . bin2hex( random_bytes( 4 ) ) . '.zip';
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE );

		foreach ( $entries as $name => $contents ) {
			$zip->addFromString( $slug . '/' . $name, $contents );
		}

		$zip->close();

		return $path;
	}

	private function urls() : URLManager {
		return new URLManager( $this->createStub( URLManagerInterface::class ) );
	}

	private function software_repository() : SoftwareRepository {
		return new SoftwareRepository( $this->storage, $this->fs, new MDParser(), $this->urls(), $this->attestation );
	}

	private function plugin_repository() : WPPluginRepository {
		return new WPPluginRepository( $this->storage, $this->fs, new MDParser(), $this->urls(), $this->attestation );
	}

	/**
	 * A software app stored with a package, readme, app.json and attestation.
	 *
	 * @param string $version     The app's version.
	 * @param string $zip_version The version app.json states inside the ZIP.
	 * @return Software
	 */
	private function stored_software( string $version = '1.0.0', string $zip_version = '1.0.0' ) : Software {
		$slug    = 'my-tool';
		$package = $this->zip( $slug, [
			'app.json'  => json_encode( [ 'name' => 'My Tool', 'version' => $zip_version ] ),
			'readme.md' => "# My Tool\n",
			'main.py'   => "print( 'hi' )\n",
		] );

		$attested = $this->attestation->attest( 'software', $slug, $package );
		$this->storage->put_package( 'software', $slug, $package );
		$this->storage->put_attestation( 'software', $slug, $attested );
		$this->storage->put_manifest( 'software', $slug, [ 'name' => 'My Tool', 'slug' => $slug, 'version' => $version ] );
		$this->storage->put_document( 'software', $slug, 'readme.md', "# My Tool\n" );

		$icon = $this->root . 'tmp/icon.png';
		file_put_contents( $icon, 'png' );
		$this->storage->put_asset( 'software', $slug, 'icon.png', $icon );

		return ( new Software() )->set_slug( $slug )->set_version( $version )->set_status( AbstractHostedApp::STATUS_ACTIVE );
	}

	/**
	 * The codes of the issues found.
	 *
	 * @param list<array{code: string}> $issues
	 * @return list<string>
	 */
	private static function codes( array $issues ) : array {
		return array_column( $issues, 'code' );
	}

	/*
	|-------
	| TESTS
	|-------
	*/

	public function test_a_complete_app_has_no_problems() : void {
		$app    = $this->stored_software();
		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [], $issues );
	}

	public function test_a_missing_folder_is_reported_alone() : void {
		$app    = ( new Software() )->set_slug( 'nowhere' )->set_version( '1.0.0' )->set_status( AbstractHostedApp::STATUS_ACTIVE );
		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ 'files_missing' ], self::codes( $issues ) );
		$this->assertSame( AppHealth::ERROR, $issues[0]['severity'] );
	}

	public function test_a_missing_package_and_attestation_are_reported() : void {
		$app = $this->stored_software();
		$this->fs->delete( $this->root . 'repo/software/my-tool/my-tool.zip' );
		$this->storage->delete_attestation( 'software', 'my-tool' );

		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertContains( 'package_missing', self::codes( $issues ) );
		$this->assertNotContains( 'attestation_missing', self::codes( $issues ), 'without a package there is nothing to attest' );
	}

	public function test_a_package_changed_after_signing_fails_its_attestation() : void {
		$app = $this->stored_software();
		copy( $this->zip( 'my-tool', [ 'app.json' => '{"version":"1.0.0"}', 'readme.md' => "# Changed\n" ] ), $this->root . 'repo/software/my-tool/my-tool.zip' );

		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ 'attestation_checksum' ], self::codes( $issues ) );
		$this->assertSame( AppHealth::ERROR, $issues[0]['severity'] );
	}

	public function test_a_missing_attestation_is_a_warning_when_not_required() : void {
		$app = $this->stored_software();
		$this->storage->delete_attestation( 'software', 'my-tool' );

		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ [ 'attestation_missing', AppHealth::WARNING ] ], array_map( null, self::codes( $issues ), array_column( $issues, 'severity' ) ) );
	}

	public function test_an_attestation_signed_with_another_key_is_reported() : void {
		$app = $this->stored_software();
		$_ENV[ HostingAttestation::ENV_KEY ] = base64_encode( sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) );

		$issues = ( new AppHealth( new HostingAttestation( $this->fs ), $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ 'attestation_signature' ], self::codes( $issues ) );
	}

	public function test_a_version_that_disagrees_with_the_package_is_a_warning() : void {
		$app    = $this->stored_software( '1.1.0', '1.0.0' );
		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ 'version_mismatch' ], self::codes( $issues ) );
		$this->assertStringContainsString( 'app.json says version 1.0.0', $issues[0]['message'] );
		$this->assertStringContainsString( 'version 1.1.0', $issues[0]['message'] );
	}

	public function test_missing_manifest_and_documents_are_reported() : void {
		$slug    = 'bare-tool';
		$package = $this->zip( $slug, [ 'main.py' => "print( 'hi' )\n" ] );
		$attested = $this->attestation->attest( 'software', $slug, $package );
		$this->storage->put_package( 'software', $slug, $package );
		$this->storage->put_attestation( 'software', $slug, $attested );

		$app    = ( new Software() )->set_slug( $slug )->set_version( '' )->set_status( AbstractHostedApp::STATUS_ACTIVE );
		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertEqualsCanonicalizing( [ 'version_missing', 'document_missing', 'manifest_missing', 'icon_missing' ], self::codes( $issues ) );
		$this->assertSame( AppHealth::NOTICE, end( $issues )['severity'], 'most serious first' );
	}

	public function test_artifact_checksums_are_compared() : void {
		$app      = $this->stored_software();
		$artifact = $this->root . 'tmp/tool.bin';
		$sidecar  = $this->root . 'tmp/tool.bin.sha256';
		file_put_contents( $artifact, 'binary' );
		file_put_contents( $sidecar, str_repeat( 'a', 64 ) . "  tool.bin\n" . hash( 'sha256', 'x' ) . "  gone.bin\n" );

		$this->storage->put_artifact( 'software', 'my-tool', 'tool.bin', $artifact );
		$this->storage->put_artifact( 'software', 'my-tool', 'tool.bin.sha256', $sidecar );

		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ 'artifact_checksum', 'artifact_checksum_orphan' ], self::codes( $issues ) );

		file_put_contents( $sidecar, hash( 'sha256', 'binary' ) . " *tool.bin\n" );
		$this->storage->put_artifact( 'software', 'my-tool', 'tool.bin.sha256', $sidecar, true );

		$this->assertSame( [], ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() ) );
	}

	public function test_a_plugin_whose_headers_disagree_is_reported() : void {
		$slug    = 'demo';
		$package = $this->zip( $slug, [
			'demo.php'   => "<?php\n/**\n * Plugin Name: Demo\n * Version: 2.0.0\n */\n",
			'readme.txt' => "=== Demo ===\nStable tag: 1.9.0\n",
		] );

		$attested = $this->attestation->attest( 'wpplugin', $slug, $package );
		$this->storage->put_package( 'wpplugin', $slug, $package );
		$this->storage->put_attestation( 'wpplugin', $slug, $attested );
		$this->storage->put_manifest( 'wpplugin', $slug, [ 'name' => 'Demo', 'version' => '2.0.0' ] );

		$app    = ( new WPPlugin() )->set_slug( $slug )->set_version( '2.0.0' )->set_status( AbstractHostedApp::STATUS_ACTIVE );
		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->plugin_repository() );
		$codes  = self::codes( $issues );

		$this->assertContains( 'version_mismatch', $codes );
		$this->assertStringContainsString( 'readme.txt says version 1.9.0', implode( ' ', array_column( $issues, 'message' ) ) );
		$this->assertCount( 1, array_keys( $codes, 'version_mismatch', true ), 'the main file agrees with the app' );
	}

	public function test_a_trashed_app_is_not_checked() : void {
		$app    = $this->stored_software()->set_status( AbstractHostedApp::STATUS_TRASH );
		$issues = ( new AppHealth( $this->attestation, $this->storage ) )->check( $app, $this->software_repository() );

		$this->assertSame( [ 'in_trash' ], self::codes( $issues ) );
	}

	public function test_the_report_counts_issues_by_severity() : void {
		$report = HostingController::health_report( [
			[ 'code' => 'a', 'severity' => AppHealth::ERROR, 'message' => '' ],
			[ 'code' => 'b', 'severity' => AppHealth::NOTICE, 'message' => '' ],
			[ 'code' => 'c', 'severity' => AppHealth::NOTICE, 'message' => '' ],
		] );

		$this->assertSame( [ 'error' => 1, 'warning' => 0, 'notice' => 2 ], $report['counts'] );
		$this->assertCount( 3, $report['issues'] );
	}
}
