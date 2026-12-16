/**
 * The panel on a page that sells one product several ways (owner 2026-12-16, one maker page for every update, crossgrade and
 * student version of a product): the page confirmed once for all of them, the parts they share set once, from the page or
 * from the one of them that has most, and what sets each apart, a row each. One review and one write for all of it.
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
		sameHelp: 'Choose where each part comes from, once.',
		from: 'Take it from',
		leave: 'Leave as it is',
		changes: '%n will change',
		noChange: 'No change',
		pick: 'Pick it on this page',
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
		.gr-s select, .gr-s input { width: 100%; min-height: 32px; padding: 4px 8px; border: 1px solid #8c8f94; border-radius: 4px; background: #fff; color: #1d2327; font: inherit; font-size: 13px; }
		.gr-s select:focus-visible, .gr-s input:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
		.gr-t { display: block; width: 100%; padding: 0; border: 0; background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; }
		.gr-t:hover .l { color: var(--mmi-accent); text-decoration: underline; }
		.gr-t:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 2px; border-radius: 3px; }
		.gr-t .pr { flex: none; color: #1d2327; }
		.gr-e { display: grid; gap: 2px; margin-top: 6px; padding: 4px 10px 10px; border-radius: 6px; background: var(--mmi-accent-soft); }
		.gr-e .row2 { margin-top: 8px; }
		.gr-l { margin: 4px 0 0 16px; padding: 0; color: #50575e; font-size: 12px; }
	`;

	/** @param ui panel.js's helpers: el, act, ask, working, answered, notice, spinning, pageCopy, exampleBody, peekOn, peekOff, showReview, redraw, draw */
	function create( ui ) {
		const { el } = ui;
		let chosen = { key: '', src: {}, facts: {}, open: 0 };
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
			return id === '' ? null : p.sources.find( ( s ) => s.id === id ) || p.sources[ 0 ] || null;
		};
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
		const send = ( g, op, more ) => ui.ask( Object.assign( { type: 'group', url: location.href, key: g.key, op }, more || {} ) );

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

		function partRow( p ) {
			const row = el( 'div', 'row' );
			const txt = el( 'div' );
			const line = el( 'div', 'lh' );
			const now = sourceOf( p );
			line.append( el( 'div', 'l', p.label ), el( 'span', 'chip' + ( now ? ' change' : '' ), now ? MESSAGES.changes.replace( '%n', now.n ) : MESSAGES.noChange ) );
			txt.append( line, el( 'div', 'v', p.now ) );
			if ( p.sources.length ) {
				const s = select( [ ...p.sources.map( ( x ) => [ x.id, x.label ] ), [ '', MESSAGES.leave ] ], now ? now.id : '' );
				s.addEventListener( 'change', () => {
					chosen.src[ p.key ] = s.value;
					again( 'g-src-' + p.key );
				} );
				txt.append( field( MESSAGES.from, s, 'g-src-' + p.key ) );
			}
			if ( p.pick ) {
				txt.append( button( 'lk', MESSAGES.pick + ' ›', ( b ) => ui.act( p.pick, b ) ) );
			}
			row.append( txt );
			if ( p.find ) {
				row.classList.add( 'shows' );
				points( row, { key: 'group:' + p.key, find: p.find } );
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
			return ( f.offer === 'crossgrade' && r.competitive ? MESSAGES.competitive : word( g.offers, f.offer ) ) + ( f.from ? ' from ' + f.from : '' ) + ( f.audience === 'retail' ? '' : ', ' + word( g.audiences, f.audience ) );
		};

		function editor( g, r ) {
			const f = factsOf( r );
			const box = el( 'div', 'gr-e' );
			const offer = select( g.offers, f.offer );
			const from = el( 'input' );
			from.type = 'text';
			from.maxLength = 250;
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
			from.addEventListener( 'keydown', ( e ) => e.key === 'Enter' && keep( true ) );
			const acts = el( 'div', 'row2' );
			acts.append( button( 'b', MESSAGES.keep, () => keep( true ) ) );
			if ( chosen.facts[ r.id ] ) {
				acts.append( button( 'b', MESSAGES.putBack, () => {
					delete chosen.facts[ r.id ];
					again( 'g-row-' + r.id );
				} ) );
			}
			box.append( field( MESSAGES.buys, offer, 'g-offer' ), field( MESSAGES.owns, from, 'g-from' ), field( MESSAGES.audience, aud, 'g-aud' ), acts );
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
			t.append( line, el( 'span', 'v', [ r.sku, '#' + r.id, r.here ? MESSAGES.here : '' ].filter( Boolean ).join( ' · ' ) ) );
			txt.append( t );
			const fixed = chosen.facts[ r.id ];
			if ( fixed ) {
				txt.append( el( 'span', 'chip change', MESSAGES.corrected ) );
			} else if ( r.check ) {
				const c = el( 'div', 'v' );
				c.append( el( 'span', 'chip review', MESSAGES.check ), ' ' + r.check );
				txt.append( c );
				if ( r.use ) {
					txt.append( button( 'b also', MESSAGES.use.replace( '%t', r.use ), () => {
						correct( r, Object.assign( factsOf( r ), { from: r.use } ) );
						again( 'g-row-' + r.id );
					} ) );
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
				chosen = { key: g.key, src: {}, facts: {}, open: 0 };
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
			if ( g.parts.length ) {
				out.push( section( MESSAGES.same.replace( '%n', g.n ), null, MESSAGES.sameHelp, g.parts.map( partRow ) ) );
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
			g.parts.forEach( ( p ) => {
				const s = sourceOf( p );
				if ( s ) {
					src[ p.key ] = s.id;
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
				ui.showReview( r );
				send( g, 'review', { src, facts: chosen.facts, html } ).then( ( res ) => {
					r.busy = '';
					if ( res && res.ok ) {
						r.data = res.data;
					} else {
						r.error = ( res && res.data && res.data.message ) || ui.failed;
					}
					ui.redraw( r );
				} );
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
				line.append( flip( 'list:' + p.key, MESSAGES.list ), ' · ', flip( 'ex:' + p.key, MESSAGES.example.replace( '%t', p.products[ 0 ].label ) ) );
				card.append( line );
				if ( r.shown[ 'list:' + p.key ] ) {
					const ul = el( 'ul', 'gr-l' );
					p.products.forEach( ( x ) => ul.append( el( 'li', '', `${ x.label } · #${ x.id }` ) ) );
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
					chosen = { key: r.g.key, src: {}, facts: {}, open: 0 }; // written: what is left to do is the server's to say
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
