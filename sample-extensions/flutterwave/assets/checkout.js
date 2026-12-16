/**
 * Flutterwave's payment widget for the server's checkout page.
 *
 * Loaded by the checkout (assets/js/checkout.js) from the widget step that
 * FlutterwaveProvider::start_payment() returns. Opens Flutterwave's inline
 * modal with that step's config, then hands the transaction ID back to the
 * checkout, which asks the server to verify it with Flutterwave's API.
 */
( () => {
	'use strict';

	const SDK = 'https://checkout.flutterwave.com/v3.js';

	let sdk = null;

	/**
	 * Load Flutterwave's inline SDK once.
	 *
	 * @returns {Promise<void>}
	 */
	const loadSdk = () => {
		if ( 'function' === typeof window.FlutterwaveCheckout ) {
			return Promise.resolve();
		}

		sdk ??= new Promise( ( resolve, reject ) => {
			const script   = document.createElement( 'script' );
			script.src     = SDK;
			script.async   = true;
			script.onload  = () => resolve();
			script.onerror = () => {
				sdk = null;
				reject( new Error( 'Flutterwave could not be loaded.' ) );
			};
			document.head.appendChild( script );
		} );

		return sdk;
	};

	window.smliserCheckout?.register( 'flutterwave', async ( config, checkout ) => {
		try {
			await loadSdk();
		} catch ( err ) {
			checkout.errored( err );
			return;
		}

		let reported = false;
		let modal    = null;

		modal = window.FlutterwaveCheckout( {
			...config,
			callback: ( payment ) => {
				reported = true;
				setTimeout(() => {
					modal?.close?.();
				}, 5000);

				// The ID only helps find the payment: the server asks Flutterwave about it.
				const id = payment?.transaction_id;
				checkout.verify( null == id ? {} : { transaction_id: String( id ) } );
			},
			onclose: () => {
				if ( ! reported ) {
					checkout.dismissed();
				}
			},
		} );
	} );
} )();
