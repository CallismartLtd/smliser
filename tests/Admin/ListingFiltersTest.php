<?php

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Admin;

use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;

final class ListingFiltersTest extends TestCase {

	/**
	 * Templates call $this->slot(); direct requires use this test object as $this.
	 *
	 * @param array<string, mixed> $context
	 */
	public function slot( string $name, array $context = [] ) : void {}

	private function prepare_templates() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/html-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		Settings::instance( $storage );
	}

	#[RunInSeparateProcess]
	public function test_license_filter_retains_search_and_page_size_when_empty() : void {
		$this->prepare_templates();
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'admin_license_page_url' )->willReturn( new URL( 'https://example.test/admin/licenses' ) );
		$urlmanager = new URLManager( $adapter );
		$page_handler = new class {
			public function get_menu_args( Request $request ) : array {
				return [ 'breadcrumbs' => [ [] ], 'actions' => [] ];
			}
		};
		$request = new Request( [ 'search_term' => 'buyer@example.test', 'limit' => 50 ] );
		$add_url = new URL( 'https://example.test/admin/licenses/add' );
		$licenses = [];
		$pagination = [];
		$data = [];
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/license/index.php';
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="search_term" value="buyer@example.test"', $html );
		$this->assertStringContainsString( '<option value="50" selected>', $html );
		$this->assertStringContainsString( 'Clear filters', $html );
		$this->assertStringContainsString( 'No licenses found.', $html );
	}

	#[RunInSeparateProcess]
	public function test_repository_status_links_preserve_type_and_size_but_reset_page() : void {
		$this->prepare_templates();
		SchemaRegistry::instance()->set_prefix( 'filter_test_' );
		$db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$db->exec( 'CREATE TABLE filter_test_apps (id INTEGER PRIMARY KEY, app_type TEXT, status TEXT)' );
		$db->exec( "INSERT INTO filter_test_apps VALUES (1, 'wpplugin', 'suspended')" );
		DataStore::set_database( $db );
		DataStore::set_cache( new Cache( new RuntimeCacheAdapter(), prefix: 'filter-test' ) );
		HostedAppsRegistry::instance( new Container() );
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'admin_repo_url' )->willReturnCallback( static fn ( string $tab = '', array $query = [] ) : URL => ( new URL( 'https://example.test/admin/repository/' . $tab ) )->add_query_params( $query ) );
		$urlmanager = new URLManager( $adapter );
		$current_url = new URL( 'https://example.test/admin/repository?type=wpplugin&status=suspended&limit=50&paged=3' );
		$request = new Request( [ 'type' => 'wpplugin', 'status' => 'suspended', 'limit' => 50 ] );
		$type = 'wpplugin';
		$status = 'suspended';
		$add_url = new URL( 'https://example.test/admin/repository/add' );
		$page_title = 'Repository';
		$app_type_actions = [];
		$apps = [];
		$pagination = [];
		$data = [];
		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/repository/index.php';
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="type" value="wpplugin"', $html );
		$this->assertStringContainsString( 'value="suspended" selected', $html );
		$this->assertStringContainsString( '<option value="50" selected>', $html );
		$this->assertMatchesRegularExpression( '/href="[^"]*type=wpplugin[^"]*status=suspended[^"]*limit=50"[^>]*aria-current="page"/', $html );
	}
}
