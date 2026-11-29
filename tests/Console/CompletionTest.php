<?php
/**
 * Console completion tests.
 *
 * Covers the catalog read from commands, the completer used by the
 * interactive shell, Tab handling in the raw-mode line editor, and the
 * generated bash script (run through a real bash when one is installed).
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Console\CommandInput;
use SmartLicenseServer\Console\Completion\CommandCatalog;
use SmartLicenseServer\Console\Completion\CompletableCommandInterface;
use SmartLicenseServer\Console\Completion\Completer;
use SmartLicenseServer\Console\Completion\ShellScriptGenerator;
use SmartLicenseServer\Console\Contracts\CommandInterface;
use SmartLicenseServer\Console\HistoryAwareInput;
use SmartLicenseServer\FileSystem\FileSystem;

require_once __DIR__ . '/ConsoleFixtures.php';

final class CompletionTest extends TestCase {

	private function catalog() : CommandCatalog {
		return new CommandCatalog( [
			'cache'     => new FakeCacheCommand(),
			'installer' => new FakeCommand(
				'installer',
				[ 'run', 'test:db', 'make:dotenv', 'make:admin' ],
				implode( PHP_EOL, [
					'Subcommands:',
					'  run                 Run every step.',
					'  test:db             Test the database connection.',
					'  make:dotenv         Write the .env file.',
					'  make:admin          Create the administrator.',
					'',
					'OPTIONS',
					'  --lang=<locale>     The language, e.g. fr_FR.',
					'  --manual            Test options instead of .env.',
					'  --force -f          Overwrite. Non-interactive mode skips prompts.',
				] )
			),
			'whoami'    => new FakeCommand( 'whoami', [], 'Prints the display name.' ),
			'bad name'  => new FakeCommand( 'bad name', [], '' ),
		] );
	}

	private function completer() : Completer {
		return Completer::for_catalog( $this->catalog(), [ 'exit', 'clear' ] );
	}

	/** @return string[] */
	private function candidates( string $line ) : array {
		return $this->completer()->complete( $line )->candidates;
	}

	/*
	|----------
	| CATALOG
	|----------
	*/

	public function test_catalog_reads_commands_subcommands_and_options() : void {
		$catalog = $this->catalog();

		$this->assertSame( [ 'cache', 'installer', 'whoami' ], $catalog->command_names() );
		$this->assertSame( 'Run every step.', $catalog->subcommands( 'installer' )['run'] );
		$this->assertSame( 'Test the database connection.', $catalog->subcommands( 'installer' )['test:db'] );
		$this->assertSame( [ '--force', '--lang=', '--manual', '-f' ], $catalog->options( 'installer' ) );
		$this->assertSame( [], $catalog->subcommands( 'whoami' ) );
	}

	public function test_flag_form_wins_over_value_form() : void {
		$this->assertSame( [ '--verbose' ], CommandCatalog::options_in( "--verbose[=N]\n  -- --verbose" ) );
		$this->assertSame( [ '--slug=' ], CommandCatalog::options_in( 'update --slug=<slug> and trash --slug=<slug>' ) );
	}

	public function test_prose_is_not_read_as_options() : void {
		$this->assertSame( [], CommandCatalog::options_in( 'non-interactive e-mail -1 x-y --' ) );
	}

	public function test_broken_help_does_not_break_the_catalog() : void {
		$catalog = new CommandCatalog( [ 'broken' => new BrokenCommand() ] );

		$this->assertSame( [ 'broken' ], $catalog->command_names() );
		$this->assertSame( [], $catalog->options( 'broken' ) );
	}

	/*
	|------------
	| COMPLETER
	|------------
	*/

	public function test_empty_line_offers_commands_and_builtins() : void {
		$this->assertSame(
			[ 'cache', 'clear', 'exit', 'help', 'info', 'installer', 'version', 'whoami' ],
			$this->candidates( '' )
		);
	}

	public function test_partial_command() : void {
		$this->assertSame( [ 'cache', 'clear' ], $this->candidates( 'c' ) );
		$this->assertSame( [ 'installer', 'info' ], array_values( array_intersect( [ 'installer', 'info' ], $this->candidates( 'i' ) ) ) );
		$this->assertSame( [], $this->candidates( 'zz' ) );
	}

	public function test_subcommands_including_colons() : void {
		$this->assertSame( [ 'make:admin', 'make:dotenv' ], $this->candidates( 'installer make:' ) );
		$this->assertSame( [ 'make:admin', 'make:dotenv', 'run', 'test:db' ], $this->candidates( 'installer ' ) );
	}

	public function test_options_include_command_flags() : void {
		$this->assertSame( [ '--lang=' ], $this->candidates( 'installer run --la' ) );
		$this->assertContains( '--help', $this->candidates( 'installer run --' ) );
		$this->assertSame( [], $this->candidates( 'installer run --lang=f' ) );
	}

	public function test_global_flags_in_command_position() : void {
		$this->assertSame( [ '--verbose', '--version' ], $this->candidates( '--ver' ) );
	}

	public function test_help_completes_command_names_once() : void {
		$this->assertSame( [ 'cache' ], $this->candidates( 'help ca' ) );
		$this->assertSame( [], $this->candidates( 'help cache ' ) );
	}

	public function test_subcommand_only_in_second_position() : void {
		// Mirrors the router: "--yes" in second place means no subcommand.
		$this->assertSame( [], $this->candidates( 'installer --force ' ) );
		$this->assertSame( [], $this->candidates( 'installer run ' ) );
		$this->assertSame( [], $this->candidates( 'exit ' ) );
		$this->assertSame( [], $this->candidates( 'unknown ' ) );
	}

	public function test_completable_command_values() : void {
		$this->assertSame( [ 'redis' ], $this->candidates( 'cache use-adapter r' ) );
		$this->assertSame( [ 'file', 'redis' ], $this->candidates( 'cache use-adapter --yes ' ) );
		$this->assertSame( [], $this->candidates( 'cache stats ' ) );
	}

	public function test_word_start_and_cursor_in_middle() : void {
		$result = $this->completer()->complete( 'installer ma --force', 12 );

		$this->assertSame( 10, $result->start );
		$this->assertSame( 'ma', $result->word );
		$this->assertSame( 'make:', $result->common_prefix() );
	}

	public function test_quoted_word_is_not_completed() : void {
		$this->assertSame( [], $this->candidates( 'installer "ma' ) );
	}

	public function test_catalog_is_built_lazily_once() : void {
		$builds    = 0;
		$completer = new Completer( function () use ( &$builds ) : CommandCatalog {
			++$builds;
			return $this->catalog();
		} );

		$this->assertSame( 0, $builds );
		$completer->complete( 'ca' );
		$completer->complete( 'in' );
		$this->assertSame( 1, $builds );
	}

	/*
	|-------------------------
	| LINE EDITOR (Tab key)
	|-------------------------
	*/

	/**
	 * Feed keystrokes to the raw-mode reader and return [line, screen output].
	 *
	 * @return array{0: string|null, 1: string}
	 */
	private function type( string $keys ) : array {
		// A socket pair, not php://memory: escape sequences are read
		// with stream_select(), which memory streams do not support.
		[ $stdin, $writer ] = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP );
		$stdout             = fopen( 'php://memory', 'w+' );
		fwrite( $writer, $keys );
		fclose( $writer );

		$fs    = ( new \ReflectionClass( FileSystem::class ) )->newInstanceWithoutConstructor();
		$input = new HistoryAwareInput( new NullInput(), new FixedWidthTerminal(), '/nonexistent/history', $fs, $stdin, $stdout );
		$input->set_completer( $this->completer() );

		$read = new \ReflectionMethod( HistoryAwareInput::class, 'read_line_raw' );
		$line = $read->invoke( $input, '> ' );

		rewind( $stdout );

		return [ $line, (string) stream_get_contents( $stdout ) ];
	}

	public function test_tab_completes_a_single_match_with_a_space() : void {
		[ $line ] = $this->type( "who\tx\n" );

		$this->assertSame( 'whoami x', $line );
	}

	public function test_tab_extends_to_common_prefix_without_a_space() : void {
		[ $line ] = $this->type( "installer ma\tdotenv\n" );

		$this->assertSame( 'installer make:dotenv', $line );
	}

	public function test_tab_keeps_option_value_open() : void {
		[ $line ] = $this->type( "installer run --la\tfr_FR\n" );

		$this->assertSame( 'installer run --lang=fr_FR', $line );
	}

	public function test_tab_lists_ambiguous_candidates() : void {
		[ $line, $screen ] = $this->type( "installer make:\t\n" );

		$this->assertSame( 'installer make:', $line );
		$this->assertStringContainsString( 'make:admin', $screen );
		$this->assertStringContainsString( 'make:dotenv', $screen );
		// The prompt and line are drawn again under the list.
		$this->assertStringContainsString( PHP_EOL . '> installer make:', $screen );
	}

	public function test_tab_without_match_rings_the_bell() : void {
		[ $line, $screen ] = $this->type( "zz\t\n" );

		$this->assertSame( 'zz', $line );
		$this->assertStringContainsString( "\x07", $screen );
	}

	public function test_tab_in_middle_of_line_keeps_the_tail() : void {
		// Type "who tail", press Home, move right three times (end of
		// "who"), then Tab.
		[ $line ] = $this->type( "who tail\033[H\033[C\033[C\033[C\t\n" );

		$this->assertSame( 'whoami tail', $line );
	}

	public function test_tab_without_completer_is_ignored() : void {
		$stdin  = fopen( 'php://memory', 'w+' );
		$stdout = fopen( 'php://memory', 'w+' );
		fwrite( $stdin, "who\t\n" );
		rewind( $stdin );

		$fs    = ( new \ReflectionClass( FileSystem::class ) )->newInstanceWithoutConstructor();
		$input = new HistoryAwareInput( new NullInput(), new FixedWidthTerminal(), '/nonexistent/history', $fs, $stdin, $stdout );
		$read  = new \ReflectionMethod( HistoryAwareInput::class, 'read_line_raw' );

		$this->assertSame( 'who', $read->invoke( $input, '> ' ) );
	}

	/*
	|-------------------
	| SHELL SCRIPTS
	|-------------------
	*/

	private function generator() : ShellScriptGenerator {
		return new ShellScriptGenerator( $this->catalog(), [ 'smliser', './smliser' ] );
	}

	public function test_every_shell_script_is_generated() : void {
		foreach ( ShellScriptGenerator::SHELLS as $shell ) {
			$script = $this->generator()->generate( $shell );

			$this->assertStringContainsString( 'installer', $script, $shell );
			$this->assertStringContainsString( 'zsh' === $shell ? 'make\\:dotenv' : 'make:dotenv', $script, $shell );
		}

		$this->assertStringStartsWith( '#compdef smliser ./smliser', $this->generator()->generate( 'zsh' ) );
		$this->assertStringContainsString( "'make\\:dotenv:Write the .env file.'", $this->generator()->generate( 'zsh' ) );
		$this->assertStringContainsString( '-l lang -r', $this->generator()->generate( 'fish' ) );
	}

	public function test_unknown_shell_and_bad_program_names_are_rejected() : void {
		$this->expectException( \InvalidArgumentException::class );
		$this->generator()->generate( 'powershell' );
	}

	public function test_program_names_are_validated() : void {
		$this->expectException( \InvalidArgumentException::class );
		new ShellScriptGenerator( $this->catalog(), [ 'smliser; rm -rf /' ] );
	}

	public function test_descriptions_with_quotes_are_escaped() : void {
		$catalog = new CommandCatalog( [ 'say' => new FakeCommand( 'say', [], '', "It's \$(danger) `here`" ) ] );
		$script  = ( new ShellScriptGenerator( $catalog, [ 'smliser' ] ) )->generate( 'zsh' );

		$this->assertStringContainsString( "'say:It'\\''s \$(danger) `here`'", $script );
	}

	/**
	 * Ask the generated bash function to complete a line, the way bash would.
	 *
	 * @return string[]
	 */
	private function bash_complete( string $line ) : array {
		$file = tempnam( sys_get_temp_dir(), 'smliser-completion-' );
		file_put_contents( $file, $this->generator()->generate( 'bash' ) );

		$words = preg_split( '/[ ]+/', $line ) ?: [];
		$cword = count( $words ) - 1;
		$test  = sprintf(
			'source %1$s; COMP_LINE=%2$s; COMP_POINT=${#COMP_LINE}; COMP_WORDS=( %3$s ); COMP_CWORD=%4$d; _smliser_complete; printf "%%s\n" "${COMPREPLY[@]}"',
			escapeshellarg( $file ),
			escapeshellarg( $line ),
			implode( ' ', array_map( 'escapeshellarg', $words ) ),
			$cword
		);

		$out = shell_exec( 'bash --norc --noprofile -c ' . escapeshellarg( $test ) . ' 2>&1' );
		unlink( $file );

		$result = array_values( array_filter( explode( "\n", (string) $out ), 'strlen' ) );
		sort( $result );

		return $result;
	}

	public function test_bash_script_completes_like_the_shell_completer() : void {
		if ( ! function_exists( 'shell_exec' ) || '' === trim( (string) shell_exec( 'command -v bash' ) ) ) {
			$this->markTestSkipped( 'bash is not installed.' );
		}

		$this->assertSame( [ 'cache' ], $this->bash_complete( 'smliser ca' ) );
		$this->assertSame( [ 'installer' ], $this->bash_complete( 'smliser ins' ) );
		$this->assertSame( [ 'make:admin', 'make:dotenv', 'run', 'test:db' ], $this->bash_complete( 'smliser installer ' ) );
		// Bash already holds "make:" as separate words: replies drop it.
		$this->assertSame( [ 'admin', 'dotenv' ], $this->bash_complete( 'smliser installer make:' ) );
		$this->assertSame( [ '--lang=' ], $this->bash_complete( 'smliser installer run --la' ) );
		$this->assertSame( [ 'cache' ], $this->bash_complete( 'smliser help ca' ) );
		$this->assertSame( [ '--verbose', '--version' ], $this->bash_complete( 'smliser --ver' ) );
		$this->assertSame( [], $this->bash_complete( 'smliser whoami x' ) );
	}
}

/*
|-----------
| FIXTURES
|-----------
*/

class FakeCommand implements CommandInterface {
	/**
	 * @param string[] $subcommands
	 */
	public function __construct(
		private string $command_name,
		private array $subcommands,
		private string $help_text,
		private string $summary = 'A command.'
	) {}

	public static function name() : string {
		return 'fake';
	}

	public function description() : string {
		return $this->summary;
	}

	public function help() : string {
		return $this->help_text;
	}

	public function definition() : array {
		return [];
	}

	public function synopsis() : string {
		return $this->command_name;
	}

	public function get_subcommands() : array {
		return array_fill_keys( $this->subcommands, static fn() : int => 0 );
	}

	public function run( CommandInput $input ) : int {
		return 0;
	}
}

final class FakeCacheCommand extends FakeCommand implements CompletableCommandInterface {
	public function __construct() {
		parent::__construct( 'cache', [ 'stats', 'use-adapter' ], "  use-adapter <id>    Switch adapters.\n  --yes -y   Skip confirmation" );
	}

	public function complete( ?string $subcommand, array $arguments, string $current ) : array {
		return 'use-adapter' === $subcommand ? [ 'redis', 'file' ] : [];
	}
}

final class BrokenCommand extends FakeCommand {
	public function __construct() {
		parent::__construct( 'broken', [], '' );
	}

	public function help() : string {
		throw new \RuntimeException( 'help needs the database' );
	}
}
