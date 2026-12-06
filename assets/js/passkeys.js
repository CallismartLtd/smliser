/**
 * Passkeys.
 *
 * A passkey replaces the password; it is not a second step.
 *
 *   form[data-passkey-register]   Register a passkey (account security page).
 *                                 data-start-url, data-finish-url.
 *   [data-passkey-login]          Sign in with a passkey (sign-in page). Hidden in
 *                                 the markup; shown here, with a note and the button
 *                                 disabled where the browser can't use passkeys.
 *                                 data-options-url, data-verify-url.
 *   [data-passkey-button]         Inside it: starts the sign-in.
 *   [data-passkey-message]        Inside either: shows the outcome, with
 *                                 data-state="info|error|success".
 *   [data-passkey-remember]       The sign-in page's "keep me signed in" checkbox.
 *
 * Nothing waits forever: requests time out, the browser prompt is given the
 * server's timeout plus a margin, a "Cancel" button stops the wait, and every
 * failure is explained in words a visitor understands.
 *
 * Written without ?. and ?? so browsers too old for passkeys still run it
 * and say so, instead of failing silently.
 *
 * Needs globals.js (smliserFetchJSON, which sends the CSRF header).
 */
( function () {
	'use strict';

	const __ = window.smliserI18n ? window.smliserI18n.__ : ( text ) => text;

	/** How long a request to the server may take. */
	const REQUEST_TIMEOUT_MS = 30000;

	/** Browser prompt timeout when the server sends none. */
	const DEFAULT_PROMPT_MS = 120000;

	/** Extra wait after the prompt timeout, for browsers that never give up on their own. */
	const PROMPT_GRACE_MS = 5000;

	/** How long the "has a built-in authenticator?" check may take. */
	const CAPABILITY_CHECK_MS = 1500;

	document.addEventListener( 'DOMContentLoaded', () => {
		document.querySelectorAll( '[data-passkey-register]' ).forEach( setUpRegistration );
		document.querySelectorAll( '[data-passkey-login]' ).forEach( setUpSignIn );
	} );

	/*
	|---------
	| Support
	|---------
	*/

	/**
	 * Why passkeys can't be used here, or '' when they can.
	 *
	 * @return {string}
	 */
	function unsupportedReason() {
		if ( false === window.isSecureContext ) {
			return __( 'Passkeys need a secure (HTTPS) connection, so they can\'t be used on this page.' );
		}

		const credentials = navigator.credentials;

		if ( ! window.PublicKeyCredential || ! credentials || 'function' !== typeof credentials.get || 'function' !== typeof credentials.create ) {
			return __( 'This browser does not support passkeys. Use an up-to-date Chrome, Edge, Safari or Firefox to use one.' );
		}

		if ( 'function' !== typeof window.smliserFetchJSON || 'function' !== typeof window.AbortController ) {
			return __( 'This browser is too old to use passkeys here. Use an up-to-date Chrome, Edge, Safari or Firefox to use one.' );
		}

		return '';
	}

	/**
	 * Whether this device has a built-in authenticator (Touch ID, Windows Hello, ...).
	 * Resolves to null when the browser can't tell, or takes too long to answer.
	 *
	 * @return {Promise<boolean|null>}
	 */
	function hasBuiltInAuthenticator() {
		const check = window.PublicKeyCredential && window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable;

		if ( 'function' !== typeof check ) {
			return Promise.resolve( null );
		}

		return Promise.race( [
			check.call( window.PublicKeyCredential ).then( Boolean, () => null ),
			new Promise( ( resolve ) => setTimeout( () => resolve( null ), CAPABILITY_CHECK_MS ) ),
		] );
	}

	/*
	|---------
	| Sign in
	|---------
	*/

	/**
	 * Sign in. A passkey replaces the password, so nothing is typed first: the
	 * browser offers the passkeys it holds for this site and the server learns
	 * who signed in from the one chosen.
	 *
	 * @param {HTMLElement} container
	 */
	function setUpSignIn( container ) {
		const button  = container.querySelector( '[data-passkey-button]' );
		const message = container.querySelector( '[data-passkey-message]' );

		if ( ! button || ! message ) {
			return;
		}

		container.hidden = false;

		const reason = unsupportedReason();

		if ( reason ) {
			button.disabled = true;
			show( message, reason + ' ' + __( 'Sign in with your password instead.' ), 'info' );
			return;
		}

		// Partly supported: the browser knows passkeys but this device can't hold one.
		hasBuiltInAuthenticator().then( ( builtIn ) => {
			if ( false === builtIn && message.hidden ) {
				show( message, __( 'This device has no built-in passkey. You can still use a passkey on your phone or a security key, or sign in with your password.' ), 'info' );
			}
		} );

		button.addEventListener( 'click', async () => {
			let redirecting = false;
			const ceremony  = new Ceremony( container, button, message );

			ceremony.start( __( 'Contacting the server…' ) );

			try {
				const start  = new FormData();
				const target = new URL( window.location.href ).searchParams.get( 'redirect_url' );
				const remember = document.querySelector( '[data-passkey-remember]' );

				if ( target ) start.set( 'redirect_url', target );
				if ( remember && remember.checked ) start.set( 'remember', '1' );

				const setup   = await ceremony.request( container.dataset.optionsUrl, start );
				const options = setup.options;

				options.challenge = fromBase64Url( options.challenge );
				( options.allowCredentials || [] ).forEach( ( item ) => item.id = fromBase64Url( item.id ) );

				ceremony.waiting( __( 'Waiting for your passkey. Follow your browser\'s or device\'s prompt.' ) );

				const credential = await ceremony.prompt( ( signal ) => navigator.credentials.get( { publicKey: options, signal } ), options.timeout );

				if ( ! credential ) {
					throw ceremonyError( 'cancelled' );
				}

				ceremony.start( __( 'Checking your passkey…' ) );

				const finish = new FormData();
				finish.set( 'challenge', setup.challenge );
				finish.set( 'credential', JSON.stringify( credentialJSON( credential ) ) );

				const result = await ceremony.request( container.dataset.verifyUrl, finish );

				show( message, result.message || __( 'Signed in.' ), 'success' );

				if ( result.redirect ) {
					redirecting = true;
					window.location.assign( result.redirect );
				}
			} catch ( error ) {
				show( message, explain( error, 'sign-in' ), 'error' );
			} finally {
				ceremony.end( redirecting );
			}
		} );
	}

	/*
	|-------------
	| Registration
	|-------------
	*/

	/**
	 * Register a passkey from the account security page.
	 *
	 * @param {HTMLFormElement} form
	 */
	function setUpRegistration( form ) {
		const message = form.querySelector( '[data-passkey-message]' );
		const button  = form.querySelector( '[type="submit"]' );

		if ( ! message || ! button ) {
			return;
		}

		const reason = unsupportedReason();

		if ( reason ) {
			button.disabled = true;
			show( message, reason, 'info' );
		}

		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();

			if ( reason ) {
				return;
			}

			const ceremony = new Ceremony( form, button, message );

			ceremony.start( __( 'Contacting the server…' ) );

			try {
				const setup   = await ceremony.request( form.dataset.startUrl, new FormData( form ) );
				const options = setup.options;

				options.challenge = fromBase64Url( options.challenge );
				options.user.id   = fromBase64Url( options.user.id );
				( options.excludeCredentials || [] ).forEach( ( item ) => item.id = fromBase64Url( item.id ) );

				ceremony.waiting( __( 'Waiting for your device. Follow your browser\'s or device\'s prompt to create the passkey.' ) );

				const credential = await ceremony.prompt( ( signal ) => navigator.credentials.create( { publicKey: options, signal } ), options.timeout );

				if ( ! credential ) {
					throw ceremonyError( 'cancelled' );
				}

				ceremony.start( __( 'Saving your passkey…' ) );

				const finish = new FormData();
				finish.set( 'challenge', setup.challenge );
				finish.set( 'credential', JSON.stringify( credentialJSON( credential ) ) );

				const result = await ceremony.request( form.dataset.finishUrl, finish );

				show( message, result.message || __( 'Passkey registered.' ), 'success' );

				if ( result.redirect ) {
					window.location.assign( result.redirect );
				}
			} catch ( error ) {
				show( message, explain( error, 'register' ), 'error' );
			} finally {
				ceremony.end( false );
			}
		} );
	}

	/*
	|---------
	| Ceremony
	|---------
	*/

	/**
	 * One passkey attempt: the busy button, the progress message, a Cancel
	 * button while the browser prompt is open, and time limits on every step.
	 *
	 * @param {HTMLElement} host    Where the Cancel button goes.
	 * @param {HTMLButtonElement} button
	 * @param {HTMLElement} message
	 */
	function Ceremony( host, button, message ) {
		this.button     = button;
		this.message    = message;
		this.controller = new AbortController();
		this.stopped    = null;
		this.cancel     = document.createElement( 'button' );

		this.cancel.type        = 'button';
		this.cancel.className   = button.classList.contains( 'btn-block' ) ? 'btn btn-block passkey-cancel' : 'btn passkey-cancel';
		this.cancel.textContent = __( 'Cancel' );
		this.cancel.hidden      = true;
		this.cancel.addEventListener( 'click', () => this.stop( 'cancelled' ) );

		button.insertAdjacentElement( 'afterend', this.cancel );
	}

	/**
	 * Stop waiting for the browser prompt.
	 *
	 * @param {string} code 'cancelled' or 'timeout'.
	 */
	Ceremony.prototype.stop = function ( code ) {
		if ( ! this.stopped ) {
			this.stopped = ceremonyError( code );
			this.controller.abort();
		}
	};

	Ceremony.prototype.start = function ( text ) {
		this.button.disabled = true;
		this.button.setAttribute( 'aria-busy', 'true' );
		this.cancel.hidden = true;
		show( this.message, text, 'info' );
	};

	Ceremony.prototype.waiting = function ( text ) {
		show( this.message, text, 'info' );
		this.cancel.hidden = false;
	};

	/**
	 * Post to the server, giving up after REQUEST_TIMEOUT_MS.
	 *
	 * @param {string} url
	 * @param {FormData} body
	 * @return {Promise<Object>}
	 */
	Ceremony.prototype.request = function ( url, body ) {
		const controller = new AbortController();
		const timer      = setTimeout( () => controller.abort(), REQUEST_TIMEOUT_MS );

		return window.smliserFetchJSON( url, { method: 'POST', body, signal: controller.signal } )
			.catch( ( error ) => {
				throw controller.signal.aborted ? ceremonyError( 'server_timeout' ) : error;
			} )
			.finally( () => clearTimeout( timer ) );
	};

	/**
	 * Open the browser prompt. Settles when the browser answers, the visitor
	 * cancels, or the time runs out, whichever comes first: some browsers
	 * never answer when no authenticator can respond.
	 *
	 * @param {function( AbortSignal ): Promise<Credential|null>} open
	 * @param {number} [timeout] The server's prompt timeout, in milliseconds.
	 * @return {Promise<Credential|null>}
	 */
	Ceremony.prototype.prompt = function ( open, timeout ) {
		const ceremony   = this;
		const controller = this.controller;
		const limit      = ( 0 < Number( timeout ) ? Number( timeout ) : DEFAULT_PROMPT_MS ) + PROMPT_GRACE_MS;

		return new Promise( ( resolve, reject ) => {
			const timer = setTimeout( () => ceremony.stop( 'timeout' ), limit );

			controller.signal.addEventListener( 'abort', () => {
				clearTimeout( timer );
				reject( ceremony.stopped || ceremonyError( 'cancelled' ) );
			} );

			let pending;

			try {
				pending = Promise.resolve( open( controller.signal ) );
			} catch ( error ) {
				pending = Promise.reject( error );
			}

			pending.then(
				( credential ) => {
					clearTimeout( timer );
					resolve( credential );
				},
				( error ) => {
					clearTimeout( timer );
					reject( ceremony.stopped || error );
				}
			);
		} );
	};

	Ceremony.prototype.end = function ( keepDisabled ) {
		this.cancel.remove();
		this.button.disabled = keepDisabled;
		this.button.removeAttribute( 'aria-busy' );
	};

	/**
	 * An error of our own, named by code.
	 *
	 * @param {string} code
	 * @return {Error}
	 */
	function ceremonyError( code ) {
		const error = new Error( code );
		error.passkeyCode = code;
		return error;
	}

	/**
	 * Turn what went wrong into a sentence for the visitor.
	 *
	 * The browser's own messages are English, technical and differ between
	 * browsers, so its errors are explained by name instead.
	 *
	 * @param {*} error
	 * @param {string} kind 'sign-in' or 'register'.
	 * @return {string}
	 */
	function explain( error, kind ) {
		const signIn = 'sign-in' === kind;
		const code   = error && ( error.passkeyCode || error.name );
		const retry  = signIn ? __( 'Try again, or sign in with your password.' ) : __( 'Please try again.' );

		switch ( code ) {
			case 'cancelled':
			case 'AbortError':
				return ( signIn ? __( 'Passkey sign-in was cancelled.' ) : __( 'Passkey setup was cancelled.' ) ) + ' ' + retry;

			case 'timeout':
				return __( 'Your browser did not answer in time, so the passkey request was stopped.' ) + ' ' + retry;

			case 'server_timeout':
				return __( 'The server took too long to answer.' ) + ' ' + retry;

			case 'NotAllowedError':
				return ( signIn
					? __( 'No passkey was used: the request was cancelled, timed out, or this device has no passkey for this site.' )
					: __( 'No passkey was created: the request was cancelled or timed out.' ) ) + ' ' + retry;

			case 'InvalidStateError':
				return signIn
					? __( 'This passkey can\'t be used right now.' ) + ' ' + retry
					: __( 'This device already holds a passkey for your account.' );

			case 'SecurityError':
				return __( 'This site\'s address can\'t be used with passkeys. Passkeys need the site\'s own domain name over HTTPS.' );

			case 'NotSupportedError':
				return __( 'This browser or device can\'t create or use this kind of passkey.' ) + ' ' + retry;
		}

		// Errors from the server (smliserFetchJSON) already carry a translated message.
		if ( error && 'SmliserFetchError' === error.name && error.message ) {
			return error.message;
		}

		return signIn ? __( 'Passkey sign-in failed.' ) + ' ' + retry : __( 'Passkey registration failed.' ) + ' ' + retry;
	}

	/*
	|---------
	| Encoding
	|---------
	*/

	function fromBase64Url( value ) {
		const padded = value.replace( /-/g, '+' ).replace( /_/g, '/' ) + '='.repeat( ( 4 - value.length % 4 ) % 4 );
		const raw = atob( padded );
		return Uint8Array.from( raw, ( character ) => character.charCodeAt( 0 ) ).buffer;
	}

	function credentialJSON( credential ) {
		const response = credential.response;
		const result = {
			clientDataJSON: toBase64Url( response.clientDataJSON ),
		};
		if ( 'attestationObject' in response ) {
			result.attestationObject = toBase64Url( response.attestationObject );
			result.transports = response.getTransports ? response.getTransports() : [];
		} else {
			result.authenticatorData = toBase64Url( response.authenticatorData );
			result.signature = toBase64Url( response.signature );
			result.userHandle = response.userHandle ? toBase64Url( response.userHandle ) : null;
		}
		return {
			id: credential.id,
			rawId: toBase64Url( credential.rawId ),
			type: credential.type,
			response: result,
		};
	}

	function toBase64Url( buffer ) {
		const bytes = new Uint8Array( buffer );
		let binary = '';
		bytes.forEach( ( byte ) => binary += String.fromCharCode( byte ) );
		return btoa( binary ).replace( /\+/g, '-' ).replace( /\//g, '_' ).replace( /=+$/g, '' );
	}

	/**
	 * Show a message.
	 *
	 * @param {HTMLElement} node
	 * @param {string} text
	 * @param {string} state 'info', 'error' or 'success'.
	 */
	function show( node, text, state ) {
		node.hidden = false;
		node.textContent = text;
		node.dataset.state = state;
		node.setAttribute( 'role', 'error' === state ? 'alert' : 'status' );
	}
} )();
