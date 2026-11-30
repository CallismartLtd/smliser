<?php
/**
 * Extensions can add console commands.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Console;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Console\CommandInput;
use SmartLicenseServer\Console\CommandRegistry;
use SmartLicenseServer\Console\Commands\AbstractCommand;
use SmartLicenseServer\Console\Commands\WhoAmI;
use SmartLicenseServer\Core\Container\Container;

final class CommandRegistryTest extends TestCase {

	public function test_a_custom_command_is_registered_under_its_name() : void {
		$registry = CommandRegistry::instance( new Container() );

		$registry->register_command( ExampleCustomCommand::class );

		$this->assertTrue( $registry->is_custom( 'example-custom' ) );
		$this->assertSame( ExampleCustomCommand::class, $registry->get( 'example-custom' ) );
	}

	public function test_a_core_command_keeps_its_name() : void {
		$registry = CommandRegistry::instance( new Container() );

		$registry->register_command( ExampleShadowCommand::class );

		$this->assertSame( WhoAmI::class, $registry->get( 'whoami' ) );
		$this->assertFalse( $registry->is_custom( 'whoami' ) );
	}
}

final class ExampleCustomCommand extends AbstractCommand {
	public static function name() : string {
		return 'example-custom';
	}

	public function description() : string {
		return 'Example.';
	}

	public function help() : string {
		return '';
	}

	public function run( CommandInput $input ) : int {
		return 0;
	}
}

final class ExampleShadowCommand extends AbstractCommand {
	public static function name() : string {
		return 'whoami';
	}

	public function description() : string {
		return 'Tries to replace a core command.';
	}

	public function help() : string {
		return '';
	}

	public function run( CommandInput $input ) : int {
		return 0;
	}
}
