/**
 * A product's pictures before and after, in the panel (owner 2026-12-16: mapped pictures "mostly should replace the existing
 * images or the user should be able to decide that globally per product or be able to manage the images before and after";
 * and the row showed none of them, nor where they are on the page).
 *
 * Every picture is a tile, the product's and its page's: the ones used in order, the first one leading, then the ones left
 * out. Click a tile to use it or leave it out; drag it, or Alt+arrows, to move it; Alt+Home to make it lead: the Workbench's
 * Pictures to pick, in the panel. Pointing at a tile outlines that picture on the page and brings it into view.
 *
 * A set is a list of tokens (PictureSet): "att:ID", the store's, or an address, the page's. panel.js and group.js keep the set
 * and commit it; this only makes, compares and draws it.
 */
( function () {
	'use strict';

	const MESSAGES = {
		replace: 'Replace',
		add: 'Add',
		keep: 'Keep',
		replaceHelp: 'The page’s pictures take the place of the product’s',
		addHelp: 'The page’s pictures the product lacks are added after its own',
		keepHelp: 'The product’s pictures stay as they are',
		hows: 'What the page’s pictures do',
		lead: 'Lead',
		now: 'Now',
		page: 'Page',
		maybe: 'Page, maybe the same',
		use: 'Use this picture',
		drop: 'Leave this picture out',
		move: 'Drag to move it, or press Alt and an arrow key',
		never: 'Never put this picture on the product',
		after: [ 'Afterwards: 1 picture', 'Afterwards: %n pictures' ],
		off: '%n of its %t come off',
		joined: '%n new',
		order: 'in another order',
		same: 'As it is now',
		many: [ '1 picture', '%n pictures' ],
		comesOff: 'Comes off',
		on: 'On this page',
		away: 'Not on this page as shown',
		from: 'from %h',
		uploaded: 'uploaded to the store',
		point: 'Point at a picture to find it on the page.',
		last: 'Keep at least one picture.',
		small: [ '1 is kept here at 800 px. The maker’s is larger.', '%n are kept here at 800 px. The maker’s are larger.' ],
		getLarge: [ 'Get the larger copy', 'Get the %n larger copies' ],
		getLargeHelp: 'Adds the maker’s larger copy to each, for zoom and sharp screens. The pictures and their order stay as they are, and every product that shares them gets it.',
	};

	const CSS = `
		.gal { margin-top: 6px; cursor: default; }
		.gal .gs { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; margin-bottom: 8px; }
		.gal .gl { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none; }
		.gal .gt { position: relative; width: 60px; }
		.gal .gi { display: block; width: 60px; height: 60px; padding: 0; border: 1px solid #8c8f94; border-radius: 4px; background: #fff; overflow: hidden; cursor: pointer; }
		.gal .gi img { display: block; width: 100%; height: 100%; object-fit: contain; }
		.gal .gi:hover, .gal .gi:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.gal .gt.lead .gi { border: 2px solid var(--mmi-accent); }
		.gal .gt.out .gi { border-style: dashed; opacity: .45; }
		.gal .gt.out .gi:hover, .gal .gt.out .gi:focus-visible { opacity: 1; }
		.gal .gt.over .gi { box-shadow: -3px 0 0 var(--mmi-accent); }
		.gal .gn { position: absolute; left: 3px; top: 3px; padding: 0 5px; border-radius: 3px; background: var(--mmi-accent); color: #fff; font-size: 10.5px; line-height: 15px; pointer-events: none; }
		.gal .gf { display: block; color: #50575e; font-size: 11px; line-height: 1.3; text-align: center; }
		.gal .gx { position: absolute; top: -6px; right: -6px; width: 18px; height: 18px; padding: 0; border: 0; border-radius: 50%; background: #d63638; color: #fff; font-size: 12px; line-height: 18px; cursor: pointer; }
		.gal .gd { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; margin-top: 6px; color: #50575e; font-size: 12px; }
		.gal .gw { margin-top: 6px; color: #50575e; font-size: 12px; overflow-wrap: anywhere; }
	`;

	/** @param ui { el, root, peekOn( look ) → how many boxes it outlined } */
	function create( ui ) {
		const { el } = ui;
		const same = ( a, b ) => a.length === b.length && a.every( ( t, i ) => t === b[ i ] );
		const own = ( g ) => g.now.map( ( x ) => x.t );
		/** The page's picture as it would be used: the product's own copy of it, unless the page's is sharper. */
		const used = ( x ) => ( x.kind === 'have' && x.of ? x.of : x.t );
		/** The set each way gives. A page with no pictures changes nothing. */
		function preset( g, how ) {
			const now = own( g );
			if ( how === 'keep' || ! g.page.length ) {
				return now;
			}
			if ( how === 'replace' ) {
				return [ ...new Set( g.page.map( used ) ) ];
			}
			const better = new Map( g.page.filter( ( x ) => x.kind === 'sharper' && x.of ).map( ( x ) => [ x.of, x.t ] ) );
			return [ ...new Set( [ ...now.map( ( t ) => better.get( t ) || t ), ...g.page.filter( ( x ) => x.kind === 'new' ).map( ( x ) => x.t ) ] ) ];
		}

		/** What the set does to the product, in words. */
		function said( g, set, one ) { // one: about one product, not a set for several
			const now = own( g );
			if ( same( set, now ) ) {
				return one ? MESSAGES.same : MESSAGES.many[ set.length === 1 ? 0 : 1 ].replace( '%n', set.length );
			}
			const off = now.filter( ( t ) => ! set.includes( t ) ).length;
			const add = set.filter( ( t ) => ! now.includes( t ) ).length;
			return [
				MESSAGES.after[ set.length === 1 ? 0 : 1 ].replace( '%n', set.length ),
				add ? MESSAGES.joined.replace( '%n', add ) : '',
				off ? MESSAGES.off.replace( '%n', off ).replace( '%t', now.length ) : '',
				add || off ? '' : MESSAGES.order,
			].filter( Boolean ).join( ' · ' );
		}

		function switcher( how, onHow ) {
			const box = el( 'span', 'ps' );
			box.setAttribute( 'role', 'group' );
			box.setAttribute( 'aria-label', MESSAGES.hows );
			[ 'replace', 'add', 'keep' ].forEach( ( k ) => {
				const b = el( 'button', '', MESSAGES[ k ] );
				b.type = 'button';
				b.title = MESSAGES[ `${ k }Help` ];
				b.setAttribute( 'aria-pressed', String( how === k ) );
				b.addEventListener( 'click', () => onHow( k ) );
				box.append( b );
			} );
			return box;
		}

		/**
		 * o: { g: { now, page }, set, how ('' set by hand; undefined: no switch), onHow, onSet( set ), look: what the row
		 * itself outlines, onNever( address ), onDetail( button ) }
		 */
		function view( o ) {
			const { g, set } = o;
			const tiles = new Map( [ ...g.now, ...g.page.filter( ( x ) => used( x ) === x.t ) ].map( ( x ) => [ x.t, x ] ) );
			const mine = new Set( own( g ) );
			const box = el( 'div', 'gal' );
			const list = el( 'ul', 'gl' );
			const note = el( 'div', 'gw', MESSAGES.point );
			note.setAttribute( 'role', 'status' );
			const change = ( next, t ) => {
				if ( ! next.length ) {
					note.textContent = MESSAGES.last;
					return;
				}
				o.onSet( next );
				const again = [ ...ui.root.querySelectorAll( '.gal .gt' ) ].find( ( x ) => x.dataset.t === t );
				if ( again ) {
					again.querySelector( '.gi' ).focus( { preventScroll: true } );
				}
			};
			const toggle = ( t ) => change( set.includes( t ) ? set.filter( ( x ) => x !== t ) : [ ...set, t ], t );
			const place = ( t, at ) => {
				const rest = set.filter( ( x ) => x !== t );
				rest.splice( Math.max( 0, Math.min( at, rest.length ) ), 0, t );
				change( rest, t );
			};
			const tile = ( x ) => {
				const at = set.indexOf( x.t );
				const li = el( 'li', 'gt' + ( at === 0 ? ' lead' : at < 0 ? ' out' : '' ) );
				li.dataset.t = x.t;
				const b = el( 'button', 'gi' );
				b.type = 'button';
				b.setAttribute( 'aria-pressed', String( at >= 0 ) );
				const where = x.from || ( x.kind ? '' : MESSAGES.uploaded );
				b.setAttribute( 'aria-label', `${ at >= 0 ? MESSAGES.drop : MESSAGES.use } (${ at === 0 ? MESSAGES.lead : at > 0 ? at + 1 : mine.has( x.t ) ? MESSAGES.now : MESSAGES.page })` );
				b.title = ( at >= 0 ? `${ MESSAGES.drop }. ${ MESSAGES.move }` : MESSAGES.use );
				const img = el( 'img' );
				img.alt = '';
				img.draggable = false; // the tile is dragged, not its file
				img.referrerPolicy = 'no-referrer';
				img.loading = 'lazy';
				if ( /^https?:\/\//i.test( x.i ) ) {
					img.src = x.i;
				}
				b.append( img );
				b.addEventListener( 'click', () => toggle( x.t ) );
				b.addEventListener( 'keydown', ( e ) => {
					const to = e.altKey && at >= 0 ? { ArrowLeft: at - 1, ArrowUp: at - 1, ArrowRight: at + 1, ArrowDown: at + 1, Home: 0 }[ e.key ] : undefined;
					if ( to !== undefined ) {
						e.preventDefault();
						e.stopPropagation();
						place( x.t, to );
					}
				} );
				li.append( b );
				if ( at >= 0 ) {
					li.append( el( 'span', 'gn', at === 0 ? MESSAGES.lead : String( at + 1 ) ) );
				}
				li.append( el( 'span', 'gf', mine.has( x.t ) ? ( at < 0 ? MESSAGES.comesOff : MESSAGES.now ) : x.kind === 'maybe' ? MESSAGES.maybe : MESSAGES.page ) );
				if ( o.onNever && ! mine.has( x.t ) ) {
					const no = el( 'button', 'gx', '×' );
					no.type = 'button';
					no.title = MESSAGES.never;
					no.setAttribute( 'aria-label', MESSAGES.never );
					no.addEventListener( 'click', () => o.onNever( x.t, no ) );
					li.append( no );
				}
				[ 'mouseenter', 'focusin' ].forEach( ( type ) => li.addEventListener( type, ( e ) => {
					e.stopPropagation(); // the row would outline all of them
					const n = ui.peekOn( { keys: x.m, pics: true } );
					note.textContent = [ n ? MESSAGES.on : MESSAGES.away, where === MESSAGES.uploaded ? where : where ? MESSAGES.from.replace( '%h', where ) : '' ].filter( Boolean ).join( ', ' );
				} ) );
				li.addEventListener( 'mouseleave', () => {
					note.textContent = MESSAGES.point;
					ui.peekOn( o.look );
				} );
				li.draggable = true;
				li.addEventListener( 'dragstart', ( e ) => {
					e.dataTransfer.effectAllowed = 'move';
					e.dataTransfer.setData( 'text/plain', x.t );
					list.dataset.moving = x.t;
				} );
				li.addEventListener( 'dragend', () => delete list.dataset.moving );
				li.addEventListener( 'dragover', ( e ) => {
					if ( list.dataset.moving && at >= 0 ) {
						e.preventDefault();
						li.classList.add( 'over' );
					}
				} );
				li.addEventListener( 'dragleave', () => li.classList.remove( 'over' ) );
				li.addEventListener( 'drop', ( e ) => {
					const t = list.dataset.moving;
					if ( t && at >= 0 && t !== x.t ) {
						e.preventDefault();
						place( t, at );
					}
				} );
				return li;
			};
			const head = el( 'div', 'gs' );
			if ( o.how !== undefined && g.page.length ) {
				head.append( switcher( o.how, o.onHow ) );
			}
			head.append( el( 'span', 'v', said( g, set, o.how !== undefined ) ) );
			list.append( ...set.filter( ( t ) => tiles.has( t ) ).map( ( t ) => tile( tiles.get( t ) ) ), ...[ ...tiles.values() ].filter( ( x ) => ! set.includes( x.t ) ).map( tile ) );
			box.append( head, list, note );
			const d = g.detail;
			if ( d && o.onDetail && ( d.n || d.said ) ) { // the larger copies these pictures lack
				const line = el( 'div', 'gd' );
				if ( d.busy ) {
					line.append( el( 'span', 'spin' ) );
				}
				const many = d.n === 1 ? 0 : 1;
				line.append( el( 'span', '', d.busy || ( d.said && ! d.n ) ? d.said : MESSAGES.small[ many ].replace( '%n', d.n ) ) );
				if ( d.n && ! d.busy ) {
					const get = el( 'button', 'b', MESSAGES.getLarge[ many ].replace( '%n', d.n ) );
					get.type = 'button';
					get.title = MESSAGES.getLargeHelp;
					get.addEventListener( 'click', () => o.onDetail( get ) );
					line.append( get );
				}
				box.append( line );
			}
			return box;
		}

		/** What finds any of these pictures on a page. */
		const keysOf = ( g ) => [ ...g.now, ...g.page ].flatMap( ( x ) => x.m );

		return { preset, same, own, view, keysOf };
	}

	window.__mmiExtGallery = { CSS, create };
}() );
