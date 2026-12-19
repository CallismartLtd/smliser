/**
 * The checkout.
 *
 * Markup (themes/default/templates/pages/checkout.php):
 *
 *   form[data-smliser-checkout-start]   Starts a checkout.
 *   [data-smliser-checkout-pay]         Continues paying a started purchase (data-url).
 *   [data-smliser-checkout-verify]      Checks the payment (data-url; data-auto="1" checks on load).
 *   [data-smliser-checkout-message]     Where messages are written.
 *
 * Widget providers register a function, or a class with an open() method:
 *
 *   window.smliserCheckout.register( 'acme', ( config, checkout ) => { … } );
 *   window.smliserCheckout.register( 'acme', class { open( config, checkout ) { … } } );
 *
 * The provider reports what happened through `checkout` (a CheckoutSession):
 *
 *   succeeded( hint )    The widget says the buyer paid. The server verifies it.
 *   processing( hint )   Paid, but not settled (a bank transfer, say).
 *   failed( message )    An attempt was declined; the widget may still be open.
 *   dismissed()          The buyer closed the widget.
 *   errored( error )     The widget could not be opened.
 *
 * and may act on the purchase: check(), resume(), pay(), cancel(), view().
 *
 * Themes hear every report as a cancelable "smliser:checkout:<name>" event.
 * event.preventDefault() replaces the default behaviour; event.detail.checkout
 * is the session.
 *
 * Needs globals.js (smliserFetch with the CSRF header) and i18n.js.
 */
( function () {
	'use strict';

	const WIDGET_TIMEOUT_MS = 20000;
	const NAVIGATE_DELAY_MS = 900;

	const __ = ( text ) => window.smliserI18n.__( text );

	/**
	 * One widget payment of one purchase.
	 */
	class CheckoutSession {

		#app;
		#step;
		#scope;
		#button;
		#purchaseUrl;
		#handler;

		/** 'open' | 'closed' | 'paid' */
		#state = 'open';

		/** The payment panel, while it is open. */
		#panel  = null;
		#body   = null;
		#bound  = false;
		#onKey  = null;
		#abandoned = false;

		constructor( app, { step, scope, button, purchaseUrl, handler } ) {
			this.#app         = app;
			this.#step        = step;
			this.#scope       = scope;
			this.#button      = button;
			this.#purchaseUrl = purchaseUrl;
			this.#handler     = handler;
		}

		get provider() {
			return this.#step.provider;
		}

		get config() {
			return this.#step.config || {};
		}

		get purchaseUrl() {
			return this.#purchaseUrl;
		}

		/**
		 * The panel the provider's widget renders into: the theme's payment
		 * panel, revealed, emptied and focused. Null when the theme has no
		 * panel, so the provider can fall back to a redirect.
		 *
		 * @returns {HTMLElement|null} The panel's body element.
		 */
		get container() {
			const panel = this.#panel
				|| ( this.#scope && 'function' === typeof this.#scope.querySelector
					? this.#scope.querySelector( '[data-smliser-checkout-panel]' )
					: null )
				|| document.querySelector( '[data-smliser-checkout-panel]' );
			const body = panel && 'function' === typeof panel.querySelector
				? panel.querySelector( '[data-smliser-checkout-panel-body]' )
				: null;

			if ( ! panel || ! body ) {
				return null;
			}

			this.#panel = panel;
			this.#body  = body;

			// Empty it first: a previous provider's widget, or a stale report.
			if ( 'function' === typeof body.replaceChildren ) {
				body.replaceChildren();
			} else {
				body.innerHTML = '';
			}

			panel.hidden = false;
			panel.removeAttribute?.( 'hidden' );

			this.#bindPanel();
			this.#emit( 'panel-open' );

			// Move focus into the panel: the close button, or the body. A
			// non-focusable element (the body) is made programmatically focusable.
			const focus = panel.querySelector( '[data-smliser-checkout-panel-close]' ) || body;

			if ( focus && 'function' === typeof focus.focus ) {
				const focusable = [ 'button', 'a', 'input', 'select', 'textarea' ];

				if ( ! focusable.includes( String( focus.tagName || '' ).toLowerCase() ) && 'function' === typeof focus.setAttribute ) {
					focus.setAttribute( 'tabindex', '-1' );
				}

				try {
					focus.focus();
				} catch ( error ) {
					// Some stubs have no focusable elements; ignore.
				}
			}

			return body;
		}

		/** Open the provider's widget. */
		async open() {
			this.#state = 'open';

			try {
				await this.#handler( this.config, this );
			} catch ( error ) {
				this.errored( error );
			}
		}

		/*
		 * Reports.
		 */

		succeeded( hint = {} ) {
			return this.#settle( 'succeeded', hint );
		}

		processing( hint = {} ) {
			return this.#settle( 'processing', hint );
		}

		failed( message = '' ) {
			if ( 'open' !== this.#state ) {
				return;
			}

			const text = message || __( 'The payment did not go through. You can try again.' );

			if ( this.#emit( 'failed', { message: text } ) ) {
				this.#app.say( this.#scope, text, 'error' );
			}
		}

		dismissed() {
			// Some widgets also report "closed" after success.
			if ( 'open' !== this.#state ) {
				return;
			}

			this.#state = 'closed';
			this.#closePanel();

			// Tell the server the buyer walked away, before navigating away.
			this.#abandon( 'dismissed' );

			if ( this.#emit( 'dismissed' ) ) {
				this.view();
			}
		}

		errored( error ) {
			if ( 'open' !== this.#state ) {
				return;
			}

			this.#state = 'closed';
			console.error( error );
			this.#closePanel();

			// Tell the server the widget could not open, before navigating away.
			this.#abandon( 'error' );

			if ( this.#emit( 'errored', { error } ) ) {
				this.#app.say( this.#scope, __( 'The payment window could not be opened. Please try again.' ), 'error' );
				setTimeout( () => this.view(), NAVIGATE_DELAY_MS );
			}
		}

		/**
		 * Leave the widget and go to a URL: the fallback when the theme has no
		 * panel (container is null) or a provider's script fails to load. The
		 * session is closed, so nothing else reports afterwards.
		 *
		 * @param {string} url Where to go; the purchase page when empty.
		 */
		redirect( url = '' ) {
			if ( 'paid' === this.#state ) {
				return;
			}

			this.#state = 'closed';
			this.#closePanel();

			const target = url || this.#purchaseUrl;

			if ( target ) {
				window.location.assign( target );
			}
		}

		/** Older provider scripts. */
		verify( hint = {} ) {
			return this.succeeded( hint );
		}

		/** Older provider scripts. */
		closed() {
			this.dismissed();
		}

		/*
		 * Actions.
		 */

		/** Ask the server about the payment, without navigating. */
		check( hint = {} ) {
			return this.#app.check( this.#step.verify_url, hint, this.#scope, this.#button );
		}

		/** Reopen the widget for the same payment step. */
		resume() {
			if ( 'closed' === this.#state ) {
				return this.open();
			}
		}

		/** Ask the server for a fresh payment step of this purchase. */
		pay() {
			if ( 'paid' !== this.#state ) {
				return this.#app.pay( this.#step.pay_url, this.#scope, this.#button );
			}
		}

		/** Give up this purchase. Nothing is cancelled at the provider. */
		async cancel() {
			if ( 'paid' === this.#state ) {
				return false;
			}

			const response = await this.#app.cancel( this.#step.cancel_url, this.#scope, this.#button );

			if ( ! response ) {
				return false;
			}

			this.#state = 'closed';
			this.#closePanel();

			if ( this.#emit( 'cancelled', { response } ) ) {
				window.location.assign( response.redirect || this.#purchaseUrl );
			}

			return true;
		}

		/** Go to the purchase page. */
		view() {
			window.location.assign( this.#purchaseUrl );
		}

		/*
		 * Internals.
		 */

		/**
		 * The widget says money moved: have the server confirm it.
		 *
		 * @param {string} report 'succeeded' or 'processing'.
		 * @param {Object} hint
		 */
		async #settle( report, hint ) {
			if ( 'paid' === this.#state ) {
				return;
			}

			this.#state = 'paid';
			this.#closePanel();

			// A listener that prevents this takes over, verification included.
			if ( ! this.#emit( report, { hint } ) ) {
				return;
			}

			const response = await this.check( hint );

			if ( response && ! this.#emit( 'verified', { response } ) ) {
				return;
			}

			// Also after a failed check: the purchase page checks again.
			setTimeout( () => this.view(), NAVIGATE_DELAY_MS );
		}

		/*
		 * The payment panel.
		 */

		/** Hide the panel and empty its body; emits smliser:checkout:panel-close. */
		#closePanel() {
			if ( ! this.#panel ) {
				return;
			}

			this.#panel.hidden = true;
			this.#panel.setAttribute?.( 'hidden', '' );

			if ( this.#body ) {
				if ( 'function' === typeof this.#body.replaceChildren ) {
					this.#body.replaceChildren();
				} else {
					this.#body.innerHTML = '';
				}
			}

			this.#panel  = null;
			this.#body   = null;
			this.#bound  = false;
			this.#onKey  = null;

			this.#emit( 'panel-close' );
		}

		/** Wire the close button, the backdrop and Escape once per open panel. */
		#bindPanel() {
			if ( this.#bound || ! this.#panel ) {
				return;
			}

			this.#bound = true;

			const close = () => this.dismissed();

			this.#panel.querySelector( '[data-smliser-checkout-panel-close]' )
				?.addEventListener( 'click', close );

			const backdrop = this.#panel.querySelector( '[data-smliser-checkout-panel-backdrop]' );
			backdrop?.addEventListener( 'click', close );

			// A click on the panel's padding (outside the dialog) also closes it.
			this.#panel.addEventListener( 'click', ( event ) => {
				if ( event.target === this.#panel ) {
					close();
				}
			} );

			this.#onKey = ( event ) => {
				if ( ( 'Escape' === event.key || 'Esc' === event.key ) && ! this.#panel?.hidden ) {
					close();
				}
			};
			document.addEventListener( 'keydown', this.#onKey );
		}

		/**
		 * Fire-and-forget the abandonment report, before navigating away. Never
		 * awaited and never allowed to break the redirect.
		 *
		 * @param {string} reason 'dismissed' or 'error'.
		 */
		#abandon( reason ) {
			const url = this.#step?.abandon_url;

			if ( this.#abandoned || ! url || 'function' !== typeof window.smliserFetch ) {
				return;
			}

			this.#abandoned = true;

			try {
				window.smliserFetch( url, {
					method: 'POST',
					credentials: 'same-origin',
					keepalive: true,
					headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
					body: JSON.stringify( { reason } ),
				} ).catch( () => {
					// The report is best-effort; the redirect must not wait for it.
				} );
			} catch ( error ) {
				// Same: never let the report break the navigation.
			}
		}

		/**
		 * @return {boolean} False when a listener prevented the default.
		 */
		#emit( name, detail = {} ) {
			return this.#scope.dispatchEvent( new CustomEvent( `smliser:checkout:${ name }`, {
				bubbles: true,
				cancelable: true,
				detail: { ...detail, checkout: this },
			} ) );
		}
	}

	/**
	 * The provider registry and the checkout page.
	 */
	class SmliserCheckout {

		#handlers = new Map();
		#waiting  = new Map();
		#loading  = new Map();

		/**
		 * @param {string}          providerId
		 * @param {Function|Object} widget ( config, checkout ) => void, a class with open(), or an object with open().
		 */
		register( providerId, widget ) {
			let handler = null;

			if ( 'function' === typeof widget?.prototype?.open ) {
				const instance = new widget();
				handler = ( config, checkout ) => instance.open( config, checkout );
			} else if ( 'function' === typeof widget?.open ) {
				handler = ( config, checkout ) => widget.open( config, checkout );
			} else if ( 'function' === typeof widget ) {
				handler = widget;
			}

			if ( 'string' !== typeof providerId || ! handler ) {
				return;
			}

			this.#handlers.set( providerId, handler );
			this.#waiting.get( providerId )?.( handler );
		}

		/** Bind the page's markup. */
		mount( root = document ) {
			root.querySelectorAll( 'form[data-smliser-checkout-start]' ).forEach( ( form ) => {
				form.addEventListener( 'submit', ( event ) => {
					event.preventDefault();
					this.start( form );
				} );

				this.bindCurrency( form );
			} );

			root.querySelectorAll( '[data-smliser-checkout-pay]' ).forEach( ( button ) => {
				button.addEventListener( 'click', () => {
					this.pay( button.dataset.url, button.closest( '[data-smliser-checkout]' ) || document, button );
				} );
			} );

			root.querySelectorAll( '[data-smliser-checkout-verify]' ).forEach( ( box ) => {
				const button = box.querySelector( 'button' );
				const run    = async ( quiet ) => {
					const before   = this.#statusLabel();
					const response = await this.check( box.dataset.url, {}, box, button );

					if ( response && response.status_label !== before && ( ! quiet || response.completed ) ) {
						setTimeout( () => window.location.reload(), NAVIGATE_DELAY_MS );
					}
				};

				button?.addEventListener( 'click', () => run( false ) );

				if ( '1' === box.dataset.auto ) {
					run( true );
				}
			} );
		}

		/**
		 * Keep the ways to pay in step with the currency chosen: only the
		 * providers that charge that currency are offered, and the price
		 * summary shows its amount.
		 *
		 * @param {HTMLFormElement} form
		 */
		bindCurrency( form ) {
			const select  = form.querySelector( 'select[name="currency"]' );
			const hidden  = form.querySelector( 'input[type="hidden"][name="currency"]' );
			const choices = Array.from( form.querySelectorAll( '[data-currencies]' ) );
			const submit  = form.querySelector( '[type="submit"]' );
			const price   = form.closest( '[data-smliser-checkout]' )?.querySelector( '[data-smliser-checkout-price]' );

			if ( ! select && ! hidden ) {
				return;
			}

			const lists = choices.map( ( choice ) => ( choice.dataset.currencies || '' )
				.toUpperCase()
				.split( ',' )
				.filter( Boolean ) );

			const supports = ( currency ) => 0 === lists.length
				|| lists.some( ( list ) => 0 === list.length || list.includes( currency ) );

			const sync = () => {
				if ( select ) {
					let valid = false;

					Array.from( select.options ).forEach( ( option ) => {
						const ok = '' === option.value || supports( option.value.toUpperCase() );

						option.disabled = ! ok;

						if ( ok && option.selected && '' !== option.value ) {
							valid = true;
						}
					} );

					if ( ! valid ) {
						const first = Array.from( select.options ).find( ( option ) => ! option.disabled && '' !== option.value );

						if ( first ) {
							select.value = first.value;
						}
					}

					let formatted = '';

					try {
						formatted = JSON.parse( select.dataset.prices || '{}' )[ select.value ] || '';
					} catch ( error ) {
						formatted = '';
					}

					if ( price && '' !== formatted ) {
						price.textContent = formatted;
					}
				}

				const currency = ( select ? select.value : hidden.value || '' ).toUpperCase();

				choices.forEach( ( choice ) => {
					const radio = choice.querySelector( 'input[name="provider_id"]' );
					const list  = ( choice.dataset.currencies || '' ).toUpperCase().split( ',' ).filter( Boolean );
					const ok    = '' === currency || 0 === list.length || list.includes( currency );

					choice.hidden = ! ok;

					if ( radio ) {
						radio.disabled = ! ok;

						if ( ! ok ) {
							radio.checked = false;
						}
					}
				} );

				const shown = choices.filter( ( choice ) => ! choice.hidden );

				if ( shown.length && ! shown.some( ( choice ) => choice.querySelector( 'input[name="provider_id"]' )?.checked ) ) {
					const radio = shown[ 0 ].querySelector( 'input[name="provider_id"]' );

					if ( radio ) {
						radio.checked = true;
					}
				}

				if ( submit && choices.length ) {
					submit.disabled = 0 === shown.length;
				}
			};

			select?.addEventListener( 'change', sync );
			sync();
		}

		/** POST /checkout/{tier_id}/start */
		async start( form ) {
			const button = form.querySelector( '[type="submit"]' );
			const data   = Object.fromEntries( new FormData( form ).entries() );

			await this.#request( form.action, data, form, button, ( response ) => this.#follow( response, form, button ) );
		}

		/** POST /checkout/purchase/{checkout_id}/pay */
		async pay( url, scope = document, button = null ) {
			await this.#request( url, {}, scope, button, ( response ) => this.#follow( response, scope, button ) );
		}

		/**
		 * POST /checkout/purchase/{checkout_id}/verify
		 *
		 * @return {Promise<?Object>} {status, status_label, completed, message}; null when the request failed.
		 */
		async check( url, hint = {}, scope = document, button = null ) {
			this.say( scope, __( 'Checking the payment…' ) );

			const response = await this.#request( url, { hint }, scope, button );

			if ( response ) {
				this.say( scope, response.message || '', response.completed ? 'success' : '' );
			}

			return response;
		}

		/**
		 * POST /checkout/purchase/{checkout_id}/cancel
		 *
		 * @return {Promise<?Object>} {message, redirect}; null when the request failed.
		 */
		async cancel( url, scope = document, button = null ) {
			const response = await this.#request( url, {}, scope, button );

			if ( response ) {
				this.say( scope, response.message || '', 'success' );
			}

			return response;
		}

		/**
		 * Write a message in the scope's message box.
		 *
		 * @param {HTMLElement} scope
		 */
		say( scope, text, state = '' ) {
			const box = scope.querySelector( '[data-smliser-checkout-message]' );

			if ( box ) {
				box.textContent = text;
				box.dataset.state = state;
				box.hidden = '' === text;
				box.setAttribute( 'tabindex', '-1' );

				if ( '' !== text ) {
					box.focus();
				}
			}
		}

		/**
		 * POST JSON, with the button busy and errors written in the scope.
		 *
		 * @return {Promise<?Object>} The response; null on failure.
		 */
		async #request( url, data, scope, button, then = null ) {
			this.#busy( button, true );
			this.say( scope, '' );

			try {
				const response = await window.smliserFetch( url, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
					body: JSON.stringify( data ),
				} );

				if ( ! response?.success ) {
					throw new Error( response?.message );
				}

				await then?.( response );

				return response;
			} catch ( error ) {
				this.say( scope, error?.message || __( 'The request failed. Please try again.' ), 'error' );
				return null;
			} finally {
				this.#busy( button, false );
			}
		}

		/** Follow a payment step: {success, purchase_url, step}. */
		async #follow( response, scope, button ) {
			const step = response?.step || {};

			if ( 'redirect' === step.type && step.url ) {
				window.location.assign( step.url );
				return;
			}

			if ( 'widget' !== step.type || ! step.script_url || ! step.provider ) {
				window.location.assign( response.purchase_url );
				return;
			}

			let handler;

			try {
				handler = await this.#load( step.provider, step.script_url );
			} catch ( error ) {
				// The purchase exists: its page offers to continue.
				this.say( scope, error.message, 'error' );
				setTimeout( () => window.location.assign( response.purchase_url ), NAVIGATE_DELAY_MS );
				return;
			}

			await new CheckoutSession( this, {
				step,
				scope,
				button,
				handler,
				purchaseUrl: response.purchase_url,
			} ).open();
		}

		/** Load a provider's script and wait for it to register. */
		#load( providerId, scriptUrl ) {
			if ( this.#handlers.has( providerId ) ) {
				return Promise.resolve( this.#handlers.get( providerId ) );
			}

			if ( this.#loading.has( providerId ) ) {
				return this.#loading.get( providerId );
			}

			const promise = new Promise( ( resolve, reject ) => {
				const script = document.createElement( 'script' );
				const done   = () => {
					clearTimeout( timer );
					this.#waiting.delete( providerId );
					this.#loading.delete( providerId );
				};
				const fail   = () => {
					done();
					script.remove(); // So that a retry loads it again.
					reject( new Error( __( 'The payment window could not be opened. Please try again.' ) ) );
				};
				const timer  = setTimeout( fail, WIDGET_TIMEOUT_MS );

				this.#waiting.set( providerId, ( handler ) => {
					done();
					resolve( handler );
				} );

				script.src   = scriptUrl;
				script.async = true;
				script.addEventListener( 'error', fail );
				document.head.appendChild( script );
			} );

			this.#loading.set( providerId, promise );

			return promise;
		}

		#statusLabel() {
			return document.querySelector( '[data-smliser-purchase-status]' )?.textContent.trim() || '';
		}

		#busy( button, on ) {
			if ( button ) {
				button.disabled = on;
				button.setAttribute( 'aria-busy', on ? 'true' : 'false' );
			}
		}
	}

	window.SmliserCheckout = SmliserCheckout;
	window.smliserCheckout = Object.freeze( new SmliserCheckout() );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', () => window.smliserCheckout.mount() );
	} else {
		window.smliserCheckout.mount();
	}
}() );