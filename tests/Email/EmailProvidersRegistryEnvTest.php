<?php
/**
 * Email provider secrets live in .env.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Email;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Cache\Cache;
use SmartLicenseServer\Email\EmailProvidersRegistry;
use SmartLicenseServer\RuntimeConfig;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Tests\Environment\TestHost;

require_once dirname( __DIR__ ) . '/Environment/HostContractTest.php';

final class EmailProvidersRegistryEnvTest extends TestCase {

	private string $dir;

	private string $env;

	private EmailProvidersRegistry $registry;

	private Settings $settings;

	/** @var list<string> */
	private const KEYS = [
		'SMLISER_SMTP_HOST', 'SMLISER_SMTP_PORT', 'SMLISER_SMTP_PASSWORD', 'SMLISER_SMTP_ENCRYPTION',
		'SMLISER_SENDGRID_API_KEY', 'SMLISER_AWS_ACCESS_KEY_ID', 'SMLISER_AWS_SECRET_ACCESS_KEY',
	];

	public static function setUpBeforeClass() : void {
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) . '/' );
		defined( 'SMLISER_APP_NAME' ) || define( 'SMLISER_APP_NAME', 'Smart License Server' );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		defined( 'SMLISER_FILE_PERMISSION' ) || define( 'SMLISER_FILE_PERMISSION', 0644 );
		defined( 'SMLISER_DIR_PERMISSION' ) || define( 'SMLISER_DIR_PERMISSION', 0755 );
	}

	protected function setUp() : void {
		$this->dir = sys_get_temp_dir() . '/smliser-env-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		$this->env = $this->dir . '/.env';
		file_put_contents( $this->env, "# Email\nSMLISER_EMAIL_PROVIDER=php_mail\nSMLISER_SMTP_HOST=smtp.from-env.test\nSMLISER_SMTP_PORT=2525\nSMLISER_SMTP_PASSWORD=\nSMLISER_SMTP_ENCRYPTION=none\nSMLISER_SENDGRID_API_KEY=\n" );

		$this->clean_environment();
		Cache::reset_instance();

		// A fresh registry on an in-memory host.
		$property = new \ReflectionProperty( EmailProvidersRegistry::class, 'instance' );
		$property->setValue( null, null );
		$property = new \ReflectionProperty( EmailProvidersRegistry::class, 'settings_store' );
		$property->setValue( null, [] );

		$container      = TestHost::create( RuntimeConfig::defaults() )->container();
		$this->settings = $container->get( Settings::class );
		$this->settings->delete( EmailProvidersRegistry::SETTINGS_KEY );
		$this->registry = $container->get( EmailProvidersRegistry::class )->use_env_file( $this->env );
	}

	protected function tearDown() : void {
		array_map( 'unlink', array_filter( glob( $this->dir . '/{,.}*', GLOB_BRACE ) ?: [], 'is_file' ) );
		@rmdir( $this->dir );
		$this->clean_environment();

		$property = new \ReflectionProperty( EmailProvidersRegistry::class, 'instance' );
		$property->setValue( null, null );
		Cache::reset_instance();
	}

	private function clean_environment() : void {
		foreach ( self::KEYS as $key ) {
			unset( $_ENV[ $key ], $_SERVER[ $key ] );
			putenv( $key );
		}
	}

	/**
	 * The provider settings stored in the database.
	 *
	 * @return array<string, mixed>
	 */
	private function stored( string $provider_id ) : array {
		return (array) ( $this->settings->get( EmailProvidersRegistry::SETTINGS_KEY, [] )[ $provider_id ] ?? [] );
	}

	public function test_secrets_are_written_to_env_and_the_rest_to_the_database() : void {
		EmailProvidersRegistry::update_provider_settings( 'smtp', [
			'host'     => 'smtp.example.com',
			'port'     => 587,
			'username' => 'mailer',
			'password' => 'p@ss word #1 $HOME',
		] );

		$this->assertSame( [ 'host' => 'smtp.example.com', 'port' => 587, 'username' => 'mailer' ], $this->stored( 'smtp' ) );

		$env = (string) file_get_contents( $this->env );
		$this->assertStringContainsString( "# Email\n", $env, 'Comments are kept.' );
		$this->assertStringContainsString( 'SMLISER_SMTP_PASSWORD="p@ss word #1 \\$HOME"', $env );
		$this->assertStringNotContainsString( 'smtp.example.com', $env );

		// Read back exactly, including what .env syntax would otherwise interpret.
		$this->assertSame( 'p@ss word #1 $HOME', EmailProvidersRegistry::get_option( 'smtp', 'password' ) );
		$this->assertSame( 'smtp.example.com', EmailProvidersRegistry::get_option( 'smtp', 'host' ) );
	}

	public function test_the_provider_gets_the_secret_from_env() : void {
		EmailProvidersRegistry::update_provider_settings( 'sendgrid', [ 'api_key' => 'SG.secret', 'from_email' => 'a@example.com' ] );

		$this->assertSame( [ 'from_email' => 'a@example.com' ], $this->stored( 'sendgrid' ) );
		$this->assertStringContainsString( 'SMLISER_SENDGRID_API_KEY=SG.secret', (string) file_get_contents( $this->env ) );
		$this->assertSame( 'SG.secret', EmailProvidersRegistry::get_option( 'sendgrid', 'api_key' ) );
	}

	public function test_env_entries_are_defaults_until_saved() : void {
		$this->assertSame( 'smtp.from-env.test', EmailProvidersRegistry::get_option( 'smtp', 'host' ) );
		$this->assertSame( 2525, EmailProvidersRegistry::get_option( 'smtp', 'port' ) );
		$this->assertSame( '', EmailProvidersRegistry::get_option( 'smtp', 'encryption' ), '"none" in .env means no encryption.' );
		$this->assertNull( EmailProvidersRegistry::get_option( 'smtp', 'username' ) );

		EmailProvidersRegistry::update_provider_settings( 'smtp', [ 'host' => 'saved.example.com' ] );

		$this->assertSame( 'saved.example.com', EmailProvidersRegistry::get_option( 'smtp', 'host' ) );
	}

	public function test_secrets_saved_in_the_database_before_are_still_used_and_move_on_save() : void {
		$this->settings->set( EmailProvidersRegistry::SETTINGS_KEY, [ 'brevo' => [ 'api_key' => 'legacy-key', 'from_name' => 'Acme' ] ] );

		$this->assertSame( 'legacy-key', EmailProvidersRegistry::get_option( 'brevo', 'api_key' ) );

		// What the settings form does: an unchanged (masked) password field resends the current value.
		EmailProvidersRegistry::update_provider_settings( 'brevo', [
			'api_key'   => EmailProvidersRegistry::get_option( 'brevo', 'api_key' ),
			'from_name' => 'Acme',
		] );

		$this->assertSame( [ 'from_name' => 'Acme' ], $this->stored( 'brevo' ) );
		$this->assertStringContainsString( 'SMLISER_BREVO_API_KEY=legacy-key', (string) file_get_contents( $this->env ) );
		$this->assertSame( 'legacy-key', EmailProvidersRegistry::get_option( 'brevo', 'api_key' ) );
	}

	public function test_aws_access_key_is_a_secret_too() : void {
		$this->assertTrue( EmailProvidersRegistry::is_secret( 'amazon_ses', 'access_key' ) );
		$this->assertTrue( EmailProvidersRegistry::is_secret( 'amazon_ses', 'secret_key' ) );
		$this->assertFalse( EmailProvidersRegistry::is_secret( 'amazon_ses', 'region' ) );

		EmailProvidersRegistry::update_provider_settings( 'amazon_ses', [ 'access_key' => 'AKIA123', 'secret_key' => 'abc/def+ghi', 'region' => 'eu-west-1' ] );

		$env = (string) file_get_contents( $this->env );
		$this->assertStringContainsString( 'SMLISER_AWS_ACCESS_KEY_ID=AKIA123', $env );
		$this->assertStringContainsString( 'SMLISER_AWS_SECRET_ACCESS_KEY=abc/def+ghi', $env );
		$this->assertSame( [ 'region' => 'eu-west-1' ], $this->stored( 'amazon_ses' ) );
	}

	public function test_new_value_wins_over_a_stale_process_environment() : void {
		// A PHP-FPM worker that loaded the old .env keeps it in its environment.
		putenv( 'SMLISER_SENDGRID_API_KEY=old-key' );
		$_ENV['SMLISER_SENDGRID_API_KEY'] = 'old-key';

		file_put_contents( $this->env, str_replace( 'SMLISER_SENDGRID_API_KEY=', 'SMLISER_SENDGRID_API_KEY=new-key', (string) file_get_contents( $this->env ) ) );

		$this->assertSame( 'new-key', EmailProvidersRegistry::get_option( 'sendgrid', 'api_key' ) );
	}

	public function test_nothing_is_saved_when_env_cannot_be_written() : void {
		unlink( $this->env );

		try {
			EmailProvidersRegistry::update_provider_settings( 'smtp', [ 'host' => 'h.example.com', 'password' => 'x' ] );
			$this->fail( 'Expected an exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( '.env', $e->getMessage() );
		}

		$this->assertSame( [], $this->stored( 'smtp' ) );
	}

	public function test_third_party_provider_secrets_get_a_generated_name() : void {
		$this->assertSame( 'SMLISER_SMTP_PASSWORD', EmailProvidersRegistry::env_key( 'smtp', 'password' ) );
		$this->assertNull( EmailProvidersRegistry::env_key( 'smtp', 'timeout' ) );
		$this->assertNull( EmailProvidersRegistry::env_key( 'unknown-provider', 'api_key' ), 'Unknown providers have no secrets.' );
	}
}
