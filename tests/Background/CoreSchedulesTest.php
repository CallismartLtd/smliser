<?php
/**
 * The core scheduled tasks register on the background library's scheduler.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Background;

use Callismart\Background\Schedule\Scheduler;
use Callismart\Background\Schedule\State\InMemoryScheduleStateStore;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmartLicenseServer\Background\Schedule\CoreSchedules;

final class CoreSchedulesTest extends TestCase {

	public function test_every_core_task_is_registered_with_a_schedule() : void {
		// The task callbacks are never run here, so the dependencies are not needed.
		$core      = ( new ReflectionClass( CoreSchedules::class ) )->newInstanceWithoutConstructor();
		$state     = new InMemoryScheduleStateStore( [ 'removed_task' => [ 'last_ran_at' => '2026-01-01 00:00:00' ] ] );
		$scheduler = new Scheduler( $state );

		$core->register( $scheduler );
		$scheduler->synchronize_state();

		$expected = [
			'prune_analytics_logs',
			'prune_license_activity_logs',
			'expired_licenses_job',
			'notify_expiring_licenses_7d',
			'notify_expiring_licenses_3d',
			'prune_license_meta',
			'clean_expired_tokens',
			'clean_trashed_apps',
			'expire_app_transfers',
			'clean_purchase_receipts',
			'release_stale_running_jobs',
			'update_check',
			'module_update_check',
			'purge_completed_jobs',
			'purge_failed_jobs',
		];

		$this->assertSame( $expected, array_keys( $scheduler->get_tasks() ) );

		foreach ( $scheduler->get_tasks() as $id => $task ) {
			$this->assertTrue( $task->has_schedule(), $id . ' has no schedule.' );
			$this->assertNotSame( '', $task->get_label(), $id . ' has no label.' );
		}

		$this->assertSame( 'Weekly on Sunday at 03:00', $scheduler->get_task( 'prune_analytics_logs' )->get_schedule_description() );
		$this->assertSame( 'Every 15 minutes', $scheduler->get_task( 'release_stale_running_jobs' )->get_schedule_description() );
		$this->assertSame( $expected, array_keys( $state->load() ) );
	}
}
