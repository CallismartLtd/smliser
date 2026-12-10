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
 * Queues the license email after a provider sale issues a license.
 */
final class SendSaleLicenseEmailListener implements ListenerInterface {
	use QueueAwareTrait;
	public function __construct( JobQueue $queue ) {
		$this->job_queue	= $queue;
	}

	public function handle( AbstractEvent $event ) : void {
		if ( ! $event instanceof SaleProcessed || SaleProcessed::ISSUED !== $event->outcome ) {
			return;
		}

		$this->dispatch_job(
			job_class: SendSaleLicenseEmailJob::class,
			payload: [ 'license_id' => (int) $event->license->get_id() ]
		);
	}
}
