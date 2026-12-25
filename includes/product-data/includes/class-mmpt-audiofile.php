<?php
/**
 * An audio demo kept as a file on a maker's site, as a person picks it (owner 2026-12-24, pantheusplugin.com/pantheus/examples:
 * its audio examples are MP4 recordings of the plug-in with sound). An audio file, or a video file whose sound is the demo.
 * Only a person's pick takes a video file: the readers can't tell a demo from a page's silent film.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AudioFile {

	/** The files a browser plays: browser-extension/pictures.js MEDIA_FILE is the same list. */
	const EXT       = '~\.(?:mp3|m4a|wav|ogg|oga|aac|flac|opus|mp4|m4v|webm)$~i';
	const LABEL_MAX = 80;

	/** The file's address, or '' when it isn't a media file on a public https site (the store's pages can't play plain http). */
	public static function url( string $url ): string {
		$url = esc_url_raw( trim( $url ), [ 'https' ] );
		return $url !== '' && preg_match( self::EXT, (string) wp_parse_url( $url, PHP_URL_PATH ) ) && BrandSites::public_host( BrandSites::host( $url ) ) ? (string) strtok( $url, '#' ) : '';
	}

	/** One file's key: its address without the version a page adds to it ("?v=1"). */
	public static function key( string $url ): string {
		$u = self::url( $url );
		return $u === '' ? '' : 'file:' . BrandSites::host( $u ) . (string) wp_parse_url( $u, PHP_URL_PATH );
	}

	/** What to call it: the page's words for it, else its file name ("demo-clean-guitar.mp4" → "Demo clean guitar"). */
	public static function label( string $url, string $said ): string {
		$said = trim( sanitize_text_field( $said ) );
		if ( $said === '' ) {
			$said = ucfirst( trim( (string) preg_replace( '/[-_\s]+/', ' ', pathinfo( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), PATHINFO_FILENAME ) ) ) );
		}
		return mb_substr( $said !== '' ? $said : 'Audio demo', 0, self::LABEL_MAX );
	}
}
