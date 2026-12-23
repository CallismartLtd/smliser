/**
 * SmliserRichTextEditor - Lightweight, theme-aware rich text editor
 *
 * A small WYSIWYG editor built on a contenteditable surface. It replaces the
 * bundled TinyMCE for the two places this app needs rich text: the broadcast
 * message composer and the public review form.
 *
 *   - No external dependency (no jQuery, no modal/toast).
   - Bold, italic, underline, strikethrough, code, link, lists, headings,
     blockquote, alignment, clear formatting, undo/redo and a source view.
   - Reads the page theme (data-theme on <html>) and re-applies it when it
     toggles, so light/dark sync is consistent.
   - Keeps the original <textarea> in the DOM (hidden) and writes HTML back to
     it on save(), so forms post exactly as before.
   - Exposes editor.notification.* / editor.dialog.* (page-level overlays) the
     same way SmliserJsonEditor does.
   - Static SmliserRichTextEditor.instances lets any form flush all open
     editors before submitting.
 *
 * @author Callistus Nwachukwu
 * @version 1.0.0
 * @license MIT
 */
class SmliserRichTextEditor {

	/**
	 * All live editor instances, keyed by the edited element's id.
	 * @type {Map<string, SmliserRichTextEditor>}
	 */
	static instances = new Map();

	/**
	 * Format commands execCommand understands, mapped to toolbar button names.
	 * @type {Object<string, string>}
	 */
	static COMMANDS = {
		bold: 'bold',
		italic: 'italic',
		underline: 'underline',
		strike: 'strikeThrough',
		insertunorderedlist: 'insertUnorderedList',
		insertorderedlist: 'insertOrderedList',
		link: null,
		unlink: 'unlink',
		justifyleft: 'justifyLeft',
		justifycenter: 'justifyCenter',
		justifyright: 'justifyRight',
		removeformat: 'removeFormat',
		undo: 'undo',
		redo: 'redo',
		outdent: 'outdent',
		indent: 'indent'
	};

	/**
	 * @param {string|HTMLElement} target - CSS selector or DOM element (a <textarea>).
	 * @param {Object} options
	 * @param {string} [options.value] - Initial HTML (defaults to the textarea's value).
	 * @param {string} [options.theme] - 'light' | 'dark' | 'auto' (default 'auto').
	 * @param {number} [options.minHeight] - Minimum editor height in px.
	 * @param {number} [options.maxHeight] - Maximum editor height in px.
	 * @param {boolean} [options.sourceButton] - Show a source (raw HTML) toggle.
	 * @param {boolean} [options.readOnly] - Read-only mode.
	 * @param {Function} [options.onChange] - Fired after each content change.
	 * @param {Function} [options.onError] - Fired on errors.
	 * @param {number} [options.maxLength] - Max characters (0 = unlimited).
	 * @param {boolean} [options.autoFocus] - Focus the editor on init.
	 */
	constructor( target, options = {} ) {
		this.targetElement = typeof target === 'string'
			? document.querySelector( target )
			: target;

		if ( ! this.targetElement ) {
			throw new Error( 'SmliserRichTextEditor: Target element not found' );
		}

		this.isTextarea = this.targetElement.tagName === 'TEXTAREA';

		this.options = {
			value: null,
			theme: 'auto',
			minHeight: 180,
			maxHeight: 600,
			sourceButton: true,
			readOnly: false,
			onChange: null,
			onError: null,
			maxLength: 0,
			autoFocus: true,
			...options
		};

		this.id = 'smliser-rte-' + Date.now() + '-' + Math.floor( Math.random() * 1000 );
		this.elementId = this.targetElement.id || this.id;
		this.currentTheme = this._resolveTheme();
		this.sourceMode = false;
		this.isDestroyed = false;
		this.changeTimer = null;
		this.undoStack = [];
		this.undoIndex = -1;
		this.maxUndo = 50;
		this._mediaQuery = null;
		this._onMediaChange = null;

		this.container = null;
		this.toolbar = null;
		this.surface = null;
		this.sourceTextarea = null;
		this.statusBar = null;
		this.notificationArea = null;

		/**
		 * Public notification API - renders inline within the editor's own
		 * content area.
		 */
		this.notification = {
			success: ( message, options = {} ) => this._notify( message, 'success', options ),
			error: ( message, options = {} ) => this._notify( message, 'error', options ),
			warning: ( message, options = {} ) => this._notify( message, 'warning', options ),
			info: ( message, options = {} ) => this._notify( message, 'info', options ),
			clear: () => this._clearNotifications()
		};

		/**
		 * Public dialog API - page-level overlays (prompt/confirm/alert).
		 */
		this.dialog = {
			open: ( options ) => this._openDialog( options ),
			prompt: ( options ) => this._dialogPrompt( options ),
			confirm: ( options ) => this._dialogConfirm( options ),
			alert: ( options ) => this._dialogAlert( options )
		};

		SmliserRichTextEditor.instances.set( this.elementId, this );

		this._init();
	}

	_init() {
		this._setInitialValue();
		this._buildUI();
		this._applyTheme();
		this._setupEventListeners();
		this._addToUndo( this.getContent() );

		if ( this.options.autoFocus ) {
			this.focus();
		}

		// Re-apply theme when the page toggles light/dark.
		this._themeObserver = new MutationObserver( () => {
			const theme = this._resolveTheme();
			if ( theme !== this.currentTheme ) {
				this.currentTheme = theme;
				this._applyTheme();
				this._applySurfaceStyles();
			}
		} );
		this._themeObserver.observe( document.documentElement, {
			attributes: true,
			attributeFilter: [ 'data-theme' ]
		} );

		// Follow system preference changes when no explicit theme is set.
		this._mediaQuery = window.matchMedia( '(prefers-color-scheme: dark)' );
		this._onMediaChange = () => {
			const theme = this._resolveTheme();
			if ( theme !== this.currentTheme ) {
				this.currentTheme = theme;
				this._applyTheme();
				this._applySurfaceStyles();
			}
		};
		this._mediaQuery.addEventListener( 'change', this._onMediaChange );
	}

	_setInitialValue() {
		let value = this.options.value;

		if ( null === value && this.isTextarea ) {
			value = this.targetElement.value.trim();
		}

		this._content = '' === value || null === value ? '<p><br></p>' : value;
		if ( this.isTextarea ) {
			this.targetElement.value = this._content;
		}
	}

	/**
	 * Resolve the effective theme from the page (auto) or the option.
	 * @return {'light'|'dark'}
	 * @private
	 */
	_resolveTheme() {
		// An explicit per-instance choice wins.
		if ( 'light' === this.options.theme || 'dark' === this.options.theme ) {
			return this.options.theme;
		}

		// An explicit page choice (html[data-theme]) wins next.
		const pageTheme = document.documentElement.dataset.theme;
		if ( 'light' === pageTheme ) {
			return 'light';
		}
		if ( 'dark' === pageTheme ) {
			return 'dark';
		}

		// No explicit theme set (absent or 'auto'): follow the system preference.
		return window.matchMedia( '(prefers-color-scheme: dark)' ).matches ? 'dark' : 'light';
	}

	_applyTheme() {
		if ( ! this.container ) {
			return;
		}
		this.container.dataset.theme = this.currentTheme;
		if ( this.surface ) {
			this.surface.dataset.theme = this.currentTheme;
		}
	}

	/**
	 * Global theme sync entry point, mirroring
	 * CallismartDatePicker.setGlobalTheme() / SmliserModal.setGlobalTheme().
	 * Notifies every live editor instance to re-apply the current theme,
	 * so the admin and frontend stay in sync when the user toggles
	 * light/dark anywhere.
	 *
	 * @param {'light'|'dark'} theme
	 * @static
	 */
	static setGlobalTheme( theme ) {
		// Resolve 'auto' or undefined to light/dark based on system preference.
		let resolved = theme;
		if ( !resolved || 'auto' === resolved ) {
			resolved = window.matchMedia( '(prefers-color-scheme: dark)' ).matches ? 'dark' : 'light';
		}
		for ( const inst of SmliserRichTextEditor.instances.values() ) {
			inst.currentTheme = resolved;
			inst._applyTheme();
			inst._applySurfaceStyles();
		}
	}

	_buildUI() {
		this.container = document.createElement( 'div' );
		this.container.className = 'smliser-rich-text-editor';
		this.container.id = this.id;
		this.container.setAttribute( 'role', 'textbox' );
		this.container.setAttribute( 'aria-label', smliserI18n ? smliserI18n.__( 'Rich text editor' ) : 'Rich text editor' );
		this.container.dataset.theme = this.currentTheme;

		if ( this.options.readOnly ) {
			this.container.setAttribute( 'aria-readonly', 'true' );
		}

		this._buildToolbar();
		this._buildSurface();
		this._buildSourceView();
		this._buildStatusBar();
		this._buildNotificationArea();

		if ( this.isTextarea ) {
			this.targetElement.style.display = 'none';
			this.targetElement.parentNode.insertBefore( this.container, this.targetElement.nextSibling );
		} else {
			this.targetElement.innerHTML = '';
			this.targetElement.appendChild( this.container );
		}
	}

	_buildToolbar() {
		this.toolbar = document.createElement( 'div' );
		this.toolbar.className = 'smliser-rte-toolbar';
		this.toolbar.setAttribute( 'role', 'toolbar' );
		this.toolbar.setAttribute( 'aria-label', smliserI18n ? smliserI18n.__( 'Editor toolbar' ) : 'Editor toolbar' );

		const groups = [
			[ 'undo', 'redo' ],
			[ 'bold', 'italic', 'underline', 'strike', 'code' ],
			[ 'heading1', 'heading2', 'heading3', 'paragraph', 'blockquote' ],
			[ 'insertunorderedlist', 'insertorderedlist', 'outdent', 'indent' ],
			[ 'justifyleft', 'justifycenter', 'justifyright' ],
			[ 'link', 'unlink', 'removeformat' ]
		];

		if ( this.options.sourceButton ) {
			groups.push( [ 'source' ] );
		}

		for ( const group of groups ) {
			const groupEl = document.createElement( 'div' );
			groupEl.className = 'smliser-rte-toolbar-group';

			for ( const name of group ) {
				const btn = this._makeButton( name );
				groupEl.appendChild( btn );
			}

			this.toolbar.appendChild( groupEl );
		}

		this.container.appendChild( this.toolbar );
	}

	_makeButton( name ) {
		const btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'smliser-rte-btn';
		btn.setAttribute( 'aria-pressed', 'false' );
		btn.dataset.action = name;

		const label = this._buttonLabel( name );
		const title = smliserI18n ? smliserI18n.esc( smliserI18n.__( this._buttonTitle( name ) ) ) : this._buttonTitle( name );

		btn.title = title;
		btn.setAttribute( 'aria-label', title );
		btn.innerHTML = label.html;

		if ( name === 'source' ) {
			btn.classList.add( 'smliser-rte-btn-source' );
		}

		btn.addEventListener( 'click', ( e ) => {
			e.preventDefault();
			if ( this.options.readOnly && 'source' !== name ) {
				return;
			}
			this._handleCommand( name );
		} );

		// Keep pressed state in sync with selection.
		btn.addEventListener( 'mousedown', ( e ) => e.preventDefault() );

		return btn;
	}

	_buttonLabel( name ) {
		const labels = {
			undo: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 9-9"/><polyline points="22 12 18 16 22 20"/></svg>', title: 'Undo' },
			redo: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 12a9 9 0 0 0-9-9"/><polyline points="2 12 6 8 2 4"/></svg>', title: 'Redo' },
			bold: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5h4M4 8h4M4 11h4M4 5v6"/></svg>', title: 'Bold' },
			italic: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 5l1 6M9 5l-1 6"/></svg>', title: 'Italic' },
			underline: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 5v6M5 11h4"/></svg>', title: 'Underline' },
			strike: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 8c0-1 1-2 3-2s3 1 3 2M7 8l-2 2M9 8l-2-2"/><path d="M4 10h8"/></svg>', title: 'Strikethrough' },
			code: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 5L4 8l2 3M10 5L12 8l-2 3"/></svg>', title: 'Code' },
			link: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-.54-7.54l-3-3a5 5 0 0 0-7.54.54l3 3"/></svg>', title: 'Insert link' },
			unlink: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54-.54l-3-3a5 5 0 0 0-7.54.54l3 3"/></svg>', title: 'Remove link' },
			heading1: { html: '<h1>H1</h1>', title: 'Heading 1' },
			heading2: { html: '<h2>H2</h2>', title: 'Heading 2' },
			heading3: { html: '<h3>H3</h3>', title: 'Heading 3' },
			paragraph: { html: '<p>P</p>', title: 'Paragraph' },
			blockquote: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 16V4M3 16l2-3M13 16l-2-3"/></svg>', title: 'Quote' },
			insertunorderedlist: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="5" x2="10" y2="5"/><line x1="5" y1="10" x2="11" y2="10"/><line x1="5" y1="15" x2="10" y2="15"/><polyline points="1 5 1 10 1 15"/></svg>', title: 'Bulleted list' },
			insertorderedlist: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="5" x2="10" y2="5"/><line x1="5" y1="10" x2="11" y2="10"/><line x1="5" y1="15" x2="10" y2="15"/><polyline points="1 5 1 10 1 15"/></svg>', title: 'Numbered list' },
			outdent: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 4 9 4 9 12"/><path d="M5 12H14"/></svg>', title: 'Decrease indent' },
			indent: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="13 4 7 4 7 12"/><path d="M11 12H2"/></svg>', title: 'Increase indent' },
			justifyleft: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="1" y1="7" x2="11" y2="7"/><line x1="1" y1="10" x2="9" y2="10"/><line x1="1" y1="13" x2="7" y2="13"/></svg>', title: 'Align left' },
			justifycenter: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="7" x2="13" y2="7"/><line x1="3" y1="10" x2="13" y2="10"/><line x1="3" y1="13" x2="13" y2="13"/></svg>', title: 'Align center' },
			justifyright: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="11" y1="7" x2="15" y2="7"/><line x1="11" y1="10" x2="15" y2="10"/><line x1="11" y1="13" x2="15" y2="13"/></svg>', title: 'Align right' },
			removeformat: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 5L3 19"/><path d="M11 5H3"/></svg>', title: 'Clear formatting' },
			source: { html: '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="7 5 12 10 7 15"/><polyline points="9 5 4 10 9 15"/></svg>', title: 'Source view' }
		};

		return labels[ name ] || { html: name, title: name };
	}

	_buttonTitle( name ) {
		const titles = {
			undo: 'Undo', redo: 'Redo', bold: 'Bold', italic: 'Italic',
			underline: 'Underline', strike: 'Strikethrough', code: 'Code',
			link: 'Insert link', unlink: 'Remove link', heading1: 'Heading 1',
			heading2: 'Heading 2', heading3: 'Heading 3', paragraph: 'Paragraph',
			blockquote: 'Quote', insertunorderedlist: 'Bulleted list',
			insertorderedlist: 'Numbered list', outdent: 'Decrease indent',
			indent: 'Increase indent', justifyleft: 'Align left',
			justifycenter: 'Align center', justifyright: 'Align right',
			removeformat: 'Clear formatting', source: 'Source view'
		};
		return titles[ name ] || name;
	}

	_buildSurface() {
		const wrapper = document.createElement( 'div' );
		wrapper.className = 'smliser-rte-surface-wrapper';

		this.surface = document.createElement( 'div' );
		this.surface.contentEditable = true;
		this.surface.className = 'smliser-rte-surface';
		this.surface.setAttribute( 'role', 'textbox' );
		this.surface.setAttribute( 'aria-multiline', 'true' );
		this.surface.innerHTML = this._content;
		this.surface.dataset.theme = this.currentTheme;
		if ( this.options.readOnly ) {
			this.surface.setAttribute( 'aria-readonly', 'true' );
			this.surface.contentEditable = false;
		}

		wrapper.appendChild( this.surface );
		this.container.appendChild( wrapper );

		this._applySurfaceStyles();
	}

	_buildSourceView() {
		if ( ! this.options.sourceButton ) {
			return;
		}

		this.sourceTextarea = document.createElement( 'textarea' );
		this.sourceTextarea.className = 'smliser-rte-source';
		this.sourceTextarea.value = this._content;
		this.sourceTextarea.hidden = true;
		this.sourceTextarea.setAttribute( 'aria-label', smliserI18n ? smliserI18n.__( 'Source (raw HTML)' ) : 'Source (raw HTML)' );

		this.container.appendChild( this.sourceTextarea );
	}

	_buildStatusBar() {
		this.statusBar = document.createElement( 'div' );
		this.statusBar.className = 'smliser-rte-status-bar';
		this.statusBar.innerHTML = '<span class="smliser-rte-status-words">0 words</span>';
		this.container.appendChild( this.statusBar );
	}

	_buildNotificationArea() {
		this.notificationArea = document.createElement( 'div' );
		this.notificationArea.className = 'smliser-rte-notifications';
		this.container.appendChild( this.notificationArea );
	}

	_applySurfaceStyles() {
		if ( ! this.surface ) {
			return;
		}

		this.surface.style.fontFamily = 'inherit';
		this.surface.style.fontSize = 'inherit';
		this.surface.style.lineHeight = 'inherit';
		this.surface.style.color = 'inherit';
		this.surface.style.backgroundColor = 'transparent';
		this.surface.style.padding = '14px 16px';
		this.surface.style.minHeight = this.options.minHeight + 'px';
		this.surface.style.maxHeight = this.options.maxHeight + 'px';
		this.surface.style.overflowY = 'auto';
		this.surface.style.borderRadius = '0';
		this.surface.style.border = 'none';
		this.surface.style.outline = 'none';
		this.surface.style.whiteSpace = 'pre-wrap';
		this.surface.style.wordWrap = 'break-word';
	}

	_setupEventListeners() {
		if ( ! this.surface || this.options.readOnly ) {
			return;
		}

		const update = () => {
			this._content = this.surface.innerHTML;
			if ( this.sourceTextarea && ! this.sourceTextarea.hidden ) {
				this.sourceTextarea.value = this._content;
			}
			this._syncToolbar();
			this._updateStatusBar();
			this._fireChange();
		};

		this.surface.addEventListener( 'input', update );
		this.surface.addEventListener( 'keyup', update );
		this.surface.addEventListener( 'mouseup', () => this._syncToolbar() );
		this.surface.addEventListener( 'touchend', () => this._syncToolbar() );

		if ( this.sourceTextarea ) {
			this.sourceTextarea.addEventListener( 'input', () => {
				this._content = this.sourceTextarea.value;
				if ( ! this.sourceMode ) {
					this.surface.innerHTML = this._content;
				}
				this._updateStatusBar();
				this._fireChange();
			} );
		}

		if ( this.isTextarea ) {
			const form = this.targetElement.form;
			if ( form ) {
				form.addEventListener( 'reset', () => {
					this.setContent( this.targetElement.value || '<p><br></p>' );
				} );
			}
		}
	}

	_syncToolbar() {
		if ( ! this.toolbar || this.sourceMode || this.options.readOnly ) {
			return;
		}

		for ( const btn of this.toolbar.querySelectorAll( '[data-action]' ) ) {
			const action = btn.dataset.action;
			let active = false;

			try {
				switch ( action ) {
					case 'bold': active = document.queryCommandState( 'bold' ); break;
					case 'italic': active = document.queryCommandState( 'italic' ); break;
					case 'underline': active = document.queryCommandState( 'underline' ); break;
					case 'strike': active = document.queryCommandState( 'strikeThrough' ); break;
					case 'insertunorderedlist': active = document.queryCommandState( 'insertUnorderedList' ); break;
					case 'insertorderedlist': active = document.queryCommandState( 'insertOrderedList' ); break;
					case 'justifyleft': active = document.queryCommandState( 'justifyLeft' ); break;
					case 'justifycenter': active = document.queryCommandState( 'justifyCenter' ); break;
					case 'justifyright': active = document.queryCommandState( 'justifyRight' ); break;
					default: active = this._isFormatActive( action );
				}
			} catch ( e ) {
				active = false;
			}

			btn.setAttribute( 'aria-pressed', String( active ) );
			btn.classList.toggle( 'smliser-rte-btn--active', active );
		}
	}

	_isFormatActive( name ) {
		const selection = window.getSelection();
		if ( ! selection || selection.rangeCount < 1 ) {
			return false;
		}
		const node = selection.anchorNode;
		if ( ! node ) {
			return false;
		}
		const element = node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
		if ( ! element ) {
			return false;
		}

		switch ( name ) {
			case 'code': return element.closest( 'code' ) && ! element.closest( 'pre' );
			case 'blockquote': return !! element.closest( 'blockquote' );
			case 'heading1': return element.closest( 'h1' );
			case 'heading2': return element.closest( 'h2' );
			case 'heading3': return element.closest( 'h3' );
			case 'paragraph': return !! element.closest( 'p' ) && ! element.closest( 'h1,h2,h3,blockquote,pre' );
			case 'link': return !! element.closest( 'a' );
		}
		return false;
	}

	_handleCommand( name ) {
		if ( 'source' === name ) {
			this._toggleSource();
			return;
		}

		if ( this.sourceMode ) {
			this._toggleSource();
		}

		this.surface.focus();

		switch ( name ) {
			case 'undo': document.execCommand( 'undo', false, null ); break;
			case 'redo': document.execCommand( 'redo', false, null ); break;
			case 'link': this._insertLink(); break;
			case 'unlink': document.execCommand( 'unlink', false, null ); break;
			case 'code': this._wrapInline(); break;
			case 'removeformat': document.execCommand( 'removeFormat', false, null ); break;
			case 'heading1':
			case 'heading2':
			case 'heading3':
			case 'paragraph':
			case 'blockquote': this._setBlock( name ); break;
			default:
				if ( SmliserRichTextEditor.COMMANDS[ name ] ) {
					document.execCommand( SmliserRichTextEditor.COMMANDS[ name ], false, name === 'formatBlock' ? this._blockTag( name ) : null );
				}
		}

		this._content = this.surface.innerHTML;
		if ( this.sourceTextarea && ! this.sourceTextarea.hidden ) {
			this.sourceTextarea.value = this._content;
		}
		this._addToUndo( this._content );
		this._syncToolbar();
		this._updateStatusBar();
		this._fireChange();
	}

	_blockTag( name ) {
		return { heading1: '<h1>', heading2: '<h2>', heading3: '<h3>', paragraph: '<p>', blockquote: '<blockquote>' }[ name ] || '<p>';
	}

	_setBlock( name ) {
		const tag = this._blockTag( name );
		const selection = window.getSelection();
		if ( ! selection || selection.rangeCount < 1 ) {
			return;
		}

		const range = selection.getRangeAt( 0 );

		if ( range.collapsed && ! this._getSelectedHtml().length ) {
			const blockTag = name === 'blockquote' ? 'blockquote' : name.replace( 'heading', 'h' );
			const block = document.createElement( blockTag );
			block.innerHTML = '<br>';
			range.insertNode( block );
			range.selectNodeContents( block );
			selection.removeAllRanges();
			selection.addRange( range );
		} else {
			document.execCommand( 'formatBlock', false, tag );
		}

		this._content = this.surface.innerHTML;
		this._addToUndo( this._content );
		this._syncToolbar();
		this._updateStatusBar();
		this._fireChange();
	}

	_getSelectedHtml() {
		const selection = window.getSelection();
		if ( ! selection || selection.rangeCount < 1 ) {
			return '';
		}
		const container = document.createElement( 'div' );
		for ( let i = 0; i < selection.rangeCount; i++ ) {
			container.appendChild( selection.getRangeAt( i ).cloneContents() );
		}
		return container.innerHTML;
	}

	_wrapInline() {
		const selection = window.getSelection();
		if ( ! selection || selection.rangeCount < 1 ) {
			return;
		}

		// If the selection is already inside a code span, unwrap it.
		const node = selection.anchorNode;
		const element = node && node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
		if ( element && element.closest( 'code' ) && ! element.closest( 'pre' ) ) {
			const code = element.closest( 'code' );
			const parent = code.parentNode;
			while ( code.childNodes.length ) {
				parent.insertBefore( code.firstChild, code );
			}
			parent.removeChild( code );
			this._content = this.surface.innerHTML;
			this._addToUndo( this._content );
			this._syncToolbar();
			this._fireChange();
			return;
		}

		document.execCommand( 'formatBlock', false, '<code>' );
		this._content = this.surface.innerHTML;
		this._addToUndo( this._content );
		this._syncToolbar();
		this._updateStatusBar();
		this._fireChange();
	}

	_insertLink() {
		const selection = window.getSelection();
		const hasSelection = selection && selection.rangeCount > 0 && ! selection.isCollapsed;
		const existingLink = selection && selection.anchorNode
			? selection.anchorNode.closest ? selection.anchorNode.closest( 'a' ) : null
			: null;

		if ( ! hasSelection && ! existingLink ) {
			this.notification.warning( smliserI18n ? smliserI18n.__( 'Select some text first.' ) : 'Select some text first.' );
			return;
		}

		const defaultUrl = existingLink ? existingLink.href : '';
		const defaultText = hasSelection ? this._getSelectedHtml() : '';

		this.dialog.prompt( {
			title: smliserI18n ? smliserI18n.__( 'Insert link' ) : 'Insert link',
			message: smliserI18n ? smliserI18n.__( 'URL' ) : 'URL',
			value: defaultUrl,
			onSubmit: ( url ) => {
				url = ( url || '' ).trim();
				if ( ! url ) {
					this.notification.error( smliserI18n ? smliserI18n.__( 'Please enter a URL.' ) : 'Please enter a URL.' );
					return false;
				}
				if ( ! /^https?:\/\//i.test( url ) ) {
					url = 'https://' + url;
				}

				this.surface.focus();

				if ( existingLink ) {
					existingLink.href = url;
					selection.selectAllChildren( existingLink );
				} else {
					const html = '<a href="' + this._escapeAttr( url ) + '">' + this._escapeHtml( defaultText || url ) + '</a>';
					const range = selection.getRangeAt( 0 );
					range.deleteContents();
					const frag = document.createRange().createContextualFragment( html );
					range.insertNode( frag );
					selection.removeAllRanges();
					selection.addRange( range );
				}

				this._content = this.surface.innerHTML;
				this._addToUndo( this._content );
				this._syncToolbar();
				this._updateStatusBar();
				this._fireChange();
				return true;
			}
		} );
	}

	_toggleSource() {
		if ( ! this.sourceTextarea ) {
			return;
		}

		this.sourceMode = ! this.sourceMode;

		if ( this.sourceMode ) {
			this.surface.hidden = true;
			this.sourceTextarea.hidden = false;
			this.sourceTextarea.value = this._content;
			this.sourceTextarea.focus();
			this.toolbar.querySelectorAll( '[data-action]' ).forEach( btn => {
				btn.disabled = btn.dataset.action === 'source';
			} );
			this.container.querySelector( '[data-action="source"]' ).classList.add( 'smliser-rte-btn--active' );
		} else {
			this._content = this.sourceTextarea.value;
			this.surface.innerHTML = this._content;
			this.surface.hidden = false;
			this.sourceTextarea.hidden = true;
			this.sourceTextarea.disabled = false;
			this.toolbar.querySelectorAll( '[data-action]' ).forEach( btn => btn.disabled = false );
			this.container.querySelector( '[data-action="source"]' ).classList.remove( 'smliser-rte-btn--active' );
			this.surface.focus();
			this._syncToolbar();
			this._updateStatusBar();
		}

		this._fireChange();
	}

	getContent() {
		if ( this.sourceMode && this.sourceTextarea ) {
			return this.sourceTextarea.value;
		}
		return this.surface ? this.surface.innerHTML : this._content;
	}

	setContent( html ) {
		this._content = html || '<p><br></p>';
		if ( this.surface && ! this.sourceMode ) {
			this.surface.innerHTML = this._content;
		}
		if ( this.sourceTextarea && this.sourceMode ) {
			this.sourceTextarea.value = this._content;
		}
		if ( this.isTextarea ) {
			this.targetElement.value = this._content;
		}
		this._updateStatusBar();
		this._addToUndo( this._content );
	}

	/**
	 * Write the editor's HTML back to the original <textarea>. Call this
	 * before submitting a form so the posted value is current.
	 */
	save() {
		if ( this.isTextarea ) {
			this.targetElement.value = this.getContent();
		}
	}

	focus() {
		if ( this.sourceMode && this.sourceTextarea ) {
			this.sourceTextarea.focus();
		} else if ( this.surface ) {
			this.surface.focus();
		}
		return this;
	}

	destroy() {
		if ( this.isDestroyed ) {
			return;
		}
		this.isDestroyed = true;

		if ( this._themeObserver ) {
			this._themeObserver.disconnect();
		}

		if ( this._mediaQuery && this._onMediaChange ) {
			this._mediaQuery.removeEventListener( 'change', this._onMediaChange );
		}

		SmliserRichTextEditor.instances.delete( this.elementId );

		if ( this.isTextarea && this.targetElement ) {
			this.targetElement.style.display = '';
			this.targetElement.value = this.getContent();
		}

		if ( this.container && this.container.parentNode ) {
			this.container.parentNode.removeChild( this.container );
		}

		this.container = null;
		this.surface = null;
		this.sourceTextarea = null;
		this.toolbar = null;
	}

	_addToUndo( content ) {
		if ( this.undoIndex >= 0 && this.undoStack[ this.undoIndex ] === content ) {
			return;
		}
		this.undoStack = this.undoStack.slice( 0, this.undoIndex + 1 );
		this.undoStack.push( content );
		if ( this.undoStack.length > this.maxUndo ) {
			this.undoStack.shift();
		} else {
			this.undoIndex++;
		}
	}

	_notify( message, type, options = {} ) {
		const box = document.createElement( 'div' );
		box.className = 'smliser-rte-notify smliser-rte-notify--' + type;
		box.setAttribute( 'role', 'status' );
		box.textContent = message;

		const duration = options.duration !== undefined ? options.duration : 3500;
		this.notificationArea.appendChild( box );

		requestAnimationFrame( () => box.classList.add( 'smliser-rte-notify--show' ) );

		const timer = setTimeout( () => {
			box.classList.remove( 'smliser-rte-notify--show' );
			setTimeout( () => box.remove(), 220 );
		}, duration );

		box.addEventListener( 'click', () => {
			clearTimeout( timer );
			box.classList.remove( 'smliser-rte-notify--show' );
			setTimeout( () => box.remove(), 220 );
		} );
	}

	_clearNotifications() {
		for ( const box of this.notificationArea.querySelectorAll( '.smliser-rte-notify' ) ) {
			box.remove();
		}
	}

	_openDialog( options ) {
		const { title, message, html, onCancel } = options || {};
		const overlay = this._createOverlay( title, message || html || '', options.buttons || [], onCancel );
		document.body.appendChild( overlay );
		return overlay;
	}

	_dialogPrompt( options ) {
		const { title, message, value = '', onSubmit } = options || {};
		const overlay = document.createElement( 'div' );
		overlay.className = 'smliser-rte-dialog smliser-rte-dialog--prompt';
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );
		overlay.setAttribute( 'aria-label', title || ( smliserI18n ? smliserI18n.__( 'Dialog' ) : 'Dialog' ) );

		const box = document.createElement( 'div' );
		box.className = 'smliser-rte-dialog-box';

		if ( title ) {
			const t = document.createElement( 'h3' );
			t.className = 'smliser-rte-dialog-title';
			t.textContent = title;
			box.appendChild( t );
		}
		if ( message ) {
			const m = document.createElement( 'p' );
			m.className = 'smliser-rte-dialog-message';
			m.textContent = message;
			box.appendChild( m );
		}

		const input = document.createElement( 'input' );
		input.type = 'text';
		input.value = value;
		input.className = 'smliser-rte-dialog-input';
		box.appendChild( input );

		const footer = document.createElement( 'div' );
		footer.className = 'smliser-rte-dialog-footer';

		const cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'smliser-btn smliser-btn-secondary';
		cancel.textContent = smliserI18n ? smliserI18n.__( 'Cancel' ) : 'Cancel';

		const submit = document.createElement( 'button' );
		submit.type = 'button';
		submit.className = 'smliser-btn smliser-btn-primary';
		submit.textContent = smliserI18n ? smliserI18n.__( 'OK' ) : 'OK';

		footer.appendChild( cancel );
		footer.appendChild( submit );
		box.appendChild( footer );
		overlay.appendChild( box );
		document.body.appendChild( overlay );

		const finish = ( accepted ) => {
			overlay.remove();
			if ( accepted && onSubmit ) {
				onSubmit( input.value );
			}
		};

		cancel.addEventListener( 'click', () => finish( false ) );
		submit.addEventListener( 'click', () => finish( true ) );
		input.addEventListener( 'keydown', ( e ) => {
			if ( 'Enter' === e.key ) { e.preventDefault(); finish( true ); }
			if ( 'Escape' === e.key ) { finish( false ); }
		} );

		requestAnimationFrame( () => input.focus() );
		return overlay;
	}

	_dialogConfirm( options ) {
		const { title, message, onSubmit, confirmText, cancelText } = options || {};
		const overlay = document.createElement( 'div' );
		overlay.className = 'smliser-rte-dialog smliser-rte-dialog--confirm';
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );

		const box = document.createElement( 'div' );
		box.className = 'smliser-rte-dialog-box';

		if ( title ) {
			const t = document.createElement( 'h3' );
			t.className = 'smliser-rte-dialog-title';
			t.textContent = title;
			box.appendChild( t );
		}
		if ( message ) {
			const m = document.createElement( 'p' );
			m.className = 'smliser-rte-dialog-message';
			m.textContent = message;
			box.appendChild( m );
		}

		const footer = document.createElement( 'div' );
		footer.className = 'smliser-rte-dialog-footer';

		const cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'smliser-btn smliser-btn-secondary';
		cancel.textContent = cancelText || ( smliserI18n ? smliserI18n.__( 'Cancel' ) : 'Cancel' );

		const submit = document.createElement( 'button' );
		submit.type = 'button';
		submit.className = 'smliser-btn smliser-btn-primary smliser-btn--danger';
		submit.textContent = confirmText || ( smliserI18n ? smliserI18n.__( 'OK' ) : 'OK' );

		footer.appendChild( cancel );
		footer.appendChild( submit );
		box.appendChild( footer );
		overlay.appendChild( box );
		document.body.appendChild( overlay );

		const finish = ( accepted ) => {
			overlay.remove();
			if ( accepted && onSubmit ) {
				onSubmit();
			}
		};

		cancel.addEventListener( 'click', () => finish( false ) );
		submit.addEventListener( 'click', () => finish( true ) );
		overlay.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) { finish( false ); }
		} );

		requestAnimationFrame( () => submit.focus() );
		return overlay;
	}

	_dialogAlert( options ) {
		return this._dialogConfirm( { ...options, cancelText: null, confirmText: smliserI18n ? smliserI18n.__( 'OK' ) : 'OK' } );
	}

	_createOverlay( title, html, buttons, onCancel ) {
		const overlay = document.createElement( 'div' );
		overlay.className = 'smliser-rte-dialog';
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );

		const box = document.createElement( 'div' );
		box.className = 'smliser-rte-dialog-box';

		if ( title ) {
			const t = document.createElement( 'h3' );
			t.className = 'smliser-rte-dialog-title';
			t.textContent = title;
			box.appendChild( t );
		}
		if ( html ) {
			const m = document.createElement( 'div' );
			m.className = 'smliser-rte-dialog-message';
			m.innerHTML = html;
			box.appendChild( m );
		}

		const footer = document.createElement( 'div' );
		footer.className = 'smliser-rte-dialog-footer';

		for ( const btn of buttons || [] ) {
			const b = document.createElement( 'button' );
			b.type = 'button';
			b.className = 'smliser-btn ' + ( btn.danger ? 'smliser-btn--danger smliser-btn-primary' : 'smliser-btn-secondary' );
			b.textContent = btn.label;
			b.addEventListener( 'click', () => { overlay.remove(); if ( btn.onClick ) btn.onClick(); } );
			footer.appendChild( b );
		}

		box.appendChild( footer );
		overlay.appendChild( box );
		return overlay;
	}

	_updateStatusBar() {
		if ( ! this.statusBar ) {
			return;
		}
		const text = this.getContent().replace( /<[^>]*>/g, ' ' ).replace( /\s+/g, ' ' ).trim();
		const words = text ? text.split( ' ' ).length : 0;
		const chars = text.length;
		this.statusBar.querySelector( '.smliser-rte-status-words' ).textContent = words + ' words · ' + chars + ' characters';
	}

	_fireChange() {
		if ( this.changeTimer ) {
			clearTimeout( this.changeTimer );
		}
		this.changeTimer = setTimeout( () => {
			if ( this.options.onChange ) {
				this.options.onChange( this.getContent() );
			}
		}, 150 );
	}

	_escapeHtml( text ) {
		const d = document.createElement( 'div' );
		d.appendChild( document.createTextNode( text ) );
		return d.innerHTML;
	}

	_escapeAttr( text ) {
		return this._escapeHtml( text ).replace( /"/g, '&quot;' );
	}

	/**
	 * Flush every live editor back to its textarea. Intended to be called by
	 * a form's submit handler (page-forms.js) so the posted HTML is current.
	 * @static
	 */
	static saveAll() {
		for ( const editor of SmliserRichTextEditor.instances.values() ) {
			editor.save();
		}
	}

	/**
	 * Destroy every live editor (e.g. on full page teardown).
	 * @static
	 */
	static destroyAll() {
		for ( const editor of [ ...SmliserRichTextEditor.instances.values() ] ) {
			editor.destroy();
		}
	}
}
