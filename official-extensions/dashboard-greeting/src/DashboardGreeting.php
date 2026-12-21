<?php
/**
 * Dashboard Greeting class file.
 *
 * @package Callismart\DashboardGreeting
 */

declare( strict_types = 1 );

namespace Callismart\DashboardGreeting;

use DateTimeImmutable;

/**
 * Text used by the Dashboard Greeting extension.
 */
final class DashboardGreeting {

	/**
	 * Build a greeting for the admin dashboard.
	 *
	 * @param string              $name
	 * @param DateTimeImmutable|null $now
	 * @return string
	 */
	public static function greeting( string $name, ?DateTimeImmutable $now = null ) : string {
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
