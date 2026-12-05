<?php
/**
 * The app activity log: who did what on an app, kept with its files.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\HostedApps\AppActivityLog;
use SmartLicenseServer\HostedApps\Software;
use SmartLicenseServer\HostedApps\Storage\DirectoryAppStorage;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\Role;

final class AppActivityLogTest extends TestCase {

	public static function setUpBeforeClass() : void {
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		defined( 'SMLISER_UPLOAD_TMP_PREFIX' ) || define( 'SMLISER_UPLOAD_TMP_PREFIX', 'smliser_tmp_' );
	}

	private string $dir;

	private DirectoryAppStorage $storage;

	private AppActivityLog $log;

	private Software $app;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-activity-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );

		$this->storage = new DirectoryAppStorage( FileSystem::instance( new DirectFileSystem( 0644, 0755 ) ), $this->dir, [ 'software' => 'software' ] );
		$this->log     = new AppActivityLog( $this->storage );

		$zip = $this->dir . '/upload.zip';
		file_put_contents( $zip, 'PK' );
		$this->storage->put_package( 'software', 'acme', $zip );

		$this->app = new Software();
		$this->app->set_id( 11 );
		$this->app->set_slug( 'acme' );
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	private function principal() : Principal {
		$account = ( new ServiceAccount() )->set_id( 3 )->set_display_name( 'Release CI' );

		return new Principal( $account, ( new Role() )->set_slug( 'resource_owner' ), ( new Owner() )->set_id( 7 ) );
	}

	public function test_records_who_did_what() : void {
		$request = new Request( [], [ 'X-Real-IP' => '203.0.113.5' ], 'PUT', '/smliser/v1/repository/software/acme' );

		$this->assertTrue( $this->log->record( $this->app, AppActivityLog::PACKAGE_UPDATED, [ 'from' => '1.0.0', 'to' => '1.1.0' ], $this->principal(), $request ) );

		[ $entry ] = $this->log->entries( $this->app );

		$this->assertSame( AppActivityLog::PACKAGE_UPDATED, $entry['action'] );
		$this->assertSame( [ 'type' => 'service_account', 'id' => 3, 'name' => 'Release CI' ], $entry['actor'] );
		$this->assertSame( 'api', $entry['via'] );
		$this->assertSame( '203.0.113.5', $entry['ip'] );
		$this->assertSame( [ 'from' => '1.0.0', 'to' => '1.1.0' ], $entry['details'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $entry['time'] );
		$this->assertSame( 'Uploaded version 1.1.0 (was 1.0.0).', AppActivityLog::describe( $entry ) );
		$this->assertSame( [ 'name' => 'Release CI', 'kind' => 'Service account' ], AppActivityLog::describe_actor( $entry ) );
	}

	public function test_is_stored_with_the_app_files() : void {
		$this->log->record( $this->app, AppActivityLog::ARTIFACT_UPLOADED, [ 'name' => 'acme-1.1.0.zip' ] );

		$this->assertFileExists( $this->dir . '/software/acme/' . AppActivityLog::DOCUMENT );
	}

	public function test_newest_first_and_limited() : void {
		foreach ( [ 'a.zip', 'b.zip', 'c.zip' ] as $name ) {
			$this->log->record( $this->app, AppActivityLog::ARTIFACT_UPLOADED, [ 'name' => $name ] );
		}

		$names = array_map( static fn( array $entry ) : string => $entry['details']['name'], $this->log->entries( $this->app, 2 ) );

		$this->assertSame( [ 'c.zip', 'b.zip' ], $names );
	}

	public function test_keeps_only_the_newest_entries() : void {
		for ( $i = 1; $i <= AppActivityLog::MAX_ENTRIES + 5; $i++ ) {
			$this->log->record( $this->app, AppActivityLog::ARTIFACT_UPLOADED, [ 'name' => "f{$i}.zip" ] );
		}

		$entries = $this->log->entries( $this->app, AppActivityLog::MAX_ENTRIES + 100 );

		$this->assertCount( AppActivityLog::MAX_ENTRIES, $entries );
		$this->assertSame( 'f' . ( AppActivityLog::MAX_ENTRIES + 5 ) . '.zip', $entries[0]['details']['name'] );
		$this->assertSame( 'f6.zip', end( $entries )['details']['name'] );
	}

	public function test_system_changes_have_no_actor() : void {
		$this->log->record( $this->app, AppActivityLog::STATUS_CHANGED, [ 'from' => 'active', 'to' => 'suspended' ] );

		[ $entry ] = $this->log->entries( $this->app );

		$this->assertSame( 'system', $entry['actor']['type'] );
		$this->assertSame( 'System', AppActivityLog::describe_actor( $entry )['name'] );
		$this->assertSame( 'Changed the status from active to suspended.', AppActivityLog::describe( $entry ) );
	}

	public function test_users_are_labelled_as_users() : void {
		$entry = [ 'actor' => [ 'type' => 'individual', 'id' => 1, 'name' => 'Ada' ] ];

		$this->assertSame( [ 'name' => 'Ada', 'kind' => 'User' ], AppActivityLog::describe_actor( $entry ) );
	}

	public function test_an_app_without_files_records_nothing() : void {
		$missing = new Software();
		$missing->set_slug( 'nothing-here' );

		$this->assertFalse( $this->log->record( $missing, AppActivityLog::DETAILS_UPDATED ) );
		$this->assertSame( [], $this->log->entries( $missing ) );
	}

	public function test_broken_lines_are_skipped() : void {
		$this->storage->put_document( 'software', 'acme', AppActivityLog::DOCUMENT, "not json\n{\"action\":\"details_updated\"}\n" );

		$entries = $this->log->entries( $this->app );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'Updated the app details.', AppActivityLog::describe( $entries[0] ) );
	}
}
