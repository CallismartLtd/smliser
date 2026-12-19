/**
 * The Stripe embedded widget registers with the checkout, pulls the client
 * secret from the server on demand (never from the page), mounts the embedded
 * form into checkout.container, and reports completion through the checkout.
 *
 * Run: node tests/js/stripe-checkout.test.js
 */
const assert = require( 'node:assert/strict' );
const fs     = require( 'node:fs' );
const path   = require( 'node:path' );
const vm     = require( 'node:vm' );

const source = fs.readFileSync( path.join( __dirname, '../../official-extensions/stripe/assets/checkout.js' ), 'utf8' );

const SECRET_URL = 'https://example.test/checkout/purchase/abc/payment-secret';

function load() {
	const registered = {};
	const window     = {
		smliserCheckout: {
			register( id, handler ) {
				registered[ id ] = handler;
			},
		},
	};
	const document = {
		head:               { appendChild() {} },
		createElement:      () => ( {} ),
		addEventListener() {},
		removeEventListener() {},
	};

	vm.runInNewContext( source, { window, document, console } );

	return { registered, window };
}

function checkoutStub( container ) {
	const calls = { succeeded: [], errored: null, redirected: 0 };

	return {
		calls,
		session: {
			container,
			// Re-built in this realm so deepStrictEqual can compare it.
			succeeded: ( hint ) => calls.succeeded.push( JSON.parse( JSON.stringify( hint ) ) ),
			errored:   ( err ) => { calls.errored = err; },
			redirect:  () => { calls.redirected++; },
		},
	};
}

( async () => {
	// Registers for its provider ID.
	{
		const { registered } = load();
		assert.equal( typeof registered.stripe, 'function' );
	}

	// The embedded form is created with fetchClientSecret + onComplete and
	// mounted into the container; the secret comes from the server, not the page.
	{
		const { registered, window } = load();
		const calls                  = { created: null, mounted: null, fetched: [] };

		window.Stripe = () => ( {
			createEmbeddedCheckoutPage( options ) {
				calls.created = options;
				return Promise.resolve( {
					mount:   ( el ) => { calls.mounted = el; },
					destroy() {},
				} );
			},
		} );

		window.smliserFetch = ( url ) => {
			calls.fetched.push( url );
			return Promise.resolve( { success: true, client_secret: 'cs_secret_live' } );
		};

		const body    = { tagName: 'DIV' };
		const { calls: c, session } = checkoutStub( body );
		const config  = { publishable_key: 'pk_test', session_id: 'cs_123', secret_url: SECRET_URL };

		await new registered.stripe().open( config, session );

		assert.ok( calls.created, 'createEmbeddedCheckoutPage was called' );
		assert.equal( typeof calls.created.fetchClientSecret, 'function' );
		assert.equal( typeof calls.created.onComplete, 'function' );
		assert.equal( calls.mounted, body, 'mounted into the checkout container' );

		// The secret is fetched from the server on demand.
		const secret = await calls.created.fetchClientSecret();
		assert.equal( secret, 'cs_secret_live' );
		assert.deepEqual( calls.fetched, [ SECRET_URL ], 'the secret is fetched from secret_url' );

		// Completion is reported through the checkout.
		calls.created.onComplete();
		assert.deepEqual( c.succeeded, [ { stripe_session_id: 'cs_123' } ] );
	}

	// An older Stripe.js (no createEmbeddedCheckoutPage) cannot mount an
	// embedded_page session: the failure is reported through errored().
	{
		const { registered, window } = load();
		let mounted                  = false;

		window.Stripe = () => ( {
			initEmbeddedCheckout() {
				return Promise.resolve( { mount() { mounted = true; }, destroy() {} } );
			},
		} );

		window.smliserFetch = () => Promise.resolve( { success: true, client_secret: 'cs_fallback' } );

		const { calls, session } = checkoutStub( { tagName: 'DIV' } );
		const config             = { publishable_key: 'pk_test', session_id: 'cs_123', secret_url: SECRET_URL };

		await new registered.stripe().open( config, session );

		assert.equal( mounted, false, 'never mounts with an older Stripe.js' );
		assert.match( String( calls.errored?.message ), /dahlia/i, 'reports the incompatible Stripe.js through errored()' );
	}

	// No panel: fall back to a redirect instead of mounting.
	{
		const { registered, window } = load();
		let created                  = false;

		window.Stripe = () => ( {
			createEmbeddedCheckoutPage() {
				created = true;
				return Promise.resolve( { mount() {}, destroy() {} } );
			},
		} );

		window.smliserFetch = () => Promise.resolve( { success: true, client_secret: 'x' } );

		const { calls, session } = checkoutStub( null );
		const config             = { publishable_key: 'pk_test', session_id: 'cs_123', secret_url: SECRET_URL };

		await new registered.stripe().open( config, session );

		assert.equal( calls.redirected, 1, 'redirects when there is no container' );
		assert.equal( created, false, 'never creates the embedded form without a container' );
	}

	// A failure to create the embedded form is reported as an error, not thrown.
	{
		const { registered, window } = load();

		window.Stripe = () => ( {
			createEmbeddedCheckoutPage() {
				return Promise.reject( new Error( 'stripe failed' ) );
			},
		} );

		window.smliserFetch = () => Promise.resolve( { success: true, client_secret: 'x' } );

		const { calls, session } = checkoutStub( { tagName: 'DIV' } );
		const config             = { publishable_key: 'pk_test', session_id: 'cs_123', secret_url: SECRET_URL };

		await new registered.stripe().open( config, session );

		assert.ok( calls.errored instanceof Error, 'a creation failure is reported through errored()' );
	}

	console.log( 'stripe-checkout: ok' );
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
