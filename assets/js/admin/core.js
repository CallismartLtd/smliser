/**
 * SmartLicenseServer admin UI.
 *
 * Classic script. Load after globals.js and the libraries it relies on
 * (`smliser_var`, `jQuery`, `SmliserModal`, `SmliserToast`, `StringUtils`,
 * `CallismartDatePicker`, `RoleBuilder`, `tinymce`, `Chart`).
 */

( function () {
	'use strict';

	const queryParam	= new URLSearchParams( window.location.search );
	const docEl			= document.documentElement;

	/*
	|----------------
	|Shared Utilities
	|----------------
	*/

	/**
	 * Create an element with properties and children.
	 *
	 * @param {string} tag
	 * @param {Object} [props={}] - Assigned directly to the element (not for `style`).
	 * @param {...(Node|string)} children
	 * @return {HTMLElement}
	 */
	function el( tag, props = {}, ...children ) {
		const node = Object.assign( document.createElement( tag ), props );

		node.append( ...children );

		return node;
	}

	/**
	 * Set a custom validity message that clears on the next edit.
	 *
	 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} field
	 * @param {string} message
	 */
	function flagInvalid( field, message ) {
		field.setCustomValidity( message );
		field.addEventListener( 'input', () => field.setCustomValidity( '' ), { once: true } );
	}

	/**
	 * Fade an element out with jQuery, then remove it.
	 *
	 * @param {Element|null} element
	 * @param {Function} [after] - Runs after removal.
	 */
	function fadeOutAndRemove( element, after ) {
		if ( ! element ) {
			return;
		}

		jQuery( element ).fadeOut( 'slow', () => {
			element.remove();
			after?.();
		} );
	}

	/**
	 * Copy text and flash "Copied!" on the button.
	 *
	 * @param {HTMLButtonElement} button
	 * @param {string} text
	 */
	async function copyWithFeedback( button, text ) {
		try {
			await navigator.clipboard.writeText( text );

			// A button with an icon keeps it: only its label changes.
			const label = button.querySelector( '.smliser-btn_label' ) ?? button;

			button.dataset.label ??= label.textContent;
			label.textContent      = smliserI18n.__( 'Copied!' );
			button.classList.add( 'is-copied' );

			setTimeout( () => {
				label.textContent = button.dataset.label;
				button.classList.remove( 'is-copied' );
			}, 2000 );
		} catch ( error ) {
			console.error( 'Could not copy text', error );
		}
	}

	/**
	 * Build the body and footer for a one-time secret display (API key, download token).
	 *
	 * @param {Object} args
	 * @param {string} args.warning - Text after the "Important:" prefix.
	 * @param {string} args.label - Label before the identifier.
	 * @param {string|number} args.identifier
	 * @param {string} args.secret - The value shown and copied.
	 * @param {string} args.info - Small text on the left of the footer.
	 * @param {string} args.downloadLabel - Download button text.
	 * @return {{ body: HTMLElement, footer: HTMLElement, downloadBtn: HTMLButtonElement }}
	 */
	function buildSecretDelivery( { warning, label, identifier, secret, info, downloadLabel } ) {
		const body = el( 'div', { className: 'smliser-api-key-delivery' },
			el( 'div', { className: 'smliser-api-key-warning' }, el( 'strong', { textContent: smliserI18n.__( 'Important: ' ) } ), warning ),
			el( 'span', { className: 'smliser-api-key-label' }, label, el( 'code', { textContent: String( identifier ) } ) ),
			el( 'div', { className: 'smliser-api-key-display', textContent: secret } ),
		);

		const iconButton = ( className, icon, text ) => {
			const glyph = el( 'i', { className: `ti ${ icon }` } );

			glyph.setAttribute( 'aria-hidden', 'true' );

			return el( 'button', { type: 'button', className: `smliser-btn ${ className }` },
				glyph,
				el( 'span', { className: 'smliser-btn_label', textContent: text } ),
			);
		};

		const downloadBtn = iconButton( 'smliser-btn-secondary', 'ti-download', downloadLabel );
		const copyBtn     = iconButton( 'smliser-btn-primary smliser-copy-btn', 'ti-copy', smliserI18n.__( 'Copy Key' ) );
		const footer      = el( 'div', { className: 'smliser-modal-footer-api-actions' },
			el( 'span', { className: 'smliser-modal-footer-api-actions_info', textContent: info } ),
			el( 'div', { className: 'smliser-modal-footer-api-actions_buttons' }, downloadBtn, copyBtn ),
		);

		copyBtn.addEventListener( 'click', () => copyWithFeedback( copyBtn, secret ) );

		return { body, footer, downloadBtn };
	}

	/**
	 * Safe localStorage access; storage can throw in private modes or when blocked.
	 */
	const storage = {
		get( key ) {
			try {
				return localStorage.getItem( key );
			} catch {
				return null;
			}
		},

		set( key, value ) {
			try {
				localStorage.setItem( key, value );
			} catch ( error ) {
				console.warn( `Could not store "${ key }": ${ error.message }` );
			}
		},
	};

	/*
	|-------------
	|Form Controls
	|-------------
	*/

	function initAutoSelect2() {
		const $adminPage = jQuery( '.smliser-admin-page' ).css( 'position', 'relative' );
		const $dropdownParent = $adminPage.length ? $adminPage : jQuery( document.body );

		jQuery( '.smliser-auto-select2 select' )
			.not( '.select2-hidden-accessible' )
			.select2( {
				width: '100%',
				dropdownParent: $dropdownParent,
			} );

		jQuery( document )
			.off( 'click.smliserSelect2Label' )
			.on( 'click.smliserSelect2Label', 'label[for]', function ( e ) {
				const targetId = jQuery( this ).attr( 'for' );
				if ( ! targetId ) {
					return;
				}

				const $select = jQuery( '#' + jQuery.escapeSelector( targetId ) );
				if ( ! $select.length || ! $select.hasClass( 'select2-hidden-accessible' ) ) {
					return;
				}

				if ( ! $select.closest( '.smliser-auto-select2' ).length ) {
					return;
				}

				e.preventDefault();
				$select.select2( 'open' );
			} );
	}

	function initLicenseAppSelect() {
		const select = document.querySelector( '.license-app-select' );

		if ( select ) {
			smliserSelect2AppSelect( select );
		}
	}

	function initDatePickers() {
		CallismartDatePicker.mountAll();
		CallismartDatePicker.setGlobalTheme( docEl.dataset.theme );

        const observer = new MutationObserver( ( mutations ) => {
            for ( const mutation of mutations ) {
                if ( mutation.type === 'attributes' && mutation.attributeName === 'data-theme' ) {
                    const theme = mutation.target.dataset.theme;
                    CallismartDatePicker.setGlobalTheme( theme );
                }
            }	
        });

        observer.observe( docEl, {
            attributes: true,
            attributeFilter: [ 'data-theme' ]
        });
	}

	function initHelpTooltips() {
		smliserHelpToolTip();
	}

	function initEntitySearches() {
		/** @type {HTMLSelectElement|null} */
		const usersSearch        = document.querySelector( '#user_id, #member_id' );
		const ownerSubjectSearch = document.querySelector( '#subject_id' );
		const ownersSearch       = document.querySelector( '#owner_id, #app_owner_id' );

		if ( usersSearch ) {
			const selectedUser = usersSearch.value.trim();

			// A preselected user is locked: submit it through a hidden input instead.
			if ( selectedUser ) {
				usersSearch.closest( 'form' )?.append(
					el( 'input', { type: 'hidden', name: usersSearch.name, value: selectedUser } )
				);

				usersSearch.removeAttribute( 'name' );
				usersSearch.disabled = true;
			}

			smliserSearchSecurityEntities( usersSearch, {
				entityType: 'owner_subjects',
				placeholder: smliserI18n.__( 'Search users...' ),
				types: [ 'individual' ],
			} );
		}

		if ( ownerSubjectSearch ) {
			smliserSearchSecurityEntities( ownerSubjectSearch, {
				entityType: 'owner_subjects',
				placeholder: smliserI18n.__( 'Search for users or organizations...' ),
			} );
		}

		if ( ownersSearch ) {
			smliserSearchSecurityEntities( ownersSearch, {
				entityType: 'resource_owners',
				placeholder: smliserI18n.__( 'Search for resource owners...' ),
			} );
		}
	}

	function initPasswordGenerator() {
		const btn = document.querySelector( '#smliser-generate-password' );

		if ( ! btn ) {
			return;
		}

		const fieldIds = StringUtils.JSONparse( btn.getAttribute( 'data-fields' ), null );

		if ( ! Array.isArray( fieldIds ) ) {
			return;
		}

		/** @type {HTMLInputElement[]} */
		const fields = fieldIds.map( ( id ) => document.getElementById( id ) ).filter( Boolean );

		btn.addEventListener( 'click', ( e ) => {
			if ( ! e.target.closest( '.button' ) ) {
				return;
			}

			const password = StringUtils.generatePassword();

			fields.forEach( ( field ) => {
				field.value = password;
			} );
		} );
	}

	function initPasswordFields() {
		/** @type {NodeListOf<HTMLInputElement>} */
		const fields = document.querySelectorAll( 'input[type="password"].smliser-password-input' );

		fields.forEach( ( pwdInput ) => {
			pwdInput.parentElement.addEventListener( 'click', ( e ) => {
				const btn = e.target.closest( '.smliser-password-toggle' );

				if ( ! btn ) {
					return;
				}

				const passwordField = document.getElementById( btn.dataset.target );

				if ( ! passwordField ) {
					return;
				}

				const reveal = 'password' === passwordField.type;

				passwordField.type = reveal ? 'text' : 'password';
				btn.querySelector( '.smliser-eye-show' ).style.display = reveal ? 'none' : 'block';
				btn.querySelector( '.smliser-eye-hide' ).style.display = reveal ? 'block' : 'none';
				btn.setAttribute( 'aria-label', reveal ? smliserI18n.__( 'Hide password' ) : smliserI18n.__( 'Show password' ) );
			} );

			// Fields render disabled so browsers don't autofill them; unlock after a beat.
			setTimeout( () => {
				if ( ! pwdInput.disabled ) {
					return;
				}

				pwdInput.disabled = false;
				pwdInput.type     = 'text';

				if ( queryParam.has( 'section', 'edit' ) ) {
					pwdInput.required = false;
				}
			}, 500 );
		} );
	}

	function initOptionForms() {
		/** @type {NodeListOf<HTMLFormElement>} */
		const forms = document.querySelectorAll( 'form.smliser-options-form' );

		forms.forEach( ( form ) => {
			// The Save bar's status: clean, dirty (unsaved changes) or saved.
			const actions = form.querySelector( '.smliser-settings-actions' );
			const status  = actions?.querySelector( '.smliser-settings-actions_status' );
			const setState = ( state ) => {
				if ( ! actions ) {
					return;
				}

				actions.dataset.state = state;

				if ( status ) {
					status.textContent = status.dataset[ `text${ state.charAt( 0 ).toUpperCase() }${ state.slice( 1 ) }` ] || '';
				}
			};

			form.addEventListener( 'input', () => setState( 'dirty' ) );
			form.addEventListener( 'change', () => setState( 'dirty' ) );
			window.jQuery?.( form ).on( 'change', 'select', () => setState( 'dirty' ) );

			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();

				const { slug } = form.dataset;

				if ( ! slug ) {
					await SmliserModal.error( 'This form does not have a slug dataset.', 'Form Error.' );
					return;
				}

				const payLoad   = new FormData( form );
				const submitBtn = form.querySelector( 'button[type="submit"]' );
				const spinner   = showSpinner( '.smliser-spinner', true );

				payLoad.set( 'security', smliser_var.csrf_token );
				submitBtn?.setAttribute( 'disabled', 'disabled' );

				try {
					const response = await smliserFetchJSON( smliserAjaxUrl( `options-form/${ slug }` ), {
						method: 'POST',
						body: payLoad,
						credentials: 'same-origin',
					} );

					setState( 'saved' );
					form.dispatchEvent( new CustomEvent( 'smliser:options-saved', { detail: response } ) );
					await SmliserModal.success( response?.data?.message ?? smliserI18n.__( 'Success' ), smliserI18n.__( 'Saved' ) );

					// The page moved (e.g. a new admin URL prefix): go to its new address.
					const redirect = response?.data?.redirect;

					if ( 'string' === typeof redirect && redirect.startsWith( window.location.origin + '/' ) ) {
						window.location.assign( redirect );
						return;
					}
				} catch ( error ) {
					await SmliserModal.error( error.message, error.statusText || 'Error' );
				} finally {
					removeSpinner( spinner );
					submitBtn?.removeAttribute( 'disabled' );
				}
			} );
		} );
	}

	function initEmailProviderSelect() {
		const select = document.querySelector( '#email_default_provider' );

		if ( ! select ) {
			return;
		}

		jQuery( select ).on( 'select2:select', ( e ) => {
			const value = e.params.data.id;

			jQuery( '.smliser-provider-card' ).removeClass( 'smliser-provider-card--active' );
			jQuery( `.smliser-provider-card.${ CSS.escape( value ) }` ).addClass( 'smliser-provider-card--active' );
		} );
	}

	function initAvatarUploads() {
		document.querySelectorAll( '.smliser-avatar-upload' ).forEach( ( avatarUpload ) => {
			/** @type {HTMLInputElement} */
			const fileInput = avatarUpload.querySelector( 'input[type="file"]' );

			/** @type {HTMLImageElement} */
			const imagePreview     = avatarUpload.querySelector( '.smliser-avatar-upload_image-preview' );
			const imageHolder      = avatarUpload.querySelector( '.smliser-avatar-upload_image-holder' );
			const imageNamePreview = avatarUpload.querySelector( '.smliser-avatar-upload_data-filename' );
			const buttonsRow       = avatarUpload.querySelector( '.smliser-avatar-upload_buttons-row' );

			const original = {
				src: imagePreview.src,
				title: imagePreview.title,
				filename: imageNamePreview?.textContent,
			};

			const MAX_SIZE = 2 * 1024 * 1024;

			imagePreview.draggable = false;

			const revokePreview = () => {
				if ( imagePreview.src.startsWith( 'blob:' ) ) {
					URL.revokeObjectURL( imagePreview.src );
				}
			};

			const clearImagePreview = () => {
				revokePreview();

				fileInput.value    = '';
				imagePreview.src   = original.src;
				imagePreview.title = original.title;

				if ( imageNamePreview ) {
					imageNamePreview.textContent = original.filename;
				}

				buttonsRow?.querySelector( '.clear' )?.classList.add( 'smliser-hide' );
				buttonsRow?.querySelector( '.add-file' )?.classList.remove( 'smliser-hide' );
			};

			const openFullscreen = async () => {
				if ( ! imageHolder?.requestFullscreen ) {
					SmliserToast.show( smliserI18n.__( 'Fullscreen not supported by your browser.' ), 3000 );
					return;
				}

				try {
					await imageHolder.requestFullscreen();
				} catch ( error ) {
					SmliserToast.show( smliserI18n.sprintf( smliserI18n.__( 'Error attempting to enable fullscreen: %s' ), error.message ), 3000 );
				}
			};

			avatarUpload.addEventListener( 'dragover', ( e ) => {
				e.preventDefault();
				e.dataTransfer.dropEffect = e.dataTransfer.types.includes( 'Files' ) ? 'copy' : 'none';
				avatarUpload.style.border = 'dashed 3px #dcdcde';
			} );

			avatarUpload.addEventListener( 'dragleave', ( e ) => {
				e.preventDefault();
				avatarUpload.style.removeProperty( 'border' );
			} );

			avatarUpload.addEventListener( 'drop', ( e ) => {
				e.preventDefault();
				avatarUpload.style.removeProperty( 'border' );

				const [ file ] = e.dataTransfer.files;

				if ( ! file ) {
					return;
				}

				const transfer = new DataTransfer();

				transfer.items.add( file );
				fileInput.files = transfer.files;
				fileInput.dispatchEvent( new Event( 'change' ) );
			} );

			imageNamePreview?.addEventListener( 'click', openFullscreen );
			imagePreview.addEventListener( 'dblclick', openFullscreen );

			buttonsRow?.addEventListener( 'click', ( e ) => {
				const btn = e.target.closest( 'button' );

				if ( btn?.classList.contains( 'clear' ) ) {
					clearImagePreview();
				} else if ( btn?.classList.contains( 'add-file' ) ) {
					fileInput.click();
				}
			} );

			fileInput?.addEventListener( 'change', () => {
				const [ image ] = fileInput.files;

				if ( ! image?.type.startsWith( 'image/' ) ) {
					clearImagePreview();
					SmliserToast.show( smliserI18n.__( 'Please upload an image.' ), 3000 );
					return;
				}

				if ( image.size > MAX_SIZE ) {
					SmliserToast.show( smliserI18n.__( 'File is too large. Maximum size is 2MB.' ), 3000 );
					fileInput.value = '';
					return;
				}

				revokePreview();

				imagePreview.src   = URL.createObjectURL( image );
				imagePreview.title = image.name;

				if ( imageNamePreview ) {
					imageNamePreview.textContent = image.name;
				}

				buttonsRow?.querySelector( '.clear' )?.classList.remove( 'smliser-hide' );
			} );
		} );
	}

	/**
	 * The date and time format fields of the general settings
	 * (templates/admin/contents/options/datetime-format-field.php).
	 *
	 * A preset fills in the format input; typing in it picks "Custom". The
	 * preview shows the current moment with the format, in the timezone
	 * chosen in the same form, and updates as either changes. Timezone
	 * names and offsets (e, T, O, P) show the browser's zone: the server
	 * writes them for the chosen one once saved.
	 */
	function initDatetimeFormatFields() {
		const fields = document.querySelectorAll( '.smliser-format-field' );

		if ( ! fields.length ) {
			return;
		}

		const form     = fields[ 0 ].closest( 'form' );
		const timezone = form?.querySelector( 'select[name="timezone"]' );

		/**
		 * Now, as the wall clock reads in a timezone, as a local Date.
		 *
		 * @param {string} zone IANA name.
		 * @returns {Date}
		 */
		const nowIn = ( zone ) => {
			const now = new Date();

			try {
				const parts = Object.fromEntries(
					new Intl.DateTimeFormat( 'en-US', {
						timeZone: zone,
						hourCycle: 'h23',
						year: 'numeric', month: 'numeric', day: 'numeric',
						hour: 'numeric', minute: 'numeric', second: 'numeric',
					} ).formatToParts( now ).map( ( part ) => [ part.type, part.value ] )
				);

				return new Date( +parts.year, +parts.month - 1, +parts.day, +parts.hour, +parts.minute, +parts.second );
			} catch ( e ) {
				return now; // Unknown zone: the browser's.
			}
		};

		const render = () => {
			const now = nowIn( timezone?.value || smliser_var?.timezone || 'UTC' );

			fields.forEach( ( field ) => {
				const input  = field.querySelector( '.smliser-format-field_input' );
				const output = field.querySelector( '.smliser-format-field_output' );
				const format = input.value.trim();

				field.querySelectorAll( '.smliser-format-field_option:not(.smliser-format-field_option--custom) .smliser-format-field_example' ).forEach( ( example ) => {
					const radio = example.parentElement.querySelector( 'input[type="radio"]' );

					example.textContent = StringUtils.formatDate( now, radio.value );
				} );

				output.textContent = format ? StringUtils.formatDate( now, format ) : '';
				output.classList.toggle( 'is-empty', ! format );
			} );
		};

		fields.forEach( ( field ) => {
			const input  = field.querySelector( '.smliser-format-field_input' );
			const radios = field.querySelectorAll( 'input[type="radio"]' );
			const custom = field.querySelector( '.smliser-format-field_option--custom input[type="radio"]' );

			radios.forEach( ( radio ) => radio.addEventListener( 'change', () => {
				if ( radio === custom ) {
					input.focus();
					input.select();
				} else {
					input.value = radio.value;
				}

				render();
			} ) );

			input.addEventListener( 'input', () => {
				const preset = Array.from( radios ).find( ( radio ) => radio !== custom && radio.value === input.value.trim() );

				( preset || custom ).checked = true;
				render();
			} );
		} );

		if ( timezone ) {
			timezone.addEventListener( 'change', render );
			// Select2 reports its changes through jQuery only.
			window.jQuery?.( timezone ).on( 'change', render );
		}

		render();

		// Keep the minutes current while the page is open.
		window.setInterval( render, 30000 );
	}

	/**
	 * The site image fields of the general settings: the favicon and the logo
	 * (templates/admin/contents/options/site-image-field.php).
	 *
	 * Previews the chosen image before it is saved; the reset button asks the
	 * server to remove the uploaded one. Types, size and messages come from the
	 * field's data attributes. The server validates the file again: these
	 * checks only spare a round trip.
	 */
	function initSiteImageFields() {
		document.querySelectorAll( '.smliser-site-image-field' ).forEach( ( field ) => {
			/** @type {HTMLInputElement} */
			const fileInput   = field.querySelector( 'input[type="file"]' );
			/** @type {HTMLInputElement} */
			const removeInput = field.querySelector( '.smliser-site-image-field_remove' );
			/** @type {HTMLImageElement} */
			const preview     = field.querySelector( '.smliser-site-image-field_preview' );
			const empty       = field.querySelector( '.smliser-site-image-field_empty' );
			const resetBtn    = field.querySelector( '.smliser-site-image-field_reset' );
			const status      = field.querySelector( '.smliser-site-image-field_status' );
			const { defaultSrc = '', responseKey = '', kind = '' } = field.dataset;
			const maxSize     = Number( field.dataset.maxSize ) || 0;
			const types       = ( field.dataset.types || '' ).split( ',' ).filter( Boolean );
			const extensions  = ( field.dataset.extensions || '' ).split( ',' ).filter( Boolean );

			const revokePreview = () => {
				if ( preview.src.startsWith( 'blob:' ) ) {
					URL.revokeObjectURL( preview.src );
				}
			};

			const showImage = ( src ) => {
				revokePreview();
				preview.src = src || '';
				preview.classList.toggle( 'smliser-hide', ! src );
				empty?.classList.toggle( 'smliser-hide', !! src );
			};

			const setStatus = ( text ) => {
				status.textContent = text;
			};

			const accepted = ( file ) => {
				const name = file.name.toLowerCase();

				return types.includes( file.type ) || extensions.some( ( ext ) => name.endsWith( `.${ ext }` ) || ( 'jpg' === ext && name.endsWith( '.jpeg' ) ) );
			};

			field.querySelector( '.smliser-site-image-field_upload' )?.addEventListener( 'click', () => fileInput.click() );

			fileInput.addEventListener( 'change', () => {
				const [ file ] = fileInput.files;

				if ( ! file ) {
					return;
				}

				if ( ! accepted( file ) ) {
					fileInput.value = '';
					SmliserToast.show( field.dataset.textType, 3000 );
					return;
				}

				if ( maxSize && file.size > maxSize ) {
					fileInput.value = '';
					SmliserToast.show( field.dataset.textSize, 3000 );
					return;
				}

				removeInput.value = '';
				showImage( URL.createObjectURL( file ) );
				resetBtn?.classList.remove( 'smliser-hide' );
				setStatus( field.dataset.textChosen );
			} );

			resetBtn?.addEventListener( 'click', () => {
				fileInput.value   = '';
				removeInput.value = '1';
				showImage( defaultSrc );
				resetBtn.classList.add( 'smliser-hide' );
				setStatus( field.dataset.textReset );
			} );

			// After a save: show what the server now uses.
			field.closest( 'form' )?.addEventListener( 'smliser:options-saved', ( e ) => {
				const data = e.detail?.data;

				if ( ! data || ! ( responseKey in data ) ) {
					return;
				}

				const url = data[ responseKey ] || '';

				showImage( url || defaultSrc );
				fileInput.value   = '';
				removeInput.value = '';
				resetBtn?.classList.toggle( 'smliser-hide', ! url || url === defaultSrc );
				setStatus( '' );

				if ( 'favicon' === kind && url ) {
					document.querySelectorAll( 'link[rel="icon"]' ).forEach( ( link ) => {
						link.href = url;
						link.removeAttribute( 'type' );
					} );
				}
			} );
		} );
	}

	function initCopyElements() {
		document.querySelectorAll( '.smliser-click-to-copy' ).forEach( ( element ) => {
			element.addEventListener( 'click', () => smliserCopyToClipboard( element.dataset.copyValue ?? '' ) );
		} );
	}

	function initLegacyTooltips() {
		document.querySelectorAll( '.smliser-form-description, .smliser-tooltip' ).forEach( ( target ) => {
			/** @type {HTMLElement|null} */
			let bubble = null;

			target.addEventListener( 'mouseenter', () => {
				const title = target.getAttribute( 'title' );

				if ( ! title ) {
					return;
				}

				target.dataset.title = title;
				target.removeAttribute( 'title' );

				bubble = el( 'div', { className: 'custom-tooltip', innerText: title } );
				document.body.append( bubble );

				const rect = target.getBoundingClientRect();

				bubble.style.top  = `${ rect.top + window.scrollY - bubble.offsetHeight - 5 }px`;
				bubble.style.left = `${ rect.left + window.scrollX + ( rect.width / 2 ) - ( bubble.offsetWidth / 2 ) }px`;
				bubble.classList.add( 'show' );
			} );

			target.addEventListener( 'mouseleave', () => {
				if ( ! bubble ) {
					return;
				}

				const leaving = bubble;

				bubble = null;
				leaving.classList.remove( 'show' );
				setTimeout( () => leaving.remove(), 300 );

				target.setAttribute( 'title', target.dataset.title );
				delete target.dataset.title;
			} );
		} );
	}

	/*
	|----------
	|Navigation
	|----------
	*/

	function initStickyNav() {
		const adminNav = document.querySelector( '.smliser-top-nav' );

		if ( ! adminNav ) {
			return;
		}

		// The header is sticky inside the content area, which is what scrolls.
		const scroller = adminNav.closest( '.dashboard-content' ) || document.scrollingElement;

		scroller.addEventListener( 'scroll', () => {
			adminNav.classList.toggle( 'is-scrolled', scroller.scrollTop > 0 );
		}, { passive: true } );
	}

	/*
	|--------
	|Licenses
	|--------
	*/

	function initLicenseDelete() {
		const deleteBtn = document.getElementById( 'smliser-license-delete-button' );

		if ( ! deleteBtn ) {
			return;
		}

		deleteBtn.addEventListener( 'click', async ( e ) => {
			e.preventDefault();

			const confirmed = await SmliserModal.confirm( smliserI18n.__( 'You are about to delete this license, be careful action cannot be reversed' ) );

			if ( ! confirmed ) {
				return;
			}

			try {
				const response = await smliserFetchJSON( smliserAjaxUrl( 'license-delete', { license_id: queryParam.get( 'id' ) } ), {
					method: 'DELETE',
					credentials: 'same-origin',
				} );

				if ( ! response.success ) {
					throw new Error( response.data?.message ?? smliserI18n.__( 'Unable to delete license' ) );
				}

				await SmliserModal.success( response.data?.message ?? smliserI18n.__( 'Deleted successfully' ) );

				if ( response.data?.redirect ) {
					window.location.href = new URL( response.data.location ).href;
				}
			} catch ( error ) {
				await SmliserModal.error( error.message );
			}
		} );
	}

	function initDownloadTokenModal() {
		const trigger = document.querySelector( '.smliser-generate-download-token-btn' );

		if ( ! trigger ) {
			return;
		}

		const config = StringUtils.JSONparse( trigger.getAttribute( 'data-args' ) );

		if ( ! config ) {
			return;
		}

		const { license_id: licenseId, app_name: appName } = config;

		const form = el( 'form', {
			className: 'smliser-license-download-token-form',
			id: 'licenseDownloadTokenForm',
		} );

		form.innerHTML = `
			<input type="hidden" name="license_id">
			<em>${ smliserI18n.esc( smliserI18n.__( 'Download tokens allow clients to download the application monetized under this license without exposing the primary license key. If expiry is not set, the token will be valid for 24 hours by default.' ) ) }</em>
			<label for="expiryDate" class="smliser-form-label-row">${ smliserI18n.esc( smliserI18n.__( 'Token Expiry (optional)' ) ) }
				<input type="datetime-local" name="expiry" id="expiryDate" class="smliser-input" smliser-date-picker="date">
			</label>
		`;

		form.elements.license_id.value = licenseId;

		const footer = el( 'div', { className: 'smliser-dialog-buttons' } );

		footer.innerHTML = `<button type="submit" class="smliser-btn" form="${ form.id }">${ smliserI18n.esc( smliserI18n.__( 'Generate Token' ) ) }</button>`;

		const modal = new SmliserModal( {
			title: appName ? smliserI18n.sprintf( smliserI18n.__( 'Generate Download Token for %s' ), appName ) : smliserI18n.__( 'Generate Download Token' ),
			body: form,
			showCloseButton: true,
			closeOnBackdropClick: false,
			animation: true,
			closeOnEscape: true,
			footer,
			maxWidth: '600px',
		} );

		let pickerMounted = false;

		modal.on( 'afterOpen', () => {
			if ( ! pickerMounted ) {
				CallismartDatePicker.mountAll();
				pickerMounted = true;
			}
		} );

		modal.on( 'onSubmit', async ( e ) => {
			if ( ! config.is_issued ) {
				await SmliserModal.error( 'Download token can only be generated for issued licenses.' );
				// return;
			}

			try {
				const payLoad = new FormData( e.getBody( 'form' ) );

				payLoad.set( 'security', smliser_var.csrf_token );

				const response = await smliserFetchJSON( smliserAjaxUrl( 'generate-app-download-token' ), {
					method: 'POST',
					body: payLoad,
				} );

				if ( ! response.success ) {
					throw new Error( response.data?.message ?? smliserI18n.__( 'Unable to generate download token' ) );
				}

				const {
					token,
					expiry,
					licensee_fullname: licensee,
					document_download_url: documentUrl,
				} = response.data ?? {};

				if ( ! token ) {
					await SmliserModal.error( 'Unable to get download token data' );
					return;
				}

				const delivery = buildSecretDelivery( {
					warning: smliserI18n.__( 'Copy this token now. For security, it will not be shown to you again.' ),
					label: smliserI18n.__( 'License ID: ' ),
					identifier: licenseId,
					secret: token,
					info: smliserI18n.sprintf( smliserI18n.__( 'License issued to: %s' ), licensee ?? 'N/A' ),
					downloadLabel: smliserI18n.__( 'Download License File' ),
				} );

				delivery.downloadBtn.addEventListener( 'click', async () => {
					try {
						const licenseFile = await smliserFetchBlob( documentUrl );
						const tokenLines  = [
							'\r\n',
							`Download Token: ${ token }`,
							`Token Expiry: ${ expiry ?? '24 hours from now' }`,
						].join( '\r\n' );

						const filename = ( licensee ?? 'licensee' ).replace( /\s+/g, '-' ).toLowerCase();

						smliserSaveBlob(
							new Blob( [ licenseFile, tokenLines ], { type: 'text/plain' } ),
							`${ filename }-license-${ Date.now() }.txt`
						);
					} catch ( error ) {
						await SmliserModal.error( error.message, 'Download Failed' );
					}
				} );

				modal.setBody( delivery.body )
					.setFooter( delivery.footer )
					.setTitle( smliserI18n.__( 'Download Token Generated' ) );

				modal.open().then( () => delivery.downloadBtn.focus() );
				modal.on( 'afterClose', () => window.location.reload() );
			} catch ( error ) {
				SmliserModal.error( error.message, 'Request Error' );
			}
		} );

		trigger.addEventListener( 'click', ( e ) => {
			e.preventDefault();
			modal.open();
		} );
	}

	function initLicenseKeyContainers() {
		document.querySelectorAll( '.smliser-license-obfuscation' ).forEach( ( container ) => {
			const inputField = container.querySelector( '.smliser-license-input' );

			container.addEventListener( 'click', async ( e ) => {
				if ( e.target.closest( '.smliser-licence-key-visibility-toggle' ) ) {
					inputField.classList.toggle( 'active' );
					return;
				}

				if ( ! e.target.closest( '.copy-key' ) ) {
					return;
				}

				try {
					await navigator.clipboard.writeText( container.querySelector( '.smliser-license-text' ).value );
					SmliserToast.show( 'copied', 2000 );
				} catch ( error ) {
					SmliserToast.show( error.message, 2000 );
				}
			} );
		} );
	}

	function initLicenseDomains() {
		const container = document.querySelector( '.smliser-all-license-domains' );

		if ( ! container ) {
			return;
		}

		container.addEventListener( 'click', async ( e ) => {
			if ( e.target.closest( 'a' ) || ! e.target.closest( '.remove' ) ) {
				return;
			}

			const confirmed = await SmliserModal.confirm( smliserI18n.__( 'Are you sure you want to remove this domain?' ) );

			if ( ! confirmed ) {
				return;
			}

			const row    = e.target.closest( '[data-domain-value]' );
			const domain = row?.dataset.domainValue;			

			if ( ! domain ) {
				SmliserToast.show( smliserI18n.__( 'Domain value was not found' ), 5000 );
				return;
			}

			const payLoad	= new FormData();
			payLoad.set( 'license_id', queryParam.get( 'id' ) );
			payLoad.set( 'domain', domain );

			const url = smliserAjaxUrl( 'license-uninstall-domain' );

			try {
				const response = await smliserFetchJSON( url, { 
					credentials: 'same-origin',
					method: 'POST',
					body: payLoad
				});

				if ( ! response.success ) {
					throw new Error( response.data?.message ?? smliserI18n.__( 'An error occurred' ) );
				}

				SmliserToast.show( response.data?.message ?? smliserI18n.__( 'Success' ), 5000 );
				fadeOutAndRemove( row );
			} catch ( error ) {
				SmliserToast.show( error.message, 5000 );
			}
		} );
	}

	function initLicenseForm() {
		/** @type {HTMLFormElement|null} */
		const form = document.querySelector( '.smliser-license-form' );

		if ( ! form ) {
			return;
		}

		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();

			const spinner = showSpinner( '.smliser-spinner', true );

			try {
				const response = await smliserFetchJSON( smliserAjaxUrl( form.dataset.slug, {}, { nonce: true } ), {
					credentials: 'same-origin',
					method: 'POST',
					body: new FormData( form ),
				} );

				if ( ! response.success ) {
					throw new Error( response.data?.message ?? response.message ?? smliserI18n.__( 'Unable to save license' ) );
				}

				await SmliserModal.success( response.data?.message ?? response.message );

				if ( response.redirect_url ) {
					window.location.href = response.redirect_url;
				}
			} catch ( error ) {
				SmliserModal.error( error.message );
			} finally {
				removeSpinner( spinner );
			}
		} );
	}

	/*
	|----
	|Apps
	|----
	*/

	function initUpgradeButton() {
		const updateBtn = document.querySelector( '#smliser-update-btn' );

		if ( ! updateBtn ) {
			return;
		}

		const notice = document.querySelector( '#smliser-click-notice' );

		updateBtn.addEventListener( 'click', async ( e ) => {
			e.preventDefault();

			updateBtn.parentElement.style.display = 'none';

			if ( notice ) {
				const dismissBtn = el( 'span', { className: 'ti ti-x' } );

				Object.assign( dismissBtn.style, { color: 'red', float: 'right' } );
				dismissBtn.addEventListener( 'click', () => dismissBtn.parentElement.parentElement.remove() );

				notice.style.display = 'block';
				notice.append( dismissBtn );
			}

			try {
				const data = await smliserFetchJSON( smliserAjaxUrl( '', { action: 'smliser_upgrade' }, { nonce: true } ) );

				SmliserToast.show(
					data.data?.message || ( data.success ? smliserI18n.__( 'Upgrade successful!' ) : smliserI18n.__( 'An error occurred' ) ),
					5000
				);
			} catch ( error ) {
				SmliserToast.show( error.message || smliserI18n.__( 'An unexpected error occurred' ), 5000 );
			}
		} );
	}

	function initAppStatusActions() {
		document.querySelectorAll( '.smliser-app-delete-button, .smliser-app-restore-button' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', async ( e ) => {
				e.preventDefault();

				const args = StringUtils.JSONparse( btn.getAttribute( 'data-action-args' ) );

				if ( ! args ) {
					SmliserToast.show( smliserI18n.__( 'App data not found' ), 5000 );
					return;
				}

				if ( 'trash' === args.status ) {
					const confirmed = await SmliserModal.confirm(
						smliserI18n.sprintf( smliserI18n.__( 'You are about to trash this %s, it will be automatically deleted after 60 days. Are you sure you want to proceed?' ), args.type )
					);

					if ( ! confirmed ) {
						return;
					}
				}

				const url = smliserAjaxUrl( 'set-status', {
					app_slug: args.slug,
					app_type: args.type,
					app_status: args.status,
				}, { nonce: true } );

				try {
					const response = await smliserFetchJSON( url, {
						method: 'PATCH'
					});

					if ( ! response.success ) {
						throw new Error( response.data?.message ?? smliserI18n.__( 'Request failed' ) );
					}

					SmliserToast.show( `Success: ${ response.data.message }`, 3000 );
					setTimeout( () => {
						window.location.href = response.data.redirect_url;
					}, 3000 );
				} catch ( error ) {
					SmliserToast.show( `Error: ${ error.message }`, 6000 );
				}
			} );
		} );
	}

	/*
	|------
	|Tables
	|------
	*/

	function initTableSearch() {
		const searchInput = document.getElementById( 'smliser-search' );
		const tableBody   = document.querySelector( '.smliser-table tbody' );

		if ( ! searchInput || ! tableBody ) {
			return;
		}

		// Columns 2-7: license ID, client, key, service ID, item ID, status.
		const SEARCH_COLUMNS = [ 2, 3, 4, 5, 6, 7 ];

		const rows = Array.from( tableBody.querySelectorAll( 'tr' ), ( row ) => ( {
			row,
			cells: SEARCH_COLUMNS.map( ( n ) => row.querySelector( `td:nth-child(${ n })` )?.textContent.toLowerCase() ?? '' ),
		} ) );

		searchInput.addEventListener( 'input', () => {
			const term    = searchInput.value.toLowerCase();
			let anyMatch  = false;

			for ( const { row, cells } of rows ) {
				const match = cells.some( ( text ) => text.includes( term ) );

				row.style.display = match ? '' : 'none';
				anyMatch ||= match;
			}

			const notFound = tableBody.querySelector( '.smliser-not-found' );

			if ( anyMatch ) {
				notFound?.remove();
			} else if ( ! notFound ) {
				tableBody.insertAdjacentHTML( 'beforeend', '<tr class="smliser-not-found"><td colspan="7">' + smliserI18n.esc( smliserI18n.__( 'No results found' ) ) + '</td></tr>' );
			}
		} );
	}

	function initBulkSelect() {
		/** @type {HTMLInputElement|null} */
		const selectAll = document.querySelector( '#smliser-select-all' );

		if ( ! selectAll ) {
			return;
		}

		/** @type {HTMLInputElement[]} */
		const checkboxes = Array.from( document.querySelectorAll( '.smliser-license-checkbox, .smliser-checkbox' ) );
		let lastChecked  = null;

		/*
		 * Bulk controls follow the selection:
		 *   [data-smliser-needs-selection]  Hidden while no row is selected.
		 *   [data-smliser-selection-count]  Shows how many rows are selected.
		 */
		const syncSelection = () => {
			const count = checkboxes.filter( ( checkbox ) => checkbox.checked ).length;

			document.querySelectorAll( '[data-smliser-needs-selection]' ).forEach( ( element ) => {
				element.hidden = 0 === count;
			} );

			document.querySelectorAll( '[data-smliser-selection-count]' ).forEach( ( element ) => {
				element.textContent = String( count );
			} );
		};

		selectAll.addEventListener( 'change', () => {
			checkboxes.forEach( ( checkbox ) => {
				checkbox.checked = selectAll.checked;
			} );

			syncSelection();
		} );

		checkboxes.forEach( ( checkbox, index ) => {
			checkbox.addEventListener( 'click', ( e ) => {
				// Shift-click applies the clicked state to the whole range.
				if ( e.shiftKey && null !== lastChecked ) {
					const start = Math.min( index, lastChecked );
					const end   = Math.max( index, lastChecked );

					for ( let i = start; i <= end; i++ ) {
						checkboxes[ i ].checked = checkbox.checked;
					}
				}

				lastChecked       = index;
				selectAll.checked = checkboxes.every( ( cb ) => cb.checked );
				syncSelection();
			} );
		} );

		// The browser may restore checked boxes when the page is revisited.
		selectAll.checked = checkboxes.length > 0 && checkboxes.every( ( cb ) => cb.checked );
		syncSelection();
	}

	function initEntityDelete() {
		const deleteButtons = document.querySelectorAll( '.smliser-delete-entity' );

		if ( ! deleteButtons.length ) {
			return;
		}

		/**
		 * @param {HTMLTableElement|null} table
		 */
		const renderEmptyTableState = ( table ) => {
			if ( ! table ) {
				return;
			}

			const colCount = table.querySelector( 'thead tr' )?.cells.length || 1;

			table.querySelector( 'thead' )?.classList.add( 'smliser-hide' );
			table.tBodies[ 0 ].innerHTML = `
				<tr class="no-results">
					<td colspan="${ colCount }" class="smliser-app-overview_empty">
						${ smliserI18n.esc( smliserI18n.__( 'Nothing left to show here.' ) ) }
					</td>
				</tr>`;
		};

		deleteButtons.forEach( ( deleteBtn ) => {
			deleteBtn.addEventListener( 'click', async ( e ) => {
				e.preventDefault();

				const args = StringUtils.JSONparse( deleteBtn.dataset.args, null );

				if ( ! args ) {
					return;
				}

				deleteBtn.blur();
				deleteBtn.style.pointerEvents = 'none';

				try {
					const confirmed = await SmliserModal.confirm( smliserI18n.__( 'Are you sure to delete' ) );

					if ( ! confirmed ) {
						deleteBtn.focus();
						return;
					}

					const result = await smliserFetchJSON( smliserAjaxUrl( 'delete-account', args, { nonce: true } ), {
						method: 'DELETE',
						credentials: 'same-origin',
						headers: { 'X-HTTP-Method-Override': 'DELETE' },
					} );

					if ( ! result.success ) {
						throw new Error( result.data?.message ?? smliserI18n.__( 'Unable to delete' ) );
					}

					await SmliserModal.success( result.data?.message || smliserI18n.__( 'Deleted' ) );

					const tableRow = deleteBtn.closest( 'tr' );
					const table    = tableRow?.closest( 'table' );

					fadeOutAndRemove( tableRow, () => {
						if ( ! table?.tBodies[ 0 ]?.rows.length ) {
							renderEmptyTableState( table );
						}
					} );
				} catch ( error ) {
					await SmliserModal.error( error.message, error.statusText );
				} finally {
					deleteBtn.style.removeProperty( 'pointer-events' );
				}
			} );
		} );
	}

	/*
	|---------
	|Dashboard
	|---------
	*/

	function initDashboardCharts() {
		if ( ! document.querySelector( '.smliser-admin-dashboard-template.overview' ) ) {
			return;
		}

		Object.assign( Chart.defaults.font, {
			family: '\'Inter\', \'-apple-system\', \'BlinkMacSystemFont\', \'Segoe UI\', Roboto, sans-serif',
			size: 12,
		} );

		Chart.defaults.color                        = '#64748b'; // Slate 500.
		Chart.defaults.plugins.tooltip.padding      = 12;
		Chart.defaults.plugins.tooltip.borderRadius = 8;
		Chart.defaults.elements.bar.borderRadius    = 4;
		Chart.defaults.elements.line.borderWidth    = 3;
		Chart.defaults.elements.point.radius        = 0; // Hidden until hover.
		Chart.defaults.elements.point.hoverRadius   = 5;

		document.querySelectorAll( 'canvas[data-chart-json]' ).forEach( ( canvas ) => {
			const config = StringUtils.JSONparse( canvas.dataset.chartJson );

			if ( ! config ) {
				return;
			}

			// Smooth, filled area look for line charts.
			if ( 'line' === config.type ) {
				config.data.datasets.forEach( ( dataset ) => {
					dataset.tension = 0.4;
					dataset.fill    = true;
				} );
			}

			new Chart( canvas.getContext( '2d' ), config );
		} );
	}

	/*
	|------------
	|Monetization
	|------------
	*/

	function initMonetization() {
		const ui = document.querySelector( '.smliser-monetization-ui' );

		if ( ! ui ) {
			return;
		}

		/** @type {HTMLFormElement|null} */
		const tierForm = document.querySelector( '#tier-form' );
		const editor   = document.querySelector( '#smliser-tier-editor' );

		/** @type {SmliserModal|null} */
		let tierModal = null;

		/** @type {?{ setValue: Function, clear: Function }} */
		let datePicker = null;

		const highlightErrorField = ( form, fieldId, message ) => {
			const field = form?.querySelector( `#${ CSS.escape( fieldId ) }` );

			if ( ! field ) {
				return;
			}

			// Show the field first: it may sit in a closed way to pay.
			const offer = field.closest( '[data-offer]' );
			const box   = offer?.querySelector( '[data-offer-toggle]' );

			if ( box && ! box.checked ) {
				box.checked = true;
				syncOffer( offer );
			}

			flagInvalid( field, message );
			field.reportValidity();
			field.scrollIntoView( { block: 'center' } );
		};

		/*
		| Tier editor form state.
		*/

		const priceRows     = tierForm?.querySelector( '[data-price-rows]' );
		const priceTemplate = tierForm?.querySelector( 'template[data-price-row]' );
		let priceIndex      = 0;

		/**
		 * Add a price row.
		 *
		 * @param {string} currency
		 * @param {string} amount
		 */
		const addPriceRow = ( currency = '', amount = '' ) => {
			const row   = priceTemplate.content.firstElementChild.cloneNode( true );
			const index = priceIndex++;

			row.querySelectorAll( '[data-price]' ).forEach( ( input ) => {
				input.name = `prices[${ index }][${ input.dataset.price }]`;

				if ( 'currency' === input.dataset.price ) {
					input.value = currency;

					// Keep a saved currency the list does not have (older or exotic code).
					if ( currency && input.value !== currency ) {
						input.add( new Option( currency, currency ) );
						input.value = currency;
					}
				} else {
					input.value = amount;
				}
			} );

			row.querySelector( '[data-price="currency"]' ).id = `prices_${ index }`;
			priceRows.appendChild( row );

			return row;
		};

		/**
		 * Show a dependent field only when the box it depends on is ticked;
		 * hidden fields are disabled, so they are not posted.
		 *
		 * @param {ParentNode} scope
		 */
		const syncDependents = ( scope ) => {
			scope.querySelectorAll( '[data-depends-on]' ).forEach( ( wrapper ) => {
				const box   = scope.querySelector( `#${ CSS.escape( wrapper.dataset.dependsOn ) }` );
				const shown = ! box || box.checked;

				wrapper.hidden = ! shown;
				wrapper.querySelectorAll( 'input, select, textarea' ).forEach( ( field ) => {
					field.disabled = ! shown || !! field.closest( '[data-offer-fields][hidden]' );
				} );
			} );
		};

		/**
		 * Show a way to pay's fields only while it is ticked.
		 *
		 * @param {HTMLElement} offer
		 */
		const syncOffer = ( offer ) => {
			const box    = offer.querySelector( '[data-offer-toggle]' );
			const fields = offer.querySelector( '[data-offer-fields]' );

			if ( ! fields ) {
				return;
			}

			fields.hidden = ! box.checked;
			fields.querySelectorAll( 'input, select, textarea' ).forEach( ( field ) => {
				field.disabled = ! box.checked;
				field.required = box.checked && '1' === field.dataset.required;
			} );
			syncDependents( fields );
		};

		/**
		 * Free tiers: no prices, no recurring billing, and only remote stores
		 * besides the free claim.
		 */
		const syncPricing = () => {
			const free = 'free' === tierForm.querySelector( '[data-tier-pricing]:checked' )?.value;
			const paid = tierForm.querySelector( '[data-tier-paid]' );

			paid.hidden = free;
			paid.querySelectorAll( 'input' ).forEach( ( input ) => {
				input.disabled = free;
			} );

			tierForm.querySelector( '[data-free-note]' ).hidden = ! free;
			tierForm.querySelectorAll( '[data-offer][data-kind="onsite"]' ).forEach( ( offer ) => {
				offer.hidden = free;
			} );

			syncTerm();
		};

		/** Lifetime licenses have no length and never renew. */
		const syncTerm = () => {
			const lifetime  = 'lifetime' === tierForm.querySelector( '#term_unit' ).value;
			const recurring = tierForm.querySelector( '[data-tier-recurring]' );

			tierForm.querySelector( '[data-term-length]' ).hidden = lifetime;
			recurring.hidden = lifetime;
			recurring.querySelectorAll( 'input' ).forEach( ( input ) => {
				input.disabled = lifetime || 'free' === tierForm.querySelector( '[data-tier-pricing]:checked' )?.value;
			} );
		};

		/**
		 * Fill the editor with a tier's values, or a new tier's defaults.
		 *
		 * @param {Object|null} values TierEditor::form_values().
		 */
		const fillTierForm = ( values ) => {
			tierForm.reset();
			tierForm.querySelectorAll( '.smliser-invalid, [aria-invalid]' ).forEach( ( field ) => {
				field.classList.remove( 'smliser-invalid' );
				field.removeAttribute( 'aria-invalid' );
				field.setCustomValidity?.( '' );
			} );

			const v = values || {};

			tierForm.elements.tier_id.value     = v.id ? String( v.id ) : '';
			tierForm.elements.tier_name.value   = v.name || '';
			tierForm.elements.term_unit.value   = v.term_unit || tierForm.elements.term_unit.dataset.default;
			tierForm.elements.term_length.value = String( v.term_length || 1 );
			tierForm.elements.max_sites.value   = v.max_sites || '';

			// By name: the list input gives its entry box the id "features".
			const features = tierForm.querySelector( 'textarea[name="features"]' );

			features.value = v.features || '';
			features.dispatchEvent( new Event( 'change' ) );

			const startsAt = tierForm.elements.starts_at;

			startsAt.value = v.starts_at || '';

			if ( datePicker ) {
				v.starts_at ? datePicker.setValue( v.starts_at ) : datePicker.clear();
			}

			tierForm.querySelectorAll( '[data-tier-pricing]' ).forEach( ( radio ) => {
				radio.checked = radio.value === ( v.pricing || 'paid' );
			} );

			tierForm.querySelector( 'input[type="checkbox"][name="recurring"]' ).checked = !! v.recurring;

			priceRows.replaceChildren();
			priceIndex = 0;

			const prices = ( v.prices || [] ).filter( ( price ) => price.currency || price.amount );

			( prices.length ? prices : [ { currency: '', amount: '' } ] ).forEach( ( price ) => addPriceRow( price.currency, price.amount ) );

			const offers = v.offers || {};

			tierForm.querySelectorAll( '[data-offer]' ).forEach( ( offer ) => {
				const id    = offer.dataset.offer;
				const saved = Object.hasOwn( offers, id ) ? offers[ id ] : null;
				const box   = offer.querySelector( '[data-offer-toggle]' );

				box.checked = null !== saved && ! box.disabled;

				offer.querySelectorAll( '[data-offer-fields] [name]' ).forEach( ( field ) => {
					const key = field.name.match( /\[([^\]]+)\]$/ )?.[ 1 ];

					if ( ! key || 'hidden' === field.type ) {
						return;
					}

					const value = saved && Object.hasOwn( saved, key ) ? String( saved[ key ] ?? '' ) : ( field.dataset.default ?? '' );

					if ( 'checkbox' === field.type ) {
						field.checked = '' !== value && '0' !== value;
					} else {
						field.value = value;
					}
				} );

				syncOffer( offer );
			} );

			syncPricing();
		};

		const openTierEditor = ( tier ) => {
			if ( ! tierForm ) {
				return;
			}

			if ( ! tierModal ) {
				const saveBtn = el( 'button', {
					type: 'submit',
					className: 'smliser-btn smliser-btn-primary',
					innerHTML: '<i class="ti ti-device-floppy" aria-hidden="true"></i> ' + smliserI18n.esc( smliserI18n.__( 'Save tier' ) ),
				} );

				saveBtn.setAttribute( 'form', tierForm.id );
				editor.hidden = false;

				tierModal = new SmliserModal( {
					title: smliserI18n.__( 'Add pricing tier' ),
					body: editor,
					footer: saveBtn,
					width: '760px',
					customClass: 'smliser-tier-modal',
				} );

				if ( 'undefined' !== typeof CallismartDatePicker ) {
					datePicker = new CallismartDatePicker( tierForm.elements.starts_at );
				}
			}

			fillTierForm( tier?.form || null );
			tierModal.setTitle( tier
				? smliserI18n.sprintf( smliserI18n.__( 'Edit "%s"' ), tier.name )
				: smliserI18n.__( 'Add pricing tier' ) );
			tierModal.open();
		};

		if ( tierForm ) {
			tierForm.querySelector( '[data-add-price]' ).addEventListener( 'click', () => {
				addPriceRow().querySelector( 'input' ).focus();
			} );

			priceRows.addEventListener( 'click', ( e ) => {
				const remove = e.target.closest( '[data-remove-price]' );

				if ( ! remove ) {
					return;
				}

				remove.closest( '.smliser-tier-price-row' ).remove();

				if ( ! priceRows.children.length ) {
					addPriceRow();
				}
			} );

			tierForm.addEventListener( 'change', ( e ) => {
				if ( e.target.matches( '[data-offer-toggle]' ) ) {
					syncOffer( e.target.closest( '[data-offer]' ) );
				} else if ( e.target.matches( '[data-tier-pricing]' ) ) {
					syncPricing();
				} else if ( e.target.matches( '#term_unit' ) ) {
					syncTerm();
				} else if ( e.target.matches( 'input[type="checkbox"]' ) ) {
					syncDependents( tierForm );
				}
			} );

			tierForm.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();

				if ( ! tierForm.reportValidity() ) {
					return;
				}

				const payLoad = new FormData( tierForm );
				const saveBtn = tierModal?.query( 'footer', 'button[type="submit"]' );

				payLoad.set( 'security', smliser_var.csrf_token );

				if ( saveBtn ) {
					saveBtn.disabled = true;
				}

				try {
					const response = await smliserFetchJSON( smliserAjaxUrl( 'save-monetization' ), { method: 'POST', body: payLoad } );

					if ( response.success ) {
						SmliserToast.show( response.data?.message || smliserI18n.__( 'Saved' ), 3000 );

						const next = new URL( window.location.href );

						next.searchParams.delete( 'tier_id' );
						setTimeout( () => window.location.assign( next.toString() ), 800 );
						return;
					}

					const message = response.data?.message || smliserI18n.__( 'An unknown error occurred.' );

					if ( response.data?.field_id ) {
						highlightErrorField( tierForm, response.data.field_id, message );
					}

					SmliserToast.show( message, 6000 );
				} catch ( error ) {
					if ( error.field ) {
						highlightErrorField( tierForm, error.field, error.message );
					}

					SmliserToast.show( error.message || smliserI18n.__( 'An unexpected error occurred' ), 6000 );
				} finally {
					if ( saveBtn ) {
						saveBtn.disabled = false;
					}
				}
			} );
		}

		/*
		| Payment settings given once for the app (one dialog per provider).
		*/

		/** @type {Map<string, SmliserModal>} */
		const settingsModals = new Map();

		const openAppSettings = ( providerId ) => {
			const form = ui.querySelector( `form.smliser-monetization_settings-form[data-provider="${ CSS.escape( providerId ) }"]` );

			if ( ! form ) {
				return;
			}

			let modal = settingsModals.get( providerId );

			if ( ! modal ) {
				const panel   = form.closest( '.smliser-monetization_settings' );
				const saveBtn = el( 'button', {
					type: 'button',
					className: 'smliser-btn smliser-btn-primary',
					innerHTML: '<i class="ti ti-device-floppy" aria-hidden="true"></i> ' + smliserI18n.esc( smliserI18n.__( 'Save' ) ),
				} );

				form.hidden = false;
				form.classList.add( 'smliser-tier-form' );

				modal = new SmliserModal( {
					title: panel?.querySelector( 'h2' )?.textContent.trim() || smliserI18n.__( 'Payment settings' ),
					body: form,
					footer: saveBtn,
					width: '640px',
				} );

				form.addEventListener( 'change', () => syncDependents( form ) );
				form.addEventListener( 'submit', ( e ) => e.preventDefault() );

				saveBtn.addEventListener( 'click', async () => {
					if ( ! form.reportValidity() ) {
						return;
					}

					const payLoad = new FormData( form );

					payLoad.set( 'security', smliser_var.csrf_token );
					saveBtn.disabled = true;

					try {
						const response = await smliserFetchJSON( smliserAjaxUrl( 'save-monetization-app-settings' ), { method: 'POST', body: payLoad } );

						if ( response.success ) {
							SmliserToast.show( response.data?.message || smliserI18n.__( 'Saved' ), 3000 );
							setTimeout( () => window.location.reload(), 800 );
							return;
						}

						const message = response.data?.message || smliserI18n.__( 'An unknown error occurred.' );

						if ( response.data?.field_id ) {
							highlightErrorField( form, response.data.field_id, message );
						}

						SmliserToast.show( message, 6000 );
					} catch ( error ) {
						if ( error.field ) {
							highlightErrorField( form, error.field, error.message );
						}

						SmliserToast.show( error.message || smliserI18n.__( 'An unexpected error occurred' ), 6000 );
					} finally {
						saveBtn.disabled = false;
					}
				} );

				settingsModals.set( providerId, modal );
			}

			syncDependents( form );
			modal.open();
		};

		/*
		| Tier cards and the sale switch.
		*/

		const deleteTier = async ( card ) => {
			const tier = StringUtils.JSONparse( card?.dataset.json );

			if ( ! tier ) {
				return;
			}

			const confirmed = await SmliserModal.confirm( smliserI18n.sprintf( smliserI18n.__( 'Are you sure you want to delete tier "%s"?' ), tier.name ) );

			if ( ! confirmed ) {
				return;
			}

			const payLoad = new FormData();

			payLoad.set( 'security', smliser_var.csrf_token );
			payLoad.set( 'monetization_id', tier.monetization_id );
			payLoad.set( 'tier_id', tier.id );

			try {
				const response = await smliserFetchJSON( smliserAjaxUrl( 'pricing-tier' ), { method: 'DELETE', body: payLoad } );

				if ( ! response.success ) {
					SmliserToast.show( response.data?.message || smliserI18n.__( 'Delete failed' ), 6000 );
					return;
				}

				SmliserToast.show( response.data?.message || smliserI18n.__( 'Tier deleted' ), 4000 );

				// A tier that licenses were issued from is archived, not deleted.
				if ( response.data?.archived ) {
					setTimeout( () => window.location.reload(), 1500 );
					return;
				}

				fadeOutAndRemove( card, () => {
					if ( ! ui.querySelector( '.smliser-tier-card' ) ) {
						window.location.reload();
					}
				} );
			} catch ( error ) {
				SmliserToast.show( error.message || smliserI18n.__( 'Delete failed' ), 6000 );
			}
		};

		/**
		 * @param {HTMLInputElement} input - The sale switch.
		 */
		const toggleMonetization = async ( input ) => {
			const payLoad = new FormData();

			payLoad.set( 'security', smliser_var.csrf_token );
			payLoad.set( 'monetization_id', input.dataset.monetizationId );
			payLoad.set( 'enabled', input.checked ? '1' : '0' );

			try {
				const response = await smliserFetchJSON( smliserAjaxUrl( 'toggle-monetization-status' ), {
					method: 'POST',
					body: payLoad,
				} );

				if ( ! response.success ) {
					throw new Error( response.data?.message || smliserI18n.__( 'Update failed' ) );
				}

				SmliserToast.show( response.data?.message || smliserI18n.__( 'Monetization updated' ), 3000 );
			} catch ( error ) {
				SmliserToast.show( error.message || smliserI18n.__( 'An unexpected error occurred' ), 6000 );
				input.checked = ! input.checked;
			}
		};

		ui.addEventListener( 'click', ( e ) => {
			const command = e.target.closest( '[data-command]' );

			if ( command ) {
				e.preventDefault();

				if ( 'addTier' === command.dataset.command ) {
					openTierEditor( null );
				} else if ( 'editAppSettings' === command.dataset.command ) {
					openAppSettings( command.dataset.provider );
				}

				return;
			}

			const action = e.target.closest( '.smliser-tier-card [data-action]' );

			if ( ! action ) {
				return;
			}

			e.preventDefault();

			const card = action.closest( '.smliser-tier-card' );

			if ( 'editTier' === action.dataset.action ) {
				openTierEditor( StringUtils.JSONparse( card.dataset.json ) );
			} else if ( 'deleteTier' === action.dataset.action ) {
				deleteTier( card );
			}
		} );

		ui.addEventListener( 'change', ( e ) => {
			const input = e.target.closest( '.smliser_toggle-switch-input' );

			if ( 'toggleMonetization' === input?.dataset.action ) {
				toggleMonetization( input );
			}
		} );

		// ?tier_id= opens that tier.
		const editId = ui.dataset.editTier;

		if ( editId && '0' !== editId ) {
			const card = ui.querySelector( `.tier-row-${ CSS.escape( editId ) }` );

			if ( card ) {
				openTierEditor( StringUtils.JSONparse( card.dataset.json ) );
			}
		}
	}

	/*
	|------------------
	|Broadcast Messages
	|------------------
	*/

	/**
	 * Initialize the broadcast message editor with no theme flash.
	 */
	function initBroadcastEditor() {
		const selector = '#message-body';
		const targetEl = document.querySelector( selector );

		if ( ! targetEl ) {
			return;
		}

		const isDark = 'dark' === docEl.dataset.theme;

		let container = targetEl.closest( '.tox-tinymce-wrapper' );

		if ( ! container ) {
			container = el( 'div', { className: 'tox-tinymce-wrapper' } );
			targetEl.before( container );
			container.append( targetEl );
		}

		container.style.opacity       = '0';
		container.style.pointerEvents = 'none';

		if ( tinymce.get( 'message-body' ) ) {
			tinymce.remove( selector );
		}

		tinymce.init( {
			selector,
			skin: isDark ? 'oxide-dark' : 'oxide',
			content_css: isDark ? 'dark' : 'default',
			branding: false,
			license_key: 'gpl',
			menubar: 'file insert table',
			plugins: 'lists link image media table code preview fullscreen autosave searchreplace visualblocks insertdatetime emoticons',
			toolbar: 'add_media_button | styles | alignleft aligncenter alignjustify alignright bullist numlist outdent indent | forecolor backcolor | code fullscreen preview | undo redo',
			height: 600,
			relative_urls: false,
			remove_script_host: false,
			promotion: false,
			valid_children: '+div[div|span],+span[span|div]',
			font_formats: 'Inter=Inter, sans-serif; Arial=Arial, Helvetica, sans-serif; Verdana=Verdana, Geneva, sans-serif; Tahoma=Tahoma, Geneva, sans-serif; Trebuchet MS=Trebuchet MS, Helvetica, sans-serif; Times New Roman=Times New Roman, Times, serif; Georgia=Georgia, serif; Palatino Linotype=Palatino Linotype, Palatino, serif; Courier New=Courier New, Courier, monospace',
			toolbar_mode: 'sliding',
			content_style: `
				body {
					font-family: "Inter", sans-serif;
					font-size: 16px;
					background-color: ${ isDark ? '#1b1e27' : '#ffffff' };
					color: ${ isDark ? '#e6e8ee' : '#1f2430' };
				}
			`,
			setup( editor ) {
				editor.on( 'init', () => {
					requestAnimationFrame( () => {
						container.style.opacity       = '1';
						container.style.pointerEvents = 'all';
					} );
				} );
			},
		} );
	}

	function initBulkMessageForm() {
		/** @type {HTMLFormElement|null} */
		const form = document.querySelector( 'form.smliser-compose-message-container' );

		if ( ! form ) {
			return;
		}

		const appSelect = form.querySelector( '#smliser-app-select' );

		if ( appSelect ) {
			smliserSelect2AppSelect( appSelect );
		}

		initBroadcastEditor();

		// Re-init the editor when the theme toggles.
		new MutationObserver( initBroadcastEditor ).observe( docEl, {
			attributes: true,
			attributeFilter: [ 'data-theme' ],
		} );

		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();

			const editor = tinymce.get( 'message-body' );

			editor?.save();

			const subject     = form.querySelector( '#subject' );
			const messageBody = form.querySelector( '#message-body' );

			if ( ! subject.value.trim() ) {
				flagInvalid( subject, smliserI18n.__( 'Message subject is required.' ) );
			}

			if ( ! messageBody.value.trim() ) {
				editor?.notificationManager.open( {
					text: smliserI18n.__( 'Message body cannot be empty.' ),
					type: 'error',
					timeout: 5000,
				} );

				return;
			}

			if ( ! form.reportValidity() ) {
				return;
			}

			const payLoad   = new FormData( form );
			const submitBtn = form.querySelector( 'button[type="submit"]' );
			const spinner   = showSpinner( submitBtn );

			payLoad.set( 'security', smliser_var.csrf_token );

			if ( submitBtn ) {
				submitBtn.disabled = true;
			}

			try {
				const response = await smliserFetchJSON( smliserAjaxUrl( form.dataset.slug ), {
					method: 'POST',
					body: payLoad,
					credentials: 'same-origin',
				} );

				if ( ! response.success ) {
					throw new Error( response.data?.message || smliserI18n.__( 'An unknown error occurred.' ) );
				}

				await SmliserModal.success( response.data?.message || smliserI18n.__( 'Message saved successfully' ) );

				if ( response.data?.redirect_url ) {
					window.location.href = new URL( response.data.redirect_url ).href;
				}
			} catch ( error ) {
				await SmliserModal.error( error.message );
			} finally {
				if ( submitBtn ) {
					submitBtn.disabled = false;
				}

				removeSpinner( spinner );
			}
		} );
	}

	/*
	|--------------
	|Access Control
	|--------------
	*/

	function initRoleBuilder() {
		const roleBuilderEl = document.querySelector( '#smliser-role-builder' );

		if ( ! roleBuilderEl ) {
			return;
		}

		const existingRoles = StringUtils.JSONparse( roleBuilderEl.getAttribute( 'data-roles' ), null );
		const allowedRoles  = StringUtils.JSONparse( roleBuilderEl.getAttribute( 'data-allowed-roles' ), null );
		let data            = smliser_var.default_roles;

		// data-allowed-roles: only these roles are offered, e.g. those a member can hold inside an organization.
		if ( Array.isArray( allowedRoles ) && data?.roles ) {
			data = {
				...data,
				roles: Object.fromEntries( Object.entries( data.roles ).filter( ( [ slug ] ) => allowedRoles.includes( slug ) ) ),
			};
		}

		window.SmliserRoleBuilder = new RoleBuilder( roleBuilderEl, data, existingRoles );
	}

	/**
	 * Show a newly generated API key, then send the user to the edit screen on close.
	 *
	 * @param {Object} apiKey - `api_keys` from the save response.
	 * @param {URL} redirectUrl
	 */
	function showApiKeyModal( apiKey, redirectUrl ) {
		const delivery = buildSecretDelivery( {
			warning: smliserI18n.__( 'Save this key now. For security, it will not be shown to you again.' ),
			label: smliserI18n.__( 'Identifier: ' ),
			identifier: apiKey.identifier,
			secret: apiKey.api_key,
			info: smliserI18n.sprintf( smliserI18n.__( 'For: %s' ), apiKey.display_name ),
			downloadLabel: smliserI18n.__( 'Download Key' ),
		} );

		delivery.downloadBtn.addEventListener( 'click', () => {
			const content = [
				`${ smliser_var.app_name } - API Key Export`,
				'------------------------------------',
				`Display Name : ${ apiKey.display_name }`,
				`Identifier   : ${ apiKey.identifier }`,
				`Description  : ${ apiKey.description || 'N/A' }`,
				`Created At   : ${ new Date().toLocaleString() }`,
				'------------------------------------',
				'SECRET API KEY (Keep this safe):',
				apiKey.api_key,
				'------------------------------------',
				'Note: This key provides access to your service account. Do not share it.',
			].join( '\r\n' );

			smliserSaveBlob( new Blob( [ content ], { type: 'text/plain' } ), `${ apiKey.identifier }_key.txt` );
		} );

		const modal = new SmliserModal( {
			title: smliserI18n.__( 'API Key Generated' ),
			body: delivery.body,
			footer: delivery.footer,
		} );

		modal.open().then( () => delivery.downloadBtn.focus() );
		modal.on( 'afterClose', () => {
			window.location.href = redirectUrl.href;
		} );
	}

	/**
	 * Route the user after a successful access control form save.
	 *
	 * @param {Object} responseBody - The HTTP response body.
	 */
	function processAfterEntitySave( responseBody ) {
		const data        = responseBody.data ?? {};
		const section     = queryParam.get( 'section' );
		const redirectUrl = new URL( window.location.href );

		redirectUrl.searchParams.set( 'section', 'edit' );
		redirectUrl.searchParams.set( 'id', data.entity_id ?? 0 );

		if ( 'add-new' === section ) {
			if ( [ 'user', 'organization', 'owner' ].includes( data.entity ) ) {
				window.location.href = redirectUrl.href;
				return;
			}

			if ( 'service_account' === data.entity ) {
				if ( data.api_keys?.api_key ) {
					showApiKeyModal( data.api_keys, redirectUrl );
				} else {
					console.warn( 'Unable to get API key Data' );
				}

				return;
			}
		}

		if ( 'organization' === data.entity && 'add-new-member' === section ) {
			redirectUrl.searchParams.set( 'id', queryParam.get( 'org_id' ) );
			redirectUrl.searchParams.delete( 'org_id' );
			window.location.href = redirectUrl.href;
			return;
		}

		if ( 'edit' === section ) {
			window.location.reload();
		}
	}

	/**
	 * Regenerate or revoke a service account's API key
	 * (`.smliser-sa-key-action` buttons with data-id and data-key-action).
	 */
	function initServiceAccountKeyActions() {
		const buttons = document.querySelectorAll( '.smliser-sa-key-action' );

		buttons.forEach( ( button ) => {
			button.addEventListener( 'click', async () => {
				const action = button.dataset.keyAction;
				const name   = button.dataset.name || '';
				const revoke = 'revoke' === action;

				const confirmed = await SmliserModal.confirm( {
					title: revoke ? smliserI18n.__( 'Revoke API key' ) : smliserI18n.__( 'Generate a new API key' ),
					message: smliserI18n.esc( smliserI18n.sprintf(
						revoke
							? smliserI18n.__( 'Apps that use the key of "%s" will no longer be able to sign in. You can generate a new key later.' )
							: smliserI18n.__( 'The current key of "%s" stops working at once. The new key is shown only once.' ),
						name
					) ),
					confirmText: revoke ? smliserI18n.__( 'Revoke key' ) : smliserI18n.__( 'Generate key' ),
					danger: true,
				} );

				if ( ! confirmed ) {
					button.focus();
					return;
				}

				const payload = new FormData();
				payload.set( 'id', button.dataset.id );
				payload.set( 'key_action', action );
				payload.set( 'security', smliser_var.csrf_token );

				button.disabled = true;

				try {
					const response = await smliserFetchJSON( smliserAjaxUrl( 'service-account-key' ).href, {
						method: 'POST',
						body: payload,
						credentials: 'same-origin',
					} );

					if ( ! response.success ) {
						throw new Error( response.data?.message ?? smliserI18n.__( 'Request failed.' ) );
					}

					if ( response.data?.api_keys?.api_key ) {
						showApiKeyModal( response.data.api_keys, new URL( window.location.href ) );
						return;
					}

					await SmliserModal.success( response.data?.message ?? smliserI18n.__( 'Saved' ) );
					window.location.reload();
				} catch ( error ) {
					await SmliserModal.error( error.message, error.statusText );
				} finally {
					button.disabled = false;
				}
			} );
		} );
	}

	function initAccessControlForm() {
		/** @type {HTMLFormElement|null} */
		const form = document.querySelector( '.smliser-access-control-form' );

		if ( ! form ) {
			return;
		}

		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();

			const payLoad = new FormData( form );

			if ( window.SmliserRoleBuilder ) {
				const { roleSlug, roleLabel, capabilities } = window.SmliserRoleBuilder.getValue();

				payLoad.set( 'role_slug', roleSlug ?? '' );
				payLoad.set( 'role_label', roleLabel );
				capabilities.forEach( ( cap ) => payLoad.append( 'capabilities[]', cap ) );
			}

			payLoad.set( 'security', smliser_var.csrf_token );

			const spinner = showSpinner( '.smliser-spinner', true );

			try {
				const response = await smliserFetchJSON( smliserAjaxUrl( form.dataset.slug ).href, {
					method: 'POST',
					body: payLoad,
					credentials: 'same-origin',
				} );

				const message = response?.data?.message;

				if ( ! response.success ) {
					throw new Error( message ?? smliserI18n.__( 'Request failed.' ) );
				}

				await SmliserModal.success( message ?? smliserI18n.__( 'Request was successful, but no response message.' ) );
				processAfterEntitySave( response );
			} catch ( error ) {
				await SmliserModal.error( error.message );
			} finally {
				removeSpinner( spinner );
			}
		} );

		initOrganizationMembers();
	}

	function initOrganizationMembers() {
		const container = document.querySelector( '.smliser-organization-members-list' );

		if ( ! container ) {
			return;
		}

		container.addEventListener( 'click', async ( e ) => {
			const addBtn    = e.target.closest( '.smliser-add-member-to-org-btn' );
			const editBtn   = e.target.closest( '.edit-member' );
			const deleteBtn = e.target.closest( '.delete-member' );
			const clicked   = addBtn ?? editBtn ?? deleteBtn;

			if ( ! clicked ) {
				return;
			}

			e.preventDefault();
			clicked.disabled = true;

			const orgId = queryParam.get( 'id' );

			if ( deleteBtn ) {
				const confirmed = await SmliserModal.confirm( {
					confirmText: smliserI18n.__( 'Yes' ),
					cancelText: smliserI18n.__( 'No' ),
					message: smliserI18n.__( 'Are you sure you want to remove the selected member from this organization?' ),
					title: smliserI18n.__( 'Confirm Member Removal' ),
				} );

				if ( ! confirmed ) {
					clicked.disabled = false;
					return;
				}

				const url = smliserAjaxUrl( 'delete-organization-member', {
					organization_id: orgId,
					member_id: deleteBtn.dataset.memberId,
				}, { nonce: true } );

				const spinner = showSpinner( '.smliser-spinner', true );

				try {
					const response = await smliserFetchJSON( url.href, { method: 'DELETE' } );
					const message  = response?.data?.message;

					if ( ! response?.success ) {
						throw new Error( message ?? smliserI18n.__( 'Unable to remove member' ) );
					}

					fadeOutAndRemove( clicked.closest( 'li.smliser-org-member' ) );
					SmliserToast.show( message, 5000 );
				} catch ( error ) {
					clicked.disabled = false;
					SmliserToast.show( error.message, 10000 );
				} finally {
					removeSpinner( spinner );
				}

				return;
			}

			const params = new URLSearchParams( queryParam );

			params.set( 'org_id', orgId );

			if ( editBtn ) {
				params.set( 'section', 'edit-member' );
				params.set( 'id', editBtn.dataset.memberId );
			} else {
				params.set( 'section', 'add-new-member' );
			}

			showSpinner( '.smliser-spinner', true );

			const url = new URL( window.location.href );

			url.search           = params.toString();
			window.location.href = url.href;
		} );
	}

	/*
	|---------------
	|Email Templates
	|---------------
	*/

	function initEmailTemplateFilters() {
		if ( ! document.querySelector( '#smliser-email-templates-table' ) ) {
			return;
		}

		const buttons = document.querySelectorAll( '.smliser-filter-btn' );
		const rows    = document.querySelectorAll( '#smliser-email-templates-table tbody tr' );

		buttons.forEach( ( btn ) => {
			btn.addEventListener( 'click', () => {
				const { group } = btn.dataset;

				buttons.forEach( ( b ) => b.classList.toggle( 'smliser-filter-btn--active', b === btn ) );
				rows.forEach( ( row ) => {
					row.style.display = 'all' === group || row.dataset.group === group ? '' : 'none';
				} );
			} );
		} );
	}

	function initEmailTemplateToggles() {
		document.querySelectorAll( '.smliser-template-toggle' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', async () => {
				const payLoad = new FormData();

				payLoad.set( 'security', smliser_var.csrf_token );
				payLoad.set( 'template_key', btn.dataset.key );

				btn.disabled = true;

				try {
					const response = await smliserFetchJSON( smliserAjaxUrl( 'options-form/email-template-status-toggle' ), {
						method: 'POST',
						credentials: 'same-origin',
						body: payLoad,
					} );

					if ( ! response.success ) {
						return;
					}

					await SmliserModal.success( response.data?.message || smliserI18n.__( 'Success' ) );

					// The template's new state: the button offers the opposite, the badge says it.
					const enabled = Boolean( response.data?.is_enabled );
					const status  = btn.closest( 'tr' )?.querySelector( '[data-template-status]' );

					btn.dataset.enabled = enabled ? '1' : '0';
					btn.classList.toggle( 'smliser-btn-danger', enabled );
					btn.querySelector( 'i.ti' )?.classList.replace( ...( enabled ? [ 'ti-eye', 'ti-eye-off' ] : [ 'ti-eye-off', 'ti-eye' ] ) );
					btn.querySelector( 'span' ).textContent = enabled ? smliserI18n.__( 'Disable' ) : smliserI18n.__( 'Enable' );
					btn.title                               = enabled ? smliserI18n.__( 'Disable this template' ) : smliserI18n.__( 'Enable this template' );

					if ( status ) {
						status.textContent = enabled ? smliserI18n.__( 'Enabled' ) : smliserI18n.__( 'Disabled' );
						status.classList.toggle( 'smliser-pill--success', enabled );
						status.classList.toggle( 'smliser-pill--neutral', ! enabled );
					}
				} catch ( error ) {
					SmliserModal.error( error.message, smliserI18n.__( 'Error Occurred' ) );
				} finally {
					btn.disabled = false;
				}
			} );
		} );
	}

	/*
	|--------------
	|Cache Adapters
	|--------------
	*/

	/**
	 * Run a cache adapter request with a loading state on the button.
	 *
	 * @param {HTMLButtonElement} btn
	 * @param {string} route
	 * @param {FormData} payLoad
	 * @param {string} fallbackMessage
	 * @return {Promise<Object>} The response body.
	 */
	async function runCacheAdapterRequest( btn, route, payLoad, fallbackMessage ) {
		const originalHtml = btn.innerHTML;

		btn.innerHTML = '<i class="ti ti-loader rotate"></i>';
		btn.disabled  = true;
		payLoad.set( 'security', smliser_var.csrf_token );

		try {
			const response = await smliserFetchJSON( smliserAjaxUrl( route ), {
				method: 'POST',
				credentials: 'same-origin',
				body: payLoad,
			} );

			if ( ! response.success ) {
				throw new Error( response.data?.message || fallbackMessage );
			}

			return response;
		} finally {
			btn.innerHTML = originalHtml;
			btn.disabled  = false;
		}
	}

	function initCacheAdapterButtons() {
		const testBtn  = document.querySelector( '.test-cache-btn' );
		const resetBtn = document.querySelector( '.reset-cache-btn' );

		testBtn?.addEventListener( 'click', async ( e ) => {
			e.preventDefault();

			const form = testBtn.closest( 'form' );

			if ( ! form ) {
				return;
			}

			/** @type {NodeListOf<HTMLInputElement>} */
			const requiredFields = form.querySelectorAll( 'input[required]' );
			let hasError         = false;

			requiredFields.forEach( ( input ) => {
				if ( ! input.value.trim() ) {
					flagInvalid( input, smliserI18n.sprintf( smliserI18n.__( '%s is required.' ), input.getAttribute( 'field_name' ) ) );
					hasError = true;
				}
			} );

			if ( hasError ) {
				form.reportValidity();
				return;
			}

			try {
				const result = await runCacheAdapterRequest( testBtn, 'options-form/cache-test-adapter', new FormData( form ), smliserI18n.__( 'Something went wrong!' ) );

				await SmliserModal.success( result.data?.message || smliserI18n.__( 'Test passed' ) );
			} catch ( error ) {
				await SmliserModal.error( error.message, 'Test Failed' );
			}
		} );

		resetBtn?.addEventListener( 'click', async ( e ) => {
			e.preventDefault();

			const confirmed = await SmliserModal.confirm( smliserI18n.__( 'Are you sure you want to reset the cache adapter to default settings?' ) );

			if ( ! confirmed ) {
				return;
			}

			const payLoad = new FormData();

			payLoad.set( 'adapter_id', queryParam.get( 'adapter' ) ?? '' );

			try {
				const result = await runCacheAdapterRequest( resetBtn, 'options-form/cache-reset-adapter', payLoad, smliserI18n.__( 'Something went wrong!' ) );

				await SmliserModal.success( result.data?.message || smliserI18n.__( 'Reset successful' ) );
				window.location.reload();
			} catch ( error ) {
				await SmliserModal.error( error.message, 'Reset Failed' );
			}
		} );
	}

	/*
	|------
	|Queues
	|------
	*/

	/**
	 * Open a detail modal for a queues table action.
	 *
	 * @param {HTMLElement} trigger - Element carrying `data-title` and `data-content`.
	 */
	function openQueueDetails( trigger ) {
		const modal = new SmliserModal( {
			title: trigger.dataset.title || smliserI18n.__( 'Detail' ),
			// Content is raw text, not HTML.
			body: el( 'pre', { className: 'smliser-detail-modal-content', textContent: trigger.dataset.content || '' } ),
			width: '640px',
			customClass: 'smliser-detail-modal',
		} );

		modal.on( 'afterClose', () => modal.destroy() );
		modal.open();
	}

	function initQueueDetails() {
		document.querySelectorAll( '.smliser-view-detail' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', () => openQueueDetails( btn ) );
		} );
	}

	/*
	|-----------
	|Diagnostics
	|-----------
	*/

	function initDiagnostics() {
		const grid = document.getElementById( 'smliser-diagnostics-grid' );

		if ( ! grid ) {
			return;
		}

		const BREAKPOINTS = [
			{ maxWidth: 640, columns: 1 },
			{ maxWidth: 1100, columns: 2 },
			{ maxWidth: Infinity, columns: 3 },
		];

		const columnCountForViewport = () => BREAKPOINTS.find( ( bp ) => window.innerWidth <= bp.maxWidth ).columns;

		/**
		 * Greedy shortest-column-first placement: measure each panel, then place it
		 * into whichever column is currently shortest. Runs only on load and on
		 * breakpoint changes, never on toggle.
		 *
		 * @param {HTMLDetailsElement[]} panels
		 * @param {number} columnCount
		 */
		const distribute = ( panels, columnCount ) => {
			// Measure before moving anything; moving nodes changes layout mid-measurement.
			const heights = panels.map( ( panel ) => panel.getBoundingClientRect().height );
			const single  = 1 === panels.length;

			// A lone panel gets one column, so there are no empty tracks beside it.
			const count   = single ? 1 : columnCount;
			const columns = Array.from( { length: count }, () => el( 'div', { className: 'smliser-diagnostics-column' } ) );
			const totals  = new Array( count ).fill( 0 );

			panels.forEach( ( panel, index ) => {
				const shortest = totals.indexOf( Math.min( ...totals ) );

				columns[ shortest ].append( panel ); // Moves the node; state and listeners stay intact.
				totals[ shortest ] += heights[ index ];
			} );

			const wrapper = el( 'div', { className: 'smliser-diagnostics-columns' }, ...columns );

			wrapper.classList.toggle( 'smliser-diagnostics-columns--single', single );

			grid.replaceChildren( wrapper );
			grid.classList.add( 'smliser-diagnostics-grid--columns' );
		};

		let currentColumnCount = null;

		const apply = () => {
			const count = columnCountForViewport();

			// Never reshuffle within the same breakpoint.
			if ( count === currentColumnCount ) {
				return;
			}

			currentColumnCount = count;

			/** @type {HTMLDetailsElement[]} */
			const panels = Array.from( grid.querySelectorAll( '.smliser-diagnostics-panel' ) );

			if ( ! panels.length ) {
				return;
			}

			// Flatten back into the grid so heights are measured in single-column flow.
			grid.replaceChildren( ...panels );
			distribute( panels, count );
		};

		const restoreState = () => {
			grid.querySelectorAll( '.smliser-diagnostics-panel[id]' ).forEach( ( panel ) => {
				const stored = storage.get( panel.id );

				if ( null !== stored ) {
					panel.open = '1' === stored;
				}
			} );
		};

		apply();
		restoreState();

		let resizeTimer = null;

		window.addEventListener( 'resize', () => {
			clearTimeout( resizeTimer );
			resizeTimer = setTimeout( apply, 200 );
		} );

		// `toggle` doesn't bubble, so listen in the capture phase.
		grid.addEventListener( 'toggle', ( e ) => {
			const panel = e.target;

			if ( panel.matches?.( '.smliser-diagnostics-panel' ) && panel.id ) {
				storage.set( panel.id, panel.open ? '1' : '0' );
			}
		}, true );
	}

	/*
	|----
	|Boot
	|----
	*/

	const initializers = [
		initAutoSelect2,
		initLicenseAppSelect,
		initDatePickers,
		initHelpTooltips,
		initEntitySearches,
		initPasswordGenerator,
		initPasswordFields,
		initStickyNav,
		initOptionForms,
		initEmailProviderSelect,
		initLicenseDelete,
		initDownloadTokenModal,
		initLicenseKeyContainers,
		initTableSearch,
		initLegacyTooltips,
		initUpgradeButton,
		initAppStatusActions,
		initBulkSelect,
		initDashboardCharts,
		initMonetization,
		initBulkMessageForm,
		initCopyElements,
		initLicenseDomains,
		initRoleBuilder,
		initAccessControlForm,
		initServiceAccountKeyActions,
		initAvatarUploads,
		initSiteImageFields,
		initDatetimeFormatFields,
		initEntityDelete,
		initLicenseForm,
		initEmailTemplateFilters,
		initEmailTemplateToggles,
		initCacheAdapterButtons,
		initQueueDetails,
		initDiagnostics,
	];

	/**
	 * Run every initializer. One failing feature doesn't stop the rest.
	 */
	function boot() {
		for ( const init of initializers ) {
			try {
				init();
			} catch ( error ) {
				console.error( `[smliser] ${ init.name } failed:`, error );
			}
		}
	}

	document.addEventListener( 'click', smliserActionBtns );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot, { once: true } );
	} else {
		boot();
	}
} )();