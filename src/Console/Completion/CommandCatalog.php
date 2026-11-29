<?php
/**
 * Command catalog class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console\Completion
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console\Completion;

use SmartLicenseServer\Console\Contracts\CommandInterface;

/**
 * A snapshot of the commands, subcommands and options a completer can offer.
 *
 * Built once from the command instances. Subcommands come from
 * get_subcommands(). Options and subcommand descriptions are read from
 * help(), since commands document their options there rather than in
 * definition(): every `--name`, `--name=<value>` and single-letter
 * `-x` token in the help text becomes an option.
 */
final class CommandCatalog {

	/**
	 * Valid command, subcommand and option spelling. Anything else is
	 * skipped so a generated shell script never has to quote it.
	 */
	public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/';

	/**
	 * Catalog entries keyed by command name, sorted by name.
	 *
	 * @var array<string, array{
	 *     description: string,
	 *     subcommands: array<string, string>,
	 *     options: string[],
	 *     command: CommandInterface
	 * }>
	 */
	private array $entries = [];

	/**
	 * @param array<string, CommandInterface> $commands Command instances keyed by name.
	 */
	public function __construct( array $commands ) {
		foreach ( $commands as $name => $command ) {
			$name = (string) $name;

			if ( ! preg_match( self::NAME_PATTERN, $name ) ) {
				continue;
			}

			$help = self::safe_text( static fn() : string => $command->help() );

			$this->entries[ $name ] = [
				'description' => self::one_line( self::safe_text( static fn() : string => $command->description() ) ),
				'subcommands' => self::subcommands_of( $command, $help ),
				'options'     => self::options_in( $help ),
				'command'     => $command,
			];
		}

		ksort( $this->entries, SORT_STRING );
	}

	/**
	 * Command names, sorted.
	 *
	 * @return string[]
	 */
	public function command_names() : array {
		return array_map( 'strval', array_keys( $this->entries ) );
	}

	/**
	 * Whether a command is in the catalog.
	 *
	 * @param string $name
	 * @return bool
	 */
	public function has( string $name ) : bool {
		return isset( $this->entries[ $name ] );
	}

	/**
	 * A command's one-line description.
	 *
	 * @param string $name
	 * @return string
	 */
	public function description( string $name ) : string {
		return $this->entries[ $name ]['description'] ?? '';
	}

	/**
	 * A command's subcommands, mapped to their descriptions ('' when the
	 * help text does not describe one).
	 *
	 * @param string $name
	 * @return array<string, string>
	 */
	public function subcommands( string $name ) : array {
		return $this->entries[ $name ]['subcommands'] ?? [];
	}

	/**
	 * A command's options. Options that take a value end with "=".
	 *
	 * @param string $name
	 * @return string[]
	 */
	public function options( string $name ) : array {
		return $this->entries[ $name ]['options'] ?? [];
	}

	/**
	 * The command instance.
	 *
	 * @param string $name
	 * @return CommandInterface|null
	 */
	public function command( string $name ) : ?CommandInterface {
		return $this->entries[ $name ]['command'] ?? null;
	}

	/*
	|------------
	| PARSING
	|------------
	*/

	/**
	 * Read a command's subcommands and describe each from the help text.
	 *
	 * A subcommand is described by the first help line that starts
	 * with its name: the text after the last run of two or more spaces,
	 * as in "  update --slug=<slug>      Update an existing plugin.".
	 *
	 * @param CommandInterface $command
	 * @param string           $help
	 * @return array<string, string>
	 */
	private static function subcommands_of( CommandInterface $command, string $help ) : array {
		try {
			$names = array_keys( $command->get_subcommands() );
		} catch ( \Throwable ) {
			return [];
		}

		$lines       = preg_split( '/\R/', $help ) ?: [];
		$subcommands = [];

		foreach ( $names as $name ) {
			$name = (string) $name;

			if ( ! preg_match( self::NAME_PATTERN, $name ) ) {
				continue;
			}

			$description = '';
			$pattern     = '/^\s+' . preg_quote( $name, '/' ) . '(?:\s.*?)?\s{2,}(\S.*)$/';

			foreach ( $lines as $line ) {
				if ( preg_match( $pattern, rtrim( $line ), $matches ) ) {
					$description = self::one_line( $matches[1] );
					break;
				}
			}

			$subcommands[ $name ] = $description;
		}

		ksort( $subcommands, SORT_STRING );

		return $subcommands;
	}

	/**
	 * Collect the options mentioned in a help text.
	 *
	 * `--name=<value>` gives "--name=" unless `--name` also appears on
	 * its own, in which case the flag form wins. Single-dash options are
	 * single letters (`-y`) so prose such as "non-interactive" or a
	 * negative number is never mistaken for one.
	 *
	 * @param string $help
	 * @return string[] Sorted, long options first.
	 */
	public static function options_in( string $help ) : array {
		$flags = [];
		$takes = [];

		preg_match_all( '/(?<![\w-])(--[A-Za-z][A-Za-z0-9_-]*|-[A-Za-z](?![\w-]))(=|\[=)?/', $help, $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			$option = $match[1];

			if ( '=' === ( $match[2] ?? '' ) ) {
				$takes[ $option ] = true;
			} else {
				$flags[ $option ] = true;
			}
		}

		$options = array_keys( $flags );

		foreach ( array_keys( $takes ) as $option ) {
			if ( ! isset( $flags[ $option ] ) ) {
				$options[] = $option . '=';
			}
		}

		usort( $options, static function ( string $a, string $b ) : int {
			$a_long = str_starts_with( $a, '--' );
			$b_long = str_starts_with( $b, '--' );

			if ( $a_long !== $b_long ) {
				return $a_long ? -1 : 1;
			}

			return strcmp( $a, $b );
		} );

		return $options;
	}

	/**
	 * Run a text getter, treating a failure as no text: one command with
	 * a broken help() must not break completion for the others.
	 *
	 * @param callable(): string $getter
	 * @return string
	 */
	private static function safe_text( callable $getter ) : string {
		try {
			return $getter();
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * Collapse whitespace and drop control characters.
	 *
	 * @param string $text
	 * @return string
	 */
	private static function one_line( string $text ) : string {
		$text = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text ) ?? '';

		return trim( preg_replace( '/\s+/', ' ', $text ) ?? '' );
	}
}
