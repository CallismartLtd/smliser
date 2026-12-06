<?php
/**
 * Changelog stamper class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Build
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Build;

/**
 * Turns the changelog's "## [Unreleased]" section into the release's section.
 *
 * changelog.md follows Keep a Changelog: changes waiting for a release sit
 * under "## [Unreleased]". A production build of version X, when the
 * changelog has no "## [X]" section yet, renames that heading to
 * "## [X] - <date>" and puts a new, empty "## [Unreleased]" above it. This
 * runs on the repository's changelog.md before it is copied into the build,
 * so the package ships the dated section, and `build.php --release` finds
 * the notes it publishes.
 *
 * Nothing else is touched: the entries, their order and the rest of the
 * file stay byte for byte.
 */
final class ChangelogStamper {

	/** The version already has its section; nothing to do. */
	public const PRESENT = 'present';

	/** [Unreleased] was renamed to the version. */
	public const STAMPED = 'stamped';

	/** [Unreleased] has no entries: there is nothing to release under the version. */
	public const EMPTY = 'empty';

	/** The changelog or its [Unreleased] heading is missing. */
	public const MISSING = 'missing';

	/**
	 * Stamp the changelog for a version, when it needs it.
	 *
	 * @param string $file    Path of changelog.md.
	 * @param string $version Version being built, e.g. "1.2.0".
	 * @param string $date    Release date, YYYY-MM-DD.
	 * @return string One of the class constants.
	 * @throws BuildException When the stamped changelog cannot be written.
	 */
	public static function stamp( string $file, string $version, string $date ) : string {
		$text = is_file( $file ) ? file_get_contents( $file ) : false;

		if ( false === $text ) {
			return self::MISSING;
		}

		$stamped = self::stamp_text( $text, $version, $date, $result );

		if ( self::STAMPED === $result && false === file_put_contents( $file, $stamped ) ) {
			throw new BuildException( "Could not write {$file}." );
		}

		return $result;
	}

	/**
	 * Stamp changelog text (no file access).
	 *
	 * @param string      $text    Changelog contents.
	 * @param string      $version Version.
	 * @param string      $date    Release date, YYYY-MM-DD.
	 * @param string|null $result  Set to one of the class constants.
	 * @return string The text, stamped or unchanged.
	 */
	public static function stamp_text( string $text, string $version, string $date, ?string &$result = null ) : string {
		if ( 1 === preg_match( '/^## \[' . preg_quote( $version, '/' ) . '\]/m', $text ) ) {
			$result = self::PRESENT;
			return $text;
		}

		if ( 1 !== preg_match( '/^## \[Unreleased\][ \t]*\R/mi', $text, $heading, PREG_OFFSET_CAPTURE ) ) {
			$result = self::MISSING;
			return $text;
		}

		$start = $heading[0][1];
		$body  = substr( $text, $start + strlen( $heading[0][0] ) );
		$next  = preg_match( '/^## \[/m', $body, $match, PREG_OFFSET_CAPTURE ) ? $match[0][1] : strlen( $body );

		if ( '' === trim( substr( $body, 0, $next ) ) ) {
			$result = self::EMPTY;
			return $text;
		}

		$result = self::STAMPED;

		return substr( $text, 0, $start ) . "## [Unreleased]\n\n## [{$version}] - {$date}\n" . $body;
	}
}
