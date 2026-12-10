const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const source = fs.readFileSync( 'assets/js/manual-checkout-result.js', 'utf8' );
let listener;
const result = {};
const calls = [];
const document = {
	addEventListener: ( name, callback ) => { if ( 'smliser:form-success' === name ) listener = callback; },
	querySelector: () => result,
};
const window = { SmliserCheckoutResult: { openRequest: async ( ...args ) => calls.push( args ) } };
vm.runInNewContext( source, { document, window } );

( async () => {
	let prevented = false;
	const form = { hidden: false, matches: () => true };
	const response = { success: true, message: 'Your request is awaiting review.' };
	listener( { target: form, detail: response, preventDefault: () => { prevented = true; } } );
	await Promise.resolve();
	assert.equal( prevented, true );
	assert.equal( form.hidden, true );
	assert.equal( calls[0][0], result );
	assert.equal( calls[0][1], response );
	console.log( 'manual checkout result ok' );
} )().catch( error => { console.error( error ); process.exit( 1 ); } );
