/**
 * Dashboard Shell — Behaviour
 *
 * Handles: left menu expand/collapse (desktop), mobile menu toggle,
 * submenu expand/collapse, and theme toggling. No dependencies.
 */
( function () {
	'use strict';

	var MOBILE_BREAKPOINT     = 782;

	document.addEventListener( 'DOMContentLoaded', function () {
		var wrapper				= document.querySelector( '#dashboard-wrapper' );
		var menuToggle          = document.querySelector( '#dashboard-menu-toggle' );
		var mobileMenuToggle    = document.querySelector( '#dashboard-mobile-menu-toggle' );
		var overlay             = document.querySelector( '#dashboard-overlay' );
		var themeToggle         = document.querySelector( '#dashboard-theme-toggle' );
		var leftMenu            = document.querySelector( '#dashboard-left-menu' );
		var logoutLink			= document.querySelector( 'a.smliser-logout-link-btn' );

		if ( ! wrapper ) {
			return;
		}
		
		cleanUrlQuery( smliser_var.stripable_query_vars );
		initDismissibleNotices();
		restoreScrollPos();

		if ( menuToggle ) {
			syncCollapseToggle( wrapper, menuToggle );

			menuToggle.addEventListener( 'click', function () {
				toggleCollapsed( wrapper );
				syncCollapseToggle( wrapper, menuToggle );
			} );
		}

		/**
		 * Open or close the phone menu, keeping its button's state and
		 * label in step. Opening moves focus into the menu; closing with
		 * the keyboard brings it back to the button.
		 *
		 * @param {boolean} open
		 * @param {boolean} [returnFocus]
		 */
		function setMobileMenu( open, returnFocus ) {
			wrapper.classList.toggle( 'mobile-menu-open', open );

			if ( ! mobileMenuToggle ) {
				return;
			}

			mobileMenuToggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			mobileMenuToggle.setAttribute( 'aria-label', open ? smliserI18n.__( 'Close menu' ) : smliserI18n.__( 'Open menu' ) );

			if ( open && leftMenu ) {
				var target = leftMenu.querySelector( '[aria-current="page"]' ) || leftMenu.querySelector( 'a' );

				// After the menu becomes visible: hidden elements cannot take focus.
				window.requestAnimationFrame( function () {
					target && target.focus();
				} );
			} else if ( returnFocus ) {
				mobileMenuToggle.focus();
			}
		}

		if ( mobileMenuToggle ) {
			mobileMenuToggle.addEventListener( 'click', function () {
				setMobileMenu( ! wrapper.classList.contains( 'mobile-menu-open' ) );
			} );
		}

		if ( overlay ) {
			overlay.addEventListener( 'click', function () {
				setMobileMenu( false );
			} );
		}

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && wrapper.classList.contains( 'mobile-menu-open' ) ) {
				setMobileMenu( false, true );
			}
		} );

		if ( themeToggle ) {
			themeToggle.addEventListener( 'click', toggleTheme );
		}

		if ( leftMenu ) {
			leftMenu.addEventListener( 'click', function ( event ) {
				var toggle = event.target.closest( '[data-toggle="submenu"]' );

				if ( ! toggle ) {
					return;
				}

				var isCollapsed = wrapper.classList.contains( 'is-collapsed' ) && window.innerWidth > MOBILE_BREAKPOINT;

				// Collapsed to icons on desktop, submenus can't show: follow the link to the menu's page.
				if ( isCollapsed ) {
					return;
				}

				// A menu with submenus opens and closes them; its own page is the first submenu link.
				event.preventDefault();

				var item = toggle.closest( '.dashboard-menu-item' );
				var open = item.classList.toggle( 'is-open' );

				toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			} );

			// The submenu toggles are links: Space opens and closes them too, like a button.
			leftMenu.addEventListener( 'keydown', function ( event ) {
				var toggle = event.target.closest( '[data-toggle="submenu"]' );

				if ( toggle && ' ' === event.key ) {
					event.preventDefault();
					toggle.click();
				}
			} );
		}

		if ( logoutLink ) {
			logoutLink.addEventListener( 'click', async e => {
				e.preventDefault();

				if ( ! await SmliserModal.confirm( smliserI18n.__( 'Are you sure you want to logout?' ) ) ) {
					return;
				}

				const url 	= logoutLink.href;

				try {
					let response = await smliserFetchJSON( url, { method: 'POST', credentials: 'same-origin' } );
					if ( ! response.success ) {
						throw new Error( response.message ?? response.data.message ?? smliserI18n.__( 'Unknown error occurred.' ) );	
					}

					await SmliserModal.success( response.message );
					window.location.reload();
					
				} catch (error) {
					await SmliserModal.error( error.message );
				}
				
			})
		}

		window.addEventListener( 'resize', function () {
			if ( window.innerWidth > MOBILE_BREAKPOINT && wrapper.classList.contains( 'mobile-menu-open' ) ) {
				setMobileMenu( false );
			}
		} );
	} );

	/**
	 * Show on the collapse button whether the sidebar is expanded.
	 *
	 * @param {HTMLElement} wrapper The dashboard wrapper element.
	 * @param {HTMLElement} button  The collapse button.
	 */
	function syncCollapseToggle( wrapper, button ) {
		var collapsed = wrapper.classList.contains( 'is-collapsed' );

		button.setAttribute( 'aria-expanded', collapsed ? 'false' : 'true' );
		button.setAttribute( 'aria-label', collapsed ? smliserI18n.__( 'Expand menu' ) : smliserI18n.__( 'Collapse menu' ) );
	}

	/**
	 * Toggle the desktop collapsed (icon-only) sidebar state and persist it.
	 *
	 * @param {HTMLElement} wrapper The dashboard wrapper element.
	 */
	function toggleCollapsed( wrapper ) {
		var isCollapsed = wrapper.classList.toggle( 'is-collapsed' );

		try {
			window.localStorage.setItem( smliser_var.sidebar_state_key, isCollapsed ? '1' : '0' );
		} catch ( error ) {
			// Storage unavailable (private mode, disabled, etc). Ignore.
		}
	}

	/**
	 * Toggle between light and dark theme and persist the choice, in this
	 * browser and in the user's account, the same as the client dashboard's
	 * Settings > Theme (window.smliserPreferences, assets/js/i18n.js).
	 */
	function toggleTheme() {
		var root         = document.documentElement;
		var currentTheme = root.getAttribute( 'data-theme' );

		if ( 'dark' !== currentTheme && 'light' !== currentTheme ) {
			// Following the system: start from what is shown.
			currentTheme = window.matchMedia && window.matchMedia( '(prefers-color-scheme: dark)' ).matches ? 'dark' : 'light';
		}

		var nextTheme = 'dark' === currentTheme ? 'light' : 'dark';

		if ( window.smliserPreferences ) {
			window.smliserPreferences.setTheme( nextTheme ).catch( function ( error ) {
				// Shown and kept in this browser; the account was not updated.
				window.console && window.console.warn( error.message );
			} );
			return;
		}

		root.setAttribute( 'data-theme', nextTheme );

		try {
			window.localStorage.setItem( smliser_var.theme_storage_key, nextTheme );
		} catch ( error ) {
			// Storage unavailable. Ignore.
		}
	}

	function restoreScrollPos() {
		const scrollContainer = document.querySelector('#dashboard-content');
		if (!scrollContainer) return;

		const storageKey = `admin_scroll_${window.location.pathname}`;

		// 1. Detect if the current page load is a Refresh / Reload
		const navEntries	= performance.getEntriesByType('navigation');
		const isReload		= navEntries.length > 0 && navEntries[0].type === 'reload';

		if (isReload) {
			const savedPosition = sessionStorage.getItem(storageKey);
			if ( savedPosition !== null ) {
				// Use scrollTo with smooth behavior instead of assigning scrollTop directly
				scrollContainer.scrollTo({
					top: parseInt( savedPosition, 10 ),
					behavior: 'smooth'
				});
			}
		} else {
			// Fresh navigation (clicking a link, entering URL): clear old scroll lock
			sessionStorage.removeItem( storageKey );
		}

		// 2. Continually store or save before leaving
		window.addEventListener('beforeunload', () => {
			sessionStorage.setItem(storageKey, scrollContainer.scrollTop);
		});
	}

	/**
     * Inject dismissal buttons into all uninitialized .is-dismissible notices.
     * Safe to call multiple times or after dynamic AJAX/Fetch content renders.
     *
     * @param {HTMLElement|Document} [container=document] Context container to scan.
     */
    function initDismissibleNotices( container ) {
        const root = container || document;
        const notices = root.querySelectorAll( '.notice.is-dismissible' );

        notices.forEach( function( notice ) {
            // Guard against duplicate injections
            if ( notice.querySelector( '.notice-dismiss' ) ) {
                return;
            }

            const button = document.createElement( 'button' );
            button.type = 'button';
            button.className = 'notice-dismiss';
            button.setAttribute( 'aria-label', smliserI18n.__( 'Dismiss this notice' ) );
            button.innerHTML = '<i class="ti ti-x" aria-hidden="true"></i>';

            notice.appendChild( button );
        });
    }

    /**
     * Dismiss a notice cleanly with an opacity and slide animation.
     *
     * @param {HTMLElement} notice
     */
    function dismissNotice( notice ) {
        notice.style.opacity = '0';
        notice.style.transform = 'translateY(-2px)';

        setTimeout( function() {
            notice.remove();
        }, 200 );
    }

    document.addEventListener( 'click', function( event ) {
        const dismissBtn = event.target.closest( '.notice-dismiss' );
        if ( ! dismissBtn ) {
            return;
        }

        const notice = dismissBtn.closest( '.notice' );
        if ( notice ) {
            dismissNotice( notice );
        }
    });

	SmliserModal.watchTheme({
		target: document.documentElement,
		attribute: 'data-theme',
		resolve: ( value ) => value === 'dark' ? 'dark' : 'light',
	} );
	
	/**
	 * Strips specified query parameters from the current URL without reloading the page.
	 *
	 * @param {Array<string>} keysToRemove Array of parameter keys to strip (e.g. ['message', 'status', 'error']).
	 */
	function cleanUrlQuery( keysToRemove ) {
		if ( ! keysToRemove?.length ) {
			return;
		}
		
		const url		= new URL( window.location.href );
		let modified	= false;

		keysToRemove.forEach( ( key ) => {
			if ( url.searchParams.has( key ) ) {
				url.searchParams.delete( key );
				modified = true;
			}
		} );

		if ( modified ) {
			// Update browser address bar without reloading
			window.history.replaceState( {}, document.title, url.toString() );
		}
	}
} )();