<?php
/**
 * Core Schedules class file.
 * 
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Schedule
 */
declare( strict_types = 1 );
namespace SmartLicenseServer\Background\Schedule;

use SmartLicenseServer\Background\Jobs\Analytics\PruneAnalyticsLogsJob;
use SmartLicenseServer\Background\Jobs\Analytics\PruneLicenseActivityLogsJob;
use SmartLicenseServer\Background\Jobs\Apps\CleanTrashedAppsJob;
use SmartLicenseServer\Background\Jobs\Apps\ExpireAppTransfersJob;
use SmartLicenseServer\Background\Jobs\Licenses\ExpireLicensesJob;
use SmartLicenseServer\Background\Jobs\Licenses\NotifyExpiringLicensesJob;
use SmartLicenseServer\Background\Jobs\Licenses\PruneLicenseMetaJob;
use SmartLicenseServer\Background\Jobs\Monetization\CleanExpiredTokensJob;
use SmartLicenseServer\Background\Jobs\Purchases\CleanPurchaseReceiptsJob;
use SmartLicenseServer\Background\Jobs\Updates\ApplyUpdateJob;
use SmartLicenseServer\Background\Jobs\Updates\UpdateModulesJob;
use Callismart\Background\Schedule\Scheduler;
use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\JobQueue;
use SmartLicenseServer\Environments\Application\Update\UpdateService;
use SmartLicenseServer\SettingsAPI\Settings;

/**
 * Core background schedule.
 * 
 * Registers all core automated tasks.
 */
final class CoreSchedules {
	public function __construct(
		protected JobQueue $job_queue,
		protected Settings $settings,
		protected UpdateService $updates
	) {}

	/**
	 * Register the core scheduled tasks.
	 *
	 * Call once, before synchronize_state(), so state of tasks no longer
	 * registered is dropped and new tasks get their first run time.
	 *
	 * @param Scheduler $scheduler
	 * @return void
	 */
	public function register( Scheduler $scheduler ) : void {
		// Prune raw analytics log entries weekly.
		$scheduler->call(
			'prune_analytics_logs',
			[ $this, 'pruneAnalyticsJob' ]
		)
			->weekly_on( 'sunday', '03:00' )
			->label( PruneAnalyticsLogsJob::get_job_name() );

		// Prune license activity log entries nightly.
		$scheduler->call(
			'prune_license_activity_logs',
			[ $this, 'pruneLicenseActivityJob' ]
		)
			->daily_at( '02:00' )
			->label( PruneLicenseActivityLogsJob::get_job_name() );

		// Mark licenses past their end_date as expired and notify licensees.
		$scheduler->call(
			'expired_licenses_job',
			[ $this, 'markExpiredLicenses' ]
		)
			->daily_at( '00:30' )
			->label( smliser__( 'Expire Licenses' ) );

		// Send 7-day expiry reminder to licensees.
		$scheduler->call(
			'notify_expiring_licenses_7d',
			[ $this, 'sendExpiringLicense7Days' ]
		)
			->daily_at( '08:00' )
			->label( smliser__( 'License Expiry Reminder - 7 Days' ) );

		// Send 3-day expiry reminder to licensees.
		$scheduler->call(
			'notify_expiring_licenses_3d',
			[ $this, 'sendExpiringLicense3Days' ]
		)
			->daily_at( '08:00' )
			->label( smliser__( 'License Expiry Reminder - 3 Days' ) );

		// Prune orphaned license meta rows weekly.
		$scheduler->call(
			'prune_license_meta',
			[ $this, 'pruneOphanedLicenseMeta' ]
		)
			->weekly_on( 'sunday', '04:00' )
			->label( smliser__( 'Prune License Meta' ) );

		// Clean expired download tokens every 4 hours.
		$scheduler->call(
			'clean_expired_tokens',
			[ $this, 'pruneExpiredDownloadtoken' ]
		)
			->every_hours( 4 )
			->label( smliser__( 'Clean Expired Download Tokens' ) );

		// Permanently delete trashed apps older than 30 days - weekly.
		$scheduler->call(
			'clean_trashed_apps',
			[ $this, 'deleteTrashedApps' ]
		)
			->weekly_on( 'sunday', '05:00' )
			->label( smliser__( 'Clean Trashed Apps' ) );

		// Close app transfer offers nobody answered in time - hourly.
		$scheduler->call(
			'expire_app_transfers',
			[ $this, 'expireAppTransfers' ]
		)
			->every_hours( 1 )
			->label( smliser__( 'Expire App Transfers' ) );

		// Delete purchase receipts past their retention, and orphaned ones - daily.
		$scheduler->call(
			'clean_purchase_receipts',
			[ $this, 'cleanPurchaseReceipts' ]
		)
			->daily_at( '05:30' )
			->label( smliser__( 'Clean Purchase Receipts' ) );

		// Release stale running jobs every 15 minutes.
		$scheduler->call(
			'release_stale_running_jobs',
			[ $this, 'releaseStaleJobs' ]
		)
			->every_minutes( 15 )
			->label( smliser__( 'Release Stale Running Jobs' ) );

		// Check for updates twice a day; queues the automatic update when allowed.
		// An interval rather than fixed times spreads installations' requests to the update server.
		$scheduler->call(
			'update_check',
			[ $this, 'checkForUpdates' ]
		)
			->every_hours( 12 )
			->label( smliser__( 'Check for Updates' ) );

		$scheduler->call(
			'module_update_check',
			[ $this, 'checkForModuleUpdates' ]
		)
			->every_hours( 12 )
			->label( smliser__( 'Update Themes and Extensions' ) );

		// Purge completed jobs older than log retention days, nightly.
		$scheduler->call(
			'purge_completed_jobs',
			[ $this, 'purgeCompletedJobs' ]
		)
			->daily_at( '01:00' )
			->label( smliser__( 'Purge Completed Jobs' ) );

		// Purge failed jobs older than log retention days, nightly.
		$scheduler->call(
			'purge_failed_jobs',
			[ $this, 'purgeFailedJobs' ]
		)
			->daily_at( '03:00' )
			->label( smliser__( 'Purge Failed Jobs' ) );
	}

	/**
	 * Callback to prune analytics log entry weekly.
	 */
	public function pruneAnalyticsJob() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : PruneAnalyticsLogsJob::class,
				payload   : [],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Callback to prune license activity log entry nightly.
	 */
	public function pruneLicenseActivityJob() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : PruneLicenseActivityLogsJob::class,
				payload   : [],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Callback to mark licenses that has past end date as expired and notify licensees.
	 */
	public function markExpiredLicenses() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : ExpireLicensesJob::class,
				payload   : [ 'batch_size' => 100 ],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Send 7-day expiry reminder to licensees.
	 */
	public function sendExpiringLicense7Days() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : NotifyExpiringLicensesJob::class,
				payload   : [ 'days_before' => 7, 'batch_size' => 100 ],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}
	
	/**
	 * Send 3-day expiry reminder to licensees.
	 */
	public function sendExpiringLicense3Days() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : NotifyExpiringLicensesJob::class,
				payload   : [ 'days_before' => 3, 'batch_size' => 100 ],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Prune orphaned license meta rows weekly.
	 */
	public function pruneOphanedLicenseMeta() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : PruneLicenseMetaJob::class,
				payload   : [],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Clean expired download tokens every 4 hours.
	 */
	public function pruneExpiredDownloadtoken() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : CleanExpiredTokensJob::class,
				payload   : [],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Permanently delete trashed apps older than 30 days — weekly.
	 */
	public function deleteTrashedApps() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : CleanTrashedAppsJob::class,
				payload   : [ 'days_in_trash' => 30, 'batch_size' => 50 ],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Close app transfer offers nobody answered in time — hourly.
	 */
	public function expireAppTransfers() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : ExpireAppTransfersJob::class,
				payload   : [ 'batch_size' => 100 ],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Delete old and orphaned purchase receipts — daily.
	 *
	 * The retention period is read by the job (Settings::RECEIPT_RETENTION_DAYS),
	 * so a change applies from the next run.
	 */
	public function cleanPurchaseReceipts() : void {
		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : CleanPurchaseReceiptsJob::class,
				payload   : [ 'batch_size' => 100 ],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}

	/**
	 * Release stale running jobs every 15 minutes.
	 */
	public function releaseStaleJobs() : void {
		$this->job_queue->release_stale_running_jobs();
	}

	/**
	 * Purge completed jobs older than 7 days, nightly.
	 */
	public function purgeCompletedJobs() : void {
		$this->job_queue->purge_completed_jobs(
			(int) $this->settings->get( Settings::LOG_RETENTION_DAYS )
		);
	}

	/**
	 * Purge failed jobs.
	 */
	public function purgeFailedJobs() : void {
		$this->job_queue->purge_failed_jobs(
			(int) $this->settings->get( Settings::LOG_RETENTION_DAYS )
		);
	}

	/**
	 * Check for updates; queue the automatic update when the policy allows it.
	 */
	public function checkForUpdates() : void {
		if ( $this->updates->scheduled_check() ) {
			$this->job_queue->dispatch(
				JobDTO::make(
					job_class : ApplyUpdateJob::class,
					payload   : [],
					queue     : JobDTO::QUEUE_LOW,
				)
			);
		}
	}

	/**
	 * Queue opted-in marketplace module updates.
	 */
	public function checkForModuleUpdates() : void {
		foreach ( [ JobDTO::STATUS_PENDING, JobDTO::STATUS_RETRYING, JobDTO::STATUS_RUNNING ] as $status ) {
			if ( $this->job_queue->count_jobs( null, $status, UpdateModulesJob::class ) > 0 ) {
				return;
			}
		}

		$this->job_queue->dispatch(
			JobDTO::make(
				job_class : UpdateModulesJob::class,
				payload   : [],
				queue     : JobDTO::QUEUE_LOW,
			)
		);
	}
}
