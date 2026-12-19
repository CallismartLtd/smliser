/**
 * PayPal's buttons for the server's checkout page.
 *
 * Loaded by the checkout (assets/js/checkout.js) from the widget step that
 * PayPalProvider::start_payment() returns. For a one-time order it renders
 * PayPal's Buttons into the checkout's panel (checkout.container) and captures
 * the order when the server verifies it. Subscriptions are not rendered inline:
 * PayPal Buttons accepting a server-created subscription ID is unconfirmed, so
 * they go to PayPal's approval URL instead.
 *
 * When there is no panel, or the SDK will not load (or is already loaded for a
 * different currency), it falls back to the approval URL, so the buyer still
 * pays.
 */
( () => {
	'use strict';

	const SDK = 'https://www.paypal.com/sdk/js';

	let sdk = null;
	let sdkCurrency = '';

	/**
	 * Load PayPal's SDK once, for one currency. A second currency needs a fresh
	 * script, so it is reported as a mismatch and the caller redirects.
	 *
	 * @param {string} clientId
	 * @param {string} currency
	 * @returns {Promise<void>}
	 */
	const loadSdk = ( clientId, currency ) => {
		if ( sdk ) {
			return sdkCurrency === currency ? sdk : Promise.reject( new Error( 'PayPal is already loaded for another currency.' ) );
		}

		sdkCurrency = currency;

		sdk = new Promise( ( resolve, reject ) => {
			const script = document.createElement( 'script' );
			script.src   = SDK
				+ '?client-id=' + encodeURIComponent( clientId )
				+ '&currency=' + encodeURIComponent( currency )
				+ '&components=buttons&intent=capture';
			script.async = true;
			script.onload  = () => resolve();
			script.onerror = () => {
				sdk = null;
				sdkCurrency = '';
				script.remove();
				reject( new Error( 'PayPal could not be loaded.' ) );
			};
			document.head.appendChild( script );
		} );

		return sdk;
	};

	window.smliserCheckout?.register( 'paypal', class {

		/**
		 * @param {Object} config {client_id, currency, kind, order_id|subscription_id, approval_url}
		 * @param {CheckoutSession} checkout
		 */
		async open( config, checkout ) {
			const approval = config.approval_url || '';

			// Subscriptions are approved on PayPal, not in the panel: whether
			// Buttons accept a server-created subscription ID is unconfirmed.
			if ( 'subscription' === config.kind ) {
				checkout.redirect( approval );
				return;
			}

			const container = checkout.container;

			if ( ! container ) {
				checkout.redirect( approval );
				return;
			}

			try {
				await loadSdk( config.client_id, config.currency );
			} catch ( error ) {
				// The SDK failed, or a different currency is already loaded.
				checkout.redirect( approval );
				return;
			}

			try {
				window.paypal.Buttons( {
					createOrder: () => config.order_id,
					onApprove: () => checkout.succeeded( { paypal_order_id: config.order_id } ),
					onCancel: () => checkout.dismissed(),
					onError: ( error ) => checkout.errored( error ),
				} ).render( container );
			} catch ( error ) {
				checkout.errored( error );
			}
		}
	} );
} )();
