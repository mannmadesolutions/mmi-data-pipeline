<?php
/**
 * Where else a product's pictures may be than on its own page (owner 2026-12-17: "images might not be found on layouts or
 * product pages … some of the best product images are actually in the 'All Features' tab", and a shop's page was an option
 * nobody could find). Two places, each a link in the panel that opens there with the product in hand, for a person to pick
 * from: the maker's other pages under the product's own (its features, what is new in it), read from the links on the
 * stored copy of its page, and the shops whose search is known (SHOPS, a backup source: BackupSource).
 *
 * The other way round, a page of a maker's site that sits under a product's page says whose pictures it may have (under()).
 * Nothing here reads a page by itself: the server fetches nothing, and no such page is stored or linked to a product.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PictureSources {

	/** Shops to look a product up in: name => search address, %s the words. A store changes them with the filter mmpt_picture_shops. */
	const SHOPS     = [ 'B&H' => 'https://www.bhphotovideo.com/c/search?q=%s' ];
	const PAGES_MAX = 4;   // the maker's pages offered for one product
	const UNDER_MAX = 8;   // products (or ways-to-buy groups) offered on a page that sits under theirs
	const LABEL_MAX = 40;  // characters of a link's words
	/** Pages under a product's that show what it looks like, offered first. */
	const FIRST     = '/feature|galler|screenshot|image|media|overview|tour|whats-?new|new-/i';
	/** Pages under a product's that have no pictures of it. */
	const NEVER     = '/(?:^|[\/_-])(?:trial|demo|buy|shop|cart|checkout|order|download|downloads|install|support|help|faqs?|login|account|manual|docs?|documentation|forum|legal|terms|license|eula|reviews?|testimonials?|press|news|blog|pricing|prices?|compar[a-z]*|compatib[a-z]*|requirements?|specs?|specifications?|release-?notes|changelog|registration|audio-?demos?|getting-?started|tutorials?|free)(?:[\/_.-]|$)/i';

	/**
	 * The links for product $id, the maker's pages first, then the shops; each opens its page in a new tab with the product
	 * in hand. $name: the words a shop is searched for, when its title says more than that.
	 * @return array<int,array{label:string,help:string,action:array}>
	 */
	public static function of( int $id, string $name = '' ): array {
		$title = html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$go    = static fn( string $url ) => [ 'kind' => 'hand', 'op' => 'start', 'url' => $url, 'product' => $id, 'title' => $title, 'for' => 'pictures' ];
		$out   = [];
		foreach ( self::pages( (string) get_post_meta( $id, 'vendor_product_url', true ) ) as $p ) {
			$out[] = [ 'label' => $p['label'], 'help' => 'Opens this page of the maker’s site in a new tab, ready to pick this product’s pictures there.', 'action' => $go( $p['url'] ) ];
		}
		$words = $name !== '' ? $name : trim( (string) preg_replace( '/\s*\([^()]*\)\s*$/', '', $title ) );
		foreach ( (array) apply_filters( 'mmpt_picture_shops', self::SHOPS, $id ) as $shop => $search ) {
			if ( is_string( $search ) && preg_match( '#^https://[^/]+/.*%s#i', $search ) && $words !== '' ) {
				$out[] = [ 'label' => (string) $shop, 'help' => sprintf( 'Searches %s for “%s” in a new tab. Open the product there, then pick its pictures. Take only the maker’s own pictures.', $shop, $words ), 'action' => $go( str_replace( '%s', rawurlencode( $words ), $search ) ) ];
			}
		}
		return $out;
	}

	/** The maker's pages under $page that its stored copy links to, the likeliest to have pictures first. @return array<int,array{label:string,url:string}> */
	private static function pages( string $page ): array {
		$row = $page !== '' ? PageStore::row( $page ) : null;
		if ( ! $row || $row['status'] !== 'ok' || self::path( $page ) === '' ) { // a home page: every page of the site is under it
			return [];
		}
		$key  = 'mmpt_pic_pages2_' . md5( $page . '|' . $row['content_hash'] );
		$kept = get_transient( $key );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$host = VendorMaps::host( $page );
		$base = self::path( $page ) . '/';
		$out  = [];
		preg_match_all( '~<a\s[^>]*?href=(["\'])([^"\'#?]+)[^"\']*\1[^>]*>(.*?)</a>~is', PageStore::read( (string) $row['html_file'] ), $m, PREG_SET_ORDER );
		foreach ( $m as [ , , $href, $words ] ) {
			$url   = \WP_Http::make_absolute_url( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $page );
			$path  = self::path( $url );
			$rest  = str_starts_with( $path . '/', $base ) ? trim( substr( $path, strlen( $base ) ), '/' ) : '';
			$label = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $words ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( $rest === '' || isset( $out[ $rest ] ) || str_contains( $label, '[[' ) || VendorMaps::host( $url ) !== $host || preg_match( self::NEVER, $rest ) || preg_match( '/\.(?!html?$|php$|aspx?$)[a-z0-9]{2,5}$/i', $rest ) ) {
				continue;
			}
			$out[ $rest ] = [ 'label' => $label !== '' && mb_strlen( $label ) <= self::LABEL_MAX ? $label : ucfirst( str_replace( [ '-', '_', '/' ], ' ', $rest ) ), 'url' => esc_url_raw( $url, [ 'http', 'https' ] ) ];
		}
		$first = array_filter( $out, static fn( $rest ) => (bool) preg_match( self::FIRST, $rest ), ARRAY_FILTER_USE_KEY );
		$out   = array_slice( array_values( $first + $out ), 0, self::PAGES_MAX );
		set_transient( $key, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * The products whose page $url sits under, the nearest page's: the ways to buy one product as one entry, its pictures
	 * going to the product that has most (its maker page then gives the same set to the rest). Empty on any other page.
	 * @return array{page:string,rows:array<int,array{name:string,n:int,product:int}>}
	 */
	public static function under( string $url ): array {
		$parts = explode( '/', rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) ); // as written: an address's letters keep their case
		$root  = preg_replace( '#^(https?://[^/]+).*$#i', '$1', $url );
		while ( count( $parts ) > 2 ) { // '' and the first folder: the site's home is nobody's parent
			array_pop( $parts );
			$page = $root . implode( '/', $parts );
			$same = LiveMapper::same_page( $page );
			if ( ! $same ) {
				continue;
			}
			$ids  = array_values( array_filter( array_unique( array_merge( [], ...array_values( $same ) ) ), static fn( $id ) => ProductPreview::skip( (int) $id ) === '' ) );
			$rows = [];
			$in   = [];
			foreach ( PageGroups::on( array_map( 'strval', array_keys( $same ) ) ) as $g ) {
				$mine = array_values( array_intersect( $g['ids'], $ids ) );
				if ( ! $mine ) {
					continue;
				}
				$have = array_combine( $mine, array_map( static fn( $id ) => count( Pictures::current( (int) $id ) ), $mine ) );
				arsort( $have );
				$rows[] = [ 'name' => (string) $g['name'], 'n' => count( $mine ), 'product' => (int) array_key_first( $have ) ];
				$in     = array_merge( $in, $mine );
			}
			foreach ( array_diff( $ids, $in ) as $id ) {
				$rows[] = [ 'name' => html_entity_decode( (string) get_post_field( 'post_title', (int) $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'n' => 1, 'product' => (int) $id ];
			}
			if ( $rows ) {
				return [ 'page' => (string) array_key_first( $same ), 'rows' => array_slice( $rows, 0, self::UNDER_MAX ) ];
			}
		}
		return [ 'page' => '', 'rows' => [] ];
	}

	/** An address's path without its last slash ('' for the home page). */
	private static function path( string $url ): string {
		return rtrim( strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
	}
}
