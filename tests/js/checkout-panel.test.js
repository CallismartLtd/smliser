/**
 * The checkout's payment panel (assets/js/checkout.js): a provider mounts into
 * checkout.container, the close button / Escape / backdrop dismiss the session,
 * container is null when the theme has no panel, and dismissed()/errored() post
 * to abandon_url before navigating away.
 *
 * Run: node tests/js/checkout-panel.test.js
 */
const assert = require( 'node:assert/strict' );
const fs     = require( 'node:fs' );
const path   = require( 'node:path' );
const vm     = require( 'node:vm' );

const source = fs.readFileSync( path.join( __dirname, '../../assets/js/checkout.js' ), 'utf8' );

const PAY_URL     = 'https://example.test/pay';
const ABANDON_URL = 'https://example.test/abandon';
const PURCHASE    = 'https://example.test/purchase/abc';

/**
 * A tiny element stub: enough for the panel reveal, the close/Escape/backdrop
 * listeners and dispatchEvent.
 */
function element( tag = 'div' ) {
	return {
		tagName:   tag.toUpperCase(),
		hidden:    false,
		attrs:     {},
		listeners: {},
		focused:   false,
		setAttribute( key, value ) { this.attrs[ key ] = value; },
		removeAttribute( key ) { delete this.attrs[ key ]; },
		addEventListener( type, fn ) { ( this.listeners[ type ] ??= [] ).push( fn ); },
		removeEventListener( type, fn ) { this.listeners[ type ] = ( this.listeners[ type ] || [] ).filter( ( each ) => each !== fn ); },
		dispatchEvent( event ) { ( this.listeners[ event.type ] || [] ).forEach( ( fn ) => fn( event ) ); return ! event.defaultPrevented; },
		replaceChildren() {},
		focus() { this.focused = true; },
		// Set by the tests: a function of the selector.
		querySelector() { return null; },
	};
}

/**
 * Build a window/document whose checkout scope finds a panel (or not).
 *
 * @param {boolean} hasPanel
 */
function harness( hasPanel ) {
	const log = [];

	const panel    = element( 'div' );
	const body     = element( 'div' );
	const close    = element( 'button' );
	const backdrop = element( 'div' );

	panel.querySelector = ( selector ) => {
		if ( '[data-smliser-checkout-panel-body]' === selector ) return body;
		if ( '[data-smliser-checkout-panel-close]' === selector ) return close;
		if ( '[data-smliser-checkout-panel-backdrop]' === selector ) return backdrop;
		return null;
	};

	const scope = element( 'div' );
	scope.querySelector = ( selector ) => ( hasPanel && '[data-smliser-checkout-panel]' === selector ? panel : null );

	const document = {
		readyState:      'complete',
		head:            element( 'head' ),
		listeners:       {},
		addEventListener( type, fn ) { ( this.listeners[ type ] ??= [] ).push( fn ); },
		removeEventListener( type, fn ) { this.listeners[ type ] = ( this.listeners[ type ] || [] ).filter( ( each ) => each !== fn ); },
		createElement:   ( tag ) => element( tag ),
		querySelector:   () => null,
		querySelectorAll: () => [],
		keydown( event ) { ( this.listeners.keydown || [] ).forEach( ( fn ) => fn( event ) ); },
	};

	const window = {
		smliserI18n: { __: ( text ) => text },
		location:   { assign: ( url ) => log.push( { type: 'navigate', url } ) },
		smliserFetch: async ( url ) => {
			if ( url === ABANDON_URL ) {
				log.push( { type: 'abandon', url } );
				return { success: true };
			}
			log.push( { type: 'fetch', url } );
			return {
				success:      true,
				purchase_url: PURCHASE,
				step:         { type: 'widget', provider: 'test', script_url: 'https://example.test/test.js', config: {}, verify_url: 'https://example.test/verify', abandon_url: ABANDON_URL },
			};
		},
	};

	class CustomEvent {
		constructor( type, options = {} ) {
			this.type             = type;
			this.detail           = options.detail || {};
			this.defaultPrevented = false;
		}
		preventDefault() { this.defaultPrevented = true; }
	}

	const sandbox = { window, document, CustomEvent, setTimeout, clearTimeout, console };
	sandbox.globalThis = sandbox;
	vm.runInNewContext( source, sandbox );

	return { window, document, scope, panel, body, close, backdrop, log };
}

/**
 * Drive a widget payment so a CheckoutSession is created, and hand back the
 * session the provider's handler received.
 */
async function session( harness ) {
	let captured = null;
	harness.window.smliserCheckout.register( 'test', ( config, checkout ) => { captured = checkout; } );
	await harness.window.smliserCheckout.pay( PAY_URL, harness.scope, null );
	assert.ok( captured, 'the provider handler received a checkout session' );
	return captured;
}

( async () => {
	// container is null when the theme has no panel.
	{
		const h   = harness( false );
		const ses = await session( h );
		assert.equal( ses.container, null, 'no panel means no container' );
	}

	// container reveals the panel and returns its (emptied) body.
	{
		const h   = harness( true );
		const ses = await session( h );
		const body = ses.container;
		assert.equal( body, h.body, 'container is the panel body' );
		assert.equal( h.panel.hidden, false, 'the panel is revealed' );
		assert.equal( body.focused || h.close.focused, true, 'focus moves into the panel' );
	}

	// The close button dismisses the session.
	{
		const h   = harness( true );
		const ses = await session( h );
		ses.container;
		h.close.listeners.click[ 0 ]();
		assert.equal( h.panel.hidden, true, 'closing hides the panel' );
		assert.ok( h.log.some( ( entry ) => entry.type === 'navigate' ), 'closing navigates to the purchase page' );
	}

	// Escape dismisses the session.
	{
		const h   = harness( true );
		const ses = await session( h );
		ses.container;
		h.document.keydown( { key: 'Escape' } );
		assert.equal( h.panel.hidden, true, 'Escape hides the panel' );
		assert.ok( h.log.some( ( entry ) => entry.type === 'navigate' ), 'Escape navigates away' );
	}

	// The backdrop click dismisses the session.
	{
		const h   = harness( true );
		const ses = await session( h );
		ses.container;
		h.backdrop.listeners.click[ 0 ]();
		assert.equal( h.panel.hidden, true, 'the backdrop hides the panel' );
	}

	// dismissed() posts to abandon_url before navigating.
	{
		const h   = harness( true );
		const ses = await session( h );
		ses.container;
		h.log.length = 0;
		ses.dismissed();
		const abandon = h.log.findIndex( ( entry ) => entry.type === 'abandon' );
		const navigate = h.log.findIndex( ( entry ) => entry.type === 'navigate' );
		assert.ok( abandon >= 0, 'dismissed posts to abandon_url' );
		assert.ok( navigate >= 0, 'dismissed navigates' );
		assert.ok( abandon < navigate, 'the abandonment report goes out before the navigation' );
		assert.equal( h.log[ abandon ].url, ABANDON_URL );
	}

	// errored() also reports the abandonment, with the error reason.
	{
		const h   = harness( true );
		const ses = await session( h );
		ses.container;
		h.log.length = 0;
		ses.errored( new Error( 'boom' ) );
		const abandon = h.log.find( ( entry ) => entry.type === 'abandon' );
		assert.ok( abandon, 'errored posts to abandon_url' );
	}

	console.log( 'checkout-panel: ok' );
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
