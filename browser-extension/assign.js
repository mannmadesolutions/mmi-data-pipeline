/**
 * The panel's Products and pages sheet, on any page of a maker's site (owner 2026-12-25: on a vendor's base URL "offer to the
 * user a UI to assign and manage products from the base URL to the vendor URLs which should be scanned at that point"): the
 * brand's products beside the site's own pages. A product with no page gets the page that names it best, ticked when it is a
 * sure match; any product's page can be chosen from the site's list or pasted; Save links the ticked ones together, and the
 * sheet follows each page as it is read.
 *
 * The server lists, matches, saves and follows (ExtBridge::assign(), PageAssign, PageRead); panel.js draws the sheet round this
 * and hands it its helpers (`ui`). A row is changed in place, never the whole sheet: an answer coming in while a person types
 * takes nothing from them. Text is drawn as text.
 */
( function () {
	'use strict';

	const ASSIGN = { page: 50, links: 500, listMs: 3000, listTries: 100, readMs: 3000, lostTries: 5 }; // page: PageAssign::MAX_AT_ONCE
	const MESSAGES = {
		title: 'Products and pages on %h',
		sub: 'Which page of the site each of your products has. Choose or paste a page, tick it, and save them together.',
		listing: 'Reading the site’s list of pages…',
		listingN: 'Reading the site’s list of pages: %n so far…',
		slow: 'The site’s list is taking long to read. Try again in a few minutes: it carries on from where it got to.',
		found: '%p pages found on the site.',
		foundHere: '%p pages found, from this page’s own links: the site publishes no list the store could read. For more, open the site’s page that lists its products and come back here.',
		foundNone: 'No pages found: the site publishes no list the store could read, and this page links to none. Open the site’s page that lists its products, or paste addresses below.',
		blocked: 'The site refuses the store’s server, so pages linked here can’t be read from there. Send this site reads them through your browser.',
		send: 'Send this site',
		again: 'Read the list again',
		more: 'Only the first %n products by title are listed.',
		views: { without: 'No page', linked: 'Has a page', none: 'No maker page', all: 'All products', free: 'Pages with no product' },
		find: 'Find a product by title or #ID',
		empty: { without: 'Every product has a page, or is marked as having none.', linked: 'No product has a page yet.', none: 'No product is marked as having no maker page.', all: 'The brand has no products.', free: 'Every page found is some product’s.' },
		emptyFind: 'No product here matches “%q”.',
		pageOf: 'The page of %t',
		tick: 'Save the page of %t',
		choose: 'Choose or paste its page',
		looking: 'Looking for its page…',
		match: 'Suggested: %m. Ticked, since the names agree.',
		maybe: 'Suggested: %m. Check it, then tick it.',
		noMatch: 'No page found names it.',
		replaces: 'Replaces %u',
		unsure: 'Not confirmed: its page was never checked by a person.',
		linked: 'Linked',
		noPage: 'No page',
		none: 'No maker page',
		draft: 'Not published',
		open: 'Open',
		seek: 'Find it on the site',
		seekHelp: 'Opens the site in a new tab with this product in hand: the panel offers each page you open there for it.',
		markNone: 'The maker has no page for it',
		markGo: 'Click again to remove its page',
		unmark: 'It has one after all',
		putBack: 'Put its page back',
		soldOut: 'No maker page for the %n out of stock',
		soldOutGo: 'Mark %n products? Click again',
		save: [ 'Save %n page', 'Save %n pages' ],
		saveNone: 'Nothing ticked',
		saving: 'Saving…',
		note: 'Saved pages are read at once, and the site’s layouts are grouped from them.',
		undo: 'Undo',
		undoing: 'Putting back…',
		reading: 'Reading the pages: %d of %n done',
		waits: 'Waiting to be read',
		waitsLoad: ' The server is busy, so they wait for it.',
		read: [ 'The page is read.', 'All %n pages are read.' ],
		readSome: '%b of %n pages couldn’t be read: their rows say why.',
		lost: 'Lost touch with the store, so this no longer follows the reads. They go on there.',
		close: 'Close',
		prev: '‹ Previous',
		next: 'Next ›',
		pageAt: '%a–%b of %n',
		failed: 'The store didn’t answer. Try again.',
	};
	const VIEWS = [ 'without', 'linked', 'none', 'all', 'free' ];

	const CSS = `
		.as-top { margin: 0 0 10px; color: #3c434a; font-size: 13px; }
		.as-top .lk { font-size: 13px; }
		.as-v { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 10px; }
		.as-v button { min-height: 28px; padding: 0 10px; border: 1px solid #c3c4c7; border-radius: 14px; background: #fff; color: #1d2327; font: inherit; font-size: 13px; cursor: pointer; }
		.as-v button[aria-pressed="true"] { border-color: var(--mmi-accent); background: var(--mmi-accent-tint); color: var(--mmi-accent-ink); font-weight: 600; }
		.as-q, .as-f input { box-sizing: border-box; min-height: 32px; padding: 4px 8px; border: 1px solid #8c8f94; border-radius: 4px; background: #fff; color: #1d2327; font: inherit; font-size: 13px; }
		.as-q { width: 100%; }
		.as-q:focus-visible, .as-f input:focus-visible, .as-r > input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.as-r { display: grid; grid-template-columns: 18px minmax(0, 1fr); gap: 0 10px; }
		.as-r > input { width: 16px; height: 16px; margin: 3px 0 0; accent-color: var(--mmi-accent); }
		.as-r > input:disabled { opacity: .35; }
		.as-r.on { background: var(--mmi-accent-soft); }
		.as-f { display: flex; gap: 10px; align-items: center; margin-top: 6px; }
		.as-f input { flex: 1; min-width: 0; }
		.as-f a { flex: none; color: var(--mmi-accent); font-size: 13px; text-decoration: none; }
		.as-f a[hidden] { display: none; }
		.as-r .err { color: #a12224; }
		.as-r .spin { margin-right: 6px; }
		.as-p { display: flex; align-items: center; gap: 10px; margin-top: 12px; font-size: 13px; }
		.as-g { margin: 0 0 12px; padding: 8px 10px; border-radius: 6px; background: #f6f7f7; font-size: 13px; }
		.as-g progress { display: block; width: 100%; height: 8px; margin-top: 6px; accent-color: var(--mmi-accent); }
	`;

	/** An address as the same page is compared: no scheme, www., query, anchor or closing slash (PageAssign::pages()). */
	const keyOf = ( u ) => String( u || '' ).toLowerCase().replace( /[?#].*$/, '' ).replace( /^https?:\/\/(www\.)?/, '' ).replace( /\/+$/, '' );
	const short = ( u ) => String( u || '' ).replace( /^https?:\/\/(www\.)?/i, '' );
	const isUrl = ( u ) => /^https?:\/\/[^\s/]+\.[^\s]+$/i.test( u );
	/** Fills a message's %x placeholders; a function, so a title holding "$&" stays as it is. */
	const say = ( text, map ) => Object.entries( map ).reduce( ( t, [ k, v ] ) => t.replace( '%' + k, () => String( v ) ), text );
	const count = ( words, n ) => say( words[ n === 1 ? 0 : 1 ], { n } );

	/** @param ui panel.js's helpers: el, act, ask, reading, working, notice, redraw, open( review ), changed(), hide */
	function create( ui ) {
		const { el } = ui;
		const send = ( op, more ) => Object.assign( { type: 'assign', url: location.href, op }, more || {} );
		const wrong = ( res ) => ( res && res.data && res.data.message ) || MESSAGES.failed;
		const pause = ( ms ) => new Promise( ( go ) => window.setTimeout( go, ms ) );
		const button = ( cls, text, run ) => {
			const b = el( 'button', cls, text );
			b.type = 'button';
			b.addEventListener( 'click', () => run( b ) );
			return b;
		};

		/** The open page's links to its own site: with no list the server can read, they are the pages there are. */
		function linksHere() {
			const site = location.hostname.replace( /^www\./, '' );
			const out = new Set();
			for ( const a of document.querySelectorAll( 'a[href]' ) ) {
				if ( /^https?:$/.test( a.protocol ) && a.hostname.replace( /^www\./, '' ) === site && a.pathname !== '/' ) {
					out.add( a.origin + a.pathname );
				}
				if ( out.size >= ASSIGN.links ) {
					break;
				}
			}
			return [ ...out ];
		}

		/* ── What the sheet holds (r.a) ──────────────────────────────── */

		const blank = () => ( {
			rows: [], pages: [], links: linksHere(), info: {}, view: '', q: '', at: 0,
			pick: new Map(),    // product → the address in its field, when it isn't the one it has
			tick: new Set(),    // products whose address is saved next
			match: new Map(),   // product → its suggestion, or null once looked for and not found
			reads: new Map(),   // product → { state, kind, word }: its page being read
			errors: new Map(),  // product → why its address wasn't saved
			saved: [],          // products saved last, for Undo
			nodes: new Map(),   // product → its row on screen
			parts: {},
			following: false,
		} );
		const inView = {
			without: ( x ) => ! x.url && ! x.none,
			linked: ( x ) => !! x.url,
			none: ( x ) => x.none,
			all: () => true,
		};
		const freePages = ( a ) => {
			const used = new Set( a.rows.filter( ( x ) => x.url ).map( ( x ) => keyOf( x.url ) ) );
			return a.pages.filter( ( p ) => ! used.has( keyOf( p.url ) ) );
		};
		const many = ( a, v ) => ( v === 'free' ? freePages( a ).length : a.rows.filter( inView[ v ] ).length );
		const unsaved = ( a ) => a.rows.filter( ( x ) => a.tick.has( x.id ) && isUrl( a.pick.get( x.id ) || '' ) );

		/** Reads the site's list (in steps on a large site), then draws. `fresh`: read again from the start. */
		async function start( r, fresh ) {
			const a = r.a = r.a && ! fresh ? r.a : blank();
			r.busy = MESSAGES.listing;
			r.error = '';
			ui.redraw( r );
			for ( let i = 0; i < ASSIGN.listTries && ui.open( r ); i++ ) {
				const res = await ui.reading( send( 'list', { links: a.links, fresh: fresh && ! i ? 1 : 0 } ) );
				if ( r.a !== a ) {
					return; // started again meanwhile
				}
				if ( ! res || ! res.ok ) {
					r.busy = '';
					r.error = wrong( res );
					ui.redraw( r );
					return;
				}
				if ( ! res.data.pending ) {
					a.rows = res.data.rows || [];
					a.pages = res.data.pages || [];
					a.info = res.data;
					a.view = many( a, 'without' ) ? 'without' : 'linked';
					r.busy = '';
					r.ready = true;
					ui.redraw( r );
					return;
				}
				r.busy = res.data.read ? say( MESSAGES.listingN, { n: res.data.read } ) : MESSAGES.listing;
				ui.redraw( r );
				await pause( ASSIGN.listMs );
			}
			r.busy = '';
			r.error = MESSAGES.slow;
			ui.redraw( r );
		}

		/** The suggestions for the products on screen that have no page, asked once each, all in one request. */
		async function suggest( r, rows ) {
			const a = r.a;
			const ids = rows.filter( ( x ) => inView.without( x ) && ! a.match.has( x.id ) ).map( ( x ) => x.id );
			if ( ! ids.length ) {
				return;
			}
			ids.forEach( ( id ) => a.match.set( id, undefined ) ); // under way
			const res = await ui.reading( send( 'match', { products: ids, links: a.links } ) );
			const got = ( res && res.ok && res.data.matches ) || {};
			ids.forEach( ( id ) => {
				const m = got[ id ] || null;
				a.match.set( id, m );
				if ( m && ! a.pick.has( id ) ) { // an address typed meanwhile stays
					a.pick.set( id, m.url );
					if ( m.sure ) {
						a.tick.add( id );
					}
				}
				refresh( r, id );
			} );
			if ( ! res || ! res.ok ) {
				ids.forEach( ( id ) => a.match.delete( id ) ); // asked again when the list is next drawn
				tell( r, 'error', wrong( res ) );
			}
			totals( r );
		}

		/* ── Drawing ─────────────────────────────────────────────────── */

		/** The message above the list; an earlier one goes. */
		function tell( r, kind, text, b ) {
			r.a.parts.said.replaceChildren( ...( text ? [ ui.notice( kind, text, b ) ] : [] ) );
		}

		/** A row as things stand: its chip, what is said under its field, its links. The field keeps what is typed in it. */
		function refresh( r, id ) {
			const a = r.a;
			const n = a.nodes.get( id );
			const x = a.rows.find( ( y ) => y.id === id );
			if ( ! n || ! x ) {
				return;
			}
			const pick = a.pick.get( id );
			const now = pick !== undefined ? pick : x.url;
			if ( n.field.value !== now && ! n.field.matches( ':focus' ) ) {
				n.field.value = now;
			}
			const can = pick !== undefined && isUrl( pick );
			n.tick.disabled = ! can;
			n.tick.checked = can && a.tick.has( id );
			n.row.classList.toggle( 'on', n.tick.checked );
			n.go.hidden = ! isUrl( now );
			n.go.href = isUrl( now ) ? now : '#';

			const read = a.reads.get( id );
			const chip = read && read.state === 'done' ? [ read.kind, read.word ] : x.url ? [ x.ok ? 'ok' : 'review', MESSAGES.linked ] : x.none ? [ '', MESSAGES.none ] : [ 'missing', MESSAGES.noPage ];
			n.chip.className = 'chip ' + chip[ 0 ];
			n.chip.textContent = chip[ 1 ];

			const m = a.match.get( id );
			const line = el( 'div', 'v' );
			if ( a.errors.has( id ) ) {
				line.classList.add( 'err' );
				line.textContent = a.errors.get( id );
			} else if ( read && read.state !== 'done' ) {
				line.append( el( 'span', 'spin' ), read.word );
			} else if ( pick === undefined && inView.without( x ) && a.match.has( id ) && m === undefined ) {
				line.append( el( 'span', 'spin' ), MESSAGES.looking );
			} else if ( m && pick === m.url ) {
				line.textContent = say( m.sure ? MESSAGES.match : MESSAGES.maybe, { m: m.name || short( m.url ) } );
			} else if ( can && x.url ) {
				line.textContent = say( MESSAGES.replaces, { u: short( x.url ) } );
			} else if ( pick === undefined && inView.without( x ) && m === null ) {
				line.textContent = MESSAGES.noMatch;
			} else if ( x.url && ! x.ok ) {
				line.textContent = MESSAGES.unsure;
			}
			n.line.replaceChildren( line );
			n.acts.replaceChildren( ...actions( r, x ) );
		}

		/** What else can be decided about a product: find its page by hand, or say the maker has none (and take that back). */
		function actions( r, x ) {
			const a = r.a;
			const change = async ( b, msg, then ) => {
				const res = await ui.working( b, MESSAGES.saving, () => ui.ask( Object.assign( { type: 'mapping', url: location.href, product: x.id }, msg ) ) );
				if ( ! res || ! res.ok ) {
					a.errors.set( x.id, wrong( res ) );
				} else {
					a.errors.delete( x.id );
					if ( ! res.data.dry ) {
						then( res.data );
						ui.changed();
					}
				}
				refresh( r, x.id );
				totals( r );
			};
			const clear = () => {
				a.pick.delete( x.id );
				a.tick.delete( x.id );
				a.reads.delete( x.id );
			};
			if ( x.none ) {
				return [ x.was
					? button( 'lk', MESSAGES.putBack, ( b ) => change( b, { op: 'restore', was: x.was }, () => Object.assign( x, { url: x.was, ok: true, none: false, was: '' } ) ) )
					: button( 'lk', MESSAGES.unmark, ( b ) => change( b, { op: 'haspage', products: [ x.id ] }, () => Object.assign( x, { none: false } ) ) ) ];
			}
			const seek = button( 'lk', MESSAGES.seek, ( b ) => ui.act( { kind: 'hand', op: 'start', url: '', product: x.id, title: x.title }, b ) );
			seek.title = MESSAGES.seekHelp;
			const none = button( 'lk', MESSAGES.markNone, ( b ) => {
				if ( x.url && b.dataset.armed !== '1' ) { // it takes a page away: asked twice
					b.dataset.armed = '1';
					b.textContent = MESSAGES.markGo;
					return;
				}
				change( b, x.url ? { op: 'none' } : { op: 'nopage', products: [ x.id ] }, ( d ) => {
					clear();
					Object.assign( x, { was: d.was || '', url: '', ok: false, none: true } );
				} );
			} );
			return [ seek, none ];
		}

		function rowOf( r, x ) {
			const a = r.a;
			const row = el( 'div', 'lr as-r' );
			row.dataset.id = String( x.id );
			const tick = el( 'input' );
			tick.type = 'checkbox';
			tick.setAttribute( 'aria-label', say( MESSAGES.tick, { t: x.title } ) );
			tick.addEventListener( 'change', () => {
				a.tick[ tick.checked ? 'add' : 'delete' ]( x.id );
				refresh( r, x.id );
				totals( r );
			} );
			const main = el( 'div' );
			const top = el( 'div', 'lt' );
			const chip = el( 'span', 'chip' );
			top.append( el( 'b', '', x.title ), chip );
			const facts = [ '#' + x.id, x.stock ? x.stock.word : '', x.live ? '' : MESSAGES.draft ].filter( Boolean ).join( ' · ' );
			const f = el( 'div', 'as-f' );
			const field = el( 'input' );
			field.type = 'url';
			field.placeholder = MESSAGES.choose;
			field.setAttribute( 'list', 'as-pages' );
			field.setAttribute( 'aria-label', say( MESSAGES.pageOf, { t: x.title } ) );
			field.value = a.pick.has( x.id ) ? a.pick.get( x.id ) : x.url;
			field.addEventListener( 'input', () => {
				const v = field.value.trim();
				a.errors.delete( x.id );
				if ( v === x.url || ( ! v && ! x.url ) ) { // as it was
					a.pick.delete( x.id );
					a.tick.delete( x.id );
				} else {
					a.pick.set( x.id, v );
					a.tick[ isUrl( v ) ? 'add' : 'delete' ]( x.id );
				}
				refresh( r, x.id );
				totals( r );
			} );
			field.addEventListener( 'blur', () => {
				if ( ! field.value.trim() && x.url ) { // emptied: the page it has stays (the maker having none is a button)
					a.pick.delete( x.id );
					refresh( r, x.id );
				}
			} );
			const go = el( 'a', '', MESSAGES.open + ' ↗' );
			go.target = '_blank';
			go.rel = 'noopener';
			f.append( field, go );
			const line = el( 'div' );
			const acts = el( 'div', 'xl' );
			main.append( top, el( 'div', 'v', facts ), f, line, acts );
			row.append( tick, main );
			a.nodes.set( x.id, { row, tick, chip, field, go, line, acts } );
			refresh( r, x.id );
			return row;
		}

		/** The pills' counts and the footer's button follow every change. */
		function totals( r ) {
			const a = r.a;
			a.parts.views.replaceChildren( ...VIEWS.map( ( v ) => {
				const b = button( '', `${ MESSAGES.views[ v ] } (${ many( a, v ) })`, () => {
					a.view = v;
					a.at = 0;
					list( r );
				} );
				b.dataset.view = v;
				b.setAttribute( 'aria-pressed', String( a.view === v ) );
				return b;
			} ) );
			if ( r.save && ! r.saving ) {
				const n = unsaved( a ).length;
				r.save.textContent = n ? count( MESSAGES.save, n ) : MESSAGES.saveNone;
				r.save.disabled = ! n;
			}
		}

		/** The products (or pages) of the chosen view, ASSIGN.page at a time. */
		function list( r ) {
			const a = r.a;
			const box = a.parts.list;
			a.nodes.clear();
			totals( r );
			const q = a.q.trim().toLowerCase();
			const free = a.view === 'free';
			const all = free
				? freePages( a ).filter( ( p ) => ! q || ( p.name + ' ' + p.url ).toLowerCase().includes( q ) )
				: a.rows.filter( inView[ a.view ] ).filter( ( x ) => ! q || x.title.toLowerCase().includes( q ) || '#' + x.id === q || String( x.id ) === q );
			const shown = all.slice( a.at, a.at + ASSIGN.page );
			const out = [];
			if ( ! all.length ) {
				out.push( el( 'p', 'as-top', q ? say( MESSAGES.emptyFind, { q: a.q.trim() } ) : MESSAGES.empty[ a.view ] ) );
			}
			if ( a.view === 'without' ) {
				out.push( ...soldOut( r, shown ) );
			}
			out.push( ...shown.map( ( x ) => {
				if ( ! free ) {
					return rowOf( r, x );
				}
				const row = el( 'div', 'lr' );
				const go = el( 'a', '', short( x.url ) + ' ↗' );
				go.href = x.url;
				go.target = '_blank';
				go.rel = 'noopener';
				const links = el( 'div', 'xl' );
				links.append( go );
				row.append( el( 'b', '', x.name ), links );
				return row;
			} ) );
			if ( all.length > ASSIGN.page ) {
				const bar = el( 'div', 'as-p' );
				const step = ( text, to, on ) => {
					const b = button( 'b', text, () => {
						a.at = to;
						list( r );
						box.scrollIntoView( { block: 'start' } );
					} );
					b.disabled = ! on;
					return b;
				};
				bar.append( step( MESSAGES.prev, a.at - ASSIGN.page, a.at > 0 ), el( 'span', '', say( MESSAGES.pageAt, { a: a.at + 1, b: a.at + shown.length, n: all.length } ) ), step( MESSAGES.next, a.at + ASSIGN.page, a.at + ASSIGN.page < all.length ) );
				out.push( bar );
			}
			box.replaceChildren( ...out );
			if ( ! free ) {
				suggest( r, shown );
				shown.forEach( ( x ) => refresh( r, x.id ) ); // those just asked about say so
			}
		}

		/** One button for the listed products that are out of stock: the maker often took their pages down (owner 2026-12-17). */
		function soldOut( r, shown ) {
			const a = r.a;
			const out = shown.filter( ( x ) => x.stock && x.stock.kind === 'missing' );
			if ( out.length < 2 ) {
				return [];
			}
			return [ button( 'b', say( MESSAGES.soldOut, { n: out.length } ), async ( b ) => {
				if ( b.dataset.armed !== '1' ) {
					b.dataset.armed = '1';
					b.textContent = say( MESSAGES.soldOutGo, { n: out.length } );
					return;
				}
				const res = await ui.working( b, MESSAGES.saving, () => ui.ask( { type: 'mapping', url: location.href, op: 'nopage', products: out.map( ( x ) => x.id ) } ) );
				if ( ! res || ! res.ok ) {
					tell( r, 'error', wrong( res ) );
					return;
				}
				if ( ! res.data.dry ) {
					const done = new Set( res.data.nopage || [] );
					out.filter( ( x ) => done.has( x.id ) ).forEach( ( x ) => {
						x.none = true;
						a.pick.delete( x.id );
						a.tick.delete( x.id );
					} );
					ui.changed();
				}
				list( r );
				tell( r, 'ok', res.data.message || '' );
			} ) ];
		}

		/** The sheet's content, built once per list read; answers change its rows in place. */
		function body( r ) {
			if ( ! r.ready ) {
				return [];
			}
			const a = r.a;
			if ( a.parts.box ) {
				return [ a.parts.box ];
			}
			const p = a.parts;
			p.box = el( 'div' );
			const top = el( 'p', 'as-top', say( ! a.pages.length ? MESSAGES.foundNone : a.info.source === 'page' ? MESSAGES.foundHere : MESSAGES.found, { p: a.pages.length } ) + ' ' );
			top.append( button( 'lk', MESSAGES.again, () => {
				r.ready = false;
				start( r, true );
			} ) );
			p.box.append( top );
			if ( a.info.blocked ) {
				p.box.append( ui.notice( 'warn', MESSAGES.blocked, { label: MESSAGES.send, run: ( e ) => ui.act( { kind: 'send' }, e.currentTarget ) } ) );
			}
			if ( a.info.more ) {
				p.box.append( ui.notice( 'info', say( MESSAGES.more, { n: a.rows.length } ) ) );
			}
			p.said = el( 'div' );
			p.said.setAttribute( 'role', 'status' );
			p.going = el( 'div' );
			p.views = el( 'div', 'as-v' );
			p.views.setAttribute( 'role', 'group' );
			const q = el( 'input', 'as-q' );
			q.type = 'search';
			q.placeholder = MESSAGES.find;
			q.setAttribute( 'aria-label', MESSAGES.find );
			q.addEventListener( 'input', () => {
				a.q = q.value;
				a.at = 0;
				window.clearTimeout( p.wait );
				p.wait = window.setTimeout( () => list( r ), 400 ); // the matches of what is then listed are one request (Server Load)
			} );
			const pages = el( 'datalist' );
			pages.id = 'as-pages';
			a.pages.forEach( ( x ) => {
				const o = el( 'option' );
				o.value = x.url;
				o.label = x.name;
				pages.append( o );
			} );
			p.list = el( 'div' );
			p.box.append( p.said, p.going, p.views, q, pages, p.list );
			list( r );
			return [ p.box ];
		}

		/* ── Saving, and following the reads ─────────────────────────── */

		async function save( r, b ) {
			const a = r.a;
			const go = unsaved( a );
			const was = new Map( go.map( ( x ) => [ x.id, { url: x.url, ok: x.ok, none: x.none } ] ) );
			let said = '';
			let bad = '';
			const done = [];
			r.saving = true;
			a.errors.clear();
			await ui.working( b, MESSAGES.saving, async () => {
				for ( let i = 0; i < go.length && ! bad; i += ASSIGN.page ) {
					const res = await ui.ask( send( 'save', { items: go.slice( i, i + ASSIGN.page ).map( ( x ) => ( { id: x.id, url: a.pick.get( x.id ) } ) ) } ) );
					const d = ( res && res.data ) || {};
					Object.entries( d.errors || {} ).forEach( ( [ id, why ] ) => a.errors.set( Number( id ), why ) );
					if ( ! res || ( ! res.ok && ! d.errors ) ) {
						bad = wrong( res );
					}
					said = d.message || said;
					done.push( ...( d.dry ? [] : d.done || [] ) );
				}
			} );
			r.saving = false;
			const by = new Map( a.rows.map( ( x ) => [ x.id, x ] ) );
			done.forEach( ( d ) => {
				Object.assign( by.get( d.id ), { url: d.url, ok: true, none: false, before: was.get( d.id ) } );
				a.pick.delete( d.id );
				a.tick.delete( d.id );
				a.reads.set( d.id, { state: 'waiting', kind: '', word: MESSAGES.waits } );
			} );
			a.saved = done.map( ( d ) => d.id );
			go.forEach( ( x ) => refresh( r, x.id ) );
			totals( r );
			if ( done.length > 1 ) {
				said = said.replace( /^\d+/, String( done.length ) ); // several requests: one count
			}
			tell( r, bad || a.errors.size ? 'error' : 'ok', bad || said, done.length ? { label: MESSAGES.undo, run: ( e ) => undo( r, e.currentTarget ) } : null );
			if ( done.length ) {
				ui.changed();
				follow( r );
			}
		}

		async function undo( r, b ) {
			const a = r.a;
			const back = new Set();
			let res = null;
			await ui.working( b, MESSAGES.undoing, async () => {
				for ( let i = 0; i < a.saved.length; i += ASSIGN.page ) {
					res = await ui.ask( send( 'undo', { products: a.saved.slice( i, i + ASSIGN.page ) } ) );
					( ( res && res.ok && res.data.done ) || [] ).forEach( ( id ) => back.add( id ) );
				}
			} );
			a.rows.filter( ( x ) => back.has( x.id ) && x.before ).forEach( ( x ) => {
				Object.assign( x, x.before );
				a.reads.delete( x.id );
				a.match.delete( x.id );
			} );
			a.saved = a.saved.filter( ( id ) => ! back.has( id ) );
			list( r );
			tell( r, back.size ? 'ok' : 'error', back.size ? res.data.message || '' : wrong( res ) );
		}

		/** Asks how the saved pages' reads are getting on until each is done, while the sheet is open and the tab is seen. */
		async function follow( r ) {
			const a = r.a;
			if ( a.following ) {
				return; // the loop under way takes the new ones too
			}
			a.following = true;
			let lost = 0;
			for ( ;; ) {
				const all = [ ...a.reads.keys() ];
				const left = all.filter( ( id ) => a.reads.get( id ).state !== 'done' );
				if ( ! left.length || lost >= ASSIGN.lostTries ) {
					break;
				}
				await pause( ASSIGN.readMs );
				if ( r.a !== a || ! ui.open( r ) ) {
					a.following = false;
					return;
				}
				if ( document.hidden ) {
					continue;
				}
				const ask = left.slice( 0, ASSIGN.page );
				const res = await ui.ask( send( 'state', { products: ask } ) );
				if ( ! res || ! res.ok ) {
					lost++;
					continue;
				}
				lost = 0;
				ask.filter( ( id ) => a.reads.has( id ) ).forEach( ( id ) => { // not one undone meanwhile
					a.reads.set( id, ( res.data.reads || {} )[ id ] || { state: 'done', kind: 'review', word: MESSAGES.linked } );
					refresh( r, id );
				} );
				going( r, res.data.busy );
			}
			a.following = false;
			const done = [ ...a.reads.values() ];
			a.parts.going.replaceChildren();
			if ( lost ) {
				a.parts.going.append( ui.notice( 'warn', MESSAGES.lost ) );
			} else if ( done.length ) {
				const bad = done.filter( ( x ) => x.kind !== 'ok' ).length;
				a.parts.going.append( ui.notice( bad ? 'warn' : 'ok', bad ? say( MESSAGES.readSome, { b: bad, n: done.length } ) : count( MESSAGES.read, done.length ) ) );
			}
		}

		function going( r, busy ) {
			const all = [ ...r.a.reads.values() ];
			const done = all.filter( ( x ) => x.state === 'done' ).length;
			const box = el( 'div', 'as-g' );
			const bar = el( 'progress' );
			bar.max = all.length;
			bar.value = done;
			box.append( el( 'span', 'spin' ), say( MESSAGES.reading, { d: done, n: all.length } ) + ( busy ? MESSAGES.waitsLoad : '' ), bar );
			r.a.parts.going.replaceChildren( box );
		}

		function foot( r ) {
			const ft = el( 'div', 'shf' );
			r.save = button( 'b pr', MESSAGES.saveNone, ( b ) => save( r, b ).then( () => totals( r ) ) );
			r.save.disabled = true;
			ft.append( r.save, button( 'b', MESSAGES.close, ui.hide ), el( 'div', 's', MESSAGES.note ) );
			if ( r.ready ) {
				totals( r );
			}
			return ft;
		}

		return { title: () => say( MESSAGES.title, { h: location.hostname.replace( /^www\./, '' ) } ), sub: () => MESSAGES.sub, start, body, foot };
	}

	window.__mmiExtAssign = { CSS, create };
}() );
