<?php
/**
 * A product's pictures as a person sets them (owner 2026-12-16: "when the user maps images from a vendor product URL, they
 * mostly should replace the existing images or the user should be able to decide that globally per product or be able to
 * manage the images before and after").
 *
 * A gallery is a list of tokens in order, the first one leading: "att:ID" for a picture the store has, an address for one
 * of the page's. What a person sets is written exactly (Pictures::pick() with a `how`, arranged()); Undo puts the old set back.
 *
 * Each product keeps how it follows its page (HOW_META): replace (the page's pictures are its pictures), add (those it lacks
 * join its own) or keep (as they are: also what a set arranged by hand becomes). With nothing decided, pictures a person
 * mapped on the site replace, and the general reader's only add. Fills of many products never replace: only a person's
 * commit of one product, or of the ways to buy one, does.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PictureSet {

	const HOW_META = '_mmpt_pictures_how'; // replace | add | keep: a person's choice for this product
	const HOWS     = [ 'replace', 'add', 'keep' ];
	const ATT      = 'att:';
	const KEY_MIN  = 8;                    // a file name shorter than this finds too much on a page, unless it is a number
	const NUM_MIN  = 5;
	/** What a site adds to a file's name for one of its sizes. */
	const SIZE_RX  = '~(?:[-_](?:(?:extra|x)[-_]?)?(?:small|medium|large|thumb|thumbnail|scaled|master|original)|[-_@]\d{2,4}x\d{2,4}|[-_]\d{3,4}(?:px|w)|@[23]x)+$~i';

	/* ── How a product follows its page ─────────────────────────────────── */

	/** A person's choice for product $id, or '' (none made). */
	public static function how( int $id ): string {
		$how = (string) get_post_meta( $id, self::HOW_META, true );
		return in_array( $how, self::HOWS, true ) ? $how : '';
	}

	/** Keeps a person's choice for product $id. */
	public static function decide( int $id, string $how ): void {
		if ( in_array( $how, self::HOWS, true ) ) {
			update_post_meta( $id, self::HOW_META, $how );
		}
	}

	/* ── What the panel shows ───────────────────────────────────────────── */

	/**
	 * The Pictures row's before and after: what the product has, what its page offers, and how it follows the page.
	 * $f: ProductPreview's pictures field; $mapped: a person's pick reads the page's pictures; $adds: a plain write would add some.
	 * waits: a set made here is still to be written, so there is nothing to set yet. detail: the larger copies it lacks (PictureDetail).
	 * value: the row's words, which say nothing of what a plain read would do: the set below them does.
	 * @return array{product:int,now:array,page:array,how:string,waits:bool,detail:array,value:string}
	 */
	public static function view( int $id, string $host, array $f, bool $mapped, bool $adds ): array {
		$atts = array_map( 'intval', array_column( (array) ( $f['current']['images'] ?? [] ), 'id' ) );
		$page = self::offered( $id, $host, $atts, $f, $mapped );
		$how  = self::how( $id );
		return [
			'product' => $id,
			'now'     => self::own( $atts ),
			'page'    => $page,
			'how'     => $how !== '' ? $how : ( $mapped && $page ? 'replace' : ( $adds ? 'add' : 'keep' ) ),
			'waits'   => (bool) Pictures::picked( $id ),
			'detail'  => PictureDetail::state( $id, $atts ),
			'value'   => sprintf( '%d now · %s', count( $atts ), $page ? count( $page ) . ' on its page' : 'none read on its page' ),
		];
	}

	/**
	 * Pictures the store has, as tiles. m: what finds each on a page: its maker's file, or ($ours) its file here.
	 * @param int[] $atts
	 * @return list<array{t:string,i:string,u:string,from:string,m:string[]}>
	 */
	public static function own( array $atts, bool $ours = false ): array {
		$atts = array_slice( $atts, 0, Pictures::MAX_PICKED );
		update_meta_cache( 'post', $atts );
		return array_map(
			static function ( int $att ) use ( $ours ) {
				$src = (string) get_post_meta( $att, \MMI_Media_Helper::SOURCE_URL_META_KEY, true );
				return [
					't'    => self::ATT . $att,
					'i'    => (string) ( wp_get_attachment_image_url( $att, 'thumbnail' ) ?: wp_get_attachment_url( $att ) ),
					'u'    => $src,
					'from' => $src !== '' ? VendorMaps::host( $src ) : '',
					'm'    => $ours ? self::file_keys( $att ) : self::keys( $src ),
				];
			},
			$atts
		);
	}

	/** The page's pictures as tiles, each saying which of the product's it is (of), if any; a vetoed one isn't offered. @param int[] $atts */
	private static function offered( int $id, string $host, array $atts, array $f, bool $mapped ): array {
		$urls = array_slice( array_values( array_filter( array_map( 'strval', (array) ( $f['proposed']['images'] ?? [] ) ), static fn( $u ) => (bool) preg_match( '#^https?://#i', $u ) ) ), 0, Pictures::MAX_PICKED );
		if ( ! $urls ) {
			return [];
		}
		$read = (array) ( $f['merge']['page'] ?? [] );
		if ( ! $read && $mapped ) { // compared picture by picture (fingerprints are downloaded once and kept)
			$read = PictureMatch::merge( $atts, $urls, false, $id, $host )['page'];
		}
		if ( ! $read ) { // the general reader's: by address alone, so opening a panel downloads nothing
			$rules = PictureChoices::for_product( $id, $host );
			$urls  = array_values( array_filter( $urls, static fn( $u ) => ! PictureChoices::vetoed_address( $rules, $u ) ) ); // as the runner leaves them out (owner 2026-12-22: vetoed ones were offered here, then dropped at the commit without a word)
			$have  = [];
			foreach ( $atts as $att ) {
				foreach ( self::keys( (string) get_post_meta( $att, \MMI_Media_Helper::SOURCE_URL_META_KEY, true ) ) as $k ) {
					$have[ $k ] ??= $att;
				}
			}
			$read = array_map(
				static function ( $u ) use ( $have ) {
					$of = array_values( array_intersect_key( $have, array_flip( self::keys( $u ) ) ) )[0] ?? 0;
					return [ 'url' => $u, 'kind' => $of ? 'have' : 'new', 'of' => $of ];
				},
				$urls
			);
		}
		$better = array_flip( array_map( static fn( $p ) => $p['kind'] === 'sharper' ? (int) $p['of'] : 0, $read ) );
		$out    = [];
		foreach ( $read as $p ) {
			$of = (int) ( $p['of'] ?? 0 );
			if ( $p['kind'] === 'vetoed' || ( $p['kind'] === 'have' && empty( $p['doubt'] ) && ( ! $of || isset( $better[ $of ] ) ) ) ) { // the second: another copy of one already listed
				continue;
			}
			$kind  = ! empty( $p['doubt'] ) ? 'maybe' : (string) $p['kind'];
			$out[] = [ 't' => (string) $p['url'], 'i' => (string) $p['url'], 'u' => (string) $p['url'], 'kind' => $kind, 'of' => $of && $kind !== 'maybe' ? self::ATT . $of : '', 'm' => self::keys( (string) $p['url'] ) ];
		}
		return $out;
	}

	/**
	 * What finds a picture on its maker's page: its address's path, and its file name without the size a site adds to it
	 * (a page shows "…/137695-small.jpg" where the store took "…/137695-extra-large.jpg").
	 * @return string[]
	 */
	public static function keys( string $url ): array {
		$path = strtolower( trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' ) );
		if ( $path === '' ) {
			return [];
		}
		$name = (string) preg_replace( self::SIZE_RX, '', (string) pathinfo( $path, PATHINFO_FILENAME ) );
		$min  = ctype_digit( $name ) ? self::NUM_MIN : self::KEY_MIN;
		return array_values( array_unique( array_filter( [ mb_strlen( $path ) >= ExtBridge::HAS_KEY ? $path : '', strlen( $name ) >= $min ? '/' . $name : '' ] ) ) );
	}

	/** What finds a picture on our own product page: its file's place in the uploads, whichever size is shown. @return string[] */
	private static function file_keys( int $att ): array {
		$file = strtolower( (string) get_post_meta( $att, '_wp_attached_file', true ) );
		return $file !== '' ? [ (string) preg_replace( '~(?:-scaled)?\.[a-z0-9]+$~', '', $file ) ] : [];
	}

	/* ── A set a person asked for ───────────────────────────────────────── */

	/** @param int[] $atts @return string[] */
	public static function tokens( array $atts ): array {
		return array_map( static fn( $a ) => self::ATT . (int) $a, array_values( $atts ) );
	}

	/** The attachment a token names, or 0 (an address). */
	public static function att( string $token ): int {
		return str_starts_with( $token, self::ATT ) ? (int) substr( $token, strlen( self::ATT ) ) : 0;
	}

	/**
	 * A set as the panel sent it, held to what it may name: pictures in $own, and addresses that aren't this store's.
	 * @param int[] $own
	 * @return string[]|\WP_Error
	 */
	public static function asked( array $tokens, array $own ) {
		$own = array_flip( $own );
		$out = [];
		foreach ( array_slice( array_map( 'strval', $tokens ), 0, Pictures::MAX_PICKED ) as $t ) {
			$att = self::att( $t );
			if ( $att ? ! isset( $own[ $att ] ) : ( ! preg_match( '#^https?://#i', $t ) || BrandSites::host( $t ) === BrandSites::host( home_url() ) ) ) {
				return new \WP_Error( 'mmpt_picture_set', 'The product’s pictures changed since this was shown, so nothing was written. Look again.' );
			}
			$out[ $att ? $t : Enrichment::largest_variant( $t, '' ) ] = true;
		}
		return $out ? array_map( 'strval', array_keys( $out ) ) : new \WP_Error( 'mmpt_picture_set', 'Keep at least one picture: a product is never left with none.' );
	}

	/**
	 * A set as PictureMatch::merge() would say it, so the runner writes and records it the same way: exactly these pictures,
	 * in this order. A page picture the product has already is that one (nothing is downloaded twice), a sharper copy takes
	 * its place, and one a person vetoed stays off.
	 * @param int[]    $current
	 * @param string[] $tokens
	 */
	public static function arranged( array $current, array $tokens, int $id ): array {
		$urls  = array_values( array_filter( $tokens, static fn( $t ) => ! self::att( $t ) ) );
		$said  = $urls ? array_column( PictureMatch::merge( $current, $urls, false, $id )['page'], null, 'url' ) : [];
		$final = [];
		foreach ( $tokens as $t ) {
			$p    = $said[ $t ] ?? [ 'kind' => 'new' ];
			$of   = (int) ( $p['of'] ?? 0 );
			$att  = self::att( $t ) ?: ( $p['kind'] === 'have' && empty( $p['doubt'] ) ? $of : 0 );
			$copy = ! $att && $p['kind'] === 'have' && empty( $p['doubt'] ); // the same picture as another address in the set
			if ( $copy || $p['kind'] === 'vetoed' ) {
				continue;
			}
			$final[ $att ? self::ATT . $att : $t ] = $att ? [ 'att' => $att, 'kind' => 'kept' ] : ( $p['kind'] === 'sharper' ? [ 'url' => $t, 'kind' => 'sharper', 'of' => $of ] : [ 'url' => $t, 'kind' => 'new' ] );
		}
		$better = array_flip( array_column( $final, 'of' ) );
		$final  = array_values( array_filter( $final, static fn( $x ) => ! isset( $better[ $x['att'] ?? 0 ] ) ) );
		$kept   = array_flip( array_column( $final, 'att' ) );
		$was    = array_map( static fn( $a ) => [ 'att' => (int) $a, 'kind' => isset( $kept[ $a ] ) ? 'kept' : ( isset( $better[ $a ] ) ? 'sharper' : 'dropped' ) ], array_values( $current ) );
		$n      = array_count_values( array_column( $was, 'kind' ) );
		$new    = array_count_values( array_column( $final, 'kind' ) );
		return [
			'final'    => $final,
			'current'  => $was,
			'page'     => array_values( $said ),
			'counts'   => array_merge( array_fill_keys( PictureMatch::KINDS, 0 ), [ 'new' => $new['new'] ?? 0, 'sharper' => $new['sharper'] ?? 0, 'kept' => $n['kept'] ?? 0, 'dropped' => $n['dropped'] ?? 0 ] ),
			'doubt'    => 0,
			'asked'    => 0,
			'featured' => 0,
			'changed'  => array_map( static fn( $x ) => $x['att'] ?? 0, $final ) !== array_map( 'intval', array_values( $current ) ),
		];
	}
}
