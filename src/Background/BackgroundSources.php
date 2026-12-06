<?php
/**
 * Background sources class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Background
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background;

/**
 * The runners that record heartbeats in BackgroundStatus (storage/background.json).
 *
 * The names are the keys of the heartbeat file, so keep them stable.
 */
final class BackgroundSources {
	public const SOURCE_CRON_URL     = 'cron_url';      // The public cron URL, called by an external service.
	public const SOURCE_CLI_CRON     = 'cli_cron';      // `smliser cron`, from crontab or a hosting panel.
	public const SOURCE_SCHEDULE_RUN = 'schedule_run';  // `smliser schedule run`.
	public const SOURCE_WORKER       = 'worker';        // `smliser queue work`, a long-running worker.
	public const SOURCE_ADMIN        = 'admin';         // The admin Schedules and Queue Monitor buttons.

	/**
	 * The runners that run due work on their own (not the admin buttons).
	 *
	 * @return string[]
	 */
	public static function runners() : array {
		return [ self::SOURCE_CLI_CRON, self::SOURCE_SCHEDULE_RUN, self::SOURCE_CRON_URL, self::SOURCE_WORKER ];
	}
}
