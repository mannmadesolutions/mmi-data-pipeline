/**
 * A section that follows a job on the server (MMI_Step_Job): Restore, Content export, Content import. It asks for one
 * thing at a time and shows what the server rendered, until the job is over. A page can be closed and opened again.
 *
 * mmiStepJob( { section, config, actions } )
 *   section  element with .mmi-job-state (holding one [data-status] element) and .mmi-job-notice
 *   config   ajaxUrl, action, nonce, part
 *   actions  ( tools ) => { name: function }, for buttons with data-do="name"; tools: ask, goOn, send, state, now, leave
 *   late     what to say when Cancel came after the job had finished
 */
window.mmiStepJob = ( { section, config, actions: makeActions, late } ) => {
	const PART = Number( config.part ); // WordPress hands numbers over as text
	const RETRIES = 4;
	const RETRY_MS = 3000;
	const ARM_MS = 5000;
	const FAILED = 'The connection dropped. Check it, then press Go on.';

	const state = section.querySelector( '.mmi-job-state' );
	const notice = section.querySelector( '.mmi-job-notice' );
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
			Object.entries( { action: config.action, nonce: config.nonce, do: what, ...data } ).forEach( ( [ key, value ] ) => body.append( key, value ) );
			let json = null;
			try {
				const response = await fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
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

	/** What the server knows a file by, so one that arrived isn't sent again. */
	const markOf = ( file ) => `${ file.size }-${ file.name.toLowerCase().replace( /[^a-z0-9]/g, '' ) }`;

	/** Sends $files one after another, in parts the host accepts, from where an earlier try stopped. */
	const send = async ( files ) => {
		const here = new Set( ( now().marks || '' ).split( ' ' ) );
		const begun = Number( now().received ) > 0 ? Number( now().total ) : -1;
		const left = files.filter( ( file ) => ! here.has( markOf( file ) ) ).sort( ( a, b ) => ( b.size === begun ) - ( a.size === begun ) );
		for ( const file of left ) {
			let offset = now().status === 'receiving' ? Number( now().received ) : 0;
			while ( offset < file.size && ! cancelled ) {
				const data = await ask( 'upload', { part: file.slice( offset, offset + PART ), offset, total: file.size, mark: markOf( file ) } );
				if ( data.status !== 'receiving' ) {
					return;
				}
				if ( data.received === 0 ) {
					break; // it is whole, and was put with the others
				}
				offset = data.received;
			}
		}
	};

	/** Asks for $what as long as the job is in $status. */
	const goOn = async ( what, status, data = {} ) => {
		while ( now().status === status && ! cancelled ) {
			await ask( what, data );
		}
	};

	const leave = () => {
		working = false; // or the browser asks whether to leave
		window.location.reload();
	};

	const actions = {
		// Clearing a finished job can delete more than its files: the server does so only for a page that showed it as finished.
		clear: async ( seen = now().status ) => {
			do {
				await ask( 'clear', { seen } );
			} while ( now().status !== 'none' );
		},
		...makeActions( { ask, goOn, send, state, now, leave } ),
	};

	const offerToGoOn = () => state.querySelectorAll( '.mmi-job-resume' ).forEach( ( el ) => {
		el.hidden = false;
	} );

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
				say( late );
			} else if ( seen ) {
				await work( () => actions.clear( seen ) );
			}
			offerToGoOn();
		}
	};

	state.addEventListener( 'change', ( event ) => {
		if ( event.target.type === 'file' && event.target.files[ 0 ] ) {
			const files = [ ...event.target.files ];
			work( () => actions.upload( files ) );
		}
	} );

	section.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button' );
		if ( ! button || ! ( 'reload' in button.dataset || button.dataset.do ) ) {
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
		work( () => actions[ what ]( undefined, button ) ).finally( () => {
			button.disabled = false;
		} );
	} );

	window.addEventListener( 'beforeunload', ( event ) => {
		if ( working ) {
			event.preventDefault();
		}
	} );

	offerToGoOn();
};
