( function () {
	'use strict';

	const snow = document.createElement( 'div' );
	snow.className = 'make-it-snow';
	snow.setAttribute( 'aria-hidden', 'true' );
	document.body.appendChild( snow );

	const motionQuery = window.matchMedia( '( prefers-reduced-motion: reduce )' );

	if ( motionQuery.matches ) {
		return;
	}

	const random = function ( min, max ) {
		return min + Math.random() * ( max - min );
	};

	const snowflake = function () {
		const flake = document.createElement( 'span' );
		flake.className = 'make-it-snowflake ' + ( Math.random() < 0.28 ? 'make-it-snowflake--crystal' : 'make-it-snowflake--soft' );
		flake.style.left = `${ random( -2, 102 ) }%`;
		flake.style.setProperty( '--snow-size', `${ random( 0.2, 0.8 ) }rem` );
		flake.style.setProperty( '--snow-drift', `${ random( -12, 12 ) }rem` );
		flake.style.setProperty( '--snow-duration', `${ random( 6, 13 ) }s` );
		flake.style.setProperty( '--snow-sway', `${ random( 0.4, 1.8 ) }rem` );
		flake.style.setProperty( '--snow-sway-duration', `${ random( 1.6, 3.8 ) }s` );
		flake.style.setProperty( '--snow-spin', `${ random( 90, 540 ) * ( Math.random() < 0.5 ? -1 : 1 ) }deg` );
		flake.style.setProperty( '--snow-opacity', `${ random( 0.35, 0.95 ) }` );

		const body = document.createElement( 'span' );
		body.className = 'make-it-snowflake-body';
		body.style.animationDelay = `-${ random( 0, 4 ) }s`;
		flake.appendChild( body );

		flake.addEventListener( 'animationend', function ( event ) {
			if ( event.target === flake ) {
				flake.remove();
			}
		} );
		snow.appendChild( flake );
	};

	const timer = window.setInterval( snowflake, 160 );

	motionQuery.addEventListener( 'change', function ( event ) {
		if ( event.matches ) {
			window.clearInterval( timer );
			snow.replaceChildren();
		}
	} );
}() );
