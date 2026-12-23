<?php

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Admin;

use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SmartLicenseServer\Admin\ActionHandlers\ReviewModeration;
use SmartLicenseServer\Contracts\URLManagerInterface;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\Reviews\AppReview;
use SmartLicenseServer\HostedApps\Reviews\AppReviewService;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\Security\Context\Guard;
use SmartLicenseServer\SettingsAPI\Providers\SettingsStorageInterface;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Utils\Format;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/functions.php';
require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';

final class ReviewsAdminTest extends TestCase {

	private Database $db;

	private AppReviewService $service;

	/**
	 * Templates call $this->slot(); direct requires use this test object as $this.
	 *
	 * @param array<string, mixed> $context
	 */
	public function slot( string $name, array $context = [] ) : void {}

	public static function setUpBeforeClass() : void {
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/html-functions.php';
		require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/formating-functions.php';
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
	}

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		SchemaRegistry::instance()->set_prefix( 'reviews_admin_' );
		$this->reset_registry();

		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->db->exec( 'CREATE TABLE ' . TableName::APPS->table() . ' (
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
		)' );
		$this->db->exec( 'CREATE TABLE ' . TableName::APP_META->table() . ' (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			app_id INTEGER NOT NULL,
			meta_key TEXT NOT NULL,
			meta_value TEXT
		)' );
		$this->db->exec( 'CREATE TABLE ' . TableName::APP_REVIEWS->table() . ' (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			app_type TEXT NOT NULL,
			app_id INTEGER NOT NULL,
			user_id INTEGER,
			author_name TEXT NOT NULL,
			author_email_hash TEXT,
			rating INTEGER NOT NULL,
			title TEXT DEFAULT "",
			content TEXT,
			status TEXT NOT NULL DEFAULT "approved",
			owner_reply TEXT,
			owner_reply_at TEXT,
			created_at TEXT NOT NULL,
			updated_at TEXT
		)' );

		$data_store = new ReflectionClass( DataStore::class );
		$data_store->getProperty( 'DB' )->setValue( null, $this->db );
		$data_store->getProperty( 'cache' )->setValue( null, new Cache( new RuntimeCacheAdapter(), prefix: 'reviews-admin' ) );
		HostedAppsRegistry::instance( new Container() );

		$storage  = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		$settings = ( new ReflectionClass( Settings::class ) )->newInstanceWithoutConstructor();
		( new ReflectionClass( Settings::class ) )->getProperty( 'adapter' )->setValue( $settings, $storage );
		$this->service = new AppReviewService( $settings );
	}

	protected function tearDown() : void {
		$this->reset_registry();
	}

	private function reset_registry() : void {
		$registry = new ReflectionClass( HostedAppsRegistry::class );
		$registry->getProperty( 'instance' )->setValue( null, null );
	}

	private function insert_app( int $id, string $type, string $name ) : void {
		$this->db->insert(
			TableName::APPS->table(),
			[
				'id'       => $id,
				'app_type' => $type,
				'name'     => $name,
				'slug'     => strtolower( str_replace( ' ', '-', $name ) ),
				'status'   => 'active',
			]
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return int The stored review ID.
	 */
	private function insert_review( array $overrides = [] ) : int {
		$row = array_merge(
			[
				'app_type'          => 'software',
				'app_id'            => 1,
				'user_id'           => null,
				'author_name'       => 'Alice',
				'author_email_hash' => str_repeat( 'a', 64 ),
				'rating'            => 5,
				'title'             => 'Great',
				'content'           => 'Works well',
				'status'            => AppReview::STATUS_APPROVED,
				'owner_reply'       => '',
				'owner_reply_at'    => null,
				'created_at'        => '2026-01-01 10:00:00',
				'updated_at'        => null,
			],
			$overrides
		);

		return (int) $this->db->insert( TableName::APP_REVIEWS->table(), $row );
	}

	public function test_admin_filters_normalize_query_parameters() : void {
		$filters = AppReviewService::admin_filters(
			[
				'status'   => 'pending',
				'app_type' => '  WPP LUGIN',
				'search'   => '  hello  ',
				'limit'    => '50',
				'paged'    => '3',
			]
		);

		$this->assertSame(
			[
				'status'   => 'pending',
				'app_type' => '',
				'search'   => 'hello',
				'limit'    => 50,
				'page'     => 3,
			],
			$filters
		);

		$bad = AppReviewService::admin_filters(
			[
				'status'   => 'deleted',
				'app_type' => 'wpplugin',
				'limit'    => '7',
				'paged'    => '-2',
			]
		);

		$this->assertSame( '', $bad['status'], 'unknown statuses are dropped' );
		$this->assertSame( 'wpplugin', $bad['app_type'] );
		$this->assertSame( 20, $bad['limit'], 'only offered page sizes' );
		$this->assertSame( 1, $bad['page'] );
	}

	public function test_admin_query_filters_counts_and_pairs_apps() : void {
		$this->insert_app( 1, 'wpplugin', 'Alpha Plugin' );
		$this->insert_app( 2, 'software', 'Beta App' );

		$this->insert_review(
			[
				'app_type'    => 'wpplugin',
				'app_id'      => 1,
				'author_name' => 'Alice',
				'rating'      => 5,
				'title'       => 'Great plugin',
				'content'     => 'Works well',
				'status'      => AppReview::STATUS_APPROVED,
				'created_at'  => '2026-01-01 10:00:00',
			]
		);
		$this->insert_review(
			[
				'app_type'          => 'wpplugin',
				'app_id'            => 1,
				'author_email_hash' => str_repeat( 'b', 64 ),
				'author_name'       => 'Bob',
				'rating'            => 2,
				'title'             => 'Needs work',
				'content'           => 'It is broken',
				'status'            => AppReview::STATUS_PENDING,
				'created_at'        => '2026-01-02 10:00:00',
			]
		);
		$this->insert_review(
			[
				'app_type'          => 'software',
				'app_id'            => 2,
				'author_email_hash' => str_repeat( 'c', 64 ),
				'author_name'       => 'Carol',
				'rating'            => 1,
				'title'             => 'Bad',
				'content'           => 'Not for me',
				'status'            => AppReview::STATUS_REJECTED,
				'created_at'        => '2026-01-03 10:00:00',
			]
		);
		$this->insert_review(
			[
				'app_type'          => 'software',
				'app_id'            => 99,
				'author_email_hash' => str_repeat( 'd', 64 ),
				'author_name'       => 'Dave',
				'rating'            => 4,
				'title'             => 'Orphan',
				'content'           => 'Its app is gone',
				'status'            => AppReview::STATUS_APPROVED,
				'created_at'        => '2026-01-04 10:00:00',
			]
		);

		$result = $this->service->admin_query( [] );

		$this->assertSame( 4, $result['pagination']['total'] );
		$this->assertSame( [ 'all' => 4, 'approved' => 2, 'pending' => 1, 'rejected' => 1 ], $result['statuses'] );
		$this->assertSame( [ 'software', 'wpplugin' ], $result['app_types'] );
		$this->assertSame( [ 'Dave', 'Carol', 'Bob', 'Alice' ], array_map( static fn ( array $item ) : string => $item['review']->author_name, $result['items'] ) );

		$by_author = [];

		foreach ( $result['items'] as $item ) {
			$by_author[ $item['review']->author_name ] = $item;
		}

		$registry = HostedAppsRegistry::instance();
		$this->assertSame( 'Alpha Plugin', $by_author['Alice']['app_name'] );
		$this->assertSame( $registry->get_app_type_label( 'wpplugin' ), $by_author['Alice']['app_type_label'] );
		$this->assertFalse( $by_author['Alice']['app_missing'] );
		$this->assertTrue( $by_author['Dave']['app_missing'] );
		$this->assertSame( '', $by_author['Dave']['app_name'] );
		$this->assertSame( $registry->get_app_type_label( 'software' ), $by_author['Dave']['app_type_label'] );

		$pending = $this->service->admin_query( [ 'status' => 'pending' ] );
		$this->assertSame( 1, $pending['pagination']['total'] );
		$this->assertSame( 'Bob', $pending['items'][0]['review']->author_name );
		$this->assertSame( 4, $pending['statuses']['all'], 'status counts ignore the status filter' );
		$this->assertSame( 2, $pending['statuses']['approved'] );

		$software = $this->service->admin_query( [ 'app_type' => 'software' ] );
		$this->assertSame( 2, $software['pagination']['total'] );
		$this->assertSame( [ 'all' => 2, 'approved' => 1, 'pending' => 0, 'rejected' => 1 ], $software['statuses'], 'status counts follow the other filters' );

		foreach ( [ [ 'It is broken', 'Bob' ], [ 'works well', 'Alice' ], [ 'ORPHAN', 'Dave' ] ] as [ $term, $author ] ) {
			$found = $this->service->admin_query( [ 'search' => $term ] );
			$this->assertSame( 1, $found['pagination']['total'], $term );
			$this->assertSame( $author, $found['items'][0]['review']->author_name, $term );
		}

		$this->assertSame( 0, $this->service->admin_query( [ 'search' => '%' ] )['pagination']['total'], 'LIKE wildcards in the search are literal' );
	}

	public function test_admin_query_paginates_and_clamps_the_page() : void {
		$this->insert_app( 1, 'software', 'Alpha App' );

		for ( $i = 1; $i <= 12; $i++ ) {
			$this->insert_review(
				[
					'app_id'            => 1,
					'author_email_hash' => str_repeat( 'a', 63 ) . chr( 96 + $i ),
					'author_name'       => 'Author ' . $i,
					'title'             => 'Review ' . $i,
					'created_at'        => sprintf( '2026-01-%02d 10:00:00', $i ),
				]
			);
		}

		$first = $this->service->admin_query( [ 'limit' => 10 ] );
		$this->assertCount( 10, $first['items'] );
		$this->assertSame( [ 'page' => 1, 'limit' => 10, 'total' => 12, 'total_pages' => 2 ], $first['pagination'] );
		$this->assertSame( 'Author 12', $first['items'][0]['review']->author_name );
		$this->assertSame( 'Author 3', $first['items'][9]['review']->author_name );

		$second = $this->service->admin_query( [ 'limit' => 10, 'paged' => 2 ] );
		$this->assertSame( [ 'Author 2', 'Author 1' ], array_map( static fn ( array $item ) : string => $item['review']->author_name, $second['items'] ) );
		$this->assertSame( 2, $second['pagination']['page'] );

		$clamped = $this->service->admin_query( [ 'limit' => 10, 'paged' => 99 ] );
		$this->assertSame( 2, $clamped['pagination']['page'] );
		$this->assertCount( 2, $clamped['items'] );
	}

	public function test_moderating_and_deleting_a_review_refreshes_the_apps_rating_figures() : void {
		$this->insert_app( 10, 'software', 'Alpha App' );
		$this->insert_review(
			[
				'app_id'            => 10,
				'author_email_hash' => str_repeat( 'a', 64 ),
				'rating'            => 5,
				'status'            => AppReview::STATUS_APPROVED,
			]
		);
		$pending_id = $this->insert_review(
			[
				'app_id'            => 10,
				'author_email_hash' => str_repeat( 'b', 64 ),
				'rating'            => 1,
				'status'            => AppReview::STATUS_PENDING,
			]
		);

		$pending = $this->service->find( $pending_id );
		$this->assertNotNull( $pending );

		$saved = $this->service->set_status( $pending, AppReview::STATUS_APPROVED );
		$this->assertNotNull( $saved );

		$meta = $this->app_meta( 10 );
		$this->assertSame( [ '5' => 1, '4' => 0, '3' => 0, '2' => 0, '1' => 1 ], $meta[ AppReviewService::RATINGS_META_KEY ] );
		$this->assertSame( 2, (int) $meta[ AppReviewService::NUM_RATINGS_META_KEY ] );

		$this->assertTrue( $this->service->delete( $saved ) );

		$meta = $this->app_meta( 10 );
		$this->assertSame( [ '5' => 1, '4' => 0, '3' => 0, '2' => 0, '1' => 0 ], $meta[ AppReviewService::RATINGS_META_KEY ] );
		$this->assertSame( 1, (int) $meta[ AppReviewService::NUM_RATINGS_META_KEY ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function app_meta( int $app_id ) : array {
		$rows = $this->db->get_results(
			'SELECT meta_key, meta_value FROM ' . TableName::APP_META->table() . ' WHERE app_id = ?',
			[ $app_id ]
		) ?: [];
		$meta = [];

		foreach ( $rows as $row ) {
			$meta[ (string) $row['meta_key'] ] = Format::decode( $row['meta_value'] );
		}

		return $meta;
	}

	public function test_review_moderation_redirects_only_to_the_same_origin() : void {
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'url' )->willReturn( new URL( 'https://example.test/' ) );
		$adapter->method( 'admin_repo_url' )->willReturnCallback(
			static fn ( string $tab = '', array $query = [] ) : URL => ( new URL( 'https://example.test/admin/repository/' . $tab ) )->add_query_params( $query )
		);
		$urlmanager = new URLManager( $adapter );
		$moderation = new ReviewModeration( $this->service, $urlmanager, new Guard() );
		$review     = new AppReview( 5, 'software', 12, null, 'Alice', '', 5, 'Title', 'Body', AppReview::STATUS_PENDING );
		$method     = new ReflectionMethod( ReviewModeration::class, 'redirect_url' );

		$this->assertSame(
			'https://example.test/admin/reviews?status=pending&paged=2',
			$method->invoke( $moderation, $review, new Request( [ 'redirect' => 'https://example.test/admin/reviews?status=pending&paged=2' ] ) )
		);

		$fallback = ( new URL( 'https://example.test/admin/repository/view' ) )->add_query_params( [ 'app_id' => 12, 'type' => 'software' ] )->url();

		foreach ( [ 'https://evil.test/admin/reviews', '//evil.test/admin/reviews', 'javascript:alert(1)', '', [ 'https://example.test/admin/reviews' ] ] as $unsafe ) {
			$this->assertSame(
				$fallback,
				$method->invoke( $moderation, $review, new Request( [ 'redirect' => $unsafe ] ) ),
				is_string( $unsafe ) ? $unsafe : 'non-string'
			);
		}
	}

	#[RunInSeparateProcess]
	public function test_reviews_template_keeps_filters_and_renders_moderation_controls() : void {
		$this->prepare_templates();
		$adapter = $this->createStub( URLManagerInterface::class );
		$adapter->method( 'admin_repo_url' )->willReturnCallback(
			static fn ( string $tab = '', array $query = [] ) : URL => ( new URL( 'https://example.test/admin/repository/' . $tab ) )->add_query_params( $query )
		);
		$urlmanager = new URLManager( $adapter );
		$page_handler = new class {
			public function get_menu_args( Request $request ) : array {
				return [ 'breadcrumbs' => [ [] ], 'actions' => [] ];
			}
		};
		$request = new Request( [], [], 'GET', '/admin/reviews?status=pending&search=broken&limit=50&paged=2' );
		$filters = AppReviewService::admin_filters( (array) $request->query() );
		$review  = new AppReview( 7, 'wpplugin', 3, null, 'Bob', str_repeat( 'b', 64 ), 2, 'Needs work', 'It is broken', AppReview::STATUS_PENDING, '', null, new DateTimeImmutable( '2026-01-02 10:00:00', new DateTimeZone( 'UTC' ) ) );

		$result = [
			'items'      => [
				[
					'review'         => $review,
					'app_name'       => 'Alpha Plugin',
					'app_type_label' => 'WordPress Plugin',
					'app_missing'    => false,
				],
			],
			'pagination' => [ 'page' => 1, 'limit' => 50, 'total' => 1, 'total_pages' => 1 ],
			'statuses'   => [ 'all' => 4, 'approved' => 2, 'pending' => 1, 'rejected' => 1 ],
			'app_types'  => [ 'wpplugin' ],
		];
		$base_url     = new URL( 'https://example.test/admin/reviews' );
		$return_url   = 'https://example.test/admin/reviews?status=pending&search=broken&limit=50&paged=2';
		$can_moderate = true;
		$actions      = [
			'approve' => 'https://example.test/admin/json/review-approve',
			'reject'  => 'https://example.test/admin/json/review-reject',
			'delete'  => 'https://example.test/admin/json/review-delete',
		];
		$data = [];

		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/reviews/index.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="search" value="broken"', $html );
		$this->assertStringContainsString( '<option value="50" selected>', $html );
		$this->assertStringContainsString( 'input type="hidden" name="status" value="pending"', $html );
		$this->assertStringContainsString( 'Bob', $html );
		$this->assertStringContainsString( 'It is broken', $html );
		$this->assertStringContainsString( 'Alpha Plugin', $html );
		$this->assertStringContainsString( 'https://example.test/admin/repository/view?app_id=3&type=wpplugin', $html );
		$this->assertMatchesRegularExpression( '/class="smliser-filter-btn[^"]*"[^>]*aria-current="page"/', $html );
		$this->assertStringContainsString( 'name="redirect" value="https://example.test/admin/reviews?status=pending&amp;search=broken&amp;limit=50&amp;paged=2"', $html );
		$this->assertStringContainsString( 'action="https://example.test/admin/json/review-approve"', $html );
		$this->assertStringContainsString( 'action="https://example.test/admin/json/review-reject"', $html );
		$this->assertStringContainsString( 'action="https://example.test/admin/json/review-delete"', $html );

		$can_moderate = false;
		$html = '';

		ob_start();
		require dirname( __DIR__, 2 ) . '/templates/admin/contents/reviews/index.php';
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'review-approve', $html );
		$this->assertStringContainsString( 'Bob', $html );
	}

	private function prepare_templates() : void {
		defined( 'SMLISER_ROOT' ) || define( 'SMLISER_ROOT', dirname( __DIR__, 2 ) );
		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );
		$storage = $this->createStub( SettingsStorageInterface::class );
		$storage->method( 'get' )->willReturnCallback( static fn ( string $key, mixed $default = null ) => $default );
		Settings::instance( $storage );
		HostedAppsRegistry::instance( new Container() );
	}
}
