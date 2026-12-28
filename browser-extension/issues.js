/**
 * What a layout's commit waits on, in the panel's review of it (owner 2026-12-28: "The user needs to see an accurate summary
 * of affected products upon click … or the user should be allowed to remedy them straight away from the alert notice"). It
 * was a sentence naming one page and saying to pick a bigger area, whatever the cause: on airmusictech.com the pictures left
 * out were a slider's arrows and artists' portraits, and the features left out were system requirements.
 *
 * The server checks every page of the layout, a step per ask (ExtBridge::layoutmap() op issues, LayoutMaps::issues()). Each
 * part it finds something left out of is a card: how many pages and products, which pick does it, what is left out, and the
 * ways to settle it here:
 * - Pictures: every one left out, with the ones that are most likely not the product's chosen already and why on each
 *   (PictureHints: a slider's button, a testimonial's portrait, a drawing, a tiny icon, one that repeats), marked "not product
 *   pictures" in one press, with Undo. The list of pages shows each page's own, the same toggles, beside what the pick takes there.
 * - Open a page with the picker on the part that causes it, the saved pick kept and added to (`fix`), so the other pages keep
 *   what they have.
 * - Switch that part to the general reader, or mark an optional part as not on this layout.
 * - The list of its pages, the largest loss first, each with our products on it.
 * A part marked not on the layout is listed under them as settled: it holds nothing.
 *
 * panel.js draws the sheet round this and hands it its helpers (`ui`). Text is drawn as text.
 */
( function () {
	'use strict';

	const REQUIRED = [ 'pictures', 'description' ]; // LayoutMaps::REQUIRED: these can't be marked as not on a layout here
	const BUSY_MS = 5000; // the server is busy: asked again this much later
	const LINES = 4; // lines of text shown of what a page loses, before its list is opened
	const MESSAGES = {
		checking: 'Checking every page: %n of %t…',
		reading: 'Looking at what is left out…',
		waiting: 'The server is busy, so the check waits for it: %n of %t pages checked. It goes on by itself.',
		partial: 'So far, from %n of %t pages:',
		clear: 'Checked on all %t pages: this map leaves out nothing that is needed.',
		busy: 'The check stopped: %w',
		retry: 'Try again',
		chip: '%p · %q',
		pages: [ '1 page', '%n pages' ],
		products: [ '1 product', '%n products' ],
		picsHead: 'Left out by the pick. Choose the ones that aren’t pictures of the product.',
		picsWhy: [ '1 is chosen already, with the reason on it. Check it before you mark it.', '%n are chosen already, with the reason on each. Check them before you mark them.' ],
		rowLeft: 'Left out here:',
		rowTakes: 'The pick takes:',
		picOn: [ 'on 1 page', 'on %n pages' ],
		picLabel: 'Not a product picture: %u',
		markN: [ 'Mark 1 as not a product picture', 'Mark %n as not product pictures' ],
		markNone: 'Choose pictures to mark',
		all: 'Choose all',
		none: 'Choose none',
		markNote: 'It counts for the whole site. What your products already have stays.',
		marking: 'Marking…',
		undo: 'Undo',
		leftHead: 'Left out on %u:',
		fixHere: 'Add to the %p pick on this page',
		fixOn: 'Add to the %p pick on a page that needs it',
		pickInstead: 'Pick %p instead',
		reader: 'Switch %p to Reader',
		notHere: '%p isn’t on %l',
		isHere: 'It is on %l’s pages',
		list: [ 'List the page', 'List the %n pages' ],
		hide: 'Hide the list',
		fixRow: 'Fix it here',
		change: '%a → %b %u',
		gone: 'not found by the pick',
		noProducts: 'none of your products',
	};
	const CSS = `
		.is { margin: 0 0 14px; }
		.is .gr { padding: 12px 14px; }
		.is .gr p.fix { font-weight: 500; }
		.is .pcs { display: grid; grid-template-columns: repeat(auto-fill, minmax(92px, 1fr)); gap: 8px; max-height: 268px; margin: 8px 0; padding: 2px; overflow-y: auto; }
		.is .pl .pcs { max-height: none; margin: 4px 0 6px; padding: 0; overflow: visible; }
		.is .pl .pcs button { padding: 3px; }
		.is .pcs .why { display: block; font-weight: 600; }
		.is .pcs .took { padding: 4px; border: 2px solid #1a7f37; border-radius: 6px; background: #fff; }
		.is .pcs .took img { margin: 0; }
		.is .pl .ph { margin-top: 6px; color: #3c434a; font-size: 12.5px; }
		.is .pcs button { position: relative; padding: 4px; border: 2px solid #dcdcde; border-radius: 6px; background: #fff; color: #50575e; font: inherit; font-size: 11.5px; line-height: 1.3; text-align: center; cursor: pointer; }
		.is .pcs button:hover { border-color: #8c8f94; }
		.is .pcs button[aria-pressed="true"] { border-color: #a12224; background: #fcf0f1; color: #a12224; font-weight: 600; }
		.is .pcs button[aria-pressed="true"]::after { content: "×"; position: absolute; top: 2px; right: 4px; width: 18px; height: 18px; border-radius: 50%; background: #a12224; color: #fff; font-size: 14px; line-height: 17px; }
		.is .pcs img { display: block; width: 100%; height: 72px; margin: 0 0 3px; object-fit: contain; border-radius: 3px; background: #c3c4c7; } /* mid grey: a white icon and a dark one both show */
		.is .lo { margin: 6px 0 0; padding: 8px 10px; border-radius: 4px; background: #f6f7f7; color: #3c434a; font-size: 13px; }
		.is .lo ul { margin: 3px 0 0; padding: 0 0 0 16px; }
		.is .do { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; margin-top: 10px; }
		.is .do .nt { flex-basis: 100%; color: #50575e; font-size: 12.5px; }
		.is .pl { max-height: 320px; overflow-y: auto; }
		.is .pl .pt a { min-width: 0; overflow-wrap: anywhere; color: var(--mmi-accent); }
		.is .pl .pt span { flex: none; color: #50575e; }
		.is .pl .who { margin-top: 1px; color: #50575e; font-size: 12.5px; }
	`;

	function create( ui ) {
		const { el, act, ask, reading, working, answered, notice, spinning, redraw, counted, sameSite, link } = ui;
		const short = ( path ) => String( path || '' ).replace( /^[^/]+/, '' ) || '/';
		const put = ( text, map ) => Object.entries( map ).reduce( ( t, [ k, v ] ) => t.split( '%' + k ).join( String( v ) ), text );
		const here = ( u ) => {
			try {
				const a = new URL( u );
				return sameSite( u ) && a.pathname.replace( /\/$/, '' ) === location.pathname.replace( /\/$/, '' );
			} catch ( e ) {
				return false;
			}
		};
		const button = ( cls, text, run ) => {
			const b = el( 'button', cls, text );
			b.type = 'button';
			b.addEventListener( 'click', () => run( b ) );
			return b;
		};
		const base = ( r ) => ( { type: 'layoutmap', url: location.href, layout: r.m.i, key: r.m.key || '' } );

		/** Asks until every page is checked; what is found so far shows meanwhile. A newer look, or another review, ends this one. */
		async function start( r ) {
			const s = r.issues = { data: null, busy: true, error: '', chosen: ( r.issues || {} ).chosen || {}, open: ( r.issues || {} ).open || {}, marked: ( r.issues || {} ).marked || null };
			redraw( r );
			for ( let left = 200; left > 0; left-- ) { // a step checks at least one page: this ends whatever the server says
				const res = await reading( { ...base( r ), op: 'issues' } );
				if ( r.issues !== s ) {
					return;
				}
				if ( ! res || ! res.ok ) {
					s.busy = false;
					s.error = ( res && res.data && res.data.message ) || ui.failed;
					redraw( r );
					return;
				}
				s.data = res.data;
				if ( ! res.data.more ) {
					break;
				}
				redraw( r );
				if ( res.data.busy ) {
					do {
						await new Promise( ( go ) => window.setTimeout( go, ui.busyMs || BUSY_MS ) );
					} while ( document.hidden && r.issues === s );
					if ( r.issues !== s || ! ui.open( r ) ) {
						return;
					}
				}
			}
			s.busy = false;
			redraw( r );
		}

		/** Opens $row's page (or stays on it) with the picker on $part, for this layout. keep: the saved pick stays and is added to. */
		const pickOn = ( row, part, keep, b ) => act( here( row.url ) ? { kind: 'map', part, scope: 'layout', fix: keep } : { kind: 'gopick', url: row.url, part, scope: 'layout', fix: keep }, b );

		/** Whether a picture is chosen: what the person said, else the ones with a reason (PictureHints). */
		const chosen = ( s, x ) => ( x.url in s.chosen ? s.chosen[ x.url ] : !! x.why );

		const thumb = ( url ) => {
			const img = el( 'img' );
			img.src = url;
			img.alt = '';
			img.loading = 'lazy';
			img.referrerPolicy = 'no-referrer';
			return img;
		};

		/** A left-out picture as a toggle. In the list of all and on its page's row it is one choice: say() shows it on both. */
		function toggle( s, x, say, caption ) {
			const b = button( '', '', () => {
				s.chosen[ x.url ] = ! chosen( s, x );
				say();
			} );
			b.dataset.pic = x.url;
			b.setAttribute( 'aria-pressed', String( chosen( s, x ) ) );
			b.setAttribute( 'aria-label', put( MESSAGES.picLabel, { u: x.url } ) );
			b.title = x.url;
			b.append( thumb( x.url ) );
			if ( x.why ) {
				b.append( el( 'span', 'why', x.why ) );
			}
			b.append( document.createTextNode( caption || '' ) );
			return b;
		}

		/** The pictures a pick leaves out, each a toggle, and the mark. A choice is shown in place: a redraw sent the list back to its top. */
		function pictures( r, s, p, card ) {
			const list = p.pictures || [];
			if ( ! list.length ) {
				return { nodes: [], say: () => {} };
			}
			const picked = () => list.filter( ( x ) => chosen( s, x ) ).map( ( x ) => x.url );
			const go = button( 'b pr mark', '', ( b ) => mark( r, s, picked(), false, b ) );
			const all = button( 'lk', '', () => {
				const every = picked().length === list.length;
				list.forEach( ( x ) => {
					s.chosen[ x.url ] = ! every;
				} );
				say();
			} );
			const say = () => {
				const n = picked().length;
				go.textContent = n ? counted( MESSAGES.markN, n ) : MESSAGES.markNone;
				go.disabled = ! n || ( s.busy && ! s.data.busy ); // waiting for a busy server, what is found so far can be settled
				all.textContent = n === list.length ? MESSAGES.none : MESSAGES.all;
				const on = new Set( picked() );
				card.querySelectorAll( '[data-pic]' ).forEach( ( b ) => b.setAttribute( 'aria-pressed', String( on.has( b.dataset.pic ) ) ) );
			};
			const grid = el( 'div', 'pcs' );
			grid.dataset.keep = 'pictures'; // panel.js: where it is scrolled to stays through a redraw
			grid.append( ...list.map( ( x ) => toggle( s, x, say, counted( MESSAGES.picOn, x.pages ) ) ) );
			const row = el( 'div', 'do' );
			row.append( go, all, el( 'div', 'nt', MESSAGES.markNote ) );
			say();
			const why = list.filter( ( x ) => x.why ).length;
			return { nodes: [ el( 'p', '', MESSAGES.picsHead + ( why ? ' ' + counted( MESSAGES.picsWhy, why ) : '' ) ), grid, row ], say };
		}

		/** A page's own pictures on its row: the ones left out there, as the same toggles, and what the pick takes. */
		function rowPictures( s, p, x, say ) {
			const by = new Map( ( p.pictures || [] ).map( ( q ) => [ q.url, q ] ) );
			const left = ( x.left || [] ).filter( ( u ) => by.has( u ) );
			const out = [];
			const grid = ( head, tiles ) => {
				const g = el( 'div', 'pcs' );
				g.append( ...tiles );
				out.push( el( 'div', 'ph', head ), g );
			};
			if ( ( x.takes || [] ).length ) {
				grid( MESSAGES.rowTakes, x.takes.map( ( u ) => {
					const t = el( 'div', 'took' );
					t.title = u;
					t.append( thumb( u ) );
					return t;
				} ) );
			}
			if ( left.length ) {
				grid( MESSAGES.rowLeft, left.map( ( u ) => toggle( s, by.get( u ), say ) ) );
			}
			return out;
		}

		/** Marks pictures as not the product's, or takes that back, then checks the pages again. */
		async function mark( r, s, urls, undo, b ) {
			const res = await working( b, MESSAGES.marking, () => ask( { ...base( r ), op: 'skippics', pictures: urls, undo: undo ? 1 : 0, product: ui.product(), drill: ui.drill() } ) );
			if ( ! res || ! res.ok ) {
				answered( res );
				return;
			}
			s.marked = undo ? null : { urls, text: res.data.message || '' };
			answered( res ); // the panel as it is now; this sheet stays open over it
			if ( ! res.data.dry ) {
				start( r );
			} else {
				redraw( r );
			}
		}

		/** What a page loses, in its own words. */
		function leftOut( row, max ) {
			const lines = ( row.left || [] ).slice( 0, max );
			if ( ! lines.length ) {
				return null;
			}
			const box = el( 'div', 'lo', put( MESSAGES.leftHead, { u: short( row.path ) } ) );
			const ul = el( 'ul' );
			lines.forEach( ( t ) => ul.append( el( 'li', '', t ) ) );
			box.append( ul );
			return box;
		}

		/** The pages of an issue: address, what changes, our products there, and the picker opened on it. */
		function pageList( s, p, part, keep, say ) {
			const ul = el( 'ul', 'pl' );
			ul.dataset.keep = 'pages-' + p.part;
			p.rows.forEach( ( x ) => {
				const li = el( 'li' );
				const top = el( 'div', 'pt' );
				top.append( sameSite( x.url ) ? link( 'a', '', short( x.path ), x.url ) : el( 'b', '', x.path ), el( 'span', '', p.unit ? put( MESSAGES.change, { a: x.was, b: x.now, u: p.unit } ) : MESSAGES.gone ) );
				li.append( top, el( 'div', 'who', x.products.map( ( q ) => `${ q.title } #${ q.id }` ).join( ' · ' ) || MESSAGES.noProducts ) );
				if ( p.part === 'pictures' ) {
					li.append( ...rowPictures( s, p, x, say ) );
				} else if ( ( x.left || [] ).length ) {
					li.append( leftOut( x, LINES ) );
				}
				if ( part && sameSite( x.url ) ) {
					li.append( button( 'lk', MESSAGES.fixRow, ( b ) => pickOn( x, part, keep, b ) ) );
				}
				ul.append( li );
			} );
			return ul;
		}

		/** One part's card. $held: the commit waits on it; else it is settled, and only says so. */
		function card( r, s, p, held ) {
			const box = el( 'div', 'gr ' + ( held ? 'look' : 'same' ) );
			box.dataset.part = p.part;
			const hd = el( 'div', 'gh' );
			hd.append( el( 'b', '', p.label ), el( 'span', 'chip ' + ( held ? 'review' : 'same' ), put( MESSAGES.chip, { p: counted( MESSAGES.pages, p.pages ), q: counted( MESSAGES.products, p.products ) } ) ) );
			box.append( hd, el( 'p', '', p.text ) );
			const cause = p.cause || p.part;
			const by = p.by || p.label;
			const name = r.m.name;
			let say = () => {};
			if ( held ) {
				box.append( el( 'p', 'fix', p.do ) );
				if ( p.part === 'pictures' ) {
					const pics = pictures( r, s, p, box );
					say = pics.say;
					box.append( ...pics.nodes );
				}
			}
			const sample = p.part === 'pictures' ? null : leftOut( p.rows.find( here ) || p.rows[ 0 ] || {}, LINES );
			if ( sample ) {
				box.append( sample );
			}
			const row = el( 'div', 'do' );
			if ( held ) {
				const at = p.rows.find( ( x ) => here( x.url ) ) || p.rows.find( ( x ) => sameSite( x.url ) );
				if ( ! REQUIRED.includes( p.part ) ) {
					row.append( button( 'b', put( MESSAGES.notHere, { p: p.label, l: name } ), ( b ) => act( { kind: 'layoutnone', layout: r.m.i, key: r.m.key || '', part: p.part }, b ).then( () => start( r ) ) ) );
				}
				if ( at ) {
					row.append( button( 'b', put( here( at.url ) ? MESSAGES.fixHere : MESSAGES.fixOn, { p: by } ), ( b ) => pickOn( at, cause, true, b ) ) );
					if ( cause !== p.part ) {
						row.append( button( 'b', put( MESSAGES.pickInstead, { p: p.label } ), ( b ) => pickOn( at, p.part, false, b ) ) );
					}
				}
				if ( p.whose && ! r.m.key ) { // the switch acts on the layout of the page it is pressed on
					row.append( button( 'lk', put( MESSAGES.reader, { p: by } ), ( b ) => act( { kind: 'reader', part: cause }, b ).then( () => start( r ) ) ) );
				}
			} else {
				row.append( button( 'lk', put( MESSAGES.isHere, { l: name } ), ( b ) => act( { kind: 'layoutnone', layout: r.m.i, key: r.m.key || '', part: p.part, undo: 1 }, b ).then( () => start( r ) ) ) );
			}
			const open = !! s.open[ p.part ];
			const all = button( 'lk', open ? MESSAGES.hide : counted( MESSAGES.list, p.rows.length ), () => {
				s.open[ p.part ] = ! open;
				redraw( r );
			} );
			all.setAttribute( 'aria-expanded', String( open ) );
			row.append( all );
			box.append( row );
			if ( open ) {
				box.append( pageList( s, p, held ? cause : '', true, say ) );
			}
			return box;
		}

		/** The review's part of this: the check's progress, a card per part it waits on, then the settled ones. */
		function body( r ) {
			const s = r.issues;
			const box = el( 'section', 'is' );
			if ( s.marked ) {
				box.append( notice( 'ok', s.marked.text, { label: MESSAGES.undo, run: ( e ) => mark( r, s, s.marked.urls, true, e.currentTarget ) } ) );
			}
			if ( s.error ) {
				box.append( notice( 'error', put( MESSAGES.busy, { w: s.error } ), { label: MESSAGES.retry, run: () => start( r ) } ) );
			}
			const d = s.data;
			if ( s.busy ) {
				box.append( spinning( d && d.busy ? put( MESSAGES.waiting, { n: d.checked, t: d.of } ) : d && d.complete ? MESSAGES.reading : put( MESSAGES.checking, { n: d ? d.checked : 0, t: d ? d.of : r.m.pages } ) ) );
			}
			if ( ! d ) {
				return box;
			}
			const parts = Object.values( d.parts || {} );
			if ( ! d.complete && ! d.busy && parts.length ) {
				box.append( el( 'p', 'gl', put( MESSAGES.partial, { n: d.checked, t: d.of } ) ) );
			}
			if ( ! parts.length && d.complete ) {
				box.append( notice( 'ok', put( MESSAGES.clear, { t: d.checked } ) ) );
			}
			box.append( ...parts.map( ( p ) => card( r, s, p, true ) ), ...Object.values( d.settled || {} ).map( ( p ) => card( r, s, p, false ) ) );
			return box;
		}

		return { start, body };
	}

	window.__mmiExtIssues = { CSS, create };
}() );
