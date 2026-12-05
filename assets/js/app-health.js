/**
 * App health report.
 *
 * Fetches an app's health report (AppHealth: problems found in its stored
 * files) and shows it, on the admin and client dashboard app pages. The
 * report only informs; nothing here changes the app.
 *
 * Markup contract:
 *
 *   [data-smliser-app-health]   The report's container.
 *     data-url="…"              The JSON endpoint: { success, data: { issues, counts } },
 *                               each issue { code, severity, message }.
 *     data-button-class="…"     Optional: classes of the "Check again" button, so it
 *                               looks like the dashboard's other buttons.
 *
 * Rendered inside it (style with these classes):
 *
 *   .smliser-app-health_summary            One line: "No problems found." or the counts;
 *                                          data-state="loading|ok|issues|failed".
 *   .smliser-app-health_list > li          One issue; data-severity="error|warning|notice".
 *   .smliser-app-health_severity           The issue's severity, as a label.
 *   .smliser-app-health_message            What is wrong and how to fix it.
 *   button.smliser-app-health_recheck      Fetches the report again.
 *
 * Needs i18n.js and globals.js (smliserFetchJSON).
 */
( function () {
	'use strict';

	const { __, sprintf, _n } = window.smliserI18n;

	const LABELS = {
		error: __( 'Error' ),
		warning: __( 'Warning' ),
		notice: __( 'Notice' ),
	};

	/**
	 * Create an element with a class and text.
	 *
	 * @param {string} tag
	 * @param {string} className
	 * @param {string} [text]
	 * @return {HTMLElement}
	 */
	function el( tag, className, text = '' ) {
		const node     = document.createElement( tag );
		node.className = className;

		if ( text ) {
			node.textContent = text;
		}

		return node;
	}

	/**
	 * The summary of a report.
	 *
	 * @param {Object<string, number>} counts
	 * @return {string}
	 */
	function summary( counts ) {
		const parts = [];

		if ( counts.error ) {
			/* translators: %d: number of errors */
			parts.push( sprintf( _n( '%d error', '%d errors', counts.error ), counts.error ) );
		}

		if ( counts.warning ) {
			/* translators: %d: number of warnings */
			parts.push( sprintf( _n( '%d warning', '%d warnings', counts.warning ), counts.warning ) );
		}

		if ( counts.notice ) {
			/* translators: %d: number of notices */
			parts.push( sprintf( _n( '%d notice', '%d notices', counts.notice ), counts.notice ) );
		}

		return parts.length ? parts.join( ' · ' ) : __( 'No problems found.' );
	}

	/**
	 * Fetch and show a report.
	 *
	 * @param {HTMLElement} root
	 * @return {Promise<void>}
	 */
	async function load( root ) {
		const head  = el( 'p', 'smliser-app-health_summary', __( 'Checking the app\'s files…' ) );
		const list  = el( 'ul', 'smliser-app-health_list' );
		const again = el( 'button', 'smliser-app-health_recheck', __( 'Check again' ) );

		head.dataset.state = 'loading';
		again.type         = 'button';
		again.className   += root.dataset.buttonClass ? ' ' + root.dataset.buttonClass : '';
		again.hidden       = true;
		list.setAttribute( 'role', 'list' );
		root.setAttribute( 'aria-busy', 'true' );
		root.replaceChildren( head, list, again );

		again.addEventListener( 'click', () => load( root ) );

		try {
			const response = await smliserFetchJSON( root.dataset.url, { method: 'GET', credentials: 'same-origin' } );

			if ( ! response?.success ) {
				throw new Error( response?.error?.message || response?.message || response?.data?.message || __( 'The report could not be loaded.' ) );
			}

			const { issues = [], counts = {} } = response.data || {};

			head.textContent   = summary( counts );
			head.dataset.state = issues.length ? 'issues' : 'ok';

			for ( const issue of issues ) {
				const item            = el( 'li', 'smliser-app-health_item' );
				item.dataset.severity = issue.severity;
				item.dataset.code     = issue.code;
				item.append(
					el( 'span', 'smliser-app-health_severity', LABELS[ issue.severity ] || issue.severity ),
					el( 'span', 'smliser-app-health_message', issue.message )
				);
				list.append( item );
			}
		} catch ( error ) {
			/* translators: %s: error message */
			head.textContent   = sprintf( __( 'The app could not be checked: %s' ), error.message );
			head.dataset.state = 'failed';
		} finally {
			root.removeAttribute( 'aria-busy' );
			again.hidden = false;
		}
	}

	const init = () => document.querySelectorAll( '[data-smliser-app-health][data-url]' ).forEach( load );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
