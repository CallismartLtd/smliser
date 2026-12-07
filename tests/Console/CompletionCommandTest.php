<?php
/**
 * Completion command hint tests.
 *
 * `smliser completion` reads $SHELL and starts with the commands that
 * enable completion in that shell.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Console\Commands\AbstractCommand;
use SmartLicenseServer\Console\Commands\CompletionCommand;
use SmartLicenseServer\Console\CommandRegistry;
use SmartLicenseServer\Console\Contracts\InputInterface;
use SmartLicenseServer\Console\Contracts\OutputInterface;
use SmartLicenseServer\Console\ScriptName;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\FileSystem;

// help() calls is_interactive_shell(); the full app bootstrap is not loaded here.
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/conditional-functions.php';

final class CompletionCommandTest extends TestCase {

	private function command( string $script = 'smliser' ) : CompletionCommand {
		$command = ( new \ReflectionClass( CompletionCommand::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( AbstractCommand::class, 'script_name' ) )->setValue( $command, new ScriptName( $script ) );

		return $command;
	}

	/**
	 * @param array<int, array{0: string, 1: string}> $steps
	 * @return string[]
	 */
	private function commands( array $steps ) : array {
		return array_values( array_filter( array_column( $steps, 1 ) ) );
	}

	public function test_shell_is_read_from_the_path() : void {
		$this->assertSame( 'bash', CompletionCommand::shell_from_path( '/bin/bash' ) );
		$this->assertSame( 'zsh', CompletionCommand::shell_from_path( '/usr/bin/zsh' ) );
		$this->assertSame( 'fish', CompletionCommand::shell_from_path( "/usr/local/bin/fish\n" ) );
	}

	public function test_unsupported_or_missing_shell_is_null() : void {
		$this->assertNull( CompletionCommand::shell_from_path( '/bin/sh' ) );
		$this->assertNull( CompletionCommand::shell_from_path( '/usr/bin/tcsh' ) );
		$this->assertNull( CompletionCommand::shell_from_path( '' ) );
		$this->assertNull( CompletionCommand::shell_from_path( false ) );
	}

	public function test_install_paths_follow_shell_user_conventions() : void {
		$this->assertSame(
			'/home/alice/.local/share/bash-completion/completions/smliser',
			CompletionCommand::install_path( 'bash', 'smliser', '/home/alice', '/home/alice/.local/share', '/home/alice/.config' )
		);
		$this->assertSame(
			'/home/alice/.zsh/completions/_smliser',
			CompletionCommand::install_path( 'zsh', 'smliser', '/home/alice', '/home/alice/.local/share', '/home/alice/.config' )
		);
		$this->assertSame(
			'/custom/config/fish/completions/smliser.fish',
			CompletionCommand::install_path( 'fish', 'smliser', '/home/alice', '/home/alice/.local/share', '/custom/config' )
		);
	}

	public function test_install_path_rejects_unsupported_shell_and_unsafe_names() : void {
		$this->expectException( \InvalidArgumentException::class );

		CompletionCommand::install_path( 'sh', 'smliser', '/home/alice', '/home/alice/.local/share', '/home/alice/.config' );
	}

	public function test_install_writes_zsh_completion_and_configures_fpath_before_compinit() : void {
		$home    = sys_get_temp_dir() . '/smliser-completion-' . bin2hex( random_bytes( 6 ) );
		$zshrc   = $home . '/.zshrc';
		$target  = $home . '/.zsh/completions/_smliser';
		$old_env = [];

		foreach ( [ 'SHELL', 'HOME', 'ZDOTDIR' ] as $name ) {
			$old_env[ $name ] = getenv( $name );
		}

		try {
			mkdir( $home, 0755, true );
			file_put_contents( $zshrc, "autoload -Uz compinit\ncompinit\n" );
			putenv( 'SHELL=/bin/zsh' );
			putenv( 'HOME=' . $home );
			putenv( 'ZDOTDIR=' . $home );

			$filesystem = ( new \ReflectionClass( FileSystem::class ) )->newInstanceWithoutConstructor();
			( new \ReflectionProperty( FileSystem::class, 'adapter' ) )->setValue( $filesystem, new DirectFileSystem() );

			$registry = $this->createStub( CommandRegistry::class );
			$registry->method( 'get_commands' )->willReturn( [] );

			$output = $this->createMock( OutputInterface::class );
			$output->expects( $this->exactly( 2 ) )->method( 'success' );

			$command = new CompletionCommand(
				$registry,
				$filesystem,
				$this->createStub( InputInterface::class ),
				$output,
				new ScriptName( 'smliser' )
			);

			$this->assertSame( 0, $command->handle_install( new \SmartLicenseServer\Console\CommandInput() ) );
			$this->assertFileExists( $target );

			$config = file_get_contents( $zshrc );
			$this->assertIsString( $config );
			$this->assertLessThan( strpos( $config, 'autoload -Uz compinit' ), strpos( $config, 'fpath=(' ) );
			$this->assertSame( 1, substr_count( $config, 'fpath=(' ) );

			file_put_contents( $zshrc, "# zsh configuration without completion setup\n" );
			$this->assertSame( 0, $command->handle_install( new \SmartLicenseServer\Console\CommandInput() ) );
			$config = file_get_contents( $zshrc );
			$this->assertIsString( $config );
			$this->assertStringContainsString( "autoload -Uz compinit\ncompinit\n", $config );
		} finally {
			foreach ( $old_env as $name => $value ) {
				false === $value ? putenv( $name ) : putenv( $name . '=' . $value );
			}

			if ( is_file( $target ) ) {
				unlink( $target );
			}
			if ( is_dir( dirname( $target ) ) ) {
				rmdir( dirname( $target ) );
			}
			if ( is_dir( dirname( dirname( $target ) ) ) ) {
				rmdir( dirname( dirname( $target ) ) );
			}
			if ( is_file( $zshrc ) ) {
				unlink( $zshrc );
			}
			if ( is_dir( $home ) ) {
				rmdir( $home );
			}
		}
	}

	public function test_bash_steps() : void {
		$this->assertSame( [
			'source <(smliser completion bash)',
			'smliser completion bash --output=~/.local/share/bash-completion/completions/smliser',
			'smliser completion bash | sudo tee /etc/bash_completion.d/smliser > /dev/null',
		], $this->commands( $this->command()->enable_steps( 'bash' ) ) );
	}

	public function test_zsh_steps_explain_fpath() : void {
		$steps = $this->command()->enable_steps( 'zsh' );

		$this->assertSame( [
			'source <(smliser completion zsh)',
			'smliser completion zsh --output=~/.zsh/completions/_smliser',
			'smliser completion zsh | sudo tee /usr/local/share/zsh/site-functions/_smliser > /dev/null',
		], $this->commands( $steps ) );
		$this->assertStringContainsString( 'fpath=(~/.zsh/completions $fpath)', implode( ' ', array_column( $steps, 0 ) ) );
	}

	public function test_fish_steps() : void {
		$this->assertSame( [
			'smliser completion fish | source',
			'smliser completion fish --output=~/.config/fish/completions/smliser.fish',
			'smliser completion fish | sudo tee /etc/fish/completions/smliser.fish > /dev/null',
		], $this->commands( $this->command()->enable_steps( 'fish' ) ) );
	}

	public function test_steps_use_the_script_name() : void {
		foreach ( CompletionCommand::SHELLS as $shell ) {
			foreach ( $this->commands( $this->command( 'licensectl' )->enable_steps( $shell ) ) as $line ) {
				$this->assertStringStartsWith( 'licensectl completion ' . $shell, ltrim( $line, 'source <(' ) );
				$this->assertStringNotContainsString( 'smliser', $line );
			}
		}
	}

	public function test_help_starts_with_the_users_shell() : void {
		$command = new class () extends CompletionCommand {
			public string|false $shell = '/bin/bash';

			public function __construct() {}

			protected function login_shell() : string|false {
				return $this->shell;
			}
		};
		( new \ReflectionProperty( AbstractCommand::class, 'script_name' ) )->setValue( $command, new ScriptName( 'smliser' ) );

		$help = $command->help();
		$this->assertStringStartsWith( 'Your shell is bash.', $help );
		$this->assertStringContainsString( 'sudo tee /etc/bash_completion.d/smliser', $help );

		$command->shell = '/bin/sh';
		$this->assertStringStartsWith( 'Could not tell which shell you use', $command->help() );
		$this->assertStringNotContainsString( 'sudo tee', $command->help() );
	}
}
