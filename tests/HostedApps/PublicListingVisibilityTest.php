<?php
/**
 * Public hosted-app listing visibility tests.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\HostedApplicationService;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\HostedApps\RepositoryVisibility;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';

final class PublicListingVisibilityTest extends TestCase {

	public function test_hidden_rest_details_do_not_hide_release_route_access() : void {
		$app        = ( new WPPlugin() )->set_public_in_rest( false );
		$visibility = new RepositoryVisibility( new Guard() );

		$this->assertFalse( $visibility->can_view_rest_details( $app ) );
		$this->assertTrue( $visibility->can_view( $app ) );
	}

	private Database $db;

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		SchemaRegistry::instance()->set_prefix( 'smliser_' );
		$this->reset_registry();

		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->db->execute(
			'CREATE TABLE ' . TableName::APPS->table() . ' (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				app_type TEXT NOT NULL,
				owner_id INTEGER NOT NULL DEFAULT 0,
				name TEXT NOT NULL,
				slug TEXT NOT NULL,
				status TEXT NOT NULL DEFAULT "active",
				listed_on_repository INTEGER NOT NULL DEFAULT 1,
				public_in_rest INTEGER NOT NULL DEFAULT 1,
				author TEXT,
				download_link TEXT,
				created_at TEXT,
				updated_at TEXT
			)',
			[]
		);

		$data_store = new ReflectionClass( DataStore::class );
		$data_store->getProperty( 'DB' )->setValue( null, $this->db );
		$data_store->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'visibilitytest' ) );
		HostedAppsRegistry::instance( new Container() );
	}

	protected function tearDown() : void {
		$this->reset_registry();
	}

	public function test_public_queries_filter_each_listing_surface_before_pagination() : void {
		$this->insert_app( 'both', true, true );
		$this->insert_app( 'site-only', true, false );
		$this->insert_app( 'rest-only', false, true );
		$this->insert_app( 'hidden', false, false );

		$site_page = HostedApplicationService::get_apps( [ 'listed_on_repository' => true, 'limit' => 1, 'page' => 2 ] );
		$rest_page = HostedApplicationService::get_apps( [ 'public_in_rest' => true, 'limit' => 1, 'page' => 2 ] );

		$this->assertSame( 2, $site_page['pagination']['total'] );
		$this->assertSame( 2, $site_page['pagination']['total_pages'] );
		$this->assertSame( [ 'site-only' ], array_map( static fn ( $app ) => $app->get_slug(), $site_page['items'] ) );

		$this->assertSame( 2, $rest_page['pagination']['total'] );
		$this->assertSame( 2, $rest_page['pagination']['total_pages'] );
		$this->assertSame( [ 'rest-only' ], array_map( static fn ( $app ) => $app->get_slug(), $rest_page['items'] ) );
	}

	public function test_unfiltered_queries_keep_apps_available_to_other_surfaces() : void {
		$this->insert_app( 'hidden', false, false );

		$result = HostedApplicationService::get_apps();

		$this->assertSame( [ 'hidden' ], array_map( static fn ( $app ) => $app->get_slug(), $result['items'] ) );
		$this->assertFalse( $result['items'][0]->is_listed_on_repository() );
		$this->assertFalse( $result['items'][0]->is_public_in_rest() );
	}

	private function insert_app( string $slug, bool $listed_on_repository, bool $public_in_rest ) : void {
		$this->db->insert(
			TableName::APPS->table(),
			[
				'app_type'           => 'software',
				'name'               => ucfirst( $slug ),
				'slug'               => $slug,
				'status'             => 'active',
				'listed_on_repository' => (int) $listed_on_repository,
				'public_in_rest'       => (int) $public_in_rest,
			]
		);
	}

	private function reset_registry() : void {
		$registry = new ReflectionClass( HostedAppsRegistry::class );
		$registry->getProperty( 'instance' )->setValue( null, null );
	}
}
