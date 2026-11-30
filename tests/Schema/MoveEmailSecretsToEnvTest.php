<?php
/**
 * Email provider secrets move from the database to .env, and back.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Schema;

use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Schema\Migrations\MoveEmailSecretsToEnv;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Utils\Format;

final class MoveEmailSecretsToEnvTest extends TestCase {

	private Database $db;

	private string $dir;

	private string $env;

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		SchemaRegistry::instance()->set_prefix( 'smliser_' );

		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->db->execute(
			'CREATE TABLE ' . TableName::OPTIONS->table() . ' (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT NOT NULL UNIQUE, option_value TEXT)',
			[]
		);

		$this->dir = sys_get_temp_dir() . '/smliser-migration-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		$this->env = $this->dir . '/.env';
		file_put_contents( $this->env, "# Email\nSMLISER_SMTP_HOST=\nSMLISER_SMTP_PASSWORD=\nSMLISER_SENDGRID_API_KEY=already-in-env\nSMLISER_BREVO_API_KEY=\n" );

		MoveEmailSecretsToEnv::$env_file = $this->env;
	}

	protected function tearDown() : void {
		MoveEmailSecretsToEnv::$env_file = null;
		array_map( 'unlink', array_filter( glob( $this->dir . '/{,.}*', GLOB_BRACE ) ?: [], 'is_file' ) );
		@rmdir( $this->dir );
	}

	/**
	 * @param array<string, mixed> $options
	 */
	private function save_options( array $options ) : void {
		$this->db->insert( TableName::OPTIONS->table(), [
			'option_name'  => 'email_providers_options',
			'option_value' => Format::encode( $options, Format::ENCODING_PHP ),
		] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function options() : array {
		$raw = $this->db->get_var( 'SELECT option_value FROM ' . TableName::OPTIONS->table() . ' WHERE option_name = ?', [ 'email_providers_options' ] );

		return (array) Format::decode( $raw );
	}

	private function env() : string {
		return (string) file_get_contents( $this->env );
	}

	/**
	 * Everything in the database, as text.
	 */
	private function whole_database() : string {
		$text = '';

		foreach ( $this->db->get_results( "SELECT name FROM sqlite_master WHERE type = 'table'", [] ) ?: [] as $table ) {
			$text .= json_encode( $this->db->get_results( 'SELECT * FROM ' . $table['name'], [] ) );
		}

		return $text;
	}

	public function test_up_moves_secrets_to_env_and_keeps_other_settings() : void {
		$this->save_options( [
			'smtp'     => [ 'host' => 'smtp.example.com', 'port' => 587, 'password' => 'p@ss word $1' ],
			'sendgrid' => [ 'api_key' => 'stale-db-key', 'from_email' => 'a@example.com' ],
		] );

		( new MoveEmailSecretsToEnv( $this->db ) )->up();

		$this->assertSame( [
			'smtp'     => [ 'host' => 'smtp.example.com', 'port' => 587 ],
			'sendgrid' => [ 'from_email' => 'a@example.com' ],
		], $this->options() );

		$env = $this->env();
		$this->assertStringContainsString( "# Email\n", $env );
		$this->assertStringContainsString( 'SMLISER_SMTP_PASSWORD="p@ss word \\$1"', $env );
		$this->assertStringContainsString( 'SMLISER_SENDGRID_API_KEY=already-in-env', $env, '.env already had it: it is not overwritten.' );

		// No secret was copied anywhere else in the database (e.g. the snapshot table).
		$database = $this->whole_database();
		$this->assertStringNotContainsString( 'p@ss word', $database );
		$this->assertStringNotContainsString( 'stale-db-key', $database );
	}

	public function test_down_puts_the_secrets_back_in_the_database() : void {
		$original = [
			'smtp'  => [ 'host' => 'smtp.example.com', 'password' => 'secret-1' ],
			'brevo' => [ 'api_key' => 'secret-2', 'from_name' => 'Acme' ],
		];
		$this->save_options( $original );
		$env_before = $this->env();

		$migration = new MoveEmailSecretsToEnv( $this->db );
		$migration->up();
		$migration->down();

		$this->assertEquals( $original, $this->options() );
		$this->assertSame( $env_before, $this->env(), 'The .env entries up() filled are emptied again.' );
		$this->assertSame( 0, (int) $this->db->get_var( "SELECT COUNT(*) FROM sqlite_master WHERE name = 'smliser_migration_snapshots'", [] ) );
	}

	public function test_down_restores_a_secret_changed_after_up() : void {
		$this->save_options( [ 'smtp' => [ 'password' => 'old' ] ] );

		$migration = new MoveEmailSecretsToEnv( $this->db );
		$migration->up();

		// Saved again from Settings > Email while the new version ran.
		file_put_contents( $this->env, str_replace( 'SMLISER_SMTP_PASSWORD=old', 'SMLISER_SMTP_PASSWORD=new', $this->env() ) );

		$migration->down();

		$this->assertSame( [ 'smtp' => [ 'password' => 'new' ] ], $this->options() );
	}

	public function test_up_twice_is_harmless() : void {
		$this->save_options( [ 'smtp' => [ 'password' => 'secret' ] ] );

		$migration = new MoveEmailSecretsToEnv( $this->db );
		$migration->up();
		$migration->up();
		$migration->down();

		$this->assertSame( [ 'smtp' => [ 'password' => 'secret' ] ], $this->options() );
		$this->assertStringContainsString( "SMLISER_SMTP_PASSWORD=\n", $this->env() );
	}

	public function test_without_a_writable_env_nothing_moves() : void {
		$this->save_options( [ 'smtp' => [ 'password' => 'secret' ] ] );
		unlink( $this->env );

		$log = ini_set( 'error_log', $this->dir . '/php.log' );

		try {
			( new MoveEmailSecretsToEnv( $this->db ) )->up();
		} finally {
			ini_set( 'error_log', (string) $log );
		}

		$this->assertSame( [ 'smtp' => [ 'password' => 'secret' ] ], $this->options() );
		$this->assertFileDoesNotExist( $this->env );
	}

	public function test_no_settings_row_is_fine() : void {
		$migration = new MoveEmailSecretsToEnv( $this->db );
		$migration->up();
		$migration->down();

		$this->assertSame( [], $this->options() );
	}
}
