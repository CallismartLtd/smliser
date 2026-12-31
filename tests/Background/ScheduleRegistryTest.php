<?php
/**
 * Schedule registry tests.
 *
 * @package SmartLicenseServer\Tests\Background
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Background;

use Callismart\Background\Schedule\Scheduler;
use Callismart\Background\Schedule\State\CallbackScheduleStateStore;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Background\Schedule\ScheduleRegistry;

final class ScheduleRegistryTest extends TestCase {

	public function test_registers_tasks_collected_for_the_scheduler() : void {
		$state = [];
		$store = new CallbackScheduleStateStore(
			static function () use ( &$state ) : array {
				return $state;
			},
			static function ( array $value ) use ( &$state ) : void {
				$state = $value;
			}
		);
		$scheduler  = new Scheduler( $store );
		$registry   = new ScheduleRegistry();
		$ran        = false;

		$registry->add(
			static function ( Scheduler $scheduler ) use ( &$ran ) : void {
				$ran = true;
				$scheduler->call( 'extension_task', static function () : void {} )->daily_at( '03:00' );
			}
		);

		$registry->register( $scheduler );
		$scheduler->synchronize_state();

		$this->assertTrue( $ran );
		$this->assertTrue( $scheduler->has_task( 'extension_task' ) );
		$this->assertArrayHasKey( 'extension_task', $state );
	}

	public function test_failing_registrar_does_not_stop_other_schedules() : void {
		$scheduler = new Scheduler(
			new CallbackScheduleStateStore(
				static fn () : array => [],
				static function ( array $state ) : void {}
			)
		);
		$registry  = new ScheduleRegistry();

		$registry->add( static function () : void {
			throw new \RuntimeException( 'broken schedule' );
		} );
		$registry->add(
			static function ( Scheduler $scheduler ) : void {
				$scheduler->call( 'still_registered', static function () : void {} )->daily_at( '04:00' );
			}
		);

		$registry->register( $scheduler );

		$this->assertTrue( $scheduler->has_task( 'still_registered' ) );
		$this->assertSame( 2, $registry->count() );

		$registry->clear();
		$this->assertSame( 0, $registry->count() );
	}
}
