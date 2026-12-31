<?php
/**
 * Operation state tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Environments\Application\Boot\OperationState;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

final class OperationStateTest extends TestCase {

	private string $dir;

	private FileSystem $fs;

	protected function setUp() : void {
		if ( ! defined( 'SMLISER_APP_NAME' ) ) {
			define( 'SMLISER_APP_NAME', 'Smart License Server' );
		}

		$this->dir = sys_get_temp_dir() . '/smliser-operation-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/.smliser', 0755, true );

		$this->fs = FileSystem::instance( new DirectFileSystem( 0644, 0700 ) );
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	private function state( string $file = null ) : OperationState {
		return new OperationState( $this->fs, $file ?? $this->dir . '/.smliser/operation.json' );
	}

	public function test_no_record_is_not_active() : void {
		$this->assertFalse( $this->state()->active() );
		$this->assertNull( $this->state()->read() );
	}

	public function test_a_record_is_active() : void {
		$this->state()->begin( [ 'id' => 'restore-1', 'type' => 'restore' ] );

		$this->assertTrue( $this->state()->active() );
		$this->assertIsArray( $this->state()->read() );
		$this->assertSame( 'restore-1', $this->state()->read()['id'] );
		$this->assertSame( 'restore', $this->state()->read()['type'] );
	}

	public function test_a_damaged_record_is_active() : void {
		$this->fs->put_contents( $this->dir . '/.smliser/operation.json', '{ not json' );

		$this->assertTrue( $this->state()->active() );
		$this->assertFalse( $this->state()->read() );
	}

	public function test_begin_requires_id_and_type() : void {
		$this->expectException( \InvalidArgumentException::class );
		$this->state()->begin( [ 'type' => 'restore' ] );
	}

	public function test_begin_takes_the_lock_and_writes() : void {
		$state = $this->state();

		$record = $state->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$this->assertSame( 'r1', $record['id'] );
		$this->assertTrue( $state->holds_lock() );
		$this->assertStringContainsString( 'stage', json_encode( $record ) );
		$this->assertFileExists( $this->dir . '/.smliser/operation.json.lock' );
	}

	public function test_update_changes_fields() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$updated = $this->state()->update( 'r1', [ 'stage' => 'applying', 'message' => 'Swapping files.' ] );

		$this->assertSame( 'applying', $updated['stage'] );
		$this->assertSame( 'Swapping files.', $updated['message'] );
		$this->assertSame( 'r1', $updated['id'] );
	}

	public function test_update_rejects_wrong_id_and_missing_record() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$this->expectException( \RuntimeException::class );
		$this->state()->update( 'r2', [ 'stage' => 'applying' ] );

		$this->state()->end();
		$this->expectException( \RuntimeException::class );
		$this->state()->update( 'r1', [ 'stage' => 'applying' ] );
	}

	public function test_update_null_removes_fields() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore', 'stage' => 'started' ] );

		$this->state()->update( 'r1', [ 'stage' => null ] );

		$record = $this->state()->read();
		$this->assertArrayNotHasKey( 'stage', $record );
		$this->assertArrayHasKey( 'id', $record );
	}

	public function test_end_removes_record_and_releases_lock() : void {
		$state = $this->state();

		$state->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$this->assertTrue( $state->end( 'r1' ) );
		$this->assertFalse( $state->active() );
		$this->assertFalse( $state->holds_lock() );
		$this->assertFileDoesNotExist( $this->dir . '/.smliser/operation.json' );
	}

	public function test_end_without_id_removes_any_record() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$this->assertTrue( $this->state()->end() );
		$this->assertFalse( $this->state()->active() );
	}

	public function test_end_returns_false_for_other_id() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$this->assertFalse( $this->state()->end( 'r2' ) );
		$this->assertTrue( $this->state()->active() );
	}

	public function test_path_returns_the_record_path() : void {
		$state = new OperationState( $this->fs, $this->dir . '/.smliser/operation.json' );

		$this->assertSame( $this->dir . '/.smliser/operation.json', $state->path() );
	}

	public function test_message_and_retry_after_default() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore' ] );

		$this->assertStringContainsString( 'temporarily unavailable', $this->state()->message() );
		$this->assertSame( 300, $this->state()->retry_after() );
	}

	public function test_begin_failure_releases_lock() : void {
		$this->state()->begin( [ 'id' => 'r1', 'type' => 'restore' ] );
		$this->state()->end(); // clean up so this test is isolated

		$readOnlyDir = sys_get_temp_dir() . '/smliser-readonly-' . bin2hex( random_bytes( 2 ) );
		@mkdir( $readOnlyDir, 0000, true );

		$state = new OperationState( $this->fs, $readOnlyDir . '/operation.json' );

		try {
			$state->begin( [ 'id' => 'r1', 'type' => 'restore' ] );
			$this->fail( 'Expected RuntimeException when the control directory cannot be written.' );
		} catch ( \RuntimeException $e ) {
			// Expected: write failed.
		}

		$this->assertFalse( $state->holds_lock(), 'The lock must be released when begin() fails.' );

		@chmod( $readOnlyDir, 0700 );
		@exec( 'rm -rf ' . escapeshellarg( $readOnlyDir ) );
	}
}
