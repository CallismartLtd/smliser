<?php
/**
 * Shell completion command class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console\Commands
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console\Commands;

use SmartLicenseServer\Console\CommandInput;
use SmartLicenseServer\Console\CommandRegistry;
use SmartLicenseServer\Console\Completion\CommandCatalog;
use SmartLicenseServer\Console\Completion\ShellScriptGenerator;
use SmartLicenseServer\Console\Contracts\InputInterface;
use SmartLicenseServer\Console\Contracts\OutputInterface;
use SmartLicenseServer\Console\ScriptName;
use SmartLicenseServer\FileSystem\FileSystem;

/**
 * Print or save a Tab-completion script for bash, zsh or fish.
 *
 * Without a subcommand (or with `help`) it reads $SHELL and starts
 * with the commands that enable completion for that shell: for this
 * session, for the current user, and for every user of the machine.
 *
 * Usage:
 *   smliser completion bash
 *   smliser completion zsh --output=~/.zsh/completions/_smliser
 *   smliser completion fish --name=smliser
 *   smliser completion help
 */
class CompletionCommand extends AbstractCommand {

	/**
	 * Shells a script can be generated for.
	 */
	public const SHELLS = [ 'bash', 'zsh', 'fish' ];

	/**
	 * Constructor.
	 */
	public function __construct(
		protected CommandRegistry $registry,
		protected FileSystem $file_system,
		InputInterface $io,
		OutputInterface $output,
		ScriptName $script_name
	) {
		parent::__construct( $io, $output, $script_name );
	}

	/**
	 * {@inheritdoc}
	 */
	public static function name() : string {
		return 'completion';
	}

	/**
	 * {@inheritdoc}
	 */
	public function description() : string {
		return smliser__( 'Print or save a Tab-completion script for bash, zsh or fish.' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function help() : string {
		$prefix = $this->command_prefix();
		$script = (string) $this->script_name;

		return implode( PHP_EOL, [
			'Subcommands:',
			'  bash                    ' . smliser__( 'Print the bash completion script.' ),
			'  zsh                     ' . smliser__( 'Print the zsh completion script.' ),
			'  fish                    ' . smliser__( 'Print the fish completion script.' ),
			'  help                    ' . smliser__( 'Show this help message.' ),
			'',
			'OPTIONS',
			'   --output=<file>        ' . smliser__( 'Save the script to this file instead of printing it.' ),
			'   --name=<program>       ' . smliser__( 'Command name to complete, comma-separated for several.' ),
			'                          ' . sprintf(
				/* translators: 1: script name, e.g. smliser. 2: the same name run from the current directory, e.g. ./smliser. */
				smliser__( 'Default: %1$s and %2$s.' ),
				$script,
				'./' . $script
			),
			'',
			smliser__( 'The script lists the commands installed now. Generate it again after adding commands or extensions.' ),
			smliser__( 'Completion works when the program is run by its name, not through "php": make it executable or add an alias.' ),
			'',
			'Examples:',
			"  source <({$prefix} bash)",
			"  {$prefix} bash --output=~/.local/share/bash-completion/completions/{$script}",
			"  {$prefix} zsh --output=~/.zsh/completions/_{$script}",
			"  {$prefix} fish --output=~/.config/fish/completions/{$script}.fish",
		] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_subcommands() : array {
		return [
			'bash' => [ $this, 'handle_bash' ],
			'zsh'  => [ $this, 'handle_zsh' ],
			'fish' => [ $this, 'handle_fish' ],
			'help' => [ $this, 'handle_help' ],
		];
	}

	/**
	 * {@inheritdoc}
	 *
	 * Without a subcommand, prints help.
	 */
	public function run( CommandInput $input ) : int {
		return $this->handle_help();
	}

	/**
	 * {@inheritdoc}
	 *
	 * Starts with how to enable completion in the user's own shell.
	 */
	public function handle_help() : int {
		$shell = self::shell_from_path( $this->login_shell() );

		if ( null === $shell ) {
			$this->output->info( smliser__( 'Could not tell which shell you use ($SHELL is not bash, zsh or fish). The examples below cover all three.' ) );
		} else {
			/* translators: %s: shell name, e.g. bash. */
			$this->output->info( sprintf( smliser__( 'Your shell is %s. To enable Tab completion:' ), $shell ) );

			foreach ( $this->enable_steps( $shell ) as [ $label, $command ] ) {
				$this->output->writeln( '  ' . $label );

				if ( '' !== $command ) {
					$this->output->writeln( '    ' . $command );
				}
			}
		}

		$this->output->newline();

		return parent::handle_help();
	}

	/**
	 * The commands that enable completion in a shell.
	 *
	 * Each step is [label, command]; a note has an empty command. The commands always use the
	 * script name, even inside the interactive shell, because they are
	 * typed at the system shell prompt.
	 *
	 * @param string $shell One of SHELLS.
	 * @return array<int, array{0: string, 1: string}>
	 */
	public function enable_steps( string $shell ) : array {
		$script  = (string) $this->script_name;
		$program = $script . ' ' . static::name() . ' ' . $shell;

		[ $now, $user, $system, $note ] = match ( $shell ) {
			'bash' => [
				"source <({$program})",
				"{$program} --output=~/.local/share/bash-completion/completions/{$script}",
				"{$program} | sudo tee /etc/bash_completion.d/{$script} > /dev/null",
				'',
			],
			'zsh'  => [
				"source <({$program})",
				"{$program} --output=~/.zsh/completions/_{$script}",
				"{$program} | sudo tee /usr/local/share/zsh/site-functions/_{$script} > /dev/null",
				sprintf(
					/* translators: 1: line to add to ~/.zshrc, e.g. fpath=(~/.zsh/completions $fpath). */
					smliser__( 'Then add %1$s before compinit in ~/.zshrc.' ),
					'fpath=(~/.zsh/completions $fpath)'
				),
			],
			default => [
				"{$program} | source",
				"{$program} --output=~/.config/fish/completions/{$script}.fish",
				"{$program} | sudo tee /etc/fish/completions/{$script}.fish > /dev/null",
				'',
			],
		};

		$steps = [
			[ smliser__( 'Try it in this terminal only:' ), $now ],
			[ smliser__( 'Keep it for your user (open a new terminal afterwards):' ), $user ],
		];

		if ( '' !== $note ) {
			$steps[] = [ $note, '' ];
		}

		$steps[] = [ smliser__( 'Or install it for every user of this machine (asks for your password):' ), $system ];

		return $steps;
	}

	/**
	 * The shell named by a $SHELL path, if completion supports it.
	 *
	 * @param string|false $path E.g. /bin/bash, /usr/bin/zsh.
	 * @return string|null One of SHELLS, or null.
	 */
	public static function shell_from_path( string|false $path ) : ?string {
		if ( ! is_string( $path ) || '' === trim( $path ) ) {
			return null;
		}

		$name = basename( trim( $path ) );

		return in_array( $name, self::SHELLS, true ) ? $name : null;
	}

	/**
	 * The user's login shell, from $SHELL.
	 *
	 * @return string|false
	 */
	protected function login_shell() : string|false {
		return getenv( 'SHELL' );
	}

	/*
	|----------------------
	| SUBCOMMAND HANDLERS
	|----------------------
	*/

	/**
	 * Handle `completion bash`.
	 *
	 * @param CommandInput $input
	 * @return int
	 */
	public function handle_bash( CommandInput $input ) : int {
		return $this->emit( 'bash', $input );
	}

	/**
	 * Handle `completion zsh`.
	 *
	 * @param CommandInput $input
	 * @return int
	 */
	public function handle_zsh( CommandInput $input ) : int {
		return $this->emit( 'zsh', $input );
	}

	/**
	 * Handle `completion fish`.
	 *
	 * @param CommandInput $input
	 * @return int
	 */
	public function handle_fish( CommandInput $input ) : int {
		return $this->emit( 'fish', $input );
	}

	/*
	|-----------
	| HELPERS
	|-----------
	*/

	/**
	 * Generate the script and print it, or save it with --output.
	 *
	 * @param string       $shell
	 * @param CommandInput $input
	 * @return int
	 */
	private function emit( string $shell, CommandInput $input ) : int {
		try {
			$generator = new ShellScriptGenerator(
				new CommandCatalog( $this->registry->get_commands() ),
				$this->programs( $input )
			);
		} catch ( \InvalidArgumentException ) {
			$this->output->error( smliser__( 'Use letters, digits, ".", "_", "-" and "/" in --name.' ) );
			return 1;
		}

		$script = $generator->generate( $shell );
		$output = $input->get_option( 'output' );

		if ( ! $input->has_option( 'output' ) ) {
			// Raw write: the script must reach the pipe unchanged, without
			// colors or verbosity filtering.
			fwrite( \STDOUT, $script );
			return 0;
		}

		if ( ! is_string( $output ) || '' === trim( $output ) ) {
			$this->output->error( smliser__( 'Give a file path with --output=<file>.' ) );
			return 1;
		}

		$path = $this->expand_home( trim( $output ) );

		if ( ! $this->file_system->put_contents( $path, $script ) ) {
			/* translators: %s: file path. */
			$this->output->error( sprintf( smliser__( 'Could not write %s.' ), $path ) );
			return 1;
		}

		/* translators: 1: shell name, e.g. bash. 2: file path. */
		$this->output->success( sprintf( smliser__( 'Saved the %1$s completion script to %2$s.' ), $shell, $path ) );
		$this->output->writeln( $this->load_hint( $shell, $path ) );

		return 0;
	}

	/**
	 * The program names to complete: --name, or the script name run
	 * directly and from the current directory.
	 *
	 * @param CommandInput $input
	 * @return string[]
	 */
	private function programs( CommandInput $input ) : array {
		$names = $input->get_option( 'name' );

		if ( is_string( $names ) && '' !== trim( $names ) ) {
			return array_map( 'trim', explode( ',', $names ) );
		}

		if ( is_array( $names ) && [] !== $names ) {
			return array_map( static fn( $name ) : string => trim( (string) $name ), $names );
		}

		$script = (string) $this->script_name;

		return [ $script, './' . $script ];
	}

	/**
	 * Expand a leading "~/" to the home directory.
	 *
	 * @param string $path
	 * @return string
	 */
	private function expand_home( string $path ) : string {
		if ( ! str_starts_with( $path, '~/' ) ) {
			return $path;
		}

		$home = getenv( 'HOME' ) ?: ( $_SERVER['HOME'] ?? '' );

		return '' === $home ? $path : rtrim( (string) $home, '/' ) . substr( $path, 1 );
	}

	/**
	 * How to load the saved script.
	 *
	 * @param string $shell
	 * @param string $path
	 * @return string
	 */
	private function load_hint( string $shell, string $path ) : string {
		return match ( $shell ) {
			/* translators: %s: shell command that loads the script, e.g. source /path/file. */
			'bash' => sprintf( smliser__( 'Load it from ~/.bashrc with: %s' ), 'source ' . escapeshellarg( $path ) ),
			/* translators: %s: shell command that loads the script, e.g. source /path/file. */
			'zsh'  => sprintf( smliser__( 'Put its folder in $fpath before compinit in ~/.zshrc, or load it after compinit with: %s' ), 'source ' . escapeshellarg( $path ) ),
			default => smliser__( 'Fish loads it from ~/.config/fish/completions automatically; open a new shell.' ),
		};
	}
}
