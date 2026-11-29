<?php
/**
 * Command line completer class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console\Completion
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console\Completion;

use Closure;

/**
 * Works out what can complete the word under the cursor of a command line.
 *
 * Follows the same grammar as the command routers: the first word is
 * the command, the second word is a subcommand unless it starts with
 * "-", and everything after that is arguments and options.
 *
 *   <Tab>                → command names and shell built-ins
 *   help <Tab>           → command names
 *   cache <Tab>          → cache's subcommands
 *   cache clear --<Tab>  → cache's options plus the global flags
 *   cache use-adapter <Tab> → values from CompletableCommandInterface
 *
 * The catalog is built on the first completion rather than up front,
 * so starting the shell costs nothing extra.
 */
final class Completer {

	/**
	 * Options every command accepts.
	 */
	public const COMMAND_FLAGS = [ '--help', '--quiet', '--verbose' ];

	/**
	 * Options accepted in place of a command.
	 */
	public const GLOBAL_FLAGS = [ '--allow-root', '--help', '--info', '--quiet', '--verbose', '--version' ];

	/**
	 * Pseudo-commands handled by the router itself, not the registry.
	 */
	public const ROUTER_COMMANDS = [ 'help', 'info', 'version' ];

	/**
	 * Commands whose argument is another command's name.
	 */
	private const HELP_COMMANDS = [ 'help', '-h', '--help' ];

	/**
	 * The catalog, once built.
	 *
	 * @var CommandCatalog|null
	 */
	private ?CommandCatalog $catalog = null;

	/**
	 * @param Closure(): CommandCatalog $catalog_factory Builds the catalog on first use.
	 * @param string[]                  $builtins        Extra first words the caller handles
	 *                                                   itself (e.g. the shell's exit, clear).
	 *                                                   They complete but take no arguments.
	 */
	public function __construct(
		private Closure $catalog_factory,
		private array $builtins = []
	) {}

	/**
	 * Build a completer from an existing catalog.
	 *
	 * @param CommandCatalog $catalog
	 * @param string[]       $builtins
	 * @return self
	 */
	public static function for_catalog( CommandCatalog $catalog, array $builtins = [] ) : self {
		return new self( static fn() : CommandCatalog => $catalog, $builtins );
	}

	/**
	 * Complete the word that ends at the cursor.
	 *
	 * @param string   $line   The whole input line.
	 * @param int|null $cursor Byte offset of the cursor; the end of the line when null.
	 * @return CompletionResult
	 */
	public function complete( string $line, ?int $cursor = null ) : CompletionResult {
		$cursor = null === $cursor ? strlen( $line ) : max( 0, min( $cursor, strlen( $line ) ) );

		[ $words, $current, $start, $quoted ] = self::split( substr( $line, 0, $cursor ) );

		// Quoted words are free text: nothing sensible to offer.
		if ( $quoted ) {
			return CompletionResult::none( $start, $current );
		}

		$candidates = $this->candidates( $words, $current );
		$candidates = array_values( array_unique( array_filter(
			$candidates,
			static fn( $candidate ) : bool => is_string( $candidate )
				&& '' !== $candidate
				&& str_starts_with( $candidate, $current )
				&& ! preg_match( '/[\x00-\x20\x7F]/', $candidate )
		) ) );

		sort( $candidates, SORT_STRING );

		return new CompletionResult( $start, $current, $candidates );
	}

	/**
	 * The catalog, built on first use.
	 *
	 * @return CommandCatalog
	 */
	public function catalog() : CommandCatalog {
		return $this->catalog ??= ( $this->catalog_factory )();
	}

	/**
	 * Everything that fits the position of the current word, unfiltered.
	 *
	 * @param string[] $words   Complete words before the current one.
	 * @param string   $current The partial word.
	 * @return string[]
	 */
	private function candidates( array $words, string $current ) : array {
		$is_option = str_starts_with( $current, '-' );

		if ( [] === $words ) {
			return $is_option
				? self::GLOBAL_FLAGS
				: array_merge( $this->catalog()->command_names(), self::ROUTER_COMMANDS, $this->builtins );
		}

		$command = $words[0];

		if ( in_array( $command, self::HELP_COMMANDS, true ) ) {
			return 1 === count( $words ) && ! $is_option ? $this->catalog()->command_names() : [];
		}

		$catalog = $this->catalog();

		if ( ! $catalog->has( $command ) ) {
			return [];
		}

		// Option values ("--slug=fo") are not completed.
		if ( $is_option ) {
			return str_contains( $current, '=' )
				? []
				: array_merge( $catalog->options( $command ), self::COMMAND_FLAGS );
		}

		$subcommands = $catalog->subcommands( $command );

		if ( 1 === count( $words ) && [] !== $subcommands ) {
			return array_keys( $subcommands );
		}

		$instance = $catalog->command( $command );

		if ( ! $instance instanceof CompletableCommandInterface ) {
			return [];
		}

		$subcommand = null;
		$arguments  = array_slice( $words, 1 );

		if ( isset( $words[1] ) && ! str_starts_with( $words[1], '-' ) && array_key_exists( $words[1], $subcommands ) ) {
			$subcommand = $words[1];
			$arguments  = array_slice( $words, 2 );
		}

		try {
			return array_map( 'strval', $instance->complete( $subcommand, $arguments, $current ) );
		} catch ( \Throwable ) {
			return [];
		}
	}

	/**
	 * Split the text before the cursor into finished words and the
	 * partial word under the cursor.
	 *
	 * Quotes group words the same way the shell tokenizer does. A
	 * partial word that opened a quote is reported as quoted.
	 *
	 * @param string $text Text up to the cursor.
	 * @return array{0: string[], 1: string, 2: int, 3: bool} [words, current, start offset, quoted]
	 */
	public static function split( string $text ) : array {
		$words    = [];
		$current  = '';
		$start    = 0;
		$quoted   = false;
		$in_quote = null;
		$length   = strlen( $text );
		$in_word  = false;

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];

			if ( null !== $in_quote ) {
				if ( $char === $in_quote ) {
					$in_quote = null;
				} else {
					$current .= $char;
				}
				continue;
			}

			if ( ' ' === $char || "\t" === $char ) {
				if ( $in_word ) {
					$words[] = $current;
					$current = '';
					$quoted  = false;
					$in_word = false;
				}
				continue;
			}

			if ( ! $in_word ) {
				$in_word = true;
				$start   = $i;
			}

			if ( '"' === $char || "'" === $char ) {
				$in_quote = $char;
				$quoted   = true;
				continue;
			}

			$current .= $char;
		}

		if ( ! $in_word ) {
			$start = $length;
		}

		return [ $words, $current, $start, $quoted ];
	}
}
