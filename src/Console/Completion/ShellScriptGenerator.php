<?php
/**
 * Shell completion script generator class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console\Completion
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console\Completion;

use InvalidArgumentException;

/**
 * Writes a static completion script for bash, zsh or fish.
 *
 * The script embeds the catalog (commands, subcommands, options), so a
 * Tab press in the real shell never boots the application. Regenerate
 * it after adding commands or extensions. Argument values from
 * CompletableCommandInterface are not included: those are dynamic and
 * only the interactive shell offers them.
 */
final class ShellScriptGenerator {

	/**
	 * Supported shells.
	 */
	public const SHELLS = [ 'bash', 'zsh', 'fish' ];

	/**
	 * @param CommandCatalog $catalog
	 * @param string[]       $programs Command names to register the completion for
	 *                                 (e.g. "smliser", "./smliser").
	 */
	public function __construct(
		private CommandCatalog $catalog,
		private array $programs
	) {
		$this->programs = array_values( array_unique( array_filter(
			$programs,
			static fn( $program ) : bool => is_string( $program ) && (bool) preg_match( '#^[A-Za-z0-9_./-]+$#', $program )
		) ) );

		if ( [] === $this->programs ) {
			throw new InvalidArgumentException( 'At least one valid program name is required.' );
		}
	}

	/**
	 * Generate the script for a shell.
	 *
	 * @param string $shell One of self::SHELLS.
	 * @return string
	 * @throws InvalidArgumentException For an unsupported shell.
	 */
	public function generate( string $shell ) : string {
		return match ( $shell ) {
			'bash'  => $this->bash(),
			'zsh'   => $this->zsh(),
			'fish'  => $this->fish(),
			default => throw new InvalidArgumentException( sprintf( 'Unsupported shell "%s".', $shell ) ),
		};
	}

	/**
	 * The function name used in the bash and zsh scripts, unique per
	 * first program name so two installs can coexist.
	 *
	 * @return string
	 */
	private function function_name( string $suffix = '' ) : string {
		$slug = preg_replace( '/[^A-Za-z0-9_]/', '_', basename( $this->programs[0] ) ) ?? 'smliser';

		return '_' . $slug . $suffix;
	}

	/*
	|--------
	| BASH
	|--------
	*/

	/**
	 * @return string
	 */
	private function bash() : string {
		$fn       = $this->function_name( '_complete' );
		$commands = $this->quote( $this->words( array_merge( $this->catalog->command_names(), Completer::ROUTER_COMMANDS ) ) );
		$names    = $this->quote( $this->words( $this->catalog->command_names() ) );
		$global   = $this->quote( $this->words( array_merge( Completer::GLOBAL_FLAGS, [ '--interactive' ] ) ) );
		$flags    = $this->quote( $this->words( Completer::COMMAND_FLAGS ) );
		$programs = implode( ' ', array_map( [ $this, 'quote' ], $this->programs ) );
		$cases    = '';

		foreach ( $this->catalog->command_names() as $name ) {
			$cases .= sprintf(
				"\t\t%s) subs=%s; opts=\"\$opts \"%s ;;\n",
				$this->quote( $name ),
				$this->quote( $this->words( array_keys( $this->catalog->subcommands( $name ) ) ) ),
				$this->quote( $this->words( $this->catalog->options( $name ) ) )
			);
		}

		$header = $this->header( 'bash', '~/.bashrc', 'source <(%s completion bash)' );

		return <<<BASH
{$header}
{$fn}() {
	local line="\${COMP_LINE:0:COMP_POINT}"
	local -a words
	read -r -a words <<< "\$line"
	[[ "\$line" =~ [[:space:]]\$ || \${#words[@]} -eq 0 ]] && words+=( "" )

	local cur="\${words[\${#words[@]}-1]}"
	local cmd="" i n=0
	for (( i = 1; i < \${#words[@]} - 1; i++ )); do
		[[ "\${words[i]}" == -* ]] && continue
		(( n == 0 )) && cmd="\${words[i]}"
		(( n++ ))
	done

	local subs="" opts={$flags} list=""
	case "\$cmd" in
		"") if [[ "\$cur" == -* ]]; then list={$global}; else list={$commands}; fi ;;
		help) (( n == 1 )) && [[ "\$cur" != -* ]] && list={$names} ;;
{$cases}		*) return 0 ;;
	esac

	if [[ -z "\$list" && -n "\$cmd" && "\$cmd" != help ]]; then
		if [[ "\$cur" == -* ]]; then
			[[ "\$cur" == *=* ]] && return 0
			list="\$opts"
		elif (( n == 1 && \${#words[@]} == 3 )); then
			list="\$subs"
		fi
	fi

	COMPREPLY=( \$(compgen -W "\$list" -- "\$cur") )

	# Bash splits words at ":" and "=", so drop what it already has.
	local colon_prefix="\${cur%"\${cur##*[:=]}"}"
	if [[ -n "\$colon_prefix" ]]; then
		for i in "\${!COMPREPLY[@]}"; do
			COMPREPLY[i]="\${COMPREPLY[i]#"\$colon_prefix"}"
		done
	fi

	if [[ \${#COMPREPLY[@]} -eq 1 && "\${COMPREPLY[0]}" == *= ]]; then
		compopt -o nospace 2>/dev/null
	fi
	return 0
}
complete -o default -F {$fn} {$programs}

BASH;
	}

	/*
	|-------
	| ZSH
	|-------
	*/

	/**
	 * @return string
	 */
	private function zsh() : string {
		$fn       = $this->function_name();
		// Program names are validated to a shell-safe character set, and
		// the #compdef line must not be quoted.
		$programs = implode( ' ', $this->programs );
		$described_commands = $this->zsh_described(
			array_merge(
				array_combine(
					$this->catalog->command_names(),
					array_map( [ $this->catalog, 'description' ], $this->catalog->command_names() )
				) ?: [],
				array_fill_keys( Completer::ROUTER_COMMANDS, '' )
			)
		);
		$names    = $this->zsh_described(
			array_combine(
				$this->catalog->command_names(),
				array_map( [ $this->catalog, 'description' ], $this->catalog->command_names() )
			) ?: []
		);
		$global   = $this->zsh_array( array_merge( Completer::GLOBAL_FLAGS, [ '--interactive' ] ) );
		$flags    = $this->zsh_array( Completer::COMMAND_FLAGS );
		$cases    = '';

		foreach ( $this->catalog->command_names() as $name ) {
			$cases .= sprintf(
				"\t\t%s) subs=( %s ); opts+=( %s ) ;;\n",
				$this->quote( $name ),
				$this->zsh_described( $this->catalog->subcommands( $name ) ),
				$this->zsh_array( $this->catalog->options( $name ) )
			);
		}

		$header = $this->header( 'zsh', '~/.zshrc', 'source <(%s completion zsh)' );

		return <<<ZSH
#compdef {$programs}
{$header}
{$fn}() {
	local cur="\${words[CURRENT]}" cmd="" w
	local -i i n=0
	for (( i = 2; i < CURRENT; i++ )); do
		w="\${words[i]}"
		[[ "\$w" == -* ]] && continue
		(( n == 0 )) && cmd="\$w"
		(( n++ ))
	done

	local -a subs opts
	opts=( {$flags} )

	case "\$cmd" in
		'')
			if [[ "\$cur" == -* ]]; then
				local -a global; global=( {$global} )
				compadd -- \$global
			else
				local -a commands; commands=( {$described_commands} )
				_describe -t commands 'command' commands
			fi
			return ;;
		help)
			if (( n == 1 )) && [[ "\$cur" != -* ]]; then
				local -a commands; commands=( {$names} )
				_describe -t commands 'command' commands
			fi
			return ;;
{$cases}		*) _files; return ;;
	esac

	if [[ "\$cur" == -* ]]; then
		[[ "\$cur" == *=* ]] && return
		local o
		for o in \$opts; do
			if [[ "\$o" == *= ]]; then compadd -S '' -- "\$o"; else compadd -- "\$o"; fi
		done
	elif (( n == 1 && CURRENT == 3 && \${#subs} > 0 )); then
		_describe -t subcommands 'subcommand' subs
	else
		_files
	fi
}

if [[ "\$funcstack[1]" == "{$fn}" ]]; then
	{$fn} "\$@"
else
	compdef {$fn} {$programs}
fi

ZSH;
	}

	/*
	|--------
	| FISH
	|--------
	*/

	/**
	 * @return string
	 */
	private function fish() : string {
		$lines    = [ $this->header( 'fish', '~/.config/fish/completions/smliser.fish', '%s completion fish | source' ), '' ];
		$commands = $this->catalog->command_names();
		$all      = implode( ' ', array_merge( $commands, Completer::ROUTER_COMMANDS ) );

		foreach ( $this->programs as $program ) {
			$c = $this->quote( $program );

			$lines[] = "complete -c {$c} -f";

			foreach ( $commands as $name ) {
				$lines[] = sprintf(
					'complete -c %s -n %s -a %s -d %s',
					$c,
					$this->quote( "not __fish_seen_subcommand_from {$all}" ),
					$this->quote( $name ),
					$this->quote( $this->catalog->description( $name ) )
				);
			}

			foreach ( Completer::ROUTER_COMMANDS as $name ) {
				$lines[] = sprintf(
					'complete -c %s -n %s -a %s',
					$c,
					$this->quote( "not __fish_seen_subcommand_from {$all}" ),
					$this->quote( $name )
				);
			}

			foreach ( [ 'allow-root', 'interactive', 'version', 'info', 'help', 'verbose', 'quiet' ] as $flag ) {
				$lines[] = sprintf( 'complete -c %s -l %s', $c, $flag );
			}

			$lines[] = sprintf(
				'complete -c %s -n %s -a %s',
				$c,
				$this->quote( '__fish_seen_subcommand_from help; and test (count (commandline -opc)) -eq 2' ),
				$this->quote( implode( ' ', $commands ) )
			);

			foreach ( $commands as $name ) {
				$subcommands = $this->catalog->subcommands( $name );
				$sub_names   = implode( ' ', array_keys( $subcommands ) );

				foreach ( $subcommands as $sub => $description ) {
					$line = sprintf(
						'complete -c %s -n %s -a %s',
						$c,
						$this->quote( "__fish_seen_subcommand_from {$name}; and not __fish_seen_subcommand_from {$sub_names}" ),
						$this->quote( (string) $sub )
					);

					if ( '' !== $description ) {
						$line .= ' -d ' . $this->quote( $description );
					}

					$lines[] = $line;
				}

				foreach ( $this->catalog->options( $name ) as $option ) {
					$takes_value = str_ends_with( $option, '=' );
					$bare        = rtrim( $option, '=' );
					$switch      = str_starts_with( $bare, '--' )
						? '-l ' . substr( $bare, 2 )
						: '-s ' . substr( $bare, 1 );

					$lines[] = sprintf(
						'complete -c %s -n %s %s%s',
						$c,
						$this->quote( "__fish_seen_subcommand_from {$name}" ),
						$switch,
						$takes_value ? ' -r' : ''
					);
				}
			}
		}

		return implode( "\n", $lines ) . "\n";
	}

	/*
	|-----------
	| HELPERS
	|-----------
	*/

	/**
	 * The comment block at the top of a script.
	 *
	 * @param string $shell
	 * @param string $rc_file
	 * @param string $load    sprintf() pattern for the one-liner, %s = program.
	 * @return string
	 */
	private function header( string $shell, string $rc_file, string $load ) : string {
		$program = $this->programs[0];

		return implode( "\n", [
			"# {$shell} completion for {$program}.",
			'# Generated by `' . $program . ' completion ' . $shell . '`. Regenerate it after adding commands or extensions.',
			'#',
			'# Load it for the current session:',
			'#   ' . sprintf( $load, $program ),
			'# or save it to a file and load that from ' . $rc_file . '.',
		] );
	}

	/**
	 * Space-separated words, valid names only.
	 *
	 * @param string[] $words
	 * @return string
	 */
	private function words( array $words ) : string {
		return implode( ' ', array_filter(
			array_map( 'strval', $words ),
			static fn( string $word ) : bool => (bool) preg_match( '/^-{0,2}[A-Za-z0-9][A-Za-z0-9_.:-]*=?$/', $word )
		) );
	}

	/**
	 * A zsh array body of quoted words.
	 *
	 * @param string[] $words
	 * @return string
	 */
	private function zsh_array( array $words ) : string {
		$words = '' === $this->words( $words ) ? [] : explode( ' ', $this->words( $words ) );

		return implode( ' ', array_map( [ $this, 'quote' ], $words ) );
	}

	/**
	 * A zsh `_describe` array body: 'name:description' entries, with
	 * colons in names escaped.
	 *
	 * @param array<string, string> $described Names mapped to descriptions.
	 * @return string
	 */
	private function zsh_described( array $described ) : string {
		$entries = [];

		foreach ( $described as $name => $description ) {
			$name = (string) $name;

			if ( '' === $this->words( [ $name ] ) ) {
				continue;
			}

			$entry     = str_replace( ':', '\:', $name );
			$entries[] = $this->quote( '' === $description ? $entry : $entry . ':' . $description );
		}

		return implode( ' ', $entries );
	}

	/**
	 * Single-quote a string for bash, zsh and fish alike.
	 *
	 * @param string $value
	 * @return string
	 */
	private function quote( string $value ) : string {
		$value = preg_replace( '/[\x00-\x1F\x7F]/', '', $value ) ?? '';

		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}
}
