<?php
/**
 * What SoundCloud says of the demos a page plays or a person pastes, before any is added to a product (owner 2026-12-25: the
 * Chrome extension's part comes first). The picker sends addresses as it found them; each comes back named, with whether
 * the product has it: a player's number and its page address are one item. Nothing is written here.
 *
 * A person may paste what SoundCloud's own Share gives: a page address, its short link, the embed code, or only a player's
 * number (which can be a playlist's or a track's: both are looked up).
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AudioFind {

	/** One request's work: SoundCloud is asked slowly (SoundCloud::GAP_MS), so the picker asks again for the rest. */
	const SECONDS   = 6;
	const ASKS_MAX  = 40;
	const PASTE_MAX = 4000;
	const SHORT     = '~^https://on\.soundcloud\.com/[\w-]+~i';

	/**
	 * @param string[] $asks addresses or pasted text
	 * @param string[] $have the keys of the demos the product has
	 * @return array{sounds:array<int,array{ask:string,url:string,key:string,title:string,by:string,list:bool,known:bool,has:bool}>,left:string[]} left: not reached in this request
	 */
	public static function look( array $asks, array $have ): array {
		$until = microtime( true ) + self::SECONDS;
		$asks  = array_slice( array_values( array_unique( array_filter( array_map( static fn( $a ) => is_scalar( $a ) ? trim( mb_substr( (string) $a, 0, self::PASTE_MAX ) ) : '', $asks ) ) ) ), 0, self::ASKS_MAX );
		$have  = array_flip( $have );
		$out   = [];
		foreach ( $asks as $i => $ask ) {
			if ( $i && microtime( true ) > $until ) {
				return [ 'sounds' => $out, 'left' => array_slice( $asks, $i ) ];
			}
			foreach ( self::addresses( $ask ) as $url ) {
				$o     = SoundCloud::oembed( $url );
				$key   = SoundCloud::key( $url );
				$out[] = [
					'ask'   => $ask,
					'url'   => $url,
					'key'   => $key,
					'title' => $o ? SoundCloud::title( $url ) : '',
					'by'    => $o ? $o['author'] : '',
					'list'  => str_starts_with( $key, 'playlists:' ) || str_contains( $url, '/sets/' ),
					'known' => (bool) $o,
					'has'   => isset( $have[ $key ] ),
				];
			}
		}
		return [ 'sounds' => $out, 'left' => [] ];
	}

	/** The SoundCloud addresses in one ask: an address, a short link, an embed code, or a number (a playlist's or a track's). @return string[] */
	private static function addresses( string $ask ): array {
		if ( preg_match( '/^\d{4,}$/', $ask ) ) {
			return [ 'https://api.soundcloud.com/playlists/' . $ask, 'https://api.soundcloud.com/tracks/' . $ask ];
		}
		$text = html_entity_decode( $ask, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '~https?://w\.soundcloud\.com/player/?\?[^"\'\s<>]+~i', $text, $m ) ) {
			$text = $m[0];
		}
		if ( preg_match( self::SHORT, $text, $m ) ) { // only its Location is read: SoundCloud::url() takes nothing but a soundcloud.com address
			\MMI_API_Throttler::throttle( SoundCloud::THROTTLE, [ 'min_gap_ms' => SoundCloud::GAP_MS ] );
			$res  = wp_safe_remote_head( $m[0], [ 'timeout' => 8, 'redirection' => 0 ] );
			$to   = wp_remote_retrieve_header( $res, 'location' );
			$text = is_string( $to ) ? $to : '';
		}
		$url = SoundCloud::url( preg_match( '~^(?:www\.|m\.)?soundcloud\.com/~i', $text ) ? 'https://' . $text : $text );
		return $url !== '' ? [ $url ] : [];
	}
}
