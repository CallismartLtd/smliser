<?php
/**
 * Translations for the callismart/cache library.
 *
 * @package SmartLicenseServer\Cache
 * @since   0.5.0
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Cache;

use Callismart\Cache\Translation;
use SmartLicenseServer\I18n\I18n;
use SmartLicenseServer\I18n\TranslatorInterface;

/**
 * Connects the cache library's translation hook to the app translator and
 * lists the library's strings for the string extractor.
 *
 * The library passes English text to Translation::__(). Those calls are
 * not in the extractor's sources, so strings() repeats every one of them as
 * a literal smliser__() call; that keeps them in languages/smliser.pot.
 * CacheClientTranslationsTest fails when the list and the library drift apart.
 */
final class CacheClientTranslations {
	/**
	 * Translate the library's strings with the app translator, in the "smliser" domain.
	 *
	 * The translator is looked up on every call, so a locale switched later still applies.
	 *
	 * @return void
	 */
	public static function install() : void {
		Translation::set_translator(
			static fn ( string $text ) : string => I18n::translator()->translate( $text, TranslatorInterface::DEFAULT_DOMAIN )
		);
	}

	/**
	 * Every string the library translates. Never called at runtime; read by
	 * the string extractor and the drift test.
	 *
	 * @return string[]
	 */
	public static function strings() : array {
		return [
			smliser__( 'APCu Cache' ),
			smliser__( 'APCu is not available. Ensure the APCu extension is installed and apc.enabled (or apc.enable_cli for CLI environments) is set to 1 in your php.ini.' ),
			smliser__( 'APCu probe read failed — the key was not found immediately after writing.' ),
			smliser__( 'APCu probe read returned unexpected data — the stored value was corrupted.' ),
			smliser__( 'APCu probe write failed. Shared memory may be full or misconfigured.' ),
			smliser__( 'Absolute path to the directory of the cache file. Use a local disk: file locks are not reliable on network file systems.' ),
			smliser__( 'Absolute path to the directory where the SQLite cache database will be stored. Must be within the writable repository path.' ),
			smliser__( 'Amount of memory SQLite can use for its page cache. Enter in megabytes(default: 4 MB).' ),
			smliser__( 'Binary File Cache' ),
			smliser__( 'Cache Directory' ),
			smliser__( 'Cache File Name' ),
			smliser__( 'Cache Memory (MB)' ),
			/* translators: %s: directory path */
			smliser__( 'Could not create a file in the cache directory: %s' ),
			/* translators: 1: host name, 2: port */
			smliser__( 'Could not connect to Redis at %s:%d. Check that the server is running and the host/port are correct.' ),
			/* translators: 1: host name, 2: port, 3: Memcached result message */
			smliser__( 'Could not delete probe key from Memcached at %s:%d (result: %s).' ),
			/* translators: 1: host name, 2: port */
			smliser__( 'Could not delete probe key from Redis at %s:%d.' ),
			smliser__( 'Could not open SQLite database.' ),
			/* translators: 1: host name, 2: port, 3: Memcached result message */
			smliser__( 'Could not read probe key from Memcached at %s:%d (result: %s).' ),
			/* translators: 1: host name, 2: port */
			smliser__( 'Could not read probe key from Redis at %s:%d — key was not found immediately after writing.' ),
			/* translators: 1: database number, 2: host name, 3: port */
			smliser__( 'Could not select Redis database %d on %s:%d. The database index may be out of range.' ),
			/* translators: 1: host name, 2: port */
			smliser__( 'Could not write probe key to Redis at %s:%d. The server may be read-only or out of memory.' ),
			/* translators: 1: host name, 2: port, 3: Memcached result message */
			smliser__( 'Could not write to Memcached at %s:%d (result: %s). Check that the server is running and accepting connections.' ),
			smliser__( 'Database Index' ),
			smliser__( 'Disk Storage Limit (MB)' ),
			/* translators: %s: directory path */
			smliser__( 'File locking does not work in the cache directory: %s' ),
			smliser__( 'Key Prefix' ),
			smliser__( 'Leave blank if the server has no AUTH configured.' ),
			smliser__( 'Maximum size of the cache file. When it is reached, expired and replaced entries are removed first, then the oldest entries.' ),
			smliser__( 'Maximum disk space the cache database is allowed to occupy. Once reached, further writes will fail until space is cleared.' ),
			smliser__( 'Memcached server hostname or IP address.' ),
			smliser__( 'Memcached server port. Typically 11211.' ),
			/* translators: %s: default file name */
			smliser__( 'Name of the cache file (default: %s). Letters, digits, dots, hyphens and underscores.' ),
			smliser__( 'Optional string prepended to every cache key to avoid collisions in shared environments.' ),
			smliser__( 'Optional string prepended to every key to avoid collisions in shared environments.' ),
			smliser__( 'Password' ),
			smliser__( 'Port' ),
			smliser__( 'Probe read returned unexpected data — the value was corrupted in transit.' ),
			smliser__( 'Redis Cache' ),
			/* translators: 1: host name, 2: port */
			smliser__( 'Redis authentication failed for %s:%d. Check your password.' ),
			/* translators: 1: host name, 2: port, 3: error message */
			smliser__( 'Redis error on %s:%d — %s' ),
			smliser__( 'Redis logical database index (0–15). Defaults to 0.' ),
			smliser__( 'Redis server hostname or IP address.' ),
			smliser__( 'Redis server port. Typically 6379.' ),
			smliser__( 'Runtime Cache' ),
			smliser__( 'Runtime cache probe delete failed unexpectedly.' ),
			smliser__( 'Runtime cache probe key still exists after deletion.' ),
			smliser__( 'Runtime cache probe read returned unexpected data.' ),
			smliser__( 'Runtime cache probe write failed unexpectedly.' ),
			smliser__( 'SQLite Cache' ),
			/* translators: %s: directory path */
			smliser__( 'SQLite cache directory does not exist: %s' ),
			/* translators: %s: directory path */
			smliser__( 'SQLite cache directory is not writable: %s' ),
			smliser__( 'SQLite cache path is not configured.' ),
			smliser__( 'SQLite probe read returned unexpected value.' ),
			smliser__( 'SQLite probe write failed.' ),
			smliser__( 'Server Host' ),
			/* translators: %s: directory path */
			smliser__( 'The cache directory does not exist: %s' ),
			/* translators: %s: directory path */
			smliser__( 'The cache directory is not writable: %s' ),
			smliser__( 'The cache directory is not configured.' ),
			smliser__( 'The cache file probe read returned an unexpected value.' ),
			smliser__( 'The cache file probe write failed.' ),
			/* translators: %s: file path */
			smliser__( 'The cache file is not readable and writable: %s' ),
			smliser__( 'The Memcached extension is not available on this server.' ),
			smliser__( 'The Redis extension is not available on this server.' ),
			/* translators: %s: default file name */
			smliser__( 'The SQLite database file name(default: %s).' ),
			/* translators: %s: error message */
			smliser__( 'Unexpected error while testing APCu — %s' ),
			/* translators: 1: host name, 2: port, 3: error message */
			smliser__( 'Unexpected error while testing Memcached at %s:%d — %s' ),
			/* translators: %s: error message */
			smliser__( 'Unexpected error while testing Runtime cache — %s' ),
		];
	}
}
