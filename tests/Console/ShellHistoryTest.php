<?php
/**
 * Shell history persistence tests.
 *
 * The history file must keep every session: each flush appends one
 * block through the filesystem API instead of replacing the file.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Console\HistoryAwareInput;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

require_once __DIR__ . '/ConsoleFixtures.php';

final class ShellHistoryTest extends TestCase {

	private string $dir;

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-history-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir );
	}

	protected function tearDown() : void {
		foreach ( glob( $this->dir . '/{,.}*', GLOB_BRACE ) ?: [] as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}

		@rmdir( $this->dir . '/nested' );
		@rmdir( $this->dir );
	}

	/**
	 * A FileSystem over a real DirectFileSystem, without touching the
	 * process-wide singleton.
	 */
	private function fs() : FileSystem {
		$fs = ( new \ReflectionClass( FileSystem::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( FileSystem::class, 'adapter' ) )->setValue( $fs, new DirectFileSystem() );

		return $fs;
	}

	/**
	 * One shell session: load history, submit commands, flush.
	 *
	 * @param string[] $commands
	 * @return string[] What ↑ could recall at the start of the session.
	 */
	private function session( string $path, array $commands ) : array {
		$input = new HistoryAwareInput(
			new NullInput(),
			new FixedWidthTerminal(),
			$path,
			$this->fs(),
			fopen( 'php://memory', 'r' ),
			fopen( 'php://memory', 'w' )
		);

		( new \ReflectionMethod( HistoryAwareInput::class, 'load_history' ) )->invoke( $input );
		$recall = ( new \ReflectionProperty( HistoryAwareInput::class, 'history' ) )->getValue( $input );

		$push = new \ReflectionMethod( HistoryAwareInput::class, 'history_push' );
		foreach ( $commands as $command ) {
			$push->invoke( $input, $command );
		}

		$input->flush_history();

		return $recall;
	}

	public function test_every_session_is_kept() : void {
		$path = $this->dir . '/.shell_history';

		$this->assertSame( [], $this->session( $path, [ 'license list', 'cache clear' ] ) );
		$this->assertSame( [ 'license list', 'cache clear' ], $this->session( $path, [ 'whoami' ] ) );
		$this->assertSame( [ 'license list', 'cache clear', 'whoami' ], $this->session( $path, [] ) );

		$contents = (string) file_get_contents( $path );
		$this->assertSame( 2, substr_count( $contents, '# smliser-session: ' ) );
		$this->assertMatchesRegularExpression( '/license list\R+cache clear\R+# smliser-session: [^\n]+\R+whoami\R$/', $contents );
	}

	public function test_new_history_file_is_owner_only() : void {
		$path = $this->dir . '/.shell_history';
		$this->session( $path, [ 'whoami' ] );

		$this->assertSame( 0600, fileperms( $path ) & 0777 );
	}

	public function test_append_creates_and_keeps_contents() : void {
		$adapter = new DirectFileSystem();
		$path    = $this->dir . '/nested/log.txt';

		$this->assertTrue( $adapter->append_contents( $path, "one\n" ) );
		$this->assertTrue( $adapter->append_contents( $path, "two\n" ) );
		$this->assertSame( "one\ntwo\n", file_get_contents( $path ) );
		$this->assertSame( 0644, fileperms( $path ) & 0777 );

		unlink( $path );
	}

	public function test_append_leaves_existing_permissions_alone() : void {
		$path = $this->dir . '/kept.txt';
		file_put_contents( $path, 'a' );
		chmod( $path, 0640 );

		$this->assertTrue( ( new DirectFileSystem() )->append_contents( $path, 'b', 0600 ) );
		$this->assertSame( 'ab', file_get_contents( $path ) );
		$this->assertSame( 0640, fileperms( $path ) & 0777 );
	}

	public function test_append_refuses_a_directory() : void {
		$this->assertFalse( ( new DirectFileSystem() )->append_contents( $this->dir, 'x' ) );
		$this->assertFalse( ( new DirectFileSystem() )->append_contents( '', 'x' ) );
	}
}
