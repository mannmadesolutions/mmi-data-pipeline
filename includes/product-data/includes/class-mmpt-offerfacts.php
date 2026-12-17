<?php
/**
 * What sets the ways to buy one product apart (owner 2026-12-16, one maker page for every way to buy a product: "set
 * product meta/parameters which are unique to product variations/upgrades/crossgrades"): what the customer buys (the full
 * version, an update, a crossgrade), what they must own for it, and who it is for.
 *
 * Read from the product's title, the part in brackets. A plugin that keeps these facts itself answers instead:
 *  - `mmpt_offer_facts`      filter ( array $facts, int[] $ids ): id => { offer, from, audience, competitive, set[], save }.
 *  - `mmpt_offer_facts_save` filter ( null, int $id, array $fields ): the fields changed, '' puts one back to what is read.
 *                            Returns what mmpt_offer_facts_undo needs to take it back, or a WP_Error.
 *  - `mmpt_offer_facts_undo` filter ( false, int $id, mixed $undo ): true once put back.
 * Without one the panel shows the facts and offers no edit (`save` false).
 *
 * on_page() reads the same facts from the maker's page: its buy boxes, each naming an offer and one price.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OfferFacts {

	const OFFERS    = [ 'full' => 'Full version', 'update' => 'Update', 'upgrade' => 'Upgrade', 'crossgrade' => 'Crossgrade', 'loyalty' => 'Loyalty offer', 'addon' => 'Add-on', 'subscription' => 'Subscription', 'renewal' => 'Renewal', 'reinstatement' => 'Reinstatement', 'conversion' => 'Conversion', 'rental' => 'Rental' ];
	const AUDIENCES = [ 'retail' => 'Everyone', 'edu' => 'Student/Teacher', 'institution' => 'School' ];
	/** Offers a customer gets only for owning something. */
	const NEEDS     = [ 'update', 'upgrade', 'crossgrade', 'loyalty' ];
	/** How a title ends once what must be owned is said: the format, the platform, who it is for. */
	const TAIL      = '/\s*,\s*(?:download|digital|boxed|box|physical|usb|dvd|mac|windows|win|pc|perpetual|subscription|\d+[- ]?(?:year|month)s?|annual|monthly|student(?:\/teacher)?|teacher|academic|edu(?:cation(?:al)?)?|institution(?:al)?)\s*$/i';
	const PRICE     = '/(?:US)?[$€£]\s?(\d[\d.,]*)/u';
	const TILE_TEXT = 500;  // a buy box's words at most, its list left out: past this it holds more than one offer
	const LIST_TEXT = 6000; // the same with its list (Nuendo 15's crossgrade names 13 products in 870 characters)
	const ITEM_TEXT = 400;  // one product of that list at most, its editions included
	const SAID_MAX  = 80;   // characters of what must be owned in a way to buy's name
	const TILE_UP   = 7;    // levels from an offer's name to the box with its price
	const TILES_MAX = 40;

	/** The facts of each product. @param int[] $ids @return array<int,array{offer:string,from:string,audience:string,competitive:bool,sku:string,price:float,set:string[],save:bool}> */
	public static function of( array $ids ): array {
		$out = [];
		foreach ( $ids as $id ) {
			$p          = wc_get_product( (int) $id );
			$out[ $id ] = self::in_title( html_entity_decode( (string) get_post_field( 'post_title', (int) $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) + [
				'sku'   => $p ? (string) $p->get_sku() : '',
				'price' => $p ? (float) $p->get_regular_price() : 0.0,
				'set'   => [],
				'save'  => false,
			];
		}
		foreach ( (array) apply_filters( 'mmpt_offer_facts', $out, array_map( 'intval', $ids ) ) as $id => $f ) {
			if ( isset( $out[ $id ] ) && is_array( $f ) ) {
				$out[ $id ] = array_intersect_key( $f, $out[ $id ] ) + $out[ $id ];
			}
		}
		return $out;
	}

	/** What a title's brackets say. @return array{offer:string,from:string,audience:string,competitive:bool} */
	public static function in_title( string $title ): array {
		$said  = preg_match_all( '/\(((?:[^()]|\([^()]*\))*)\)/u', $title, $m ) ? implode( ', ', $m[1] ) : '';
		$offer = 'full';
		foreach ( [ 'crossgrade' => 'cross-?grade', 'upgrade' => 'upgrade', 'update' => 'update', 'renewal' => 'renewal', 'rental' => 'rental|rent-to-own', 'subscription' => 'subscription', 'addon' => 'add-?on' ] as $k => $rx ) {
			if ( preg_match( '/\b(?:' . $rx . ')\b/i', $said ) ) {
				$offer = $k;
				break;
			}
		}
		if ( $offer === 'full' && preg_match( '/\b(cross-?grade|upgrade)\b/i', $title, $w ) ) { // "Suite 7 Competitive Crossgrade (Download)"
			$offer = strtolower( $w[1] ) === 'upgrade' ? 'upgrade' : 'crossgrade';
		}
		$from = '';
		if ( preg_match( '/\bfrom\s+(.+)$/iu', $said, $f ) ) {
			$from = trim( $f[1] );
			while ( preg_match( self::TAIL, $from ) ) {
				$from = trim( (string) preg_replace( self::TAIL, '', $from ) );
			}
		}
		return [
			'offer'       => $offer,
			'from'        => $from,
			'audience'    => preg_match( '/\b(?:institution(?:al)?|school|campus|lab pack)\b/i', $said ) ? 'institution' : ( preg_match( '/\b(?:student|teacher|academic|edu|education(?:al)?)\b/i', $said ) ? 'edu' : 'retail' ),
			'competitive' => (bool) preg_match( '/\bcompetitive\b/i', $title ),
		];
	}

	/** A way to buy in words: "Update from Suite 6", "Full version, Student/Teacher". $whole: a long list of what must be owned isn't cut. */
	public static function label( array $f, bool $whole = false ): string {
		$name = $f['offer'] === 'crossgrade' && $f['competitive'] ? 'Competitive crossgrade' : ( self::OFFERS[ $f['offer'] ] ?? ucfirst( (string) $f['offer'] ) );
		return $name . ( $f['from'] !== '' ? ' from ' . ( $whole ? $f['from'] : self::short( $f['from'] ) ) : '' ) . ( $f['audience'] !== 'retail' ? ', ' . ( self::AUDIENCES[ $f['audience'] ] ?? $f['audience'] ) : '' );
	}

	/** What must be owned, cut to fit a line (group.js's short()). */
	public static function short( string $from ): string {
		return mb_strlen( $from ) > self::SAID_MAX ? rtrim( mb_substr( $from, 0, self::SAID_MAX ), ' ,' ) . '…' : $from;
	}

	/**
	 * The offers a page's buy boxes state: an element starting with an offer's name, and round it the box holding one price.
	 * @return array<int,array{offer:string,from:string[],price:float,sel:string}>
	 */
	public static function on_page( string $html ): array {
		if ( $html === '' || ! preg_match( self::PRICE, $html ) ) {
			return [];
		}
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = $doc->loadHTML( '<?xml encoding="utf-8"?>' . VendorPage::without_scripts( $html ), LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return [];
		}
		$xp  = new \DOMXPath( $doc );
		$low = "translate(normalize-space(.),'UPDATEGRCOSFLVINM','updategrcosflvinm')";
		$out = [];
		$hit = $xp->query( "//*[not(self::script or self::style or self::option)][starts-with({$low},'update') or starts-with({$low},'upgrade') or starts-with({$low},'crossgrade') or starts-with({$low},'competitive crossgrade') or starts-with({$low},'full version') or starts-with({$low},'full license')]" );
		foreach ( $hit ? iterator_to_array( $hit ) : [] as $el ) {
			$said = self::text( $el );
			if ( mb_strlen( $said ) > self::TILE_TEXT || ! preg_match( '/^(competitive\s+)?(update|upgrade|crossgrade|full version|full license)\b/i', $said, $m ) ) {
				continue;
			}
			$box = self::box( $el );
			if ( ! $box ) {
				continue;
			}
			[ $node, $price ] = $box;
			$offer = str_starts_with( strtolower( $m[2] ), 'full' ) ? 'full' : strtolower( $m[2] );
			$from  = $offer === 'full' ? [] : self::owned( $xp, $node );
			$key   = $offer . '|' . $price . '|' . implode( '|', $from );
			$sel   = self::selector( $node );
			if ( ! isset( $out[ $key ] ) || ( $out[ $key ]['sel'] === '' && $sel !== '' ) ) {
				$out[ $key ] = [ 'offer' => $offer, 'from' => $from, 'price' => $price, 'sel' => $sel ];
			}
			if ( count( $out ) >= self::TILES_MAX ) {
				break;
			}
		}
		return array_values( $out );
	}

	/** The nearest element round $el with exactly one price. @return array{0:\DOMElement,1:float}|null */
	private static function box( \DOMElement $el ): ?array {
		for ( $n = $el, $up = 0; $n instanceof \DOMElement && $up <= self::TILE_UP; $n = $n->parentNode, $up++ ) {
			$said = self::text( $n );
			if ( mb_strlen( $said ) > self::LIST_TEXT || ( mb_strlen( $said ) > self::TILE_TEXT && mb_strlen( self::text( $n, [ 'li' ] ) ) > self::TILE_TEXT ) ) {
				return null;
			}
			$many = preg_match_all( self::PRICE, $said, $m );
			if ( $many === 1 ) {
				return [ $n, (float) str_replace( ',', '', rtrim( $m[1][0], '.,' ) ) ];
			}
			if ( $many > 1 ) {
				return null; // a sale's old and new price, or several offers: which is meant can't be told
			}
		}
		return null;
	}

	/** What a buy box says must be owned: its list, else the words after "from". Nothing when a product of the list can't be read: part of a list would turn customers away. @return string[] */
	private static function owned( \DOMXPath $xp, \DOMElement $box ): array {
		$items = [];
		foreach ( $xp->query( './/li', $box ) as $li ) {
			$t = self::text( $li );
			if ( mb_strlen( $t ) > self::ITEM_TEXT ) {
				return [];
			}
			if ( $t !== '' && ! preg_match( self::PRICE, $t ) ) {
				$items[] = $t;
			}
		}
		if ( ! $items && preg_match( '/\bfrom\s+(.{2,200}?)(?=\s*(?:(?:US)?[$€£]|$))/iu', self::text( $box ), $m ) ) {
			$items = [ trim( $m[1] ) ];
		}
		return array_values( array_unique( $items ) );
	}

	/** An element's words, a space between its blocks. @param string[] $without elements left out, besides scripts and styles */
	private static function text( \DOMNode $n, array $without = [] ): string {
		$out = '';
		foreach ( $n->childNodes as $c ) {
			$out .= $c instanceof \DOMText ? $c->nodeValue : ( $c instanceof \DOMElement && ! in_array( $c->nodeName, [ 'script', 'style', ...$without ], true ) ? ' ' . self::text( $c, $without ) . ' ' : '' ); // audit-ok: loop is one element's children; haystack is three tag names
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $out ) );
	}

	/** What outlines the box on the page: its id, or one of the two elements round it with no other box in between. '' when none has one. */
	private static function selector( \DOMElement $n ): string {
		for ( $up = 0; $n instanceof \DOMElement && $up < 3; $n = $n->parentNode, $up++ ) {
			$id = $n->getAttribute( 'id' );
			if ( $id !== '' && preg_match( '/^[\w:.-]+$/', $id ) && preg_match_all( self::PRICE, self::text( $n ) ) === 1 ) {
				return '[id="' . $id . '"]';
			}
		}
		return '';
	}

	/**
	 * Which of the page's offers is each product, where that can be told: the same kind of offer, naming the same thing to
	 * own, or the whole list of them; with nothing named on the product, the same price; a full version by its price. Each offer goes to one product.
	 * @return array<int,array> product id → on_page() offer
	 */
	public static function matched( array $facts, array $offers ): array {
		$out  = [];
		$bare = static fn( string $s ): string => (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( $s ) );
		foreach ( [ 'named', 'priced' ] as $by ) { // a name first: two offers may cost the same
			foreach ( $facts as $id => $f ) {
				if ( isset( $out[ $id ] ) || $f['audience'] !== 'retail' ) {
					continue;
				}
				foreach ( $offers as $k => $o ) {
					if ( $o['offer'] !== $f['offer'] ) {
						continue;
					}
					$owns = $bare( $f['from'] );
					$same = $by === 'named'
						? $owns !== '' && ( $bare( self::listed( $o['from'] ) ) === $owns || array_filter( $o['from'], static fn( $x ) => $bare( $x ) === $owns ) )
						: ( $owns === '' && abs( $o['price'] - $f['price'] ) < 0.011 );
					if ( $same ) {
						$out[ $id ] = $o;
						unset( $offers[ $k ] );
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * What a person should look at: an offer that needs something owned and doesn't say what, or a range written from the
	 * newest version down ("Suite 5-1"), which isn't read as versions. `use`: what to put there, when it is known; `list`: the products it names, when the page lists several.
	 * @param array|null $page the product's offer on the page (matched()) @return array{say:string,use:string,list?:string[]}|null
	 */
	public static function check( array $f, ?array $page ): ?array {
		if ( in_array( 'from', $f['set'], true ) ) {
			return null; // a person said it
		}
		if ( $f['from'] === '' && in_array( $f['offer'], self::NEEDS, true ) ) {
			$list = $page['from'] ?? [];
			$many = count( $list );
			$page = $many > 1 ? sprintf( '. This page names %d products, any one of them.', $many ) : ( $many ? '. This page does.' : ', and it wasn’t found on this page.' . ( $f['save'] ? ' Pick it on the page, or type it.' : '' ) );
			return [ 'say' => 'Your store doesn’t say what the customer must own' . $page, 'use' => self::listed( $list ), 'list' => $many > 1 ? $list : [] ];
		}
		if ( preg_match( '/(?<![\d.])(\d{1,2})\s*[-–]\s*(\d{1,2})(?![\d.])/u', $f['from'], $m ) && (int) $m[1] > (int) $m[2] ) {
			return [ 'say' => sprintf( '“%1$s” isn’t read as versions. Written as %3$d-%2$d it covers versions %3$d to %2$d.', $m[0], $m[1], $m[2] ), 'use' => str_replace( $m[0], $m[2] . '-' . $m[1], $f['from'] ) ];
		}
		return null;
	}

	/** "A, B or C". @param string[] $items */
	private static function listed( array $items ): string {
		$last = array_pop( $items );
		return $items ? implode( ', ', $items ) . ' or ' . $last : (string) $last;
	}
}
