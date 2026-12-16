<?php
/**
 * Admin Greeting class file.
 *
 * @package Callismart\AdminGreeting
 */

declare( strict_types = 1 );

namespace Callismart\AdminGreeting;

use DateTimeImmutable;

/**
 * Text used by the Admin Greeting extension.
 */
final class AdminGreeting {

	/**
	 * The greeting.
	 *
	 * @return string
	 */
	public static function greeting() : string {
		return smliser__( 'Hello from the Admin Greeting extension.' );
	}

	/**
	 * Build a greeting for the admin dashboard.
	 *
	 * @param string              $name
	 * @param DateTimeImmutable|null $now
	 * @return string
	 */
	public static function admin_greeting( string $name, ?DateTimeImmutable $now = null ) : string {
		$name = trim( $name );

		if ( '' === $name ) {
			$name = smliser__( 'there' );
		}

		$hour = ( $now ?? new DateTimeImmutable( 'now', \smliser_display_timezone() ) )->format( 'G' );
		$part = match ( true ) {
			$hour < 12 => smliser__( 'Good morning, %s' ),
			$hour < 18 => smliser__( 'Good afternoon, %s' ),
			default    => smliser__( 'Good evening, %s' ),
		};

		/* translators: %s: current user's display name. */
		return sprintf( $part, $name );
	}
}
