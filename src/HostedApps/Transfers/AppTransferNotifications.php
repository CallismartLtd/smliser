<?php
/**
 * App transfer notifications class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use SmartLicenseServer\Background\Jobs\Apps\AppTransferEmailJob;
use SmartLicenseServer\Background\Queue\JobQueue;
use SmartLicenseServer\Background\Queue\QueueAwareTrait;
use SmartLicenseServer\Cache\Cache;
use SmartLicenseServer\Cache\CacheGroup;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\Security\SecurityLogger;

/**
 * The emails, security log entries and cache refreshes of app transfers.
 *
 * Every step is written to the security log. Emails go through the job
 * queue (AppTransferEmailJob), which writes each in its recipient's
 * language; they cannot be turned off, as they concern ownership. An
 * accepted transfer also clears the data cache, as the admin dashboard's
 * owner change does (HostingController::save_app()).
 */
final class AppTransferNotifications implements AppTransferEvents {
	use QueueAwareTrait;

	/**
	 * @param JobQueue       $job_queue
	 * @param SecurityLogger $logger
	 * @param Cache          $cache
	 */
	public function __construct(
		JobQueue $job_queue,
		private SecurityLogger $logger,
		private Cache $cache
	) {
		$this->job_queue = $job_queue;
	}

	public function requested( AppTransfer $transfer, string $token ) : void {
		$this->log( 'app_transfer_requested', sprintf( 'User #%d offered app #%d to %s #%d.', $transfer->requested_by, $transfer->app_id, $transfer->to_type, $transfer->to_subject_id ), $transfer );
		// The token travels only in the job's payload and the email; the table keeps its hash.
		$this->email( $transfer, AppTransferEmailJob::EVENT_REQUESTED, [ 'token' => $token ] );
	}

	public function accepted( AppTransfer $transfer, AbstractHostedApp $app, int $new_owner_id, ?string $new_role ) : void {
		$this->log(
			'app_transfer_accepted',
			sprintf( 'User #%d accepted app #%d: owner #%d became owner #%d.', $transfer->resolved_by, $transfer->app_id, $transfer->from_owner_id, $new_owner_id ),
			$transfer,
			[ 'new_owner_id' => $new_owner_id, 'new_role' => $new_role ]
		);

		$this->cache->group( CacheGroup::DATA )->invalidate();
		$this->email( $transfer, AppTransferEmailJob::EVENT_ACCEPTED, [ 'new_owner_id' => $new_owner_id ] );
	}

	public function declined( AppTransfer $transfer ) : void {
		$this->log( 'app_transfer_declined', sprintf( 'User #%d declined app #%d.', $transfer->resolved_by, $transfer->app_id ), $transfer );
		$this->email( $transfer, AppTransferEmailJob::EVENT_DECLINED );
	}

	public function cancelled( AppTransfer $transfer, string $reason ) : void {
		$this->log(
			'app_transfer_cancelled',
			'sender' === $reason
				? sprintf( 'User #%d cancelled the transfer of app #%d.', $transfer->resolved_by, $transfer->app_id )
				: sprintf( 'The transfer of app #%d was cancelled: the app was deleted or changed owner.', $transfer->app_id ),
			$transfer,
			[ 'reason' => $reason ]
		);
		$this->email( $transfer, AppTransferEmailJob::EVENT_CANCELLED );
	}

	public function expired( AppTransfer $transfer ) : void {
		$this->log( 'app_transfer_expired', sprintf( 'The transfer of app #%d expired unanswered.', $transfer->app_id ), $transfer );
		$this->email( $transfer, AppTransferEmailJob::EVENT_EXPIRED );
	}

	/**
	 * @param AppTransfer          $transfer
	 * @param string               $event
	 * @param array<string, mixed> $extra
	 * @return void
	 */
	private function email( AppTransfer $transfer, string $event, array $extra = [] ) : void {
		try {
			$this->dispatch_job( AppTransferEmailJob::class, [ 'transfer_id' => $transfer->id, 'event' => $event ] + $extra );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'app_transfer_email_failed', sprintf( 'The %s email of app transfer #%d could not be queued.', $event, $transfer->id ), [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * @param string               $event
	 * @param string               $message
	 * @param AppTransfer          $transfer
	 * @param array<string, mixed> $extra
	 * @return void
	 */
	private function log( string $event, string $message, AppTransfer $transfer, array $extra = [] ) : void {
		$this->logger->info(
			$event,
			$message,
			[
				'transfer_id'   => $transfer->id,
				'app_type'      => $transfer->app_type,
				'app_id'        => $transfer->app_id,
				'from_owner_id' => $transfer->from_owner_id,
				'to_type'       => $transfer->to_type,
				'to_subject_id' => $transfer->to_subject_id,
			] + $extra
		);
	}
}
