/**
 * The extension's shell: which store it works with (connect.html; also its Options page). A copy downloaded
 * from a store's Chrome extension page already knows its store; a copy from the Chrome Web Store asks here. Chrome is
 * asked for the site while the click still counts, then the service worker puts the bridge on the store's admin pages
 * (connectto) and the store's Chrome extension page opens, where the key is handed over. On a site with no MMI plugin
 * the extension works with, it says so and gives Chrome's permission for that site back.
 *
 * "New to MMI?" says what the extension is for and where the plugins are sold. It is shown only while this copy knows no
 * store, and names only the parts the copy carries: a connected store's people never see it.
 */
( function () {
	'use strict';

	const MESSAGES = {
		now: 'Connected to %h as %u. To use another store, enter its address: connecting there moves the extension to it.',
		known: 'This copy works with %h. Continue opens its Chrome extension page, or enter another store’s address.',
		bad: 'That isn’t a web address. Enter the address of your store’s home page, such as https://your-store.com.',
		denied: 'Chrome wasn’t allowed to let the extension reach %h, so it can’t connect there. Press Continue and allow it.',
		opening: 'Opening %h…',
		none: 'We didn’t find an MMI plugin that uses this extension on %h. Install one there first, then connect. If your store’s address is different, enter that one.',
		anyway: 'Connect anyway',
		failed: 'The extension couldn’t get ready for %h. Reload this page and try again.',
	};
	const $ = ( id ) => document.getElementById( id );
	const said = $( 'said' );
	const field = $( 'url' );
	const say = ( text, bad ) => {
		said.textContent = text;
		said.classList.toggle( 'bad', !! bad );
	};

	/** What the extension is for, without the parts this copy doesn't carry. */
	function welcome( carried ) {
		document.querySelectorAll( '#new [data-part]' ).forEach( ( li ) => {
			li.hidden = ! carried.includes( li.dataset.part );
		} );
		$( 'new' ).hidden = false;
	}

	/** The address typed, as a URL (https:// added when there is no scheme), or null. */
	function typed() {
		const raw = field.value.trim();
		if ( raw === '' ) {
			return null;
		}
		try {
			const u = new URL( /^[a-z][a-z0-9+.-]*:\/\//i.test( raw ) ? raw : `https://${ raw }` );
			return /^https?:$/.test( u.protocol ) && u.hostname.includes( '.' ) ? u : null;
		} catch ( e ) {
			return null;
		}
	}

	chrome.runtime.sendMessage( { type: 'status' } ).then( ( s ) => {
		if ( ! s ) {
			return;
		}
		if ( ! s.store ) {
			welcome( s.parts || [] );
			return;
		}
		const host = new URL( s.store ).hostname;
		$( 'now' ).textContent = ( s.paired ? MESSAGES.now : MESSAGES.known ).replace( '%h', host ).replace( '%u', s.user || '' );
		field.value = s.store;
	} ).catch( () => {} );

	/** The site has no plugin the extension works with: said, with a way on for a site that hides its routes. */
	function none( u ) {
		say( MESSAGES.none.replace( '%h', u.hostname ), true );
		const go = document.createElement( 'button' );
		go.type = 'button';
		go.className = 'second';
		go.textContent = MESSAGES.anyway;
		go.addEventListener( 'click', () => connect( true ) );
		said.append( document.createElement( 'br' ), go );
	}

	/** Connects to the site typed. $anyway: without looking for a plugin there first. */
	function connect( anyway ) {
		const u = typed();
		if ( ! u ) {
			say( MESSAGES.bad, true );
			return;
		}
		const site = { origins: [ `${ u.origin }/*` ] };
		const had = chrome.permissions.contains( site ).catch( () => true );
		// Asked at once, while Chrome still counts the click.
		chrome.permissions.request( site ).then( async ( yes ) => {
			if ( ! yes ) {
				say( MESSAGES.denied.replace( '%h', u.hostname ), true );
				return;
			}
			const r = await chrome.runtime.sendMessage( { type: 'connectto', url: u.href, anyway } ).catch( () => null );
			if ( r && r.data && r.data.none ) {
				if ( ! await had ) {
					await chrome.permissions.remove( site ).catch( () => {} );
				}
				none( u );
				return;
			}
			if ( ! r || ! r.ok || ! r.data || ! r.data.connect ) {
				say( MESSAGES.failed.replace( '%h', u.hostname ), true );
				return;
			}
			say( MESSAGES.opening.replace( '%h', u.hostname ) );
			location.href = r.data.connect;
		}, () => say( MESSAGES.denied.replace( '%h', u.hostname ), true ) );
	}
	$( 'form' ).addEventListener( 'submit', ( e ) => {
		e.preventDefault();
		connect( false );
	} );
}() );
