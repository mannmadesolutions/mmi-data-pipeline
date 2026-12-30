/**
 * Restore a site section (MMI_Site_Restore_Admin). Sends a package in parts, then asks the server to go on with the
 * fetch or the restore, one request at a time, until it says it is done. The server renders the section.
 */
( function () {
	'use strict';

	const CONFIG = window.mmiSiteRestore || {};
	const PART = Number( CONFIG.part ); // WordPress hands numbers over as text
	const RETRIES = 4;
	const RETRY_MS = 3000;
	const ARM_MS = 5000;
	const FAILED = 'The connection dropped. Check it, then press Go on.';

	const section = document.querySelector( '#mmi-site-restore' );
	if ( ! section ) {
		return;
	}
	const state = section.querySelector( '.mmi-site-restore-state' );
	const notice = section.querySelector( '.mmi-site-restore-notice' );
	let working = false;
	let cancelled = ''; // the state Cancel was pressed in; the request under way is let finish first

	const wait = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );
	const now = () => state.querySelector( '[data-status]' ).dataset;

	const say = ( text ) => {
		notice.textContent = text;
		notice.hidden = ! text;
	};

	/** Puts in what the server rendered. While a job goes on only what changed is replaced, or a click on Cancel is lost. */
	const show = ( html ) => {
		const fresh = document.createElement( 'div' );
		fresh.innerHTML = html;
		const was = state.querySelector( '[data-status]' );
		const is = fresh.querySelector( '[data-status]' );
		if ( was.dataset.status !== is.dataset.status || was.children.length !== is.children.length ) {
			state.replaceChildren( is );
			return;
		}
		Object.assign( was.dataset, is.dataset );
		[ ...is.children ].forEach( ( child, i ) => {
			if ( ! was.children[ i ].isEqualNode( child ) ) {
				was.children[ i ].replaceWith( child );
			}
		} );
	};

	/** Asks for one thing. A dropped connection is tried again; an answer from the site never is. */
	const ask = async ( what, data = {} ) => {
		for ( let attempt = 1; ; attempt++ ) {
			const body = new FormData();
			Object.entries( { action: CONFIG.action, nonce: CONFIG.nonce, do: what, ...data } ).forEach( ( [ key, value ] ) => body.append( key, value ) );
			let json = null;
			try {
				const response = await fetch( CONFIG.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
				json = await response.json();
			} catch ( e ) {
				if ( attempt >= RETRIES ) {
					throw new Error( FAILED );
				}
				await wait( RETRY_MS * attempt );
				continue;
			}
			if ( json?.data?.html ) {
				show( json.data.html );
			}
			if ( ! json?.success ) {
				throw new Error( json?.data?.message || 'This page has been open too long. Reload it and go on.' );
			}
			return json.data;
		}
	};

	/** Runs $job unless another one is, and shows how to go on when it stops part-way. */
	const work = async ( job ) => {
		if ( working ) {
			return;
		}
		working = true;
		say( '' );
		try {
			await job();
		} catch ( e ) {
			say( e.message );
		} finally {
			working = false;
			const seen = cancelled;
			cancelled = '';
			if ( seen && now().status === 'done' ) {
				say( 'The restore had already finished. Undo brings your old site back.' );
			} else if ( seen ) {
				await work( () => actions.clear( seen ) );
			}
			offerToGoOn();
		}
	};

	const offerToGoOn = () => state.querySelectorAll( '.mmi-site-restore-resume' ).forEach( ( el ) => {
		el.hidden = false;
	} );

	const send = async ( file ) => {
		let offset = now().status === 'receiving' ? Number( now().received ) : 0;
		while ( offset < file.size && ! cancelled ) {
			const data = await ask( 'upload', { part: file.slice( offset, offset + PART ), offset, total: file.size } );
			if ( data.status !== 'receiving' ) {
				return;
			}
			offset = data.received;
		}
	};

	const goOn = async ( what, status ) => {
		do {
			await ask( what );
		} while ( now().status === status && ! cancelled );
	};

	const actions = {
		link: async () => {
			await ask( 'link', { link: state.querySelector( '#mmi-site-restore-link' ).value } );
			await goOn( 'fetch', 'receiving' );
		},
		own: () => ask( 'own', { package: state.querySelector( '#mmi-site-restore-own' ).value } ),
		again: () => ask( 'again' ),
		fetch: () => goOn( 'fetch', 'receiving' ),
		start: async () => {
			await ask( 'start', { confirm: state.querySelector( '#mmi-site-restore-confirm' ).value } );
			await goOn( 'step', 'running' );
		},
		step: () => goOn( 'step', 'running' ),
		// The server deletes a finished restore's old site only for a page that showed it as finished.
		clear: async ( seen = now().status ) => {
			do {
				await ask( 'clear', { seen } );
			} while ( now().status !== 'none' );
		},
		undo: async () => {
			await ask( 'undo' );
			working = false; // or the browser asks whether to leave
			window.location.reload(); // the old site's own sign-in
		},
	};

	state.addEventListener( 'change', ( event ) => {
		if ( event.target.type === 'file' && event.target.files[ 0 ] ) {
			const file = event.target.files[ 0 ];
			work( () => send( file ) );
		}
	} );

	state.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		if ( 'reload' in button.dataset ) {
			window.location.reload();
			return;
		}
		const what = button.dataset.do;
		if ( button.dataset.ask && button.dataset.armed !== '1' ) {
			const label = button.textContent;
			button.dataset.armed = '1';
			button.textContent = button.dataset.ask;
			setTimeout( () => {
				button.dataset.armed = '';
				button.textContent = label;
			}, ARM_MS );
			return;
		}
		if ( working && what === 'clear' ) {
			cancelled = now().status;
			button.disabled = true;
			button.textContent = 'Cancelling…';
			return;
		}
		button.disabled = true;
		work( actions[ what ] ).finally( () => {
			button.disabled = false;
		} );
	} );

	window.addEventListener( 'beforeunload', ( event ) => {
		if ( working ) {
			event.preventDefault();
		}
	} );

	offerToGoOn();
}() );
