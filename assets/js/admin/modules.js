/**
 * Modules pages (Themes, Extensions, Marketplace): module card actions.
 *
 * Every module is drawn as a module card ([data-module-card], with
 * data-module-kind and data-slug). Its buttons [data-module-action] post to
 * admin/json/<kind>s/<action> with the card's slug. Page buttons
 * [data-module-page-action] and forms [data-module-form] post to the same
 * endpoints, for the page's kind (#smliser-modules[data-module-kind]).
 *
 * After an action the page reloads, so the server-rendered cards stay the
 * single source of what is shown. "check" is the exception: it writes what
 * the marketplace has into each card's status line.
 *
 * The Marketplace page ([data-marketplace]) is the other exception: its
 * server-rendered part is a shell. This script reads the modules from
 * admin/json/<kind>s/marketplace and draws them as cards (buildCard()
 * mirrors card.php), for the search term, the page and the section (the
 * kind of module), without reloading the page. An action on one of its
 * cards (Install, Update) refreshes the list in place. The listing holds
 * what a card shows only, a page at a time. Its Preview button opens the
 * module in a SmliserModal at once, then reads the module's description and
 * screenshots from admin/json/<kind>s/preview (kept in a Map, so opening it
 * again needs no request) and shows them in tabs, with a link to its
 * marketplace page.
 *
 * Paid modules: Install and Update ask for the module's license key and
 * service ID (in a SmliserModal) and post them as license_key and
 * service_id; the server exchanges them at the marketplace for a
 * short-lived download token. A button marked data-paid asks before
 * posting; any other install or update the server answers with code
 * "license_required" asks then, and tries again.
 *
 * "Check for updates" also lists the installed modules that were not
 * installed from the marketplace but that it publishes (same kind, same
 * slug): their cards get an update-from-marketplace button.
 */
( function () {
	'use strict';

	const TIMEOUT_MS = 180000;
	const SPINNER    = 'ti ti-loader-2 smliser-health-spin';

	document.addEventListener( 'DOMContentLoaded', () => {
		const root = document.getElementById( 'smliser-modules' );

		if ( ! root ) {
			return;
		}

		// Delegated: the Marketplace page adds its cards after the page loads.
		root.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-module-card] [data-module-action]' );

			if ( ! button || ! root.contains( button ) ) {
				return;
			}

			const card = button.closest( '[data-module-card]' );

			if ( 'manage' === button.dataset.moduleAction ) {
				openManage( root, card );
				return;
			}

			if ( 'preview' === button.dataset.moduleAction ) {
				const module = previews.get( card );

				if ( module ) {
					openPreview( module );
				}

				return;
			}

			run( root, button, card.dataset.moduleKind, button.dataset.moduleAction, { slug: card.dataset.slug } );
		} );

		root.querySelectorAll( '[data-module-page-action]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => run( root, button, root.dataset.moduleKind, button.dataset.modulePageAction, {} ) );
		} );

		root.querySelectorAll( '[data-module-form]' ).forEach( ( form ) => {
			form.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				submitForm( root, form );
			} );
		} );

		if ( root.hasAttribute( 'data-marketplace' ) ) {
			initMarketplace( root );
		}
	} );

	/**
	 * Run an action, after its button's confirmation.
	 *
	 * @param {HTMLElement}           root
	 * @param {HTMLButtonElement}     button
	 * @param {string}                kind   Module kind, e.g. "theme".
	 * @param {string}                action Endpoint action, e.g. "activate".
	 * @param {Object<string,string>} fields Fields to post.
	 * @return {Promise<void>}
	 */
	async function run( root, button, kind, action, fields ) {
		if ( button.dataset.confirm && ! await SmliserModal.confirm( { message: button.dataset.confirm, danger: '1' === button.dataset.danger } ) ) {
			return;
		}

		const licensed = 'install' === action || 'update' === action;
		const moduleCard = button.closest( '[data-module-card]' ) || button.moduleCard || null;
		let license    = null;

		if ( licensed && '1' === button.dataset.paid && '1' !== moduleCard?.dataset.savedCredentials ) {
			license = await askLicense( moduleCard, '', null );

			if ( null === license ) {
				return;
			}
		}

		const restore = setBusy( root, button );

		try {
			let response;

			for ( ;; ) {
				const body = new FormData();

				Object.entries( fields ).forEach( ( [ key, value ] ) => body.append( key, value ) );

				if ( null !== license ) {
					body.append( 'license_key', license.licenseKey );
					body.append( 'service_id', license.serviceId );
					if ( license.remember ) {
						body.append( 'remember_license', '1' );
					}
				}

				try {
					response = await post( kind, action, body );
					break;
				} catch ( error ) {
					if ( ! licensed || 'license_required' !== error?.code ) {
						throw error;
					}

					// Paid: ask for the license (again, with the reason), or stop.
					license = await askLicense( moduleCard, error.message || '', license );

					if ( null === license ) {
						restore();
						return;
					}
				}
			}

			if ( 'check' === action ) {
				restore();
				showUpdates( root, response?.data?.updates || {} );
				SmliserToast.show( response?.data?.message || smliserI18n.__( 'Done.' ), { type: 'success', duration: 10000 } );
				return;
			}

			done( response, restore );
		} catch ( error ) {
			restore();
			SmliserToast.show( error?.message || smliserI18n.__( 'The request failed.' ), { type: 'error' } );
		}
	}

	/**
	 * Ask for a paid module's license: its key and service ID.
	 *
	 * @param {?HTMLElement} card     The module's card.
	 * @param {string}       reason   Why it is asked again (the server's message); empty the first time.
	 * @param {?{licenseKey: string, serviceId: string, remember?: boolean}} previous Values to fill in again.
	 * @return {Promise<?{licenseKey: string, serviceId: string, remember: boolean}>} Null when cancelled.
	 */
	function askLicense( card, reason, previous ) {
		return new Promise( ( resolve ) => {
			const name = card?.querySelector( '.smliser-module-card-title' )?.textContent || card?.dataset.slug || '';
			const body = document.createElement( 'form' );
			body.className  = 'smliser-dialog-content smliser-prompt-content smliser-module-license-form';
			body.noValidate = true;

			if ( reason ) {
				const error = document.createElement( 'p' );
				error.className   = 'smliser-prompt-error';
				error.textContent = reason;
				error.setAttribute( 'role', 'alert' );
				body.append( error );
			}

			const message = document.createElement( 'p' );
			message.className   = 'smliser-dialog-message';
			message.textContent = smliserI18n.sprintf(
				/* translators: %s: module name */
				smliserI18n.__( '%s is a paid module. Enter the license key and service ID you received with your purchase.' ),
				name
			);
			body.append( message );

			const field = ( id, label, value ) => {
				const wrap  = document.createElement( 'label' );
				const text  = document.createElement( 'span' );
				const input = document.createElement( 'input' );

				wrap.className    = 'smliser-module-license-field';
				text.textContent  = label;
				input.className   = 'smliser-prompt-input';
				input.name        = id;
				input.value       = value || '';
				input.required    = true;
				input.autocomplete = 'off';
				input.spellcheck  = false;
				wrap.append( text, input );
				body.append( wrap );

				return input;
			};

			const keyInput     = field( 'license_key', smliserI18n.__( 'License key' ), previous?.licenseKey );
			const serviceInput = field( 'service_id', smliserI18n.__( 'Service ID' ), previous?.serviceId );
			const rememberWrap = document.createElement( 'label' );
			const rememberInput = document.createElement( 'input' );
			const rememberText = document.createElement( 'span' );

			rememberWrap.className = 'smliser-module-license-remember';
			rememberInput.type = 'checkbox';
			rememberInput.checked = Boolean( previous?.remember );
			rememberText.textContent = smliserI18n.__( 'Save these credentials securely for future updates' );
			rememberWrap.append( rememberInput, rememberText );
			body.append( rememberWrap );
			const missing      = document.createElement( 'p' );
			missing.className     = 'smliser-prompt-error';
			missing.style.display = 'none';
			body.append( missing );

			const footer  = document.createElement( 'div' );
			const cancel  = document.createElement( 'button' );
			const confirm = document.createElement( 'button' );
			footer.className    = 'smliser-dialog-buttons';
			cancel.type         = 'button';
			cancel.className    = 'smliser-btn smliser-btn-secondary';
			cancel.textContent  = smliserI18n.__( 'Cancel' );
			confirm.type        = 'button';
			confirm.className   = 'smliser-btn smliser-btn-primary';
			confirm.textContent = smliserI18n.__( 'Continue' );
			footer.append( cancel, confirm );

			const modal = new SmliserModal( {
				title: smliserI18n.__( 'License required' ),
				body,
				footer,
				width: '500px',
				customClass: 'smliser-dialog smliser-prompt-dialog',
				closeOnBackdropClick: false,
				closeOnEscape: true,
			} );

			let settled = false;
			const finish = async ( value ) => {
				settled = true;
				await modal.destroy();
				resolve( value );
			};

			const submit = () => {
				const licenseKey = keyInput.value.trim();
				const serviceId  = serviceInput.value.trim();

				if ( ! licenseKey || ! serviceId ) {
					missing.textContent   = smliserI18n.__( 'Enter both the license key and the service ID.' );
					missing.style.display = 'block';
					( licenseKey ? serviceInput : keyInput ).focus();
					return;
				}

				finish( { licenseKey, serviceId, remember: rememberInput.checked } );
			};

			body.addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				submit();
			} );
			[ keyInput, serviceInput ].forEach( ( input ) => input.addEventListener( 'keydown', ( event ) => {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					submit();
				}
			} ) );
			confirm.addEventListener( 'click', submit );
			cancel.addEventListener( 'click', () => finish( null ) );
			modal.on( 'afterClose', () => {
				if ( ! settled ) {
					resolve( null );
				}
			} );
			modal.open().then( () => setTimeout( () => ( keyInput.value ? serviceInput : keyInput ).focus(), 100 ) );
		} );
	}

	/**
	 * Submit a module form (e.g. the theme package upload).
	 *
	 * @param {HTMLElement}     root
	 * @param {HTMLFormElement} form
	 * @return {Promise<void>}
	 */
	async function submitForm( root, form ) {
		const body = new FormData( form );

		if ( body.get( 'trust_unsigned' ) ) {
			const ok = await SmliserModal.confirm( {
				title: smliserI18n.__( 'Trust an unsigned package' ),
				message: smliserI18n.__( 'The package will be installed even if its signature is missing or invalid. Continue only for a package you built or received directly.' ),
				confirmText: smliserI18n.__( 'Install anyway' ),
				danger: true,
			} );

			if ( ! ok ) {
				return;
			}
		}

		const restore = setBusy( root, form.querySelector( '[type="submit"]' ) );

		try {
			done( await post( root.dataset.moduleKind, form.dataset.moduleForm, body ), restore );
		} catch ( error ) {
			restore();
			SmliserToast.show( error?.message || smliserI18n.__( 'The module could not be installed.' ), { type: 'error', duration: 15000 } );
		}
	}

	/**
	 * What to do once an action succeeded, besides showing its outcome: the
	 * Marketplace page sets it to refresh its list in place. Without it the
	 * page reloads.
	 *
	 * @type {?Function}
	 */
	let afterAction = null;

	/**
	 * Show the outcome of an action, then reload the page (or refresh the Marketplace list).
	 *
	 * @param {Object}   response
	 * @param {Function} restore  Restores the buttons the action disabled.
	 * @return {void}
	 */
	function done( response, restore ) {
		( response?.data?.warnings || [] ).forEach( ( warning ) => SmliserToast.show( warning, { type: 'warning', duration: 10000 } ) );
		SmliserToast.show( response?.data?.message || smliserI18n.__( 'Done.' ), { type: 'success', duration: 10000 } );

		if ( afterAction ) {
			restore();
			afterAction();
			return;
		}

		setTimeout( () => window.location.reload(), 1500 );
	}

	/**
	 * Write the marketplace's answer into each card's status line.
	 *
	 * A module not installed from the marketplace (marketplace: false) that it
	 * publishes in a newer version gets an install button, which installs the
	 * marketplace's package over it. Paid modules' buttons ask for a license key.
	 *
	 * @param {HTMLElement} root
	 * @param {Object<string, {installed: ?string, latest: ?string, update: boolean, error: ?string, marketplace: boolean, paid: boolean}>} updates
	 * @return {void}
	 */
	function showUpdates( root, updates ) {
		Object.entries( updates ).forEach( ( [ slug, result ] ) => {
			const card   = root.querySelector( `[data-module-card][data-slug="${ CSS.escape( slug ) }"]` );
			const status = card?.querySelector( '[data-module-status]' );

			if ( ! status ) {
				return;
			}

			card.dataset.modulePaid = result.paid ? '1' : '0';
			card.dataset.marketplaceUpdate = result.update ? '1' : '0';

			card.querySelectorAll( '[data-module-action="update"]' ).forEach( ( button ) => {
				button.dataset.paid = result.paid ? '1' : '';
			} );

			if ( false === result.marketplace ) {
				showMarketplaceInstall( card, status, result );
				return;
			}

			status.hidden       = false;
			status.dataset.tone = result.error ? 'danger' : ( result.update ? 'info' : 'active' );
			status.textContent  = result.error
				? smliserI18n.sprintf( smliserI18n.__( 'Could not check: %s' ), result.error )
				: ( result.update ? smliserI18n.sprintf( smliserI18n.__( 'Version %s is available.' ), result.latest ) : smliserI18n.__( 'Up to date.' ) );
		} );
	}

	/**
	 * Offer the marketplace's package for a module installed another way.
	 *
	 * @param {HTMLElement} card
	 * @param {HTMLElement} status
	 * @param {{installed: ?string, latest: ?string, update: boolean, paid: boolean}} result
	 * @return {void}
	 */
	function showMarketplaceInstall( card, status, result ) {
		status.hidden       = false;
		status.dataset.tone = result.update ? 'info' : 'active';
		status.textContent  = result.update
			? smliserI18n.sprintf( smliserI18n.__( 'Installed manually; the marketplace publishes version %s.' ), result.latest )
			: smliserI18n.__( 'Installed manually; the marketplace publishes this version.' );

		card.dataset.marketplaceUpdate = result.update ? '1' : '0';
	}

	/*
	|---------
	| REQUEST
	|---------
	*/

	/**
	 * POST to admin/json/<kind>s/<action>. smliserFetchJSON() adds the CSRF
	 * header and throws { message, code, status } on failure.
	 *
	 * @param {string}       kind
	 * @param {string}       action
	 * @param {FormData}     body
	 * @param {?AbortSignal} signal  Aborts the request when it aborts (a newer request replaced it).
	 * @return {Promise<Object>}
	 */
	async function post( kind, action, body, signal = null ) {
		const controller = new AbortController();
		const timer      = setTimeout( () => controller.abort(), TIMEOUT_MS );

		signal?.addEventListener( 'abort', () => controller.abort(), { once: true } );
		const url        = new URL( smliser_var.ajaxURL, window.location.href );

		url.pathname = `${ url.pathname.replace( /\/+$/, '' ) }/${ kind }s/${ action }`;

		try {
			return await smliserFetchJSON( url, {
				method: 'POST',
				body,
				credentials: 'same-origin',
				signal: controller.signal,
			} );
		} finally {
			clearTimeout( timer );
		}
	}

	/*
	|-------------
	| MARKETPLACE
	|-------------
	*/

	/**
	 * Draw the Marketplace page from the update server's listing.
	 *
	 * State is the section (themes, extensions), the search term and the page
	 * number, kept in the address (?section=, ?search=, ?paged=) so a reload,
	 * the back button and a shared link show the same list.
	 *
	 * @param {HTMLElement} root #smliser-modules[data-marketplace]
	 * @return {void}
	 */
	function initMarketplace( root ) {
		const kinds   = JSON.parse( root.dataset.kinds || '{}' );
		const form    = root.querySelector( '[data-marketplace-search]' );
		const input   = form.querySelector( 'input[name="search"]' );
		const results = root.querySelector( '[data-marketplace-results]' );
		const tabs    = [ ...root.querySelectorAll( '.smliser-quick-actions [data-section]' ) ];
		const state   = {
			section: root.dataset.section,
			search: input.value.trim(),
			paged: parseInt( root.dataset.paged, 10 ) || 1,
		};

		let controller = null;

		/**
		 * Show the state in the tabs and the search form.
		 *
		 * @return {void}
		 */
		const show = () => {
			const kind = kinds[ state.section ];

			root.dataset.section    = state.section;
			root.dataset.moduleKind = kind;
			input.value             = state.search;
			input.placeholder       = smliserI18n.__( 'Search by name, slug or author' );
			form.querySelector( 'input[name="section"]' ).value = state.section;

			tabs.forEach( ( tab ) => tab.classList.toggle( 'active', tab.dataset.section === state.section ) );
		};

		/**
		 * Put the state in the address.
		 *
		 * @param {boolean} replace Replace the current entry instead of adding one.
		 * @return {void}
		 */
		const sync = ( replace = false ) => {
			const tab = tabs.find( ( node ) => node.dataset.section === state.section );
			const url = new URL( tab ? tab.href : window.location.href, window.location.href );

			url.search = '';

			if ( tab ) {
				new URL( tab.href, window.location.href ).searchParams.forEach( ( value, key ) => url.searchParams.set( key, value ) );
			}

			if ( state.search ) {
				url.searchParams.set( 'search', state.search );
			}

			if ( state.paged > 1 ) {
				url.searchParams.set( 'paged', String( state.paged ) );
			}

			window.history[ replace ? 'replaceState' : 'pushState' ]( { ...state }, '', url );
		};

		/**
		 * Read the listing for the state and draw it. A newer call cancels an older one.
		 *
		 * @return {Promise<void>}
		 */
		const load = async () => {
			const kind = kinds[ state.section ];

			controller?.abort();

			const current = new AbortController();

			controller = current;

			show();
			results.replaceChildren( messageNode( `${ SPINNER }`, smliserI18n.__( 'Loading the marketplace…' ) ) );

			const body = new FormData();

			body.append( 'search', state.search );
			body.append( 'paged', String( state.paged ) );

			try {
				const response = await post( kind, 'marketplace', body, current.signal );

				if ( current.signal.aborted ) {
					return;
				}

				renderListing( results, kind, state, response?.data?.modules || [], response?.data?.pagination || null, ( paged ) => {
					state.paged = paged;
					sync();
					load();
				} );
			} catch ( error ) {
				if ( current.signal.aborted ) {
					return;
				}

				results.replaceChildren( messageNode( 'ti ti-cloud-off', smliserI18n.sprintf( smliserI18n.__( 'The marketplace could not be read: %s' ), error?.message || smliserI18n.__( 'the request failed.' ) ) ) );
			}
		};

		tabs.forEach( ( tab ) => {
			tab.addEventListener( 'click', ( event ) => {
				event.preventDefault();

				if ( tab.dataset.section === state.section ) {
					return;
				}

				state.section = tab.dataset.section;
				state.search  = '';
				state.paged   = 1;
				sync();
				load();
			} );
		} );

		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();

			state.search = input.value.trim();
			state.paged  = 1;
			sync();
			load();
		} );

		window.addEventListener( 'popstate', ( event ) => {
			if ( ! event.state?.section ) {
				return;
			}

			Object.assign( state, event.state );
			load();
		} );

		// After Install or Update: read the list again, in place.
		afterAction = load;

		sync( true );
		load();
	}

	/**
	 * Draw a listing: its cards and pagination, or why there are none.
	 *
	 * @param {HTMLElement} results    [data-marketplace-results]
	 * @param {string}      kind       "theme" or "extension".
	 * @param {Object}      state      {section, search, paged}
	 * @param {Object[]}    modules    {slug, name, version, summary, author, icon, homepage, installed, update}
	 * @param {?Object}     pagination {total, page, limit, total_pages}
	 * @param {Function}    goTo       Called with the page number a pagination button asks for.
	 * @return {void}
	 */
	function renderListing( results, kind, state, modules, pagination, goTo ) {
		if ( 0 === modules.length ) {
			results.replaceChildren( messageNode(
				'ti ti-mood-empty',
				emptyMessage( kind, state.search )
			) );
			return;
		}

		const grid = el( 'div', 'smliser-module-grid' );

		modules.forEach( ( module ) => grid.append( buildCard( marketplaceCard( kind, module ) ) ) );

		const nodes = [ grid ];

		if ( pagination && pagination.total_pages > 1 ) {
			const pager = el( 'nav', 'smliser-modules-pagination' );

			pager.setAttribute( 'aria-label', smliserI18n.__( 'Pages' ) );

			if ( pagination.page > 1 ) {
				pager.append( pageButton( 'ti ti-chevron-left', smliserI18n.__( 'Previous' ), pagination.page - 1, goTo, true ) );
			}

			pager.append( el( 'span', '', smliserI18n.sprintf( smliserI18n.__( 'Page %1$s of %2$s' ), pagination.page, pagination.total_pages ) ) );

			if ( pagination.page < pagination.total_pages ) {
				pager.append( pageButton( 'ti ti-chevron-right', smliserI18n.__( 'Next' ), pagination.page + 1, goTo, false ) );
			}

			nodes.push( pager );
		}

		results.replaceChildren( ...nodes );
	}

	/**
	 * A marketplace module as card data (the shape of ModulesPage::card()).
	 *
	 * @param {string} kind   "theme" or "extension".
	 * @param {Object} module {slug, name, version, summary, author, icon, homepage, installed, update}
	 * @return {Object}
	 */
	function marketplaceCard( kind, module ) {
		const badges  = [ [ 'theme' === kind ? smliserI18n.__( 'Theme' ) : smliserI18n.__( 'Extension' ), 'muted' ] ];
		const actions = [];
		const paid    = true === module.paid;

		if ( paid ) {
			badges.push( [ smliserI18n.__( 'Paid' ), 'warning' ] );
		}

		if ( null === module.installed ) {
			actions.push( { action: 'install', label: smliserI18n.__( 'Install' ), icon: 'ti ti-download', confirm: '', danger: false, paid } );
		} else if ( module.update ) {
			badges.push( [ smliserI18n.sprintf( smliserI18n.__( 'Installed %s' ), module.installed ), 'info' ] );
			actions.push( {
				action: 'install',
				label: smliserI18n.sprintf( smliserI18n.__( 'Update to %s' ), module.version ),
				icon: 'ti ti-download',
				// SmliserModal.confirm() shows its message as markup: escape what the marketplace sent.
				confirm: smliserI18n.sprintf( smliserI18n.__( 'Update %1$s from %2$s to %3$s? Its files are replaced.' ), escapeHtml( module.name ), escapeHtml( module.installed ), escapeHtml( module.version ) ),
				danger: false,
				paid,
			} );
		} else {
			badges.push( [ smliserI18n.__( 'Installed' ), 'active' ] );
		}

		actions.push( { action: 'preview', label: smliserI18n.__( 'Preview' ), icon: 'ti ti-eye', confirm: '', danger: false, paid: false } );

		return {
			slug: module.slug,
			name: module.name,
			kind,
			version: module.version,
			description: module.summary,
			image: safeUrl( module.icon ),
			badges,
			meta: module.author ? [ [ 'ti ti-user', module.author ] ] : [],
			actions,
			links: [],
			highlight: false,
			preview: { ...module, kind },
		};
	}

	/**
	 * Draw a module card. Mirrors templates/admin/contents/modules/card.php:
	 * change one, change the other.
	 *
	 * Everything the update server sent is set as text or as an attribute of an
	 * element made here, never as markup.
	 *
	 * @param {Object} card See ModulesPage::card().
	 * @return {HTMLElement}
	 */
	function buildCard( card ) {
		const article = el( 'article', 'smliser-module-card' + ( card.highlight ? ' is-highlighted' : '' ) );

		article.setAttribute( 'data-module-card', '' );
		article.dataset.moduleKind = card.kind;
		article.dataset.slug       = card.slug;

		const media = el( 'div', 'smliser-module-card-media' );

		if ( card.image ) {
			const image = document.createElement( 'img' );

			image.src     = card.image;
			image.alt     = '';
			image.loading = 'lazy';
			media.append( image );
		} else {
			const initial = el( 'span', 'smliser-module-card-initial', ( Array.from( card.name )[ 0 ] || '' ).toUpperCase() );

			initial.setAttribute( 'aria-hidden', 'true' );
			media.append( initial );
		}

		const body   = el( 'div', 'smliser-module-card-body' );
		const header = el( 'header', 'smliser-module-card-header' );

		header.append( el( 'h3', 'smliser-module-card-title', card.name ) );

		if ( card.version ) {
			header.append( el( 'code', 'smliser-module-card-version', card.version ) );
		}

		body.append( header, el( 'code', 'smliser-module-card-slug', card.slug ) );

		if ( card.badges.length ) {
			const badges = el( 'ul', 'smliser-module-card-badges' );

			card.badges.forEach( ( [ label, tone ] ) => badges.append( el( 'li', `smliser-module-badge smliser-module-badge--${ tone }`, label ) ) );
			body.append( badges );
		}

		if ( card.description ) {
			body.append( el( 'p', 'smliser-module-card-description', card.description ) );
		}

		if ( card.meta.length ) {
			const meta = el( 'ul', 'smliser-module-card-meta' );

			card.meta.forEach( ( [ icon, text ] ) => {
				const item = document.createElement( 'li' );

				item.append( el( 'i', icon ), ` ${ text }` );
				meta.append( item );
			} );
			body.append( meta );
		}

		const status = el( 'p', 'smliser-module-card-status' );

		status.setAttribute( 'data-module-status', '' );
		status.hidden = true;
		body.append( status );

		article.append( media, body );

		if ( card.actions.length || card.links.length ) {
			const footer = el( 'footer', 'smliser-module-card-actions' );

			card.actions.forEach( ( action ) => {
				const button = el( 'button', 'smliser-btn smliser-btn-sm' + actionClass( action ) );

				button.type = 'button';
				button.dataset.moduleAction = action.action;

				if ( action.confirm ) {
					button.dataset.confirm = action.confirm;
				}

				if ( action.danger ) {
					button.dataset.danger = '1';
				}

				if ( action.paid ) {
					button.dataset.paid = '1';
				}

				button.append( el( 'i', action.icon ), ` ${ action.label }` );
				footer.append( button );
			} );

			card.links.forEach( ( [ label, url ] ) => {
				const link = el( 'a', 'smliser-module-card-link' );

				link.href   = url;
				link.target = '_blank';
				link.rel    = 'noopener';
				link.append( `${ label } `, el( 'i', 'ti ti-external-link' ) );
				footer.append( link );
			} );

			article.append( footer );
		}

		if ( card.preview ) {
			previews.set( article, card.preview );
		}

		return article;
	}

	/**
	 * The marketplace module each Marketplace card previews: its listing
	 * entry (no description or screenshots, see loadDetails()).
	 *
	 * @type {WeakMap<HTMLElement, Object>}
	 */
	const previews = new WeakMap();

	/**
	 * Modules read for a preview (admin/json/<kind>s/preview), by
	 * "<kind>:<slug>", so opening one again needs no request. Holds the
	 * request while it runs; a failed one is forgotten, to be asked again.
	 *
	 * @type {Map<string, Promise<Object>>}
	 */
	const details = new Map();

	/**
	 * Open the installed-module manager with state, details and available actions.
	 *
	 * @param {HTMLElement} root
	 * @param {HTMLElement} card
	 * @return {void}
	 */
	function openManage( root, card ) {
		const kind = card.dataset.moduleKind;
		const slug = card.dataset.slug;
		const body = el( 'div', 'smliser-module-manage' );
		const summary = card.querySelector( '.smliser-module-card-description' )?.textContent || '';
		const meta = [ ...card.querySelectorAll( '.smliser-module-card-meta li' ) ].map( ( item ) => item.textContent.trim() );
		const badges = [ ...card.querySelectorAll( '.smliser-module-card-badges li' ) ].map( ( item ) => item.textContent.trim() );
		if ( summary ) {
			body.append( el( 'p', 'smliser-module-preview-summary', summary ) );
		}

		if ( meta.length || badges.length ) {
			const facts = el( 'ul', 'smliser-module-card-meta' );

			[ ...badges, ...meta ].forEach( ( value ) => facts.append( el( 'li', '', value ) ) );
			body.append( facts );
		}

		const actionsWrap = el( 'section', 'smliser-module-manage-section' );
		actionsWrap.append( el( 'h4', '', smliserI18n.__( 'Module actions' ) ) );
		const actions = JSON.parse( card.dataset.moduleActions || '[]' );

		if ( '1' === card.dataset.marketplaceUpdate && ! actions.some( ( action ) => 'update' === action.action ) ) {
			actions.unshift( {
				action: 'install',
				label: smliserI18n.__( 'Update from marketplace' ),
				icon: 'ti ti-download',
				confirm: smliserI18n.__( 'Replace this module with the latest version from the marketplace?' ),
				danger: false,
			} );
		}

		actions.forEach( ( action ) => {
			const button = el( 'button', `smliser-btn smliser-btn-sm${ actionClass( action ) }` );

			button.type = 'button';
			button.dataset.moduleAction = action.action;
			button.dataset.paid = card.dataset.modulePaid || '0';
			button.moduleCard = card;
			if ( action.confirm ) {
				button.dataset.confirm = escapeHtml( action.confirm );
			}
			if ( action.danger ) {
				button.dataset.danger = '1';
			}
			button.append( el( 'i', action.icon ), ` ${ action.label }` );
			button.addEventListener( 'click', () => run( root, button, kind, action.action, { slug } ) );
			actionsWrap.append( button );
		} );

		const autoLabel = document.createElement( 'label' );
		const autoInput = document.createElement( 'input' );
		autoInput.type = 'checkbox';
		autoInput.checked = '1' === card.dataset.autoUpdates;
		autoLabel.className = 'smliser-module-manage-toggle';
		autoLabel.append( autoInput, document.createTextNode( ` ${ smliserI18n.__( 'Automatically install updates' ) }` ) );
		autoInput.addEventListener( 'change', async () => {
			if ( autoInput.checked && '1' === card.dataset.modulePaid && '1' !== card.dataset.savedCredentials ) {
				autoInput.checked = false;
				showLicense( true );
				licenseNotice.textContent = smliserI18n.__( 'No credentials are saved for this module.' );
				key.focus();
				return;
			}

			autoInput.disabled = true;
			const form = new FormData();

			form.append( 'slug', slug );
			form.append( 'enabled', autoInput.checked ? '1' : '0' );
			try {
				const response = await post( kind, 'automatic-updates', form );

				card.dataset.autoUpdates = response?.data?.enabled ? '1' : '0';
				SmliserToast.show( response?.data?.message || smliserI18n.__( 'Done.' ), { type: 'success' } );
			} catch ( error ) {
				autoInput.checked = ! autoInput.checked;
				SmliserToast.show( error?.message || smliserI18n.__( 'The request failed.' ), { type: 'error' } );
			} finally {
				autoInput.disabled = false;
			}
		} );
		actionsWrap.append( autoLabel );
		body.append( actionsWrap );

		const licenseSection = el( 'section', 'smliser-module-manage-section' );
		const licenseTitle = el( 'h4', '', smliserI18n.__( 'License credentials' ) );
		licenseSection.append( licenseTitle );
		const licenseNotice = el( 'p', 'smliser-module-license-state' );
		licenseSection.append( licenseNotice );
		const licenseForm = document.createElement( 'form' );
		licenseForm.className = 'smliser-module-license-form';
		licenseForm.noValidate = true;
		const key = document.createElement( 'input' );
		key.type = 'password';
		key.name = 'license_key';
		key.autocomplete = 'new-password';
		key.placeholder = smliserI18n.__( 'License key' );
		key.setAttribute( 'aria-label', smliserI18n.__( 'License key' ) );
		const service = document.createElement( 'input' );
		service.type = 'text';
		service.name = 'service_id';
		service.autocomplete = 'off';
		service.placeholder = smliserI18n.__( 'Service ID' );
		service.setAttribute( 'aria-label', smliserI18n.__( 'Service ID' ) );
		const save = el( 'button', 'smliser-btn smliser-btn-sm smliser-btn-primary', smliserI18n.__( 'Save credentials' ) );
		save.type = 'submit';
		const remove = el( 'button', 'smliser-btn smliser-btn-sm smliser-btn-danger', smliserI18n.__( 'Delete saved credentials' ) );
		remove.type = 'button';
		licenseForm.append( key, service, save, remove );
		licenseSection.append( licenseForm );

		let hasCredentials = '1' === card.dataset.savedCredentials;
		const showLicense = ( isPaid ) => {
			licenseSection.hidden = ! isPaid;
			licenseNotice.textContent = hasCredentials
				? smliserI18n.__( 'Credentials are saved encrypted on this server.' )
				: smliserI18n.__( 'No credentials are saved for this module.' );
			remove.hidden = ! hasCredentials;
		};
		showLicense( '1' === card.dataset.modulePaid || '1' === card.dataset.savedCredentials );

		licenseForm.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			if ( ! key.value.trim() || ! service.value.trim() ) {
				SmliserToast.show( smliserI18n.__( 'Enter both the license key and the service ID.' ), { type: 'error' } );
				return;
			}
			const form = new FormData( licenseForm );
			form.append( 'slug', slug );
			save.disabled = true;
			try {
				await post( kind, 'license', form );
				hasCredentials = true;
				card.dataset.savedCredentials = '1';
				key.value = '';
				service.value = '';
				showLicense( true );
				SmliserToast.show( smliserI18n.__( 'License credentials saved securely.' ), { type: 'success' } );
			} catch ( error ) {
				SmliserToast.show( error?.message || smliserI18n.__( 'The request failed.' ), { type: 'error' } );
			} finally {
				save.disabled = false;
			}
		} );
		remove.addEventListener( 'click', async () => {
			const form = new FormData();
			form.append( 'slug', slug );
			form.append( 'operation', 'delete' );
			remove.disabled = true;
			try {
				await post( kind, 'license', form );
				hasCredentials = false;
				card.dataset.savedCredentials = '0';
				showLicense( true );
				SmliserToast.show( smliserI18n.__( 'Saved license credentials removed.' ), { type: 'success' } );
			} catch ( error ) {
				SmliserToast.show( error?.message || smliserI18n.__( 'The request failed.' ), { type: 'error' } );
			} finally {
				remove.disabled = false;
			}
		} );
		body.append( licenseSection );

		const footer = el( 'div', 'smliser-dialog-buttons' );
		const marketplace = el( 'button', 'smliser-btn smliser-btn-secondary', smliserI18n.__( 'View marketplace details' ) );
		const close = el( 'button', 'smliser-btn smliser-btn-secondary', smliserI18n.__( 'Close' ) );
		marketplace.type = close.type = 'button';
		footer.append( marketplace, close );

		const modal = new SmliserModal( {
			title: card.querySelector( '.smliser-module-card-title' )?.textContent || slug,
			body,
			footer,
			width: '760px',
			customClass: 'smliser-module-manage-modal',
		} );
		let destroyed = false;
		const destroy = () => {
			if ( ! destroyed ) {
				destroyed = true;
				return modal.destroy();
			}

			return Promise.resolve();
		};
		close.addEventListener( 'click', destroy );
		modal.on( 'afterClose', destroy );
		marketplace.addEventListener( 'click', async () => {
			marketplace.disabled = true;
			try {
				const module = await loadDetails( kind, slug );

				if ( ! destroyed ) {
					card.dataset.modulePaid = module.paid ? '1' : '0';
					await destroy();
					openPreview( { ...module, kind, slug } );
				}
			} catch ( error ) {
				SmliserToast.show( error?.message || smliserI18n.__( 'Marketplace details could not be read.' ), { type: 'error' } );
			} finally {
				marketplace.disabled = false;
			}
		} );
		modal.open();
	}

	/**
	 * A module's description and screenshots, from the cache or the server.
	 *
	 * @param {string} kind "theme" or "extension".
	 * @param {string} slug
	 * @return {Promise<Object>} {slug, name, ..., description, cover, screenshots: [{src, caption}]}
	 */
	function loadDetails( kind, slug ) {
		const key   = `${ kind }:${ slug }`;
		let request = details.get( key );

		if ( ! request ) {
			const body = new FormData();

			body.append( 'slug', slug );

			request = post( kind, 'preview', body ).then( ( response ) => {
				const module = response?.data?.module;

				if ( ! module || 'object' !== typeof module ) {
					throw new Error( smliserI18n.__( 'The server did not describe the module.' ) );
				}

				return module;
			} );

			request.catch( () => details.delete( key ) );
			details.set( key, request );
		}

		return request;
	}

	/**
	 * Show a marketplace module in a modal: what its card knows at once, then
	 * its Description and Screenshots tabs once loadDetails() has them; a
	 * link to its marketplace page (new tab) and Close in the footer.
	 *
	 * Everything the update server sent is set as text, or as the src or href
	 * of an element made here (http(s) only). The description is HTML the
	 * server sanitized; buildDescription() checks it again and rebuilds it
	 * node by node, never assigning it as markup.
	 *
	 * @param {Object} module The card's listing entry: {slug, name, kind, version, summary, author, icon, homepage, paid, installed}
	 * @return {void}
	 */
	function openPreview( module ) {
		const body = el( 'div', 'smliser-module-preview' );
		const head = el( 'div', 'smliser-module-preview-header' );
		const icon = safeUrl( module.icon );

		if ( icon ) {
			const image = document.createElement( 'img' );

			image.src       = icon;
			image.alt       = '';
			image.className = 'smliser-module-preview-icon';
			head.append( image );
		}

		const intro = el( 'div', 'smliser-module-preview-intro' );
		const facts = el( 'ul', 'smliser-module-card-meta' );

		intro.append( el( 'code', 'smliser-module-card-slug', module.slug ) );

		[
			[ 'ti ti-tag', module.version ? smliserI18n.sprintf( smliserI18n.__( 'Version %s' ), module.version ) : '' ],
			[ 'ti ti-user', module.author || '' ],
			[ module.paid ? 'ti ti-key' : 'ti ti-gift', module.paid ? smliserI18n.__( 'Paid: installing needs a license key.' ) : smliserI18n.__( 'Free' ) ],
			[ 'ti ti-circle-check', module.installed ? smliserI18n.sprintf( smliserI18n.__( 'Installed %s' ), module.installed ) : '' ],
		].forEach( ( [ iconClass, text ] ) => {
			if ( text ) {
				const item = document.createElement( 'li' );

				item.append( el( 'i', iconClass ), ` ${ text }` );
				facts.append( item );
			}
		} );

		intro.append( facts );
		head.append( intro );
		body.append( head );

		if ( module.summary ) {
			body.append( el( 'p', 'smliser-module-preview-summary', module.summary ) );
		}

		const content = el( 'div', 'smliser-module-preview-content' );

		content.setAttribute( 'aria-live', 'polite' );
		body.append( content );

		const footer   = el( 'div', 'smliser-dialog-buttons' );
		const homepage = safeUrl( module.homepage );
		const close    = el( 'button', 'smliser-btn smliser-btn-secondary', smliserI18n.__( 'Close' ) );

		close.type = 'button';

		if ( homepage ) {
			const link = el( 'a', 'smliser-btn smliser-btn-primary' );

			link.href   = homepage;
			link.target = '_blank';
			link.rel    = 'noopener noreferrer';
			link.append( `${ smliserI18n.__( 'View on the marketplace' ) } `, el( 'i', 'ti ti-external-link' ) );
			footer.append( link );
		}

		footer.append( close );

		const modal = new SmliserModal( {
			title: module.name || module.slug,
			body,
			footer,
			width: '760px',
			customClass: 'smliser-module-preview-modal',
		} );

		let destroyed = false;
		const destroy = () => {
			if ( ! destroyed ) {
				destroyed = true;
				modal.destroy();
			}
		};

		/**
		 * Read the module's details and draw them, or why they could not be read.
		 *
		 * @return {Promise<void>}
		 */
		const show = async () => {
			const loading = messageNode( SPINNER, smliserI18n.__( 'Loading the details…' ) );

			loading.classList.add( 'smliser-module-preview-state' );
			loading.setAttribute( 'role', 'status' );
			content.setAttribute( 'aria-busy', 'true' );
			content.replaceChildren( loading );

			try {
				const full = await loadDetails( module.kind, module.slug );

				if ( ! destroyed ) {
					content.replaceChildren( buildTabs( [
						{ key: 'description', label: smliserI18n.__( 'Description' ), icon: 'ti ti-file-description', panel: descriptionPanel( full ) },
						{ key: 'screenshots', label: smliserI18n.__( 'Screenshots' ), icon: 'ti ti-photo', count: full.screenshots?.length || 0, panel: screenshotsPanel( full ) },
					] ) );
				}
			} catch ( error ) {
				if ( destroyed ) {
					return;
				}

				const failure = el( 'div', 'smliser-module-preview-state smliser-module-preview-error' );
				const retry   = el( 'button', 'smliser-btn smliser-btn-sm' );

				failure.setAttribute( 'role', 'alert' );
				failure.append( el( 'p', '', smliserI18n.sprintf(
					/* translators: %s: why the request failed */
					smliserI18n.__( 'The details could not be read: %s' ),
					error?.message || smliserI18n.__( 'the request failed.' )
				) ) );
				retry.type = 'button';
				retry.append( el( 'i', 'ti ti-refresh' ), ` ${ smliserI18n.__( 'Try again' ) }` );
				retry.addEventListener( 'click', show );
				failure.append( retry );
				content.replaceChildren( failure );
			} finally {
				content.removeAttribute( 'aria-busy' );
			}
		};

		close.addEventListener( 'click', destroy );
		modal.on( 'afterClose', destroy );
		modal.open();
		show();
	}

	/**
	 * Tabs: a tablist and one tabpanel per tab, the first one shown. Arrow
	 * keys, Home and End move between the tabs (and show them).
	 *
	 * @param {{key: string, label: string, icon: string, count?: number, panel: HTMLElement}[]} tabs
	 * @return {HTMLElement}
	 */
	function buildTabs( tabs ) {
		const wrap    = el( 'div', 'smliser-module-preview-tabs' );
		const list    = el( 'div', 'smliser-module-preview-tablist' );
		const prefix  = `smliser-preview-${ ++tabsCount }`;
		const buttons = [];

		list.setAttribute( 'role', 'tablist' );
		list.setAttribute( 'aria-label', smliserI18n.__( 'Module details' ) );
		wrap.append( list );

		const select = ( index, focus ) => {
			buttons.forEach( ( button, i ) => {
				const selected = i === index;

				button.setAttribute( 'aria-selected', selected ? 'true' : 'false' );
				button.tabIndex        = selected ? 0 : -1;
				tabs[ i ].panel.hidden = ! selected;
			} );

			if ( focus ) {
				buttons[ index ].focus();
			}
		};

		tabs.forEach( ( tab, index ) => {
			const button = el( 'button', 'smliser-module-preview-tab' );

			button.type = 'button';
			button.id   = `${ prefix }-tab-${ tab.key }`;
			button.setAttribute( 'role', 'tab' );
			button.setAttribute( 'aria-controls', `${ prefix }-panel-${ tab.key }` );
			button.append( el( 'i', tab.icon ), ` ${ tab.label }` );

			if ( tab.count ) {
				button.append( el( 'span', 'smliser-module-preview-tab-count', String( tab.count ) ) );
			}

			button.addEventListener( 'click', () => select( index, false ) );
			button.addEventListener( 'keydown', ( event ) => {
				const last = tabs.length - 1;
				const next = {
					ArrowRight: index === last ? 0 : index + 1,
					ArrowLeft: 0 === index ? last : index - 1,
					Home: 0,
					End: last,
				}[ event.key ];

				if ( undefined !== next ) {
					event.preventDefault();
					select( next, true );
				}
			} );

			tab.panel.id = `${ prefix }-panel-${ tab.key }`;
			tab.panel.classList.add( 'smliser-module-preview-panel' );
			tab.panel.setAttribute( 'role', 'tabpanel' );
			tab.panel.setAttribute( 'aria-labelledby', button.id );
			tab.panel.tabIndex = 0;

			buttons.push( button );
			list.append( button );
			wrap.append( tab.panel );
		} );

		select( 0, false );

		return wrap;
	}

	/**
	 * Tab sets drawn so far, for unique ids.
	 *
	 * @type {number}
	 */
	let tabsCount = 0;

	/**
	 * The Description tab: the cover, then the description.
	 *
	 * @param {Object} module {cover, description}
	 * @return {HTMLElement}
	 */
	function descriptionPanel( module ) {
		const panel = el( 'div' );
		const cover = safeUrl( module.cover );

		if ( cover ) {
			const image = document.createElement( 'img' );

			image.src       = cover;
			image.alt       = '';
			image.loading   = 'lazy';
			image.className = 'smliser-module-preview-cover';
			panel.append( image );
		}

		const description = 'string' === typeof module.description ? buildDescription( module.description ) : null;

		if ( description && description.hasChildNodes() ) {
			panel.append( description );
		} else {
			panel.append( el( 'p', 'smliser-module-preview-empty', smliserI18n.__( 'The marketplace has no description of this module.' ) ) );
		}

		return panel;
	}

	/**
	 * The Screenshots tab: a gallery, each screenshot opening full size in a new tab.
	 *
	 * @param {Object} module {screenshots: [{src, caption}]}
	 * @return {HTMLElement}
	 */
	function screenshotsPanel( module ) {
		const panel = el( 'div' );
		const shots = ( Array.isArray( module.screenshots ) ? module.screenshots : [] )
			.map( ( shot ) => ( {
				src: safeUrl( 'string' === typeof shot ? shot : shot?.src ),
				caption: 'string' === typeof shot?.caption ? shot.caption : '',
			} ) )
			.filter( ( shot ) => shot.src );

		if ( 0 === shots.length ) {
			panel.append( el( 'p', 'smliser-module-preview-empty', smliserI18n.__( 'The marketplace has no screenshots of this module.' ) ) );
			return panel;
		}

		const gallery = el( 'ul', 'smliser-module-preview-gallery' );

		shots.forEach( ( shot ) => {
			const item   = document.createElement( 'li' );
			const figure = document.createElement( 'figure' );
			const link   = document.createElement( 'a' );
			const image  = document.createElement( 'img' );

			link.href     = shot.src;
			link.target   = '_blank';
			link.rel      = 'noopener noreferrer';
			image.src     = shot.src;
			image.alt     = shot.caption;
			image.loading = 'lazy';
			link.append( image );
			figure.append( link );

			if ( shot.caption ) {
				figure.append( el( 'figcaption', '', shot.caption ) );
			}

			item.append( figure );
			gallery.append( item );
		} );

		panel.append( gallery );

		return panel;
	}

	/**
	 * Elements a description keeps, with the attributes each keeps. Mirrors
	 * HtmlSanitizer::REMOTE_ELEMENTS, which the server already applied.
	 *
	 * @type {Object<string, string[]>}
	 */
	const DESCRIPTION_ELEMENTS = {
		p: [], br: [], hr: [], h1: [], h2: [], h3: [], h4: [], h5: [], h6: [],
		strong: [], b: [], em: [], i: [], u: [], s: [], del: [], ins: [], sub: [], sup: [], small: [], mark: [],
		abbr: [ 'title' ], code: [], pre: [], kbd: [], samp: [], blockquote: [],
		ul: [], ol: [ 'start' ], li: [], dl: [], dt: [], dd: [],
		a: [ 'href', 'title' ], img: [ 'src', 'alt', 'title', 'width', 'height' ],
		figure: [], figcaption: [], table: [], caption: [], thead: [], tbody: [], tfoot: [], tr: [],
		th: [ 'colspan', 'rowspan', 'scope' ], td: [ 'colspan', 'rowspan' ], details: [], summary: [],
	};

	/**
	 * Elements a description unwraps (keeps their children); any other goes with its contents.
	 *
	 * @type {Set<string>}
	 */
	const DESCRIPTION_UNWRAPPED = new Set( [ 'div', 'span', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'address', 'center', 'font', 'big', 'tt', 'cite', 'q', 'dfn', 'var', 'time', 'data', 'bdi', 'bdo', 'label', 'hgroup', 'search' ] );

	/**
	 * A module's description as nodes made here.
	 *
	 * The HTML is parsed in an inert document (DOMParser: nothing in it runs
	 * or loads), then copied over node by node: allowed elements with their
	 * allowed attributes only, links to http(s) and mailto only (opening in a
	 * new tab, rel="noopener noreferrer nofollow"), images from http(s) only.
	 *
	 * @param {string} html The description, sanitized by the server.
	 * @return {HTMLElement} div.smliser-module-preview-prose
	 */
	function buildDescription( html ) {
		const prose  = el( 'div', 'smliser-module-preview-prose' );
		const source = new DOMParser().parseFromString( html, 'text/html' ).body;

		const copy = ( from, to ) => {
			from.childNodes.forEach( ( node ) => {
				if ( Node.TEXT_NODE === node.nodeType ) {
					to.append( document.createTextNode( node.textContent ) );
					return;
				}

				if ( Node.ELEMENT_NODE !== node.nodeType ) {
					return;
				}

				const tag = node.tagName.toLowerCase();

				if ( DESCRIPTION_UNWRAPPED.has( tag ) ) {
					copy( node, to );
					return;
				}

				if ( ! Object.hasOwn( DESCRIPTION_ELEMENTS, tag ) ) {
					return;
				}

				if ( 'img' === tag && ! safeUrl( node.getAttribute( 'src' ) ) ) {
					return;
				}

				const element = document.createElement( tag );

				DESCRIPTION_ELEMENTS[ tag ].forEach( ( name ) => {
					const value = node.getAttribute( name );

					if ( null === value ) {
						return;
					}

					if ( 'href' === name ) {
						if ( safeUrl( value ) || /^mailto:/i.test( value ) ) {
							element.setAttribute( name, value );
						}
						return;
					}

					if ( 'src' === name ) {
						element.setAttribute( name, safeUrl( value ) );
						return;
					}

					element.setAttribute( name, value );
				} );

				if ( 'a' === tag ) {
					element.target = '_blank';
					element.rel    = 'noopener noreferrer nofollow';
				}

				if ( 'img' === tag ) {
					element.loading = 'lazy';
				}

				copy( node, element );
				to.append( element );
			} );
		};

		copy( source, prose );

		return prose;
	}

	/**
	 * Escape text for a message SmliserModal shows as markup.
	 *
	 * @param {*} value
	 * @return {string}
	 */
	function escapeHtml( value ) {
		const node = document.createElement( 'div' );

		node.textContent = String( value ?? '' );

		return node.innerHTML;
	}

	/**
	 * A pagination button.
	 *
	 * @param {string}   icon
	 * @param {string}   label
	 * @param {number}   paged  The page it goes to.
	 * @param {Function} goTo
	 * @param {boolean}  before Icon before the label.
	 * @return {HTMLButtonElement}
	 */
	function pageButton( icon, label, paged, goTo, before ) {
		const button = el( 'button', 'smliser-btn smliser-btn-sm' );

		button.type = 'button';
		button.append( ...( before ? [ el( 'i', icon ), ` ${ label }` ] : [ `${ label } `, el( 'i', icon ) ] ) );
		button.addEventListener( 'click', () => goTo( paged ) );

		return button;
	}

	/**
	 * What the marketplace list says when it has nothing to show.
	 *
	 * @param {string} kind   "theme" or "extension".
	 * @param {string} search The search term; empty for none.
	 * @return {string}
	 */
	function emptyMessage( kind, search ) {
		if ( '' === search ) {
			return 'theme' === kind
				? smliserI18n.__( 'The marketplace publishes no themes yet.' )
				: smliserI18n.__( 'The marketplace publishes no extensions yet.' );
		}

		return 'theme' === kind
			/* translators: %s: search term */
			? smliserI18n.sprintf( smliserI18n.__( 'No theme matches "%s".' ), search )
			/* translators: %s: search term */
			: smliserI18n.sprintf( smliserI18n.__( 'No extension matches "%s".' ), search );
	}

	/**
	 * The button class of a card action, as card.php gives it: the main
	 * action (activate, enable, install) is primary, removing is danger.
	 *
	 * @param {{action: string, danger: boolean}} action
	 * @return {string} Leading space included; empty for a plain button.
	 */
	function actionClass( action ) {
		if ( action.danger ) {
			return ' smliser-btn-danger';
		}

		return [ 'activate', 'enable', 'install' ].includes( action.action ) ? ' smliser-btn-primary' : '';
	}

	/**
	 * A message in the place of the list: loading, empty, or an error.
	 *
	 * @param {string} icon
	 * @param {string} text
	 * @return {HTMLElement}
	 */
	function messageNode( icon, text ) {
		const node = el( 'p', 'smliser-modules-empty' );

		node.append( el( 'i', icon ), ` ${ text }` );

		return node;
	}

	/**
	 * An element with a class and text.
	 *
	 * @param {string}  tag
	 * @param {string}  className
	 * @param {?string} text
	 * @return {HTMLElement}
	 */
	function el( tag, className = '', text = null ) {
		const node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( null !== text ) {
			node.textContent = text;
		}

		return node;
	}

	/**
	 * A URL the page may load or link to: http(s) only.
	 *
	 * @param {*} value
	 * @return {string} The URL; empty when it is not an http(s) URL.
	 */
	function safeUrl( value ) {
		return 'string' === typeof value && /^https?:\/\//i.test( value ) ? value : '';
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Disable every action while one runs, and show a spinner on its button.
	 *
	 * @param {HTMLElement}       root
	 * @param {HTMLButtonElement} button
	 * @return {Function} Restores the buttons.
	 */
	function setBusy( root, button ) {
		const buttons = [ ...root.querySelectorAll( 'button' ) ];
		const states  = buttons.map( ( node ) => node.disabled );
		const icon    = button?.querySelector( 'i' );
		const iconWas = icon?.className;

		buttons.forEach( ( node ) => {
			node.disabled = true;
		} );

		if ( icon ) {
			icon.className = SPINNER;
		}

		return () => {
			buttons.forEach( ( node, index ) => {
				node.disabled = states[ index ];
			} );

			if ( icon ) {
				icon.className = iconWas;
			}
		};
	}
}() );