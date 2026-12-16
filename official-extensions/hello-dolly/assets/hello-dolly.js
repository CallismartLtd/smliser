( function () {
	'use strict';

	const menu = document.querySelector( '[data-hello-dolly-endpoint], [data-hello-dolly-quotes]' );

	if ( ! menu ) {
		return;
	}

	const label = menu.querySelector( '.label' ) || Array.from( menu.children ).find( function ( child ) {
		return 'SPAN' === child.tagName;
	} );

	if ( ! label ) {
		return;
	}

	const viewport = document.createElement( 'span' );
	viewport.className = 'hello-dolly-quote-viewport';
	label.replaceWith( viewport );
	viewport.appendChild( label );

	const measure = function () {
		menu.classList.remove( 'is-scrolling' );
		label.style.removeProperty( '--hello-dolly-shift' );
		void label.offsetWidth;

		const overflow = label.scrollWidth - viewport.clientWidth;

		if ( overflow > 1 ) {
			label.style.setProperty( '--hello-dolly-shift', `${ -overflow }px` );
			menu.classList.add( 'is-scrolling' );
		}
	};

	const apply_quotes = function ( quotes ) {
		if ( ! Array.isArray( quotes ) || quotes.length < 2 ) {
			measure();
			return;
		}

		let index = Math.max( 0, quotes.indexOf( label.textContent ) );

		measure();
		window.setInterval( function () {
			index = ( index + 1 ) % quotes.length;
			label.textContent = quotes[ index ];
			menu.setAttribute( 'title', quotes[ index ] );
			measure();
		}, 9000 );
	};

	if ( 'ResizeObserver' in window ) {
		new ResizeObserver( measure ).observe( viewport );
	} else {
		window.addEventListener( 'resize', measure );
	}

	const encoded_quotes = menu.dataset.helloDollyQuotes;

	if ( encoded_quotes ) {
		try {
			apply_quotes( JSON.parse( encoded_quotes ) );
		} catch ( error ) {
			measure();
		}
		return;
	}

	fetch( menu.dataset.helloDollyEndpoint, {
		credentials: 'same-origin',
		headers: {
			Accept: 'application/json',
		},
	} )
		.then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'Hello Dolly quote request failed.' );
			}

			return response.json();
		} )
		.then( function ( payload ) {
			apply_quotes( payload?.data?.quotes );
		} )
		.catch( function () {
			measure();
		} );
}() );
