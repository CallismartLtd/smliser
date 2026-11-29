<?php
/**
 * Console kernel class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Kernel
 * @since 0.2.0
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Kernel;

use Callismart\DBPrism\Database;
use SmartLicenseServer\Console\RootGuard;
use SmartLicenseServer\Environments\Application\ApplicationEnvironment;

/**
 * Console kernel coordinates console command lifecycle.
 *
 * @package SmartLicenseServer\Environments\Application\Kernel
 * @since 0.2.0
 */
class ConsoleKernel extends Kernel {

	/**
	 * Exit code.
	 *
	 * @var int
	 */
	protected int $exit_code = 0;

	/**
	 * Whether the run was refused before the application booted.
	 *
	 * @var bool
	 */
	protected bool $refused = false;

	/**
	 * Decides whether the console may run as the current user.
	 *
	 * @var RootGuard
	 */
	protected RootGuard $root_guard;

	/**
	 * Stream the root guard reports to.
	 *
	 * @var resource
	 */
	protected mixed $stderr = \STDERR;

	/**
	 * Constructor.
	 *
	 * All execution dependencies are explicitly declared and resolved
	 * by the container when this class is retrieved.
	 *
	 * @param ApplicationEnvironment    $app     The application environment adapter.
	 * @param ExecutionHandlerInterface $handler The CLI command handler strategy.
	 * @param Database                  $db      Database instance.
	 */
	public function __construct(
		protected ApplicationEnvironment $app,
		protected ExecutionHandlerInterface $handler,
		protected Database $db
	) {
		$this->root_guard = new RootGuard();
	}

	/**
	 * Replace the root guard, e.g. in tests.
	 *
	 * @param RootGuard     $guard
	 * @param resource|null $stderr Optional stream for its error or warning.
	 * @return static
	 */
	public function with_root_guard( RootGuard $guard, mixed $stderr = null ) : static {
		$this->root_guard = $guard;

		if ( is_resource( $stderr ) ) {
			$this->stderr = $stderr;
		}

		return $this;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Refuses to run as root, unless allowed, before the application
	 * boots: booting already writes files (cache, logs, sessions) that
	 * would otherwise end up owned by root.
	 */
	public function boot() : static {
		if ( ! $this->root_guard->check( $_SERVER['argv'] ?? [], $this->stderr ) ) {
			$this->refused   = true;
			$this->exit_code = RootGuard::EXIT_REFUSED;

			return $this;
		}

		$this->app->boot();

		return $this;
	}

	/**
	 * {@inheritdoc}
	 */
	public function run() : static {
		if ( $this->refused ) {
			return $this;
		}

		$this->exit_code = $this->handler->handle();

		return $this;
	}

	/**
	 * {@inheritdoc}
	 */
	public function terminate() : never {
		$this->db->close();

		exit( $this->exit_code );
	}
}
