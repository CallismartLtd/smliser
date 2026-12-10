const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
	path.join(__dirname, '../../sample-extensions/flutterwave/assets/checkout.js'),
	'utf8'
);
const elements = {
	status: { hidden: true, dataset: { verifyingMessage: 'We received your payment. Verifying it now...' } },
	result: { hidden: true },
	licenseKey: { textContent: '' },
	serviceId: { textContent: '' },
	licenseDocument: { hidden: true, href: '' },
	appDownload: { hidden: true, href: '' },
	createAccountMessage: { hidden: true },
	createAccount: { hidden: true, href: '' },
};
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
	reportValidity: () => true,
	querySelector: (selector) => inputs[selector] || ( 'button[type="submit"]' === selector ? button : null ),
};
const document = {
	querySelector: (selector) => ({
		'[data-smliser-inline-checkout]': form,
		'[data-smliser-checkout-status]': elements.status,
		'[data-smliser-checkout-result]': elements.result,
		'[data-smliser-license-key]': elements.licenseKey,
		'[data-smliser-license-service-id]': elements.serviceId,
		'[data-smliser-license-document]': elements.licenseDocument,
		'[data-smliser-app-download]': elements.appDownload,
		'[data-smliser-create-account-message]': elements.createAccountMessage,
		'[data-smliser-create-account]': elements.createAccount,
		'[data-smliser-checkout-verify]': verifyButton,
	})[selector] || null,
};
const checkoutConfig = {
	public_key: 'FLWPUBK_TEST',
	callback_url: 'https://example.test/flutterwave/checkout/complete',
	csrf_token: 'csrf-token',
	failure_message: 'Checkout failed.',
	tx_ref: 'smliser-reference',
};
let openedConfig;
const requests = [];
const replies = [
	{ ok: false, body: { success: false, message: 'Flutterwave has not finalized this transaction.' } },
	{
		ok: true,
		body: {
			success: true,
			license_key: 'SMLISER-TEST-KEY',
			service_id: 'svc-test',
			license_document_url: 'https://example.test/downloads/document/license.txt?download_token=doc-token',
			app_download_url: 'https://example.test/downloads/wpplugin/premium.zip?download_token=app-token',
			account_signup_url: 'https://example.test/auth/signup?email=buyer%40example.com',
		},
	},
];
const window = {
	FlutterwaveCheckout: (config) => { openedConfig = config; },
	setTimeout,
	clearTimeout,
};
const fetch = async (url, options) => {
	requests.push( { url, options } );
	const reply = replies.shift();
	return { ok: reply.ok, json: async () => reply.body };
};
const context = vm.createContext( { window, document, fetch, AbortController } );

vm.runInContext( `const SMLISER_FLUTTERWAVE_CHECKOUT = ${JSON.stringify(checkoutConfig)};`, context );
vm.runInContext( source, context );

assert.equal(typeof formListeners.submit, 'function', 'checkout handler is attached');
assert.equal(typeof verificationListeners.click, 'function', 'verification retry handler is attached');

let defaultPrevented = false;
formListeners.submit( { preventDefault: () => { defaultPrevented = true; } } );

assert.equal(defaultPrevented, true, 'native GET form submission is prevented');
assert.equal(openedConfig.public_key, 'FLWPUBK_TEST');
assert.equal(openedConfig.customer.email, 'buyer@example.com');
assert.equal(openedConfig.customer.name, 'Ada Buyer');
assert.equal(typeof openedConfig.callback, 'function');

(async () => {
	const callbackResult = openedConfig.callback( { transaction_id: 123, tx_ref: 'smliser-reference' } );
	assert.equal(callbackResult, undefined, 'verification does not hold the payment modal open');
	await new Promise( ( resolve ) => setImmediate( resolve ) );

	assert.equal(requests.length, 1, 'payment callback starts server verification');
	assert.equal(requests[0].url, checkoutConfig.callback_url);
	assert.equal(requests[0].options.headers['X-CSRF-Token'], checkoutConfig.csrf_token);
	assert.deepEqual(JSON.parse(requests[0].options.body), {
		transaction_id: 123,
		tx_ref: 'smliser-reference',
	});
	assert.equal(elements.status.textContent, 'Flutterwave has not finalized this transaction.');
	assert.equal(verifyButton.hidden, false, 'a failed verification can be retried');
	assert.equal(button.disabled, true, 'the buyer cannot accidentally start a duplicate payment');

	verificationListeners.click();
	await new Promise( ( resolve ) => setImmediate( resolve ) );

	assert.equal(requests.length, 2, 'retry resubmits verification, not payment');
	assert.equal(form.hidden, true, 'form hides after the server confirms the sale');
	assert.equal(elements.result.hidden, false);
	assert.equal(elements.licenseKey.textContent, 'SMLISER-TEST-KEY');
	assert.equal(elements.serviceId.textContent, 'svc-test');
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
