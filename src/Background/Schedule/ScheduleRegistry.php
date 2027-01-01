<?php
/**
 * Schedule registry class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Schedule
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Schedule;

use Callismart\Background\Schedule\Scheduler;
use Throwable;

/**
 * Schedules registered by extensions.
 *
 * Extensions add their scheduled tasks through this registry during
 * register() or boot(). The Scheduler calls every registrar after the core
 * schedules and before it synchronizes its state, so extension tasks are
 * treated like core tasks: their history is kept while the extension is
 * enabled and removed once it stops registering them.
 *
 *   $container->get( ScheduleRegistry::class )->add(
 *       static function ( Scheduler $scheduler ) : void {
 *           $scheduler->dispatch( MyJob::class )->daily_at( '03:00' );
 *       }
 *   );
 *
 * A registrar that throws is logged and skipped; the remaining schedules
 * still register.
 */
final class ScheduleRegistry {

	/**
	 * Registrars, in registration order.
	 *
	 * @var array<int, callable(Scheduler): void>
	 */
	private array $registrars = [];

	/**
	 * Add a schedule registrar.
	 *
	 * @param callable(Scheduler): void $registrar Receives the Scheduler.
	 * @return void
	 */
	public function add( callable $registrar ) : void {
		$this->registrars[] = $registrar;
	}

	/**
	 * Register every collected schedule on a scheduler.
	 *
	 * @param Scheduler $scheduler
	 * @return void
	 */
	public function register( Scheduler $scheduler ) : void {
		foreach ( $this->registrars as $registrar ) {
			try {
				$registrar( $scheduler );
			} catch ( Throwable $e ) {
				$message = sprintf( '[ScheduleRegistry] A scheduled task could not be registered: %s', $e->getMessage() );

				if ( function_exists( 'smliser_log_error' ) ) {
					\smliser_log_error( $message );
				} else {
					error_log( $message );
				}
			}
		}
	}

	/**
	 * Number of registrars collected.
	 *
	 * @return int
	 */
	public function count() : int {
		return count( $this->registrars );
	}

	/**
	 * Remove every registrar (tests).
	 *
	 * @return void
	 */
	public function clear() : void {
		$this->registrars = [];
	}
}
