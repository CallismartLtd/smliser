/**
 * The checkout.
 *
 * Markup (themes/default/templates/pages/checkout.php):
 *
 *   form[data-smliser-checkout-start]   Starts a checkout: posts its fields as JSON
 *                                       and follows the payment step it gets back.
 *   [data-smliser-checkout-pay]         Continues paying a started purchase
 *     data-url="…"                      (POST, same answer as the start form).
 *   [data-smliser-checkout-verify]      Asks the provider about the payment and
 *     data-url="…"                      reloads the page when the status changed.
 *     data-auto="1"                     Checks once on load.
 *   [data-smliser-checkout-message]     Where messages are written.
 *
 * Payment steps answered by the server: {type: "redirect", url},
 * {type: "review"} (go to purchase_url), or {type: "widget", script_url,
 * provider, config, verify_url}.
 *
 * Widget providers: the provider's script, loaded from script_url, calls
 *
 *   window.smliserCheckout.register( providerId, ( config, checkout ) => { … } );
 *
 * The handler opens the provider's own payment widget with config (data the
 * provider's start_payment() returned) and, when the widget reports back, calls
 * checkout.verify( hint ) (hint: a flat object such as { transaction_id }) or
 * checkout.closed() when the buyer closed it. The server always asks the
 * provider before it issues anything: the hint only helps find the payment.
 *
 * Needs globals.js (smliserFetch with the CSRF header) and i18n.js.
 */
( function () {
	'use strict';

	const handlers = new Map();
	const waiting  = new Map();

	window.smliserCheckout = Object.freeze( {
		/**
		 * Register a widget provider's handler.
		 *
		 * @param {string}   providerId The provider ID (as in the offer).
		 * @param {Function} handler    ( config, checkout ) => void
		 */
		register( providerId, handler ) {
			if ( 'string' !== typeof providerId || 'function' !== typeof handler ) {
				return;
			}

			handlers.set( providerId, handler );

			const resolve = waiting.get( providerId );

			if ( resolve ) {
				waiting.delete( providerId );
				resolve( handler );
			}
		},
	} );

	document.addEventListener( 'DOMContentLoaded', () => {
		document.querySelectorAll( 'form[data-smliser-checkout-start]' ).forEach( ( form ) => {
			form.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				start( form );
			} );
		} );

		document.querySelectorAll( '[data-smliser-checkout-pay]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => pay( button ) );
		} );

		document.querySelectorAll( '[data-smliser-checkout-verify]' ).forEach( ( box ) => {
			const button = box.querySelector( 'button' );

			button?.addEventListener( 'click', () => verify( box.dataset.url, {}, box ) );

			if ( '1' === box.dataset.auto ) {
				verify( box.dataset.url, {}, box, true );
			}
		} );
	} );

	/**
	 * Start a checkout.
	 *
	 * @param {HTMLFormElement} form
	 */
	async function start( form ) {
		const button = form.querySelector( '[type="submit"]' );
		const data   = Object.fromEntries( new FormData( form ).entries() );

		busy( button, true );
		say( form, '' );

		try {
			const response = await post( form.action, data );
			await follow( response, form );
		} catch ( error ) {
			say( form, message( error ), 'error' );
		} finally {
			busy( button, false );
		}
	}

	/**
	 * Continue paying a started purchase.
	 *
	 * @param {HTMLButtonElement} button
	 */
	async function pay( button ) {
		const scope = button.closest( '[data-smliser-checkout]' ) || document;

		busy( button, true );

		try {
			await follow( await post( button.dataset.url, {} ), scope );
		} catch ( error ) {
			say( scope, message( error ), 'error' );
		} finally {
			busy( button, false );
		}
	}

	/**
	 * Follow a payment step.
	 *
	 * @param {Object}  response {success, purchase_url, step}
	 * @param {Element} scope    Where messages go.
	 */
	async function follow( response, scope ) {
		const step = response?.step || {};

		if ( 'redirect' === step.type && step.url ) {
			window.location.assign( step.url );
			return;
		}

		if ( 'widget' === step.type && step.script_url && step.provider ) {
			const handler = await loadWidget( step.provider, step.script_url );

			handler( step.config || {}, {
				verify: ( hint = {} ) => verify( step.verify_url, hint, scope, false, response.purchase_url ),
				closed: () => window.location.assign( response.purchase_url ),
			} );
			return;
		}

		window.location.assign( response.purchase_url );
	}

	/**
	 * Load a provider's widget script and wait for it to register.
	 *
	 * @param {string} providerId
	 * @param {string} scriptUrl
	 * @return {Promise<Function>}
	 */
	function loadWidget( providerId, scriptUrl ) {
		if ( handlers.has( providerId ) ) {
			return Promise.resolve( handlers.get( providerId ) );
		}

		return new Promise( ( resolve, reject ) => {
			const timer = setTimeout( () => {
				waiting.delete( providerId );
				reject( new Error( smliserI18n.__( 'The payment window could not be opened. Please try again.' ) ) );
			}, 20000 );

			waiting.set( providerId, ( handler ) => {
				clearTimeout( timer );
				resolve( handler );
			} );

			if ( ! document.querySelector( `script[data-smliser-provider="${ CSS.escape( providerId ) }"]` ) ) {
				const script = document.createElement( 'script' );

				script.src = scriptUrl;
				script.async = true;
				script.dataset.smliserProvider = providerId;
				script.addEventListener( 'error', () => {
					clearTimeout( timer );
					waiting.delete( providerId );
					reject( new Error( smliserI18n.__( 'The payment window could not be opened. Please try again.' ) ) );
				} );
				document.head.appendChild( script );
			}
		} );
	}

	/**
	 * Ask the server to check a payment.
	 *
	 * @param {string}  url
	 * @param {Object}  hint
	 * @param {Element} scope
	 * @param {boolean} [quiet=false] Do not reload when nothing changed.
	 * @param {string}  [next='']     Where to go afterwards (default: reload).
	 */
	async function verify( url, hint, scope, quiet = false, next = '' ) {
		const button = scope.querySelector( 'button' );
		const before = document.querySelector( '[data-smliser-purchase-status]' )?.textContent.trim() || '';

		busy( button, true );
		say( scope, smliserI18n.__( 'Checking the payment…' ) );

		try {
			const response = await post( url, { hint } );
			const changed  = next || response.status_label !== before;

			say( scope, response.message || '', response.completed ? 'success' : '' );

			if ( changed && ( ! quiet || response.completed || next ) ) {
				setTimeout( () => {
					next ? window.location.assign( next ) : window.location.reload();
				}, 900 );
			}
		} catch ( error ) {
			say( scope, message( error ), 'error' );
		} finally {
			busy( button, false );
		}
	}

	/**
	 * POST JSON.
	 *
	 * @param {string} url
	 * @param {Object} data
	 * @return {Promise<Object>}
	 */
	async function post( url, data ) {
		const response = await smliserFetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify( data ),
		} );

		if ( ! response?.success ) {
			throw new Error( response?.message || smliserI18n.__( 'The request failed. Please try again.' ) );
		}

		return response;
	}

	/**
	 * @param {*} error
	 * @return {string}
	 */
	function message( error ) {
		return error?.message || smliserI18n.__( 'The request failed. Please try again.' );
	}

	/**
	 * Write a message in the scope's message box.
	 *
	 * @param {Element|Document} scope
	 * @param {string}           text
	 * @param {string}           [state='']
	 */
	function say( scope, text, state = '' ) {
		const box = scope.querySelector( '[data-smliser-checkout-message]' );

		if ( ! box ) {
			return;
		}

		box.textContent = text;
		box.dataset.state = state;
		box.hidden = '' === text;
	}

	/**
	 * @param {?HTMLButtonElement} button
	 * @param {boolean}            on
	 */
	function busy( button, on ) {
		if ( button ) {
			button.disabled = on;
			button.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}
	}
}() );
