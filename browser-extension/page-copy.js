/**
 * MannMade extension, Product Data part: the page as Chrome shows it, for the page store (window.__mmiExtPageHtml). Shared by the
 * panel (Store this page, Write to this product), the picture picker and the live mapper's Test and Save, so every
 * copy sent leaves the same things out.
 *
 * Scripts out (JSON-LD kept: it is data), styles kept (the stored view draws them), the pictures Chrome chose written
 * in, the sounds its players played written in, video embeds and SoundCloud players kept, other frames out, the extension's own boxes out. Form values and account-area email
 * addresses are removed, so nothing of the owner's own session is sent.
 */
( function () {
	'use strict';

	if ( window.__mmiExtPageHtml ) {
		return;
	}

	/** Bot checks and challenge pages (the same list as site-read.js WALL): never stored. */
	const WALL_RE = /_Incapsula_Resource|Incapsula incident ID|px-captcha|captcha-delivery\.com|DataDome|challenge-platform|cf-chl-|<title>Just a moment/i;
	const WALL_BYTES = 200000; // a real product page is larger

	const OWN_BOXES = 'mmi-product-data-panel, mmi-product-data-picker, #mmpt-live-mapper';
	const VIDEO_SRC = /youtube(?:-nocookie)?\.com\/(?:embed|watch)|youtu\.be\/|player\.vimeo\.com\/video|vimeo\.com\/\d/i; // map-select.js VIDEO_SRC
	const AUDIO_PLAYER = /w\.soundcloud\.com\/player/i; // a SoundCloud player: an audio demo (map-select.js AUDIO.player)
	const AUDIO_FILE = /\.(?:mp3|m4a|wav|ogg|oga|aac|flac|opus)(?:[?#]|$)/i; // map-select.js AUDIO.file
	const MEDIA = 'audio, video';
	const PLAYED_MAX = 30; // sounds kept per player (VendorPage::MAX_FIELD_ITEMS)
	const EMAIL_RE = /[^\s@<>"']+@[^\s@<>"']+\.[a-z]{2,}/gi;
	const ACCOUNT_AREAS = '[class*="account" i], [id*="account" i], [class*="user" i], [id*="user" i], [class*="customer" i], [class*="profile" i]';

	/*
	 * What each player on the page played. A player that sets its <audio>'s address only when a sound is pressed
	 * (owner 2026-12-02: epicaaudio.com's Hear it) has none in its markup, so the sounds a person plays while the panel
	 * is open are kept here and written into the copy as that player's <source>s, where the reader finds them.
	 */
	const played = new WeakMap(); // media element → Set of addresses
	const heard = ( e ) => {
		const t = e.target;
		const u = t instanceof HTMLMediaElement ? t.currentSrc || t.src : '';
		if ( u && ! /^(?:blob|data):/.test( u ) && ( t.nodeName === 'AUDIO' || AUDIO_FILE.test( u ) ) ) {
			played.has( t ) || played.set( t, new Set() );
			played.get( t ).size < PLAYED_MAX && played.get( t ).add( u );
		}
	};
	[ 'play', 'loadstart' ].forEach( ( type ) => document.addEventListener( type, heard, true ) ); // media events don't bubble: caught on the way down
	window.__mmiExtPlayed = ( el ) => Array.from( played.get( el ) || [] );

	window.__mmiExtPageHtml = function () {
		const clone = document.documentElement.cloneNode( true );
		const live = Array.from( document.images );
		const copies = Array.from( clone.querySelectorAll( 'img' ) );
		live.forEach( ( img, i ) => {
			const c = copies[ i ];
			const src = ( c && c.getAttribute( 'src' ) ) || '';
			if ( c && img.currentSrc && ( ! src || src.startsWith( 'data:' ) ) ) {
				c.setAttribute( 'src', img.currentSrc ); // lazy pictures: what the browser actually loaded
			}
		} );
		const players = Array.from( clone.querySelectorAll( MEDIA ) );
		Array.from( document.querySelectorAll( MEDIA ) ).forEach( ( m, i ) => {
			const c = players[ i ];
			if ( ! c ) {
				return;
			}
			const have = new Set( [ c.getAttribute( 'src' ), ...Array.from( c.querySelectorAll( 'source' ), ( s ) => s.getAttribute( 'src' ) ) ] );
			window.__mmiExtPlayed( m ).filter( ( u ) => ! have.has( u ) ).forEach( ( u ) => {
				const s = document.createElement( 'source' );
				s.setAttribute( 'src', u );
				s.setAttribute( 'data-mmi-played', '' ); // the page played it; its markup didn't name it
				c.append( s );
			} );
		} );
		clone.querySelectorAll( OWN_BOXES + ', script:not([type="application/ld+json"]), noscript, template, svg' ).forEach( ( e ) => e.remove() );
		clone.querySelectorAll( 'iframe' ).forEach( ( f ) => {
			const src = `${ f.getAttribute( 'src' ) || '' } ${ f.getAttribute( 'data-src' ) || '' }`;
			VIDEO_SRC.test( src ) || AUDIO_PLAYER.test( src ) || f.remove();
		} );
		clone.querySelectorAll( 'input[type="password"], input[type="email"], input[type="hidden"], input[type="tel"]' ).forEach( ( e ) => e.remove() );
		clone.querySelectorAll( 'input, textarea, select' ).forEach( ( e ) => {
			e.removeAttribute( 'value' );
			e.removeAttribute( 'checked' );
			if ( e.tagName === 'TEXTAREA' ) {
				e.textContent = '';
			}
		} );
		clone.querySelectorAll( ACCOUNT_AREAS ).forEach( ( area ) => {
			const walk = document.createTreeWalker( area, NodeFilter.SHOW_TEXT );
			for ( let t = walk.nextNode(); t; t = walk.nextNode() ) {
				t.nodeValue = t.nodeValue.replace( EMAIL_RE, '' );
			}
		} );
		clone.querySelectorAll( '[href^="mailto:"]' ).forEach( ( a ) => a.closest( ACCOUNT_AREAS ) && a.removeAttribute( 'href' ) );
		return `<!DOCTYPE html>${ clone.outerHTML }`;
	};

	/** The copy is a bot check, not the page (the server refuses it as well). */
	window.__mmiExtIsWall = ( html ) => html.length <= WALL_BYTES && WALL_RE.test( html );
}() );
