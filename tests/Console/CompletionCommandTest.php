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
use SmartLicenseServer\Console\ScriptName;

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
}
