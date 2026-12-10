/**
 * Show a verified checkout's delivery links in the shared result markup.
 *
 * The server must authorize the response, exclude credentials, and omit
 * account_signup_url unless the buyer is signed out and the license email
 * has no account.
 */
( function () {
	'use strict';

	const active = new WeakMap();

	function url( value, sameOrigin = false ) {
		if ( 'string' !== typeof value || '' === value.trim() ) {
			return '';
		}

		try {
			const parsed = new URL( value, window.location.href );
			if ( ! [ 'http:', 'https:' ].includes( parsed.protocol ) || ( sameOrigin && parsed.origin !== window.location.origin ) ) {
				return '';
			}
			return parsed.href;
		} catch {
			return '';
		}
	}

	/**
	 * @param {HTMLElement} result The themed [data-smliser-checkout-result] element.
	 * @param {Object} delivery The server's verified success response.
	 * @return {Promise<SmliserModal>}
	 */
	function open( result, delivery ) {
		if ( ! result || ! delivery || true !== delivery.success ) {
			return Promise.reject( new Error( 'A verified checkout result is required.' ) );
		}

		if ( active.has( result ) ) {
			return active.get( result );
		}

		const redirect = url( result.dataset.downloadsUrl, true );
		const documentLink = result.querySelector( '[data-smliser-license-document]' );
		const appLink = result.querySelector( '[data-smliser-app-download]' );
		const accountLink = result.querySelector( '[data-smliser-create-account]' );
		const accountMessage = result.querySelector( '[data-smliser-create-account-message]' );
		let footer = result.querySelector( '[data-smliser-checkout-footer]' );
		const expiry = result.querySelector( '[data-smliser-download-expiry]' );
		const expiryTime = expiry?.querySelector( 'time' );

		if ( ! redirect || ! documentLink || ! appLink || ! accountLink || ! accountMessage || 'undefined' === typeof SmliserModal ) {
			return Promise.reject( new Error( 'The checkout result is not available.' ) );
		}

		const originalLinks = footer ? [] : [ documentLink, appLink ].map( link => ( { link, parent: link.parentNode, next: link.nextSibling } ) );
		if ( ! footer ) {
			footer = document.createElement( 'div' );
			footer.className = 'smliser-dialog-buttons smliser-choice-buttons';
			footer.append( documentLink, appLink );
		}
		const setLink = ( link, value, sameOrigin = false ) => {
			const href = url( value, sameOrigin );
			link.hidden = ! href;
			if ( href ) {
				link.href = href;
			} else {
				link.removeAttribute( 'href' );
			}
			return !! href;
		};

		const hasDocument = setLink( documentLink, delivery.license_document_url );
		const hasApp = setLink( appLink, delivery.app_download_url );
		accountMessage.hidden = ! setLink( accountLink, delivery.account_signup_url, true );

		const expires = new Date( delivery.download_links_expires );
		if ( expiry && expiryTime ) {
			expiry.hidden = ! ( hasDocument || hasApp ) || 'string' !== typeof delivery.download_links_expires || Number.isNaN( expires.getTime() );
			if ( ! expiry.hidden ) {
				expiryTime.dateTime = expires.toISOString();
				expiryTime.textContent = expires.toLocaleString();
			}
		}

		const parent = result.parentNode;
		const next = result.nextSibling;
		const footerNext = footer.nextSibling;
		const modal = new SmliserModal( {
			title: result.dataset.title,
			body: result,
			footer,
			closeOnBackdropClick: false,
			closeOnEscape: false,
		} );
		const redirectOnClose = () => window.location.assign( redirect );
		modal.on( 'afterClose', redirectOnClose );
		result.hidden = false;

		const opening = modal.open().then( () => modal ).catch( async ( error ) => {
			modal.off( 'afterClose', redirectOnClose );
			try {
				await modal.destroy();
			} finally {
				result.hidden = true;
				if ( originalLinks.length ) {
					for ( const { link, parent: linkParent, next: linkNext } of originalLinks ) {
						if ( linkParent ) linkParent.insertBefore( link, linkNext && linkNext.parentNode === linkParent ? linkNext : null );
					}
				} else {
					result.insertBefore( footer, footerNext && footerNext.parentNode === result ? footerNext : null );
				}
				if ( parent ) {
					parent.insertBefore( result, next && next.parentNode === parent ? next : null );
				}
				active.delete( result );
			}
			throw error;
		} );
		active.set( result, opening );
		return opening;
	}

	function openRequest( result, response ) {
		if ( ! result || true !== response?.success || 'string' !== typeof response.message ) {
			return Promise.reject( new Error( 'A submitted request is required.' ) );
		}
		if ( active.has( result ) ) return active.get( result );
		const redirect = url( result.dataset.downloadsUrl, true );
		const message = result.querySelector( '[data-smliser-manual-message]' );
		if ( ! redirect || ! message || 'undefined' === typeof SmliserModal ) {
			return Promise.reject( new Error( 'The checkout result is not available.' ) );
		}
		message.textContent = response.message;
		const parent = result.parentNode;
		const next = result.nextSibling;
		const modal = new SmliserModal( {
			title: result.dataset.title,
			body: result,
			closeOnBackdropClick: false,
			closeOnEscape: false,
		} );
		const redirectOnClose = () => window.location.assign( redirect );
		modal.on( 'afterClose', redirectOnClose );
		result.hidden = false;
		const opening = modal.open().then( () => modal ).catch( async error => {
			modal.off( 'afterClose', redirectOnClose );
			try {
				await modal.destroy();
			} finally {
				result.hidden = true;
				if ( parent ) parent.insertBefore( result, next && next.parentNode === parent ? next : null );
				active.delete( result );
			}
			throw error;
		} );
		active.set( result, opening );
		return opening;
	}

	window.SmliserCheckoutResult = Object.freeze( { open, openRequest } );
} )();
