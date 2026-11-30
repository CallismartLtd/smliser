<?php
/**
 * System health class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Health
 */

namespace SmartLicenseServer\Environments\Application\Health;

use Callismart\DBPrism\Database;
use Callismart\DBPrism\DatabaseInfoDTO;
use Callismart\DBPrism\Inspection\Inspector;
use SmartLicenseServer\Background\BackgroundSetup;
use SmartLicenseServer\Background\Queue\JobDTO;
use SmartLicenseServer\Background\Queue\JobQueue;
use SmartLicenseServer\Background\Schedule\Scheduler;
use SmartLicenseServer\Background\Workers\CodeChangeDetector;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Environments\Application\Boot\InstallationState;
use SmartLicenseServer\Environments\Application\Boot\MaintenanceFlag;
use SmartLicenseServer\Environments\Application\Installation\AppInstaller;
use SmartLicenseServer\Core\PhpRequirements;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionException;
use SmartLicenseServer\Environments\Application\Extensions\ExtensionManager;
use SmartLicenseServer\Environments\Application\Theming\ThemeException;
use SmartLicenseServer\Environments\Application\Theming\ThemeManager;
use SmartLicenseServer\Environments\Application\Update\UpdateService;
use SmartLicenseServer\FileSystem\FileSystem;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\HostingAttestation;
use SmartLicenseServer\Schema\SchemaRegistry;
use SmartLicenseServer\Security\Permission\DefaultRoles;
use SmartLicenseServer\Security\Permission\Role;
use SmartLicenseServer\SettingsAPI\Settings;
use SmartLicenseServer\Utils\Format;

/**
 * Diagnostics and health checks for the running application.
 *
 * The one source of this data: the admin Tools pages render it, the console
 * prints it. It knows nothing about requests, responses or templates, and
 * returns plain arrays any front end can display.
 *
 * Everything describes the PHP process that builds the report. Run from the
 * console, that is the CLI PHP: its version, ini limits and extensions can
 * differ from the web server's, and there is no web server or document root
 * to report (the document root check is skipped).
 *
 * Each public method builds one report from scratch. Within a report,
 * directory sizes and the database info are looked up once.
 */
class SystemHealth {

	/**
	 * Directory sizes already computed for the current report, keyed by
	 * normalized path.
	 *
	 * Several diagnostics report the size of the same path (e.g.
	 * SMLISER_ROOT is both the "Application Root" required directory
	 * and the base of the total installation size), so each path is
	 * walked at most once per report.
	 *
	 * @var array<string, int>
	 */
	private array $dir_sizes = [];

	/**
	 * Lazily created inspector for the active database connection.
	 *
	 * @var Inspector|null
	 */
	private ?Inspector $inspector = null;

	/**
	 * Database info returned by the inspector, once fetched for the current report.
	 *
	 * @var DatabaseInfoDTO|null
	 */
	private ?DatabaseInfoDTO $database_info = null;

	/**
	 * The error raised by the first failed database info lookup, if any,
	 * so later callers fail the same way without querying again.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $database_info_error = null;

	/**
	 * Minutes a job may wait past its available time before it counts as delayed.
	 *
	 * @var int
	 */
	private const JOB_DELAY_WARNING_MINUTES = 10;

	/**
	 * Minutes past which a delayed job makes the check critical.
	 *
	 * @var int
	 */
	private const JOB_DELAY_CRITICAL_MINUTES = 60;

	/**
	 * Minutes a scheduled task may run late before it counts as overdue.
	 *
	 * Cron calls the scheduler every minute; this leaves room for a slow
	 * run without reporting a working setup.
	 *
	 * @var int
	 */
	private const TASK_OVERDUE_MINUTES = 15;

	/**
	 * Hours after which an update check counts as stale (it runs every 12 hours).
	 *
	 * @var int
	 */
	private const UPDATE_CHECK_STALE_HOURS = 48;

	public function __construct(
		protected Scheduler $scheduler,
		protected JobQueue $job_queue,
		protected URLManager $urlmanager,
		protected Settings $settings,
		protected AppInstaller $installer,
		protected Database $db,
		protected FileSystem $fs,
		protected SchemaRegistry $schema,
		protected UpdateService $updates,
		protected InstallationState $state,
		protected MaintenanceFlag $maintenance,
		protected CodeChangeDetector $code_changes,
		protected BackgroundSetup $background,
		protected ExtensionManager $extensions,
		protected ThemeManager $themes,
		protected HostingAttestation $attestation,
		protected HostedAppsRegistry $registry
	) {}

	/*
	|--------------------
	| REPORTS
	|--------------------
	*/

	/**
	 * Read-only facts about the running environment, grouped by category
	 * (PHP, database, directories, background processing).
	 *
	 * Nothing here is a pass/fail judgment; that is what checks() is for.
	 * Only the requested sections are built, so asking for some spares the
	 * work of the others. The Server and Directories sections are slow:
	 * they walk the installation folder for its size.
	 *
	 * @param string[]|null $sections Section names from diagnostic_sections(), in
	 *                                the order wanted; null for all, in their own order.
	 * @return array<string, array<string, string>> Section => [ label => value ].
	 * @throws \InvalidArgumentException When a section name is unknown.
	 */
	public function diagnostics( ?array $sections = null ) : array {
		$builders = $this->diagnostic_builders();
		$sections ??= \array_keys( $builders );
		$unknown  = \array_diff( $sections, \array_keys( $builders ) );

		if ( [] !== $unknown ) {
			throw new \InvalidArgumentException( \sprintf( 'Unknown diagnostics section(s): %s.', \implode( ', ', $unknown ) ) );
		}

		$this->fresh();

		$diagnostics = [];

		foreach ( $sections as $section ) {
			$diagnostics[ $section ] = $builders[ $section ]();
		}

		return $diagnostics;
	}

	/**
	 * The names of the diagnostics sections, in display order.
	 *
	 * @return string[]
	 */
	public function diagnostic_sections() : array {
		return \array_keys( $this->diagnostic_builders() );
	}

	/**
	 * The quick pass/info/warning/critical checks against the running environment.
	 *
	 * Each check that is not passing carries a concrete recommendation.
	 * The database connection is checked separately (database_check()).
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	public function checks() : array {
		$this->fresh();

		return $this->run_health_checks();
	}

	/**
	 * Check the database connection.
	 *
	 * Separate from checks(): inspecting the connection also measures the
	 * database size, which can be slow.
	 *
	 * @return array{id: string, label: string, status: string, message: string, recommendation: ?string}
	 */
	public function database_check() : array {
		$this->fresh();

		try {
			$info  = $this->get_database_info();
			$check = $this->make_check(
				'database_connection',
				smliser__( 'Database Connection' ),
				'pass',
				\sprintf( smliser__( 'Connected to %s%s.' ), $info->product ?? $info->engine, $info->version ? " {$info->version}" : '' )
			);
		} catch ( \Throwable $e ) {
			$check = $this->make_check(
				'database_connection',
				smliser__( 'Database Connection' ),
				'critical',
				smliser__( 'Unable to inspect the active database connection.' ),
				$e->getMessage()
			);
		}

		return $check;
	}

	/**
	 * The header of a support report: what is installed, where, and when.
	 *
	 * @return array{product: string, version: string, schema: string, site: string}
	 */
	public function report_meta() : array {
		return [
			'product' => \SMLISER_APP_NAME,
			'version' => \SMLISER_VER,
			'schema'  => \SMLISER_DB_VER,
			'site'    => (string) $this->urlmanager->url(),
		];
	}

	/**
	 * Start a new report: forget what the previous one looked up.
	 *
	 * The caches only spare one report from repeating work. A long-running
	 * process (the interactive console, a worker) may build several reports,
	 * and each must see the system as it is now.
	 *
	 * @return void
	 */
	private function fresh() : void {
		$this->dir_sizes           = [];
		$this->database_info       = null;
		$this->database_info_error = null;
	}

	/*
	|--------------------
	| CACHED LOOKUPS
	|--------------------
	*/

	/**
	 * Get the recursive size of a directory in bytes, walking each
	 * path at most once per report.
	 *
	 * @param string $path Absolute directory path.
	 * @return int
	 */
	private function get_dir_size( string $path ) : int {
		$key = \rtrim( $path, '/\\' );

		if ( ! isset( $this->dir_sizes[ $key ] ) ) {
			$this->dir_sizes[ $key ] = (int) \smliser_dirsize( $path, false );
		}

		return $this->dir_sizes[ $key ];
	}

	/**
	 * Get the inspector for the active database connection.
	 *
	 * @return Inspector
	 */
	private function get_inspector() : Inspector {
		return $this->inspector ??= new Inspector( $this->db );
	}

	/**
	 * Get the active database info, querying the inspector at most once
	 * per report. A failed lookup is remembered and rethrown on later
	 * calls in the same report rather than retried.
	 *
	 * @return DatabaseInfoDTO The DatabaseInfoDTO returned by Inspector::get_database_info().
	 * @throws \Throwable When the database cannot be inspected.
	 */
	private function get_database_info() : DatabaseInfoDTO {
		if ( null !== $this->database_info_error ) {
			throw $this->database_info_error;
		}

		if ( null === $this->database_info ) {
			try {
				$this->database_info = $this->get_inspector()->get_database_info();
			} catch ( \Throwable $e ) {
				$this->database_info_error = $e;
				throw $e;
			}
		}

		return $this->database_info;
	}

	/*
	|--------------------
	| DIAGNOSTICS DATA
	|--------------------
	*/

	/**
	 * The builder of each diagnostics section, keyed by section name in
	 * display order.
	 *
	 * @return array<string, callable(): array<string, string>>
	 */
	private function diagnostic_builders() : array {
		return [
			'Server'                => fn() : array => $this->collect_server_diagnostics(),
			'Installation'          => fn() : array => $this->collect_installation_diagnostics(),
			'Updates'               => fn() : array => $this->collect_update_diagnostics(),
			'Required Extensions'   => fn() : array => $this->collect_required_extension_diagnostics(),
			'Loaded Extensions'     => fn() : array => $this->collect_loaded_extension_diagnostics(),
			'Modules'               => fn() : array => $this->collect_module_diagnostics(),
			'Database'              => fn() : array => $this->collect_database_diagnostics(),
			'Directories'           => fn() : array => $this->collect_directory_diagnostics(),
			'Background Processing' => fn() : array => $this->collect_background_diagnostics(),
		];
	}

	/**
	 * Inventory installed extensions and themes, including invalid folders.
	 * Reads manifests and manager state only; it does not execute module code.
	 *
	 * @return array<string, string>
	 */
	private function collect_module_diagnostics() : array {
		$rows = [];
		$enabled = $this->extensions->enabled_slugs();
		$active_theme = $this->themes->active_slug();

		foreach ( $this->extensions->installed() as $slug => $extension ) {
			$key = 'Extension: ' . $slug;
			if ( $extension instanceof ExtensionException ) {
				$rows[ $key ] = smliser__( 'Invalid package: ' ) . $extension->getMessage();
				continue;
			}
			$rows[ $key ] = sprintf( '%s; version %s; %s', $extension->name, $extension->version, in_array( $slug, $enabled, true ) ? 'enabled' : 'disabled' );
		}

		foreach ( $this->themes->installed() as $slug => $theme ) {
			$key = 'Theme: ' . $slug;
			if ( $theme instanceof ThemeException ) {
				$rows[ $key ] = smliser__( 'Invalid package: ' ) . $theme->getMessage();
				continue;
			}
			$rows[ $key ] = sprintf( '%s; version %s; %s', $theme->name, $theme->version, $slug === $active_theme ? 'active' : 'installed' );
		}

		if ( [] === $rows ) {
			$rows['Installed Modules'] = smliser__( 'No third-party extensions or themes are installed.' );
		}

		return $rows;
	}

	/**
	 * Report the queue, the scheduled tasks and log retention.
	 *
	 * @return array<string, string>
	 */
	private function collect_background_diagnostics() : array {
		$queue_stats = $this->job_queue->get_status_counts();

		$tasks   = $this->scheduler->get_tasks_with_state();
		$waiting = $this->delayed_jobs( 0 );
		$overdue = $this->overdue_tasks();

		return [
			'Pending Jobs'   => (string) $queue_stats['pending'],
			'Running Jobs'   => (string) $queue_stats['running'],
			'Retrying Jobs'  => (string) $queue_stats['retrying'],
			'Failed Jobs'    => (string) $queue_stats['failed'],
			'Completed Jobs' => (string) $queue_stats['completed'],
			'Waiting Since'  => null === $waiting['oldest']
				? smliser__( 'No job is waiting' )
				: \sprintf( smliser__( '%d job(s) ready to run; the oldest since %s' ), $waiting['count'], $this->format_time( $waiting['oldest'] ) ),
			'Scheduled Tasks' => (string) \count( $tasks ),
			'Overdue Tasks'   => empty( $overdue )
				? 'None'
				: \implode( ', ', \array_map( static fn( array $task ) : string => $task['label'], $overdue ) ),
			'Last Task Run' => $this->format_time( $this->last_task_run() ) ?: 'Never',
			'Log Retention' => (string) $this->settings->get( Settings::LOG_RETENTION_DAYS, 30 ) . ' days',
		];
	}

	/**
	 * Report the state of what AppInstaller sets up beyond directories
	 * and extensions: config files, registered tables, and default roles.
	 *
	 * @return array<string, string>
	 */
	private function collect_installation_diagnostics() : array {
		$state    = $this->state->read();
		$versions = \is_array( $state ) && \is_array( $state['versions'] ?? null ) ? $state['versions'] : [];
		$flag     = $this->maintenance->read();

		$rows = [
			'State File' => match ( true ) {
				false === $state => smliser__( 'Damaged or unreadable (' ) . $this->state->path() . ')',
				null === $state  => 'Missing (' . $this->state->path() . ')',
				default          => 'OK',
			},
			'Installed'               => \is_array( $state ) && ! empty( $state['installed_at'] ) ? (string) $state['installed_at'] : 'No',
			'Running Code Version'    => \SMLISER_VER,
			'Recorded App Version'    => (string) ( $versions['app'] ?? 'Not recorded' ),
			'Code Schema Version'     => \SMLISER_DB_VER,
			'Recorded Schema Version' => (string) ( $versions['schema'] ?? 'Not recorded' ),
			'Maintenance Mode'        => null === $flag
				? 'Off'
				: \sprintf( 'On (%s%s)', $this->maintenance->reason(), empty( $flag['since'] ) ? '' : ', since ' . $flag['since'] ),
			'.env File'                    => Format::yes_no( \file_exists( \SMLISER_ROOT . '.env' ) ),
			'.htaccess File (Apache only)' => Format::yes_no( \file_exists( \SMLISER_ROOT . 'public/.htaccess' ) ),
		];

		try {
			$inspector = $this->get_inspector();
			$tables    = $this->schema->get_all_tables();
			$missing   = [];

			foreach ( $tables as $table ) {
				if ( ! $inspector->table_exists( $table->get_name() ) ) {
					$missing[] = $table->get_name();
				}
			}

			$rows['Database Tables'] = empty( $missing )
				? \sprintf( smliser__( 'All %d present' ), \count( $tables ) )
				: \sprintf( smliser__( '%d of %d missing (%s)' ), \count( $missing ), \count( $tables ), \implode( ', ', $missing ) );
		} catch ( \Throwable $e ) {
			$rows['Database Tables'] = smliser__( 'Unable to inspect' );
		}

		$roles         = DefaultRoles::all();
		$missing_roles = [];

		foreach ( \array_keys( $roles ) as $slug ) {
			if ( ! Role::get_by_slug( $slug ) ) {
				$missing_roles[] = $slug;
			}
		}

		$rows['Default Roles'] = empty( $missing_roles )
			? \sprintf( smliser__( 'All %d installed' ), \count( $roles ) )
			: \sprintf( smliser__( '%d of %d missing (%s)' ), \count( $missing_roles ), \count( $roles ), \implode( ', ', $missing_roles ) );

		return $rows;
	}

	/**
	 * Report the update status recorded in state.json, without contacting the update server.
	 *
	 * @return array<string, string>
	 */
	private function collect_update_diagnostics() : array {
		$overview = $this->updates->overview();
		$check    = $overview['check'];
		$run      = $overview['run'];
		$attempt  = $overview['attempt'];
		$backup   = $overview['backup'];
		$ready    = $overview['ready'];

		return [
			'Automatic Updates' => match ( $overview['auto'] ) {
				UpdateService::AUTO_OFF => 'Off',
				UpdateService::AUTO_ALL => smliser__( 'All releases' ),
				default                 => smliser__( 'Security releases only' ),
			},
			'Last Check'     => '' === (string) $check['checked_at'] ? 'Never' : (string) $check['checked_at'],
			'Latest Release' => null === $check['latest']
				? 'Unknown'
				: $check['latest'] . ( $check['security'] ? smliser__( ' (security release)' ) : '' ) . ( $check['available'] ? ' (available)' : ' (installed)' ),
			'Last Check Error' => (string) ( $check['error'] ?? '' ) ?: smliser__( 'None' ),
			'Update Blockers'  => empty( $overview['blockers'] ) ? 'None' : \implode( ' ', $overview['blockers'] ),
			'Queued Install'   => null === $overview['queued']
				? 'None'
				: \sprintf( smliser__( '%s, by %s at %s' ), $overview['queued']['version'] ?? '?', $overview['queued']['by'] ?? '?', $overview['queued']['at'] ?? '?' ),
			'Verified Package' => null === $ready ? 'None' : \sprintf( '%s, prepared %s', $ready['version'] ?? '?', $ready['prepared_at'] ?? '?' ),
			'Last Update'      => null === $run
				? 'None'
				: \sprintf( smliser__( '%s to %s: %s (started %s)' ), $run['from'] ?? '?', $run['to'] ?? '?', $run['stage'] ?? '?', $run['started_at'] ?? '?' ),
			'Last Queued Attempt' => null === $attempt
				? 'None'
				: \sprintf( '%s %s at %s', $attempt['action'] ?? '?', ! empty( $attempt['ok'] ) ? 'succeeded' : 'failed', $attempt['at'] ?? '?' ),
			'Backup' => null === $backup ? 'None' : \sprintf( smliser__( 'Version %s, made %s' ), $backup['version'], $backup['made_at'] ),
		];
	}

	/**
	 * Jobs ready to run that have waited longer than a number of minutes.
	 *
	 * A ready job that keeps waiting means no worker is taking jobs. Looks
	 * at the first 100 pending and retrying jobs, which is enough to tell.
	 *
	 * @param int $minutes Minutes past the job's available time.
	 * @return array{count: int, oldest: ?\DateTimeImmutable}
	 */
	private function delayed_jobs( int $minutes ) : array {
		$cutoff = \time() - $minutes * 60;
		$count  = 0;
		$oldest = null;

		foreach ( [ 'pending', JobDTO::STATUS_RETRYING ] as $status ) {
			foreach ( $this->job_queue->get_jobs_by_status( 1, 100, $status ) as $job ) {
				$available = $job->get( JobDTO::KEY_AVAILABLE_AT );

				if ( ! $available instanceof \DateTimeInterface || $available->getTimestamp() > $cutoff ) {
					continue;
				}

				++$count;

				if ( null === $oldest || $available < $oldest ) {
					$oldest = \DateTimeImmutable::createFromInterface( $available );
				}
			}
		}

		return [ 'count' => $count, 'oldest' => $oldest ];
	}

	/**
	 * Scheduled tasks that should have run more than TASK_OVERDUE_MINUTES ago.
	 *
	 * A task that has never run is evaluated against its first eligible
	 * scheduled time, not the installation date.
	 *
	 * @return array<int, array{id: string, label: string, due_at: ?\DateTimeImmutable}>
	 */
	private function overdue_tasks() : array {
		$cutoff    = \time() - self::TASK_OVERDUE_MINUTES * 60;
		$overdue   = [];

		foreach ( $this->scheduler->get_tasks_with_state() as $id => $data ) {
			$task  = $data['task'];
			$state = $data['state'];
			$next  = $state['next_run_at'];

			if ( null === $state['last_ran_at'] && null !== $state['first_scheduled_at'] && $task->has_schedule() ) {
				$next = $task->compute_next_run( $state['first_scheduled_at'], true );
			}

			$late = null !== $next && $next->getTimestamp() < $cutoff;

			if ( $late ) {
				$overdue[] = [ 'id' => (string) $id, 'label' => $task->get_label(), 'due_at' => $next ];
			}
		}

		return $overdue;
	}

	/**
	 * When any scheduled task last ran.
	 *
	 * @return \DateTimeImmutable|null
	 */
	private function last_task_run() : ?\DateTimeImmutable {
		$latest = null;

		foreach ( $this->scheduler->get_tasks_with_state() as $data ) {
			$ran = $data['state']['last_ran_at'];

			if ( null !== $ran && ( null === $latest || $ran > $latest ) ) {
				$latest = $ran;
			}
		}

		return $latest;
	}

	/**
	 * Format a time for display, in the site's date format (UTC times are converted).
	 *
	 * @param \DateTimeInterface|null $time
	 * @return string Empty for null.
	 */
	private function format_time( ?\DateTimeInterface $time ) : string {
		if ( null === $time ) {
			return '';
		}

		return \DateTimeImmutable::createFromInterface( $time )
			->setTimezone( new \DateTimeZone( \date_default_timezone_get() ) )
			->format( \smliser_datetime_format() );
	}

	/**
	 * Gather PHP extension availability against what this application
	 * requires or recommends, from the same sources the installer checks
	 * (PhpRequirements, AppInstaller::database_support()), so this page and
	 * the installer can never disagree about which extensions matter.
	 *
	 * Database rows cover the configured engine only, or every engine
	 * before one is configured; cache rows list the extensions of the
	 * persistent cache adapters.
	 *
	 * @return array<string, string>
	 */
	private function collect_required_extension_diagnostics() : array {
		$requirements = new PhpRequirements();
		$rows         = [];

		foreach ( PhpRequirements::REQUIRED as $extension ) {
			/* translators: %s: PHP extension name. */
			$rows[ sprintf( smliser__( 'Required: %s' ), $extension ) ] = Format::yes_no( $requirements->is_loaded( $extension ) );
		}

		foreach ( $this->installer->database_support() as $engine ) {
			$value = null === $engine['extensions']
				? smliser__( 'Unknown (adapter added by an extension)' )
				: sprintf(
					'%s (%s)',
					Format::yes_no( [] === $engine['missing'] ),
					implode( ', ', $engine['extensions'] )
				);

			$label = $engine['configured']
				/* translators: %s: database name. */
				? sprintf( smliser__( 'Database in use: %s' ), $engine['label'] )
				/* translators: %s: database name. */
				: sprintf( smliser__( 'Database: %s' ), $engine['label'] );

			$rows[ $label ] = $value;
		}

		foreach ( array_keys( PhpRequirements::RECOMMENDED ) as $extension ) {
			$available = $requirements->is_available( $extension );

			$value = match ( true ) {
				'command line' === $requirements->checked_in( $extension ) => match ( $available ) {
					true    => smliser__( 'Yes (PHP command line)' ),
					false   => smliser__( 'No (PHP command line)' ),
					default => smliser__( 'Unknown: no PHP command-line binary was found to check' ),
				},
				null === $available => smliser__( 'Not checked from the command line; open Site Health in the browser' ),
				default             => Format::yes_no( $available ),
			};

			/* translators: %s: PHP extension name. */
			$rows[ sprintf( smliser__( 'Recommended: %s' ), $extension ) ] = $value;
		}

		foreach ( PhpRequirements::CACHE_EXTENSIONS as $adapter => $extension ) {
			/* translators: 1: cache adapter ID. 2: PHP extension name. */
			$rows[ sprintf( smliser__( 'Cache: %1$s (%2$s)' ), $adapter, $extension ) ] = Format::yes_no( $requirements->is_loaded( $extension ) );
		}

		return $rows;
	}

	/**
	 * List every PHP extension currently loaded in this environment,
	 * regardless of whether this application uses it.
	 *
	 * This is a general inventory for support/debugging purposes — not
	 * scoped to app requirements (see collect_required_extension_diagnostics()
	 * for that). Sorted alphabetically for scanability.
	 *
	 * @return array<string, string>
	 */
	private function collect_loaded_extension_diagnostics() : array {
		$extensions = \get_loaded_extensions();
		\sort( $extensions, \SORT_NATURAL | \SORT_FLAG_CASE );

		$rows = [];
		foreach ( $extensions as $extension ) {
			$version            = \phpversion( $extension );
			$rows[ $extension ] = ( false !== $version && '' !== $version ) ? $version : 'Loaded';
		}

		return $rows;
	}

	/**
	 * Gather server/runtime facts — PHP, OS, architecture, web server
	 * software, OPcache status/statistics, and total installation size
	 * (application directory + database, when database size can be
	 * determined).
	 *
	 * @return array<string, string>
	 */
	private function collect_server_diagnostics() : array {
		$rows = [
			'PHP Version'         => PHP_VERSION,
			'PHP SAPI'            => \PHP_SAPI,
			'Operating System'    => \PHP_OS_FAMILY,
			'Server Architecture' => $this->format_architecture(),
			'Web Server'          => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown',
			'Document Root'       => (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ?: 'Unknown',
			'Memory Limit'        => \ini_get( 'memory_limit' ) ?: 'Unknown',
			'Max Execution Time'  => \ini_get( 'max_execution_time' ) . 's',
			'Timezone'            => \date_default_timezone_get(),
			'Server Time'         => ( new \DateTimeImmutable() )->format( \smliser_datetime_format() ),
			'Zip Extension'       => Format::yes_no( \extension_loaded( 'zip' ) ),
		];

		$rows                            = \array_merge( $rows, $this->collect_opcache_diagnostics() );
		$rows['Total Installation Size'] = $this->collect_installation_size();

		return $rows;
	}

	/**
	 * Build a clean "CPU architecture (bit-width)" string.
	 *
	 * php_uname( 'm' ) reports the raw machine type as the kernel names
	 * it (e.g. "x86_64", "aarch64", "AMD64", "arm64") — normalized here
	 * to a small set of readable labels rather than shown verbatim,
	 * since the same architecture is spelled differently across
	 * Linux/Windows/macOS. Bit-width comes from PHP_INT_SIZE rather
	 * than the machine string, since that reflects the actual PHP
	 * build running (relevant if a 32-bit PHP is installed on 64-bit
	 * hardware).
	 *
	 * @return string
	 */
	private function format_architecture() : string {
		$machine = \strtolower( \php_uname( 'm' ) );

		$label = match ( true ) {
			\in_array( $machine, [ 'x86_64', 'amd64' ], true )              => 'x86_64',
			\in_array( $machine, [ 'aarch64', 'arm64' ], true )             => 'ARM64',
			\str_starts_with( $machine, 'armv' )                            => 'ARM',
			\in_array( $machine, [ 'i386', 'i486', 'i586', 'i686' ], true ) => 'x86',
			default                                                         => \php_uname( 'm' ), // Unrecognized — show raw rather than guess.
		};

		return \sprintf( '%s (%d-bit)', $label, PHP_INT_SIZE * 8 );
	}

	/**
	 * Compute the total installation size: the application root
	 * directory (SMLISER_ROOT), recursively, plus the database size
	 * when the active inspector can determine it.
	 *
	 * @return string
	 */
	private function collect_installation_size() : string {
		$app_size_bytes = $this->get_dir_size( \SMLISER_ROOT );

		try {
			$db_size_bytes = $this->get_database_info()->size_bytes;
		} catch ( \Throwable $e ) {
			$db_size_bytes = null;
		}

		if ( null === $db_size_bytes ) {
			return \sprintf(
				smliser__( '%s (application directory only — database size could not be determined)' ),
				Format::bytes( $app_size_bytes )
			);
		}

		return Format::bytes( $app_size_bytes + $db_size_bytes );
	}

	/**
	 * Gather OPcache status and statistics.
	 *
	 * Whether OPcache is on comes from its settings, not from
	 * opcache_get_status(): hosts often restrict that function
	 * (opcache.restrict_api) or disable it, which only hides the
	 * statistics. On the command line OPcache is normally off
	 * (opcache.enable_cli=0), which says nothing about web requests.
	 *
	 * @return array<string, string>
	 */
	private function collect_opcache_diagnostics() : array {
		if ( ! \extension_loaded( 'Zend OPcache' ) ) {
			return [ 'OPcache' => smliser__( 'Not available' ) ];
		}

		$cli = 'cli' === \PHP_SAPI;

		if ( ! PhpRequirements::ini_on( \ini_get( 'opcache.enable' ) ) ) {
			return [ 'OPcache' => 'Disabled (opcache.enable=0)' ];
		}

		if ( $cli && ! PhpRequirements::ini_on( \ini_get( 'opcache.enable_cli' ) ) ) {
			return [ 'OPcache' => smliser__( 'Off on the command line (opcache.enable_cli=0), which is normal; open Site Health in the browser for web requests' ) ];
		}

		$status = \function_exists( 'opcache_get_status' ) ? @\opcache_get_status( false ) : false;

		if ( false === $status ) {
			return [
				'OPcache'            => 'Enabled',
				'OPcache Statistics' => smliser__( 'Not available: opcache_get_status() is restricted (opcache.restrict_api) or disabled on this server' ),
			];
		}

		if ( empty( $status['opcache_enabled'] ) ) {
			return [ 'OPcache' => smliser__( 'Enabled in php.ini but not running (it may have failed to start; check the PHP error log)' ) ];
		}

		$memory = $status['memory_usage'] ?? [];
		$used   = (int) ( $memory['used_memory'] ?? 0 );
		$free   = (int) ( $memory['free_memory'] ?? 0 );
		$wasted = (int) ( $memory['wasted_memory'] ?? 0 );
		$total  = $used + $free + $wasted;

		$interned       = $status['interned_strings_usage'] ?? [];
		$interned_used  = (int) ( $interned['used_memory'] ?? 0 );
		$interned_total = $interned_used + (int) ( $interned['free_memory'] ?? 0 );

		$stats    = $status['opcache_statistics'] ?? [];
		$hit_rate = isset( $stats['opcache_hit_rate'] ) ? \round( (float) $stats['opcache_hit_rate'], 2 ) : null;

		return [
			'OPcache'              => 'Enabled',
			'OPcache Memory Usage' => $total > 0
				? \sprintf( '%s / %s (%s used)', Format::bytes( $used ), Format::bytes( $total ), Format::percent( $used / $total ) )
				: Format::bytes( $used ),
			'OPcache Interned Strings' => $interned_total > 0
				? \sprintf( '%s / %s (%s used)', Format::bytes( $interned_used ), Format::bytes( $interned_total ), Format::percent( $interned_used / $interned_total ) )
				: Format::bytes( $interned_used ),
			'OPcache Hit Rate'   => null !== $hit_rate ? $hit_rate . '%' : 'Unknown',
			'OPcache Cache Full' => Format::yes_no( ! empty( $status['cache_full'] ) ),
		];
	}

	/**
	 * Check existence/readability/writability/size of every directory
	 * the application requires, using the same list AppInstaller uses
	 * during setup.
	 *
	 * Per-directory size only — the combined installation size (which
	 * includes the database) is reported separately under Server, not
	 * summed here, since summing these specific directories would
	 * double-count nested paths (several of these are subdirectories
	 * of SMLISER_ROOT) and still wouldn't include the database.
	 *
	 * Sizes come from get_dir_size(), so a path already walked for the
	 * installation size (SMLISER_ROOT) is not walked again.
	 *
	 * @return array<string, string>
	 */
	private function collect_directory_diagnostics() : array {
		$rows = [];

		foreach ( $this->installer->get_required_directories() as $label => $path ) {
			if ( ! $this->fs->is_dir( $path ) ) {
				$rows[ $label ] = 'Missing';
				continue;
			}

			$readable = \is_readable( $path );
			$writable = \is_writable( $path );
			$size     = $this->get_dir_size( $path );

			$rows[ $label ] = \sprintf(
				smliser__( 'Readable: %s, Writable: %s, Size: %s' ),
				Format::yes_no( $readable ),
				Format::yes_no( $writable ),
				Format::bytes( $size )
			);
		}

		return $rows;
	}

	/**
	 * Gather database engine/connection facts via the DBPrism Inspector.
	 *
	 * Only non-null fields from DatabaseInfoDTO are shown — not every
	 * engine exposes every field (e.g. SQLite has no port/server).
	 *
	 * @return array<string, string>
	 */
	private function collect_database_diagnostics() : array {
		try {
			$info = $this->get_database_info();
		} catch ( \Throwable $e ) {
			return [ 'Status' => 'Unable to inspect connection: ' . $e->getMessage() ];
		}

		$rows = [
			// Engine & Driver Identity
			'Engine'  => $info->engine,
			'Product' => $info->product,
			'Version' => $info->version,
			'Driver'  => $this->db->get_adapter()::class,

			// Database & Schema.
			'Database'  => $info->database,
			'Schema'    => $info->schema,
			'Size'      => null !== $info->size_bytes ? Format::bytes( $info->size_bytes ) : 'Unknown',
			'Charset'   => $info->charset,
			'Collation' => $info->collation,
			'Timezone'  => $info->timezone,

			// Connection & Network
			'Server'           => $info->server,
			'Port'             => null !== $info->port ? (string) $info->port : null,
			'Transport'        => $info->transport,
			'Protocol Version' => null !== $info->protocol_version ? (string) $info->protocol_version : null,
			'SSL'              => null !== $info->ssl ? Format::yes_no( $info->ssl ) : null,

			// Host Server Environment
			'Server Hostname' => $info->server_hostname,
			'Server OS'       => $info->server_os,
		];

		return \array_filter( $rows, static fn( $value ) => null !== $value && '' !== $value );
	}

	/*
	|--------------------
	| HEALTH CHECKS
	|--------------------
	*/

	/**
	 * Run a set of pass/warning/critical checks against the running
	 * environment.
	 *
	 * Only checks that are quick: the site health page runs these on every
	 * load. Anything that queries the database heavily or contacts another
	 * server is a separate check (see database_check(), and SystemManagement).
	 *
	 * Reuses AppInstaller::verify_environment_sanity() for PHP version,
	 * required and recommended extensions, the database driver, and the
	 * persistent cache — the same logic the installer itself relies on — so this
	 * page and the installer can never silently disagree about what
	 * "healthy" means.
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	private function run_health_checks() : array {
		$checks = [];

		$this->installer->verify_environment_sanity(
			function ( string $check, string $status, string $message ) use ( &$checks ) {
				// 'OK' (critical check, passing) and 'RECOMMENDED' both
				// arrive via the success callback.
				$checks[] = [
					'id'             => Format::slugify( $check ),
					'label'          => $check,
					'status'         => 'RECOMMENDED' === $status ? 'info' : 'pass',
					'message'        => $message,
					'recommendation' => null,
				];
			},
			function ( string $check, string $status, string $message ) use ( &$checks ) {
				// 'CRITICAL' and 'WARNING' both arrive via the failure callback.
				$checks[] = [
					'id'             => Format::slugify( $check ),
					'label'          => $check,
					'status'         => 'CRITICAL' === $status ? 'critical' : 'warning',
					'message'        => $message,
					'recommendation' => $message,
				];
			}
		);

		// Directory read/write checks, same list AppInstaller uses.
		foreach ( $this->installer->get_required_directories() as $label => $path ) {
			$exists   = $this->fs->is_dir( $path );
			$readable = $exists && \is_readable( $path );
			$writable = $exists && \is_writable( $path );
			$ok       = $exists && $readable && $writable;

			$checks[] = [
				'id'      => 'dir_' . Format::slugify( $label ),
				'label'   => $label,
				'status'  => $ok ? 'pass' : 'critical',
				'message' => match ( true ) {
					! $exists   => \sprintf( smliser__( '%s does not exist.' ), $path ),
					! $readable => \sprintf( smliser__( '%s exists but is not readable.' ), $path ),
					! $writable => \sprintf( smliser__( '%s exists but is not writable.' ), $path ),
					default     => \sprintf( smliser__( '%s is readable and writable.' ), $path ),
				},
				'recommendation' => $ok
					? null
					: \sprintf( smliser__( 'Create %s if missing and ensure the web server process can read and write to it.' ), $path ),
			];
		}

		// Web server document root: only public/ should be reachable.
		$document_root_check = $this->check_document_root();

		if ( null !== $document_root_check ) {
			$checks[] = $document_root_check;
		}

		// Database Connection is a separate check (database_check()):
		// inspecting the connection also measures the database size, which can be slow.

		// Failed/stuck jobs.
		// Failed jobs leave the queue for the archive, so count the archive.
		$failed_count = $this->job_queue->count_failed_jobs();
		$checks[]     = [
			'id'      => 'failed_jobs',
			'label'   => smliser__( 'Failed Jobs' ),
			'status'  => 0 === $failed_count ? 'pass' : ( $failed_count < 50 ? 'warning' : 'critical' ),
			'message' => 0 === $failed_count
				? smliser__( 'No failed jobs in the archive.' )
				: \sprintf( smliser__( '%d failed job(s) in the archive.' ), $failed_count ),
			'recommendation' => 0 === $failed_count
				? null
				: smliser__( 'Review the Queue Monitor → Failed tab to diagnose recurring failures.' ),
		];

		$running_count = $this->job_queue->count_jobs_by_status( 'running' );
		$checks[]      = [
			'id'      => 'stuck_jobs',
			'label'   => smliser__( 'Jobs Stuck Running' ),
			'status'  => 0 === $running_count ? 'pass' : 'warning',
			'message' => 0 === $running_count
				? smliser__( 'No jobs currently running.' )
				: \sprintf( smliser__( '%d job(s) currently in a running state.' ), $running_count ),
			'recommendation' => 0 === $running_count
				? null
				: smliser__( 'If this count stays elevated across page reloads, a worker may have died mid-job. Run `queue release-stale` from the CLI.' ),
		];

		// Scheduled task errors.
		$tasks_with_errors = 0;
		foreach ( $this->scheduler->get_tasks_with_state() as $data ) {
			if ( ! empty( $data['state']['last_error'] ) ) {
				$tasks_with_errors++;
			}
		}
		$checks[] = [
			'id'      => 'scheduled_task_errors',
			'label'   => smliser__( 'Scheduled Task Errors' ),
			'status'  => 0 === $tasks_with_errors ? 'pass' : 'critical',
			'message' => 0 === $tasks_with_errors
				? smliser__( 'All scheduled tasks last ran without error.' )
				: \sprintf( smliser__( '%d scheduled task(s) recorded an error on their last run.' ), $tasks_with_errors ),
			'recommendation' => 0 === $tasks_with_errors
				? null
				: smliser__( 'Open the Schedules tab and review the error detail for each affected task.' ),
		];

		$checks[] = $this->package_signing_check();

		return \array_merge(
			$checks,
			$this->installation_state_checks(),
			$this->background_health_checks(),
			$this->update_health_checks(),
			$this->module_health_checks()
		);
	}

	/**
	 * Check that the site signs the app packages it serves.
	 *
	 *  - a valid key: pass;
	 *  - no key: warning, since packages are served unsigned; critical when
	 *    an app type requires signing, since its uploads are refused;
	 *  - a key that is not valid: critical, since it was meant to sign.
	 *
	 * @return array{id: string, label: string, status: string, message: string, recommendation: ?string}
	 */
	private function package_signing_check() : array {
		$status   = $this->attestation->key_status();
		$required = $this->registry->attestation_required_types();
		$refused  = [] === $required ? '' : \sprintf( smliser__( ' Uploads of %s are refused until it is.' ), \implode( ', ', \array_map( fn( string $type ) : string => $this->registry->get_app_type_label( $type, true ), $required ) ) );
		$fix      = \sprintf( smliser__( 'See Tools → Signing Key for how to set %s.' ), HostingAttestation::ENV_KEY );

		return match ( $status ) {
			HostingAttestation::KEY_CONFIGURED => $this->make_check(
				'package_signing',
				smliser__( 'Package Signing' ),
				'pass',
				\sprintf( smliser__( 'App packages are signed. Key fingerprint: %s.' ), (string) $this->attestation->fingerprint() )
			),
			HostingAttestation::KEY_INVALID => $this->make_check(
				'package_signing',
				smliser__( 'Package Signing' ),
				'critical',
				\sprintf( smliser__( '%s is set but is not a base64 Ed25519 secret key, so packages are stored unsigned.%s' ), HostingAttestation::ENV_KEY, $refused ),
				$fix
			),
			default => $this->make_check(
				'package_signing',
				smliser__( 'Package Signing' ),
				[] === $required ? 'warning' : 'critical',
				\sprintf( smliser__( 'No signing key is set, so apps cannot check that their updates came from this site.%s' ), $refused ),
				$fix
			),
		};
	}

	/**
	 * Report broken installed modules and enabled extensions that cannot resolve.
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	private function module_health_checks() : array {
		$checks = [];
		$enabled = $this->extensions->enabled_slugs();
		$resolved = $this->extensions->resolve();

		foreach ( $this->extensions->installed() as $slug => $extension ) {
			if ( $extension instanceof ExtensionException ) {
				$is_enabled = in_array( $slug, $enabled, true );
				$checks[] = $this->make_check(
					'extension_' . Format::slugify( $slug ),
					sprintf( 'Extension: %s', $slug ),
					$is_enabled ? 'critical' : 'warning',
					smliser__( 'Invalid installed extension: ' ) . $extension->getMessage(),
					$is_enabled ? smliser__( 'Disable or reinstall this extension before relying on its functionality.' ) : smliser__( 'Reinstall or remove this extension folder.' )
				);
			}
		}

		foreach ( $resolved['skipped'] as $slug => $reason ) {
			$checks[] = $this->make_check(
				'extension_unavailable_' . Format::slugify( $slug ),
				sprintf( smliser__( 'Extension Unavailable: %s' ), $slug ),
				'critical',
				$reason,
				smliser__( 'Fix the reported manifest, compatibility, namespace, dependency, or load-order issue, then re-enable the extension.' )
			);
		}

		$active = $this->themes->active_slug();
		foreach ( $this->themes->installed() as $slug => $theme ) {
			if ( $theme instanceof ThemeException ) {
				$is_active = $slug === $active;
				$checks[] = $this->make_check(
					'theme_' . Format::slugify( $slug ),
					sprintf( 'Theme: %s', $slug ),
					$is_active ? 'critical' : 'warning',
					smliser__( 'Invalid installed theme: ' ) . $theme->getMessage(),
					$is_active ? smliser__( 'Switch to another installed theme or reinstall this theme.' ) : smliser__( 'Reinstall or remove this theme folder.' )
				);
			}
		}

		if ( ThemeManager::DEFAULT_SLUG !== $active ) {
			try {
				$theme = $this->themes->find( $active );
				if ( ! $theme->supports( SMLISER_VER ) ) {
					throw new \RuntimeException( sprintf( 'Theme requires app version %s or later.', $theme->requires ) );
				}
				$this->themes->chain( $theme );
			} catch ( \Throwable $e ) {
				$checks[] = $this->make_check( 'active_theme', smliser__( 'Active Theme' ), 'critical', $e->getMessage(), smliser__( 'Install a compatible theme or switch to another installed theme.' ) );
			}
		}

		if ( [] === $checks ) {
			$checks[] = $this->make_check( 'modules', smliser__( 'Installed Modules' ), 'pass', smliser__( 'Installed extensions and themes are valid; enabled extensions resolve and the active theme is available.' ) );
		}

		return $checks;
	}

	/**
	 * Installation state checks: the state file, maintenance mode, and an
	 * update whose finish step has not run.
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	private function installation_state_checks() : array {
		$checks = [];
		$state  = $this->state->read();

		if ( false === $state ) {
			$checks[] = $this->make_check(
				'installation_state',
				smliser__( 'Installation State' ),
				'critical',
				\sprintf( smliser__( '%s is damaged or unreadable. Updates and the installer refuse to change it.' ), $this->state->path() ),
				smliser__( 'Restore the file from a backup, or check its permissions. Do not delete it: it records that this site is installed.' )
			);
		}

		$reason = $this->maintenance->reason();

		if ( null !== $reason ) {
			$checks[] = $this->make_check(
				'maintenance_mode',
				smliser__( 'Maintenance Mode' ),
				MaintenanceFlag::REASON_UPDATE === $reason ? 'critical' : 'warning',
				MaintenanceFlag::REASON_UPDATE === $reason
					? smliser__( 'The site is in maintenance because an update is being installed or did not finish. Visitors cannot use the site.' )
					: \sprintf(
						$this->maintenance->background_paused()
							? smliser__( 'The site is in maintenance mode (%s). Visitors cannot use the site, and scheduled tasks and queued jobs wait until it ends.' )
							: smliser__( 'The site is in maintenance mode (%s). Visitors cannot use the site.' ),
						$reason
					),
				MaintenanceFlag::REASON_UPDATE === $reason
					? smliser__( 'If no update is running, open the Updates page, or run `smliser update status` to finish or roll it back.' )
					: smliser__( 'Turn maintenance mode off once the work is done: Tools > Maintenance, or `smliser maintenance off`.' )
			);
		}

		if ( CodeChangeDetector::REASON_CHANGED === $this->code_changes->reason() ) {
			$checks[] = $this->make_check(
				'unfinished_update',
				smliser__( 'Unfinished Update' ),
				'critical',
				\sprintf(
					/* translators: 1: version of the code on disk, 2: version state.json records */
					smliser__( 'The code on disk is version %1$s, but state.json records %2$s: new code was installed by an update or copied to the server, and has not been finished. Scheduled tasks and queued jobs are paused until it has.' ),
					\SMLISER_VER,
					$this->code_changes->installed_version() ?? 'another version'
				),
				smliser__( 'Run `smliser update finish` from the console: it runs any pending database migrations and records the new version. To go back instead, roll the update back or restore the previous files.' )
			);
		}

		return $checks;
	}

	/**
	 * Background processing checks: delayed queue jobs and overdue scheduled tasks.
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	private function background_health_checks() : array {
		$checks  = $this->background_setup_checks();
		$delayed = $this->delayed_jobs( self::JOB_DELAY_WARNING_MINUTES );

		if ( 0 === $delayed['count'] ) {
			$checks[] = $this->make_check( 'delayed_jobs', smliser__( 'Queue Worker' ), 'pass', smliser__( 'No job has been waiting to run for more than ' ) . self::JOB_DELAY_WARNING_MINUTES . ' minutes.' );
		} else {
			$critical = $delayed['oldest']->getTimestamp() < \time() - self::JOB_DELAY_CRITICAL_MINUTES * 60;
			$checks[] = $this->make_check(
				'delayed_jobs',
				smliser__( 'Queue Worker' ),
				$critical ? 'critical' : 'warning',
				\sprintf(
					smliser__( '%d job(s) are ready to run but have not been picked up; the oldest has waited since %s. Emails, notifications and updates are delayed until a worker takes them.' ),
					$delayed['count'],
					$this->format_time( $delayed['oldest'] )
				),
				smliser__( 'Tools > Background Processing shows what runs jobs on this site and how to set it up. To clear the backlog now, use "Process queue" on the Queue Monitor page.' )
			);
		}

		$overdue = $this->overdue_tasks();
		$total   = \count( $this->scheduler->get_tasks() );

		if ( empty( $overdue ) ) {
			$checks[] = $this->make_check( 'overdue_tasks', 'Scheduler', 'pass', smliser__( 'Every scheduled task ran on time.' ) );
		} else {
			$all      = \count( $overdue ) === $total;
			$last_run = $this->last_task_run();
			$checks[] = $this->make_check(
				'overdue_tasks',
				'Scheduler',
				$all ? 'critical' : 'warning',
				$all
					? \sprintf(
						smliser__( 'No scheduled task is running on time%s, so the scheduler is not being called. Update checks, license expiry and clean-up tasks are not running.' ),
						null === $last_run ? ' (none has ever run)' : ' (the last ran ' . $this->format_time( $last_run ) . ')'
					)
					: \sprintf(
						smliser__( '%d of %d scheduled tasks are more than %d minutes overdue: %s.' ),
						\count( $overdue ),
						$total,
						self::TASK_OVERDUE_MINUTES,
						\implode( ', ', \array_map( static fn( array $task ) : string => $task['label'], $overdue ) )
					),
				$all
					? smliser__( 'Set up background processing in Tools > Background Processing. To run the due tasks now, use "Run due tasks" on the Schedules page.' )
					: smliser__( 'Open the Schedules page: a task that keeps failing or running too long can hold the others back. "Run due tasks" runs them now.' )
			);
		}

		return $checks;
	}

	/**
	 * Whether anything runs background work, from the heartbeats, and a
	 * recommendation when it runs from the cron URL.
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	private function background_setup_checks() : array {
		$detected = $this->background->detect();
		$last     = $detected['last'];
		$page     = smliser__( 'Tools > Background Processing' );

		if ( null === $detected['mode'] ) {
			if ( $detected['scheduler'] || $detected['worker'] ) {
				$message = $detected['scheduler']
					? smliser__( 'The standalone scheduler is running, but queued jobs need a queue worker to process them.' )
					: smliser__( 'The queue worker is running, but scheduled tasks need an automatic scheduler trigger.' );
				$recommendation = $detected['scheduler']
					? smliser__( 'Start the queue worker shown in Tools > Background Processing. On shared hosting, use the combined `smliser cron` command instead.' )
					: smliser__( 'Add the scheduler cron job shown in Tools > Background Processing, or use the combined `smliser cron` command.' );

				return [ $this->make_check( 'background_processing', smliser__( 'Background Processing' ), 'warning', $message, $recommendation ) ];
			}

			if ( null === $last ) {
				return [ $this->make_check(
					'background_processing',
					smliser__( 'Background Processing' ),
					'critical',
					smliser__( 'Background processing has never run on this site. Update checks, security updates, license expiry, emails and clean-up wait until an administrator runs them.' ),
					\sprintf( smliser__( 'Set it up in %s. On hosting without cron jobs, an external cron service calling the cron URL every 5 minutes is enough.' ), $page )
				) ];
			}

			if ( $detected['worker'] ) {
				return [ $this->make_check(
					'background_processing',
					smliser__( 'Background Processing' ),
					'warning',
					smliser__( 'The queue worker is running, but nothing runs the scheduled tasks, so update checks, license expiry and clean-up do not happen.' ),
					\sprintf( smliser__( 'Add the scheduler cron job shown in %s under "Server cron and queue worker".' ), $page )
				) ];
			}

			return [ $this->make_check(
				'background_processing',
				smliser__( 'Background Processing' ),
				'critical',
				\sprintf(
					smliser__( 'Background processing stopped: it last ran %s ago (%s). Scheduled tasks and queued jobs are waiting.' ),
					BackgroundSetup::describe_age( $last['age'] ),
					$this->runner_label( $last['source'] )
				),
				\sprintf( smliser__( 'Check that the cron job or external service still runs. %s shows each runner\'s last run and the configuration for this server.' ), $page )
			) ];
		}

		$source = $this->runner_label( $last['source'] ?? '' );
		$checks = [ $this->make_check(
			'background_processing',
			smliser__( 'Background Processing' ),
			'pass',
			\sprintf(
				smliser__( '%s runs background work; it last ran %s ago.' ),
				$this->background->modes()[ $detected['mode'] ]['label'] ?? $source,
				BackgroundSetup::describe_age( (int) ( $last['age'] ?? 0 ) )
			)
		) ];

		if ( BackgroundSetup::MODE_URL === $detected['mode'] ) {
			$checks[] = $this->make_check(
				'background_alternative',
				smliser__( 'Background Processing Reliability' ),
				'info',
				smliser__( 'Background work runs only when the external cron service calls the cron URL. If that service stops, so do updates and emails, and each call is limited like any web request.' ),
				\sprintf( smliser__( 'If your hosting offers cron jobs, use the hosting panel cron job in %s instead; on a VPS, use cron with a queue worker.' ), $page )
			);
		}

		return $checks;
	}

	/**
	 * A readable name for a heartbeat source.
	 *
	 * @param string $source One of BackgroundStatus::SOURCE_*.
	 * @return string
	 */
	private function runner_label( string $source ) : string {
		foreach ( $this->background->runners() as $runner ) {
			if ( $runner['source'] === $source ) {
				return $runner['label'];
			}
		}

		return $source;
	}

	/**
	 * Update checks, from the last recorded check (the update server is not contacted).
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, recommendation: ?string}>
	 */
	private function update_health_checks() : array {
		$overview = $this->updates->overview();
		$check    = $overview['check'];
		$checks   = [];

		// What prevents updating; an unfinished update is reported above.
		$blockers = \array_values( \array_diff_key( $this->updates->blockers(), [ 'unfinished' => true ] ) );

		$checks[] = empty( $blockers )
			? $this->make_check( 'update_readiness', smliser__( 'Update Readiness' ), 'pass', smliser__( 'Nothing prevents installing updates.' ) )
			: $this->make_check(
				'update_readiness',
				smliser__( 'Update Readiness' ),
				'critical',
				smliser__( 'Updates cannot be installed: ' ) . \implode( ' ', $blockers ),
				smliser__( 'Fix the problems listed; security releases cannot be installed until then. The Updates page shows the same list.' )
			);

		$checked_at = \strtotime( (string) $check['checked_at'] );

		if ( null !== $check['error'] ) {
			$checks[] = $this->make_check(
				'update_check',
				smliser__( 'Update Check' ),
				'warning',
				smliser__( 'The last check for updates failed: ' ) . $check['error'],
				smliser__( 'Check outbound HTTPS access to the update server (see "Update Server Connection"), then use "Check now" on the Updates page.' )
			);
		} elseif ( false === $checked_at || $checked_at < \time() - self::UPDATE_CHECK_STALE_HOURS * 3600 ) {
			$checks[] = $this->make_check(
				'update_check',
				smliser__( 'Update Check' ),
				'warning',
				false === $checked_at
					? smliser__( 'This site has never checked for updates.' )
					: \sprintf( smliser__( 'The last check for updates was on %s; the scheduler checks every 12 hours.' ), $check['checked_at'] ),
				smliser__( 'Make sure the scheduler runs (see "Scheduler"), or use "Check now" on the Updates page.' )
			);
		} elseif ( $check['available'] ) {
			$checks[] = $this->make_check(
				'update_check',
				smliser__( 'Update Check' ),
				$check['security'] ? 'critical' : 'warning',
				\sprintf(
					$check['security']
						? smliser__( 'Version %1$s is available and fixes a security issue; this site runs %2$s.' )
						: smliser__( 'Version %1$s is available; this site runs %2$s.' ),
					$check['latest'],
					\SMLISER_VER
				),
				null !== $overview['queued']
					? smliser__( 'An install is queued; make sure the queue worker is running.' )
					: smliser__( 'Install it from the Updates page.' )
			);
		} else {
			$checks[] = $this->make_check( 'update_check', smliser__( 'Update Check' ), 'pass', \sprintf( smliser__( '%s %s is the latest version (checked %s).' ), \SMLISER_APP_NAME, \SMLISER_VER, $check['checked_at'] ) );
		}

		$attempt = $overview['attempt'];

		if ( null !== $attempt && empty( $attempt['ok'] ) && null === $overview['queued'] ) {
			$checks[] = $this->make_check(
				'update_attempt',
				smliser__( 'Last Update Attempt' ),
				'warning',
				\sprintf( smliser__( 'The last queued %s, at %s, failed.' ), 'rollback' === ( $attempt['action'] ?? '' ) ? 'rollback' : 'update', $attempt['at'] ?? '?' ),
				smliser__( 'The Updates page shows its output under History.' )
			);
		}

		if ( UpdateService::AUTO_OFF === $overview['auto'] ) {
			$checks[] = $this->make_check(
				'automatic_updates',
				smliser__( 'Automatic Updates' ),
				'info',
				smliser__( 'Automatic updates are off, so security releases are only installed when an administrator does it.' ),
				smliser__( 'Consider installing security releases automatically (Updates page).' )
			);
		}

		return $checks;
	}

	/*
	|--------------------
	| CHECK BUILDERS
	|--------------------
	*/

	/**
	 * Build one check entry.
	 *
	 * @param string      $id             Unique check ID.
	 * @param string      $label          Check name.
	 * @param string      $status         pass, info, warning or critical.
	 * @param string      $message        What was found.
	 * @param string|null $recommendation What to do about it.
	 * @return array{id: string, label: string, status: string, message: string, recommendation: ?string}
	 */
	private function make_check( string $id, string $label, string $status, string $message, ?string $recommendation = null ) : array {
		return \compact( 'id', 'label', 'status', 'message', 'recommendation' );
	}

	/**
	 * Check that the web server serves the public/ folder, not the folder above it.
	 *
	 * Compares the request's document root with public/:
	 *  - the same folder: pass;
	 *  - a parent of public/ (the application folder, or a folder above it):
	 *    every file in the application folder is inside the web root. The
	 *    root .htaccess shipped with the application keeps them unreachable on
	 *    Apache and LiteSpeed, so that is a warning; on other servers, or
	 *    without that file, it is critical;
	 *  - anything else (aliases, proxies, a CLI request): not reported, since
	 *    the layout cannot be told from here.
	 *
	 * @return array{id: string, label: string, status: string, message: string, recommendation: ?string}|null
	 */
	private function check_document_root() : ?array {
		$document_root = \realpath( (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) );
		$public        = \realpath( \SMLISER_ROOT . 'public' );

		if ( false === $document_root || false === $public || '' === (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ) {
			return null;
		}

		$check = [
			'id'             => 'document_root',
			'label'          => smliser__( 'Web Server Document Root' ),
			'status'         => 'pass',
			'message'        => \sprintf( smliser__( 'The web server serves %s, so only public files can be reached.' ), $public ),
			'recommendation' => null,
		];

		if ( $document_root === $public ) {
			return $check;
		}

		// The document root must be public/ itself or one of its parents to be judged here.
		if ( ! \str_starts_with( $public . \DIRECTORY_SEPARATOR, \rtrim( $document_root, '/\\' ) . \DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		$software  = \strtolower( (string) ( $_SERVER['SERVER_SOFTWARE'] ?? '' ) );
		$htaccess  = \SMLISER_ROOT . '.htaccess';
		$protected = ( \str_contains( $software, 'apache' ) || \str_contains( $software, 'litespeed' ) )
			&& $this->fs->is_file( $htaccess )
			&& \str_contains( (string) $this->fs->get_contents( $htaccess ), '# BEGIN Smart License Server' );

		$check['status']  = $protected ? 'warning' : 'critical';
		$check['message'] = $protected
			? \sprintf( smliser__( 'The web server serves %s instead of its public folder. The .htaccess file in that folder keeps everything outside public unreachable, but the whole application folder depends on it.' ), $document_root )
			: \sprintf( smliser__( 'The web server serves %s instead of its public folder, and nothing stops visitors from downloading files outside public, such as .env with the database password and application secrets.' ), $document_root );
		$check['recommendation'] = \sprintf(
			smliser__( 'In your hosting control panel (or web server configuration), set the document root of this site to %s.%s' ),
			$public,
			$protected
				? ' Until then, do not delete or edit the Smart License Server block in ' . $htaccess . '.'
				: ' Do this now. Ready-made configurations are in ' . \SMLISER_ROOT . 'server/.'
		);

		return $check;
	}
}
