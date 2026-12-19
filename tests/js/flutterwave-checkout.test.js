/**
 * The Flutterwave widget script registers with the checkout and reports
 * the modal's outcome through the checkout API only.
 */
const assert = require( 'node:assert/strict' );
const fs     = require( 'node:fs' );
const path   = require( 'node:path' );
const vm     = require( 'node:vm' );

const source = fs.readFileSync( path.join( __dirname, '../../official-extensions/flutterwave/assets/checkout.js' ), 'utf8' );

function load() {
	const registered = {};
	const opened     = [];
	const timers     = [];
	const window     = {
		smliserCheckout: {
			register( id, handler ) {
				registered[ id ] = handler;
			},
		},
		FlutterwaveCheckout( config ) {
			opened.push( config );
			return { close() { config.closedByScript = true; } };
		},
	};

	vm.runInNewContext( source, {
		window,
		document: { head: { appendChild() {} }, createElement: () => ( {} ) },
		setTimeout: ( callback, delay ) => timers.push( { callback, delay } ),
	} );

	return { registered, opened, timers };
}

function checkout() {
	const calls = { verify: [], dismissed: 0 };

	return {
		calls,
		api: {
			verify: ( hint ) => calls.verify.push( JSON.parse( JSON.stringify( hint ) ) ),
			dismissed: () => calls.dismissed++,
		},
	};
}

( async () => {
	// Registers for its provider ID.
	{
		const { registered } = load();
		assert.equal( typeof registered.flutterwave, 'function' );
	}

	// Opens the modal with the server's config and hands back the transaction ID only.
	{
		const { registered, opened, timers } = load();
		const { calls, api }                 = checkout();
		const config                         = { public_key: 'FLWPUBK', tx_ref: 'ref', amount: '25000.00', currency: 'NGN' };

		await registered.flutterwave( config, api );

		assert.equal( opened.length, 1 );
		assert.equal( opened[ 0 ].tx_ref, 'ref' );
		assert.equal( opened[ 0 ].amount, '25000.00' );

		opened[ 0 ].callback( { transaction_id: 777, status: 'successful', amount: 999999 } );
		assert.deepEqual( calls.verify, [ { transaction_id: '777' } ] );

		// The modal closes itself shortly after reporting, so its receipt can be shown.
		assert.equal( timers.length, 1 );
		assert.equal( timers[ 0 ].delay, 5000 );
		assert.equal( opened[ 0 ].closedByScript, undefined );
		timers[ 0 ].callback();
		assert.equal( opened[ 0 ].closedByScript, true );

		// Closing after a report is not a cancellation.
		opened[ 0 ].onclose();
		assert.equal( calls.dismissed, 0 );
	}

	// Closing the modal without paying tells the checkout.
	{
		const { registered, opened } = load();
		const { calls, api }         = checkout();

		await registered.flutterwave( {}, api );
		opened[ 0 ].onclose();

		assert.equal( calls.dismissed, 1 );
		assert.deepEqual( calls.verify, [] );
	}

	// A callback without an ID still asks the server to check by reference.
	{
		const { registered, opened } = load();
		const { calls, api }         = checkout();

		await registered.flutterwave( {}, api );
		opened[ 0 ].callback( {} );

		assert.deepEqual( calls.verify, [ {} ] );
	}

	console.log( 'flutterwave-checkout: ok' );
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
