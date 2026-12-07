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
 * Print, save or install a Tab-completion script for bash, zsh or fish.
 *
 * Its help (`completion`, `completion help`, `completion --help` and
 * `help completion`) reads $SHELL and starts with the commands that
 * enable completion for that shell: for this session, for the current
 * user, and for every user of the machine.
 *
 * Usage:
 *   smliser completion install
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
		return smliser__( 'Print, save or install a Tab-completion script for bash, zsh or fish.' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function help() : string {
		$prefix = $this->command_prefix();
		$script = (string) $this->script_name;

		return implode( PHP_EOL, [
			...$this->shell_section(),
			'',
			'Subcommands:',
			'  install                 ' . smliser__( 'Install completion for the shell in $SHELL.' ),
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
			'install' => [ $this, 'handle_install' ],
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
	 * How to enable completion in the user's own shell, as help lines.
	 *
	 * @return string[]
	 */
	public function shell_section() : array {
		$shell = self::shell_from_path( $this->login_shell() );

		if ( null === $shell ) {
			return [ smliser__( 'Could not tell which shell you use ($SHELL is not bash, zsh or fish). The examples below cover all three.' ) ];
		}

		/* translators: %s: shell name, e.g. bash. */
		$lines = [ sprintf( smliser__( 'Your shell is %s. To enable Tab completion:' ), $shell ) ];

		foreach ( $this->enable_steps( $shell ) as [ $label, $command ] ) {
			$lines[] = '  ' . $label;

			if ( '' !== $command ) {
				$lines[] = '    ' . $command;
			}
		}

		return $lines;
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

	/**
	 * Install completion for the current user in the shell named by $SHELL.
	 *
	 * @param CommandInput $input
	 * @return int
	 */
	public function handle_install( CommandInput $input ) : int {
		$shell = self::shell_from_path( $this->login_shell() );

		if ( null === $shell ) {
			$this->output->error( smliser__( 'Set $SHELL to bash, zsh or fish to install completion automatically.' ) );
			return 1;
		}

		$home = $this->home_directory();

		if ( '' === $home ) {
			$this->output->error( smliser__( 'Set $HOME to install completion for the current user.' ) );
			return 1;
		}

		$program = (string) $this->script_name;

		try {
			$path = self::install_path(
				$shell,
				$program,
				$home,
				$this->absolute_environment_path( 'XDG_DATA_HOME', $home . '/.local/share' ),
				$this->absolute_environment_path( 'XDG_CONFIG_HOME', $home . '/.config' )
			);
		} catch ( \InvalidArgumentException ) {
			$this->output->error( smliser__( 'The shell or command name cannot be used for completion installation.' ) );
			return 1;
		}

		try {
			$script = ( new ShellScriptGenerator(
				new CommandCatalog( $this->registry->get_commands() ),
				[ $program, './' . $program ]
			) )->generate( $shell );
		} catch ( \InvalidArgumentException ) {
			$this->output->error( smliser__( 'Use letters, digits, ".", "_", "-" and "/" in the command name.' ) );
			return 1;
		}

		if ( ! $this->file_system->put_contents( $path, $script ) ) {
			$this->output->error( sprintf( smliser__( 'Could not write %s.' ), $path ) );
			return 1;
		}

		if ( 'zsh' === $shell && ! $this->configure_zsh( $path, $home ) ) {
			return 1;
		}

		$this->output->success( sprintf( smliser__( 'Installed the %1$s completion script for the current user at %2$s.' ), $shell, $path ) );

		return 0;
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
	 * Return the completion file path for a user's shell.
	 *
	 * @param string $shell
	 * @param string $program
	 * @param string $home
	 * @param string $data_home
	 * @param string $config_home
	 * @return string
	 */
	public static function install_path( string $shell, string $program, string $home, string $data_home, string $config_home ) : string {
		if ( ! in_array( $shell, self::SHELLS, true ) || '' === $home || basename( $program ) !== $program || 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $program ) ) {
			throw new \InvalidArgumentException( 'Invalid shell completion installation target.' );
		}

		return match ( $shell ) {
			'bash' => rtrim( $data_home, '/\\' ) . '/bash-completion/completions/' . $program,
			'zsh'  => rtrim( $home, '/\\' ) . '/.zsh/completions/_' . $program,
			'fish' => rtrim( $config_home, '/\\' ) . '/fish/completions/' . $program . '.fish',
		};
	}

	/**
	 * Add the installed completion directory to zsh's fpath before compinit.
	 *
	 * @param string $completion_path
	 * @param string $home
	 * @return bool
	 */
	private function configure_zsh( string $completion_path, string $home ) : bool {
		$zdotdir = getenv( 'ZDOTDIR' );
		$zdotdir = is_string( $zdotdir ) && str_starts_with( trim( $zdotdir ), '/' ) ? trim( $zdotdir ) : $home;
		$rc_path = rtrim( $zdotdir, '/\\' ) . '/.zshrc';
		$current = $this->file_system->is_file( $rc_path ) ? $this->file_system->get_contents( $rc_path ) : '';

		if ( false === $current ) {
			$this->output->error( sprintf( smliser__( 'Could not read %s.' ), $rc_path ) );
			return false;
		}

		$fpath_line = 'fpath=(' . escapeshellarg( dirname( $completion_path ) ) . ' $fpath)';
		$has_fpath  = str_contains( $current, $fpath_line );
		$compinit_pattern = '/^[ \t]*(?!#)(?:autoload\b[^\r\n]*\bcompinit\b|(?:if[ \t]+)?(?:command[ \t]+)?compinit\b)/m';
		$has_compinit = (bool) preg_match( $compinit_pattern, $current );

		if ( $has_fpath && $has_compinit ) {
			return true;
		}

		if ( ! $has_fpath && $has_compinit ) {
			$insert_at = 0;

			if ( preg_match( $compinit_pattern, $current, $match, PREG_OFFSET_CAPTURE ) ) {
				$insert_at = $match[0][1];
			}

			$updated = substr( $current, 0, $insert_at )
				. $fpath_line . PHP_EOL
				. substr( $current, $insert_at );
		} else {
			$setup = ( $has_fpath ? '' : $fpath_line . PHP_EOL );

			if ( ! $has_compinit ) {
				$setup .= "autoload -Uz compinit\ncompinit\n";
			}

			$updated = rtrim( $current ) . ( '' === $current ? '' : PHP_EOL ) . $setup;
		}

		if ( ! $this->file_system->put_contents( $rc_path, $updated ) ) {
			$this->output->error( sprintf( smliser__( 'Could not write %s.' ), $rc_path ) );
			return false;
		}

		return true;
	}

	/**
	 * Resolve a valid absolute XDG directory or its default.
	 *
	 * @param string $name
	 * @param string $default
	 * @return string
	 */
	private function absolute_environment_path( string $name, string $default ) : string {
		$value = getenv( $name );

		return is_string( $value ) && str_starts_with( $value, '/' ) ? rtrim( $value, '/' ) : $default;
	}

	/**
	 * The home directory for the current user.
	 *
	 * @return string
	 */
	private function home_directory() : string {
		$home = getenv( 'HOME' ) ?: ( $_SERVER['HOME'] ?? '' );

		if ( ! is_string( $home ) ) {
			return '';
		}

		$home = trim( $home );

		return '/' === $home ? '/' : rtrim( $home, '/\\' );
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
