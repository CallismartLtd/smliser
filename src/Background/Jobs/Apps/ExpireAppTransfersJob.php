<?php
/**
 * Expire app transfers job class file.
 *
 * Closes app transfer offers nobody answered in time
 * (AppTransferService::expire_overdue()), which emails their senders.
 * Offers are refused once their time is up whether or not this has run.
 *
 * Runs hourly via the Scheduler.
 *
 * Payload:
 *   batch_size (int) Most offers to close in one run. Default 100.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Jobs\Apps
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Jobs\Apps;

use SmartLicenseServer\Background\Jobs\JobHandlerInterface;
use SmartLicenseServer\HostedApps\Transfers\AppTransferService;

/**
 * Marks overdue app transfer offers expired.
 */
class ExpireAppTransfersJob implements JobHandlerInterface {

	/**
	 * @param AppTransferService $transfers
	 */
	public function __construct(
		protected AppTransferService $transfers
	) {}

	public static function get_job_name() : string {
		return 'expire_app_transfers';
	}

	public static function get_job_description() : string {
		return smliser__( 'Closes app ownership transfer offers nobody answered in time and tells their senders.' );
	}

	/**
	 * @param array{batch_size?: int} $payload
	 * @return array{expired: int}
	 */
	public function handle( array $payload = [] ) : mixed {
		return [ 'expired' => $this->transfers->expire_overdue( max( 1, (int) ( $payload['batch_size'] ?? 100 ) ) ) ];
	}
}
