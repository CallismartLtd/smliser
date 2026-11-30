<?php
/**
 * Recording code copied to the server without an update.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Update;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Boot\MaintenanceFlag;
use SmartLicenseServer\Environments\Application\Update\UpdateException;
use SmartLicenseServer\Environments\Application\Update\Updater;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

final class AdoptCodeOnDiskTest extends TestCase {

	private string $dir;

	private InstallationState $state;

	private Updater $updater;

	public static function setUpBeforeClass() : void {
		// The real versions, as the application defines them.
		$constants = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/constants.php' );

		foreach ( [ 'SMLISER_VER', 'SMLISER_DB_VER' ] as $name ) {
			if ( ! defined( $name ) && 1 === preg_match( "/define\\(\\s*'{$name}',\\s*'([^']+)'/", $constants, $match ) ) {
				define( $name, $match[1] );
			}
		}

		defined( 'SMLISER_APP_NAME' ) || define( 'SMLISER_APP_NAME', 'Smart License Server' );
	}

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-adopt-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );

		$fs            = FileSystem::instance( new DirectFileSystem( 0644, 0755 ) );
		$this->state   = new InstallationState( $fs, $this->dir . '/state.json' );
		$this->updater = new Updater( $fs, $this->state, new MaintenanceFlag( $fs, $this->dir . '/maintenance.json' ), $this->dir );
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function write_state( array $state ) : void {
		file_put_contents( $this->dir . '/state.json', json_encode( $state ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_state() : array {
		return (array) json_decode( (string) file_get_contents( $this->dir . '/state.json' ), true );
	}

	public function test_records_newer_code_and_migrates_first() : void {
		$this->write_state( [ 'installed_at' => '2026-01-01T00:00:00+00:00', 'versions' => [ 'app' => '0.0.1', 'schema' => '0.0.1' ], 'other' => 'kept' ] );
		$migrated = null;

		$result = $this->updater->adopt_code_on_disk( function ( string $from, string $to ) use ( &$migrated ) : void {
			$migrated = [ $from, $to ];
		} );

		$this->assertSame( [ '0.0.1', \SMLISER_DB_VER ], $migrated );
		$this->assertSame( [ 'from' => '0.0.1', 'to' => \SMLISER_VER, 'schema_changed' => true ], $result );

		$state = $this->read_state();
		$this->assertSame( [ 'app' => \SMLISER_VER, 'schema' => \SMLISER_DB_VER ], $state['versions'] );
		$this->assertSame( '2026-01-01T00:00:00+00:00', $state['installed_at'] );
		$this->assertSame( 'kept', $state['other'] );
	}

	public function test_same_schema_needs_no_migration() : void {
		$this->write_state( [ 'installed_at' => '2026-01-01T00:00:00+00:00', 'versions' => [ 'app' => '0.0.1', 'schema' => \SMLISER_DB_VER ] ] );

		$result = $this->updater->adopt_code_on_disk( function () : void {
			$this->fail( 'No migration was needed.' );
		} );

		$this->assertFalse( $result['schema_changed'] );
		$this->assertSame( \SMLISER_VER, $this->read_state()['versions']['app'] );
	}

	public function test_nothing_to_do_when_already_recorded() : void {
		$this->write_state( [ 'installed_at' => '2026-01-01T00:00:00+00:00', 'versions' => [ 'app' => \SMLISER_VER, 'schema' => \SMLISER_DB_VER ] ] );

		$this->assertNull( $this->updater->adopt_code_on_disk() );
	}

	public function test_failed_migration_records_nothing() : void {
		$this->write_state( [ 'installed_at' => '2026-01-01T00:00:00+00:00', 'versions' => [ 'app' => '0.0.1', 'schema' => '0.0.1' ] ] );

		try {
			$this->updater->adopt_code_on_disk( static function () : void {
				throw new \RuntimeException( 'table missing' );
			} );
			$this->fail( 'Expected an exception.' );
		} catch ( UpdateException $e ) {
			$this->assertStringContainsString( 'table missing', $e->getMessage() );
		}

		$this->assertSame( '0.0.1', $this->read_state()['versions']['app'] );
	}

	public function test_older_code_is_refused() : void {
		$this->write_state( [ 'installed_at' => '2026-01-01T00:00:00+00:00', 'versions' => [ 'app' => '99.0.0', 'schema' => '99.0.0' ] ] );

		$this->expectException( UpdateException::class );
		$this->expectExceptionMessage( 'older than the recorded 99.0.0' );

		$this->updater->adopt_code_on_disk( static function () : void {} );
	}

	public function test_an_update_in_progress_is_left_to_finish() : void {
		$this->write_state( [
			'installed_at' => '2026-01-01T00:00:00+00:00',
			'versions'     => [ 'app' => '0.0.1', 'schema' => '0.0.1' ],
			'update'       => [ 'run' => [ 'stage' => Updater::STAGE_SWAPPED, 'from' => '0.0.1', 'to' => '0.0.2' ] ],
		] );

		$this->expectException( UpdateException::class );
		$this->expectExceptionMessage( 'An update is in progress' );

		$this->updater->adopt_code_on_disk( static function () : void {} );
	}

	public function test_not_installed_is_refused() : void {
		$this->expectException( UpdateException::class );

		$this->updater->adopt_code_on_disk( static function () : void {} );
	}

	public function test_finished_update_journal_does_not_block() : void {
		$this->write_state( [
			'installed_at' => '2026-01-01T00:00:00+00:00',
			'versions'     => [ 'app' => '0.0.1', 'schema' => \SMLISER_DB_VER ],
			'update'       => [ 'run' => [ 'stage' => Updater::STAGE_FINISHED, 'from' => '0.0.0', 'to' => '0.0.1' ] ],
		] );

		$this->assertNotNull( $this->updater->adopt_code_on_disk() );
		$this->assertSame( \SMLISER_VER, $this->read_state()['versions']['app'] );
	}
}
