/**
 * MannMade extension, Product Data part: reading a maker's site from the maker's own tab (window.__mmiExtSite), with this
 * browser's session: one address of the site, and every page its sitemap lists. Shared by Send this site (send.js) and the
 * Products and pages sheet's scan (assign.js). A bot check ends a read (never solved or waited out: owner 2026-10-26).
 */
( function () {
	'use strict';

	if ( window.__mmiExtSite ) {
		return;
	}

	const FETCH_MS = 30000;
	const WALL = { bytes: 200000, re: /_Incapsula_Resource|Incapsula incident ID|px-captcha|captcha-delivery\.com|DataDome|challenge-platform|cf-chl-|<title>Just a moment/i };
	const bare = ( h ) => String( h || '' ).toLowerCase().replace( /^www\./, '' );
	const host = bare( location.hostname );
	const wait = ( ms ) => new Promise( ( done ) => window.setTimeout( done, ms ) );

	/** One of this site's own addresses, on this tab's origin ("example.com/x" from "www.example.com"). */
	function own( u ) {
		try {
			const a = new URL( u, location.origin );
			return bare( a.hostname ) === host ? location.origin + a.pathname + a.search : '';
		} catch ( e ) {
			return '';
		}
	}

	/** An address of this site, fetched with this browser's session: { status, html } (status 0: unreadable here). */
	async function fetchOwn( u ) {
		const ctl = new AbortController();
		const t = window.setTimeout( () => ctl.abort(), FETCH_MS );
		try {
			const r = await fetch( u, { credentials: 'include', redirect: 'follow', signal: ctl.signal } );
			if ( bare( new URL( r.url ).hostname ) !== host ) {
				return { status: 0, html: '' }; // sent to another site: the server reads it
			}
			return { status: r.status, html: await r.text() };
		} catch ( e ) {
			return { status: 0, html: '' };
		} finally {
			window.clearTimeout( t );
		}
	}

	const isWall = ( r ) => r && r.html && r.html.length <= WALL.bytes && WALL.re.test( r.html );

	/**
	 * Every address the site's sitemap lists (robots.txt's Sitemap lines, else the usual names), a pause between its files.
	 * Throws 'wall' on a bot check. @param o maps, urls: how many files and addresses at most; gapMs; stopped(): end here,
	 * keeping what was read; onStep( files, addresses ): before each file
	 */
	async function sitemap( o ) {
		const robots = await fetchOwn( `${ location.origin }/robots.txt` );
		let queue = robots.status === 200 ? [ ...String( robots.html ).matchAll( /^\s*sitemap:\s*(\S+)/gim ) ].map( ( m ) => own( m[ 1 ] ) ).filter( Boolean ) : [];
		const guesses = queue.length ? [] : [ '/sitemap_index.xml', '/sitemap-index.xml', '/sitemap.xml' ].map( ( x ) => location.origin + x );
		queue = queue.length ? queue : guesses.slice();
		const urls = new Set();
		for ( let i = 0; i < queue.length && i < o.maps && urls.size < o.urls && ! o.stopped(); i++ ) {
			o.onStep( i + 1, urls.size );
			const r = await fetchOwn( queue[ i ] );
			if ( isWall( r ) ) {
				throw new Error( 'wall' );
			}
			if ( r.status !== 200 || ! r.html ) {
				continue;
			}
			const doc = new window.DOMParser().parseFromString( r.html, 'application/xml' );
			const locs = Array.from( doc.getElementsByTagName( 'loc' ) ).map( ( l ) => l.textContent.trim() );
			if ( ! locs.length ) {
				continue;
			}
			if ( guesses.includes( queue[ i ] ) ) {
				queue = queue.filter( ( u, j ) => j <= i || ! guesses.includes( u ) ); // found it: the other usual names aren't read
			}
			if ( doc.getElementsByTagName( 'sitemapindex' ).length ) {
				locs.map( own ).filter( ( u ) => u && ! queue.includes( u ) ).forEach( ( u ) => queue.push( u ) );
			} else {
				locs.forEach( ( u ) => urls.size < o.urls && urls.add( u ) );
			}
			await wait( o.gapMs );
		}
		return [ ...urls ];
	}

	window.__mmiExtSite = { host, own, fetchOwn, isWall, sitemap };
}() );
