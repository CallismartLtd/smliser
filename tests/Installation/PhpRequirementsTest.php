<?php
/**
 * PHP requirements tests.
 *
 * The required extension list matches composer.json (which the build uses
 * for setup.php and the release manifest), database extensions follow the
 * adapter the application would really use, and the installer reports
 * only the database that matters.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Installation;

use Callismart\DBPrism\Adapters\MysqliAdapter;
use Callismart\DBPrism\Adapters\PdoAdapter;
use Callismart\DBPrism\Adapters\PostgresAdapter;
use Callismart\DBPrism\Adapters\SqliteAdapter;
use Callismart\DBPrism\Database;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\Environments\Application\Installation\AppInstaller;
use SmartLicenseServer\Core\PhpRequirements;
use SmartLicenseServer\Schema\DatabaseAdapterRegistry;

final class PhpRequirementsTest extends TestCase {

	public static function setUpBeforeClass() : void {
		// AppInstaller's property defaults name these paths; nothing is written to them.
		$root = sys_get_temp_dir() . '/smliser-requirements-test/';

		foreach ( [ 'SMLISER_ROOT' => $root, 'SMLISER_RUNTIME_DIR' => $root, 'SMLISER_STORAGE_DIR' => $root . 'storage/' ] as $name => $value ) {
			defined( $name ) || define( $name, $value );
		}

		foreach ( [ 'CACHE', 'LOGS', 'PRIVATE', 'REPO', 'SOFTWARE_REPO', 'TMP', 'UPLOADS', 'WP_PLUGINS_REPO', 'WP_THEMES_REPO' ] as $dir ) {
			defined( "SMLISER_{$dir}_DIR" ) || define( "SMLISER_{$dir}_DIR", $root . strtolower( $dir ) . '/' );
		}
	}

	public function test_required_list_matches_composer_json() : void {
		$composer = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		$declared = [];

		foreach ( array_keys( $composer['require'] ) as $package ) {
			if ( str_starts_with( $package, 'ext-' ) ) {
				$declared[] = substr( $package, 4 );
			}
		}

		sort( $declared );
		$required = PhpRequirements::REQUIRED;
		sort( $required );

		$this->assertSame( $required, $declared );
	}

	public function test_sodium_is_required() : void {
		$this->assertContains( 'sodium', PhpRequirements::REQUIRED );
	}

	public function test_every_extension_says_what_it_is_for() : void {
		foreach ( PhpRequirements::REQUIRED as $extension ) {
			$this->assertNotSame( '', PhpRequirements::required_purpose( $extension ), $extension );
		}

		foreach ( array_keys( PhpRequirements::RECOMMENDED ) as $extension ) {
			$this->assertNotSame( '', PhpRequirements::recommended_purpose( $extension ), $extension );
		}
	}

	public function test_database_extensions_follow_the_adapter() : void {
		$this->assertSame( [ 'mysqli' ], PhpRequirements::database_extensions( MysqliAdapter::class, 'mysql' ) );
		$this->assertSame( [ 'sqlite3' ], PhpRequirements::database_extensions( SqliteAdapter::class, 'sqlite' ) );
		// PostgresAdapter extends PdoAdapter: it must not fall into the generic PDO branch.
		$this->assertSame( [ 'pdo', 'pdo_pgsql' ], PhpRequirements::database_extensions( PostgresAdapter::class, 'pgsql' ) );
		$this->assertSame( [ 'pdo', 'pdo_mysql' ], PhpRequirements::database_extensions( PdoAdapter::class, 'mysql' ) );
		$this->assertSame( [ 'pdo', 'pdo_sqlite' ], PhpRequirements::database_extensions( PdoAdapter::class, 'sqlite' ) );
		$this->assertNull( PhpRequirements::database_extensions( \stdClass::class, 'mysql' ) );
	}

	public function test_missing_uses_the_given_check() : void {
		$requirements = new PhpRequirements( static fn( string $extension ) : bool => 'zip' === $extension );

		$this->assertSame( [ 'sodium' ], $requirements->missing( [ 'zip', 'sodium' ] ) );
	}

	/*
	|-----------------------------
	| Installer report (database)
	|-----------------------------
	*/

	/**
	 * Run verify_environment_sanity() with a configured driver, or none.
	 *
	 * @return array{passed: bool, errors: array<string, string>, warnings: array<string, string>, recommendations: array<string, string>, ok: array<string, string>}
	 */
	private function sanity( string $configured ) : array {
		$installer = ( new \ReflectionClass( TestInstaller::class ) )->newInstanceWithoutConstructor();
		$installer->driver = $configured;

		$db = $this->createStub( Database::class );
		$db->method( 'has_null_adapter' )->willReturn( true );

		( new \ReflectionProperty( AppInstaller::class, 'db' ) )->setValue( $installer, $db );
		( new \ReflectionProperty( AppInstaller::class, 'adapters' ) )->setValue( $installer, DatabaseAdapterRegistry::instance( new Container() ) );

		$ok      = [];
		$results = $installer->verify_environment_sanity(
			static function ( string $check, string $status, string $message ) use ( &$ok ) : void {
				if ( 'OK' === $status ) {
					$ok[ $check ] = $message;
				}
			}
		);

		return $results + [ 'ok' => $ok ];
	}

	/**
	 * Every database row of a report, from any severity.
	 *
	 * @return array<string, string>
	 */
	private function database_rows( array $results ) : array {
		$rows = array_merge( $results['ok'], $results['errors'], $results['warnings'], $results['recommendations'] );

		return array_filter( $rows, static fn( string $check ) : bool => str_starts_with( $check, 'Database' ), ARRAY_FILTER_USE_KEY );
	}

	public function test_configured_database_is_the_only_one_reported() : void {
		foreach ( [ 'mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL', 'sqlite' => 'SQLite' ] as $driver => $label ) {
			$rows = $this->database_rows( $this->sanity( $driver ) );

			$this->assertSame( [ "Database Driver ({$label})" ], array_keys( $rows ), $driver );

			$others = array_diff( [ 'MySQL', 'PostgreSQL', 'SQLite' ], [ strtok( $label, ' ' ) ] );

			foreach ( $others as $other ) {
				$this->assertStringNotContainsString( $other, implode( ' ', $rows ), "{$driver} report mentions {$other}" );
			}
		}
	}

	public function test_configured_database_names_its_real_extension() : void {
		$this->assertStringContainsString( 'mysqli', implode( ' ', $this->database_rows( $this->sanity( 'mysql' ) ) ) );
		$this->assertStringContainsString( 'pdo_pgsql', implode( ' ', $this->database_rows( $this->sanity( 'pgsql' ) ) ) );
		$this->assertStringContainsString( 'sqlite3', implode( ' ', $this->database_rows( $this->sanity( 'sqlite' ) ) ) );
	}

	public function test_without_configuration_every_database_is_reported_once() : void {
		$rows = $this->database_rows( $this->sanity( '' ) );

		$this->assertSame( [ 'Database Drivers' ], array_keys( $rows ) );
		$this->assertStringContainsString( 'MySQL / MariaDB', $rows['Database Drivers'] );
	}

	public function test_missing_database_extension_blocks_installation() : void {
		if ( extension_loaded( 'pdo_pgsql' ) ) {
			// Loaded here: prove the opposite instead, that a usable configured database passes.
			$results = $this->sanity( 'pgsql' );
			$this->assertArrayNotHasKey( 'Database Driver (PostgreSQL)', $results['errors'] );
			return;
		}

		$results = $this->sanity( 'pgsql' );

		$this->assertFalse( $results['passed'] );
		$this->assertArrayHasKey( 'Database Driver (PostgreSQL)', $results['errors'] );
	}
}

/**
 * AppInstaller with a fixed configured driver instead of one read from .env.
 */
class TestInstaller extends AppInstaller {
	public string $driver = '';

	protected function configured_driver() : string {
		return $this->driver;
	}
}
