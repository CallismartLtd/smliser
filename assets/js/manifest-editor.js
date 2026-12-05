/**
 * App manifest editor of themed pages.
 *
 * Mounts the admin dashboard's JSON editor (SmliserJsonEditor) on a
 * manifest field, through a markup contract any theme can follow:
 *
 *   textarea[data-smliser-json-editor]   The manifest as JSON. It stays in the page,
 *                                        read-only, for browsers without JavaScript.
 *     data-file-input="<id>"             The form's file input the edited manifest is
 *                                        written to, as app.json, so the form posts it
 *                                        like an uploaded file. Required.
 *     data-title="…"                     The editor's title.
 *     data-description="…"               The editor's description.
 *
 * The file input is written only once the manifest is edited, so a form
 * saved without edits keeps the app's manifest as it is. A file chosen in
 * the input is loaded into the editor, so both always agree.
 *
 * The editor follows the page's theme: html[data-theme="light|dark"] when the
 * user chose one, otherwise the system's colour scheme, and it switches when
 * either changes.
 *
 * Needs i18n.js and json-editor.js.
 */
( function () {
	'use strict';

	const SELECTOR = 'textarea[data-smliser-json-editor]';

	const SYSTEM_DARK = window.matchMedia?.( '(prefers-color-scheme: dark)' );

	/**
	 * The page's theme: the one the user chose, else the system's.
	 *
	 * @return {'light'|'dark'}
	 */
	function pageTheme() {
		const chosen = document.documentElement.dataset.theme;

		if ( 'light' === chosen || 'dark' === chosen ) {
			return chosen;
		}

		return SYSTEM_DARK?.matches ? 'dark' : 'light';
	}

	/**
	 * Keep an editor in the page's theme when the user or the system changes it.
	 *
	 * @param {SmliserJsonEditor} editor
	 */
	function followPageTheme( editor ) {
		const sync = () => {
			if ( pageTheme() !== editor.options.theme ) {
				editor.toggleTheme();
			}
		};

		SYSTEM_DARK?.addEventListener?.( 'change', sync );

		new MutationObserver( sync ).observe( document.documentElement, {
			attributes: true,
			attributeFilter: [ 'data-theme' ],
		} );
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		if ( 'undefined' === typeof SmliserJsonEditor ) {
			return;
		}

		document.querySelectorAll( SELECTOR ).forEach( mount );
	} );

	/**
	 * Mount the editor on a manifest field.
	 *
	 * @param {HTMLTextAreaElement} textarea
	 */
	function mount( textarea ) {
		const input = document.getElementById( textarea.dataset.fileInput || '' );

		if ( ! input || 'file' !== input.type ) {
			return;
		}

		let data = {};

		try {
			data = JSON.parse( textarea.value || '{}' );
		} catch {
			data = {};
		}

		const frame = document.createElement( 'div' );
		frame.className = 'smliser-manifest-editor';
		textarea.hidden = true;
		textarea.after( frame );

		let writing  = false;
		const editor = new SmliserJsonEditor( frame, {
			title: textarea.dataset.title || smliserI18n.__( 'APP JSON Editor' ),
			description: textarea.dataset.description || '',
			data,
			autoFocus: false,
			verbose: false,
			theme: pageTheme(),
			onChange: () => write( editor, input, () => writing = true, () => writing = false ),
		} );

		followPageTheme( editor );

		// A file chosen in the input (not one written here) is loaded into the editor.
		input.addEventListener( 'change', async () => {
			const file = input.files?.[ 0 ];

			if ( writing || ! file ) {
				return;
			}

			try {
				await editor.setData( JSON.parse( await file.text() ) );
			} catch {
				editor.notification?.error?.( smliserI18n.__( 'Invalid JSON string' ) );
			}
		} );

		editor.expandAll();
	}

	/**
	 * Write the edited manifest to the file input, as app.json.
	 *
	 * @param {SmliserJsonEditor} editor
	 * @param {HTMLInputElement}  input
	 * @param {Function}          start Marks the write as this script's.
	 * @param {Function}          end
	 */
	async function write( editor, input, start, end ) {
		const json     = await editor.getJSON( true );
		const transfer = new DataTransfer();

		transfer.items.add( new File( [ json ], 'app.json', { type: 'application/json', lastModified: Date.now() } ) );

		start();
		input.files = transfer.files;
		// The uploader (smliser-uploader.js) lists the file on "change".
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		end();
	}
} )();
