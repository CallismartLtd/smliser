/**
 * Forms of themed pages.
 *
 * Pages return HTML and actions return JSON. The theme owns the markup; this
 * script posts a page's forms to their actions and shows the answer, through
 * a markup contract any theme can follow:
 *
 *   form[data-smliser-form]           Posted with fetch() to its action URL, with
 *                                     its method (POST by default; PUT or DELETE
 *                                     through data-method). The answer is JSON:
 *                                     { success, message, redirect? }.
 *   [data-smliser-form-message]       Inside the form: the message is written here,
 *                                     with data-state="error|success".
 *   form[data-confirm="…"]            Asks this question first, in a SmliserModal dialog,
 *                                     and posts only when confirmed. Pages with such
 *                                     forms load modal.js (the client dashboard does);
 *                                     without it, the browser's own dialog is the
 *                                     last resort, so the question is never skipped.
 *     data-confirm-label="…"          The confirm button's text (default "OK").
 *     data-confirm-danger             Styles the confirmation as destructive.
 *   form[data-pass-redirect]          Also posts the page's redirect_url query
 *                                     parameter, so sign-in returns the visitor
 *                                     where they were sent from.
 *   select[data-fieldset-switch]      Shows the fieldsets of the same form whose
 *   fieldset[data-fieldset-for="…"]   data-fieldset-for names this select and whose
 *     data-fieldset-value="…"         data-fieldset-value is its value; the others are
 *                                     hidden and disabled, so they are not posted.
 *   fieldset[data-shown-by="…"]       Shown and enabled only while the checkbox with
 *                                     that ID is ticked (a way to pay's fields, say).
 *   button[data-add-row="…"]          Adds a copy of template#… to the element with
 *                                     data-rows="…" (the same name); "__i__" in the
 *                                     copy's attributes becomes the next row number.
 *   input[data-password-meter]        A password whose strength is shown on the
 *   [data-password-strength]          element in the same form, as
 *                                     data-strength="weak|medium|strong".
 *
 * After success the message is shown; with a redirect URL the browser
 * follows it shortly after, otherwise the form is cleared. What happens
 * next is decided by the action, not here.
 *
 * Needs globals.js (smliserFetchJSON, which sends the CSRF header).
 */
( function () {
	'use strict';

	const REDIRECT_DELAY_MS = 900;

	/** How long a form post may take before the visitor is told and can try again. */
	const REQUEST_TIMEOUT_MS = 30000;

	document.addEventListener( 'DOMContentLoaded', () => {
		initReviewEditor();

		document.querySelectorAll( 'form[data-smliser-form]' ).forEach( ( form ) => {
			form.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				submit( form );
			} );
		} );

		document.querySelectorAll( 'input[data-password-meter]' ).forEach( ( input ) => {
			input.addEventListener( 'input', () => meter( input ) );
		} );

		document.querySelectorAll( 'select[data-fieldset-switch]' ).forEach( ( select ) => {
			select.addEventListener( 'change', () => switchFieldsets( select ) );
			switchFieldsets( select );
		} );

		document.querySelectorAll( 'fieldset[data-shown-by]' ).forEach( ( fieldset ) => {
			const box  = document.getElementById( fieldset.dataset.shownBy );
			const sync = () => {
				const shown = ! box || box.checked;

				fieldset.hidden   = ! shown;
				fieldset.disabled = ! shown;
			};

			box?.addEventListener( 'change', sync );
			sync();
		} );

		document.querySelectorAll( 'button[data-add-row]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => addRow( button.dataset.addRow ) );
		} );
	} );

	/**
	 * Add a row from a template to its rows.
	 *
	 * @param {string} name The template's ID and the rows' data-rows.
	 */
	function addRow( name ) {
		const template = document.getElementById( name );
		const rows     = document.querySelector( `[data-rows="${ CSS.escape( name ) }"]` );

		if ( ! ( template instanceof HTMLTemplateElement ) || ! rows ) {
			return;
		}

		const index = Number( rows.dataset.nextIndex || rows.children.length );
		const row   = template.content.firstElementChild.cloneNode( true );

		[ row, ...row.querySelectorAll( '*' ) ].forEach( ( element ) => {
			for ( const attribute of element.attributes ) {
				if ( attribute.value.includes( '__i__' ) ) {
					attribute.value = attribute.value.replaceAll( '__i__', String( index ) );
				}
			}
		} );

		rows.dataset.nextIndex = String( index + 1 );
		rows.appendChild( row );
		row.querySelector( 'input, select, textarea' )?.focus();
	}

	/**
	 * Initialize the minimal rich-text editor for a review's content.
	 * Keeps the toolbar small: bold, italic and little else.
	 *
	 * @return {void}
	 */
	function initReviewEditor() {
		const textarea = document.querySelector( '#review-content' );

		if ( ! textarea || 'undefined' === typeof tinymce ) {
			return;
		}

		const isDark = 'dark' === document.documentElement.dataset.theme;

		if ( tinymce.get( 'review-content' ) ) {
			tinymce.remove( '#review-content' );
		}

		tinymce.init( {
			selector: '#review-content',
			skin: isDark ? 'oxide-dark' : 'oxide',
			content_css: isDark ? 'dark' : 'default',
			branding: false,
			license_key: 'gpl',
			menubar: false,
			toolbar: 'bold italic | undo redo',
			plugins: 'autoresize',
			autoresize_bottom_margin: 16,
			min_height: 140,
			promotion: false,
			setup( editor ) {
				editor.on( 'init', () => {
					requestAnimationFrame( () => {
						textarea.style.opacity       = '1';
						textarea.style.visibility    = 'visible';
					} );
				} );
			},
		} );
	}

	/**
	 * Show only the fieldsets that belong to a select's current value.
	 *
	 * @param {HTMLSelectElement} select
	 */
	function switchFieldsets( select ) {
		const form = select.form;
		if ( ! form ) {
			return;
		}

		form.querySelectorAll( 'fieldset[data-fieldset-for]' ).forEach( ( fieldset ) => {
			if ( fieldset.dataset.fieldsetFor !== select.name ) {
				return;
			}

			const shown = fieldset.dataset.fieldsetValue === select.value;
			fieldset.hidden   = ! shown;
			fieldset.disabled = ! shown;
		} );
	}

	/**
	 * Post a form and show the answer.
	 *
	 * @param {HTMLFormElement} form
	 * @return {Promise<void>}
	 */
	async function submit( form ) {
		if ( form.dataset.confirm && ! await confirmed( form ) ) {
			return;
		}

		const button = form.querySelector( '[type="submit"]' );

		// Flush any TinyMCE editor inside this form so its HTML reaches the textarea.
		if ( 'undefined' !== typeof tinymce ) {
			for ( const id of Object.keys( tinymce.get() || {} ) ) {
				const editor = tinymce.get( id );
				const element = document.getElementById( id );

				if ( element && form.contains( element ) ) {
					editor.save();
				}
			}
		}

		const body   = new FormData( form );
		const target = new URL( window.location.href ).searchParams.get( 'redirect_url' );

		if ( target && form.hasAttribute( 'data-pass-redirect' ) ) {
			body.set( 'redirect_url', target );
		}

		say( form, '', null );
		busy( button, true );

		let response;

		const controller = new AbortController();
		const timer      = setTimeout( () => controller.abort(), REQUEST_TIMEOUT_MS );

		try {
			response = await smliserFetchJSON( form.action, {
				method: ( form.dataset.method || 'POST' ).toUpperCase(),
				body,
				credentials: 'same-origin',
				signal: controller.signal,
			} );
		} catch ( error ) {
			busy( button, false );
			say(
				form,
				controller.signal.aborted
					? smliserI18n.__( 'The server took too long to answer.' ) + ' ' + smliserI18n.__( 'Please try again.' )
					: error?.message || smliserI18n.__( 'The request failed. Please try again.' ),
				'error'
			);
			return;
		} finally {
			clearTimeout( timer );
		}

		if ( ! response?.success ) {
			busy( button, false );
			say( form, response?.message || response?.data?.message || smliserI18n.__( 'The request failed. Please try again.' ), 'error' );
			return;
		}

		say( form, response.message || response.data?.message || smliserI18n.__( 'Done.' ), 'success' );

		const handled = ! form.dispatchEvent( new CustomEvent( 'smliser:form-success', { bubbles: true, cancelable: true, detail: response } ) );
		if ( handled ) {
			return;
		}

		const redirect = response.redirect || response.data?.redirect;
		const codes    = response.recovery_codes || response.data?.recovery_codes;

		if ( Array.isArray( codes ) && codes.length && 'undefined' !== typeof SmliserModal ) {
			await showRecoveryCodes( codes.map( String ), response.message || '' );
		}

		if ( redirect ) {
			setTimeout( () => {
				window.location.href = redirect;
			}, REDIRECT_DELAY_MS );
			return;
		}

		busy( button, false );
		form.reset();
		form.querySelectorAll( '[data-password-strength]' ).forEach( ( output ) => {
			output.dataset.strength = '';
		} );
	}

	/**
	 * Show one-time recovery codes in a modal with copy and download buttons.
	 * Resolves when the modal is closed.
	 *
	 * @param {string[]} codes
	 * @param {string}   message
	 * @return {Promise<void>}
	 */
	function showRecoveryCodes( codes, message ) {
		return new Promise( ( resolve ) => {
			const body = document.createElement( 'div' );
			const intro = document.createElement( 'p' );
			const list  = document.createElement( 'pre' );
			const note  = document.createElement( 'p' );

			intro.textContent = message || smliserI18n.__( 'Save these one-time recovery codes now.' );
			list.className    = 'security-recovery-codes';
			list.textContent  = codes.join( '\n' );
			note.textContent  = smliserI18n.__( 'Each code works once. They will not be shown again.' );
			note.setAttribute( 'role', 'status' );
			body.append( intro, list, note );

			const button = ( label, className ) => {
				const el = document.createElement( 'button' );
				el.type        = 'button';
				el.className   = `smliser-btn ${ className }`;
				el.textContent = label;
				return el;
			};

			const download = button( smliserI18n.__( 'Download recovery codes' ), 'smliser-btn-secondary' );
			const copy     = button( smliserI18n.__( 'Copy recovery codes' ), 'smliser-btn-secondary' );
			const done     = button( smliserI18n.__( 'Done' ), 'smliser-btn-primary' );
			const footer   = document.createElement( 'div' );
			const text     = codes.join( '\n' ) + '\n';

			footer.className = 'smliser-dialog-buttons';
			footer.append( download, copy, done );

			const modal = new SmliserModal( {
				title: smliserI18n.__( 'Recovery codes' ),
				body,
				width: '520px',
				customClass: 'smliser-dialog',
				closeOnBackdropClick: false,
			} );

			modal.setFooter( footer );

			download.addEventListener( 'click', () => {
				const url  = URL.createObjectURL( new Blob( [ text ], { type: 'text/plain' } ) );
				const link = document.createElement( 'a' );

				link.href     = url;
				link.download = 'recovery-codes.txt';
				document.body.appendChild( link );
				link.click();
				link.remove();
				setTimeout( () => URL.revokeObjectURL( url ), 1000 );
			} );

			copy.addEventListener( 'click', async () => {
				try {
					await navigator.clipboard.writeText( text );
					note.textContent = smliserI18n.__( 'Recovery codes copied.' );
				} catch ( error ) {
					note.textContent = smliserI18n.__( 'Copying failed. Select the codes and copy them yourself.' );
				}
			} );

			let finished = false;
			const finish = () => {
				if ( ! finished ) {
					finished = true;
					resolve();
				}
			};

			done.addEventListener( 'click', async () => {
				await modal.destroy();
				finish();
			} );
			modal.on( 'afterClose', finish );
			modal.open().then( () => done.focus() );
		} );
	}

	/**
	 * Ask a form's data-confirm question.
	 *
	 * @param {HTMLFormElement} form
	 * @return {Promise<boolean>}
	 */
	async function confirmed( form ) {
		const deleting = form.querySelector( '[name="bulk_action"]' )?.value === 'delete' && form.dataset.confirmDelete;
		const message = deleting ? form.dataset.confirmDelete : form.dataset.confirm;

		if ( 'undefined' !== typeof SmliserModal && 'function' === typeof SmliserModal.confirm ) {
			return SmliserModal.confirm( {
				message,
				confirmText: form.dataset.confirmLabel || 'OK',
				danger: !! deleting || form.hasAttribute( 'data-confirm-danger' ),
			} );
		}

		return window.confirm( message );
	}

	/**
	 * Write the outcome in the form; an empty message hides it.
	 *
	 * @param {HTMLFormElement} form
	 * @param {string}          message
	 * @param {string|null}     state "error" or "success".
	 */
	function say( form, message, state ) {
		const box = form.querySelector( '[data-smliser-form-message]' );

		if ( ! box ) {
			return;
		}

		box.textContent = message;
		box.hidden      = '' === message;

		if ( state ) {
			box.dataset.state = state;
			box.setAttribute( 'role', 'error' === state ? 'alert' : 'status' );
		}
	}

	/**
	 * @param {HTMLButtonElement|null} button
	 * @param {boolean}                on
	 */
	function busy( button, on ) {
		if ( button ) {
			button.disabled = on;
			button.setAttribute( 'aria-busy', String( on ) );
		}
	}

	/**
	 * Rate a password: length, and the kinds of characters it uses.
	 *
	 * @param {HTMLInputElement} input
	 */
	function meter( input ) {
		const output = input.form?.querySelector( '[data-password-strength]' );

		if ( ! output ) {
			return;
		}

		const value = input.value;
		const score = [ value.length >= 8, value.length >= 12, /[a-z]/.test( value ), /[A-Z]/.test( value ), /[0-9]/.test( value ), /[^a-zA-Z0-9]/.test( value ) ]
			.filter( Boolean ).length;

		output.dataset.strength = '' === value ? '' : ( score <= 2 ? 'weak' : ( score <= 4 ? 'medium' : 'strong' ) );
	}
} )();