<?php
/**
 * Host environment contract test.
 *
 * Builds a minimal in-memory host (a small Environment subclass) and checks
 * that every binding the application needs from a host resolves to an
 * object of the right type. See docs/host-environments.md.
 *
 * A future host adapter can copy this file: replace TestHost's bindings with
 * the host's own implementations and keep the assertions.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Environment;

use Callismart\DBPrism\Adapters\Contracts\DatabaseAdapterInterface;
use Callismart\DBPrism\Adapters\NullDBAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\Http\HttpClient;
use Callismart\Mail\Mailer;
use Callismart\Mail\Providers\EmailProviderInterface;
use Callismart\Mail\Providers\SMTPProvider;
use Callismart\Mail\Translation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Callismart\Background\Queue\Storage\JobStorageAdapterInterface;
use Callismart\Background\Queue\JobQueue;
use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\CoreURLManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Email\EmailProvidersRegistry;
use SmartLicenseServer\Environment;
use SmartLicenseServer\Exceptions\RequestException;
use SmartLicenseServer\FileSystem\Adapters\DirectFileSystem;
use SmartLicenseServer\FileSystem\Adapters\FileSystemAdapterInterface;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\HostedApps\Transfers\AppTransferEvents;
use SmartLicenseServer\HostedApps\Transfers\AppTransferRepository;
use Callismart\I18n\I18n;
use Callismart\I18n\TranslatorInterface;
use SmartLicenseServer\RESTAPI\RESTProviderInterface;
use SmartLicenseServer\RuntimeConfig;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Authentication\IdentityProviders\PasswordIdentityProviderInterface;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Templates\TemplateDiscovery;
use SmartLicenseServer\Templates\TemplateLocator;
use SmartLicenseServer\Templates\SlotContentInterface;
use SmartLicenseServer\Templates\SlotManager;
use SmartLicenseServer\Tests\HostedApps\InMemoryAppTransferRepository;
use SmartLicenseServer\I18n\TextDomain;

require_once dirname( __DIR__ ) . '/HostedApps/InMemoryAppTransferRepository.php';

final class HostContractTest extends TestCase {

	private ?TranslatorInterface $previous_translator = null;

	private TestHost $host;

	public static function setUpBeforeClass() : void {
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) . '/' );
		defined( 'SMLISER_APP_NAME' ) || define( 'SMLISER_APP_NAME', 'Smart License Server' );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		defined( 'SMLISER_FILE_PERMISSION' ) || define( 'SMLISER_FILE_PERMISSION', 0644 );
		defined( 'SMLISER_DIR_PERMISSION' ) || define( 'SMLISER_DIR_PERMISSION', 0755 );
	}

	protected function setUp() : void {
		try {
			$this->previous_translator = I18n::translator();
		} catch ( \Throwable ) {
			$this->previous_translator = null;
		}

		Cache::reset_instance();

		$this->host = TestHost::create( RuntimeConfig::defaults() );
	}

	protected function tearDown() : void {
		I18n::set_translator( $this->previous_translator );
		Cache::reset_instance();
	}

	/**
	 * Ports a host must supply (no core default) or may override.
	 *
	 * @return array<string, array{class-string, class-string}> id => [ binding, expected type ]
	 */
	public static function host_ports() : array {
		return [
			// Required: Environment has no default for these.
			'URL manager'          => [ URLManagerInterface::class, URLManagerInterface::class ],
			'identity provider'    => [ PasswordIdentityProviderInterface::class, PasswordIdentityProviderInterface::class ],
			'REST provider'        => [ RESTProviderInterface::class, RESTProviderInterface::class ],

			// Core defaults a host may override.
			'database adapter'     => [ DatabaseAdapterInterface::class, DatabaseAdapterInterface::class ],
			'translator'           => [ TranslatorInterface::class, TranslatorInterface::class ],
			'settings storage'     => [ SettingsStorageInterface::class, SettingsStorageInterface::class ],
			'filesystem adapter'   => [ FileSystemAdapterInterface::class, FileSystemAdapterInterface::class ],
			'cache adapter'        => [ CacheAdapterInterface::class, CacheAdapterInterface::class ],
			'request'              => [ Request::class, Request::class ],
			'job storage'          => [ JobStorageAdapterInterface::class, JobStorageAdapterInterface::class ],
			'transfer repository'  => [ AppTransferRepository::class, AppTransferRepository::class ],
			'transfer events'      => [ AppTransferEvents::class, AppTransferEvents::class ],
			'template locator'     => [ TemplateLocator::class, TemplateLocator::class ],
			'HTTP client'          => [ HttpClient::class, HttpClient::class ],
		];
	}

	/**
	 * Services built on those ports: they must resolve once the ports do.
	 *
	 * @return array<string, array{class-string}>
	 */
	public static function core_services() : array {
		return [
			'Environment'        => [ Environment::class ],
			'RuntimeConfig'      => [ RuntimeConfig::class ],
			'Database'           => [ Database::class ],
			'Settings'           => [ Settings::class ],
			'FileSystem'         => [ FileSystem::class ],
			'Cache'              => [ Cache::class ],
			'URLManager'         => [ URLManager::class ],
			'JobQueue'           => [ JobQueue::class ],
			'Guard'              => [ Guard::class ],
			'TemplateDiscovery'  => [ TemplateDiscovery::class ],
		];
	}

	#[DataProvider( 'host_ports' )]
	public function test_host_port_resolves( string $id, string $type ) : void {
		$this->assertInstanceOf( $type, $this->host->container()->get( $id ) );
	}

	#[DataProvider( 'core_services' )]
	public function test_core_service_resolves( string $id ) : void {
		$this->assertInstanceOf( $id, $this->host->container()->get( $id ) );
	}

	public function test_required_ports_have_no_core_default() : void {
		$bare = BareHost::create( RuntimeConfig::defaults() );

		foreach ( [ URLManagerInterface::class, PasswordIdentityProviderInterface::class, RESTProviderInterface::class ] as $id ) {
			try {
				$bare->container()->get( $id );
				$this->fail( $id . ' resolved without a host binding; update docs/host-environments.md.' );
			} catch ( \Throwable $e ) {
				$this->assertNotInstanceOf( \PHPUnit\Framework\AssertionFailedError::class, $e );
			}
		}
	}

	public function test_no_database_config_uses_the_null_adapter() : void {
		$this->assertInstanceOf( NullDBAdapter::class, $this->host->container()->get( DatabaseAdapterInterface::class ) );
		$this->assertTrue( $this->host->container()->get( Database::class )->has_null_adapter() );
	}

	public function test_host_overrides_win_over_core_defaults() : void {
		$c = $this->host->container();

		$this->assertInstanceOf( RuntimeCacheAdapter::class, $c->get( CacheAdapterInterface::class ) );
		$this->assertInstanceOf( InMemorySettings::class, $c->get( SettingsStorageInterface::class ) );
		$this->assertInstanceOf( InMemoryAppTransferRepository::class, $c->get( AppTransferRepository::class ) );
		$this->assertSame( $this->host, $c->get( Environment::class ) );
	}

	public function test_admin_templates_share_the_host_slot_manager() : void {
		$c = $this->host->container();
		$slots = $c->get( SlotManager::class );
		$slots->add( 'admin.example', new class implements SlotContentInterface {
			public function render( array $context ) : string {
				return (string) $context['value'];
			}
		} );

		$this->assertSame( $slots, $c->get( SlotManager::class ) );
		ob_start();
		$c->get( TemplateLocator::class )->slot( 'admin.example', [ 'value' => 'shared' ] );
		$this->assertSame( 'shared', ob_get_clean() );
	}

	public function test_environment_translator_becomes_the_global_translator() : void {
		$this->assertSame( $this->host->container()->get( TranslatorInterface::class ), I18n::translator() );
		$this->assertSame( TextDomain::DOMAIN, I18n::translator()->default_domain(), 'hosts bind TextDomain::translator()' );
	}

	public function test_mail_client_providers_resolve_through_the_registry() : void {
		$registry = $this->host->container()->get( EmailProvidersRegistry::class );
		$ids      = $registry->get_registered_ids();

		$this->assertContains( 'smtp', $ids );
		$this->assertCount( 8, $ids );

		foreach ( $registry->all( true, true ) as $id => $provider ) {
			$this->assertInstanceOf( EmailProviderInterface::class, $provider, $id );
			$this->assertSame( $id, $provider::get_id() );
		}

		$this->assertInstanceOf( SMTPProvider::class, $registry->get_provider( 'smtp', false ) );
		$this->assertInstanceOf( Mailer::class, $this->host->container()->get( Mailer::class ) );
	}

	public function test_mail_client_strings_use_the_app_translator() : void {
		$translator = TextDomain::translator();
		$translator->add_directory( TextDomain::DOMAIN, dirname( __DIR__, 2 ) . '/languages' );
		$translator->set_locale( 'de_DE' );
		I18n::set_translator( $translator );

		$this->assertSame( 'Passwort', Translation::__( 'Password' ) );
		$this->assertSame( smliser__( 'SMTP Host' ), Translation::__( 'SMTP Host' ) );
	}

	public function test_boot_runs() : void {
		$this->host->boot();
		$this->assertTrue( $this->host->booted );
	}
}

/**
 * The smallest host: infrastructure bindings only, no routes or pages.
 */
class TestHost extends Environment {

	public bool $booted = false;

	protected function registerDependencies() : void {
		$c = $this->container;

		$c->singleton( TranslatorInterface::class, fn () : TranslatorInterface => TextDomain::translator() );
		$c->singleton( Request::class, fn () : Request => new Request( [], [], 'GET', '/' ) );
		$c->singleton( FileSystemAdapterInterface::class, fn () : FileSystemAdapterInterface => new DirectFileSystem( 0644, 0755 ) );
		$c->singleton( SettingsStorageInterface::class, fn () : SettingsStorageInterface => new InMemorySettings() );
		$c->singleton( CacheAdapterInterface::class, fn () : CacheAdapterInterface => new RuntimeCacheAdapter() );
		$c->singleton( AppTransferRepository::class, fn () : AppTransferRepository => new InMemoryAppTransferRepository() );

		$c->singleton(
			URLManagerInterface::class,
			fn ( Container $c ) : URLManagerInterface => new CoreURLManager(
				settings: $c->get( Settings::class ),
				app_url: new URL( 'https://licenses.example.test/' ),
				admin_base_url: new URL( 'https://licenses.example.test/' ),
				assets_url: new URL( 'https://licenses.example.test/assets/' ),
				themes_url: new URL( 'https://licenses.example.test/themes/' ),
			)
		);

		$c->singleton( PasswordIdentityProviderInterface::class, fn () : PasswordIdentityProviderInterface => new NoIdentityProvider() );
		$c->singleton( RESTProviderInterface::class, fn () : RESTProviderInterface => new NoRESTProvider() );
	}

	public function boot() : void {
		$this->booted = true;
	}

	protected function createDatabaseConfig() : ?DBConfigDTO {
		return null;
	}
}

/**
 * A host that binds nothing, to prove which ports have no core default.
 */
final class BareHost extends Environment {

	protected function registerDependencies() : void {
		$this->container->singleton( TranslatorInterface::class, fn () : TranslatorInterface => TextDomain::translator() );
	}

	public function boot() : void {}

	protected function createDatabaseConfig() : ?DBConfigDTO {
		return null;
	}
}

/**
 * Settings kept in memory.
 */
final class InMemorySettings implements SettingsStorageInterface {

	/** @var array<string, mixed> */
	private array $values = [];

	public function get( string $key, $default = null ) {
		return $this->values[ $key ] ?? $default;
	}

	public function set( string $key, mixed $value ) : bool {
		$this->values[ $key ] = $value;
		return true;
	}

	public function delete( string $key ) : bool {
		unset( $this->values[ $key ] );
		return true;
	}

	public function has( string $key ) : bool {
		return array_key_exists( $key, $this->values );
	}

	public function all( int $page = 1, int $limit = 20 ) : array {
		return $this->values;
	}

	public function search( string $query, int $page, int $limit = 50 ) : array {
		return [];
	}
}

/**
 * An identity provider that never signs anyone in.
 */
final class NoIdentityProvider implements PasswordIdentityProviderInterface {

	public function authenticate() : ?Principal {
		return null;
	}

	public function logon( string $email, #[\SensitiveParameter] string $pwd, bool $remember = false ) : RequestException|Principal {
		return new RequestException( 'invalid_credentials', 'Sign-in is not available in the test host.' );
	}

	public function signup( Request $request ) : RequestException|Principal {
		return new RequestException( 'signup_disabled', 'Sign-up is not available in the test host.' );
	}

	public function reset_password( User $user, string $new_pwd ) : bool {
		return false;
	}

	public function logout() : void {}

	public function logout_everywhere() : void {}
}

/**
 * A REST provider with no versions.
 */
final class NoRESTProvider implements RESTProviderInterface {

	public function enforce_https( ...$params ) : mixed {
		return true;
	}

	public function authenticate() {
		return null;
	}

	public function namespaces() : array {
		return [];
	}

	public function version_instances() : array {
		return [];
	}
}
