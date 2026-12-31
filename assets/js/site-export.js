/**
 * Export tab — Site export section (MMI_Site_Export).
 * Starts packages, copies signed links and deletes packages (a second click within ARM_MS confirms).
 * A row being built by a worker is polled while the page is seen; one marked data-page has no worker,
 * so the page does the work, one short request after another, seen or not.
 */
( function () {
	'use strict';

	const CONFIG = window.mmiSiteExport || {};
	const SELECTORS = {
		section: '#mmi-site-export',
		rows: '#mmi-site-export-rows',
		target: '#mmi-site-export-target',
		days: '#mmi-site-export-days',
		start: '#mmi-site-export-start',
		notice: '#mmi-site-export-notice',
		options: '#mmi-site-export-options',
		tables: '#mmi-site-export-tables',
		password: '#mmi-site-export-password',
		link: '.mmi-site-export-link',
		remove: '.mmi-site-export-delete',
	};
	const POLL_MS = CONFIG.pollMs || 10000;
	const ARM_MS = CONFIG.armMs || 4000;
	const NEXT_MS = 500; // between two parts of the work
	const OWN_SITE = 'this-site';

	const section = document.querySelector( SELECTORS.section );
	if ( ! section ) {
		return;
	}
	const rows = section.querySelector( SELECTORS.rows );
	const notice = section.querySelector( SELECTORS.notice );
	const options = section.querySelector( SELECTORS.options );
	const tables = section.querySelector( SELECTORS.tables );
	const target = section.querySelector( SELECTORS.target );
	const password = section.querySelector( SELECTORS.password );
	let pollTimer = null;
	let part = null; // the request that is working on a package
	let cancelling = false;

	const post = async ( action, data = {} ) => {
		const body = new URLSearchParams( { action, nonce: CONFIG.nonce } );
		Object.entries( data ).forEach( ( [ key, value ] ) => [].concat( value ).forEach( ( one ) => body.append( Array.isArray( value ) ? `${ key }[]` : key, one ) ) );
		const response = await fetch( CONFIG.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
		const json = await response.json().catch( () => ( { success: false, data: { message: `The server answered ${ response.status }.` } } ) );
		if ( ! json.success ) {
			throw new Error( json.data?.message || 'Something went wrong.' );
		}
		return json.data;
	};

	const say = ( text, isError = false ) => {
		notice.textContent = text;
		notice.classList.toggle( 'is-error', isError );
		notice.hidden = ! text;
	};

	const isBusy = () => !! rows.querySelector( 'tr[data-status="queued"], tr[data-status="running"]' );

	const ownWork = () => rows.querySelector( 'tr[data-page]' );

	const render = ( html ) => {
		rows.innerHTML = html;
		schedulePoll();
	};

	const schedulePoll = () => {
		clearTimeout( pollTimer );
		if ( ownWork() ) {
			pollTimer = setTimeout( work, NEXT_MS );
		} else if ( isBusy() && ! document.hidden ) {
			pollTimer = setTimeout( poll, POLL_MS );
		}
	};

	/** Does the next part of a package that has no worker. */
	const work = async () => {
		if ( part || cancelling || ! ownWork() ) {
			return;
		}
		let pause = NEXT_MS;
		part = post( 'mmi_pipeline_site_export_step', { job: ownWork().dataset.job } );
		try {
			const data = await part;
			if ( ! rows.querySelector( '[data-armed="1"]' ) ) {
				rows.innerHTML = data.html;
			}
			pause = data.wait ? POLL_MS : NEXT_MS;
			say( '' );
		} catch ( e ) {
			pause = POLL_MS;
			say( `${ e.message } Trying again.`, true );
		}
		part = null;
		schedulePoll();
		if ( ownWork() ) {
			clearTimeout( pollTimer );
			pollTimer = setTimeout( work, pause );
		}
	};

	/** The tables of this site that can be left empty, asked for once, when the options are opened. */
	const showTables = async () => {
		tables.hidden = target.value !== OWN_SITE;
		const list = tables.querySelector( '[data-tables]' );
		if ( tables.hidden || ! options.open || list.dataset.asked ) {
			return;
		}
		list.dataset.asked = '1';
		try {
			const data = await post( 'mmi_pipeline_site_export_tables' );
			list.replaceChildren( ...data.tables.map( ( table ) => {
				const label = document.createElement( 'label' );
				const box = Object.assign( document.createElement( 'input' ), { type: 'checkbox', name: 'empty', value: table.name } );
				label.append( box, ` ${ table.name } (${ table.label })` );
				return label;
			} ) );
			tables.hidden = data.tables.length === 0;
		} catch ( e ) {
			delete list.dataset.asked;
			say( e.message, true );
		}
	};

	const ticked = ( name ) => [ ...options.querySelectorAll( `input[name="${ name }"]:checked` ) ].map( ( box ) => box.value );

	const poll = async () => {
		try {
			const data = await post( 'mmi_pipeline_site_export_rows' );
			render( data.html );
		} catch ( e ) {
			say( e.message, true );
			clearTimeout( pollTimer );
			pollTimer = setTimeout( poll, POLL_MS * 2 );
		}
	};

	section.querySelector( SELECTORS.start ).addEventListener( 'click', async ( event ) => {
		const button = event.currentTarget;
		button.disabled = true;
		say( '' );
		try {
			const data = await post( 'mmi_pipeline_site_export_start', {
				target: target.value,
				skip: ticked( 'skip' ),
				empty: target.value === OWN_SITE ? ticked( 'empty' ) : [],
				password: password?.value || '',
			} );
			if ( password ) {
				password.value = '';
			}
			render( data.html );
			say( ownWork() ? '' : 'Export started. This list updates by itself until the package is ready.' );
		} catch ( e ) {
			say( e.message, true );
		} finally {
			button.disabled = false;
		}
	} );

	rows.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( 'button' );
		const row = button?.closest( 'tr[data-job]' );
		if ( ! row ) {
			return;
		}
		const job = row.dataset.job;

		if ( button.matches( SELECTORS.link ) ) {
			button.disabled = true;
			try {
				const data = await post( 'mmi_pipeline_site_export_link', { job, days: section.querySelector( SELECTORS.days ).value } );
				render( data.html );
				let copied = false;
				try {
					await navigator.clipboard.writeText( data.url );
					copied = true;
				} catch ( e ) {
					copied = false;
				}
				say( copied
					? `Link copied. It works until ${ data.expires }, then the package is deleted.`
					: `Copy this link (works until ${ data.expires }): ${ data.url }` );
			} catch ( e ) {
				say( e.message, true );
				button.disabled = false;
			}
			return;
		}

		if ( button.matches( SELECTORS.remove ) ) {
			if ( button.dataset.armed !== '1' ) {
				const label = button.textContent;
				button.dataset.armed = '1';
				button.textContent = `Click again to ${ label.toLowerCase() }`;
				setTimeout( () => {
					if ( button.isConnected ) {
						button.dataset.armed = '';
						button.textContent = label;
					}
				}, ARM_MS );
				return;
			}
			button.disabled = true;
			const cancelled = 'page' in row.dataset;
			try {
				cancelling = true;
				await part?.catch( () => {} ); // the part under way ends first
				const data = await post( 'mmi_pipeline_site_export_delete', { job } );
				render( data.html );
				cancelling = false;
				say( cancelled ? 'Export cancelled.' : 'Package deleted; its links no longer work.' );
			} catch ( e ) {
				cancelling = false;
				schedulePoll();
				say( e.message, true );
				button.disabled = false;
			}
		}
	} );

	document.addEventListener( 'visibilitychange', schedulePoll );
	options.addEventListener( 'toggle', showTables );
	target.addEventListener( 'change', showTables );
	schedulePoll();
}() );
