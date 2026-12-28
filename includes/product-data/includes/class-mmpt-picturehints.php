<?php
/**
 * Why a picture a pick leaves out is most likely not the product's (owner 2026-12-28: "'pcs' shows some preselected images for
 * removal based on what criteria? Because it could be improved"). It was one rule, the same address on 3 pages, which on
 * airmusictech.com chose 6 of 58: the same artist's portrait was chosen on one product's page and not on the next one's.
 *
 * Each picture is judged where it stands on its page, then by what it is. No site's markup is named:
 * - it is the only picture in a slider's own button (its arrow);
 * - the words beside it are mostly a quotation (a testimonial's portrait, its quote mark), or most of the row it is in are;
 * - it is a line drawing (SVG), as the reader leaves out by file name where a file has one;
 * - it is TINY or smaller.
 * A reason only chooses the picture for the person to confirm: nothing is marked by itself. That a product already has the
 * picture says nothing: the general reader once took portraits and arrows into galleries.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PictureHints {

	/** A slider's button by its class. Not "slide-next": that is the next slide, a picture of the product. */
	const CONTROL       = '/(?:^|[\s_-])arrow(?:$|[\s_-])|(?:button|btn|nav|control)[\s_-]{1,2}(?:next|prev(?:ious)?)\b|\b(?:next|prev(?:ious)?)[\s_-]{1,2}(?:button|btn|arrow|nav|control)/i';
	const CONTROL_CLIMB = 5;    // elements up from the picture
	const QUOTE         = '/["“”„«]([\p{L}\p{N}(\[\'‘’$…][^"“”„«»]{29,})["“”»]/u'; // either mark at either end: makers mistype them; it starts with a word, unlike what stands between two quoted words
	const QUOTE_CLIMB   = 8;    // elements up from the picture, to the first that has words
	const QUOTE_WORDS   = 40;   // characters: an element with fewer has no words of its own yet
	const QUOTE_BOX     = 1200; // characters: past this it is a section of the page, not a testimonial
	const QUOTE_SHARE   = 0.33; // of the words beside the picture; a name and credits follow the quotation
	const ROW_CLIMB     = 4;    // elements up from an item's words to the row it is in
	const ROW_MIN       = 3;    // items with words that make a row
	const TINY          = 64;   // px, both sides
	const LOOK_S        = 8.0;  // seconds of fetching pictures for one page, checked between rounds of ROUND
	const ROUND         = 12;

	/**
	 * What a pick leaves out on a page, looked at: `left`, without the ones that are the same picture as one it takes there
	 * (airmusictech.com's share picture is a second upload of the main one, under another address), and `why`, a few words for
	 * each that is most likely not the product's, by MapCheck::mark(). Pictures the page's markup explains aren't fetched.
	 *
	 * @param string[] $left  addresses the pick leaves out
	 * @param string[] $takes addresses it takes
	 * @return array{left:string[],why:array<string,string>}
	 */
	public static function look( string $html, string $url, array $left, array $takes ): array {
		if ( ! $left ) {
			return [ 'left' => [], 'why' => [] ];
		}
		$why  = self::by_place( $html, $url, $left );
		$open = array_values( array_filter( $left, static fn( $u ) => ! isset( $why[ MapCheck::mark( $u ) ] ) ) );
		$stop = microtime( true ) + self::LOOK_S;
		foreach ( $open ? array_chunk( array_merge( $takes, $open ), self::ROUND ) : [] as $round ) {
			PictureMatch::prefetch( $round ); // cached: a page looked at again fetches nothing
			if ( microtime( true ) > $stop ) {
				break;
			}
		}
		$has  = array_filter( array_map( [ PictureMatch::class, 'cached_url' ], $open ? $takes : [] ) );
		$same = [];
		foreach ( $open as $u ) {
			$fp = PictureMatch::cached_url( $u );
			if ( ! $fp ) {
				$why += PictureMatch::is_drawing( $u ) ? [ MapCheck::mark( $u ) => 'Drawing' ] : [];
				continue;
			}
			foreach ( $has as $taken ) {
				if ( PictureMatch::relation( $taken, $fp )[0] === 'same' ) {
					$same[ $u ] = true;
					break;
				}
			}
			if ( max( $fp['width'], $fp['height'] ) <= self::TINY ) {
				$why[ MapCheck::mark( $u ) ] = 'Tiny icon';
			}
		}
		return [ 'left' => array_values( array_filter( $left, static fn( $u ) => ! isset( $same[ $u ] ) ) ), 'why' => $why ];
	}

	/** The pictures whose place on the page says what they are, by MapCheck::mark(): every place, for one shown in several. @return array<string,string> */
	private static function by_place( string $html, string $url, array $left ): array {
		$want = array_flip( array_map( [ MapCheck::class, 'mark' ], $left ) );
		$doc  = new \DOMDocument();
		if ( ! @$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a maker's markup is never clean
			return [];
		}
		foreach ( [ 'script', 'style', 'noscript', 'template' ] as $tag ) { // not words anybody reads
			foreach ( iterator_to_array( $doc->getElementsByTagName( $tag ), false ) as $n ) {
				$n->parentNode->removeChild( $n );
			}
		}
		$said = [];
		foreach ( $doc->getElementsByTagName( 'img' ) as $img ) {
			$at = MapCheck::mark( VendorPage::img_src( $img, $url ) );
			if ( isset( $want[ $at ] ) && ( $said[ $at ] ?? null ) !== '' ) {
				$said[ $at ] = self::is_control( $img ) ? 'Slider button' : ( self::in_quotation( $img ) ? 'Beside a quote' : '' );
			}
		}
		return array_filter( $said );
	}

	/** Whether the picture is all there is in a slider's button. */
	private static function is_control( \DOMElement $img ): bool {
		$e = $img->parentNode;
		for ( $k = 0; $k < self::CONTROL_CLIMB && $e instanceof \DOMElement; $k++, $e = $e->parentNode ) {
			if ( $e->getElementsByTagName( 'img' )->length > 1 ) {
				return false;
			}
			if ( preg_match( self::CONTROL, $e->getAttribute( 'class' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether the words nearest the picture are mostly a quotation, or it is in a row of items that mostly are (one typed without its marks). */
	private static function in_quotation( \DOMElement $img ): bool {
		$e = $img->parentNode;
		for ( $k = 0; $k < self::QUOTE_CLIMB && $e instanceof \DOMElement; $k++, $e = $e->parentNode ) {
			$words = self::words( $e );
			if ( mb_strlen( $words ) < self::QUOTE_WORDS ) {
				continue;
			}
			return mb_strlen( $words ) <= self::QUOTE_BOX && ( self::is_quotation( $words ) || self::in_quoted_row( $e ) );
		}
		return false;
	}

	/** Whether most of the items beside $e, in the nearest row of ROW_MIN or more, are quotations. */
	private static function in_quoted_row( \DOMElement $e ): bool {
		for ( $k = 0; $k < self::ROW_CLIMB && $e->parentNode instanceof \DOMElement; $k++, $e = $e->parentNode ) {
			$items = array_filter( array_map( [ self::class, 'words' ], array_filter( iterator_to_array( $e->parentNode->childNodes, false ), static fn( $n ) => $n instanceof \DOMElement ) ), static fn( $t ) => mb_strlen( $t ) >= self::QUOTE_WORDS );
			if ( count( $items ) >= self::ROW_MIN ) {
				return 2 * count( array_filter( $items, [ self::class, 'is_quotation' ] ) ) > count( $items );
			}
		}
		return false;
	}

	/** Whether a text of at most QUOTE_BOX characters is mostly one quotation. */
	private static function is_quotation( string $words ): bool {
		$n = mb_strlen( $words );
		return $n <= self::QUOTE_BOX && preg_match_all( self::QUOTE, $words, $m ) && max( array_map( 'mb_strlen', $m[1] ) ) >= self::QUOTE_SHARE * $n;
	}

	/** An element's words on one line. */
	private static function words( \DOMElement $e ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $e->textContent ) );
	}
}
