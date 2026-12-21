<?php
/**
 * The client dashboard keeps the personal and organization contexts apart.
 *
 * Product rule: in an organization context only what the organization holds
 * shows (its apps, the licenses of its apps, the organization pages); the
 * person's own licenses and purchases are hidden, and their URLs, actions and
 * downloads are refused. The account pages (Account, Security, Settings,
 * Organizations) are the person's in every context. In the personal context
 * nothing of an organization shows.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\ClientDashboard;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SmartLicenseServer\Analytics\AppsAnalytics;
use SmartLicenseServer\Analytics\AppStatsSummary;
use SmartLicenseServer\Analytics\RepositoryAnalytics;
use SmartLicenseServer\ClientDashboard\ActionHandlers\LicenseActions;
use SmartLicenseServer\ClientDashboard\AppOwnerScope;
use SmartLicenseServer\ClientDashboard\ClientContext;
use SmartLicenseServer\ClientDashboard\ClientDashboardRegistry;
use SmartLicenseServer\ClientDashboard\ContentHandlers\AccountPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\AppLicensesPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\AppMonetizationPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\AppsPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\LicensesPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\OrganizationPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\OrganizationsPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\OverviewPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\PurchasesPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\SecurityPage;
use SmartLicenseServer\ClientDashboard\ContentHandlers\SettingsPage;
use SmartLicenseServer\ClientDashboard\Contracts\ClientPageInterface;
use SmartLicenseServer\ClientDashboard\Contracts\PersonalOnlyPageInterface;
use SmartLicenseServer\ClientDashboard\Page\Dispatcher;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\AvatarManager;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Theming\CorePages;
use SmartLicenseServer\Environments\Application\Theming\View;
use SmartLicenseServer\Exceptions\FileRequestException;
use SmartLicenseServer\FileSystem\DownloadsApi\FileRequestController;
use SmartLicenseServer\HostedApps\OwnerAppScope;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\HostedApps\Transfers\AppTransferService;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\Monetization\MonetizationRegistry;
use SmartLicenseServer\Monetization\Sales\Receipts;
use SmartLicenseServer\Monetization\Sales\SalesService;
use SmartLicenseServer\Monetization\Sales\SalesUrls;
use SmartLicenseServer\Monetization\TierEditor;
use SmartLicenseServer\Security\Accounts\AccountDeletion;
use SmartLicenseServer\Security\Actors\ActorInterface;
use SmartLicenseServer\Security\Authentication\AuthenticationFactorManager;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Security\Context\Principal;
use SmartLicenseServer\Security\Organizations\OrganizationInvitations;
use SmartLicenseServer\Security\Organizations\OrganizationService;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\SettingsAPI\Settings;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';

if ( ! defined( 'APP_DEBUG' ) ) {
	define( 'APP_DEBUG', false );
}

final class ContextIsolationTest extends TestCase {

	private const USER_ID = 7;

	/** The user's own resource owner record. */
	private const PERSONAL_OWNER = 5;

	/** The organization's resource owner record. */
	private const ORG_OWNER = 9;

	private function user() : User {
		return ( new User() )
			->set_id( self::USER_ID )
			->set_email_verified_at( new DateTimeImmutable( '2026-01-01 00:00:00' ) );
	}

	/**
	 * A guard for the user acting for themselves or for an organization.
	 *
	 * @param bool         $organization Whether they act for an organization.
	 * @param list<string> $capabilities Their role there; resource_owner's by default.
	 */
	private function guard( bool $organization, ?array $capabilities = null, ?ActorInterface $actor = null ) : Guard {
		// A built-in slug always means the built-in capabilities, so a test's own list needs a custom role.
		$role  = null === $capabilities
			? ( new Role() )->set_slug( $organization ? 'organization_admin' : 'resource_owner' )
			: ( new Role() )->set_slug( 'test_custom_role' )->set_capabilities( $capabilities );
		$owner = $organization
			? ( new Owner() )->set_id( self::ORG_OWNER )->set_type( Owner::TYPE_ORGANIZATION )->set_subject_id( 3 )->set_name( 'Acme' )
			: ( new Owner() )->set_id( self::PERSONAL_OWNER )->set_type( Owner::TYPE_INDIVIDUAL )->set_subject_id( self::USER_ID );
		$guard = new Guard();
		$guard->set_principal( new Principal( $actor ?? $this->user(), $role, $owner ) );

		return $guard;
	}

	/**
	 * An object of a class without running its constructor (for final collaborators the tests never call).
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function bare( string $class ) : object {
		return ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	}

	private function urls() : URLManager {
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'client_dashboard_url' )->willReturnCallback(
			static fn ( string $path = '', array $query = [] ) : URL => new URL( 'https://example.test/client-dashboard/' . $path . ( [] === $query ? '' : '?' . http_build_query( $query ) ) )
		);

		return new URLManager( $adapter );
	}

	/**
	 * Every core page, built for a guard.
	 *
	 * @return array<string, ClientPageInterface>
	 */
	private function pages( Guard $guard ) : array {
		$urls = $this->urls();

		return [
			'overview'      => new OverviewPage( $guard, $urls, new OwnerAppScope( $guard ), new AppOwnerScope( $guard ) ),
			'licenses'      => new LicensesPage( $guard, $urls, $this->createStub( RepositoryAnalytics::class ), $this->createStub( SalesService::class ), $this->bare( SalesUrls::class ) ),
			'purchases'     => new PurchasesPage( $guard, $urls, $this->bare( SalesUrls::class ), $this->bare( MonetizationRegistry::class ) ),
			'apps'          => new AppsPage( new OwnerAppScope( $guard ), $urls, $this->bare( AppStatsSummary::class ), $this->bare( AppTransferService::class ), $guard, new AppMonetizationPage( new OwnerAppScope( $guard ), $urls, $this->createStub( TierEditor::class ), $this->bare( SalesUrls::class ) ), $this->bare( AppReviewService::class ) ),
			'app-licenses'  => new AppLicensesPage( new AppOwnerScope( $guard ), $urls, $this->createStub( RepositoryAnalytics::class ) ),
			'organizations' => new OrganizationsPage( $guard, $urls, $this->bare( OrganizationInvitations::class ), $this->createStub( AvatarManager::class ) ),
			'account'       => new AccountPage( $guard, $urls, $this->bare( AuthenticationFactorManager::class ), $this->bare( AccountDeletion::class ) ),
			'security'      => $this->with_guard( SecurityPage::class, $guard ),
			'settings'      => $this->with_guard( SettingsPage::class, $guard ),
		];
	}

	/**
	 * A page whose visibility only reads the guard.
	 *
	 * @param class-string<ClientPageInterface> $class
	 */
	private function with_guard( string $class, Guard $guard ) : ClientPageInterface {
		$page = $this->bare( $class );
		$prop = ( new ReflectionClass( $class ) )->getProperty( 'guard' );
		$prop->setValue( $page, $guard );

		return $page;
	}

	private function visible( ClientPageInterface $page ) : bool {
		$visibility = $page->get_menu_data()['visibility'];

		return is_callable( $visibility ) ? (bool) $visibility() : (bool) $visibility;
	}

	/*
	|----------------
	| CLIENT CONTEXT
	|----------------
	*/

	public function test_personal_context() : void {
		$context = new ClientContext( $this->guard( false ) );

		$this->assertTrue( $context->is_personal() );
		$this->assertFalse( $context->in_organization() );
		$this->assertSame( self::USER_ID, $context->personal_user()?->get_id() );
		$this->assertNull( $context->deny_outside_personal() );
		$this->assertSame( 'individual:7', $context->personal_switch_value() );
	}

	public function test_organization_context() : void {
		$context = new ClientContext( $this->guard( true ) );

		$this->assertFalse( $context->is_personal() );
		$this->assertTrue( $context->in_organization() );
		$this->assertNull( $context->personal_user() );
		$this->assertSame( self::USER_ID, $context->user()?->get_id(), 'The account stays the person\'s.' );
		$this->assertSame( 403, $context->deny_outside_personal()?->get_error_data()['status'] ?? null );
		$this->assertSame( 'individual:7', $context->personal_switch_value() );
	}

	public function test_no_one_signed_in_is_never_personal() : void {
		$context = new ClientContext( new Guard() );

		$this->assertFalse( $context->is_personal() );
		$this->assertNull( $context->personal_user() );
		$this->assertSame( '', $context->personal_switch_value() );
	}

	public function test_a_service_account_is_never_personal() : void {
		$context = new ClientContext( $this->guard( false, null, $this->createStub( ActorInterface::class ) ) );

		$this->assertFalse( $context->is_personal() );
		$this->assertNull( $context->personal_user() );
	}

	public function test_only_personal_pages_are_hidden_and_only_in_an_organization() : void {
		$org      = new ClientContext( $this->guard( true ) );
		$personal = new ClientContext( $this->guard( false ) );

		foreach ( $this->pages( $this->guard( true ) ) as $key => $page ) {
			$is_personal = in_array( $key, [ 'licenses', 'purchases' ], true );

			$this->assertSame( $is_personal, $page instanceof PersonalOnlyPageInterface, $key );
			$this->assertSame( $is_personal, $org->hides( $page ), $key );
			$this->assertFalse( $personal->hides( $page ), $key );
		}
	}

	/*
	|------------------
	| PAGE VISIBILITY
	|------------------
	*/

	/**
	 * @return iterable<string, array{0: string, 1: bool, 2: bool}> page, visible in personal, visible in an organization.
	 */
	public static function visibility() : iterable {
		yield 'overview'      => [ 'overview', true, true ];
		yield 'my licenses'   => [ 'licenses', true, false ];
		yield 'my purchases'  => [ 'purchases', true, false ];
		yield 'apps'          => [ 'apps', true, true ];
		yield 'app licenses'  => [ 'app-licenses', true, true ];
		yield 'organizations' => [ 'organizations', true, true ];
		yield 'account'       => [ 'account', true, true ];
		yield 'security'      => [ 'security', true, true ];
		yield 'settings'      => [ 'settings', true, true ];
	}

	#[DataProvider( 'visibility' )]
	public function test_page_visibility_follows_the_context( string $key, bool $personal, bool $organization ) : void {
		$this->assertSame( $personal, $this->visible( $this->pages( $this->guard( false ) )[ $key ] ), 'personal' );
		$this->assertSame( $organization, $this->visible( $this->pages( $this->guard( true ) )[ $key ] ), 'organization' );
	}

	public function test_organization_page_is_hidden_in_the_personal_context() : void {
		$page = new OrganizationPage(
			$this->guard( false ),
			$this->urls(),
			$this->bare( OrganizationService::class ),
			$this->bare( OrganizationInvitations::class ),
			$this->createStub( AvatarManager::class )
		);

		$this->assertFalse( $this->visible( $page ) );
	}

	/*
	|------------------------
	| SCOPED QUERIES (OWNER)
	|------------------------
	*/

	public function test_apps_and_app_licenses_are_scoped_to_the_current_owner() : void {
		$personal_app = ( new WPPlugin() )->set_id( 1 )->set_owner_id( self::PERSONAL_OWNER );
		$org_app      = ( new WPPlugin() )->set_id( 2 )->set_owner_id( self::ORG_OWNER );

		$in_org = $this->guard( true );
		$this->assertSame( self::ORG_OWNER, ( new OwnerAppScope( $in_org ) )->owner_id() );
		$this->assertTrue( ( new OwnerAppScope( $in_org ) )->allows( $org_app ) );
		$this->assertFalse( ( new OwnerAppScope( $in_org ) )->allows( $personal_app ), 'No personal app in an organization context.' );
		$this->assertFalse( ( new AppOwnerScope( $in_org ) )->owns( $personal_app ) );

		$personal = $this->guard( false );
		$this->assertSame( self::PERSONAL_OWNER, ( new OwnerAppScope( $personal ) )->owner_id() );
		$this->assertTrue( ( new OwnerAppScope( $personal ) )->allows( $personal_app ) );
		$this->assertFalse( ( new OwnerAppScope( $personal ) )->allows( $org_app ), 'No organization app in the personal context.' );
		$this->assertFalse( ( new AppOwnerScope( $personal ) )->owns( $org_app ) );
	}

	/*
	|----------
	| OVERVIEW
	|----------
	*/

	public function test_overview_counts_follow_the_context() : void {
		$this->assertSame( [ 'licenses', 'purchases', 'apps', 'app-licenses' ], $this->pages( $this->guard( false ) )['overview']->card_keys() );
		$this->assertSame( [ 'apps', 'app-licenses' ], $this->pages( $this->guard( true ) )['overview']->card_keys() );
	}

	public function test_overview_shows_only_what_the_role_allows() : void {
		$viewer = $this->guard( true, [ 'repository.view' ] );

		$this->assertSame( [ 'apps' ], $this->pages( $viewer )['overview']->card_keys() );
	}

	/*
	|-----------------------------
	| PAGE URLS (THE DISPATCHER)
	|-----------------------------
	*/

	/**
	 * The dashboard dispatcher over these pages only.
	 */
	private function dispatcher( Guard $guard ) : Dispatcher {
		$registry = $this->bare( ClientDashboardRegistry::class );
		$booted   = ( new ReflectionClass( ClientDashboardRegistry::class ) )->getProperty( 'booted' );
		$booted->setValue( $registry, true );

		foreach ( $this->pages( $guard ) as $page ) {
			$registry->register( $page->get_menu_key(), $page->get_menu_data() );
		}

		return new Dispatcher( $registry, $this->urls(), $this->bare( CorePages::class ), $guard, $this->createStub( AvatarManager::class ) );
	}

	private function page_request( string $slug ) : Request {
		return ( new Request() )->set_route_param( 'page', $slug );
	}

	#[DataProvider( 'personal_pages' )]
	public function test_a_personal_url_redirects_to_the_overview_in_an_organization( string $slug ) : void {
		$view = $this->dispatcher( $this->guard( true ) )->render_client_dashboard( $this->page_request( $slug ) );

		$this->assertInstanceOf( View::class, $view );
		$this->assertSame( 303, $view->get_status_code() );
		$this->assertSame( 'https://example.test/client-dashboard/?notice=personal-only', $view->get_headers()['Location'] ?? null );
	}

	/**
	 * @return iterable<string, array{0: string}>
	 */
	public static function personal_pages() : iterable {
		yield 'my licenses'  => [ 'licenses' ];
		yield 'my purchases' => [ 'purchases' ];
	}

	/*
	|----------------------
	| ACTIONS AND DOWNLOADS
	|----------------------
	*/

	private function license_actions( Guard $guard ) : LicenseActions {
		return new LicenseActions( $guard, $this->createStub( RepositoryAnalytics::class ), $this->urls(), $this->createStub( SalesService::class ) );
	}

	public function test_license_deactivation_is_refused_in_an_organization() : void {
		$response = $this->license_actions( $this->guard( true ) )->deactivate( new Request( [ 'license_id' => 10, 'confirm' => '1' ] ) );

		$this->assertSame( 403, $response->get_status_code() );
		$this->assertFalse( $response->get_body()['success'] );
	}

	public function test_license_deactivation_still_checks_the_holder_in_the_personal_context() : void {
		// No license ID: not found, without looking anything up.
		$response = $this->license_actions( $this->guard( false ) )->deactivate( new Request( [ 'license_id' => 0, 'confirm' => '1' ] ) );

		$this->assertSame( 404, $response->get_status_code() );
	}

	private function files( Guard $guard ) : FileRequestController {
		return new FileRequestController(
			$this->createStub( AppsAnalytics::class ),
			$this->createStub( Settings::class ),
			$this->createStub( Receipts::class ),
			$guard
		);
	}

	/**
	 * The status a client license download (the license document, the
	 * licensed app) is refused with; 0 when it is served.
	 *
	 * Both downloads go through FileRequestController::client_held_license(),
	 * tested here without the file response, which needs the app environment.
	 */
	private function download_refusal( Guard $guard, int $license_id ) : int {
		$method = new ReflectionMethod( FileRequestController::class, 'client_held_license' );

		try {
			$method->invoke( $this->files( $guard ), ( new Request() )->set_route_param( [ 'license_id' => $license_id ] ) );
		} catch ( FileRequestException $e ) {
			return (int) ( $e->get_error_data()['status'] ?? 0 );
		}

		return 0;
	}

	public function test_license_downloads_are_refused_in_an_organization() : void {
		$this->assertSame( 403, $this->download_refusal( $this->guard( true ), 10 ) );
	}

	public function test_license_downloads_need_the_holder_in_the_personal_context() : void {
		$this->assertSame( 404, $this->download_refusal( $this->guard( false ), 0 ) );
	}
}
