( function () {
	'use strict';

	const snow = document.createElement( 'div' );
	snow.className = 'make-it-snow';
	snow.setAttribute( 'aria-hidden', 'true' );
	document.body.appendChild( snow );

	if ( window.matchMedia( '( prefers-reduced-motion: reduce )' ).matches ) {
		return;
	}

	const snowflake = function () {
		const flake = document.createElement( 'span' );
		flake.className = 'make-it-snowflake';
		flake.style.left = `${ Math.random() * 100 }%`;
		flake.style.setProperty( '--snow-size', `${ 0.2 + Math.random() * 0.45 }rem` );
		flake.style.setProperty( '--snow-drift', `${ ( Math.random() - 0.5 ) * 16 }rem` );
		flake.style.setProperty( '--snow-duration', `${ 5 + Math.random() * 7 }s` );
		flake.addEventListener( 'animationend', function () {
			flake.remove();
		}, { once: true } );
		snow.appendChild( flake );
	};

	window.setInterval( snowflake, 180 );
}() );
