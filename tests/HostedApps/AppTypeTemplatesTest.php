<?php
/**
 * Custom hosted app types can register their own admin templates.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\HostedApps;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\FileSystem\SoftwareRepository;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\Software;

final class AppTypeTemplatesTest extends TestCase {

	private HostedAppsRegistry $registry;

	/** @var list<string> */
	private array $types = [];

	protected function setUp() : void {
		$this->registry = HostedAppsRegistry::instance( new Container() );
	}

	protected function tearDown() : void {
		foreach ( $this->types as $type ) {
			$this->registry->remove( $type );
		}
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private function register( string $type, array $extra = [] ) : void {
		$this->types[] = $type;
		$this->registry->register( $type, [ 'class' => Software::class, 'directory_class' => SoftwareRepository::class ] + $extra );
	}

	public function test_a_registered_template_is_returned() : void {
		$edit = __FILE__;

		$this->register( 'test-templated', [ 'templates' => [ 'edit' => $edit ] ] );

		$this->assertSame( $edit, $this->registry->get_app_type_template( 'test-templated', 'edit' ) );
		$this->assertNull( $this->registry->get_app_type_template( 'test-templated', 'view' ) );
	}

	public function test_no_template_without_registration() : void {
		$this->register( 'test-plain' );

		$this->assertNull( $this->registry->get_app_type_template( 'test-plain', 'edit' ) );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_templates() : array {
		return [
			'not an array'   => [ 'edit.php' ],
			'unknown page'   => [ [ 'settings' => __FILE__ ] ],
			'missing file'   => [ [ 'edit' => '/nonexistent/edit.php' ] ],
			'not a PHP file' => [ [ 'edit' => dirname( __DIR__, 2 ) . '/composer.json' ] ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_templates' )]
	public function test_invalid_templates_are_refused( mixed $templates ) : void {
		$this->expectException( InvalidArgumentException::class );

		$this->registry->register( 'test-invalid', [ 'class' => Software::class, 'directory_class' => SoftwareRepository::class, 'templates' => $templates ] );
	}
}
