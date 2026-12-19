/**
 * Stripe's embedded Checkout for the server's checkout page.
 *
 * Loaded by the checkout (assets/js/checkout.js) from the widget step that
 * StripeProvider::start_payment() returns when a publishable key is set. It
 * mounts Stripe's embedded payment form into the checkout's panel
 * (checkout.container), then hands the session back to the checkout, which
 * asks the server to verify it with Stripe's API.
 *
 * The Checkout Session's client secret is never in the page: Stripe.js asks
 * for it through fetchClientSecret, which calls back to the server
 * (config.secret_url) and only the buyer's own purchase can obtain it.
 *
 * Without a panel (checkout.container is null) it falls back to a redirect, so
 * the buyer still lands somewhere they can continue from.
 *
 * Stripe.js and the session must come from the same release: the provider
 * creates the session with ui_mode=embedded_page on API 2026-03-25.dahlia, and
 * only Stripe.js dahlia (js.stripe.com/dahlia) has createEmbeddedCheckoutPage.
 * The evergreen js.stripe.com/v3 does not, so it cannot mount that session.
 * Keep SDK in step with StripeProvider::API_VERSION.
 */
( () => {
	'use strict';

	const SDK = 'https://js.stripe.com/dahlia/stripe.js';

	let sdk = null;

	/**
	 * Load Stripe.js once and return a Stripe client for the publishable key.
	 *
	 * @param {string} publishableKey
	 * @returns {Promise<Object>}
	 */
	const loadStripe = ( publishableKey ) => {
		if ( 'function' === typeof window.Stripe ) {
			return Promise.resolve( window.Stripe( publishableKey ) );
		}

		sdk ??= new Promise( ( resolve, reject ) => {
			const script   = document.createElement( 'script' );
			script.src     = SDK;
			script.async   = true;
			script.onload  = () => resolve();
			script.onerror = () => {
				sdk = null;
				script.remove();
				reject( new Error( 'Stripe could not be loaded.' ) );
			};
			document.head.appendChild( script );
		} );

		return sdk.then( () => window.Stripe( publishableKey ) );
	};

	/**
	 * The client secret, fetched from the server on demand. It is never
	 * embedded in the page; the server authorises the buyer before answering.
	 *
	 * @param {Object} config
	 * @returns {Promise<string>}
	 */
	const fetchSecret = async ( config ) => {
		if ( ! config.secret_url || 'function' !== typeof window.smliserFetch ) {
			throw new Error( 'The payment window could not be opened. Please try again.' );
		}

		const response = await window.smliserFetch( config.secret_url, {
			method:      'POST',
			credentials: 'same-origin',
			headers:     { 'Content-Type': 'application/json', Accept: 'application/json' },
			body:        '{}',
		} );

		const secret = response?.client_secret;

		if ( ! secret ) {
			throw new Error( 'The payment window could not be opened. Please try again.' );
		}

		return secret;
	};

	window.smliserCheckout?.register( 'stripe', class {

		#embedded = null;
		#onDismiss = null;

		/**
		 * @param {Object} config {publishable_key, session_id, secret_url}
		 * @param {CheckoutSession} checkout
		 */
		async open( config, checkout ) {
			const container = checkout.container;

			if ( ! container ) {
				// No panel to mount into: send the buyer to the purchase page.
				checkout.redirect();
				return;
			}

			this.#destroy();

			try {
				const stripe = await loadStripe( config.publishable_key );

				// A page that already loaded another Stripe.js (v3 or an older
				// channel) cannot mount an embedded_page session.
				if ( 'function' !== typeof stripe.createEmbeddedCheckoutPage ) {
					throw new Error( 'The Stripe.js on this page is not the dahlia release, so it cannot open the embedded checkout.' );
				}

				this.#embedded = await stripe.createEmbeddedCheckoutPage( {
					fetchClientSecret: () => fetchSecret( config ),
					onComplete: () => checkout.succeeded( { stripe_session_id: config.session_id } ),
				} );

				this.#embedded?.mount?.( container );

				// Tear the form down when the buyer dismisses the session, so a
				// reused widget does not keep a stale instance around.
				this.#onDismiss = ( event ) => {
					if ( event?.detail?.checkout === checkout ) {
						this.#destroy();
					}
				};
				document.addEventListener( 'smliser:checkout:dismissed', this.#onDismiss );
				document.addEventListener( 'smliser:checkout:panel-close', this.#onDismiss );
			} catch ( error ) {
				checkout.errored( error );
			}
		}

		#destroy() {
			if ( this.#onDismiss ) {
				document.removeEventListener( 'smliser:checkout:dismissed', this.#onDismiss );
				document.removeEventListener( 'smliser:checkout:panel-close', this.#onDismiss );
				this.#onDismiss = null;
			}

			try {
				this.#embedded?.destroy?.();
			} catch ( error ) {
				// A failed teardown must not break the checkout.
			}

			this.#embedded = null;
		}
	} );
} )();