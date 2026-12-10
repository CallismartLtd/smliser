const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const source = fs.readFileSync( path.join( __dirname, '../../assets/js/checkout-result.js' ), 'utf8' );
const link = () => ( {
	hidden: true,
	removeAttribute( name ) { delete this[name]; },
} );
const documentLink = link();
const appLink = link();
const accountLink = link();
const accountMessage = { hidden: true };
const footer = {};
const expiryTime = {};
const expiry = { hidden: true, querySelector: () => expiryTime };
const nodes = {
	'[data-smliser-license-document]': documentLink,
	'[data-smliser-app-download]': appLink,
	'[data-smliser-create-account]': accountLink,
	'[data-smliser-create-account-message]': accountMessage,
	'[data-smliser-checkout-footer]': footer,
	'[data-smliser-download-expiry]': expiry,
};
const result = {
	hidden: true,
	dataset: { title: 'License Issued', downloadsUrl: '/downloads/wpplugin/premium' },
	querySelector: ( selector ) => nodes[selector],
	insertBefore() {},
};
let modal;
class SmliserModal {
	constructor( options ) { this.options = options; modal = this; }
	on( event, callback ) { this[event] = callback; }
	off( event ) { delete this[event]; }
	async open() {
		if ( this.options.body.fail ) throw new Error( 'open failed' );
		this.opened = true;
	}
	async destroy() { this.destroyed = true; }
}
const window = {
	location: {
		href: 'https://example.test/checkout/42',
		origin: 'https://example.test',
		assign( href ) { window.redirect = href; },
	},
};
const document = { createElement: () => ( { append( ...children ) { this.children = children; } } ) };
vm.runInNewContext( source, { window, document, SmliserModal, URL } );
const helper = window.SmliserCheckoutResult;

( async () => {
	await assert.rejects( helper.open( result, { success: false } ) );
	assert.equal( result.hidden, true );

	const delivery = {
		success: true,
		license_document_url: '/downloads/document/license.txt?download_token=doc',
		app_download_url: '/downloads/wpplugin/premium.zip?download_token=app',
		account_signup_url: '/auth/signup?email=buyer%40example.test',
		download_links_expires: '2026-12-17T14:00:00+00:00',
		license_key: 'must-not-render',
		service_id: 'must-not-render-either',
	};
	const opening = helper.open( result, delivery );
	assert.equal( helper.open( result, delivery ), opening, 'duplicate callbacks do not create another modal' );
	await opening;
	assert.equal( modal.opened, true );
	assert.equal( modal.options.body, result );
	assert.equal( modal.options.footer, footer );
	assert.equal( expiry.hidden, false );
	assert.equal( expiryTime.dateTime, '2026-12-17T14:00:00.000Z' );
	assert.equal( modal.options.title, 'License Issued' );
	assert.equal( modal.options.closeOnBackdropClick, false );
	assert.equal( modal.options.closeOnEscape, false );
	assert.equal( result.hidden, false );
	assert.equal( documentLink.href, 'https://example.test/downloads/document/license.txt?download_token=doc' );
	assert.equal( appLink.href, 'https://example.test/downloads/wpplugin/premium.zip?download_token=app' );
	assert.equal( accountLink.href, 'https://example.test/auth/signup?email=buyer%40example.test' );
	assert.equal( accountMessage.hidden, false );
	assert.equal( window.redirect, undefined );
	assert.equal( JSON.stringify( result ).includes( 'must-not-render' ), false );
	modal.afterClose();
	assert.equal( window.redirect, 'https://example.test/downloads/wpplugin/premium' );

	const noLinks = {
		...result,
		hidden: true,
	};
	await helper.open( noLinks, {
		success: true,
		license_document_url: 'javascript:alert(1)',
		app_download_url: '',
		account_signup_url: 'https://other.test/signup',
	} );
	for ( const element of [ documentLink, appLink, accountLink, accountMessage ] ) {
		assert.equal( element.hidden, true );
	}
	assert.equal( expiry.hidden, true );
	assert.equal( documentLink.href, undefined );
	assert.equal( appLink.href, undefined );
	assert.equal( accountLink.href, undefined );

	const olderTheme = {
		...result,
		querySelector: selector => [ '[data-smliser-checkout-footer]', '[data-smliser-download-expiry]' ].includes( selector ) ? null : nodes[selector],
	};
	await helper.open( olderTheme, delivery );
	assert.deepEqual( Array.from( modal.options.footer.children ), [ documentLink, appLink ] );

	const invalidRedirect = { ...result, dataset: { downloadsUrl: 'https://other.test/' } };
	await assert.rejects( helper.open( invalidRedirect, { success: true } ) );
	const missingMarkup = { ...result, querySelector: () => null };
	await assert.rejects( helper.open( missingMarkup, { success: true } ) );

	const retry = { ...result, fail: true };
	await assert.rejects( helper.open( retry, { success: true } ) );
	assert.equal( modal.destroyed, true );
	assert.equal( modal.afterClose, undefined, 'cleanup must not redirect' );
	assert.equal( retry.hidden, true );
	retry.fail = false;
	await helper.open( retry, { success: true } );
	assert.equal( modal.opened, true, 'failed modal opening can be retried' );

	const manualMessage = { textContent: '' };
	const manual = {
		hidden: true,
		dataset: { title: 'Request received', downloadsUrl: '/downloads/wpplugin/premium' },
		querySelector: selector => selector === '[data-smliser-manual-message]' ? manualMessage : null,
	};
	await assert.rejects( helper.openRequest( manual, { success: false, message: 'No' } ) );
	await helper.openRequest( manual, { success: true, message: 'Your request is awaiting review.' } );
	assert.equal( manualMessage.textContent, 'Your request is awaiting review.' );
	assert.equal( modal.options.body, manual );
	assert.equal( modal.options.title, 'Request received' );
	assert.equal( modal.options.closeOnBackdropClick, false );
	assert.equal( modal.options.closeOnEscape, false );
	window.redirect = undefined;
	modal.afterClose();
	assert.equal( window.redirect, 'https://example.test/downloads/wpplugin/premium' );
	console.log( 'checkout result ok' );
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
