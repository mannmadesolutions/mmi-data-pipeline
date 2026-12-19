<?php
/**
 * The Chrome extension's panel on a maker page that sells one product several ways (PageGroups), as data for group.js:
 * the question whether this is the page of all of them, the parts they share with where each can come from, and what sets
 * each apart (OfferFacts). ExtBridge puts it in the panel and answers its route; the review's words are here too.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class GroupPanel {

	const POLL_MS   = 4000;
	const FROM_MAX  = 2000; // characters of what must be owned: a competitive crossgrade lists a dozen products and their editions
	/** How a part is said of several products: they "have it" or "have them". */
	const ONE       = [ 'description' ];
	/** Parts a pick on the page can read (features come from the description's lists). */
	const PICKS     = [ 'description', 'pictures', 'requirements', 'manual', 'videos', 'audio' ];

	/** The group as the panel draws it. $html: the page's stored copy; $mapped: the site has a map, so parts are picked with the mapper. */
	public static function data( string $host, array $g, string $html, bool $mapped ): array {
		$facts  = OfferFacts::of( $g['ids'] );
		$labels = self::labels( $facts );
		$offers = OfferFacts::on_page( $html );
		$found  = OfferFacts::matched( $facts, $offers );
		$shared = PageGroups::shared( $host, $g['ids'] );
		$n      = count( $g['ids'] );
		$parts  = [];
		foreach ( $shared['parts'] as $k => $p ) {
			$parts[] = self::part( $k, $p, $facts, $shared['plans'], $n, $mapped, trim( ( $g['brand'] ?? '' ) . ' ' . $g['name'] ) );
		}
		$rows  = [];
		$stock = Store::stock_statuses( $g['ids'] );
		foreach ( self::ordered( $facts ) as $id ) {
			$f      = $facts[ $id ];
			$check  = OfferFacts::check( $f, $found[ $id ] ?? null );
			$rows[] = [
				'id'       => $id,
				'title'    => self::title( $id ),
				'label'    => $labels[ $id ],
				'offer'    => $f['offer'],
				'competitive' => $f['competitive'],
				'from'     => $f['from'],
				'audience' => $f['audience'],
				'sku'      => $f['sku'],
				'price'    => $f['price'] > 0 ? html_entity_decode( wp_strip_all_tags( wc_price( $f['price'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '',
				'stock'    => isset( $stock[ $id ] ) ? Store::stock_said( [ $stock[ $id ] ] ) : null,
				'here'     => isset( $found[ $id ] ),
				'sel'      => (string) ( $found[ $id ]['sel'] ?? '' ),
				'check'    => (string) ( $check['say'] ?? '' ),
				'use'      => $f['save'] ? (string) ( $check['use'] ?? '' ) : '',
				'list'     => $check['list'] ?? [],
				'alone'    => isset( $shared['plans'][ $id ] ) ? '' : 'Product Data leaves it alone, so the shared parts don’t go to it.',
			];
		}
		$save = (bool) array_filter( array_column( $facts, 'save' ) );
		$last = PageGroups::last( $g );
		$out  = [
			'key'       => $g['key'],
			'name'      => $g['name'],
			'n'         => $n,
			'confirmed' => $g['confirmed'],
			'ask'       => count( $g['names'] ) > 1 ? sprintf( 'Their titles name it in %d ways: %s. Saying yes treats them as one product: each reads the whole page, and you can set what they share.', count( $g['names'] ), self::quoted( $g['names'] ) ) : 'Saying yes settles it for all of them, and lets you set what they share.',
			'page'      => $html !== '' ? self::compared( $offers, $found, $n ) : null,
			'parts'     => $parts,
			'rows'      => $rows,
			'edit'      => $save,
			'note'      => $save ? '' : 'Read from each product’s title. To change one, change its title.',
			'offers'    => $save ? self::choices( OfferFacts::OFFERS ) : [],
			'audiences' => $save ? self::choices( OfferFacts::AUDIENCES ) : [],
			'from_max'  => self::FROM_MAX,
		];
		if ( $last && $last['state'] === 'running' ) {
			$out['busy'] = sprintf( 'Writing: %d of %d products done…', $last['of'] - count( $last['left'] ), $last['of'] );
		} elseif ( $last && in_array( $last['state'], [ 'done', 'stalled' ], true ) && $last['at'] > time() - DAY_IN_SECONDS ) {
			$out['done'] = self::said( $last );
		}
		return $out;
	}

	/** A product's whole title, as the store shows it. */
	private static function title( int $id ): string {
		return html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * What the page sells beside what the store sells (owner 2026-12-16: "8 ways to buy" was the store's count, and the page
	 * sells it three ways). `offers`: each of the page's own buy options, with the product it is (0: none of them, as far as
	 * can be told). The rest of the products are only the store's: the rows without `here`.
	 */
	private static function compared( array $offers, array $found, int $n ): array {
		$is  = array_flip( array_map( [ self::class, 'offer_key' ], $found ) );
		$out = array_map(
			static fn( $o ) => [
				'label'   => ( OfferFacts::OFFERS[ $o['offer'] ] ?? ucfirst( $o['offer'] ) ) . ( $o['from'] ? ' from ' . OfferFacts::short( implode( ', ', $o['from'] ) ) : '' ),
				'price'   => html_entity_decode( wp_strip_all_tags( wc_price( $o['price'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'sel'     => $o['sel'],
				'product' => (int) ( $is[ self::offer_key( $o ) ] ?? 0 ),
			],
			$offers
		);
		return [
			'offers' => $out,
			'say'    => $out
				? sprintf( 'This page sells it %s. %s.', count( $out ) === 1 ? 'one way' : count( $out ) . ' ways', $found ? sprintf( '%d of your %d products %s', count( $found ), $n, count( $found ) === 1 ? 'is one of them' : 'are among them' ) : sprintf( 'None of your %d products could be told to be one of them', $n ) )
				: 'This page’s own buy options couldn’t be read, so it can’t be said which of your products it sells.',
		];
	}

	private static function offer_key( array $o ): string {
		return $o['offer'] . '|' . $o['price'] . '|' . implode( '|', $o['from'] );
	}

	/**
	 * Each way to buy in words. Where two would read the same (a cable in several lengths), what its title has and the others'
	 * don't says it instead. @return array<int,string>
	 */
	private static function labels( array $facts ): array {
		$out   = array_map( [ OfferFacts::class, 'label' ], $facts );
		$times = array_count_values( $out );
		$words = array_map( static fn( $id ) => preg_split( '/[\s()]+/u', html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY ), array_combine( array_keys( $facts ), array_keys( $facts ) ) );
		$all   = array_intersect( ...array_values( $words ) ); // in every title
		foreach ( $out as $id => $label ) {
			if ( $times[ $label ] > 1 ) {
				$own        = trim( implode( ' ', array_diff( $words[ $id ], $all ) ), ' ,' );
				$out[ $id ] = $own !== '' ? $own . ( $label === OfferFacts::OFFERS['full'] ? '' : ' · ' . $label ) : $label;
			}
		}
		return $out;
	}

	/** What the last write did, for the line its Undo is on. */
	private static function said( array $r ): string {
		$sent = array_sum( array_column( $r['todo'], 'review' ) );
		$what = array_filter( [ $sent ? sprintf( '%d %s sent to Review', $sent, $sent === 1 ? 'description' : 'descriptions' ) : '', $r['of'] && ( $r['wrote'] || ! $sent ) ? sprintf( '%d of %d products changed', $r['wrote'], $r['of'] ) : '', $r['facts'] ? sprintf( '%d corrected', count( $r['facts'] ) ) : '' ] );
		return 'Last commit: ' . implode( ', ', $what ) . ( $r['state'] === 'stalled' ? '. It stopped before the end' : '' ) . ( $r['errors'] ? sprintf( '. %d could not be written', count( $r['errors'] ) ) : '' ) . '.';
	}

	/** One shared part: what they have, and its sources, the one that helps most first. */
	private static function part( string $k, array $p, array $facts, array $plans, int $n, bool $mapped, string $name ): array { // $name: what a shop is searched for
		$sources = [];
		foreach ( $p['sources'] as $from => $ids ) {
			$sources[] = [ 'id' => $from, 'n' => count( $ids ), 'ids' => $ids, 'label' => self::source( $k, $from, $p, $facts ) ];
		}
		usort( $sources, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
		$first = (int) ( array_key_first( $plans ) ?? 0 );
		$out   = [
			'key'     => $k,
			'label'   => PageGroups::PARTS[ $k ],
			'now'     => self::now( $k, $p, $n ),
			'have'    => (object) array_map( static fn( $many ) => self::has( $k, $many ), $p['have'] ),
			'sources' => $sources,
		];
		if ( $k === 'pictures' && $p['holder'] ) { // the set they can all have, shown and changed here before it goes to any of them
			$holder         = $plans[ $p['holder'] ];
			$out['gallery'] = [
				'product' => $p['holder'],
				'detail'  => PictureDetail::state( $p['holder'], PageGroups::pictures_of( $holder ) ), // they share the pictures, so one product's larger copies are all of theirs
				'now'  => PictureSet::own( PageGroups::pictures_of( $holder ) ),
				'page' => PictureSet::view( $p['holder'], VendorMaps::host( (string) $holder['url'] ), (array) $holder['fields']['pictures'], false, false )['page'],
				'have' => (object) array_map( static fn( $plan ) => PictureSet::tokens( PageGroups::pictures_of( $plan ) ), $plans ),
			];
		}
		if ( in_array( $k, self::PICKS, true ) && $first && ( $k === 'pictures' || $mapped ) ) {
			$to          = $k === 'pictures' && $p['holder'] ? $p['holder'] : $first; // pictures go to the one that has most, and from it to the rest
			$out['pick'] = [ 'kind' => $k === 'pictures' ? 'pictures' : 'map', 'part' => $k, 'product' => $to, 'title' => (string) $plans[ $to ]['title'] ];
		}
		if ( $first && in_array( $k, PictureSources::FOR, true ) ) { // where else it may be: the maker's other pages and the shops (owner 2026-12-19: every part)
			$to               = $k === 'pictures' && $p['holder'] ? $p['holder'] : $first;
			$out['look']      = PictureSources::of( $to, $name, $k );
			$out['look_lead'] = PictureSources::lead( $k );
		}
		$text = $k === 'description' && $first ? Descriptions::plain( (string) ( $plans[ $first ]['raw']['description'] ?? '' ) ) : '';
		if ( $text !== '' ) {
			$out['find'] = [ mb_substr( $text, 0, 60 ), mb_substr( $text, -60 ) ]; // outlined on the page while the row is pointed at
		}
		return $out;
	}

	/** What one product has of a part, for its line in the part's list of products. */
	private static function has( string $k, int $many ): string {
		return ! $many ? 'Has none' : ( $k === 'description' || $k === 'requirements' ? 'Has ' . ( $k === 'description' ? 'one' : 'them' ) : 'Has ' . $many );
	}

	/** "This page (fills 3)", "The full version’s 6 (adds to 7)". */
	private static function source( string $k, string $from, array $p, array $facts ): string {
		$ids = $p['sources'][ $from ];
		if ( $from === 'same' ) {
			return isset( $p['set'] ) ? sprintf( 'These %d, in place of theirs', count( $p['set'] ) ) : 'The same pictures for all, in place of theirs';
		}
		if ( $from === 'copy' ) {
			$has = $k === 'description' || $k === 'requirements' ? '' : ' ' . $p['have'][ $p['holder'] ];
			return ucfirst( self::holder( $p['holder'], $facts ) ) . '’s' . $has . sprintf( $k === 'pictures' ? ' (adds to %d)' : ' (fills %d)', count( $ids ) );
		}
		$review = count( $p['review'] );
		$empty  = count( array_filter( $ids, static fn( $id ) => ! ( $p['have'][ $id ] ?? 0 ) ) );
		$does   = $k === 'pictures' && $empty < count( $ids ) ? 'adds to' : ( $empty === count( $ids ) ? 'fills' : 'updates' );
		return sprintf( 'This page (%s %d%s)', $does, count( $ids ), $review ? sprintf( ', %s to Review', $review === count( $ids ) ? 'all' : $review ) : '' );
	}

	/** The product a copy comes from, as a person would name it. */
	private static function holder( int $id, array $facts ): string {
		$f = $facts[ $id ];
		return $f['offer'] === 'full' && $f['audience'] === 'retail' && count( array_filter( $facts, static fn( $x ) => $x['offer'] === 'full' && $x['audience'] === 'retail' ) ) === 1 ? 'the full version' : '#' . $id;
	}

	/** What they have now: "5 of 8 have them.", "6 on 1, 1 on 7." */
	private static function now( string $k, array $p, int $n ): string {
		$it   = in_array( $k, self::ONE, true ) ? 'it' : 'them';
		$with = count( array_filter( $p['have'] ) );
		if ( $k === 'pictures' && count( array_unique( $p['have'] ) ) > 1 ) {
			$by = array_count_values( $p['have'] );
			krsort( $by );
			$say = implode( ', ', array_map( static fn( $many, $on ) => sprintf( '%d on %d', $many, $on ), array_keys( $by ), $by ) ) . ( count( $p['have'] ) === 1 ? ' product.' : ' products.' );
		} else {
			$say = $with === $n ? sprintf( 'All %d have %s.', $n, $it ) : ( $with ? sprintf( $with === 1 ? '%d of %d has %s.' : '%d of %d have %s.', $with, $n, $it ) : sprintf( 'None of the %d has %s.', $n, $it ) );
		}
		$page = array_filter( $p['sources']['page'] ?? [], static fn( $id ) => ( $p['have'][ $id ] ?? 0 ) > 0 );
		$off = count( $p['sources']['same'] ?? [] );
		return $say . ( $off ? sprintf( ' %d %s other pictures, or another order.', $off, $off === 1 ? 'has' : 'have' ) : '' ) . ( $k === 'description' && $page ? ' This page’s wording has changed since.' : '' ) . ( $p['waiting'] ? sprintf( ' %s in Review.', $p['waiting'] === $n ? 'All wait' : $p['waiting'] . ( $p['waiting'] === 1 ? ' waits' : ' wait' ) ) : '' );
	}

	/** Full versions first, then updates, upgrades, crossgrades and the rest, each by price. @return int[] */
	private static function ordered( array $facts ): array {
		$rank = array_flip( array_keys( OfferFacts::OFFERS ) );
		uasort( $facts, static fn( $a, $b ) => [ $rank[ $a['offer'] ] ?? 99, $a['audience'] !== 'retail', $a['price'] ] <=> [ $rank[ $b['offer'] ] ?? 99, $b['audience'] !== 'retail', $b['price'] ] );
		return array_keys( $facts );
	}

	/** @return array<int,array{0:string,1:string}> */
	private static function choices( array $words ): array {
		return array_map( null, array_map( 'strval', array_keys( $words ) ), array_values( $words ) );
	}

	/** “A” and “B”. @param string[] $names */
	private static function quoted( array $names ): string {
		$names = array_map( static fn( $x ) => '“' . $x . '”', $names );
		$last  = array_pop( $names );
		return $names ? implode( ', ', $names ) . ' and ' . $last : $last;
	}

	/* ── The review ─────────────────────────────────────────────────────── */

	/**
	 * What the person chose, held to what can be done now: $src part → page|copy|same, $only part → the products it goes to (a
	 * part not named there goes to every one its source helps), $facts product → fields, $gallery the set of pictures 'same'
	 * gives them all (PictureSet's tokens; none: the holder's).
	 * @return array{todo:array,facts:array,shared:array,was:array}|\WP_Error
	 */
	public static function chosen( string $host, array $g, array $src, array $only, array $facts, array $gallery = [] ) {
		$shared = PageGroups::shared( $host, $g['ids'] );
		$has    = array_map( [ PageGroups::class, 'pictures_of' ], $shared['plans'] );
		$set    = [];
		if ( ( $src['pictures'] ?? '' ) === 'same' && isset( $shared['parts']['pictures'] ) ) {
			$set = $gallery ? PictureSet::asked( $gallery, array_merge( [], ...array_values( $has ) ) ) : PictureSet::tokens( $has[ $shared['parts']['pictures']['holder'] ] ?? [] );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			$shared['parts']['pictures']['sources']['same'] = array_keys( array_filter( $has, static fn( $atts ) => PictureSet::tokens( $atts ) !== $set ) );
		}
		$todo   = [];
		foreach ( $src as $k => $from ) {
			$ids = $shared['parts'][ $k ]['sources'][ $from ] ?? [];
			if ( array_key_exists( $k, $only ) ) {
				$ids = array_values( array_intersect( $ids, array_map( 'intval', (array) $only[ $k ] ) ) );
			}
			if ( $ids ) {
				$todo[ $k ] = ( $from === 'same' ? [ 'set' => $set ] : [] ) + [ 'from' => (string) $from, 'holder' => $shared['parts'][ $k ]['holder'], 'ids' => $ids, 'review' => $from === 'page' ? count( array_intersect( $shared['parts'][ $k ]['review'], $ids ) ) : 0 ];
			}
		}
		$was  = OfferFacts::of( $g['ids'] );
		$want = [];
		foreach ( $facts as $id => $f ) {
			if ( ! isset( $was[ $id ] ) || ! is_array( $f ) || ! $was[ $id ]['save'] ) {
				continue;
			}
			$new = [];
			if ( isset( $f['offer'], OfferFacts::OFFERS[ $f['offer'] ] ) && $f['offer'] !== $was[ $id ]['offer'] ) {
				$new['offer'] = (string) $f['offer'];
			}
			if ( isset( $f['audience'], OfferFacts::AUDIENCES[ $f['audience'] ] ) && $f['audience'] !== $was[ $id ]['audience'] ) {
				$new['audience'] = (string) $f['audience'];
			}
			$from = isset( $f['from'] ) ? sanitize_text_field( (string) $f['from'] ) : null;
			if ( mb_strlen( (string) $from ) > self::FROM_MAX ) { // never cut: the products past the cut would be lost
				return new \WP_Error( 'mmpt_group', sprintf( 'What the customer must own is too long for #%1$d (%2$d characters, at most %3$d). Pick a smaller part of the page, or shorten it.', $id, mb_strlen( $from ), self::FROM_MAX ), [ 'status' => 400 ] );
			}
			if ( $from !== null && $from !== $was[ $id ]['from'] ) {
				$new['from'] = $from;
			}
			if ( $new ) {
				$want[ (int) $id ] = $new;
			}
		}
		return $todo || $want ? [ 'todo' => $todo, 'facts' => $want, 'shared' => $shared, 'was' => $was ] : new \WP_Error( 'mmpt_group', 'Nothing to change: the products have what was chosen already.', [ 'status' => 409 ] );
	}

	/** The review's facts: each product changed, as it is and as it will be. @return array<int,array{id:int,was:string,now:string}> */
	public static function facts_said( array $c ): array {
		$out = [];
		foreach ( $c['facts'] as $id => $new ) {
			$out[] = [ 'id' => $id, 'was' => OfferFacts::label( $c['was'][ $id ], true ), 'now' => OfferFacts::label( $new + $c['was'][ $id ], true ) ];
		}
		return $out;
	}

	/** A part of the review: its source, the products it changes, and what it does to them. */
	public static function part_said( string $k, array $t, array $c ): array {
		$p      = $c['shared']['parts'][ $k ];
		$p      = [ 'sources' => [ $t['from'] => $t['ids'] ], 'review' => array_values( array_intersect( $p['review'], $t['ids'] ) ) ] + array_intersect_key( $t, [ 'set' => 1 ] ) + $p; // what was chosen, not all it could do
		return [
			'key'      => $k,
			'label'    => PageGroups::PARTS[ $k ],
			'source'   => self::source( $k, $t['from'], $p, $c['was'] ),
			'products' => array_map( static fn( $id ) => [ 'id' => $id, 'title' => self::title( $id ) ], $t['ids'] ),
			'review'   => $t['from'] === 'page' ? count( $p['review'] ) : 0,
		];
	}
}
