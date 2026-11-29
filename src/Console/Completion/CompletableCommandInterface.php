<?php
/**
 * Completable command interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Console\Completion
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Console\Completion;

/**
 * Optional contract for commands that can suggest argument values.
 *
 * Command names, subcommands and options are completed for every
 * command from its get_subcommands() and help() text. A command
 * implements this interface only when it can also suggest the values
 * of its positional arguments (adapter IDs, slugs, locales, ...).
 *
 * Only the interactive shell asks for these values: the generated
 * shell scripts are static and never boot the application per Tab.
 */
interface CompletableCommandInterface {

	/**
	 * Suggest values for the argument being typed.
	 *
	 * Return every value that fits the position; the completer filters
	 * them by what has been typed so far. Keep it cheap: it runs on
	 * every Tab press.
	 *
	 * @param string|null $subcommand The subcommand typed, or null when there is none.
	 * @param string[]    $arguments  Words already typed after the subcommand
	 *                                (options included), excluding the current one.
	 * @param string      $current    The partial word being completed.
	 * @return string[]
	 */
	public function complete( ?string $subcommand, array $arguments, string $current ) : array;
}
