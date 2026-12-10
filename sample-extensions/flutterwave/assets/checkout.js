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
	const buyerDetailsUrl = flutterwaveConfig.buyer_details_url;
	const csrfToken = flutterwaveConfig.csrf_token;
	const checkoutId = flutterwaveConfig.checkout_id;
	delete flutterwaveConfig.callback_url;
	delete flutterwaveConfig.buyer_details_url;
	delete flutterwaveConfig.csrf_token;
	delete flutterwaveConfig.failure_message;
	delete flutterwaveConfig.checkout_id;
	delete flutterwaveConfig.tier_id;
	let pendingPayment = null;
	let verifying = false;
	let verifyAgain = false;
	let verificationModal = null;
	let providerModal = null;

	const showError = (message) => {
		status.textContent = message || failureMessage;
		status.dataset.state = 'error';
		status.hidden = false;
	};

	const showVerification = async () => {
		if (verificationModal || typeof SmliserModal === 'undefined') return;
		const body = document.createElement('div');
		const footer = document.createElement('div');
		body.appendChild(status);
		footer.appendChild(verifyButton);
		const modal = new SmliserModal({
			title: status.dataset.verifyingTitle,
			body,
			footer,
			closeOnBackdropClick: false,
			closeOnEscape: false,
		});
		verificationModal = modal;
		modal.on('afterClose', () => {
			form.insertBefore(status, button);
			form.insertBefore(verifyButton, button);
			verificationModal = null;
		});
		try {
			await modal.open();
		} catch (error) {
			verificationModal = null;
			form.insertBefore(status, button);
			form.insertBefore(verifyButton, button);
			await modal.destroy();
			throw error;
		}
	};

	const verifyPayment = async () => {
		if (!pendingPayment) return;
		if (verifying) {
			verifyAgain = true;
			return;
		}

		verifying = true;
		let completed = false;
		verifyButton.disabled = true;
		verifyButton.hidden = true;
		status.textContent = verifyingMessage;
		status.dataset.state = 'pending';
		status.hidden = false;

		const controller = new AbortController();
		const timeout = window.setTimeout(() => controller.abort(), 30_000);

		try {
			await showVerification();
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

			if (verificationModal) await verificationModal.close();
			await window.SmliserCheckoutResult.open(result, body);
			try {
				localStorage.removeItem(`smliser-checkout:${checkout.tier_id}`);
			} catch { /* The checkout has already been verified. */ }
			form.hidden = true;
			status.hidden = true;
			verifyButton.hidden = true;
			completed = true;
		} catch {
			showError(failureMessage);
			verifyButton.hidden = false;
		} finally {
			window.clearTimeout(timeout);
			verifying = false;
			verifyButton.disabled = false;
			if (verifyAgain && !completed) {
				verifyAgain = false;
				void verifyPayment();
			}
		}
	};

	verifyButton.addEventListener('click', () => {
		void verifyPayment();
	});

	form.addEventListener('submit', async (event) => {
		event.preventDefault();
		if (button.disabled) return;
		if (!form.reportValidity()) return;

		const email = form.querySelector('[name="licensee_email"]').value.trim();
		const name = form.querySelector('[name="licensee_name"]').value.trim();
		button.disabled = true;
		try {
			const response = await fetch(buyerDetailsUrl, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': csrfToken
				},
				body: JSON.stringify({
					checkout_id: checkoutId,
					licensee_email: email,
					licensee_name: name
				})
			});
			const body = await response.json();
			if (!response.ok || !body.success) {
				showError(body.message);
				button.disabled = false;
				return;
			}
		} catch {
			showError(failureMessage);
			button.disabled = false;
			return;
		}

		if (typeof window.FlutterwaveCheckout !== 'function') {
			showError(failureMessage);
			button.disabled = false;
			return;
		}

		pendingPayment = { tx_ref: checkout.tx_ref, checkout_id: checkout.checkout_id };
		try {
			localStorage.setItem(`smliser-checkout:${checkout.tier_id}`, JSON.stringify({
				callback_url: callbackUrl,
				payment: pendingPayment
			}));
		} catch { /* Verification remains available on this page. */ }

		try {
			providerModal = window.FlutterwaveCheckout({
				...flutterwaveConfig,
				customer: { email, name },
				callback: (payment) => {
					if (null == payment?.transaction_id) {
						providerModal?.close?.();
						void verifyPayment();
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
					providerModal?.close?.();
					void verifyPayment();
				},
				onclose: () => {
					if (pendingPayment) void verifyPayment();
				}
			});
		} catch {
			showError(failureMessage);
			verifyButton.hidden = false;
		}
	});
})();
