<?php
/**
 * SlotContract base class behavior.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Templates;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Templates\SlotContract;
use SmartLicenseServer\Templates\SlotContentInterface;

final class SlotContractTest extends TestCase {

	public function test_base_class_has_default_implementations() : void {
		$reflection = new \ReflectionClass( SlotContract::class );
		$this->assertTrue( $reflection->isAbstract() );

		$this->assertSame( '', SlotContract::name() );
		$this->assertSame( '', SlotContract::content_class() );
		$this->assertSame( '', SlotContract::context_class() );
	}

	public function test_subclass_overrides_name_and_types() : void {
		$this->assertSame( 'pages.example.test', TestSlotContract::name() );
		$this->assertSame( TestSlotContent::class, TestSlotContract::content_class() );
		$this->assertSame( '', TestSlotContract::context_class() );
	}

	public function test_subclass_is_slot_contract() : void {
		$this->assertTrue( is_a( TestSlotContract::class, SlotContract::class, true ) );
	}

	public function test_content_class_implements_slot_content_interface() : void {
		$this->assertTrue( is_a( TestSlotContent::class, SlotContentInterface::class, true ) );
	}
}

/**
 * A concrete slot contract for testing.
 */
final class TestSlotContract extends SlotContract {

	public static function name() : string {
		return 'pages.example.test';
	}

	public static function content_class() : string {
		return TestSlotContent::class;
	}
}

/**
 * A concrete slot content implementation for testing.
 */
final class TestSlotContent implements SlotContentInterface {

	public function render( array $context ) : string {
		return 'test-content';
	}
}
