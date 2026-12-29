/**
 * The panel's Products and pages sheet, on any page of a maker's site (owner 2026-12-25: on a vendor's base URL "offer to the
 * user a UI to assign and manage products from the base URL to the vendor URLs which should be scanned at that point"): the
 * brand's products beside the site's own pages. A product with no page gets the page that names it best, ticked when it is a
 * sure match; any product's page can be chosen in its field or pasted; Save links the ticked ones together, and the sheet
 * follows each page as it is read. A field opens the list of every page known here under it (the picker): what is typed
 * searches it by title, address or product, its headings sort it, and each page says which products and layout it has
 * already. Its scan adds the pages the site's sitemap lists beyond the store's list, read in this browser (site-read.js).
 *
 * A product its maker has no page for can be looked up on other sites (owner 2026-12-26: "the user needs a mechanism to
 * select whatever is available"): each search opens with the product in hand, and the page chosen there, or an address
 * pasted here, is kept as its page elsewhere (BackupSource): a person takes pictures and facts from it by hand, and it never
 * becomes its maker page.
 *
 * A product whose stored page the site no longer has (404) is listed under Page gone, not among those with a page (owner
 * 2026-12-28, airmusictech.com: 22 of them were counted as linked, and nothing said which): it gets a new page or none.
 *
 * The server lists, matches, saves and follows (ExtBridge::assign(), PageAssign, PageRead); panel.js draws the sheet round this
 * and hands it its helpers (`ui`). A row is changed in place, never the whole sheet: an answer coming in while a person types
 * takes nothing from them. Text is drawn as text.
 */
( function () {
	'use strict';

	const ASSIGN = { page: 50, links: 500, listMs: 3000, readMs: 3000, lostTries: 5, stallMs: 45000, giveUpMs: 180000, tickMs: 1000 }; // page: PageAssign::MAX_AT_ONCE. stallMs: longer than one request of the store's can take (VendorCatalog::STEP_TIMEOUT_S)
	const FIND = { first: 40, more: 100, typeMs: 150, names: 2 }; // pages listed at once, and products named on each
	const SCAN = { maps: 40, urls: 5000, gapMs: 1200 }; // sitemap files and pages read at most, a person's pace between files
	const PAGE_FILE = /^(html?|php|aspx?|\d+)$/i; // PageAssign::PAGE_FILE: a file of another kind is no page
	const MESSAGES = {
		title: 'Products and pages on %h',
		sub: 'Which page of the site each of your products has. Choose or paste a page, tick it, and save them together.',
		listing: 'Reading the site’s list of pages',
		listingStep: 'Step %a of up to %n',
		listingFirst: 'Asking the store for the list…',
		listingTime: 'Running for %t. Last progress %l ago.',
		listingStall: 'No progress for %l (running for %t). The site or the store may be slow. It is still trying.',
		listingFound: [ '%n page found so far. The latest:', '%n pages found so far. The latest:' ],
		listingWhy: 'You can close this. Opened again within an hour, it carries on from here.',
		listingStop: 'Stop',
		listingStopped: 'Stopped after %t.',
		listingGaveUp: 'Stopped: there was no progress for %l.',
		listingOn: 'Carry on',
		listingOver: 'Start over',
		found: '%p pages found on the site.',
		foundHere: '%p pages found, from this page’s own links: the site publishes no list the store could read. For more, open the site’s page that lists its products and come back here.',
		foundNone: 'No pages found: the site publishes no list the store could read, and this page links to none. Open the site’s page that lists its products, or paste addresses below.',
		blocked: 'The site refuses the store’s server, so pages linked here can’t be read from there. Send this site reads them through your browser.',
		send: 'Send this site',
		again: 'Read the list again',
		more: 'Only the first %n products by title are listed.',
		views: { without: 'No page', gone: 'Page gone', linked: 'Has a page', none: 'No maker page', all: 'All products', free: 'Pages with no product' },
		find: 'Find a product by title or #ID',
		empty: { without: 'Every product has a page, or is marked as having none.', gone: 'The site has every page your products are linked to.', linked: 'No product has a page yet.', none: 'No product is marked as having no maker page.', all: 'The brand has no products.', free: 'Every page found is some product’s.' },
		emptyFind: 'No product here matches “%q”.',
		pageOf: 'The page of %t',
		tick: 'Save the page of %t',
		choose: 'Choose its page, or paste an address',
		looking: 'Looking for its page…',
		match: 'Suggested: %m. Ticked, since the names agree.',
		maybe: 'Suggested: %m. Check it, then tick it.',
		noMatch: 'No page’s name is close enough to suggest.',
		shared: 'Also the page of %o.',
		replaces: 'Replaces %u',
		unsure: 'Not confirmed: its page was never checked by a person.',
		linked: 'Linked',
		gone: 'Page gone',
		goneWhy: 'The site no longer has this page (404). Choose its new one, or say the maker has none.',
		noPage: 'No page',
		none: 'No maker page',
		draft: 'Not published',
		open: 'Open',
		pick: 'Show the site’s pages',
		pickList: 'The site’s pages, for %t',
		pickCount: '%n of %t pages. Type in the field to search by title, address or product.',
		pickNone: 'No page of the site matches “%q”.',
		pickEmpty: 'No page here.',
		sort: { name: 'Title', path: 'Address', near: 'Closest name' },
		sortBy: 'Sort by %s',
		pageViews: { all: 'All pages', free: 'No product yet', used: 'Has a product' },
		pageMine: 'Its page now',
		pagePicked: 'Chosen',
		pageUsed: 'Has a product',
		pageFree: 'No product yet',
		pageOfs: 'Page of %o',
		pageWants: 'Chosen for %o, not saved yet',
		pageLayout: 'Layout %l',
		others: '%o and %n more',
		showMore: 'Show %n more',
		scan: 'Scan the whole site',
		scanAgain: 'Scan again',
		scanWhy: 'Not listed? The scan reads the site’s sitemap in your browser and adds the pages the list leaves out.',
		scanning: 'Reading the sitemap: %f files, %n pages so far…',
		scanStop: 'Stop',
		scanAdded: [ 'The scan added %n page.', 'The scan added %n pages.' ],
		scanSame: 'The scan found no page that isn’t listed already.',
		scanEmpty: 'The site has no sitemap your browser could read. Open the page yourself and paste its address above.',
		scanWall: 'The site is showing a bot check, so the scan stopped. If you get through it yourself, scan again.',
		away: '%h isn’t one of the maker’s sites. Saved, it is kept as this product’s page elsewhere: you take its pictures and facts from it by hand.',
		awayStays: ' Its maker page stays as it is.',
		other: 'Its page elsewhere: ',
		otherTake: 'Take its pictures and facts',
		otherDrop: 'Remove',
		seek: 'Find it on another site',
		seekClose: 'Close the search',
		seekLead: 'Search for it on:',
		seekHelp: 'Opens in a new tab. Open the page that has it there, then press “Use this page for it” in the panel. You can also paste its address in the field above and save.',
		markNone: 'The maker has no page for it',
		markGo: 'Click again to remove its page',
		unmark: 'It has one after all',
		putBack: 'Put its page back',
		soldOut: 'No maker page for the %n out of stock',
		allGone: 'No maker page for these %n',
		markMany: 'Mark %n products? Click again',
		save: [ 'Save %n page', 'Save %n pages' ],
		saveNone: 'Nothing ticked',
		saving: 'Saving…',
		note: 'Saved pages are read at once, and the site’s layouts are grouped from them.',
		undo: 'Undo',
		undoing: 'Putting back…',
		reading: 'Reading the pages: %d of %n done',
		readingStall: ' No progress for %l. The reads go on in the store, so you can close this.',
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
	const VIEWS = [ 'without', 'gone', 'linked', 'none', 'all', 'free' ];

	const CSS = `
		.as-top { margin: 0 0 10px; color: #3c434a; font-size: 13px; }
		.as-top .lk { font-size: 13px; }
		.as-v { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 10px; }
		.as-v button { min-height: 28px; padding: 0 10px; border: 1px solid #c3c4c7; border-radius: 14px; background: #fff; color: #1d2327; font: inherit; font-size: 13px; cursor: pointer; }
		.as-v button[aria-pressed="true"] { border-color: var(--mmi-accent); background: var(--mmi-accent-tint); color: var(--mmi-accent-ink); font-weight: 600; }
		.as-q, .as-c > input { box-sizing: border-box; min-height: 32px; padding: 4px 8px; border: 1px solid #8c8f94; border-radius: 4px; background: #fff; color: #1d2327; font: inherit; font-size: 13px; }
		.as-q { width: 100%; margin-bottom: 8px; }
		.as-q:focus-visible, .as-c > input:focus-visible, .as-r > input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.as-r { display: grid; grid-template-columns: 18px minmax(0, 1fr); gap: 0 10px; }
		.as-r > input { width: 16px; height: 16px; margin: 3px 0 0; accent-color: var(--mmi-accent); }
		.as-r > input:disabled { opacity: .35; }
		.as-r.on { background: var(--mmi-accent-soft); }
		.as-f { display: flex; gap: 10px; align-items: center; margin-top: 6px; }
		.as-c { position: relative; flex: 1; min-width: 0; }
		.as-c > input { width: 100%; padding-right: 34px; text-overflow: ellipsis; }
		.as-a { position: absolute; top: 1px; right: 1px; width: 32px; height: 30px; padding: 0; border: 0; border-radius: 4px; background: none; color: #50575e; cursor: pointer; }
		.as-a::before { content: ''; position: absolute; top: 10px; left: 12px; width: 7px; height: 7px; border: solid currentColor; border-width: 0 2px 2px 0; transform: rotate(45deg); }
		.as-a:hover { color: var(--mmi-accent); }
		.as-d { position: absolute; z-index: 5; top: calc(100% + 4px); left: 0; right: 0; display: flex; flex-direction: column; max-height: min(420px, 50vh); border: 1px solid var(--mmi-accent-line); border-radius: 6px; background: #fff; box-shadow: 0 6px 20px rgba(0,0,0,.18); overflow: hidden; }
		.as-d[hidden] { display: none; }
		.as-d .as-v { margin: 10px 12px 8px; }
		.as-d .as-top { flex: none; margin: 0; padding: 8px 12px; border-top: 1px solid #dcdcde; background: #f6f7f7; font-size: 12px; }
		.as-d .as-top .lk { font-size: 12px; }
		.as-h, .as-o { display: grid; grid-template-columns: minmax(0, 1fr) 56px; align-items: center; }
		.as-h { flex: none; padding-right: 12px; border-top: 1px solid #dcdcde; border-bottom: 1px solid #dcdcde; background: #f6f7f7; }
		.as-h > div, .as-o > [role="option"] { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 6fr) 110px; gap: 0 12px; align-items: center; padding: 7px 0 7px 12px; }
		.as-h button { padding: 0; border: 0; background: none; color: #50575e; font: inherit; font-size: 12px; font-weight: 600; text-align: left; white-space: nowrap; cursor: pointer; }
		.as-h button:hover, .as-h button[aria-pressed="true"] { color: var(--mmi-accent); }
		.as-h button:focus-visible, .as-a:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.as-h button::after { content: '↕'; margin-left: 4px; opacity: .5; }
		.as-h button[aria-pressed="true"]::after { content: '↑'; opacity: 1; }
		.as-h button.down::after { content: '↓'; }
		.as-h button[data-sort="near"]::after { content: ''; }
		.as-n { flex: 1; min-height: 0; overflow-y: auto; }
		.as-n ul { margin: 0; padding: 0; list-style: none; }
		.as-n .b { margin: 8px 12px; }
		.as-o { padding-right: 12px; border-bottom: 1px solid #f0f0f1; }
		.as-o:hover, .as-o.at { background: var(--mmi-accent-soft); }
		.as-o.at { box-shadow: inset 3px 0 0 var(--mmi-accent); }
		.as-o > [role="option"] { font-size: 13px; cursor: pointer; }
		.as-o b { font-size: 13px; overflow-wrap: anywhere; }
		.as-o .chip { justify-self: start; }
		.as-o .v { overflow-wrap: anywhere; }
		.as-o .fx { grid-column: 1 / -1; }
		.as-o > a { justify-self: end; color: var(--mmi-accent); font-size: 12px; text-decoration: none; }
		.as-f a { flex: none; color: var(--mmi-accent); font-size: 13px; text-decoration: none; }
		.as-f a[hidden] { display: none; }
		.as-r .err { color: #a12224; }
		.as-r .v > a { color: var(--mmi-accent); text-decoration: none; }
		.as-r .v > a:hover { text-decoration: underline; }
		.as-r .spin { margin-right: 6px; }
		.as-p { display: flex; align-items: center; gap: 10px; margin-top: 12px; font-size: 13px; }
		.as-s { margin-top: 8px; padding: 10px 12px; border: 1px solid #dcdcde; border-radius: 6px; background: #fff; }
		.as-s .as-top { margin: 4px 0 0; font-size: 12px; }
		.as-g { margin: 0 0 12px; padding: 8px 10px; border-radius: 6px; background: #f6f7f7; font-size: 13px; }
		.as-g.is-stalled { background: #fcf0f1; color: #8a2424; }
		.wt.as-w:not(.is-stalled) { border-color: var(--mmi-accent-line); border-left-color: var(--mmi-accent); background: var(--mmi-accent-soft); }
		.wt.as-w:not(.is-stalled) .bar { background: var(--mmi-accent-track); }
		.wt.as-w:not(.is-stalled) .bar i { background: var(--mmi-accent); }
		.as-l { margin: 10px 0 0; padding: 0; list-style: none; }
		.as-l li { display: grid; grid-template-columns: 18px minmax(0, 1fr); padding: 3px 0; }
		.as-l li.wait { color: #646970; }
		.as-l .m { font-weight: 600; }
		.as-l .done .m { color: #1e6b34; }
		.as-l .spin { margin: 3px 0 0; }
		.as-l .v { margin: 0; overflow-wrap: anywhere; }
		.as-g progress { display: block; width: 100%; height: 8px; margin-top: 6px; accent-color: var(--mmi-accent); }
	`;

	/** An address as the same page is compared: no scheme, www., query, anchor or closing slash (PageAssign::pages()). */
	const keyOf = ( u ) => String( u || '' ).toLowerCase().replace( /[?#].*$/, '' ).replace( /^https?:\/\/(www\.)?/, '' ).replace( /\/+$/, '' );
	const short = ( u ) => String( u || '' ).replace( /^https?:\/\/(www\.)?/i, '' );
	/** The words a name is compared by, accents and what stands in brackets ("(Download)") left out. */
	const wordsOf = ( t ) => new Set( String( t || '' ).replace( /\([^)]*\)/g, ' ' ).normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().match( /[a-z0-9]+/g ) || [] );
	const slugOf = ( u ) => {
		const last = keyOf( u ).split( '/' ).pop();
		try {
			return decodeURIComponent( last );
		} catch ( e ) {
			return last;
		}
	};
	const nameOf = ( u ) => slugOf( u ).replace( /\.(html?|php|aspx?)$/, '' ).replace( /[-_]+/g, ' ' ).trim().replace( /(^|\s)\S/g, ( c ) => c.toUpperCase() );
	const hostOf = ( u ) => keyOf( u ).split( '/' )[ 0 ];
	/** An address as the picker shows it: within its site ("/expansions/hi-voltage-hype"). */
	const pathOf = ( u ) => short( u ).replace( /^[^/]*/, '' ) || '/';
	/** The words a shop is searched for: the title without what stands in brackets at its end ("(Download)"), as PictureSources::of(). */
	const searchFor = ( title ) => title.replace( /\s*\([^()]*\)\s*$/, '' ).trim();
	const isUrl = ( u ) => /^https?:\/\/[^\s/]+\.[^\s]+$/i.test( u );
	/** Fills a message's %x placeholders; a function, so a title holding "$&" stays as it is. */
	const say = ( text, map ) => Object.entries( map ).reduce( ( t, [ k, v ] ) => t.replace( '%' + k, () => String( v ) ), text );
	/** 65000 → "1:05"; under a minute "42 s". */
	const lasted = ( ms ) => {
		const s = Math.max( 0, Math.round( ms / 1000 ) );
		return s < 60 ? `${ s } s` : `${ Math.floor( s / 60 ) }:${ String( s % 60 ).padStart( 2, '0' ) }`;
	};
	const count = ( words, n ) => say( words[ n === 1 ? 0 : 1 ], { n } );

	/** @param ui panel.js's helpers: el, act, ask, reading, working, notice, redraw, lookLine, open( review ), changed(), hide */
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
			finder: null,       // the one open picker: { id: product, q, view, n: pages listed, at: the page the arrow keys are on, list, parts }
			sort: { by: 'near', down: false }, // the pickers' order
			away: 0,            // the product whose searches on other sites are open
			scan: { on: false, stop: false, pages: [], files: 0, n: 0, said: '' }, // the sitemap's pages the list doesn't have
			known: null,        // knownPages(), until what it is made of changes
			track: null,        // the reading of the site's list under way: { since, last: when it last got on, best, now: the store's word, end, nodes }
			parts: {},
			following: false,
		} );
		const inView = {
			without: ( x ) => ! x.url && ! x.none,
			gone: ( x ) => !! x.url && !! x.gone,
			linked: ( x ) => !! x.url && ! x.gone,
			none: ( x ) => x.none,
			all: () => true,
		};
		/** Is a product still to get a page? One is looked for and suggested. */
		const wants = ( x ) => inView.without( x ) || inView.gone( x );
		const freePages = ( a ) => {
			const used = new Set( a.rows.filter( ( x ) => x.url ).map( ( x ) => keyOf( x.url ) ) );
			return a.pages.filter( ( p ) => ! used.has( keyOf( p.url ) ) );
		};
		const many = ( a, v ) => ( v === 'free' ? freePages( a ).length : a.rows.filter( inView[ v ] ).length );
		const unsaved = ( a ) => a.rows.filter( ( x ) => a.tick.has( x.id ) && isUrl( a.pick.get( x.id ) || '' ) );

		/** Reads the site's list (in steps on a large site), then draws. `fresh`: read again from the start. */
		async function start( r, fresh ) {
			const a = r.a = r.a && ! fresh ? r.a : blank();
			const t = a.track = { since: Date.now(), last: Date.now(), best: -1, now: null, end: '', nodes: null };
			const on = () => r.a === a && a.track === t && ! t.end && ui.open( r );
			r.busy = '';
			r.error = '';
			ui.redraw( r );
			const clock = window.setInterval( () => ( on() ? tick( r ) : window.clearInterval( clock ) ), ASSIGN.tickMs );
			for ( let first = true; on(); first = false ) {
				const res = await ui.reading( send( 'list', { links: a.links, fresh: fresh && first ? 1 : 0 } ) );
				if ( ! on() ) {
					return; // stopped, closed or started again meanwhile
				}
				if ( ! res || ! res.ok ) {
					a.track = null;
					r.error = wrong( res );
					ui.redraw( r );
					return;
				}
				if ( ! res.data.pending ) {
					a.track = null;
					a.rows = res.data.rows || [];
					a.pages = res.data.pages || [];
					a.info = res.data;
					a.view = [ 'without', 'gone' ].find( ( v ) => many( a, v ) ) || 'linked';
					r.ready = true;
					ui.redraw( r );
					return;
				}
				t.now = res.data.reading || t.now;
				if ( t.now && t.now.asked > t.best ) { // one that starts over counts from 0 again: that is no progress
					t.best = t.now.asked;
					t.last = Date.now();
				}
				drawTrack( r );
				await pause( ASSIGN.listMs );
			}
		}

		/** Ends the reading here, by the person or after giveUpMs without progress; the store keeps where it got to. */
		function endTrack( r, said ) {
			r.a.track.end = said;
			drawTrack( r );
		}

		/** The tracker's clock, each second: a request that hangs is seen too, not only answers without news. */
		function tick( r ) {
			const t = r.a.track;
			const quiet = Date.now() - t.last;
			const time = { t: lasted( Date.now() - t.since ), l: lasted( quiet ) };
			if ( quiet >= ASSIGN.giveUpMs ) {
				endTrack( r, say( MESSAGES.listingGaveUp, time ) );
				return;
			}
			const stalled = quiet >= ASSIGN.stallMs;
			t.nodes.time.textContent = say( stalled ? MESSAGES.listingStall : MESSAGES.listingTime, time );
			if ( stalled !== t.stalled ) {
				t.stalled = stalled;
				drawTrack( r );
			}
		}

		/** The reading as it stands: its step, the lists tried and what each came to, the pages found last, its clock, and Stop. */
		function trackBox( r ) {
			const t = r.a.track;
			t.nodes = t.nodes || { box: el( 'div' ), time: el( 'div', 'pc' ) };
			const now = t.now;
			const steps = ( now && now.steps ) || [];
			const box = t.nodes.box;
			box.className = 'wt as-w' + ( t.stalled || t.end ? ' is-stalled' : '' );
			const head = el( 'div', 'wh' );
			head.append( el( 'b', '', MESSAGES.listing ) );
			const out = [ head ];
			if ( steps.length ) {
				head.append( el( 'span', '', say( MESSAGES.listingStep, { a: steps.findIndex( ( x ) => x.state === 'now' ) + 1, n: steps.length } ) ) );
				const bar = el( 'div', 'bar' );
				const fill = el( 'i' );
				fill.style.width = `${ Math.round( 100 * now.done ) }%`;
				bar.append( fill );
				bar.setAttribute( 'role', 'progressbar' );
				bar.setAttribute( 'aria-label', MESSAGES.listing );
				bar.setAttribute( 'aria-valuemin', '0' );
				bar.setAttribute( 'aria-valuemax', '100' );
				bar.setAttribute( 'aria-valuenow', String( Math.round( 100 * now.done ) ) );
				const list = el( 'ul', 'as-l' );
				list.append( ...steps.map( ( x ) => {
					const li = el( 'li', x.state );
					const main = el( 'div' );
					main.append( el( 'div', '', x.word ), el( 'div', 'v', x.said ) );
					li.append( x.state === 'now' && ! t.end ? el( 'span', 'spin' ) : el( 'span', 'm', x.state === 'done' ? '✓' : '·' ), main );
					return li;
				} ) );
				out.push( bar, list );
			} else if ( ! t.end ) {
				const first = el( 'div', 'nw' );
				first.append( el( 'span', 'spin' ), MESSAGES.listingFirst );
				out.push( first );
			}
			if ( now && now.n ) {
				out.push( el( 'div', 'nw', count( MESSAGES.listingFound, now.n ) ), el( 'div', 'v', now.pages.join( ' · ' ) ) );
			}
			const row = el( 'div', 'wa' );
			if ( t.end ) {
				t.nodes.time.textContent = t.end;
				row.append( button( 'b', MESSAGES.listingOn, () => start( r ) ), button( 'b', MESSAGES.listingOver, () => start( r, true ) ) );
			} else {
				t.nodes.time.textContent = t.nodes.time.textContent || say( MESSAGES.listingTime, { t: lasted( 0 ), l: lasted( 0 ) } );
				row.append( button( 'b', MESSAGES.listingStop, () => endTrack( r, say( MESSAGES.listingStopped, { t: lasted( Date.now() - t.since ) } ) ) ) );
			}
			out.push( t.nodes.time, el( 'div', 'v', MESSAGES.listingWhy ), row );
			box.replaceChildren( ...out );
			return box;
		}

		/** Redrawn in place when it has news; the focus stays on the button it was on. */
		function drawTrack( r ) {
			const box = r.a.track.nodes.box;
			const held = box.querySelector( 'button:focus' );
			trackBox( r );
			if ( held ) {
				box.querySelector( 'button' ).focus();
			}
		}

		/** The suggestions for the products on screen that have no page, asked once each, all in one request. */
		async function suggest( r, rows ) {
			const a = r.a;
			const ids = rows.filter( ( x ) => wants( x ) && ! a.match.has( x.id ) ).map( ( x ) => x.id );
			if ( ! ids.length ) {
				return;
			}
			ids.forEach( ( id ) => a.match.set( id, undefined ) ); // under way
			const res = await ui.reading( send( 'match', { products: ids, links: a.links } ) );
			const got = ( res && res.ok && res.data.matches ) || {};
			rows.filter( ( x ) => ids.includes( x.id ) ).forEach( ( { id, url } ) => {
				const m = got[ id ] && keyOf( got[ id ].url ) !== keyOf( url ) ? got[ id ] : null; // a list may still name the page that is gone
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
			if ( n.field.value !== now && ! n.field.matches( ':focus' ) && ! ( a.finder && a.finder.id === id ) ) {
				n.field.value = now;
			}
			const can = pick !== undefined && isUrl( pick );
			n.tick.disabled = ! can;
			n.tick.checked = can && a.tick.has( id );
			n.row.classList.toggle( 'on', n.tick.checked );
			n.go.hidden = ! isUrl( now );
			n.go.href = isUrl( now ) ? now : '#';

			const read = a.reads.get( id );
			const chip = read && read.state === 'done' ? [ read.kind, read.word ] : inView.gone( x ) ? [ 'missing', MESSAGES.gone ] : x.url ? [ x.ok ? 'ok' : 'review', MESSAGES.linked ] : x.none ? [ '', MESSAGES.none ] : [ 'missing', MESSAGES.noPage ];
			n.chip.className = 'chip ' + chip[ 0 ];
			n.chip.textContent = chip[ 1 ];

			const away = can && isAway( a, pick );
			const m = a.match.get( id );
			const line = el( 'div', 'v' );
			if ( a.errors.has( id ) ) {
				line.classList.add( 'err' );
				line.textContent = a.errors.get( id );
			} else if ( read && read.state !== 'done' ) {
				line.append( el( 'span', 'spin' ), read.word );
			} else if ( pick === undefined && wants( x ) && a.match.has( id ) && m === undefined ) {
				line.append( el( 'span', 'spin' ), MESSAGES.looking );
			} else if ( m && pick === m.url ) {
				line.textContent = say( m.sure ? MESSAGES.match : MESSAGES.maybe, { m: m.name || short( m.url ) } );
			} else if ( away ) {
				line.textContent = say( MESSAGES.away, { h: hostOf( pick ) } ) + ( x.url ? MESSAGES.awayStays : '' );
			} else if ( can && x.url ) {
				line.textContent = say( MESSAGES.replaces, { u: short( x.url ) } );
			} else if ( pick === undefined && inView.gone( x ) ) {
				line.textContent = MESSAGES.goneWhy;
			} else if ( pick === undefined && inView.without( x ) && m === null ) {
				line.textContent = MESSAGES.noMatch;
			} else if ( x.url && ! x.ok ) {
				line.textContent = MESSAGES.unsure;
			}
			const shared = can && ! a.errors.has( id ) ? a.rows.filter( ( y ) => y.id !== id && y.url && keyOf( y.url ) === keyOf( pick ) ).map( ( y ) => y.title ) : [];
			if ( shared.length ) {
				line.append( ' ' + say( MESSAGES.shared, { o: named( shared ) } ) );
			}
			n.line.replaceChildren( line, ...( x.other ? [ otherLine( r, x ) ] : [] ) );
			n.acts.replaceChildren( ...actions( r, x ) );
			n.away.hidden = a.away !== id;
			n.away.replaceChildren( ...( a.away === id ? [ ui.lookLine( searches( a, x ), MESSAGES.seekLead ), el( 'p', 'as-top', MESSAGES.seekHelp ) ] : [] ) );
		}

		/* ── A page elsewhere, for a product its maker has none for ──── */

		/** Is an address on none of the brand's sites? Only a store that keeps such a page says which sites those are. */
		const isAway = ( a, url ) => !! a.info.sites && ! a.info.sites.includes( hostOf( url ) );

		/** The searches of other sites (PictureSources::searches()) for this product, each opening with it in hand. */
		const searches = ( a, x ) => ( a.info.searches || [] ).map( ( s ) => ( {
			label: s.label,
			shop: s.shop,
			help: MESSAGES.seekHelp,
			action: { kind: 'hand', op: 'start', url: s.search.replace( '%s', () => encodeURIComponent( searchFor( x.title ) ) ), product: x.id, title: x.title },
		} ) );

		/** The page kept for it on another site: open it to take from, or remove it. */
		function otherLine( r, x ) {
			const line = el( 'div', 'v' );
			const go = el( 'a', '', short( x.other ) + ' ↗' );
			go.href = x.other;
			go.target = '_blank';
			go.rel = 'noopener';
			const links = el( 'div', 'xl' );
			links.append(
				button( 'lk', MESSAGES.otherTake + ' ↗', ( b ) => ui.act( { kind: 'hand', op: 'visit', url: x.other, product: x.id, title: x.title }, b ) ),
				button( 'lk', MESSAGES.otherDrop, async ( b ) => {
					const res = await ui.working( b, MESSAGES.saving, () => ui.ask( send( 'forget', { products: [ x.id ] } ) ) );
					if ( ! res || ! res.ok ) {
						r.a.errors.set( x.id, wrong( res ) );
					} else if ( ! res.data.dry ) {
						x.other = '';
						ui.changed();
					}
					refresh( r, x.id );
				} )
			);
			line.append( MESSAGES.other, go, links );
			return line;
		}

		/** What else can be decided about a product: look for it on other sites, or say the maker has no page for it (and take that back). */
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
						a.known = null; // a page put back is one of the site's again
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
			const open = a.away === x.id;
			const seek = inView.linked( x ) || ! ( a.info.searches || [] ).length ? [] : [ button( 'lk', open ? MESSAGES.seekClose : MESSAGES.seek, () => {
				lookAway( r, open ? 0 : x.id );
				a.nodes.get( x.id ).acts.querySelector( '[data-seek]' ).focus();
			} ) ];
			seek.forEach( ( b ) => {
				b.dataset.seek = '1';
				b.setAttribute( 'aria-expanded', String( open ) );
			} );
			if ( x.none ) {
				return [ ...seek, x.was
					? button( 'lk', MESSAGES.putBack, ( b ) => change( b, { op: 'restore', was: x.was }, () => Object.assign( x, { url: x.was, ok: true, gone: !! x.wasGone, none: false, was: '' } ) ) )
					: button( 'lk', MESSAGES.unmark, ( b ) => change( b, { op: 'haspage', products: [ x.id ] }, () => Object.assign( x, { none: false } ) ) ) ];
			}
			const none = button( 'lk', MESSAGES.markNone, ( b ) => {
				if ( inView.linked( x ) && b.dataset.armed !== '1' ) { // it takes a page away: asked twice
					b.dataset.armed = '1';
					b.textContent = MESSAGES.markGo;
					return;
				}
				change( b, x.url ? { op: 'none' } : { op: 'nopage', products: [ x.id ] }, ( d ) => {
					clear();
					Object.assign( x, { was: d.was || '', wasGone: x.gone, url: '', ok: false, gone: false, none: true } );
				} );
			} );
			return [ ...seek, none ];
		}

		/** Opens product `id`'s searches on other sites (0: none), closing the ones open. */
		function lookAway( r, id ) {
			const was = r.a.away;
			r.a.away = id;
			[ was, id ].filter( Boolean ).forEach( ( y ) => refresh( r, y ) );
		}

		/* ── The picker: the site's pages, for one product ───────────── */

		const named = ( titles ) => ( titles.length > FIND.names ? say( MESSAGES.others, { o: titles.slice( 0, FIND.names ).join( ', ' ), n: titles.length - FIND.names } ) : titles.join( ', ' ) );

		/** Every page of this site known here, once each: the site's list, the pages products have, the scan's. With how rare each word is. */
		function knownPages( a ) {
			if ( a.known ) {
				return a.known;
			}
			const site = keyOf( location.origin ) + '/';
			const by = new Map();
			const add = ( url, name ) => {
				const key = keyOf( url );
				if ( key.startsWith( site ) && ! by.has( key ) ) {
					by.set( key, { key, url, name: name || short( url ), words: wordsOf( name + ' ' + slugOf( url ) ) } );
				}
			};
			a.pages.forEach( ( p ) => add( p.url, p.name ) );
			a.rows.filter( inView.linked ).forEach( ( x ) => add( x.url, nameOf( x.url ) ) );
			a.scan.pages.forEach( ( p ) => add( p.url, p.name ) );
			const pages = [ ...by.values() ];
			const seen = new Map();
			pages.forEach( ( p ) => p.words.forEach( ( w ) => seen.set( w, ( seen.get( w ) || 0 ) + 1 ) ) );
			const weight = ( w ) => ( seen.has( w ) ? Math.log( 1 + pages.length / seen.get( w ) ) : 0 ); // a word on every page says little, one on none nothing
			pages.forEach( ( p ) => {
				p.size = [ ...p.words ].reduce( ( n, w ) => n + weight( w ), 0 );
			} );
			a.known = { pages, weight };
			return a.known;
		}

		const words = ( m, n ) => m.localeCompare( n, undefined, { numeric: true, sensitivity: 'base' } );
		const BY = { name: ( m, n ) => words( m.p.name, n.p.name ) || words( m.p.key, n.p.key ), path: ( m, n ) => words( m.p.key, n.p.key ) };

		/** The pages as this product sees them, in the order chosen: how close each name is, whose page it is already, and for whom it is chosen but not saved. */
		function pagesFor( a, x ) {
			const { pages, weight } = knownPages( a );
			const mine = [ ...wordsOf( x.title ) ];
			const used = new Map();
			const wanted = new Map();
			const put = ( map, url, title ) => map.set( keyOf( url ), [ ...( map.get( keyOf( url ) ) || [] ), title ] );
			a.rows.forEach( ( y ) => {
				if ( y.url ) {
					put( used, y.url, y.title );
				}
				if ( y.id !== x.id && a.tick.has( y.id ) && isUrl( a.pick.get( y.id ) || '' ) ) {
					put( wanted, a.pick.get( y.id ), y.title );
				}
			} );
			const near = ( p ) => ( p.size ? mine.reduce( ( n, w ) => n + ( p.words.has( w ) ? weight( w ) : 0 ), 0 ) / Math.sqrt( p.size ) : 0 );
			const { by, down } = a.sort;
			const closest = ( m, n ) => n.near - m.near || m.p.key.length - n.p.key.length || BY.name( m, n );
			return pages.map( ( p ) => ( { p, near: near( p ), used: used.get( p.key ) || [], wanted: wanted.get( p.key ) || [] } ) )
				.sort( by === 'near' ? closest : ( m, n ) => ( down ? -1 : 1 ) * BY[ by ]( m, n ) );
		}

		/** Opens a product's picker, closing another's. The address in its field is selected: typing searches at once. */
		function openFinder( r, x ) {
			const a = r.a;
			const n = a.nodes.get( x.id );
			if ( a.finder && a.finder.id === x.id ) {
				return;
			}
			closeFinder( r );
			a.finder = { id: x.id, q: '', view: 'all', n: FIND.first, at: -1, list: [], parts: null };
			drawFinder( r, x, n );
			n.field.setAttribute( 'aria-expanded', 'true' );
			n.find.scrollIntoView( { block: 'nearest' } );
		}

		/** Closes the open picker. What was typed to search goes; the address chosen, or the one it has, is in the field. */
		function closeFinder( r ) {
			const a = r.a;
			const f = a.finder;
			const n = f && a.nodes.get( f.id );
			a.finder = null;
			if ( ! n ) {
				return;
			}
			window.clearTimeout( f.typing );
			n.find.hidden = true;
			n.find.replaceChildren();
			n.field.setAttribute( 'aria-expanded', 'false' );
			n.field.removeAttribute( 'aria-activedescendant' );
			n.field.value = a.pick.has( f.id ) ? a.pick.get( f.id ) : a.rows.find( ( y ) => y.id === f.id ).url;
		}

		/** The picker under its field: which pages, the headings that sort them, the pages, how many, and the scan. */
		function drawFinder( r, x, n ) {
			const a = r.a;
			const f = a.finder;
			const views = el( 'div', 'as-v' );
			views.setAttribute( 'role', 'group' );
			const head = el( 'div', 'as-h' );
			const sorts = el( 'div' );
			sorts.setAttribute( 'role', 'group' );
			sorts.append( ...Object.entries( MESSAGES.sort ).map( ( [ by, word ] ) => {
				const b = button( '', word, () => {
					a.sort = { by, down: by !== 'near' && a.sort.by === by && ! a.sort.down };
					f.at = -1;
					found( r );
					f.parts.box.scrollTop = 0;
				} );
				b.dataset.sort = by;
				b.setAttribute( 'aria-label', say( MESSAGES.sortBy, { s: word } ) );
				return b;
			} ) );
			head.append( sorts );
			const box = el( 'div', 'as-n' );
			const pages = el( 'ul' );
			pages.id = `as-pages-${ x.id }`;
			pages.setAttribute( 'role', 'listbox' );
			pages.setAttribute( 'aria-label', say( MESSAGES.pickList, { t: x.title } ) );
			const more = el( 'div' );
			box.append( pages, more );
			const order = el( 'div', 'as-top' );
			order.setAttribute( 'role', 'status' );
			const scan = el( 'div', 'as-top' );
			f.parts = { views, sorts, box, order, pages, more, scan };
			n.find.replaceChildren( views, head, box, order, scan );
			n.find.hidden = false;
			found( r );
			drawScan( r );
		}

		/** The pages that fit what is typed and the pill pressed. */
		function found( r ) {
			const a = r.a;
			const f = a.finder;
			if ( ! f ) {
				return;
			}
			const x = a.rows.find( ( y ) => y.id === f.id );
			const typed = f.q.trim();
			const terms = typed.toLowerCase().split( /\s+/ ).filter( Boolean );
			const every = pagesFor( a, x );
			const fit = every.filter( ( m ) => {
				const text = [ m.p.name, m.p.key, ...m.used ].join( ' ' ).toLowerCase();
				return terms.every( ( w ) => text.includes( w ) );
			} );
			const by = { all: fit, free: fit.filter( ( m ) => ! m.used.length ), used: fit.filter( ( m ) => m.used.length ) };
			f.parts.views.replaceChildren( ...Object.keys( by ).map( ( v ) => {
				const b = button( '', `${ MESSAGES.pageViews[ v ] } (${ by[ v ].length })`, () => {
					Object.assign( f, { view: v, n: FIND.first, at: -1 } );
					found( r );
					f.parts.views.querySelector( `[data-pages="${ v }"]` ).focus();
				} );
				b.dataset.pages = v;
				b.setAttribute( 'aria-pressed', String( f.view === v ) );
				return b;
			} ) );
			for ( const b of f.parts.sorts.children ) {
				const on = b.dataset.sort === a.sort.by;
				b.setAttribute( 'aria-pressed', String( on ) );
				b.classList.toggle( 'down', on && a.sort.down );
			}
			f.list = by[ f.view ];
			f.parts.order.textContent = f.list.length ? say( say( MESSAGES.pickCount, { n: f.list.length } ), { t: every.length } ) : typed ? say( MESSAGES.pickNone, { q: typed } ) : MESSAGES.pickEmpty;
			f.parts.pages.replaceChildren( ...f.list.slice( 0, f.n ).map( ( m, i ) => pageRow( r, x, m, i ) ) );
			const left = Math.min( FIND.more, f.list.length - f.n );
			f.parts.more.replaceChildren( ...( left > 0 ? [ button( 'b', say( MESSAGES.showMore, { n: left } ), () => {
				const at = f.n;
				f.n += FIND.more;
				found( r );
				f.parts.pages.children[ at ].querySelector( 'a' ).focus(); // the button moved down: the focus goes to the first page it added
			} ) ] : [] ) );
			mark( r, f.at );
		}

		/** The page the arrow keys are on (-1: none), as the field tells a screen reader. */
		function mark( r, at ) {
			const f = r.a.finder;
			const rows = [ ...f.parts.pages.children ];
			f.at = Math.max( -1, Math.min( at, rows.length - 1 ) );
			rows.forEach( ( li, i ) => li.classList.toggle( 'at', i === f.at ) );
			const { field } = r.a.nodes.get( f.id );
			if ( f.at < 0 ) {
				field.removeAttribute( 'aria-activedescendant' );
				return;
			}
			field.setAttribute( 'aria-activedescendant', rows[ f.at ].firstElementChild.id );
			rows[ f.at ].scrollIntoView( { block: 'nearest' } );
		}

		/** One page of the picker: its title and address, what it is mapped to already, and its link. Any page can be chosen, one with products too. */
		function pageRow( r, x, m, i ) {
			const a = r.a;
			const pick = a.pick.get( x.id );
			const picked = pick !== undefined && keyOf( pick ) === m.p.key;
			const mine = !! x.url && keyOf( x.url ) === m.p.key;
			const chip = picked ? [ 'change', MESSAGES.pagePicked ] : mine ? [ 'change', MESSAGES.pageMine ] : m.used.length ? [ 'ok', MESSAGES.pageUsed ] : [ '', MESSAGES.pageFree ];
			const row = el( 'li', 'as-o' );
			row.setAttribute( 'role', 'none' );
			row.dataset.page = m.p.key;
			const option = el( 'div' );
			option.id = `as-page-${ x.id }-${ i }`;
			option.setAttribute( 'role', 'option' );
			option.setAttribute( 'aria-selected', String( picked || ( mine && pick === undefined ) ) );
			option.append( el( 'b', '', m.p.name ), el( 'span', 'v', pathOf( m.p.url ) ), el( 'span', 'chip ' + chip[ 0 ], chip[ 1 ] ) );
			const layout = ( a.info.layouts || {} )[ m.p.key ];
			const facts = [
				m.used.length ? say( MESSAGES.pageOfs, { o: named( m.used ) } ) : '',
				m.wanted.length ? say( MESSAGES.pageWants, { o: named( m.wanted ) } ) : '',
				layout ? say( MESSAGES.pageLayout, { l: layout } ) : '',
			].filter( Boolean ).join( ' · ' );
			if ( facts ) {
				option.append( el( 'div', 'v fx', facts ) );
			}
			option.addEventListener( 'click', () => choose( r, x, m.p.url ) );
			const go = el( 'a', '', MESSAGES.open + ' ↗' );
			go.href = m.p.url;
			go.target = '_blank';
			go.rel = 'noopener';
			row.append( option, go );
			return row;
		}

		/** A page of the picker becomes the product's choice, ticked: Save links it, as one pasted in its field. */
		function choose( r, x, url ) {
			const a = r.a;
			pickFor( a, x, x.url && keyOf( url ) === keyOf( x.url ) ? x.url : url );
			closeFinder( r );
			refresh( r, x.id );
			totals( r );
			a.nodes.get( x.id ).field.focus();
		}

		/** The address chosen for a product, ticked when it can be saved; the one it has, or none, takes the choice back. */
		function pickFor( a, x, url ) {
			a.errors.delete( x.id );
			if ( ! url || url === x.url ) {
				a.pick.delete( x.id );
				a.tick.delete( x.id );
			} else {
				a.pick.set( x.id, url );
				a.tick.add( x.id );
			}
		}

		/** A product's field: an address typed or pasted is its choice, anything else searches the site's pages in the picker it opens. */
		function comboOf( r, x ) {
			const a = r.a;
			const combo = el( 'div', 'as-c' );
			const field = el( 'input' );
			field.type = 'text';
			field.inputMode = 'url';
			field.autocomplete = 'off';
			field.spellcheck = false;
			field.placeholder = MESSAGES.choose;
			Object.entries( { role: 'combobox', 'aria-label': say( MESSAGES.pageOf, { t: x.title } ), 'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': `as-pages-${ x.id }` } ).forEach( ( [ k, v ] ) => field.setAttribute( k, v ) );
			field.value = a.pick.has( x.id ) ? a.pick.get( x.id ) : x.url;
			const find = el( 'div', 'as-d' );
			find.hidden = true;
			const isOpen = () => !! a.finder && a.finder.id === x.id;
			const open = () => {
				if ( ! isOpen() ) {
					openFinder( r, x );
					field.select();
				}
			};
			const arrow = button( 'as-a', '', () => {
				if ( isOpen() ) {
					closeFinder( r );
				} else {
					field.focus();
					open();
				}
			} );
			arrow.tabIndex = -1; // the field's arrow keys do the same
			arrow.setAttribute( 'aria-label', MESSAGES.pick );
			field.addEventListener( 'click', open );
			field.addEventListener( 'input', () => {
				const v = field.value.trim();
				if ( ! v || isUrl( v ) ) {
					pickFor( a, x, v );
					refresh( r, x.id );
					totals( r );
				}
				if ( isUrl( v ) ) { // chosen: what is said of it stands under the field
					closeFinder( r );
					return;
				}
				openFinder( r, x ); // not open(): it would select what is being typed
				const f = a.finder;
				Object.assign( f, { q: v, n: FIND.first, at: v ? 0 : -1 } );
				window.clearTimeout( f.typing );
				f.typing = window.setTimeout( () => found( r ), FIND.typeMs );
			} );
			combo.addEventListener( 'keydown', ( e ) => {
				const step = { ArrowDown: 1, ArrowUp: -1 }[ e.key ];
				if ( e.key === 'Escape' && isOpen() ) {
					e.stopPropagation(); // Escape closes the sheet otherwise
					closeFinder( r );
					field.focus();
				} else if ( step && e.target === field ) {
					e.preventDefault();
					if ( isOpen() ) {
						mark( r, Math.max( 0, a.finder.at + step ) );
					} else {
						open();
					}
				} else if ( e.key === 'Enter' && e.target === field && isOpen() ) {
					e.preventDefault();
					window.clearTimeout( a.finder.typing );
					found( r ); // what was typed last, not what was listed before it
					const m = a.finder.list[ a.finder.at ];
					if ( m ) {
						choose( r, x, m.p.url );
					}
				}
			} );
			find.addEventListener( 'mousedown', ( e ) => e.preventDefault() ); // a press in the picker leaves the focus in the field, so typing goes on
			combo.addEventListener( 'focusout', ( e ) => {
				if ( isOpen() && e.relatedTarget && ! combo.contains( e.relatedTarget ) ) {
					closeFinder( r );
				}
			} );
			combo.append( field, arrow, find );
			return { combo, field, find };
		}

		/** The scan's line under the pages: its button, how far it has got, or what it found. */
		function drawScan( r ) {
			const a = r.a;
			const s = a.scan;
			const box = a.finder && a.finder.parts && a.finder.parts.scan;
			if ( ! box ) {
				return;
			}
			if ( s.on ) {
				box.replaceChildren( el( 'span', 'spin' ), ' ' + say( MESSAGES.scanning, { f: s.files, n: s.n } ) + ' ', button( 'lk', MESSAGES.scanStop, () => {
					s.stop = true;
				} ) );
				return;
			}
			box.replaceChildren( ( s.said || MESSAGES.scanWhy ) + ' ', button( 'lk', s.said ? MESSAGES.scanAgain : MESSAGES.scan, () => scan( r ) ) );
		}

		/** Reads the site's sitemap in this browser: the pages a shop's own list leaves out (its landing pages), and a site that refuses the server. */
		async function scan( r ) {
			const a = r.a;
			const s = a.scan;
			Object.assign( s, { on: true, stop: false, files: 0, n: 0, said: '' } );
			drawScan( r );
			let urls = [];
			try {
				urls = await window.__mmiExtSite.sitemap( Object.assign( {
					stopped: () => s.stop || r.a !== a || ! ui.open( r ),
					onStep: ( files, n ) => {
						Object.assign( s, { files, n } );
						drawScan( r );
					},
				}, SCAN ) );
			} catch ( e ) {
				s.said = e.message === 'wall' ? MESSAGES.scanWall : MESSAGES.failed;
			}
			s.on = false;
			if ( urls.length ) {
				const before = knownPages( a ).pages.length;
				s.pages = urls.map( ( u ) => window.__mmiExtSite.own( u ).replace( /[?#].*$/, '' ) ).filter( ( u ) => {
					const file = slugOf( u ).split( '.' ).slice( 1 ).pop();
					return u && new URL( u ).pathname !== '/' && ( ! file || PAGE_FILE.test( file ) );
				} ).map( ( url ) => ( { url, name: nameOf( url ) } ) );
				a.known = null;
				const added = knownPages( a ).pages.length - before;
				s.said = added > 0 ? count( MESSAGES.scanAdded, added ) : MESSAGES.scanSame;
			} else if ( ! s.said && ! s.stop ) {
				s.said = MESSAGES.scanEmpty;
			}
			found( r );
			drawScan( r );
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
			const { combo, field, find } = comboOf( r, x );
			const go = el( 'a', '', MESSAGES.open + ' ↗' );
			go.target = '_blank';
			go.rel = 'noopener';
			f.append( combo, go );
			const line = el( 'div' );
			const acts = el( 'div', 'xl' );
			const away = el( 'div', 'as-s' );
			away.hidden = true;
			main.append( top, el( 'div', 'v', facts ), f, line, acts, away );
			row.append( tick, main );
			a.nodes.set( x.id, { row, tick, chip, field, go, line, acts, find, away } );
			refresh( r, x.id );
			return row;
		}

		/** The pills' counts and the footer's button follow every change. */
		function totals( r ) {
			const a = r.a;
			a.parts.views.replaceChildren( ...VIEWS.filter( ( v ) => v !== 'gone' || a.view === v || many( a, v ) ).map( ( v ) => {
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
			a.finder = null;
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
				out.push( ...markMany( r, shown.filter( ( x ) => x.stock && x.stock.kind === 'missing' ), MESSAGES.soldOut ) );
			} else if ( a.view === 'gone' ) {
				out.push( ...markMany( r, shown, MESSAGES.allGone ) );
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

		/** One button marking listed products as having no maker page: those out of stock (owner 2026-12-17), or whose page is gone. */
		function markMany( r, out, label ) {
			const a = r.a;
			if ( out.length < 2 ) {
				return [];
			}
			return [ button( 'b', say( label, { n: out.length } ), async ( b ) => {
				if ( b.dataset.armed !== '1' ) {
					b.dataset.armed = '1';
					b.textContent = say( MESSAGES.markMany, { n: out.length } );
					return;
				}
				const res = await ui.working( b, MESSAGES.saving, () => ui.ask( { type: 'mapping', url: location.href, op: 'nopage', products: out.map( ( x ) => x.id ) } ) );
				if ( ! res || ! res.ok ) {
					tell( r, 'error', wrong( res ) );
					return;
				}
				const was = res.data.was || {}; // the gone pages taken away
				if ( ! res.data.dry ) {
					const done = new Set( res.data.nopage || [] );
					out.filter( ( x ) => done.has( x.id ) ).forEach( ( x ) => {
						Object.assign( x, { was: was[ x.id ] || '', wasGone: x.gone, url: '', ok: false, gone: false, none: true } );
						a.pick.delete( x.id );
						a.tick.delete( x.id );
					} );
					ui.changed();
				}
				a.known = null;
				list( r );
				tell( r, 'ok', res.data.message || '', ! res.data.dry && Object.keys( was ).length ? { label: MESSAGES.undo, run: ( e ) => putBack( r, was, e.currentTarget ) } : null );
			} ) ];
		}

		/** Undo of markMany(): the gone pages it took away are the products' again. @param was product → address */
		async function putBack( r, was, b ) {
			const res = await ui.working( b, MESSAGES.undoing, () => ui.ask( { type: 'mapping', url: location.href, op: 'putback', pages: was } ) );
			if ( ! res || ! res.ok ) {
				tell( r, 'error', wrong( res ) );
				return;
			}
			const done = new Set( res.data.dry ? [] : res.data.done );
			r.a.rows.filter( ( x ) => done.has( x.id ) ).forEach( ( x ) => Object.assign( x, { url: was[ x.id ], ok: true, gone: true, none: false, was: '' } ) );
			ui.changed();
			list( r );
			tell( r, 'ok', res.data.message || '' );
		}

		/** The sheet's content, built once per list read; answers change its rows in place. */
		function body( r ) {
			const a = r.a;
			if ( ! r.ready ) {
				return a && a.track ? [ trackBox( r ) ] : [];
			}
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
			p.list = el( 'div' );
			p.box.append( p.said, p.going, p.views, q, p.list );
			p.box.addEventListener( 'click', ( e ) => { // a press beside the open picker closes it, also where nothing takes the focus
				if ( a.finder && ! e.composedPath().includes( a.nodes.get( a.finder.id ).find.parentNode ) ) {
					closeFinder( r );
				}
			} );
			list( r );
			return [ p.box ];
		}

		/* ── Saving, and following the reads ─────────────────────────── */

		async function save( r, b ) {
			const a = r.a;
			const go = unsaved( a );
			const was = new Map( go.map( ( x ) => [ x.id, { url: x.url, ok: x.ok, gone: x.gone, none: x.none } ] ) );
			let said = '';
			let bad = '';
			const done = [];
			const away = []; // pages on other sites, kept as pages elsewhere
			r.saving = true;
			a.errors.clear();
			await ui.working( b, MESSAGES.saving, async () => {
				for ( let i = 0; i < go.length && ! bad; i += ASSIGN.page ) {
					const res = await ui.ask( send( 'save', { items: go.slice( i, i + ASSIGN.page ).map( ( x ) => ( { id: x.id, url: a.pick.get( x.id ), was: x.url || '' } ) ) } ) ); // was: the page this sheet shows, so one set in another window since isn't replaced unseen
					const d = ( res && res.data ) || {};
					Object.entries( d.now || {} ).forEach( ( [ id, url ] ) => Object.assign( go.find( ( x ) => x.id === Number( id ) ), { url, ok: url !== '', gone: false, none: false } ) );
					Object.entries( d.errors || {} ).forEach( ( [ id, why ] ) => a.errors.set( Number( id ), why ) );
					if ( ! res || ( ! res.ok && ! d.errors ) ) {
						bad = wrong( res );
					}
					said = d.message || said;
					done.push( ...( d.dry ? [] : d.done || [] ) );
					away.push( ...( d.dry ? [] : d.elsewhere || [] ) );
				}
			} );
			r.saving = false;
			const by = new Map( a.rows.map( ( x ) => [ x.id, x ] ) );
			done.forEach( ( d ) => {
				Object.assign( by.get( d.id ), { url: d.url, ok: true, gone: false, none: false, before: was.get( d.id ) } );
				a.pick.delete( d.id );
				a.tick.delete( d.id );
				a.reads.set( d.id, { state: 'waiting', kind: '', word: MESSAGES.waits } );
			} );
			away.forEach( ( d ) => {
				by.get( d.id ).other = d.url;
				a.pick.delete( d.id );
				a.tick.delete( d.id );
				a.away = a.away === d.id ? 0 : a.away; // found: its searches close
			} );
			a.saved = done.map( ( d ) => d.id );
			go.forEach( ( x ) => refresh( r, x.id ) );
			totals( r );
			a.known = null; // a pasted page is one of the site's now
			if ( done.length > 1 ) {
				said = said.replace( /^\d+/, String( done.length ) ); // several requests: one count
			}
			tell( r, bad || a.errors.size ? 'error' : 'ok', bad || said, done.length ? { label: MESSAGES.undo, run: ( e ) => undo( r, e.currentTarget ) } : null );
			if ( done.length || away.length ) {
				ui.changed();
			}
			if ( done.length ) {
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
			a.known = null; // the pages they had before are back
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
			let seen = '';
			let last = Date.now();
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
				const news = JSON.stringify( [ ...a.reads ] );
				if ( news !== seen ) {
					seen = news;
					last = Date.now();
				}
				going( r, res.data.busy, Date.now() - last );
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

		/** How far the saved pages' reads are. @param quiet milliseconds since any of them got on */
		function going( r, busy, quiet ) {
			const all = [ ...r.a.reads.values() ];
			const done = all.filter( ( x ) => x.state === 'done' ).length;
			const stalled = quiet >= ASSIGN.stallMs;
			const box = el( 'div', 'as-g' + ( stalled ? ' is-stalled' : '' ) );
			const bar = el( 'progress' );
			bar.max = all.length;
			bar.value = done;
			box.append( el( 'span', 'spin' ), say( MESSAGES.reading, { d: done, n: all.length } ) + ( busy ? MESSAGES.waitsLoad : '' ) + ( stalled ? say( MESSAGES.readingStall, { l: lasted( quiet ) } ) : '' ), bar );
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
