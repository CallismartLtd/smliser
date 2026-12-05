<?php
/**
 * An optional dependency the container cannot resolve gets its default.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Core;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Core\Container\Container;
use SmartLicenseServer\HostedApps\AppActivityLog;

interface UnboundDependency {}

final class NeedsOptionalDependency {
	public function __construct( public ?UnboundDependency $dependency = null ) {}
}

final class ContainerOptionalDependencyTest extends TestCase {

	public function test_an_unbound_optional_interface_gets_its_null_default() : void {
		$object = ( new Container() )->get( NeedsOptionalDependency::class );

		$this->assertNull( $object->dependency );
	}

	public function test_the_app_activity_log_can_be_autowired() : void {
		$this->assertInstanceOf( AppActivityLog::class, ( new Container() )->get( AppActivityLog::class ) );
	}
}
