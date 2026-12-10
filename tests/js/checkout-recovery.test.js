const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const source = fs.readFileSync( 'assets/js/checkout-recovery.js', 'utf8' );

async function exercise( callback, replies ) {
	const payment = { tx_ref: 'ref', checkout_id: 'id' };
	const store = new Map( [ [ 'smliser-checkout:42', JSON.stringify( { callback_url: callback, payment } ) ] ] );
	const localStorage = { getItem: key => store.get( key ), removeItem: key => store.delete( key ) };
	let click;
	const status = { hidden: true };
	const button = { hidden: true, addEventListener: ( event, fn ) => { click = fn; } };
	const start = { hidden: false };
	const result = {};
	const container = {
		dataset: { tier: '42', token: 'csrf', error: 'Try again' },
		querySelector: selector => ( {
			'[data-checkout-recovery-status]': status,
			'[data-checkout-recovery-verify]': button,
			'[data-checkout-recovery-start]': start,
			'[data-smliser-checkout-result]': result,
		} )[ selector ],
	};
	const document = { querySelector: () => container };
	const calls = [];
	const window = {
		location: { href: 'https://example.test/checkout/42', origin: 'https://example.test' },
		SmliserCheckoutResult: { open: async ( ...args ) => calls.push( args ) },
	};
	const fetch = async ( url, options ) => {
		assert.equal( url, 'https://example.test/flutterwave/complete' );
		assert.equal( options.headers['X-CSRF-Token'], 'csrf' );
		assert.deepEqual( JSON.parse( options.body ), payment );
		return replies.shift();
	};
	vm.runInNewContext( source, { document, window, localStorage, fetch, URL } );
	return { click, status, button, start, calls, store, result };
}

async function hosted( replies, auto = '0', payload = null ) {
	let click;
	const status = { hidden: true };
	const button = { hidden: true, addEventListener: ( event, fn ) => { click = fn; } };
	const resume = { hidden: true };
	const start = { hidden: false };
	const result = {};
	const container = {
		dataset: { hostedId: '0123', hostedUrl: '/checkout/42/verify', hostedAuto: auto, hostedPayload: payload && JSON.stringify( payload ), token: 'csrf', error: 'Try again' },
		querySelector: selector => ( {
			'[data-checkout-recovery-status]': status,
			'[data-checkout-recovery-verify]': button,
			'[data-checkout-recovery-resume]': resume,
			'[data-checkout-recovery-start]': start,
			'[data-smliser-checkout-result]': result,
		} )[ selector ],
	};
	const calls = [];
	const window = {
		location: { href: 'https://example.test/checkout/42', origin: 'https://example.test' },
		SmliserCheckoutResult: { open: async ( ...args ) => calls.push( args ) },
	};
	const fetch = async ( url, options ) => {
		assert.equal( url, 'https://example.test/checkout/42/verify' );
		assert.equal( options.headers['X-CSRF-Token'], 'csrf' );
		assert.deepEqual( JSON.parse( options.body ), payload || { checkout_id: '0123' } );
		return replies.shift();
	};
	vm.runInNewContext( source, { document: { querySelector: () => container }, window, fetch, URL } );
	return { click, status, button, resume, start, calls, result };
}

( async () => {
	const pending = await exercise( '/flutterwave/complete', [
		{ ok: false, json: async () => ( { success: false, message: 'Pending' } ) },
		{ ok: true, json: async () => ( { success: true } ) },
	] );
	assert.equal( pending.start.hidden, true );
	await pending.click();
	assert.equal( pending.status.textContent, 'Pending' );
	assert.equal( pending.store.size, 1 );
	assert.equal( pending.calls.length, 0 );
	await pending.click();
	assert.equal( pending.calls.length, 1 );
	assert.equal( pending.calls[0][0], pending.result );
	assert.equal( pending.store.size, 0 );
	assert.equal( pending.button.hidden, true );
	const foreign = await exercise( 'https://elsewhere.test/complete', [] );
	assert.equal( foreign.click, undefined );
	assert.equal( foreign.start.hidden, false );
	const h = await hosted( [
		{ ok: true, json: async () => ( { success: false, resume_url: 'https://pay.example.test/continue' } ) },
		{ ok: true, json: async () => ( { success: false, resume_url: 'javascript:alert(1)' } ) },
		{ ok: true, json: async () => ( { success: true, license_document_url: '/document' } ) },
	] );
	assert.equal( h.button.hidden, false );
	await h.click();
	assert.equal( h.resume.href, 'https://pay.example.test/continue' );
	assert.equal( h.calls.length, 0 );
	await h.click();
	assert.equal( h.resume.hidden, true );
	assert.equal( h.status.textContent, 'Try again' );
	await h.click();
	assert.equal( h.calls.length, 1 );
	assert.equal( h.start.hidden, true );
	assert.equal( h.button.hidden, true );
	const returned = await hosted( [ { ok: true, json: async () => ( { success: true } ) } ], '1' );
	await new Promise( resolve => setImmediate( resolve ) );
	assert.equal( returned.calls.length, 1 );
	const inline = await hosted( [ { ok: true, json: async () => ( { success: true } ) } ], '0', { checkout_id: '0123', tx_ref: 'original-reference' } );
	await inline.click();
	assert.equal( inline.calls.length, 1 );
	console.log( 'checkout recovery ok' );
} )().catch( error => { console.error( error ); process.exit( 1 ); } );
