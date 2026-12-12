<?php
/**
 * Sale license email listener class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Events\Monetization
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Events\Monetization;

use Callismart\Background\Queue\JobDTO;
use Callismart\Background\Queue\JobQueue;
use Callismart\Background\Queue\QueueAwareTrait;
use SmartLicenseServer\Background\Jobs\Monetization\SendSaleLicenseEmailJob;
use SmartLicenseServer\Events\AbstractEvent;
use SmartLicenseServer\Events\ListenerInterface;

/**
 * Queues the license email after an on-site sale or a free claim issues a
 * license. A remote store tells its own buyers.
 */
final class SendSaleLicenseEmailListener implements ListenerInterface {
	use QueueAwareTrait;
	public function __construct( JobQueue $queue ) {
		$this->job_queue	= $queue;
	}

	public function handle( AbstractEvent $event ) : void {
		if ( ! $event instanceof SaleProcessed || SaleProcessed::ISSUED !== $event->outcome || str_starts_with( $event->provider_id, 'remote:' ) ) {
			return;
		}

		$this->dispatch_job(
			job_class: SendSaleLicenseEmailJob::class,
			payload: [ 'license_id' => (int) $event->license->get_id() ]
		);
	}
}
