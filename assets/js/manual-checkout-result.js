( function () {
	'use strict';

	document.addEventListener( 'smliser:form-success', event => {
		const form = event.target;
		if ( ! form.matches( '[data-smliser-manual-checkout]' ) || ! window.SmliserCheckoutResult ) return;
		const result = document.querySelector( '[data-smliser-manual-result]' );
		if ( ! result ) return;
		event.preventDefault();
		window.SmliserCheckoutResult.openRequest( result, event.detail ).then( () => {
			form.hidden = true;
		} ).catch( () => {
			// The successful submission remains visible; do not submit it twice.
		} );
	} );
} )();
