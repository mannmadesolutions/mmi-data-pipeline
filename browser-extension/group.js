/**
 * The panel on a page that sells one product several ways (owner 2026-12-16, one maker page for every update, crossgrade and
 * student version of a product): the page confirmed once for all of them, the parts they share set once, from the page or
 * from the one of them that has most, and what sets each apart, a row each. One review and one write for all of it.
 *
 * Each shared part names the products it goes to, by whole title, all ticked at first (owner 2026-12-16: "the user needs to
 * see/be aware and manage which products … each row will affect"), and what the page sells is set beside what the store does.
 *
 * The server describes it (`panel.group`, GroupPanel); panel.js draws the panel round it and hands this its helpers (`ui`).
 * What was chosen here is kept while the panel is open (`chosen`), so a redraw loses nothing. Text is drawn as text.
 */
( function () {
	'use strict';

	const MESSAGES = {
		askPage: 'Is this the page for all %n?',
		yes: 'Yes, for all %n',
		isPage: 'This is the page for all %n',
		confirmed: 'Confirmed',
		putBack: 'Put back',
		same: 'The same for all %n',
		sameHelp: 'Choose where each part comes from, and which products get it.',
		both: 'This page and your store',
		mine: 'Only in your store (%n)',
		notMine: 'None of your products matches this one',
		goes: 'Goes to all %n products it would change',
		goesSome: 'Goes to %k of the %n products it would change',
		goesNone: 'Goes to no product: nothing changes',
		all: 'Select all',
		noneOf: 'Select none',
		every: 'Use this selection for every part',
		nothing: 'nothing to change',
		from: 'Take it from',
		leave: 'Leave as it is',
		changes: '%n will change',
		noChange: 'No change',
		pick: 'Pick it on this page',
		useList: 'Use this page’s list (%n)',
		showList: 'Show the list',
		oneSet: 'One set for all of them, as shown below',
		oneSetHelp: 'These take the place of the pictures of each product ticked.',
		apart: 'What sets each apart',
		toCheck: '%n to check',
		allSet: 'All set',
		check: 'Check',
		corrected: 'Will change',
		here: 'on this page',
		use: 'Use “%t”',
		buys: 'What they buy',
		owns: 'What they must own',
		audience: 'Who it’s for',
		keep: 'Keep',
		alone: 'Open it on its own',
		none: 'Nothing chosen to change',
		first: 'Answer the question above first. Then you can review and commit.',
		review: [ 'Review 1 change', 'Review %n changes' ],
		sheet: 'What committing does to %t',
		reads: 'Reading the page and checking each product…',
		write: [ 'Commit to 1 product', 'Commit to %n products' ],
		back: 'Close',
		products: '%n products',
		list: 'List them',
		example: 'See it on %t',
		toReview: 'The product’s own text stays until the proposal is approved in Review.',
		note: 'Copies only fill what is empty, and pictures are added. Afterwards, Undo in the panel puts the products back.',
		was: 'Was: %t',
		competitive: 'Competitive crossgrade',
		working: 'Working…',
		undo: 'Undo',
	};

	const SAID_MAX = 80;

	const CSS = `
		.gq { margin: 0 0 14px; padding: 10px 12px; border: 1px solid var(--mmi-accent-line); border-radius: 6px; background: var(--mmi-accent-soft); }
		.gq b { display: block; font-size: 13.5px; }
		.gq .v { color: #50575e; font-size: 12px; }
		.gq button.b { margin-top: 8px; }
		.gq.ok { display: flex; align-items: center; gap: 8px; }
		.gq.ok b { flex: 1; font-size: 13px; }
		.gsec h2 .chip { text-transform: none; letter-spacing: 0; }
		.gsec > .more { padding: 0 0 4px; }
		.gr-s { display: grid; gap: 3px; margin-top: 6px; color: #50575e; font-size: 12px; }
		.gr-s textarea { min-height: 60px; resize: vertical; }
		.gr-s select, .gr-s input, .gr-s textarea { box-sizing: border-box; width: 100%; min-height: 32px; padding: 4px 8px; border: 1px solid #8c8f94; border-radius: 4px; background: #fff; color: #1d2327; font: inherit; font-size: 13px; }
		.gr-s select:focus-visible, .gr-s input:focus-visible, .gr-s textarea:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.gr-t { display: block; width: 100%; padding: 0; border: 0; background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; }
		.gr-t:hover .l { color: var(--mmi-accent); text-decoration: underline; }
		.gr-t:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 2px; border-radius: 3px; }
		.gr-t .pr { flex: none; color: #1d2327; }
		.gr-t > .v { display: block; }
		.gr-t > .v .chip { margin-left: 6px; }
		.gr-e { display: grid; gap: 2px; margin-top: 6px; padding: 4px 10px 10px; border-radius: 6px; background: var(--mmi-accent-soft); }
		.gr-e .row2 { display: flex; gap: 8px; margin-top: 8px; }
		.gr-e > .lk { justify-self: start; }
		.gr-g { margin-top: 6px; padding: 4px 10px 8px; border: 1px solid #dcdcde; border-radius: 6px; background: #fff; }
		.gr-g label { display: flex; align-items: flex-start; gap: 8px; padding: 5px 0; border-top: 1px solid #f0f0f1; color: #1d2327; font-size: 13px; line-height: 1.4; cursor: pointer; }
		.gr-g label:first-of-type { border-top: 0; }
		.gr-g label.off { color: #646970; cursor: default; }
		.gr-g input { flex: none; margin: 2px 0 0; accent-color: var(--mmi-accent); }
		.gr-g label > span { flex: 1; min-width: 0; overflow-wrap: anywhere; }
		.gr-g .v { display: block; }
		.gsec .row > div > .lk { display: block; margin-top: 6px; text-align: left; }
		.gr-a { display: flex; flex-wrap: wrap; gap: 4px 12px; }
		.gr-o { margin: 6px 0 0; padding: 0; list-style: none; }
		.gr-o li { padding: 5px 0; border-top: 1px solid #f0f0f1; font-size: 13px; }
		.gr-o .lh .l { flex: 1; min-width: 0; }
		.gr-l { margin: 4px 0 0 16px; padding: 0; color: #50575e; font-size: 12px; }
	`;

	/** @param ui panel.js's helpers: el, act, ask, reading, lookLine, stockOn, getDetail, working, answered, notice, spinning, pageCopy, exampleBody, peekOn, peekOff, showReview, redraw, draw, and gallery (gallery.js) */
	function create( ui ) {
		const { el } = ui;
		const fresh = ( key ) => ( { key, src: {}, off: {}, facts: {}, open: 0, lists: {}, set: null } ); // set: the pictures for all, changed here; off: part → the products a person left out of it
		let chosen = fresh( '' );
		const count = ( words, n ) => words[ n === 1 ? 0 : 1 ].replace( '%n', n );
		const button = ( cls, text, run ) => {
			const b = el( 'button', cls, text );
			b.type = 'button';
			b.addEventListener( 'click', () => run( b ) );
			return b;
		};
		/** A part's source: what was chosen, while the server still offers it, else the one that helps most. */
		const sourceOf = ( p ) => {
			const id = chosen.src[ p.key ];
			const all = sourcesOf( p );
			return id === '' ? null : all.find( ( s ) => s.id === id ) || all.find( ( s ) => s.ids.length ) || all[ 0 ] || null;
		};
		/** The set of pictures for all of them: the server's, or as changed here. */
		const setOf = ( p ) => chosen.set || ui.gallery.own( p.gallery );
		/** Where a part can come from. One set of pictures for all (PageGroups' 'same') helps every product that hasn't exactly that set. */
		function sourcesOf( p ) {
			if ( ! p.gallery || ! ui.gallery ) {
				return p.sources;
			}
			const ids = Object.keys( p.gallery.have ).filter( ( id ) => ! ui.gallery.same( p.gallery.have[ id ], setOf( p ) ) ).map( Number );
			return [ { id: 'same', label: MESSAGES.oneSet, ids }, ...p.sources.filter( ( s ) => s.id !== 'same' ) ];
		}
		/** The products a part goes to: those its source would change, less the ones left out here. */
		const goesTo = ( p, s ) => ( s ? s.ids.filter( ( id ) => ! ( chosen.off[ p.key ] || [] ).includes( id ) ) : [] );
		/** A product's facts with the corrections made here. */
		const factsOf = ( r ) => Object.assign( { offer: r.offer, from: r.from, audience: r.audience }, chosen.facts[ r.id ] || {} );
		const correct = ( r, f ) => {
			const now = { offer: f.offer, from: f.from.trim(), audience: f.audience };
			if ( now.offer === r.offer && now.from === r.from && now.audience === r.audience ) {
				delete chosen.facts[ r.id ];
			} else {
				chosen.facts[ r.id ] = now;
			}
		};
		/** What must be owned, cut to fit a line (OfferFacts::short()). */
		const short = ( t ) => ( t.length > SAID_MAX ? t.slice( 0, SAID_MAX ).replace( /[ ,]+$/, '' ) + '…' : t );
		/** Points at what must be owned on the page itself (block.js): its words join the corrections. */
		const pickOwned = ( r ) => button( 'lk', MESSAGES.pick + ' ›', ( b ) => ui.act( { kind: 'owns', product: r.id, title: r.title, take: ( text ) => {
			correct( r, Object.assign( factsOf( r ), { from: text } ) );
			chosen.open = r.id;
			ui.draw();
		} }, b ) );
		/** Draws the panel again and puts the focus back on what was used. */
		const again = ( id ) => {
			ui.draw();
			const e = id && ui.root.getElementById( id );
			if ( e ) {
				e.focus( { preventScroll: true } );
			}
		};
		const points = ( row, look ) => {
			[ 'mouseenter', 'focusin' ].forEach( ( t ) => row.addEventListener( t, () => ui.peekOn( look ) ) );
			[ 'mouseleave', 'focusout' ].forEach( ( t ) => row.addEventListener( t, ui.peekOff ) );
		};
		const groupAsk = ( g, op, more ) => Object.assign( { type: 'group', url: location.href, key: g.key, op }, more || {} );
		const send = ( g, op, more ) => ui.ask( groupAsk( g, op, more ) );

		function question( g ) {
			const box = el( 'div', g.confirmed ? 'gq ok' : 'gq' );
			const say = async ( op, b ) => ui.answered( await ui.working( b, MESSAGES.working, () => send( g, op ) ) );
			if ( g.confirmed ) {
				box.append( el( 'b', '', MESSAGES.isPage.replace( '%n', g.n ) ), el( 'span', 'chip ok', MESSAGES.confirmed ), button( 'lk', MESSAGES.putBack, ( b ) => say( 'unconfirm', b ) ) );
			} else {
				box.append( el( 'b', '', MESSAGES.askPage.replace( '%n', g.n ) ), el( 'div', 'v', g.ask || '' ), button( 'b pr', MESSAGES.yes.replace( '%n', g.n ), ( b ) => say( 'confirm', b ) ) );
			}
			return box;
		}

		function field( label, control, id ) {
			const l = el( 'label', 'gr-s', label );
			control.id = id;
			l.append( control );
			return l;
		}
		function select( choices, value ) {
			const s = el( 'select' );
			choices.forEach( ( [ v, text ] ) => {
				const o = el( 'option', '', text );
				o.value = v;
				o.selected = v === value;
				s.append( o );
			} );
			return s;
		}

		/** Which products a part goes to: every one of them by its whole title, ticked, or why it has nothing to change. */
		function goesList( g, p, now ) {
			const to = goesTo( p, now );
			const out = [];
			const said = to.length === now.ids.length ? MESSAGES.goes : to.length ? MESSAGES.goesSome : MESSAGES.goesNone;
			const open = !! chosen.lists[ p.key ];
			const t = button( 'lk', said.replace( '%n', now.ids.length ).replace( '%k', to.length ) + ( open ? ' ▴' : ' ▾' ), () => {
				chosen.lists[ p.key ] = ! open;
				again( 'g-to-' + p.key );
			} );
			t.id = 'g-to-' + p.key;
			t.setAttribute( 'aria-expanded', String( open ) );
			out.push( t );
			if ( ! open ) {
				return out;
			}
			const set = ( off, id ) => {
				chosen.off[ p.key ] = off;
				again( id );
			};
			const box = el( 'div', 'gr-g' );
			const acts = el( 'div', 'gr-a' );
			const bulk = ( id, text, run ) => {
				const b = button( 'lk', text, run );
				b.id = id + p.key;
				acts.append( b );
			};
			bulk( 'g-all-', MESSAGES.all, () => set( [], 'g-all-' + p.key ) );
			bulk( 'g-none-', MESSAGES.noneOf, () => set( now.ids.slice(), 'g-none-' + p.key ) );
			bulk( 'g-every-', MESSAGES.every, () => {
				const off = g.rows.map( ( r ) => r.id ).filter( ( id ) => now.ids.includes( id ) && ! to.includes( id ) );
				g.parts.forEach( ( x ) => {
					chosen.off[ x.key ] = off.slice();
				} );
				again( 'g-every-' + p.key );
			} );
			box.append( acts );
			const line = ( r, can ) => {
				const l = el( 'label', can ? '' : 'off' );
				const c = el( 'input' );
				c.type = 'checkbox';
				c.id = `g-to-${ p.key }-${ r.id }`;
				c.disabled = ! can;
				c.checked = can && to.includes( r.id );
				c.addEventListener( 'change', () => set( c.checked ? ( chosen.off[ p.key ] || [] ).filter( ( id ) => id !== r.id ) : [ ...( chosen.off[ p.key ] || [] ), r.id ], c.id ) );
				const words = el( 'span', '', r.title );
				words.append( el( 'span', 'v', [ '#' + r.id, r.alone || p.have[ r.id ] || '', can || r.alone ? '' : MESSAGES.nothing ].filter( Boolean ).join( ' · ' ) ) );
				l.append( c, words );
				box.append( l );
			};
			g.rows.filter( ( r ) => now.ids.includes( r.id ) ).forEach( ( r ) => line( r, true ) );
			g.rows.filter( ( r ) => ! now.ids.includes( r.id ) ).forEach( ( r ) => line( r, false ) );
			out.push( box );
			return out;
		}

		/** What the page sells beside what the store sells: each of its buy options with the product it is, then the store's own. */
		function pageAndStore( g ) {
			const rows = [ el( 'div', 'v', g.page.say ) ];
			if ( g.page.offers.length ) {
				const list = el( 'ul', 'gr-o' );
				g.page.offers.forEach( ( o ) => {
					const li = el( 'li' );
					const head = el( 'div', 'lh' );
					head.append( el( 'span', 'l', o.label ), el( 'span', 'pr', o.price ) );
					const r = g.rows.find( ( x ) => x.id === o.product );
					li.append( head, el( 'div', 'v', r ? `${ r.title } · #${ r.id }` : MESSAGES.notMine ) );
					if ( o.sel ) {
						li.className = 'shows';
						points( li, { key: 'offer:' + o.sel, sel: o.sel } );
					}
					list.append( li );
				} );
				rows.push( list );
				const own = g.rows.filter( ( r ) => ! r.here );
				if ( own.length ) {
					const open = !! chosen.lists.mine;
					const t = button( 'lk', MESSAGES.mine.replace( '%n', own.length ) + ( open ? ' ▴' : ' ▾' ), () => {
						chosen.lists.mine = ! open;
						again( 'g-mine' );
					} );
					t.id = 'g-mine';
					t.setAttribute( 'aria-expanded', String( open ) );
					rows.push( t );
					if ( open ) {
						const ul = el( 'ul', 'gr-l' );
						own.forEach( ( r ) => ul.append( el( 'li', '', `${ r.title } · #${ r.id }` ) ) );
						rows.push( ul );
					}
				}
			}
			return section( MESSAGES.both, null, '', rows );
		}

		function partRow( g, p ) {
			const row = el( 'div', 'row' );
			const txt = el( 'div' );
			const line = el( 'div', 'lh' );
			const now = sourceOf( p );
			const to = goesTo( p, now );
			line.append( el( 'div', 'l', p.label ), el( 'span', 'chip' + ( to.length ? ' change' : '' ), to.length ? MESSAGES.changes.replace( '%n', to.length ) : MESSAGES.noChange ) );
			txt.append( line, el( 'div', 'v', p.now ) );
			const from = sourcesOf( p );
			if ( from.length ) {
				const s = select( [ ...from.map( ( x ) => [ x.id, x.label ] ), [ '', MESSAGES.leave ] ], now ? now.id : '' );
				s.addEventListener( 'change', () => {
					chosen.src[ p.key ] = s.value;
					again( 'g-src-' + p.key );
				} );
				txt.append( field( MESSAGES.from, s, 'g-src-' + p.key ) );
			}
			const look = p.gallery && ui.gallery ? { key: 'group:' + p.key, keys: ui.gallery.keysOf( p.gallery ), pics: true } : p.find ? { key: 'group:' + p.key, find: p.find } : null;
			if ( p.gallery && ui.gallery ) {
				txt.append( ui.gallery.view( { g: p.gallery, look, set: setOf( p ), onDetail: ( b ) => ui.getDetail( p.gallery.product, b, 'group:' + g.key ), onSet: ( set ) => {
					chosen.set = set;
					chosen.src[ p.key ] = 'same';
					ui.draw();
				} } ) );
			}
			if ( now && now.id === 'same' && now.ids.length ) {
				txt.append( el( 'div', 'v', MESSAGES.oneSetHelp ) );
			}
			if ( now && now.ids.length ) {
				txt.append( ...goesList( g, p, now ) );
			}
			if ( p.pick ) {
				txt.append( button( 'lk', MESSAGES.pick + ' ›', ( b ) => ui.act( p.pick, b ) ) );
			}
			if ( p.look && p.look.length ) {
				txt.append( ui.lookLine( p.look, p.look_lead ) );
			}
			row.append( txt );
			if ( look ) {
				row.classList.add( 'shows' );
				points( row, look );
			}
			return row;
		}

		/** A way to buy it in words, with its corrections: the server's own words while nothing was changed. */
		const named = ( g, r ) => {
			if ( ! chosen.facts[ r.id ] ) {
				return r.label;
			}
			const f = factsOf( r );
			const word = ( list, v ) => ( list.find( ( x ) => x[ 0 ] === v ) || [ '', v ] )[ 1 ];
			return ( f.offer === 'crossgrade' && r.competitive ? MESSAGES.competitive : word( g.offers, f.offer ) ) + ( f.from ? ' from ' + short( f.from ) : '' ) + ( f.audience === 'retail' ? '' : ', ' + word( g.audiences, f.audience ) );
		};

		function editor( g, r ) {
			const f = factsOf( r );
			const box = el( 'div', 'gr-e' );
			const offer = select( g.offers, f.offer );
			const from = el( 'textarea' ); // a competitive crossgrade lists a dozen products
			from.rows = f.from.length > SAID_MAX ? 8 : 2;
			from.maxLength = g.from_max || 250;
			from.value = f.from;
			const aud = select( g.audiences, f.audience );
			const keep = ( done ) => {
				correct( r, { offer: offer.value, from: from.value, audience: aud.value } );
				if ( done ) {
					chosen.open = 0;
					again( 'g-row-' + r.id );
				}
			};
			[ offer, from, aud ].forEach( ( c ) => c.addEventListener( 'input', () => keep( false ) ) ); // kept as it is typed: a redraw loses nothing
			from.addEventListener( 'keydown', ( e ) => {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					keep( true );
				}
			} );
			const acts = el( 'div', 'row2' );
			acts.append( button( 'b', MESSAGES.keep, () => keep( true ) ) );
			if ( chosen.facts[ r.id ] ) {
				acts.append( button( 'b', MESSAGES.putBack, () => {
					delete chosen.facts[ r.id ];
					again( 'g-row-' + r.id );
				} ) );
			}
			box.append( field( MESSAGES.buys, offer, 'g-offer' ), field( MESSAGES.owns, from, 'g-from' ), pickOwned( r ), field( MESSAGES.audience, aud, 'g-aud' ), acts );
			return box;
		}

		function productRow( g, r ) {
			const row = el( 'div', 'row' );
			const txt = el( 'div' );
			const open = chosen.open === r.id;
			const t = button( 'gr-t', '', () => {
				chosen.open = open ? 0 : r.id;
				again( 'g-row-' + r.id );
			} );
			t.id = 'g-row-' + r.id;
			t.setAttribute( 'aria-expanded', String( open ) );
			const line = el( 'span', 'lh' );
			line.append( el( 'span', 'l', named( g, r ) ), el( 'span', 'pr', r.price ) );
			const ids = el( 'span', 'v', [ r.sku, '#' + r.id, r.here ? MESSAGES.here : '' ].filter( Boolean ).join( ' · ' ) );
			if ( r.stock ) {
				const s = el( 'span', 'chip ' + r.stock.kind, r.stock.word );
				s.title = ui.stockOn;
				ids.append( s );
			}
			t.append( line, el( 'span', 'v', r.title ), ids );
			txt.append( t );
			const fixed = chosen.facts[ r.id ];
			if ( fixed ) {
				txt.append( el( 'span', 'chip change', MESSAGES.corrected ) );
			} else if ( r.check ) {
				const c = el( 'div', 'v' );
				c.append( el( 'span', 'chip review', MESSAGES.check ), ' ' + r.check );
				txt.append( c );
				const list = r.list || [];
				if ( list.length ) {
					const id = 'g-list-' + r.id;
					const shown = !! chosen.lists[ id ];
					const t = button( 'lk', MESSAGES.showList + ( shown ? ' ▴' : ' ▾' ), () => {
						chosen.lists[ id ] = ! shown;
						again( id );
					} );
					t.id = id;
					t.setAttribute( 'aria-expanded', String( shown ) );
					txt.append( t );
					if ( shown ) {
						const ul = el( 'ul', 'gr-l' );
						list.forEach( ( x ) => ul.append( el( 'li', '', x ) ) );
						txt.append( ul );
					}
				}
				if ( r.use ) {
					txt.append( button( 'b also', list.length ? MESSAGES.useList.replace( '%n', list.length ) : MESSAGES.use.replace( '%t', r.use ), () => {
						correct( r, Object.assign( factsOf( r ), { from: r.use } ) );
						again( 'g-row-' + r.id );
					} ) );
				} else if ( g.edit && ! open ) { // open: its editor has the same link
					txt.append( pickOwned( r ) );
				}
			}
			if ( r.alone ) {
				txt.append( el( 'div', 'v', r.alone ) );
			}
			if ( open ) {
				if ( g.edit ) {
					txt.append( editor( g, r ) );
				}
				txt.append( button( 'lk', MESSAGES.alone + ' ›', ( b ) => ui.act( { kind: 'focus', product: r.id }, b ) ) );
			}
			row.append( txt );
			if ( r.sel ) {
				row.classList.add( 'shows' );
				points( row, { key: 'group:' + r.id, sel: r.sel } );
			}
			return row;
		}

		function section( title, chip, help, rows ) {
			const s = el( 'div', 'sec gsec' );
			const h = el( 'h2', 'lh', title );
			if ( chip ) {
				h.append( chip );
			}
			s.append( h );
			if ( help ) {
				s.append( el( 'div', 'v more', help ) );
			}
			s.append( ...rows );
			return s;
		}

		/** The group's part of the panel. */
		function draw( g ) {
			if ( chosen.key !== g.key ) {
				chosen = fresh( g.key );
			}
			const out = [];
			if ( g.busy ) {
				out.push( ui.spinning( g.busy ) );
			}
			if ( g.done ) {
				const n = ui.notice( 'ok', g.done );
				n.append( button( 'b', MESSAGES.undo, async ( b ) => ui.answered( await ui.working( b, MESSAGES.working, () => send( g, 'undo' ) ) ) ) );
				out.push( n );
			}
			out.push( question( g ) );
			if ( g.page ) {
				out.push( pageAndStore( g ) );
			}
			if ( g.parts.length ) {
				out.push( section( MESSAGES.same.replace( '%n', g.n ), null, MESSAGES.sameHelp, g.parts.map( ( p ) => partRow( g, p ) ) ) );
			}
			const left = g.rows.filter( ( r ) => r.check && ! chosen.facts[ r.id ] ).length;
			out.push( section( MESSAGES.apart, el( 'span', 'chip ' + ( left ? 'review' : 'ok' ), left ? MESSAGES.toCheck.replace( '%n', left ) : MESSAGES.allSet ), g.note, g.rows.map( ( r ) => productRow( g, r ) ) ) );
			return out;
		}

		/** The footer's button: the review of everything chosen. Nothing while a write runs. */
		function foot( g ) {
			if ( g.busy ) {
				return null;
			}
			if ( ! g.confirmed ) {
				return el( 'div', 's', MESSAGES.first );
			}
			const src = {};
			const only = {};
			let gallery = [];
			g.parts.forEach( ( p ) => {
				const s = sourceOf( p );
				const to = goesTo( p, s );
				if ( to.length ) {
					src[ p.key ] = s.id;
					only[ p.key ] = to;
					gallery = s.id === 'same' ? setOf( p ) : gallery;
				}
			} );
			const n = Object.keys( src ).length + Object.keys( chosen.facts ).length;
			if ( ! n ) {
				return el( 'div', 's', MESSAGES.none );
			}
			return button( 'b pr', count( MESSAGES.review, n ), () => {
				const html = ui.pageCopy();
				if ( ! html ) {
					return;
				}
				const r = { scope: 'group', key: g.key, c: {}, g, parts: [], plans: [], data: null, busy: MESSAGES.reads, error: '', shown: {} };
				const look = { src, only, facts: chosen.facts, gallery, html };
				r.again = async () => {
					r.busy = MESSAGES.reads;
					const res = await ui.reading( groupAsk( g, 'review', look ) );
					r.busy = '';
					if ( res && res.ok ) {
						r.data = res.data;
					} else {
						r.error = ( res && res.data && res.data.message ) || ui.failed;
					}
					ui.redraw( r );
				};
				ui.showReview( r );
				r.again();
			} );
		}

		/** The review's cards: each shared part with its products and one of them before and after, then the corrections. */
		function review( r ) {
			const d = r.data;
			if ( ! d ) {
				return [];
			}
			const out = d.parts.map( ( p ) => {
				const card = el( 'section', 'pc' );
				const h = el( 'h3', '', p.label );
				h.append( el( 'span', '', p.source ) );
				card.append( h );
				if ( p.review ) {
					card.append( el( 'p', 'gl', MESSAGES.toReview ) );
				}
				const flip = ( k, text ) => {
					const b = button( 'lk', text, () => {
						r.shown[ k ] = ! r.shown[ k ];
						ui.redraw( r );
					} );
					b.setAttribute( 'aria-expanded', String( !! r.shown[ k ] ) );
					return b;
				};
				const line = el( 'p', 'gl', MESSAGES.products.replace( '%n', p.products.length ) + '. ' );
				line.append( flip( 'list:' + p.key, MESSAGES.list ), ' · ', flip( 'ex:' + p.key, MESSAGES.example.replace( '%t', p.products[ 0 ].title ) ) );
				card.append( line );
				if ( r.shown[ 'list:' + p.key ] ) {
					const ul = el( 'ul', 'gr-l' );
					p.products.forEach( ( x ) => ul.append( el( 'li', '', `${ x.title } · #${ x.id }` ) ) );
					card.append( ul );
				}
				if ( r.shown[ 'ex:' + p.key ] ) {
					const pane = el( 'div', 'ex' );
					pane.append( ui.exampleBody( p.example.part, p.example.product ) );
					card.append( pane );
				}
				return card;
			} );
			if ( d.facts.length ) {
				const card = el( 'section', 'pc' );
				card.append( el( 'h3', '', MESSAGES.apart ) );
				d.facts.forEach( ( f ) => {
					const x = el( 'p', 'gl' );
					x.append( el( 'b', '', f.now ), ` · #${ f.id }`, el( 'br' ), MESSAGES.was.replace( '%t', f.was ) );
					card.append( x );
				} );
				out.push( card );
			}
			return out;
		}

		function reviewFoot( r, close ) {
			const ft = el( 'div', 'shf' );
			const n = r.data ? r.data.products : 0;
			const go = button( 'b pr', r.busy ? MESSAGES.working : count( MESSAGES.write, n ), async ( b ) => {
				const res = await ui.working( b, MESSAGES.working, () => send( r.g, 'write', { token: r.data.token } ) );
				if ( res && res.ok && ! ( res.data && res.data.dry ) ) {
					chosen = fresh( r.g.key ); // written: what is left to do is the server's to say
				}
				close();
				ui.answered( res );
			} );
			go.disabled = ! n;
			ft.append( go, button( 'b', MESSAGES.back, close ), el( 'div', 's', n ? MESSAGES.note : '' ) );
			return ft;
		}

		return { draw, foot, review, reviewFoot, title: ( r ) => MESSAGES.sheet.replace( '%t', r.g.name ) };
	}

	window.__mmiExtGroup = { CSS, create };
}() );
