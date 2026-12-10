const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
	path.join(__dirname, '../../sample-extensions/flutterwave/assets/checkout.js'),
	'utf8'
);
const helperSource = fs.readFileSync(
	path.join(__dirname, '../../assets/js/checkout-result.js'),
	'utf8'
);
const elements = {
	status: { hidden: true, dataset: { verifyingMessage: 'We received your payment. Verifying it now...' } },
	result: { hidden: true, dataset: { title: 'License Issued', downloadsUrl: 'https://example.test/downloads/wpplugin/premium' } },
	licenseDocument: { hidden: true, href: '' },
	appDownload: { hidden: true, href: '' },
	createAccountMessage: { hidden: true },
	createAccount: { hidden: true, href: '' },
	footer: {},
	expiry: { hidden: true, querySelector: () => ({}) },
};
elements.result.querySelector = (selector) => ({
	'[data-smliser-license-document]': elements.licenseDocument,
	'[data-smliser-app-download]': elements.appDownload,
	'[data-smliser-create-account-message]': elements.createAccountMessage,
	'[data-smliser-create-account]': elements.createAccount,
	'[data-smliser-checkout-footer]': elements.footer,
	'[data-smliser-download-expiry]': elements.expiry,
})[selector] || null;
const formListeners = {};
const verificationListeners = {};
const button = { disabled: false };
const verifyButton = {
	hidden: true,
	disabled: false,
	addEventListener: (event, listener) => { verificationListeners[event] = listener; },
};
const inputs = {
	'[name="licensee_email"]': { value: 'buyer@example.com' },
	'[name="licensee_name"]': { value: 'Ada Buyer' },
};
const form = {
	hidden: false,
	addEventListener: (event, listener) => { formListeners[event] = listener; },
	insertBefore() {},
	reportValidity: () => true,
	querySelector: (selector) => inputs[selector] || ( 'button[type="submit"]' === selector ? button : null ),
};
const document = {
	createElement: () => ({ appendChild() {} }),
	querySelector: (selector) => ({
		'[data-smliser-inline-checkout]': form,
		'[data-smliser-checkout-status]': elements.status,
		'[data-smliser-checkout-result]': elements.result,
		'[data-smliser-checkout-verify]': verifyButton,
	})[selector] || null,
};
const checkoutConfig = {
	public_key: 'FLWPUBK_TEST',
	callback_url: 'https://example.test/flutterwave/checkout/complete',
	buyer_details_url: 'https://example.test/checkout/42/buyer-details',
	csrf_token: 'csrf-token',
	failure_message: 'Checkout failed.',
	tx_ref: 'smliser-reference',
	checkout_id: 'abcdef0123456789abcdef0123456789',
	tier_id: 42,
};
const saved = new Map();
const localStorage = {
	setItem: (key, value) => saved.set(key, value),
	removeItem: (key) => saved.delete(key),
};
let openedConfig;
let providerClosed = false;
const requests = [];
let finishFirstRequest;
const firstRequest = new Promise( resolve => { finishFirstRequest = resolve; } );
let finishBuyerDetails;
const buyerDetailsRequest = new Promise( resolve => { finishBuyerDetails = resolve; } );
const replies = [
	{ ok: false, body: { success: false, message: 'Flutterwave has not finalized this transaction.' } },
	{
		ok: true,
		body: {
			success: true,
			license_document_url: 'https://example.test/downloads/document/license.txt?download_token=doc-token',
			app_download_url: 'https://example.test/downloads/wpplugin/premium.zip?download_token=app-token',
			account_signup_url: 'https://example.test/auth/signup?email=buyer%40example.com',
		},
	},
	{
		ok: true,
		body: {
			success: true,
			license_document_url: 'https://example.test/downloads/document/license.txt?download_token=doc-token',
			app_download_url: 'https://example.test/downloads/wpplugin/premium.zip?download_token=app-token',
			account_signup_url: 'https://example.test/auth/signup?email=buyer%40example.com',
		},
	},
];
const window = {
	FlutterwaveCheckout: (config) => { openedConfig = config; return { close: () => { providerClosed = true; } }; },
	location: {
		href: 'https://example.test/checkout/42',
		origin: 'https://example.test',
		assign: (url) => { window.redirect = url; },
	},
	setTimeout,
	clearTimeout,
};
let modal;
class SmliserModal {
	constructor(options) { this.options = options; modal = this; }
	on(event, callback) { this[event] = callback; }
	async open() { this.opened = true; }
	async close() { this.afterClose?.(); }
	async destroy() {}
}
const fetch = async (url, options) => {
	requests.push( { url, options } );
	if (url === checkoutConfig.buyer_details_url) {
		await buyerDetailsRequest;
		return { ok: true, json: async () => ({ success: true }) };
	}
	const reply = replies.shift();
	if ( requests.length === 2 ) await firstRequest;
	return { ok: reply.ok, json: async () => reply.body };
};
const context = vm.createContext( { window, document, fetch, AbortController, SmliserModal, URL, localStorage } );

vm.runInContext( `const SMLISER_FLUTTERWAVE_CHECKOUT = ${JSON.stringify(checkoutConfig)};`, context );
vm.runInContext( helperSource, context );
const helper = window.SmliserCheckoutResult;
const helperCalls = [];
window.SmliserCheckoutResult = {
	open: (result, body) => {
		helperCalls.push( { result, body } );
		return helperCalls.length === 1 ? Promise.reject( new Error( 'Modal failed' ) ) : helper.open(result, body);
	},
};
vm.runInContext( source, context );

assert.equal(typeof formListeners.submit, 'function', 'checkout handler is attached');
assert.equal(typeof verificationListeners.click, 'function', 'verification retry handler is attached');

let defaultPrevented = false;
(async () => {
	const submit = formListeners.submit( { preventDefault: () => { defaultPrevented = true; } } );
	await formListeners.submit( { preventDefault() {} } );
	assert.equal(defaultPrevented, true, 'native GET form submission is prevented');
	assert.equal(button.disabled, true);
	assert.equal(requests.length, 1, 'a repeated submission cannot start another checkout');
	assert.equal(requests[0].url, checkoutConfig.buyer_details_url);
	assert.equal(requests[0].options.headers['X-CSRF-Token'], checkoutConfig.csrf_token);
	assert.deepEqual(JSON.parse(requests[0].options.body), {
		checkout_id: checkoutConfig.checkout_id,
		licensee_email: 'buyer@example.com',
		licensee_name: 'Ada Buyer',
	});
	assert.equal(openedConfig, undefined, 'buyer details are saved before the provider opens');
	finishBuyerDetails();
	await submit;
	assert.equal(openedConfig.public_key, 'FLWPUBK_TEST');
	assert.equal(openedConfig.customer.email, 'buyer@example.com');
	assert.equal(openedConfig.customer.name, 'Ada Buyer');
	assert.equal(typeof openedConfig.callback, 'function');
	assert.deepEqual(JSON.parse(saved.get('smliser-checkout:42')).payment, {
		tx_ref: 'smliser-reference',
		checkout_id: checkoutConfig.checkout_id,
	}, 'checkout is recoverable even before the provider callback');

	openedConfig.onclose(true);
	await new Promise( ( resolve ) => setImmediate( resolve ) );
	assert.equal(button.disabled, true, 'closing the provider does not prove that no payment occurred');
	assert.equal(requests.length, 2, 'closing the payment modal checks the existing reference');
	assert.deepEqual(JSON.parse(requests[1].options.body), {
		tx_ref: 'smliser-reference',
		checkout_id: checkoutConfig.checkout_id,
	});
	assert.equal(modal.options.title, elements.status.dataset.verifyingTitle);

	const callbackResult = openedConfig.callback( { transaction_id: 123, tx_ref: 'smliser-reference' } );
	assert.equal(callbackResult, undefined, 'verification does not hold the payment modal open');
	finishFirstRequest();
	await new Promise( ( resolve ) => setImmediate( resolve ) );

	assert.equal(providerClosed, true, 'the provider modal closes before showing the result');
	assert.equal(requests.length, 3, 'payment callback starts server verification');
	assert.equal(requests[2].url, checkoutConfig.callback_url);
	assert.equal(requests[2].options.headers['X-CSRF-Token'], checkoutConfig.csrf_token);
	assert.deepEqual(JSON.parse(requests[2].options.body), {
		transaction_id: 123,
		tx_ref: 'smliser-reference',
		checkout_id: checkoutConfig.checkout_id,
	});
	assert.deepEqual(JSON.parse(saved.get('smliser-checkout:42')).payment, JSON.parse(requests[2].options.body), 'callback survives a reload');
	assert.equal(verifyButton.hidden, false, 'a failed result modal can be retried');
	assert.equal(button.disabled, true, 'the buyer cannot accidentally start a duplicate payment');
	assert.equal(helperCalls.length, 1, 'confirmed delivery is passed to the shared helper');
	assert.equal(form.hidden, false, 'a modal failure leaves the form available');

	verificationListeners.click();
	await new Promise( ( resolve ) => setImmediate( resolve ) );

	assert.equal(requests.length, 4, 'retry resubmits verification, not payment');
	assert.equal(helperCalls.length, 2);
	assert.equal(helperCalls[0].result, elements.result);
	assert.equal(helperCalls[0].body.success, true);
	assert.equal(form.hidden, true, 'form hides after the server confirms the sale');
	assert.equal(saved.has('smliser-checkout:42'), false, 'successful delivery clears recovery');
	assert.equal(elements.result.hidden, false);
	assert.equal(modal.opened, true);
	assert.equal(modal.options.body, elements.result);
	assert.equal(modal.options.closeOnBackdropClick, false);
	assert.equal(modal.options.closeOnEscape, false);
	assert.equal(window.redirect, undefined);
	modal.afterClose();
	assert.equal(window.redirect, elements.result.dataset.downloadsUrl);
	assert.equal(elements.licenseDocument.href, 'https://example.test/downloads/document/license.txt?download_token=doc-token');
	assert.equal(elements.licenseDocument.hidden, false);
	assert.equal(elements.appDownload.href, 'https://example.test/downloads/wpplugin/premium.zip?download_token=app-token');
	assert.equal(elements.appDownload.hidden, false);
	assert.equal(elements.createAccount.href, 'https://example.test/auth/signup?email=buyer%40example.com');
	assert.equal(elements.createAccount.hidden, false);
	assert.equal(elements.createAccountMessage.hidden, false);
	console.log('flutterwave checkout ok');
})().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
});
