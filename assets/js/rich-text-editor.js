/**
 * SmliserRichTextEditor - Lightweight, theme-aware rich text editor
 *
 * A small WYSIWYG editor built on a contenteditable surface. It replaces the
 * bundled TinyMCE for the two places this app needs rich text: the broadcast
 * message composer and the public review form.
 *
 *   - No external dependency (no jQuery, no modal/toast).
 *   - Bold, italic, underline, strikethrough, code, link, lists, headings,
 *     blockquote, alignment, clear formatting, undo/redo and a source view.
 *   - Reads the page theme (data-theme on <html>) and re-applies it when it
 *     toggles, so light/dark sync is consistent.
 *   - Keeps the original <textarea> in the DOM (hidden) and writes HTML back to
 *     it on save(), so forms post exactly as before.
 *   - Exposes editor.notification.* (inline) and editor.dialog.* (page-level
 *     overlays) the same way SmliserJsonEditor does.
 *   - Static SmliserRichTextEditor.instances lets any form flush all open
 *     editors before submitting.
 *
 * @author Callistus Nwachukwu
 * @version 1.4.0
 * @license MIT
 */
class SmliserRichTextEditor {

	/**
	 * All live editor instances, keyed by the edited element's id.
	 * @type {Map<string, SmliserRichTextEditor>}
	 */
	static instances = new Map();

	/**
	 * Toolbar buttons that map directly to an execCommand command.
	 * @type {Object<string, string>}
	 */
	static COMMANDS = {
		undo: 'undo',
		redo: 'redo',
		bold: 'bold',
		italic: 'italic',
		underline: 'underline',
		strike: 'strikeThrough',
		insertunorderedlist: 'insertUnorderedList',
		insertorderedlist: 'insertOrderedList',
		outdent: 'outdent',
		indent: 'indent',
		justifyleft: 'justifyLeft',
		justifycenter: 'justifyCenter',
		justifyright: 'justifyRight',
		unlink: 'unlink',
		removeformat: 'removeFormat'
	};

	/**
	 * Block buttons and the tag each one applies.
	 * @type {Object<string, string>}
	 */
	static BLOCKS = {
		paragraph: 'p',
		heading1: 'h1',
		heading2: 'h2',
		heading3: 'h3',
		blockquote: 'blockquote'
	};

	/**
	 * Everyday tools, always visible.
	 * @type {string[][]}
	 */
	static PRIMARY_GROUPS = [
		[ 'undo', 'redo' ],
		[ 'bold', 'italic', 'underline' ],
		[ 'insertunorderedlist', 'insertorderedlist' ],
		[ 'link' ]
	];

	/**
	 * Tools in the section that can be shown or hidden.
	 * @type {string[][]}
	 */
	static SECONDARY_GROUPS = [
		[ 'paragraph', 'heading1', 'heading2', 'heading3', 'blockquote' ],
		[ 'strike', 'code', 'unlink', 'removeformat' ],
		[ 'outdent', 'indent' ],
		[ 'justifyleft', 'justifycenter', 'justifyright' ]
	];

	/**
	 * Editor width in px below which the layout is compact.
	 * @type {number}
	 */
	static NARROW_WIDTH = 640;

	/**
	 * Button titles.
	 * @type {Object<string, string>}
	 */
	static TITLES = {
		undo: 'Undo', redo: 'Redo', paragraph: 'Paragraph',
		heading1: 'Heading 1', heading2: 'Heading 2', heading3: 'Heading 3',
		blockquote: 'Quote', bold: 'Bold', italic: 'Italic',
		underline: 'Underline', strike: 'Strikethrough', code: 'Code',
		insertunorderedlist: 'Bulleted list', insertorderedlist: 'Numbered list',
		outdent: 'Decrease indent', indent: 'Increase indent',
		justifyleft: 'Align left', justifycenter: 'Align center',
		justifyright: 'Align right', link: 'Insert link', unlink: 'Remove link',
		removeformat: 'Clear formatting', source: 'Source view', more: 'More tools'
	};

	/**
	 * Icon path data, all drawn on a 24x24 grid.
	 * @type {Object<string, string>}
	 */
	static ICONS = {
		more: '<path d="M5 12h.01M12 12h.01M19 12h.01" stroke-width="3"/>',
		undo: '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
		redo: '<path d="m15 14 5-5-5-5"/><path d="M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>',
		paragraph: '<path d="M13 4v16"/><path d="M17 4v16"/><path d="M19 4H9.5a4.5 4.5 0 0 0 0 9H13"/>',
		heading1: '<path d="M4 12h8"/><path d="M4 18V6"/><path d="M12 18V6"/><path d="m17 12 3-2v8"/>',
		heading2: '<path d="M4 12h8"/><path d="M4 18V6"/><path d="M12 18V6"/><path d="M21 18h-4c0-4 4-3 4-6 0-1.5-2-2.5-4-1"/>',
		heading3: '<path d="M4 12h8"/><path d="M4 18V6"/><path d="M12 18V6"/><path d="M17.5 10.5c1.7-1 3.5 0 3.5 1.5a2 2 0 0 1-2 2"/><path d="M17 17.5c2 1.5 4 .3 4-1.5a2 2 0 0 0-2-2"/>',
		blockquote: '<path d="M17 6H3"/><path d="M21 12H8"/><path d="M21 18H8"/><path d="M3 12v6"/>',
		bold: '<path d="M6 12h9a4 4 0 0 1 0 8H7a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h7a4 4 0 0 1 0 8"/>',
		italic: '<path d="M19 4h-9"/><path d="M14 20H5"/><path d="M15 4 9 20"/>',
		underline: '<path d="M6 4v6a6 6 0 0 0 12 0V4"/><path d="M4 20h16"/>',
		strike: '<path d="M16 4H9a3 3 0 0 0-2.83 4"/><path d="M14 12a4 4 0 0 1 0 8H6"/><path d="M4 12h16"/>',
		code: '<path d="m16 18 6-6-6-6"/><path d="m8 6-6 6 6 6"/>',
		insertunorderedlist: '<path d="M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
		insertorderedlist: '<path d="M10 6h11M10 12h11M10 18h11M4 6h1v4M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>',
		outdent: '<path d="m7 8-4 4 4 4"/><path d="M21 12H11M21 6H11M21 18H11"/>',
		indent: '<path d="m3 8 4 4-4 4"/><path d="M21 12H11M21 6H11M21 18H11"/>',
		justifyleft: '<path d="M3 6h18M3 12h12M3 18h15"/>',
		justifycenter: '<path d="M3 6h18M6 12h12M5 18h14"/>',
		justifyright: '<path d="M3 6h18M9 12h12M6 18h15"/>',
		link: '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
		unlink: '<path d="m18.84 12.25 1.72-1.71a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="m5.17 11.75-1.71 1.71a5 5 0 0 0 7.07 7.07l1.71-1.71"/><path d="M8 2v3M2 8h3M16 19v3M19 16h3"/>',
		removeformat: '<path d="M4 7V4h16v3"/><path d="M5 20h6"/><path d="M13 4 8 20"/><path d="m15 15 5 5M20 15l-5 5"/>',
		source: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="m10 13-2 2 2 2M14 17l2-2-2-2"/>'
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
		this._updateStatusBar();
		this._addToUndo( this.getContent() );

		this._fitToWidth();
		this._resizeObserver = new ResizeObserver( () => this._fitToWidth() );
		this._resizeObserver.observe( this.container );

		if ( this.options.autoFocus ) {
			this.focus();
		}

		const refresh = () => {
			const theme = this._resolveTheme();
			if ( theme !== this.currentTheme ) {
				this.currentTheme = theme;
				this._applyTheme();
			}
		};

		// Re-apply theme when the page toggles light/dark.
		this._themeObserver = new MutationObserver( refresh );
		this._themeObserver.observe( document.documentElement, {
			attributes: true,
			attributeFilter: [ 'data-theme' ]
		} );

		// Follow system preference changes when no explicit theme is set.
		this._mediaQuery = window.matchMedia( '(prefers-color-scheme: dark)' );
		this._onMediaChange = refresh;
		this._mediaQuery.addEventListener( 'change', this._onMediaChange );
	}

	_setInitialValue() {
		let value = this.options.value;

		if ( null === value && this.isTextarea ) {
			value = this.targetElement.value.trim();
		}

		this._content = '' === value || null === value ? '<p><br></p>' : this._tidy( value );
		if ( this.isTextarea ) {
			this.targetElement.value = this._content;
		}
	}

	/**
	 * Translate a string when the app's i18n helper is available.
	 * @param {string} text
	 * @return {string}
	 * @private
	 */
	_t( text ) {
		return 'undefined' !== typeof smliserI18n && smliserI18n ? smliserI18n.__( text ) : text;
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
		if ( 'light' === pageTheme || 'dark' === pageTheme ) {
			return pageTheme;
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
	 *
	 * @param {'light'|'dark'} theme
	 * @static
	 */
	static setGlobalTheme( theme ) {
		let resolved = theme;
		if ( ! resolved || 'auto' === resolved ) {
			resolved = window.matchMedia( '(prefers-color-scheme: dark)' ).matches ? 'dark' : 'light';
		}
		for ( const inst of SmliserRichTextEditor.instances.values() ) {
			inst.currentTheme = resolved;
			inst._applyTheme();
		}
	}

	_buildUI() {
		this.container = document.createElement( 'div' );
		this.container.className = 'smliser-rich-text-editor';
		this.container.id = this.id;
		this.container.setAttribute( 'role', 'group' );
		this.container.setAttribute( 'aria-label', this._t( 'Rich text editor' ) );
		this.container.dataset.theme = this.currentTheme;

		this._buildToolbar();
		this._buildSurface();
		this._buildSourceView();
		this._buildNotificationArea();
		this._buildStatusBar();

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
		this.toolbar.setAttribute( 'aria-label', this._t( 'Editor toolbar' ) );

		this.moreSection = document.createElement( 'div' );
		this.moreSection.className = 'smliser-rte-toolbar-more';
		this.moreSection.id = this.id + '-more';

		// The inner element clips the row while the section animates.
		const clip = document.createElement( 'div' );
		const row = document.createElement( 'div' );
		clip.className = 'smliser-rte-toolbar-clip';
		row.className = 'smliser-rte-toolbar-row';
		clip.appendChild( row );
		this.moreSection.appendChild( clip );

		const secondary = [ ...SmliserRichTextEditor.SECONDARY_GROUPS ];
		if ( this.options.sourceButton ) {
			secondary.push( [ 'source' ] );
		}

		this._appendGroups( this.toolbar, SmliserRichTextEditor.PRIMARY_GROUPS );
		this._appendGroups( row, secondary );

		this.moreButton = document.createElement( 'button' );
		this.moreButton.type = 'button';
		this.moreButton.className = 'smliser-rte-btn smliser-rte-btn-more';
		this.moreButton.title = this._t( SmliserRichTextEditor.TITLES.more );
		this.moreButton.setAttribute( 'aria-label', this.moreButton.title );
		this.moreButton.setAttribute( 'aria-controls', this.moreSection.id );
		this.moreButton.innerHTML = this._icon( 'more' );
		this.moreButton.addEventListener( 'mousedown', ( e ) => e.preventDefault() );
		this.moreButton.addEventListener( 'click', () => {
			this._toolbarChosen = true;
			this._lockHeight();
			this.container.classList.add( 'smliser-rich-text-editor--animate' );
			this._setExpanded( this.moreSection.classList.contains( 'is-collapsed' ) );
		} );

		this.toolbar.append( this.moreButton, this.moreSection );
		this.container.appendChild( this.toolbar );
	}

	_appendGroups( parent, groups ) {
		for ( const group of groups ) {
			const groupEl = document.createElement( 'div' );
			groupEl.className = 'smliser-rte-toolbar-group';
			groupEl.append( ...group.map( ( name ) => this._makeButton( name ) ) );
			parent.appendChild( groupEl );
		}
	}

	_icon( name ) {
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + SmliserRichTextEditor.ICONS[ name ] + '</svg>';
	}

	_setExpanded( expanded ) {
		this.moreSection.classList.toggle( 'is-collapsed', ! expanded );
		this.moreButton.setAttribute( 'aria-expanded', String( expanded ) );
	}

	/**
	 * Hold the current height, so opening the toolbar section takes room from
	 * the editing area and the page around the editor does not move.
	 * @private
	 */
	_lockHeight() {
		if ( ! this.container.classList.contains( 'smliser-rich-text-editor--locked' ) ) {
			this.container.style.height = this.container.offsetHeight + 'px';
			this.container.classList.add( 'smliser-rich-text-editor--locked' );
		}
	}

	_unlockHeight() {
		this.container.style.height = '';
		this.container.classList.remove( 'smliser-rich-text-editor--locked' );
	}

	/**
	 * Match the layout to the editor's own width. The toolbar section follows
	 * the width until the user toggles it.
	 * @private
	 */
	_fitToWidth() {
		const width = this.container.offsetWidth;

		// Zero means the editor is hidden, e.g. inside a closed modal.
		if ( ! width ) {
			return;
		}

		// A new width means a new layout, so a held height no longer applies.
		if ( this._width && width !== this._width ) {
			this._unlockHeight();
		}
		this._width = width;

		const narrow = width < SmliserRichTextEditor.NARROW_WIDTH;
		this.container.classList.toggle( 'smliser-rich-text-editor--narrow', narrow );

		if ( ! this._toolbarChosen && ! this.sourceMode ) {
			this._setExpanded( ! narrow );
		}
	}

	_makeButton( name ) {
		const btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'smliser-rte-btn';
		btn.dataset.action = name;
		btn.setAttribute( 'aria-pressed', 'false' );

		const title = this._t( SmliserRichTextEditor.TITLES[ name ] );
		btn.title = title;
		btn.setAttribute( 'aria-label', title );
		btn.innerHTML = this._icon( name );

		if ( 'source' === name ) {
			btn.classList.add( 'smliser-rte-btn-source' );
		} else if ( this.options.readOnly ) {
			btn.disabled = true;
		}

		btn.addEventListener( 'click', ( e ) => {
			e.preventDefault();
			this._handleCommand( name );
		} );

		// Keep the text selection when a button is pressed.
		btn.addEventListener( 'mousedown', ( e ) => e.preventDefault() );

		return btn;
	}

	_buildSurface() {
		const wrapper = document.createElement( 'div' );
		wrapper.className = 'smliser-rte-surface-wrapper';

		this.surface = document.createElement( 'div' );
		this.surface.contentEditable = ! this.options.readOnly;
		this.surface.className = 'smliser-rte-surface';
		this.surface.setAttribute( 'role', 'textbox' );
		this.surface.setAttribute( 'aria-multiline', 'true' );
		this.surface.setAttribute( 'aria-label', this._t( 'Rich text editor' ) );
		this.surface.innerHTML = this._content;
		this.surface.style.minHeight = this.options.minHeight + 'px';
		this.surface.style.maxHeight = 'min(' + this.options.maxHeight + 'px, 60vh)';
		if ( this.options.readOnly ) {
			this.surface.setAttribute( 'aria-readonly', 'true' );
		}

		wrapper.appendChild( this.surface );
		this.container.appendChild( wrapper );
	}

	_buildSourceView() {
		if ( ! this.options.sourceButton ) {
			return;
		}

		this.sourceTextarea = document.createElement( 'textarea' );
		this.sourceTextarea.className = 'smliser-rte-source';
		this.sourceTextarea.value = this._content;
		this.sourceTextarea.hidden = true;
		this.sourceTextarea.readOnly = this.options.readOnly;
		this.sourceTextarea.spellcheck = false;
		this.sourceTextarea.style.minHeight = this.options.minHeight + 'px';
		this.sourceTextarea.style.maxHeight = 'min(' + this.options.maxHeight + 'px, 60vh)';
		this.sourceTextarea.setAttribute( 'aria-label', this._t( 'Source (raw HTML)' ) );

		this.container.appendChild( this.sourceTextarea );
	}

	_buildStatusBar() {
		this.statusBar = document.createElement( 'div' );
		this.statusBar.className = 'smliser-rte-status-bar';
		this.statusBar.innerHTML = '<span class="smliser-rte-status-words"></span>';
		this.container.appendChild( this.statusBar );
	}

	_buildNotificationArea() {
		this.notificationArea = document.createElement( 'div' );
		this.notificationArea.className = 'smliser-rte-notifications';
		this.container.appendChild( this.notificationArea );
	}

	_setupEventListeners() {
		if ( ! this.surface || this.options.readOnly ) {
			return;
		}

		const update = () => {
			this._content = this.surface.innerHTML;
			this._syncToolbar();
			this._updateStatusBar();
			this._fireChange();
		};

		this.surface.addEventListener( 'input', update );

		// Keyboard focus would otherwise start at the top. A click keeps its own position.
		let pointer = false;
		this.surface.addEventListener( 'pointerdown', () => {
			pointer = true;
		} );
		this.surface.addEventListener( 'focus', () => {
			if ( ! pointer && ! this._selectedElement() ) {
				this._placeCaretAtEnd();
			}
			pointer = false;
		} );

		// Tab and Shift+Tab nest list items. Elsewhere Tab moves focus as usual.
		this.surface.addEventListener( 'keydown', ( e ) => {
			if ( 'Tab' === e.key && this._selectedElement()?.closest( 'li' ) ) {
				e.preventDefault();
				this._handleCommand( e.shiftKey ? 'outdent' : 'indent' );
			}
		} );
		this.surface.addEventListener( 'keyup', () => this._syncToolbar() );
		this.surface.addEventListener( 'mouseup', () => this._syncToolbar() );
		this.surface.addEventListener( 'touchend', () => this._syncToolbar() );

		if ( this.sourceTextarea ) {
			this.sourceTextarea.addEventListener( 'input', () => {
				this._content = this.sourceTextarea.value;
				this._updateStatusBar();
				this._fireChange();
			} );
		}

		if ( this.isTextarea && this.targetElement.form ) {
			this.targetElement.form.addEventListener( 'reset', () => {
				this.setContent( this.targetElement.value || '<p><br></p>' );
			} );
		}
	}

	/**
	 * Drop source formatting whitespace, which pre-wrap would show as blank
	 * lines, and lift lists out of paragraphs.
	 * @param {string} html
	 * @return {string}
	 * @private
	 */
	_tidy( html ) {
		// Plain text keeps its line breaks.
		if ( ! /<(p|ul|ol|li|h[1-6]|blockquote|div|pre)[\s>]/i.test( html ) ) {
			return html;
		}

		const template = document.createElement( 'template' );
		template.innerHTML = html;

		const isBlock = ( node ) => !! node && /^(P|UL|OL|LI|H[1-6]|BLOCKQUOTE|DIV|PRE)$/.test( node.nodeName );
		const walker = document.createTreeWalker( template.content, NodeFilter.SHOW_TEXT );
		const nodes = [];

		while ( walker.nextNode() ) {
			nodes.push( walker.currentNode );
		}

		for ( const node of nodes ) {
			if ( ! node.data.includes( '\n' ) || node.parentElement?.closest( 'pre' ) ) {
				continue;
			}

			const parent = node.parentNode;
			const atStart = node.previousSibling ? isBlock( node.previousSibling ) : parent === template.content || isBlock( parent );
			const atEnd = node.nextSibling ? isBlock( node.nextSibling ) : parent === template.content || isBlock( parent );
			let text = node.data.replace( /[ \t\r]*\n\s*/g, '\n' );

			if ( atStart ) {
				text = text.replace( /^\n/, '' );
			}
			if ( atEnd ) {
				text = text.replace( /\n$/, '' );
			}

			node.data = text.replace( /\n/g, ' ' );
		}

		this._unwrapLists( template.content );

		return template.innerHTML;
	}

	/**
	 * A list is not valid inside a paragraph, but execCommand can put one there.
	 * @param {ParentNode} root
	 * @private
	 */
	_unwrapLists( root ) {
		for ( const list of root.querySelectorAll( 'p > ul, p > ol' ) ) {
			const paragraph = list.parentNode;
			const rest = paragraph.cloneNode( false );

			while ( list.nextSibling ) {
				rest.appendChild( list.nextSibling );
			}

			paragraph.after( list, rest );

			for ( const part of [ paragraph, rest ] ) {
				if ( ! part.textContent.trim() && ! part.querySelector( 'img' ) ) {
					part.remove();
				}
			}
		}
	}

	/**
	 * Unwrap lists in the live surface without losing the selection.
	 * @private
	 */
	_repairSurface() {
		if ( ! this.surface.querySelector( 'p > ul, p > ol' ) ) {
			return;
		}

		const selection = window.getSelection();
		const { anchorNode, anchorOffset, focusNode, focusOffset } = selection;

		this._unwrapLists( this.surface );

		if ( anchorNode?.isConnected && focusNode?.isConnected ) {
			selection.setBaseAndExtent( anchorNode, anchorOffset, focusNode, focusOffset );
		}
	}

	/**
	 * The element at the start of the current selection, inside the surface.
	 * @return {Element|null}
	 * @private
	 */
	_selectedElement() {
		const selection = window.getSelection();
		if ( ! selection || selection.rangeCount < 1 ) {
			return null;
		}
		const node = selection.anchorNode;
		const element = node && node.nodeType === Node.TEXT_NODE ? node.parentElement : node;

		return element && this.surface.contains( element ) ? element : null;
	}

	_syncToolbar() {
		if ( ! this.toolbar || this.sourceMode || this.options.readOnly ) {
			return;
		}

		const stateful = [ 'bold', 'italic', 'underline', 'strike', 'insertunorderedlist', 'insertorderedlist', 'justifyleft', 'justifycenter', 'justifyright' ];

		for ( const btn of this.toolbar.querySelectorAll( '[data-action]' ) ) {
			const action = btn.dataset.action;
			let active = false;

			if ( this._selectedElement() ) {
				active = stateful.includes( action )
					? document.queryCommandState( SmliserRichTextEditor.COMMANDS[ action ] )
					: this._isFormatActive( action );
			}

			btn.setAttribute( 'aria-pressed', String( active ) );
			btn.classList.toggle( 'smliser-rte-btn--active', active );
		}
	}

	_isFormatActive( name ) {
		const element = this._selectedElement();
		if ( ! element ) {
			return false;
		}

		switch ( name ) {
			case 'code': return !! element.closest( 'code' ) && ! element.closest( 'pre' );
			case 'blockquote': return !! element.closest( 'blockquote' );
			case 'heading1': return !! element.closest( 'h1' );
			case 'heading2': return !! element.closest( 'h2' );
			case 'heading3': return !! element.closest( 'h3' );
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

		if ( this.options.readOnly || this.sourceMode ) {
			return;
		}

		this.surface.focus();

		if ( 'link' === name ) {
			// Commits from the dialog callback.
			this._insertLink();
			return;
		}

		if ( 'code' === name ) {
			this._wrapInline();
		} else if ( SmliserRichTextEditor.BLOCKS[ name ] ) {
			document.execCommand( 'formatBlock', false, '<' + SmliserRichTextEditor.BLOCKS[ name ] + '>' );
		} else if ( SmliserRichTextEditor.COMMANDS[ name ] ) {
			document.execCommand( SmliserRichTextEditor.COMMANDS[ name ], false, null );
		}

		this._commit();
	}

	/**
	 * Record a change made through the toolbar.
	 * @private
	 */
	_commit() {
		this._repairSurface();
		this._content = this.surface.innerHTML;
		this._addToUndo( this._content );
		this._syncToolbar();
		this._updateStatusBar();
		this._fireChange();
	}

	/**
	 * Toggle inline code. execCommand has no inline code command.
	 * @private
	 */
	_wrapInline() {
		const element = this._selectedElement();
		if ( ! element ) {
			return;
		}

		const selection = window.getSelection();
		const code = element.closest( 'code' );

		if ( code && ! element.closest( 'pre' ) ) {
			code.replaceWith( ...code.childNodes );
			return;
		}

		const range = selection.getRangeAt( 0 );
		if ( range.collapsed ) {
			this.notification.warning( this._t( 'Select some text first.' ) );
			return;
		}

		const wrapper = document.createElement( 'code' );
		wrapper.textContent = range.toString();
		range.deleteContents();
		range.insertNode( wrapper );
		selection.selectAllChildren( wrapper );
	}

	_insertLink() {
		const element = this._selectedElement();
		if ( ! element ) {
			return;
		}

		// Saved now: focusing the dialog input moves the selection.
		const range = window.getSelection().getRangeAt( 0 ).cloneRange();
		const existingLink = element.closest( 'a' );

		if ( range.collapsed && ! existingLink ) {
			this.notification.warning( this._t( 'Select some text first.' ) );
			return;
		}

		this.dialog.prompt( {
			title: this._t( 'Insert link' ),
			message: this._t( 'URL' ),
			value: existingLink ? existingLink.getAttribute( 'href' ) : '',
			onSubmit: ( url ) => {
				url = ( url || '' ).trim();
				if ( ! url ) {
					this.notification.error( this._t( 'Please enter a URL.' ) );
					return;
				}
				if ( ! /^https?:\/\//i.test( url ) ) {
					url = 'https://' + url;
				}

				this.surface.focus();

				if ( existingLink ) {
					existingLink.href = url;
				} else {
					const link = document.createElement( 'a' );
					link.href = url;
					link.appendChild( range.extractContents() );
					range.insertNode( link );
					window.getSelection().selectAllChildren( link );
				}

				this._commit();
			}
		} );
	}

	_toggleSource() {
		if ( ! this.sourceTextarea ) {
			return;
		}

		this.sourceMode = ! this.sourceMode;

		if ( this.sourceMode ) {
			this.sourceTextarea.value = this._content = this.surface.innerHTML;
		} else {
			this._content = this.sourceTextarea.value;
			this.surface.innerHTML = this._tidy( this._content );
			this._content = this.surface.innerHTML;
		}

		this.surface.parentNode.hidden = this.sourceMode;
		this.sourceTextarea.hidden = ! this.sourceMode;

		for ( const btn of this.toolbar.querySelectorAll( '[data-action]' ) ) {
			if ( 'source' === btn.dataset.action ) {
				btn.setAttribute( 'aria-pressed', String( this.sourceMode ) );
				btn.classList.toggle( 'smliser-rte-btn--active', this.sourceMode );
			} else {
				btn.disabled = this.sourceMode || this.options.readOnly;
			}
		}

		if ( this.sourceMode ) {
			this._setExpanded( true );
		}
		this.moreButton.disabled = this.sourceMode;

		this.focus();
		this._syncToolbar();
		this._updateStatusBar();
		this._fireChange();
	}

	getContent() {
		if ( this.sourceMode && this.sourceTextarea ) {
			return this.sourceTextarea.value;
		}
		return this.surface ? this.surface.innerHTML : this._content;
	}

	setContent( html ) {
		this._content = this._tidy( html || '<p><br></p>' );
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
			// An existing caret in the editor is left where the user put it.
			const keep = !! this._selectedElement();
			this.surface.focus( { preventScroll: true } );
			if ( ! keep ) {
				this._placeCaretAtEnd();
			}
		}
		return this;
	}

	/**
	 * Put the caret right after the last word, or in the empty first block.
	 * @private
	 */
	_placeCaretAtEnd() {
		const walker = document.createTreeWalker( this.surface, NodeFilter.SHOW_TEXT );
		let last = null;

		while ( walker.nextNode() ) {
			if ( walker.currentNode.data.trim() ) {
				last = walker.currentNode;
			}
		}

		const range = document.createRange();
		if ( last ) {
			range.setStart( last, last.data.trimEnd().length );
		} else {
			range.setStart( this.surface.firstElementChild || this.surface, 0 );
		}
		range.collapse( true );

		const selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange( range );

		// Scroll the editor only, never the page.
		if ( last ) {
			const below = range.getBoundingClientRect().bottom - this.surface.getBoundingClientRect().bottom;
			if ( below > 0 ) {
				this.surface.scrollTop += below + 16;
			}
		}
	}

	destroy() {
		if ( this.isDestroyed ) {
			return;
		}
		this.isDestroyed = true;

		this._resizeObserver?.disconnect();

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

		const dismiss = () => {
			box.classList.remove( 'smliser-rte-notify--show' );
			setTimeout( () => box.remove(), 220 );
		};
		const timer = setTimeout( dismiss, duration );

		box.addEventListener( 'click', () => {
			clearTimeout( timer );
			dismiss();
		} );
	}

	_clearNotifications() {
		for ( const box of this.notificationArea.querySelectorAll( '.smliser-rte-notify' ) ) {
			box.remove();
		}
	}

	/**
	 * Create an overlay with a titled box. The overlay lives in <body>, so it
	 * carries its own theme attribute.
	 * @private
	 */
	_createShell( title ) {
		const overlay = document.createElement( 'div' );
		overlay.className = 'smliser-rte-dialog';
		overlay.dataset.theme = this.currentTheme;
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );
		overlay.setAttribute( 'aria-label', title || this._t( 'Dialog' ) );

		const box = document.createElement( 'div' );
		box.className = 'smliser-rte-dialog-box';

		if ( title ) {
			const heading = document.createElement( 'h3' );
			heading.className = 'smliser-rte-dialog-title';
			heading.textContent = title;
			box.appendChild( heading );
		}

		overlay.appendChild( box );

		return { overlay, box };
	}

	_makeDialogButton( label, className, onClick ) {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'smliser-btn ' + className;
		button.textContent = label;
		button.addEventListener( 'click', onClick );

		return button;
	}

	_openDialog( options ) {
		const { title, message, html, buttons = [], onCancel } = options || {};
		const { overlay, box } = this._createShell( title );

		if ( message || html ) {
			const body = document.createElement( 'div' );
			body.className = 'smliser-rte-dialog-message';
			body.innerHTML = message || html;
			box.appendChild( body );
		}

		const footer = document.createElement( 'div' );
		footer.className = 'smliser-rte-dialog-footer';

		for ( const btn of buttons ) {
			const className = btn.danger ? 'smliser-btn--danger smliser-btn-primary' : 'smliser-btn-secondary';
			footer.appendChild( this._makeDialogButton( btn.label, className, () => {
				overlay.remove();
				if ( btn.onClick ) {
					btn.onClick();
				}
			} ) );
		}

		overlay.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				overlay.remove();
				if ( onCancel ) {
					onCancel();
				}
			}
		} );

		box.appendChild( footer );
		document.body.appendChild( overlay );

		return overlay;
	}

	_dialogPrompt( options ) {
		const { title, message, value = '', onSubmit } = options || {};
		const { overlay, box } = this._createShell( title );

		if ( message ) {
			const text = document.createElement( 'p' );
			text.className = 'smliser-rte-dialog-message';
			text.textContent = message;
			box.appendChild( text );
		}

		const input = document.createElement( 'input' );
		input.type = 'text';
		input.value = value;
		input.className = 'smliser-rte-dialog-input';
		box.appendChild( input );

		const finish = ( accepted ) => {
			overlay.remove();
			if ( accepted && onSubmit ) {
				onSubmit( input.value );
			}
		};

		const footer = document.createElement( 'div' );
		footer.className = 'smliser-rte-dialog-footer';
		footer.appendChild( this._makeDialogButton( this._t( 'Cancel' ), 'smliser-btn-secondary', () => finish( false ) ) );
		footer.appendChild( this._makeDialogButton( this._t( 'OK' ), 'smliser-btn-primary', () => finish( true ) ) );
		box.appendChild( footer );
		document.body.appendChild( overlay );

		input.addEventListener( 'keydown', ( e ) => {
			if ( 'Enter' === e.key ) {
				e.preventDefault();
				finish( true );
			}
		} );
		overlay.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				finish( false );
			}
		} );

		requestAnimationFrame( () => input.focus() );
		return overlay;
	}

	_dialogConfirm( options ) {
		const { title, message, onSubmit, confirmText, cancelText } = options || {};
		const { overlay, box } = this._createShell( title );

		if ( message ) {
			const text = document.createElement( 'p' );
			text.className = 'smliser-rte-dialog-message';
			text.textContent = message;
			box.appendChild( text );
		}

		const finish = ( accepted ) => {
			overlay.remove();
			if ( accepted && onSubmit ) {
				onSubmit();
			}
		};

		const footer = document.createElement( 'div' );
		footer.className = 'smliser-rte-dialog-footer';

		// A null cancelText means an alert: no cancel button.
		if ( null !== cancelText ) {
			footer.appendChild( this._makeDialogButton( cancelText || this._t( 'Cancel' ), 'smliser-btn-secondary', () => finish( false ) ) );
		}

		const submit = this._makeDialogButton( confirmText || this._t( 'OK' ), 'smliser-btn-primary smliser-btn--danger', () => finish( true ) );
		footer.appendChild( submit );
		box.appendChild( footer );
		document.body.appendChild( overlay );

		overlay.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				finish( false );
			}
		} );

		requestAnimationFrame( () => submit.focus() );
		return overlay;
	}

	_dialogAlert( options ) {
		return this._dialogConfirm( { ...options, cancelText: null, confirmText: this._t( 'OK' ) } );
	}

	_updateStatusBar() {
		if ( ! this.statusBar ) {
			return;
		}
		// Parsed in an inert document so entities such as &nbsp; count as one character.
		const parsed = new DOMParser().parseFromString( this.getContent().replace( /<\/(p|div|h[1-6]|li|blockquote)>|<br\s*\/?>/gi, '$& ' ), 'text/html' );
		const text = parsed.body.textContent.replace( /\s+/g, ' ' ).trim();
		const words = text ? text.split( ' ' ).length : 0;

		this.statusBar.querySelector( '.smliser-rte-status-words' ).textContent = words + ' words · ' + text.length + ' characters';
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
