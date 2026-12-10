/* global SMLISER_FLUTTERWAVE_CHECKOUT */

(() => {
	const checkout = SMLISER_FLUTTERWAVE_CHECKOUT;
	const form = document.querySelector('[data-smliser-inline-checkout]');
	const status = document.querySelector('[data-smliser-checkout-status]');
	const result = document.querySelector('[data-smliser-checkout-result]');
	const verifyButton = document.querySelector('[data-smliser-checkout-verify]');
	const button = form?.querySelector('button[type="submit"]');

	if (!checkout || !form || !status || !result || !verifyButton || !button) return;

	const failureMessage = checkout.failure_message;
	const verifyingMessage = status.dataset.verifyingMessage || failureMessage;
	const flutterwaveConfig = { ...checkout };
	const callbackUrl = flutterwaveConfig.callback_url;
	const csrfToken = flutterwaveConfig.csrf_token;
	delete flutterwaveConfig.callback_url;
	delete flutterwaveConfig.csrf_token;
	delete flutterwaveConfig.failure_message;
	delete flutterwaveConfig.checkout_id;
	delete flutterwaveConfig.tier_id;
	let pendingPayment = null;
	let verifying = false;

	const showError = (message) => {
		status.textContent = message || failureMessage;
		status.dataset.state = 'error';
		status.hidden = false;
	};

	const verifyPayment = async () => {
		if (!pendingPayment || verifying) return;

		verifying = true;
		verifyButton.disabled = true;
		verifyButton.hidden = true;
		status.textContent = verifyingMessage;
		status.dataset.state = 'pending';
		status.hidden = false;

		const controller = new AbortController();
		const timeout = window.setTimeout(() => controller.abort(), 30_000);

		try {
			const response = await fetch(callbackUrl, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': csrfToken
				},
				body: JSON.stringify(pendingPayment),
				signal: controller.signal
			});
			const body = await response.json();

			if (!response.ok || !body.success) {
				showError(body.message);
				verifyButton.hidden = false;
				return;
			}

			await window.SmliserCheckoutResult.open(result, body);
			try {
				localStorage.removeItem(`smliser-checkout:${checkout.tier_id}`);
			} catch { /* The checkout has already been verified. */ }
			form.hidden = true;
			status.hidden = true;
			verifyButton.hidden = true;
		} catch {
			showError(failureMessage);
			verifyButton.hidden = false;
		} finally {
			window.clearTimeout(timeout);
			verifying = false;
			verifyButton.disabled = false;
		}
	};

	verifyButton.addEventListener('click', () => {
		void verifyPayment();
	});

	form.addEventListener('submit', (event) => {
		event.preventDefault();
		if (!form.reportValidity()) return;

		if (typeof window.FlutterwaveCheckout !== 'function') {
			showError(failureMessage);
			return;
		}

		const email = form.querySelector('[name="licensee_email"]').value.trim();
		const name = form.querySelector('[name="licensee_name"]').value.trim();
		button.disabled = true;
		pendingPayment = { tx_ref: checkout.tx_ref, checkout_id: checkout.checkout_id };
		try {
			localStorage.setItem(`smliser-checkout:${checkout.tier_id}`, JSON.stringify({
				callback_url: callbackUrl,
				payment: pendingPayment
			}));
		} catch { /* Verification remains available on this page. */ }

		try {
			window.FlutterwaveCheckout({
				...flutterwaveConfig,
				customer: { email, name },
				callback: (payment) => {
					if (null == payment?.transaction_id) {
						showError(failureMessage);
						verifyButton.hidden = false;
						return;
					}

					pendingPayment = {
						transaction_id: payment.transaction_id,
						tx_ref: payment.tx_ref || checkout.tx_ref,
						checkout_id: checkout.checkout_id
					};
					try {
						localStorage.setItem(`smliser-checkout:${checkout.tier_id}`, JSON.stringify({
							callback_url: callbackUrl,
							payment: pendingPayment
						}));
					} catch { /* Verification remains available on this page. */ }
					void verifyPayment();
				},
				onclose: () => {
					if (pendingPayment) verifyButton.hidden = false;
				}
			});
		} catch {
			showError(failureMessage);
			verifyButton.hidden = false;
		}
	});
})();
