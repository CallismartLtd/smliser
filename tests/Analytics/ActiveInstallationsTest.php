<?php
/**
 * Active-installations counting.
 *
 * A licensed app is measured by the distinct sites activated on its
 * in-force licenses; an app without licenses by the unique installations
 * that checked in (non-download events) over the window. These run against a
 * real (SQLite, in memory) ledger so the join and the COUNT(DISTINCT ...)
 * queries are exercised for real.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Analytics;

use Callismart\Background\Queue\JobQueue;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use Callismart\DBPrism\DBConfigDTO;
use Callismart\DBPrism\Migrations\AbstractMigration;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Analytics\AppsAnalytics;
use SmartLicenseServer\Analytics\RepositoryAnalytics;
use SmartLicenseServer\Core\DataStore;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Monetization\License;
use SmartLicenseServer\Monetization\LicenseActivation;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Schema\TableName;
use SmartLicenseServer\SettingsAPI\Settings;

require_once dirname( __DIR__, 2 ) . '/src/Utils/functions/database-functions.php';

final class ActiveInstallationsTest extends TestCase {

	private Database $db;

	private AppsAnalytics $apps;

	private RepositoryAnalytics $repo;

	protected function setUp() : void {
		if ( ! extension_loaded( 'sqlite3' ) ) {
			$this->markTestSkipped( 'Needs ext-sqlite3.' );
		}

		defined( 'APP_DEBUG' ) || define( 'APP_DEBUG', false );

		SchemaRegistry::instance()->set_prefix( 'installs_' );

		$this->db = new Database( new SqliteAdapter( new DBConfigDTO( [ 'driver' => 'sqlite', 'dbname' => ':memory:' ] ) ) );
		$this->create_tables( TableName::LICENSES, TableName::LICENSE_ACTIVATIONS, TableName::ANALYTICS_LOG );

		$data_store = new ReflectionClass( DataStore::class );
		$data_store->getProperty( 'DB' )->setValue( null, $this->db );

		// A stub, not Settings::instance(): that is a process-wide singleton and
		// building it here would hand a stub storage to every later test. The
		// figures under test never read settings.
		$this->apps = new AppsAnalytics( $this->db, $this->createStub( JobQueue::class ) );
		$this->repo = new RepositoryAnalytics( $this->createStub( Settings::class ), $this->createStub( JobQueue::class ) );

		$this->seed();
	}

	/**
	 * A licensed app counts the distinct sites on its in-force licenses.
	 *
	 * software/acme has seven licenses; only the active, lifetime and
	 * date-derived active/lifetime ones are in force. Their activations cover
	 * site1, site2, site3 and site6 (site1 is activated on three of them but
	 * counts once). The sites on the expired (site4), suspended (site5) and
	 * date-derived expired (site7) licenses do not count.
	 */
	public function test_licensed_app_counts_distinct_sites_on_in_force_licenses() : void {
		$this->assertSame(
			[ 'software/acme' => 4 ],
			LicenseActivation::count_sites_by_app( [ 'software/acme' ] )
		);

		$this->assertSame( 4, $this->apps->get_estimated_active_installations( $this->app( 'software', 'acme' ) ) );
	}

	/**
	 * An app without licenses counts the unique installations that checked in.
	 *
	 * wpplugin/free-tool has no license. Of its five log rows, the repeated
	 * fingerprint (fp1), the download (fp3) and the row outside the 30-day
	 * window (fp4) do not count: two unique check-ins remain.
	 */
	public function test_unlicensed_app_counts_unique_checkins_excluding_downloads() : void {
		$this->assertSame( 2, $this->apps->get_estimated_active_installations( $this->app( 'wpplugin', 'free-tool' ) ) );
	}

	/**
	 * The check-in window is honoured for unlicensed apps.
	 *
	 * Widening the window to 90 days brings back the row seeded 60 days ago
	 * (fp4), so free-tool counts three. A licensed app is unaffected by the
	 * window.
	 */
	public function test_checkin_window_applies_to_unlicensed_apps_only() : void {
		$free_tool = $this->app( 'wpplugin', 'free-tool' );

		$this->assertSame( 3, $this->apps->get_estimated_active_installations( $free_tool, 90 ) );
		$this->assertSame( 4, $this->apps->get_estimated_active_installations( $this->app( 'software', 'acme' ), 90 ) );
	}

	/**
	 * A licensed app's own check-ins never add to its figure.
	 *
	 * software/acme also has a release check-in row, but because it holds
	 * licenses its figure stays at its activated-site count.
	 */
	public function test_licensed_app_ignores_its_checkins() : void {
		$this->assertSame( 4, $this->apps->get_estimated_active_installations( $this->app( 'software', 'acme' ) ) );
	}

	/**
	 * A licensed app with no in-force activation counts zero, check-ins aside.
	 *
	 * software/no-live-sites holds only an expired license, so it has no
	 * active installations even though a check-in row exists for it.
	 */
	public function test_licensed_app_without_in_force_activations_counts_zero() : void {
		$this->assertSame( 0, $this->apps->get_estimated_active_installations( $this->app( 'software', 'no-live-sites' ) ) );
	}

	/**
	 * The repository total is the per-app figures summed, and the per-type
	 * figures add up to it.
	 */
	public function test_repository_total_and_per_type_sum_consistently() : void {
		$total    = $this->repo->get_active_installations( 30 );
		$software = $this->repo->get_active_installations( 30, 'software' );
		$wpplugin = $this->repo->get_active_installations( 30, 'wpplugin' );
		$wptheme  = $this->repo->get_active_installations( 30, 'wptheme' );

		// software/acme (4 sites) + wpplugin/free-tool (2 check-ins) + wptheme/another (1 check-in).
		// software/no-live-sites (licensed, no live site) contributes nothing.
		$this->assertSame( 7, $total );
		$this->assertSame( 4, $software );
		$this->assertSame( 2, $wpplugin );
		$this->assertSame( 1, $wptheme );
		$this->assertSame( $total, $software + $wpplugin + $wptheme );
	}

	/**
	 * The license helpers answer for the seeded apps.
	 */
	public function test_license_app_prop_helpers() : void {
		$this->assertTrue( License::has_licenses_for_app( 'software/acme' ) );
		$this->assertTrue( License::has_licenses_for_app( 'software/no-live-sites' ) );
		$this->assertFalse( License::has_licenses_for_app( 'wpplugin/free-tool' ) );

		$licensed = License::licensed_app_props();

		$this->assertContains( 'software/acme', $licensed );
		$this->assertContains( 'software/no-live-sites', $licensed );
		$this->assertNotContains( 'wpplugin/free-tool', $licensed );
	}

	/**
	 * The fixtures every test shares.
	 */
	private function seed() : void {
		$now     = gmdate( 'Y-m-d H:i:s' );
		$past    = gmdate( 'Y-m-d H:i:s', strtotime( '-10 days' ) );
		$future  = gmdate( 'Y-m-d H:i:s', strtotime( '+10 days' ) );
		$expired = gmdate( 'Y-m-d H:i:s', strtotime( '-1 day' ) );
		$old     = gmdate( 'Y-m-d H:i:s', strtotime( '-60 days' ) );

		// software/acme licenses: in force (1, 2, 5, 6) and not (3, 4, 7).
		$this->insert_license( 1, 'software/acme', 'active', $past, $future );
		$this->insert_license( 2, 'software/acme', 'lifetime', $past, null );
		$this->insert_license( 3, 'software/acme', 'expired', $past, $expired );
		$this->insert_license( 4, 'software/acme', 'suspended', $past, $future );
		$this->insert_license( 5, 'software/acme', '', $past, $future );  // derived: active.
		$this->insert_license( 6, 'software/acme', '', $past, null );     // derived: lifetime.
		$this->insert_license( 7, 'software/acme', '', $past, $expired ); // derived: expired.

		// software/no-live-sites: an expired license only.
		$this->insert_license( 8, 'software/no-live-sites', 'expired', $past, $expired );

		// Activations. site1 is on three in-force licenses but counts once.
		$this->insert_activation( 1, 1, 'site1.com' );
		$this->insert_activation( 2, 1, 'site2.com' );
		$this->insert_activation( 3, 2, 'site1.com' );
		$this->insert_activation( 4, 2, 'site3.com' );
		$this->insert_activation( 5, 3, 'site4.com' ); // expired license.
		$this->insert_activation( 6, 4, 'site5.com' ); // suspended license.
		$this->insert_activation( 7, 5, 'site6.com' ); // derived-active license.
		$this->insert_activation( 8, 6, 'site1.com' ); // derived-lifetime license.
		$this->insert_activation( 9, 7, 'site7.com' ); // derived-expired license.
		$this->insert_activation( 10, 8, 'site8.com' ); // expired license.

		// wpplugin/free-tool: no license, check-ins only.
		$this->insert_access( 'wpplugin', 'free-tool', 'fp1', 'wpplugin_release', $now );
		$this->insert_access( 'wpplugin', 'free-tool', 'fp1', 'wpplugin_release', $now ); // repeat.
		$this->insert_access( 'wpplugin', 'free-tool', 'fp2', 'wpplugin_info', $now );
		$this->insert_access( 'wpplugin', 'free-tool', 'fp3', 'download', $now );         // excluded.
		$this->insert_access( 'wpplugin', 'free-tool', 'fp4', 'wpplugin_release', $old ); // outside 30 days.

		// wptheme/another: no license, one check-in.
		$this->insert_access( 'wptheme', 'another', 'fp5', 'wptheme_release', $now );

		// Licensed apps also have check-in rows; they are ignored for them.
		$this->insert_access( 'software', 'acme', 'fpX', 'software_release', $now );
		$this->insert_access( 'software', 'no-live-sites', 'fp9', 'software_release', $now );
	}

	private function insert_license( int $id, string $app_prop, string $status, ?string $start, ?string $end ) : void {
		$now = gmdate( 'Y-m-d H:i:s' );

		$this->db->insert( TableName::LICENSES->table(), [
			'id'          => $id,
			'license_key' => 'KEY-' . $id,
			'service_id'  => 'svc-' . $id,
			'app_prop'    => $app_prop,
			'status'      => $status,
			'start_date'  => $start,
			'end_date'    => $end,
			'created_at'  => $now,
			'updated_at'  => $now,
		] );
	}

	private function insert_activation( int $id, int $license_id, string $host ) : void {
		$this->db->insert( TableName::LICENSE_ACTIVATIONS->table(), [
			'id'          => $id,
			'license_id'  => $license_id,
			'host'        => $host,
			'origin'      => 'https://' . $host,
			'secret_hash' => 'hash-' . $id,
			'activated_at' => gmdate( 'Y-m-d H:i:s' ),
		] );
	}

	private function insert_access( string $type, string $slug, string $fingerprint, string $event, string $created_at ) : void {
		$this->db->insert( TableName::ANALYTICS_LOG->table(), [
			'app_type'    => $type,
			'app_slug'    => $slug,
			'event_type'  => $event,
			'fingerprint' => $fingerprint,
			'created_at'  => $created_at,
		] );
	}

	private function app( string $type, string $slug ) : AbstractHostedApp {
		$app = $this->createStub( AbstractHostedApp::class );
		$app->method( 'get_type' )->willReturn( $type );
		$app->method( 'get_slug' )->willReturn( $slug );

		return $app;
	}

	/**
	 * Create tables from their registered schemas.
	 */
	private function create_tables( TableName ...$names ) : void {
		$migration = new class( $this->db ) extends AbstractMigration {
			/** @var list<\Callismart\DBPrism\Utils\Table> */
			public array $tables = [];

			public static function get_description() : string {
				return 'Test tables';
			}

			public function up() : void {
				foreach ( $this->tables as $table ) {
					$this->table( $table->get_name() )->create( static function ( $create ) use ( $table ) : void {
						$create->add_columns( $table->get_columns() )->add_constraints( $table->get_constraints() );
					} );
				}
			}
		};

		foreach ( $names as $name ) {
			$migration->tables[] = SchemaRegistry::instance()->get_table( $name );
		}

		$migration->up();
	}
}
