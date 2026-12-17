/**
 * MannMade extension, Product Data part: mark which part of a shared maker's page belongs to one product (protocol 15,
 * owner 2026-12-06: one page, rhodesmusic.com's Rhodes V8, serves Rhodes V8 and Rhodes V8 Pro). Opened from the panel's
 * "What each product takes from this page" row of a product.
 *
 * The store finds each product's block on such a page by itself (SharedPages::blocks): a product reads its own block and
 * the parts of the page no product claims, never another product's block. When it finds the wrong block, or none, a
 * person points at the right one here. Hover outlines the box under the pointer (the nearest one holding a picture and
 * some words); a click chooses it; P takes the box around it, C goes back in. Mark it sends the box's selector and the
 * page as drawn; the server keeps the selector for this product on this page and reads the page's products again.
 * Take the mark away (shown when one is kept) lets the store find the block by itself again.
 *
 * Opened from a way to buy's "What they must own" (group.js, owner 2026-12-17: "allow the user to select the DOM element"),
 * the same pointing reads words instead: a list as "A, B or C", anything else as it is written. Nothing is sent: the words
 * go back to the panel (`take`), which shows them before they are committed.
 */
( function () {
	'use strict';

	if ( window.__mmiExtBlock ) {
		window.__mmiExtBlock.show();
		return;
	}

	const HOST_TAG = 'mmi-product-data-block';
	const LIMITS = { words: 40, climb: 12, steps: 8, value: 60, item: 400, owned: 2000 }; // item, owned: OfferFacts::ITEM_TEXT, GroupPanel::FROM_MAX
	const PRICE = /(?:US)?[$€£]\s?\d/;
	const OFFER = /^(?:competitive\s+)?(?:crossgrade|upgrade|update)s?\s+from:?\s+/i; // the heading over what must be owned
	const NAME = /^[A-Za-z_][\w-]*$/; // what the store's selector reader takes as an id or class (VendorMaps::css_to_xpath)
	const AUTO = /\d{4,}|^(?:is|has)-|active|hover|focus|open|show|visible|current|selected|lazy|loaded|animat|swiper-slide-/i; // states and generated names: never part of a kept selector
	const MESSAGES = {
		ownsTitle: 'What must the customer own for %t?',
		ownsHow: 'Point at the list or the sentence that says it. Click to choose it. P: the box around it. C: back in.',
		ownsTake: 'Use these words',
		ownsNone: 'There are no words there. Choose another place.',
		ownsLong: 'That is too much text. Choose a smaller part: the list alone.',
		title: 'Mark the part of this page about %t',
		how: 'Point at the box that is only about %t: its picture and its words. Click to choose it. P: the box around it. C: back in.',
		chosen: 'Chosen: %s',
		none: 'Choose a box on the page first.',
		noSelector: 'This box has no name the store can find again. Press P to take a box around it.',
		mark: 'Mark it',
		unmark: 'Take the mark away',
		cancel: 'Cancel',
		marked: 'The store keeps a mark for this product on this page.',
		wall: 'The page is still behind a check or a sign-in: open it fully, then mark it.',
		reloaded: 'The extension was updated. Reload this page, then mark it again.',
		sending: 'Saving…',
	};
	const THEME = ( window.__mmiExtTheme || {} ).CSS || ''; // the extension's colours (theme.js)
	const CSS = `
		:host { all: initial; }
		.layer { position: fixed; inset: 0; pointer-events: none; z-index: 2147483646; }
		.box { position: fixed; left: 0; top: 0; width: var(--w); height: var(--h); transform: translate(var(--x), var(--y)); border-radius: 2px; }
		.box.hover { border: 2px dashed #1d2327; background: rgba(34,113,177,.08); }
		.box.pick { border: 3px solid var(--mmi-accent); background: rgba(34,113,177,.06); }
		[hidden] { display: none !important; }
		.bar { position: fixed; left: 12px; right: 12px; bottom: 12px; display: flex; flex-direction: column; gap: 8px; padding: 12px 14px; pointer-events: auto; z-index: 2147483647; background: #fff; color: #1d2327; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 8px 28px rgba(0,0,0,.22); font: 13px/1.45 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
		h2 { margin: 0; font-size: 14px; font-weight: 600; }
		.muted { color: #646970; font-size: 12px; }
		code { font: 12px/1.4 ui-monospace, SFMono-Regular, Menlo, monospace; overflow-wrap: anywhere; }
		.n { padding: 6px 9px; border-left: 4px solid #dba617; background: #fcf9e8; font-size: 12.5px; }
		.said { max-height: 30vh; overflow: auto; overflow-wrap: anywhere; }
		.acts { display: flex; gap: 8px; flex-wrap: wrap; }
		button.b { min-height: 30px; padding: 0 12px; border: 1px solid var(--mmi-accent); border-radius: 4px; background: #fff; color: var(--mmi-accent); font: inherit; font-weight: 500; cursor: pointer; }
		button.b.pr { background: var(--mmi-accent); color: #fff; }
		button.b:disabled { opacity: .6; cursor: default; }
		button:focus-visible { outline: 2px solid var(--mmi-accent); outline-offset: 1px; }
	`;

	let pickFor = window.__mmiExtPickFor || {}; // shown again from the panel: the product its row named then (show())
	const state = { hover: null, chosen: null, inner: [], note: '', sending: false };

	/* ── Drawing ───────────────────────────────────────────────────────── */

	const host = document.createElement( HOST_TAG );
	host.setAttribute( 'style', 'all: initial;' );
	const root = host.attachShadow( { mode: 'closed' } );
	const el = ( tag, cls, text ) => {
		const e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text !== undefined ) {
			e.textContent = text;
		}
		return e;
	};
	const layer = el( 'div', 'layer' );
	const hoverBox = el( 'div', 'box hover' );
	const pickBox = el( 'div', 'box pick' );
	layer.append( hoverBox, pickBox );
	const bar = el( 'div', 'bar' );
	bar.setAttribute( 'role', 'dialog' );
	const titleOf = () => ( pickFor.take ? MESSAGES.ownsTitle : MESSAGES.title ).replace( '%t', pickFor.title || '' );
	bar.setAttribute( 'aria-label', titleOf() );
	root.append( el( 'style', '', THEME + CSS ), layer, bar );
	document.documentElement.appendChild( host );

	/** Moves an outline box over target, or hides it when target is gone or has no size. */
	function place( box, target ) {
		const r = target && target.isConnected ? target.getBoundingClientRect() : null;
		box.hidden = ! r || ( ! r.width && ! r.height );
		if ( r ) {
			box.style.setProperty( '--x', `${ r.left }px` );
			box.style.setProperty( '--y', `${ r.top }px` );
			box.style.setProperty( '--w', `${ r.width }px` );
			box.style.setProperty( '--h', `${ r.height }px` );
		}
	}

	/** Each animation frame: keeps the hover and chosen outlines on their boxes as the page scrolls, until the bar is closed. */
	function frame() {
		if ( ! host.isConnected ) {
			return;
		}
		place( hoverBox, state.hover !== state.chosen ? state.hover : null );
		place( pickBox, state.chosen );
		window.requestAnimationFrame( frame );
	}

	/** The bar while pointing at what must be owned: the words found, and Use these words / Cancel. */
	function renderOwned() {
		const said = state.chosen ? ownedIn( state.chosen ) : '';
		const parts = [ el( 'h2', '', titleOf() ), el( 'div', 'muted', MESSAGES.ownsHow ) ];
		const bad = ! state.chosen ? '' : ! said ? MESSAGES.ownsNone : said.length > LIMITS.owned ? MESSAGES.ownsLong : '';
		if ( bad ) {
			const n = el( 'div', 'n', bad );
			n.setAttribute( 'role', 'status' );
			parts.push( n );
		} else if ( said ) {
			parts.push( el( 'div', 'said', said ) );
		}
		const acts = el( 'div', 'acts' );
		const use = el( 'button', 'b pr', MESSAGES.ownsTake );
		use.type = 'button';
		use.disabled = ! said || !! bad;
		use.addEventListener( 'click', () => {
			pickFor.take( said );
			close( true );
		} );
		const cancel = el( 'button', 'b', MESSAGES.cancel );
		cancel.type = 'button';
		cancel.addEventListener( 'click', () => close( true ) );
		acts.append( use, cancel );
		bar.replaceChildren( ...parts, acts );
	}

	/** Redraws the bar: the title and how-to, the chosen box's selector, any note, and Mark it / Take the mark away / Cancel. */
	function render() {
		if ( pickFor.take ) {
			renderOwned();
			return;
		}
		const title = pickFor.title || '';
		const sel = state.chosen ? selectorOf( state.chosen ) : '';
		const parts = [ el( 'h2', '', titleOf() ), el( 'div', 'muted', MESSAGES.how.replace( '%t', title ) ) ];
		if ( pickFor.marked ) {
			parts.push( el( 'div', 'muted', MESSAGES.marked ) );
		}
		if ( state.chosen ) {
			const line = el( 'div', 'muted' );
			const [ before, after ] = MESSAGES.chosen.split( '%s' );
			line.append( before, el( 'code', '', sel || '—' ), after );
			parts.push( line );
		}
		const note = state.note || ( state.chosen && ! sel ? MESSAGES.noSelector : '' );
		if ( note ) {
			const n = el( 'div', 'n', note );
			n.setAttribute( 'role', 'status' );
			parts.push( n );
		}
		const acts = el( 'div', 'acts' );
		const mark = el( 'button', 'b pr', state.sending ? MESSAGES.sending : MESSAGES.mark );
		mark.type = 'button';
		mark.disabled = state.sending || ! sel;
		mark.addEventListener( 'click', () => save( sel ) );
		acts.append( mark );
		if ( pickFor.marked ) {
			const un = el( 'button', 'b', MESSAGES.unmark );
			un.type = 'button';
			un.disabled = state.sending;
			un.addEventListener( 'click', () => save( '' ) );
			acts.append( un );
		}
		const cancel = el( 'button', 'b', MESSAGES.cancel );
		cancel.type = 'button';
		cancel.addEventListener( 'click', () => close( true ) );
		acts.append( cancel );
		parts.push( acts );
		bar.replaceChildren( ...parts );
	}

	/* ── Boxes and selectors ───────────────────────────────────────────── */

	const words = ( e ) => ( e.textContent || '' ).replace( /\s+/g, ' ' ).trim().length;

	/** An element's words, a space between its blocks, as the store reads them (OfferFacts::text()). */
	const textOf = ( e ) => Array.from( e.childNodes ).map( ( n ) => ( n.nodeType === Node.TEXT_NODE ? n.nodeValue : n.nodeType === Node.ELEMENT_NODE && ! /^(?:script|style)$/i.test( n.tagName ) ? ` ${ textOf( n ) } ` : '' ) ).join( '' ).replace( /\s+/g, ' ' ).trim();

	/** What a place on the page says must be owned: its list as "A, B or C", else its words without their "Crossgrade from". */
	function ownedIn( e ) {
		const items = [ ...new Set( Array.from( e.querySelectorAll( 'li' ) ).filter( ( li ) => ! li.querySelector( 'li' ) ).map( textOf ).filter( ( t ) => t && ! PRICE.test( t ) ) ) ];
		const last = items.pop();
		return last === undefined ? textOf( e ).replace( OFFER, '' ) : items.length ? `${ items.join( ', ' ) } or ${ last }` : last;
	}

	/** The list an element is a product of, or null: a whole buy box may be a list's item too, so one with a price or much text isn't. */
	function listOf( e ) {
		const li = e.closest( 'li' );
		const said = li ? textOf( li ) : '';
		return li && said.length <= LIMITS.item && ! PRICE.test( said ) ? li.closest( 'ul, ol' ) : null;
	}

	/** The topmost element with words at a point, seen through an empty layer over the page (a cookie dialog's backdrop), or null. */
	function wordsAt( x, y ) {
		const e = document.elementsFromPoint( x, y ).find( ( n ) => ! /^mmi-/i.test( n.tagName ) && n.textContent.trim() );
		return ! e || e === document.body || e === document.documentElement ? null : e;
	}

	/** The box a point is in: the nearest element around it holding a picture and some words; for what must be owned, the list or the words there. */
	function boxAt( x, y ) {
		if ( pickFor.take ) {
			const at = wordsAt( x, y );
			return at && ( listOf( at ) || at );
		}
		let e = document.elementFromPoint( x, y );
		for ( let i = 0; e && i < LIMITS.climb && e !== document.body && e !== document.documentElement; i++, e = e.parentElement ) {
			if ( e === host ) {
				return null;
			}
			if ( e.querySelector( 'img, picture, [style*="background-image"]' ) && words( e ) >= LIMITS.words ) {
				return e;
			}
		}
		return null;
	}

	const unique = ( sel, target ) => {
		try {
			const hits = document.querySelectorAll( sel );
			return hits.length === 1 && hits[ 0 ] === target;
		} catch ( err ) {
			return false;
		}
	};

	/** One element's own names, best first: tag#id, tag[data-*="v"], tag.class, tag.class.class. */
	function stepsOf( e ) {
		const tag = e.tagName.toLowerCase();
		const out = [];
		if ( e.id && NAME.test( e.id ) && ! AUTO.test( e.id ) ) {
			out.push( `${ tag }#${ e.id }` );
		}
		for ( const a of e.attributes ) {
			if ( /^data-(?:id|element_type|widget_type|block|section|product|name|testid)$/.test( a.name ) && a.value && a.value.length <= LIMITS.value && ! /["\\]/.test( a.value ) ) {
				out.push( `${ tag }[${ a.name }="${ a.value }"]` );
			}
		}
		const classes = Array.from( e.classList ).filter( ( c ) => NAME.test( c ) && ! AUTO.test( c ) );
		classes.forEach( ( c ) => out.push( `${ tag }.${ c }` ) );
		for ( let i = 0; i < classes.length && out.length < 24; i++ ) {
			for ( let j = i + 1; j < classes.length; j++ ) {
				out.push( `${ tag }.${ classes[ i ] }.${ classes[ j ] }` );
			}
		}
		return out;
	}

	/**
	 * A selector only this element matches, in the shapes the store reads (ids, classes, attributes, descendant and child;
	 * never :nth-child, which the store's reader lacks and which breaks when the page changes). '' when there is none.
	 */
	function selectorOf( target ) {
		const own = stepsOf( target );
		const found = own.find( ( s ) => unique( s, target ) );
		if ( found ) {
			return found;
		}
		let up = target.parentElement;
		for ( let i = 0; up && i < LIMITS.steps && up !== document.documentElement; i++, up = up.parentElement ) {
			const anchor = stepsOf( up ).find( ( s ) => unique( s, up ) );
			if ( ! anchor ) {
				continue;
			}
			const sep = up === target.parentElement ? ' > ' : ' ';
			const hit = [ ...own, target.tagName.toLowerCase() ].map( ( s ) => `${ anchor }${ sep }${ s }` ).find( ( s ) => unique( s, target ) );
			if ( hit ) {
				return hit;
			}
		}
		return '';
	}

	/* ── Choosing ──────────────────────────────────────────────────────── */

	const fromBar = ( e ) => e.composedPath().includes( host );

	/** Swallows the page's own pointer and click events while marking; a real click outside the bar chooses the box under it. */
	function onPointer( e ) {
		if ( fromBar( e ) || state.sending ) {
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();
		if ( e.type !== 'click' || ! e.isTrusted ) {
			return; // a page's own replayed clicks are blocked, never taken as a choice
		}
		const box = boxAt( e.clientX, e.clientY );
		if ( box ) {
			state.chosen = box;
			state.inner = pickFor.take && box.matches( 'ul, ol' ) ? [ wordsAt( e.clientX, e.clientY ).closest( 'li' ) ].filter( ( li ) => li && box.contains( li ) ) : []; // C: the one product pointed at
			state.note = '';
			render();
		}
	}

	/** Tracks the box under the pointer for the hover outline. */
	function onMove( e ) {
		state.hover = fromBar( e ) ? null : boxAt( e.clientX, e.clientY );
	}

	/** Escape closes; P takes the box around the chosen one; C goes back in to the one chosen before. */
	function onKey( e ) {
		if ( fromBar( e ) ) {
			return;
		}
		const k = e.key.toLowerCase();
		if ( k === 'escape' ) {
			e.preventDefault();
			close( true );
		} else if ( k === 'p' && state.chosen && state.chosen.parentElement && state.chosen.parentElement !== document.body ) {
			e.preventDefault();
			state.inner.push( state.chosen );
			state.chosen = state.chosen.parentElement;
			state.note = '';
			render();
		} else if ( k === 'c' && state.inner.length ) {
			e.preventDefault();
			state.chosen = state.inner.pop();
			state.note = '';
			render();
		}
	}

	const LISTEN = [ [ 'pointerdown', onPointer ], [ 'mousedown', onPointer ], [ 'pointerup', onPointer ], [ 'mouseup', onPointer ], [ 'click', onPointer ], [ 'mousemove', onMove ], [ 'keydown', onKey ] ];

	/** Stops listening and takes the bar away; back opens the panel again. */
	function close( back ) {
		LISTEN.forEach( ( [ type, fn ] ) => window.removeEventListener( type, fn, true ) );
		host.remove();
		delete window.__mmiExtBlock;
		if ( back && window.__mmiExtPanel ) {
			window.__mmiExtPanel.unfold();
		}
	}

	/** Keeps sel as the product's block on this page ('' takes the kept one away). */
	async function save( sel ) {
		if ( sel === undefined || ( sel === '' && ! pickFor.marked ) ) {
			state.note = MESSAGES.none;
			render();
			return;
		}
		const html = sel ? window.__mmiExtPageHtml() : '';
		if ( sel && window.__mmiExtIsWall( html ) ) {
			state.note = MESSAGES.wall;
			render();
			return;
		}
		state.sending = true;
		render();
		const res = await chrome.runtime.sendMessage( { type: 'block', url: location.href, product: pickFor.product || 0, sel, html } )
			.catch( () => ( { ok: false, data: { message: MESSAGES.reloaded } } ) );
		state.sending = false;
		if ( res && res.ok ) {
			close( false );
			if ( window.__mmiExtPanel ) {
				window.__mmiExtPanel.answer( res );
			}
			return;
		}
		state.note = ( res && res.data && res.data.message ) || MESSAGES.reloaded;
		render();
	}

	window.__mmiExtBlock = {
		show() {
			if ( ! host.isConnected ) {
				document.documentElement.appendChild( host );
			}
			pickFor = window.__mmiExtPickFor || {}; // another product's row may have opened it: never mark the block for the one before
			state.chosen = null;
			state.inner = [];
			state.note = '';
			bar.setAttribute( 'aria-label', titleOf() );
			render();
		},
	};

	LISTEN.forEach( ( [ type, fn ] ) => window.addEventListener( type, fn, true ) );
	render();
	window.requestAnimationFrame( frame );
}() );
