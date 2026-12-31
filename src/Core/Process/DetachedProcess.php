<?php
/**
 * Detached process class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Core\Process
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Core\Process;

use Throwable;

/**
 * Starts a program without waiting for it to finish.
 *
 * Used for maintenance operations that must outlive the HTTP request that
 * started them (for example a backup restore run by a PHP CLI child). The
 * child is started with proc_open() without a shell, its standard streams
 * point at /dev/null (or NUL on Windows) or a log file, and the parent does
 * not call proc_close() or read any pipe. The descriptor resource is released
 * when this object goes out of scope; the child keeps running.
 *
 * This requires the same PHP process functions as Process::run(). Callers
 * that need command-line arguments must build the argv list themselves (see
 * PhpCli::find() for the PHP CLI binary).
 */
final class DetachedProcess {

	/**
	 * Start a program in the background.
	 *
	 * @param list<string> $command Program and arguments (no shell).
	 * @param string       $cwd     Working directory.
	 * @param string|null  $log     File the child's standard output and error are appended to.
	 *                              Null discards both.
	 * @param array<string, string> $env Extra environment variables for the child.
	 * @return array{started: bool, error?: string}
	 */
	public static function spawn( array $command, string $cwd, ?string $log = null, array $env = [] ) : array {
		if ( [] === $command ) {
			return [ 'started' => false, 'error' => 'No command was given.' ];
		}

		if ( ! Process::can_run() ) {
			return [
				'started' => false,
				'error'   => smliser__( 'PHP cannot start programs on this server (proc_open is unavailable).' ),
			];
		}

		$null = '\\' === DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null';
		$out  = null !== $log && '' !== $log ? [ 'file', $log, 'a' ] : [ 'file', $null, 'w' ];
		$descriptors = [
			0 => [ 'file', $null, 'r' ],
			1 => $out,
			2 => $out,
		];

		$current     = getenv();
		$environment = [] !== $env ? array_merge( is_array( $current ) ? $current : [], $env ) : null;

		try {
			$process = @proc_open( $command, $descriptors, $pipes, $cwd, $environment );
		} catch ( Throwable $e ) {
			return [ 'started' => false, 'error' => $e->getMessage() ];
		}

		if ( ! is_resource( $process ) ) {
			return [
				'started' => false,
				'error'   => sprintf( smliser__( 'The program "%s" could not be started.' ), $command[0] ),
			];
		}

		// No pipes were requested. Drop the handle without proc_close(): the
		// child must not keep this request waiting.
		unset( $process );

		return [ 'started' => true ];
	}
}
