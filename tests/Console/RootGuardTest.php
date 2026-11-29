<?php
/**
 * Root guard tests.
 *
 * The console refuses to run as root unless --allow-root or
 * SMLISER_ALLOW_ROOT is given, warns when it is, and refuses before the
 * application boots.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use Callismart\DBPrism\Database;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Console\RootGuard;
use SmartLicenseServer\Environments\Application\ApplicationEnvironment;
use SmartLicenseServer\Environments\Application\Kernel\ConsoleKernel;
use SmartLicenseServer\Environments\Application\Kernel\ExecutionHandlerInterface;

final class RootGuardTest extends TestCase {

	/**
	 * @param array<string, string> $env
	 */
	private function guard( ?int $euid, array $env = [] ) : RootGuard {
		return new RootGuard(
			static fn() : ?int => $euid,
			static fn( string $name ) : string|false => $env[ $name ] ?? false
		);
	}

	/**
	 * @param array<int, string> $tokens
	 * @return array{0: bool, 1: string} [continue, stderr]
	 */
	private function check( RootGuard $guard, array $tokens ) : array {
		$stderr = fopen( 'php://memory', 'w+' );
		$result = $guard->check( $tokens, $stderr );
		rewind( $stderr );

		return [ $result, (string) stream_get_contents( $stderr ) ];
	}

	public function test_regular_user_runs_silently() : void {
		$this->assertSame( [ true, '' ], $this->check( $this->guard( 1000 ), [ 'smliser', 'cache', 'stats' ] ) );
	}

	public function test_unknown_user_runs_silently() : void {
		$this->assertSame( [ true, '' ], $this->check( $this->guard( null ), [ 'smliser' ] ) );
	}

	public function test_root_is_refused_with_how_to_proceed() : void {
		[ $continue, $stderr ] = $this->check( $this->guard( 0 ), [ 'smliser', 'cache', 'stats' ] );

		$this->assertFalse( $continue );
		$this->assertStringContainsString( 'do not run this console as root', $stderr );
		$this->assertStringContainsString( '--allow-root', $stderr );
		$this->assertStringContainsString( 'SMLISER_ALLOW_ROOT=1', $stderr );
	}

	public function test_root_with_flag_runs_with_a_warning() : void {
		[ $continue, $stderr ] = $this->check( $this->guard( 0 ), [ 'smliser', 'cache', '--allow-root', 'stats' ] );

		$this->assertTrue( $continue );
		$this->assertStringStartsWith( 'Warning: running as root.', $stderr );
	}

	public function test_root_with_environment_variable_runs_with_a_warning() : void {
		foreach ( [ '1', 'true', 'YES', ' on ' ] as $value ) {
			[ $continue, $stderr ] = $this->check( $this->guard( 0, [ RootGuard::ENV => $value ] ), [ 'smliser' ] );

			$this->assertTrue( $continue, $value );
			$this->assertStringStartsWith( 'Warning:', $stderr, $value );
		}
	}

	public function test_falsy_environment_values_do_not_allow_root() : void {
		foreach ( [ '0', 'false', 'no', '' ] as $value ) {
			[ $continue ] = $this->check( $this->guard( 0, [ RootGuard::ENV => $value ] ), [ 'smliser' ] );

			$this->assertFalse( $continue, $value );
		}
	}

	public function test_only_the_exact_flag_counts() : void {
		$this->assertFalse( $this->guard( 0 )->is_allowed( [ 'smliser', '--allow-root=0', '--allow-roots', 'allow-root' ] ) );
	}

	public function test_flag_is_stripped_before_commands_see_it() : void {
		$this->assertSame(
			[ 'smliser', 'cache', 'stats', '--yes' ],
			RootGuard::strip_flag( [ 'smliser', '--allow-root', 'cache', 'stats', '--yes', '--allow-root' ] )
		);
	}

	/*
	|---------
	| KERNEL
	|---------
	*/

	/**
	 * @return array{0: ConsoleKernel, 1: resource}
	 */
	private function kernel( RootGuard $guard, bool $expect_boot ) : array {
		$app = $this->createMock( ApplicationEnvironment::class );
		$app->expects( $expect_boot ? $this->once() : $this->never() )->method( 'boot' );

		$handler = $this->createMock( ExecutionHandlerInterface::class );
		$handler->expects( $expect_boot ? $this->once() : $this->never() )->method( 'handle' )->willReturn( 0 );

		$stderr = fopen( 'php://memory', 'w+' );
		$kernel = ( new ConsoleKernel( $app, $handler, $this->createStub( Database::class ) ) )
			->with_root_guard( $guard, $stderr );

		return [ $kernel, $stderr ];
	}

	private function exit_code( ConsoleKernel $kernel ) : int {
		return ( new \ReflectionProperty( ConsoleKernel::class, 'exit_code' ) )->getValue( $kernel );
	}

	public function test_kernel_refuses_root_before_booting() : void {
		[ $kernel, $stderr ] = $this->kernel( $this->guard( 0 ), false );

		$kernel->boot()->run();

		$this->assertSame( RootGuard::EXIT_REFUSED, $this->exit_code( $kernel ) );
		rewind( $stderr );
		$this->assertStringContainsString( 'do not run this console as root', (string) stream_get_contents( $stderr ) );
	}

	public function test_kernel_boots_and_runs_for_a_regular_user() : void {
		[ $kernel ] = $this->kernel( $this->guard( 1000 ), true );

		$kernel->boot()->run();

		$this->assertSame( 0, $this->exit_code( $kernel ) );
	}

	public function test_kernel_runs_as_root_when_allowed() : void {
		[ $kernel, $stderr ] = $this->kernel( $this->guard( 0, [ RootGuard::ENV => '1' ] ), true );

		$kernel->boot()->run();

		rewind( $stderr );
		$this->assertStringStartsWith( 'Warning:', (string) stream_get_contents( $stderr ) );
	}
}
