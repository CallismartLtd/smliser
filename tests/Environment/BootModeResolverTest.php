<?php
/**
 * Boot mode resolver tests, including durable operation override.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Environments\Application\Boot\BootMode;
use SmartLicenseServer\Environments\Application\Boot\BootModeResolver;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Boot\MaintenanceFlag;
use SmartLicenseServer\Environments\Application\Boot\OperationState;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

final class BootModeResolverTest extends TestCase {

	private string $dir;

	private FileSystem $fs;

	protected function setUp() : void {
		if ( ! defined( 'SMLISER_APP_NAME' ) ) {
			define( 'SMLISER_APP_NAME', 'Smart License Server' );
		}

		$this->dir = sys_get_temp_dir() . '/smliser-bootmode-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir, 0755, true );
		mkdir( $this->dir . '/.smliser', 0755, true );

		$this->fs = FileSystem::instance( new DirectFileSystem( 0644, 0700 ) );

		// Installed state so Normal is the default.
		$this->fs->put_contents( $this->dir . '/state.json', '{"installed_at":"2026-01-01T00:00:00+00:00"}' );
	}

	protected function tearDown() : void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	private function resolver( ?OperationState $operation = null ) : BootModeResolver {
		return new BootModeResolver(
			new InstallationState( $this->fs, $this->dir . '/state.json' ),
			new MaintenanceFlag( $this->fs, $this->dir . '/maintenance.json' ),
			$operation
		);
	}

	public function test_normal_when_no_operation_and_installed() : void {
		$this->assertSame( BootMode::Normal, $this->resolver()->resolve() );
	}

	public function test_active_operation_forces_maintenance() : void {
		$operation = new OperationState( $this->fs, $this->dir . '/.smliser/operation.json' );
		$operation->begin( [ 'id' => 'restore-1', 'type' => 'restore' ] );

		$resolver = $this->resolver( $operation );

		$this->assertSame( BootMode::Maintenance, $resolver->resolve() );
		$this->assertStringContainsString( 'temporarily unavailable', $resolver->message() );
		$this->assertSame( 300, $resolver->retry_after() );
	}

	public function test_operation_override_takes_precedence_over_normal() : void {
		$operation = new OperationState( $this->fs, $this->dir . '/.smliser/operation.json' );
		$operation->begin( [ 'id' => 'restore-1', 'type' => 'restore' ] );

		$resolver = $this->resolver( $operation );

		// Even though state is installed (Normal), active operation wins.
		$this->assertSame( BootMode::Maintenance, $resolver->resolve() );

		$operation->end();
		$resolver->refresh();

		// After the operation ends, Normal returns.
		$this->assertSame( BootMode::Normal, $resolver->resolve() );
	}

	public function test_operation_override_takes_precedence_over_installation() : void {
		// No installed_at → would be Installation.
		$this->fs->delete( $this->dir . '/state.json' );

		$operation = new OperationState( $this->fs, $this->dir . '/.smliser/operation.json' );
		$operation->begin( [ 'id' => 'restore-1', 'type' => 'restore' ] );

		$resolver = $this->resolver( $operation );

		$this->assertSame( BootMode::Maintenance, $resolver->resolve() );
	}

}
