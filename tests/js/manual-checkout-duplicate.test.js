const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );

const listeners = {};
const button = { disabled: false, setAttribute() {} };
const input = { disabled: false };
const message = { hidden: true, dataset: {}, setAttribute() {} };
let nativeSubmissions = 0;
const form = {
	dataset: {},
	action: '/checkout/1/submit',
	hidden: false,
	matches: selector => '[data-smliser-manual-checkout]' === selector,
	hasAttribute: () => false,
	submit() { nativeSubmissions++; },
	addEventListener: ( name, callback ) => { listeners[name] = callback; },
	querySelector: selector => ( {
		'[type="submit"]': button,
		'[data-smliser-form-message]': message,
	} )[selector],
	querySelectorAll: selector => selector === 'input, select, textarea, button' ? [ input, button ] : [],
	dispatchEvent: event => {
		event.target = form;
		listeners[event.type]( event );
		return ! event.defaultPrevented;
	},
};
const document = {
	addEventListener: ( name, callback ) => { listeners[name] = callback; },
	querySelectorAll: selector => selector === 'form[data-smliser-form]' ? [ form ] : [],
	querySelector: () => ( {} ),
};
const window = {
	location: { href: 'https://example.test/checkout/1' },
	SmliserCheckoutResult: { openRequest: () => Promise.reject( new Error( 'modal failed' ) ) },
};
let requests = 0;
const smliserFetchJSON = async () => {
	requests++;
	return { success: true, message: 'Your request was received.' };
};
class CustomEvent {
	constructor( type, options ) { this.type = type; this.detail = options.detail; this.defaultPrevented = false; }
	preventDefault() { this.defaultPrevented = true; }
}
const context = { document, window, smliserFetchJSON, CustomEvent, URL, AbortController, setTimeout, clearTimeout,
	FormData: class {}, smliserI18n: { __: value => value } };
vm.runInNewContext( fs.readFileSync( 'assets/js/page-forms.js', 'utf8' ), context );
vm.runInNewContext( fs.readFileSync( 'assets/js/manual-checkout-result.js', 'utf8' ), context );
listeners.DOMContentLoaded();

( async () => {
	const submit = () => listeners.submit( { preventDefault() {} } );
	submit();
	submit();
	await new Promise( resolve => setImmediate( resolve ) );
	assert.equal( requests, 1, 'in-flight submissions cannot be repeated' );
	assert.equal( message.textContent, 'Your request was received.' );
	assert.equal( message.hidden, false );
	assert.equal( form.hidden, false, 'failed modal leaves the success message visible' );
	assert.equal( input.disabled, true );
	assert.equal( button.disabled, true );
	submit();
	form.submit();
	await new Promise( resolve => setImmediate( resolve ) );
	assert.equal( requests, 1, 'Enter and programmatic submit cannot repeat the request' );
	assert.equal( nativeSubmissions, 0 );
	console.log( 'manual checkout duplicate guard ok' );
} )().catch( error => { console.error( error ); process.exit( 1 ); } );
