<?php
/**
 * Email Provider Registry Class file.
 *
 * Manages registration, retrieval, and settings persistence
 * for all available email providers.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Email
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Email;

use Callismart\Mail\Exceptions\EmailTransportException;
use Callismart\Mail\Providers\AmazonSESProvider;
use Callismart\Mail\Providers\BrevoProvider;
use Callismart\Mail\Providers\EmailProviderInterface;
use Callismart\Mail\Providers\MailgunProvider;
use Callismart\Mail\Providers\PHPMailProvider;
use Callismart\Mail\Providers\PostmarkProvider;
use Callismart\Mail\Providers\ResendProvider;
use Callismart\Mail\Providers\SendGridProvider;
use Callismart\Mail\Providers\SMTPProvider;
use InvalidArgumentException;
use Override;
use SmartLicenseServer\Contracts\AbstractRegistry;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DotEnv;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Installation\EnvFileWriter;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * Email service provider registry.
 *
 * Holds the class string of available email provider and manages their
 * settings. The providers themselves come from callismart/mail.
 * 
 * @method class-string<EmailProviderInterface>|null get( string $provider_id ) Get the class string of
 *  a registered email provider.
 */
class EmailProvidersRegistry  extends AbstractRegistry {
	/**
	 * The settings storage abstraction.
	 * 
	 * @var Settings $settings
	 */
	protected Settings $settings;

	protected URLManager $urlmanager;

	/**
	 * Filesystem API, for writing .env.
	 *
	 * @var FileSystem
	 */
	protected FileSystem $filesystem;

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	protected static ?self $instance = null;

	/**
	 * Core email service providers.
	 * 
	 * @var array<int, class-string<EmailProviderInterface>>
	 */
	private $core_providers = [
		PHPMailProvider::class,
		SMTPProvider::class,
		BrevoProvider::class,
		SendGridProvider::class,
		MailgunProvider::class,
		PostmarkProvider::class,
		ResendProvider::class,
		AmazonSESProvider::class,
	];

	/**
	 * In-memory cache for persisted provider options.
	 *
	 * Keyed by adapter ID. Busted whenever update_option() is called.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	protected static array $settings_store = [];

	const DEFAULT_PROVIDER_KEY     = 'email_default_provider';
	const SETTINGS_KEY             = 'email_providers_options';
	const DEFAULT_SENDER_NAME_KEY  = 'email_from_name';
	const DEFAULT_SENDER_EMAIL_KEY = 'email_from_address';
	const DEFAULT_REPLY_TO_KEY     = 'email_reply_to_address';

	/**
	 * Class constructor.
	 * 
	 * @param Container $container The DI container.
	 */
	private function __construct( protected Container $container ) {
		$this->settings   = $container->get( Settings::class );
		$this->urlmanager = $container->get( URLManager::class );
		$this->filesystem = $container->get( FileSystem::class );

	}

	/*
	|------------------
	| SINGLETON ACCESS
	|------------------
	*/

	/**
	 * Return the singleton instance, creating and loading it if needed.
	 *
	 * @param Container|null $container
	 * @return static
	 */
	public static function instance( ?Container $container = null ) : static {
		if ( null === static::$instance ) {
			if ( ! $container ) {
				throw new EmailTransportException(
					sprintf( smliser__( '%s requires %s on first bootstrap.' ), static::class, Container::class )
				);
			}

			static::$instance = new static( $container );
		}

		return static::$instance;
	}

	/*
	|---------------------
	| PROVIDER MANAGEMENT
	|---------------------
	*/

	/**
	 * Return a provider with its persisted settings applied.
	 *
	 * If no provider ID is given, the default provider is used.
	 *
	 *
	 * @param string|null $provider_id
	 * @param bool $with_settings
	 * @return EmailProviderInterface|null
	 * @throws InvalidArgumentException If settings validation fails.
	 */
	public function get_provider( ?string $provider_id = null, bool $with_settings = true ) : ?EmailProviderInterface {
		$provider_id  = ( $provider_id ?? static::get_default_provider_id() );
		$class_string = $this->get( $provider_id );
		$provider     = null;
		if ( $class_string ) {
			$provider = $this->container->get( $class_string );

			if ( $with_settings ) {
				$settings = [];

				foreach ( $provider->get_settings_schema() as $key => $data ) {
					$settings[ $key ] = static::get_option( $provider_id, $key, $data['default'] ?? null );
				}

				$provider->set_settings( $settings );
			}
		}

		return $provider;
	}

	#[Override]
	public function all( bool $assoc = true, bool $instantiate = false ) : array {
		$this->ensure_core();
		/** @var array<string, class-string<EmailProviderInterface>> $all */
		$all = array_merge( $this->custom, $this->core );

		if ( $instantiate ) {
			foreach ( $all as $_ => &$value ) {
				$value = $this->container->get( $value );
			}
		}

		return $assoc ? $all : array_values( $all );
	}

	/*
	|------------------
	| DEFAULT PROVIDER
	|------------------
	*/

	/**
	 * Return the default provider ID, or null if none is set.
	 *
	 * @return string
	 */
	public static function get_default_provider_id() : string {
		$default = (string) ( $_ENV['SMLISER_EMAIL_PROVIDER'] ?? 'php_mail' );
		$value   = (string) static::instance()->settings->get( static::DEFAULT_PROVIDER_KEY, $default );

		if ( ! static::instance()->has( $value ) ) {
			$value = $default;
		}

		return  $value;
	}

	/**
	 * Set the default email provider.
	 *
	 * @param string $provider_id
	 * @return bool True if saved successfully.
	 * @throws InvalidArgumentException If the provider is not registered.
	 */
	public static function set_default_provider( string $provider_id ) : bool {
		if ( ! static::instance()->has( $provider_id ) ) {
			throw new InvalidArgumentException(
				"EmailProvidersRegistry: cannot set default — provider '{$provider_id}' is not registered."
			);
		}

		return static::instance()->settings->set( static::DEFAULT_PROVIDER_KEY, $provider_id );
	}

	/**
	 * Get the ids of all registered providers.
	 * 
	 * @return string[]
	 */
	public function get_registered_ids() : array {
		$this->ensure_core();
		return array_keys( array_merge( $this->custom , $this->core ) );
	}

	/*
	|---------------------
	| OPTIONS PERSISTENCE
	|---------------------
	|
	| Secrets (passwords, API keys, tokens, AWS keys) live in the .env file,
	| written with EnvFileWriter under the names .env.example documents, so
	| they are never stored in the database. Everything else is stored in
	| the settings table; a setting that was never saved there falls back
	| to its .env entry, so a site configured through .env works as is.
	|
	| .env is read again from disk (once per request) rather than taken from
	| $_ENV: DotEnv::load() puts values into the process environment, which
	| PHP-FPM workers keep between requests, so a key just saved would
	| otherwise only reach some workers.
	*/

	/**
	 * .env names of the settings .env.example documents, by provider ID.
	 *
	 * @var array<string, array<string, string>>
	 */
	const ENV_KEYS = [
		'smtp'       => [
			'host'       => 'SMLISER_SMTP_HOST',
			'port'       => 'SMLISER_SMTP_PORT',
			'username'   => 'SMLISER_SMTP_USERNAME',
			'password'   => 'SMLISER_SMTP_PASSWORD',
			'encryption' => 'SMLISER_SMTP_ENCRYPTION',
			'from_email' => 'SMLISER_SMTP_FROM_ADDRESS',
			'from_name'  => 'SMLISER_SMTP_FROM_NAME',
		],
		'brevo'      => [ 'api_key' => 'SMLISER_BREVO_API_KEY' ],
		'sendgrid'   => [ 'api_key' => 'SMLISER_SENDGRID_API_KEY' ],
		'mailgun'    => [
			'api_key' => 'SMLISER_MAILGUN_API_KEY',
			'domain'  => 'SMLISER_MAILGUN_DOMAIN',
		],
		'postmark'   => [ 'server_token' => 'SMLISER_POSTMARK_SERVER_TOKEN' ],
		'resend'     => [ 'api_key' => 'SMLISER_RESEND_API_KEY' ],
		'amazon_ses' => [
			'access_key' => 'SMLISER_AWS_ACCESS_KEY_ID',
			'secret_key' => 'SMLISER_AWS_SECRET_ACCESS_KEY',
			'region'     => 'SMLISER_AWS_DEFAULT_REGION',
		],
	];

	/**
	 * Settings that are secrets besides the "password" fields of a schema.
	 *
	 * @var array<string, list<string>>
	 */
	const EXTRA_SECRETS = [
		'amazon_ses' => [ 'access_key' ],
	];

	/**
	 * Path of the .env file secrets are written to.
	 *
	 * @var string
	 */
	protected string $env_file = '';

	/**
	 * Parsed .env values for this request; null until read.
	 *
	 * @var array<string, mixed>|null
	 */
	protected ?array $env_values = null;

	/**
	 * Use another .env file (tests, hosts that keep it elsewhere).
	 *
	 * @param string $path
	 * @return static
	 */
	public function use_env_file( string $path ) : static {
		$this->env_file   = $path;
		$this->env_values = null;

		return $this;
	}

	/**
	 * The .env file secrets are written to.
	 *
	 * @return string
	 */
	public function env_file() : string {
		if ( '' === $this->env_file && \defined( 'SMLISER_ROOT' ) ) {
			$this->env_file = \SMLISER_ROOT . '.env';
		}

		return $this->env_file;
	}

	/**
	 * Whether a provider setting is a secret kept in .env.
	 *
	 * @param string $provider_id
	 * @param string $option_name
	 * @return bool
	 */
	public static function is_secret( string $provider_id, string $option_name ) : bool {
		if ( in_array( $option_name, static::EXTRA_SECRETS[ $provider_id ] ?? [], true ) ) {
			return true;
		}

		$class = static::instance()->get( $provider_id );

		if ( null === $class ) {
			return false;
		}

		return 'password' === ( $class::get_settings_schema()[ $option_name ]['type'] ?? null );
	}

	/**
	 * The .env name of a provider setting, or null when it has none.
	 *
	 * Secrets of providers .env.example does not list (third-party
	 * providers) get SMLISER_EMAIL_<PROVIDER>_<SETTING>.
	 *
	 * @param string $provider_id
	 * @param string $option_name
	 * @return string|null
	 */
	public static function env_key( string $provider_id, string $option_name ) : ?string {
		$known = static::ENV_KEYS[ $provider_id ][ $option_name ] ?? null;

		if ( null !== $known ) {
			return $known;
		}

		if ( ! static::is_secret( $provider_id, $option_name ) ) {
			return null;
		}

		$name = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]+/', '_', $provider_id . '_' . $option_name ) );

		return 'SMLISER_EMAIL_' . trim( $name, '_' );
	}

	/**
	 * Return a provider setting.
	 *
	 * Secrets come from .env, or from the database for a site that saved
	 * them there before they moved to .env (the next save moves them).
	 * Other settings come from the database, or from .env when they were
	 * never saved.
	 *
	 * @param string $provider_id
	 * @param string $option_name
	 * @param mixed  $default
	 * @return mixed
	 */
	public static function get_option( string $provider_id, string $option_name, $default = null ) : mixed {
		$stored  = static::stored_options( $provider_id );
		$env_key = static::env_key( $provider_id, $option_name );
		$env     = null === $env_key ? null : static::instance()->env_value( $env_key );

		if ( static::is_secret( $provider_id, $option_name ) ) {
			if ( null !== $env && '' !== $env ) {
				return $env;
			}

			return $stored[ $option_name ] ?? $default;
		}

		if ( array_key_exists( $option_name, $stored ) ) {
			return $stored[ $option_name ];
		}

		if ( null !== $env && '' !== $env ) {
			return static::from_env( $provider_id, $option_name, $env );
		}

		return $default;
	}

	/**
	 * Persist one provider setting.
	 *
	 * @param string $provider_id
	 * @param string $option_name
	 * @param mixed  $value
	 * @return bool
	 * @throws \RuntimeException When a secret cannot be written to .env.
	 */
	public static function update_option( string $provider_id, string $option_name, mixed $value ) : bool {
		$settings = static::stored_options( $provider_id );

		if ( static::is_secret( $provider_id, $option_name ) ) {
			static::instance()->write_env( [ static::env_key( $provider_id, $option_name ) => static::to_env_string( $value ) ] );
			unset( $settings[ $option_name ] );
		} else {
			$settings[ $option_name ] = $value;
		}

		return static::store_options( $provider_id, $settings );
	}

	/**
	 * Persist all settings for a provider at once: secrets to .env, the rest to the database.
	 *
	 * Secrets are written first; when .env cannot be written nothing is saved.
	 *
	 * @param string               $provider_id
	 * @param array<string, mixed> $settings
	 * @return bool
	 * @throws \RuntimeException When the secrets cannot be written to .env.
	 */
	public static function update_provider_settings( string $provider_id, array $settings ) : bool {
		$secrets = [];

		foreach ( $settings as $key => $value ) {
			if ( static::is_secret( $provider_id, (string) $key ) ) {
				$secrets[ (string) static::env_key( $provider_id, (string) $key ) ] = static::to_env_string( $value );
				unset( $settings[ $key ] );
			}
		}

		if ( [] !== $secrets ) {
			static::instance()->write_env( $secrets );
		}

		return static::store_options( $provider_id, $settings );
	}

	/**
	 * A provider's settings as stored in the database.
	 *
	 * Cached in memory for the request; busted on write.
	 *
	 * @param string $provider_id
	 * @return array<string, mixed>
	 */
	protected static function stored_options( string $provider_id ) : array {
		if ( ! isset( static::$settings_store[ $provider_id ] ) ) {
			$all_options                            = static::instance()->settings->get( static::SETTINGS_KEY, [] );
			static::$settings_store[ $provider_id ] = is_array( $all_options[ $provider_id ] ?? null ) ? $all_options[ $provider_id ] : [];
		}

		return static::$settings_store[ $provider_id ];
	}

	/**
	 * Replace a provider's settings in the database.
	 *
	 * @param string               $provider_id
	 * @param array<string, mixed> $settings
	 * @return bool
	 */
	protected static function store_options( string $provider_id, array $settings ) : bool {
		$storage     = static::instance()->settings;
		$all_options = $storage->get( static::SETTINGS_KEY, [] );

		if ( ! is_array( $all_options ) ) {
			$all_options = [];
		}

		$all_options[ $provider_id ] = $settings;

		$saved = $storage->set( static::SETTINGS_KEY, $all_options );

		// Bust the cache so the next read sees what was written.
		unset( static::$settings_store[ $provider_id ] );

		return $saved;
	}

	/**
	 * A value from .env, falling back to the process environment.
	 *
	 * @param string $key
	 * @return string|null Null when it is set nowhere.
	 */
	protected function env_value( string $key ) : ?string {
		if ( null === $this->env_values ) {
			$file             = $this->env_file();
			$this->env_values = ( '' !== $file && is_file( $file ) )
				? ( new DotEnv( dirname( $file ) ) )->parse( basename( $file ) )
				: [];
		}

		if ( array_key_exists( $key, $this->env_values ) ) {
			return static::to_env_string( $this->env_values[ $key ] );
		}

		$value = $_ENV[ $key ] ?? getenv( $key );

		return false === $value || null === $value ? null : static::to_env_string( $value );
	}

	/**
	 * Write values to .env, keeping its comments and order, and to this process's environment.
	 *
	 * @param array<string, string> $values .env name => value.
	 * @return void
	 * @throws \RuntimeException When .env does not exist or cannot be written.
	 */
	protected function write_env( array $values ) : void {
		$file = $this->env_file();

		if ( '' === $file || ! $this->filesystem->is_file( $file ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: path of the .env file */
					smliser__( 'The email provider secrets could not be saved: the .env file "%s" does not exist.' ),
					$file
				)
			);
		}

		try {
			$saved = ( new EnvFileWriter( $file, $this->filesystem ) )->set_multiple( $values )->save();
		} catch ( \RuntimeException ) {
			$saved = false;
		}

		if ( ! $saved ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: path of the .env file */
					smliser__( 'The email provider secrets could not be saved: the web server cannot write to "%s".' ),
					$file
				)
			);
		}

		foreach ( $values as $key => $value ) {
			$_ENV[ $key ]    = $value;
			$_SERVER[ $key ] = $value;
			putenv( "{$key}={$value}" );
		}

		$this->env_values = null;
	}

	/**
	 * Turn an .env value into a provider setting.
	 *
	 * @param string $provider_id
	 * @param string $option_name
	 * @param string $value
	 * @return mixed
	 */
	protected static function from_env( string $provider_id, string $option_name, string $value ) : mixed {
		if ( 'smtp' === $provider_id && 'encryption' === $option_name && 'none' === strtolower( $value ) ) {
			return '';
		}

		if ( 'smtp' === $provider_id && 'port' === $option_name ) {
			return (int) $value;
		}

		return $value;
	}

	/**
	 * A setting or parsed .env value as the string .env holds.
	 *
	 * @param mixed $value
	 * @return string
	 */
	protected static function to_env_string( mixed $value ) : string {
		return match ( true ) {
			true === $value  => 'true',
			false === $value => 'false',
			null === $value  => '',
			is_scalar( $value ) => (string) $value,
			default          => '',
		};
	}

	/**
	 * Get the default sender name settings.
	 * 
	 * This is the default system overriding name.
	 */
	public function get_default_sender_name() : string {
		return (string) $this->settings->get( static::DEFAULT_SENDER_NAME_KEY, SMLISER_APP_NAME );
	}

	/**
	 * Get the default sender email address settings.
	 *
	 * Until an administrator saves one, smliser@<site host>.
	 */
	public function get_default_sender_email() : string {
		$default = static::sender_for_host( (string) $this->urlmanager->url()->get_host() );

		return (string) $this->settings->get( static::DEFAULT_SENDER_EMAIL_KEY, $default );
	}

	public function get_default_reply_to() : string {
		return trim( (string) $this->settings->get( static::DEFAULT_REPLY_TO_KEY, '' ) );
	}

	public function set_default_reply_to( string $email ) : bool {
		return $this->settings->set( static::DEFAULT_REPLY_TO_KEY, trim( $email ) );
	}

	/**
	 * A valid sender address for a site host: smliser@<host>.
	 *
	 * Hosts that are not domain names still give a valid address, because
	 * email providers refuse to start with an invalid one and every email
	 * would fail: an IP address is written as a literal (smliser@[127.0.0.1]),
	 * and a name without a dot (localhost, an intranet name) gets ".localdomain".
	 *
	 * @param string $host Host of the site address.
	 * @return string
	 */
	public static function sender_for_host( string $host ) : string {
		$host = strtolower( trim( $host, " \t\n\r\0\x0B[]." ) );

		if ( false !== \filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return 'smliser@[' . $host . ']';
		}

		if ( false !== \filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return 'smliser@[IPv6:' . $host . ']';
		}

		$email = 'smliser@' . $host;

		if ( '' !== $host && false !== \filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $email;
		}

		$local = 'smliser@' . ( '' === $host ? 'localhost' : $host ) . '.localdomain';

		return false !== \filter_var( $local, FILTER_VALIDATE_EMAIL ) ? $local : 'smliser@localhost.localdomain';
	}

	/**
	 * Set the default sender name.
	 * 
	 * @param string $name Default system overriding name.
	 */
	public function set_default_sender_name( string $name ) : bool {
		return $this->settings->set( static::DEFAULT_SENDER_NAME_KEY, $name );
	}

	/**
	 * Set the default sender email address.
	 * 
	 * @param string $email Default system overriding name.
	 */
	public function set_default_sender_email( string $email ) : bool {
		return $this->settings->set( static::DEFAULT_SENDER_EMAIL_KEY, $email );
	}

	/**
	 * Providers implement the mail client's EmailProviderInterface, which has
	 * the get_id() / get_name() pair but not the app's ServiceProviderInterface.
	 *
	 * @param string $class_string
	 * @throws InvalidArgumentException When the class is missing or not an email provider.
	 */
	#[Override]
	protected function assert_implements_interface( string $class_string ) : void {
		if ( ! class_exists( $class_string ) ) {
			throw new InvalidArgumentException(
				sprintf( '%s: class "%s" does not exist.', static::class, $class_string )
			);
		}

		if ( ! is_subclass_of( $class_string, EmailProviderInterface::class ) ) {
			throw new InvalidArgumentException(
				sprintf( '%s: "%s" must implement %s.', static::class, $class_string, EmailProviderInterface::class )
			);
		}
	}

	/*
	|----------------
	| CORE PROVIDERS
	|----------------
	*/

	/**
	 * Register all built-in providers.
	 *
	 * Called once by instance() on first access. Third-party providers
	 * can be registered afterward via register_provider().
	 *
	 * @return void
	 */
	protected function load_core() : void {
		if ( $this->core_loaded ) {
			return;
		}

		foreach ( $this->core_providers as $provider ) {
			$this->core[$provider::get_id()] = $provider;
		}

		unset( $this->core_providers );

		$this->core_loaded = true;
	}
}
