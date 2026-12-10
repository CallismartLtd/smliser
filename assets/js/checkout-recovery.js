( function () {
	'use strict';

	const container = document.querySelector( '[data-checkout-recovery]' );
	if ( ! container ) return;

	const key = `smliser-checkout:${container.dataset.tier}`;
	const status = container.querySelector( '[data-checkout-recovery-status]' );
	const button = container.querySelector( '[data-checkout-recovery-verify]' );
	const start = container.querySelector( '[data-checkout-recovery-start]' );
	const result = container.querySelector( '[data-smliser-checkout-result]' );
	if ( container.dataset.hostedId && container.dataset.hostedUrl ) {
		let callback;
		try {
			callback = new URL( container.dataset.hostedUrl, window.location.href );
		} catch {
			return;
		}
		if ( callback.origin !== window.location.origin || ! [ 'http:', 'https:' ].includes( callback.protocol ) ) return;
		const resume = container.querySelector( '[data-checkout-recovery-resume]' );
		let payload = { checkout_id: container.dataset.hostedId };
		try {
			if ( container.dataset.hostedPayload ) payload = JSON.parse( container.dataset.hostedPayload );
		} catch {
			return;
		}
		button.hidden = false;
		const verify = async () => {
			button.disabled = true;
			if ( resume ) resume.hidden = true;
			try {
				const response = await fetch( callback.href, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': container.dataset.token },
					body: JSON.stringify( payload ),
				} );
				const body = await response.json();
				if ( response.ok && true === body.success ) {
					if ( start ) start.hidden = true;
					await window.SmliserCheckoutResult.open( result, body );
					button.hidden = true;
					status.hidden = true;
				} else if ( response.ok && resume && 'string' === typeof body.resume_url ) {
					const url = new URL( body.resume_url );
					if ( ! [ 'http:', 'https:' ].includes( url.protocol ) || url.username || url.password ) throw new Error();
					resume.href = url.href;
					resume.hidden = false;
					status.hidden = true;
				} else {
					status.textContent = body.message || container.dataset.error;
					status.hidden = false;
				}
			} catch {
				status.textContent = container.dataset.error;
				status.hidden = false;
			} finally {
				button.disabled = false;
			}
		};
		button.addEventListener( 'click', verify );
		if ( '1' === container.dataset.hostedAuto ) verify();
		return;
	}
	let saved;
	try {
		saved = JSON.parse( localStorage.getItem( key ) );
	} catch {
		return;
	}
	if ( ! saved || ! saved.payment || ! saved.callback_url ) return;
	let callback;
	try {
		callback = new URL( saved.callback_url, window.location.href );
	} catch {
		return;
	}
	if ( callback.origin !== window.location.origin || ! [ 'http:', 'https:' ].includes( callback.protocol ) ) return;

	if ( start ) start.hidden = true;
	button.hidden = false;
	button.addEventListener( 'click', async () => {
		button.disabled = true;
		try {
			const response = await fetch( callback.href, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': container.dataset.token },
				body: JSON.stringify( saved.payment ),
			} );
			const body = await response.json();
			if ( ! response.ok || true !== body.success ) {
				status.textContent = body.message || container.dataset.error;
				status.hidden = false;
				return;
			}
			await window.SmliserCheckoutResult.open( result, body );
			try { localStorage.removeItem( key ); } catch {}
			button.hidden = true;
			status.hidden = true;
		} catch {
			status.textContent = container.dataset.error;
			status.hidden = false;
		} finally {
			button.disabled = false;
		}
	} );
} )();
