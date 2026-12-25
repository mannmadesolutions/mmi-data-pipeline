/**
 * Audio demos Bricks element: a press on a name opens its player under it and plays; a second press, or another demo,
 * closes it. The player is made on the press, so nothing is asked of a maker's site or SoundCloud before that.
 * One listener on the document serves every row, also those drawn later. The Bricks builder calls mmiAudioDemosInit()
 * after each render (the element's $scripts), so it listens only once.
 */
( function () {
	'use strict';

	/** SoundCloud's player heights: one track, and a set with its list. */
	var TRACK = 166;
	var SET = 300;

	function close( button ) {
		var player = button.parentNode.querySelector( '.mmi-audio-demos__player' );
		if ( player ) {
			var audio = player.querySelector( 'audio' );
			if ( audio ) {
				audio.pause();
			}
			player.remove();
		}
		button.setAttribute( 'aria-expanded', 'false' );
	}

	function soundcloud( button, name ) {
		var frame = document.createElement( 'iframe' );
		frame.src = button.dataset.src;
		frame.title = name;
		frame.allow = 'autoplay; encrypted-media';
		frame.height = 'list' in button.dataset ? SET : TRACK;
		return frame;
	}

	function file( button, name, player ) {
		var audio = document.createElement( 'audio' );
		audio.controls = true;
		audio.setAttribute( 'aria-label', name );
		audio.addEventListener( 'error', function () {
			var said = document.createElement( 'span' );
			said.setAttribute( 'role', 'status' );
			said.textContent = button.closest( '.brxe-mmi-audio-demos' ).dataset.error;
			player.replaceChildren( said );
		} );
		audio.src = button.dataset.src;
		return audio;
	}

	function open( button ) {
		document.querySelectorAll( '.mmi-audio-demos__play[aria-expanded="true"]' ).forEach( close );
		var name = button.textContent.trim();
		var player = document.createElement( 'div' );
		player.className = 'mmi-audio-demos__player';
		player.append( button.dataset.kind === 'soundcloud' ? soundcloud( button, name ) : file( button, name, player ) );
		button.after( player );
		button.setAttribute( 'aria-expanded', 'true' );
		var audio = player.querySelector( 'audio' );
		if ( audio ) {
			// Refused when the file fails, which its error event says, or when the browser wants a press on the player itself.
			audio.play().catch( function () {} );
		}
	}

	var listening = false;

	function onClick( e ) {
		var button = e.target.closest( '.mmi-audio-demos__play' );
		if ( button && button.dataset.src ) {
			if ( button.getAttribute( 'aria-expanded' ) === 'true' ) {
				close( button );
			} else {
				open( button );
			}
			return;
		}
		var more = e.target.closest( '.mmi-audio-demos__more' );
		if ( more ) {
			var hidden = more.parentNode.querySelectorAll( '.mmi-audio-demos__row[hidden]' );
			hidden.forEach( function ( row ) {
				row.hidden = false;
			} );
			more.remove();
			if ( hidden[ 0 ] ) {
				hidden[ 0 ].querySelector( 'button' ).focus();
			}
		}
	}

	window.mmiAudioDemosInit = function () {
		if ( ! listening ) {
			listening = true;
			document.addEventListener( 'click', onClick );
		}
	};
	window.mmiAudioDemosInit();
}() );
