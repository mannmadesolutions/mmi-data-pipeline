<?php
/**
 * A maker's site's products and the pages they are linked to, managed together from any page of the site in the Chrome
 * extension (owner 2026-12-25: on a vendor's base URL "offer to the user a UI to assign and manage products from the base
 * URL to the vendor URLs which should be scanned at that point"). It is the Workbench's Find their pages (Makers → Pages)
 * where the person already is, with the products that have a page too.
 *
 * The site's pages come from its own product list (BrandSites::site_pages(), read in steps) and from the links on the page
 * the person has open, which a site with no list the server can read still gives. Reads only: ExtBridge::assign() saves,
 * and PageRead says how the reads that follow are getting on.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PageAssign {

	const MAX_PRODUCTS = 1000; // products of the site's brands listed
	const MAX_LINKS    = 500;  // links taken from the open page
	const MAX_AT_ONCE  = 50;   // products matched, saved or followed in one request (panel.js's ASSIGN.page)
	const PAGE_FILE    = '/^(html?|php|aspx?|\d+)$/i'; // the endings a page's address may have ("/ivory-2.5" too); a file's is no page
	const STEP_S       = 4.0;  // seconds one request reads the site's list for: short, so the sheet has news every few seconds
	const SURE         = 70;   // a match ticked for the person (the Workbench's SURE, brandsApi.ts)

	/**
	 * Everything the sheet lists, or how far the site's list has been read.
	 * @param int[] $terms the site's brands @param string[] $links the open page's links
	 */
	public static function listing( string $host, array $terms, array $links ): array {
		[ $pages, $source ] = self::pages( $host, $links );
		if ( $pages === null ) {
			return [ 'pending' => true, 'reading' => VendorCatalog::reading( $host ) ];
		}
		$rows = self::rows( $terms );
		return [
			'host'     => $host,
			'rows'     => array_slice( $rows, 0, self::MAX_PRODUCTS ),
			'more'     => count( $rows ) > self::MAX_PRODUCTS,
			'pages'    => array_map( static fn( $p ) => [ 'url' => $p['url'], 'name' => $p['name'] ], $pages ),
			'layouts'  => (object) self::layouts( $host ),
			'source'   => $source, // the kind of list it came from; page: the open page's links only
			'blocked'  => VendorCatalog::blocked( $host ),
			'sites'    => self::sites( $host, $terms ), // a page on any other is kept as the product's page elsewhere (BackupSource)
			'searches' => PictureSources::searches(),
		];
	}

	/** The hosts the brands' pages may be on (ExtBridge::brand_terms()' rule). @param int[] $terms @return string[] */
	private static function sites( string $host, array $terms ): array {
		$roles = BrandSites::roles();
		$out   = [ $host ];
		foreach ( $terms as $t ) {
			$mine = $roles[ $t ] ?? [];
			$web  = BrandSites::website_host( $t );
			$out  = array_merge( $out, array_keys( array_filter( $mine, static fn( $role ) => $role !== 'notbrand' ) ), $web !== '' && ( $mine[ $web ] ?? '' ) !== 'notbrand' ? [ $web ] : [] );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The page that names each of these products best: the finder's open proposal when it scores higher, never one a person
	 * turned down for it. @param int[] $ids products of $terms @return array<int,array{url:string,name:string,score:int,sure:bool}>
	 */
	public static function matches( string $host, array $terms, array $links, array $ids ): array {
		global $wpdb;
		[ $pages ] = self::pages( $host, $links );
		if ( ! $ids ) {
			return [];
		}
		// audit-ok: $ids are the caller's intval()ed product ids
		$told  = array_column( (array) $wpdb->get_results( 'SELECT product_id, url, status, score FROM ' . UrlFinder::table() . ' WHERE product_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', ARRAY_A ), null, 'product_id' ); // phpcs:ignore WordPress.DB.PreparedSQL -- ints only
		$names = [];
		foreach ( $terms as $t ) {
			$names[ $t ] = html_entity_decode( (string) get_term_field( 'name', $t, 'product_brand' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$by = []; // brand => product => title: a match leaves the brand's own name out
		foreach ( $ids as $id ) {
			$mine                      = array_intersect( self::brands_of( $id ), $terms );
			$by[ (int) reset( $mine ) ][ $id ] = html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$out = [];
		foreach ( $by as $term => $titles ) {
			foreach ( BrandSites::match_products( $host, (array) $pages, $titles, $names[ $term ] ?? '' )['matches'] as $id => $m ) {
				$t = $told[ $id ] ?? null;
				if ( $m && $t && $t['status'] === 'rejected' && UrlFinder::same_url( (string) $t['url'], $m['url'] ) ) {
					$m = null;
				}
				if ( $t && $t['status'] === 'candidate' && VendorMaps::host( (string) $t['url'] ) === $host && (int) $t['score'] > (int) ( $m['score'] ?? 0 ) ) {
					$m = [ 'url' => (string) $t['url'], 'name' => '', 'score' => (int) $t['score'] ];
				}
				if ( $m ) {
					$out[ $id ] = [ 'url' => $m['url'], 'name' => $m['name'], 'score' => (int) $m['score'], 'sure' => (int) $m['score'] >= self::SURE ];
				}
			}
		}
		return $out;
	}

	/** Brand ids of a product (its terms are primed by the caller). @return int[] */
	public static function brands_of( int $id ): array {
		$terms = get_the_terms( $id, 'product_brand' );
		return is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : [];
	}

	/** Of these products, those of the site's brands, with their posts, meta and brands loaded in one query each. @return int[] */
	public static function of_brands( array $ids, array $terms ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, self::MAX_AT_ONCE );
		_prime_post_caches( $ids, true, true );
		return array_values( array_filter( $ids, static fn( $id ) => get_post_type( $id ) === 'product' && array_intersect( self::brands_of( $id ), $terms ) ) );
	}

	/** An address as the same page is compared: no scheme, www., query, anchor or closing slash (assign.js keyOf()). */
	private static function key( string $u ): string {
		return (string) preg_replace( '#^https?://(www\.)?#i', '', rtrim( strtolower( (string) strtok( $u, '?#' ) ), '/' ) );
	}

	/** The layout each read page was grouped in, by key(): those of two pages and more, as the site's home view names them. @return array<string,string> */
	private static function layouts( string $host ): array {
		$out = [];
		foreach ( MapTypes::layout_pages( $host ) as $i => $l ) {
			if ( count( $l['urls'] ) >= 2 ) {
				$out += array_fill_keys( array_map( [ __CLASS__, 'key' ], $l['urls'] ), LayoutMaps::letter( $i ) );
			}
		}
		return $out;
	}

	/**
	 * The site's product pages: its own list, then the open page's links it doesn't have.
	 * @return array{0:array<int,array{url:string,name:string}>|null,1:string} null: the list is still being read
	 */
	private static function pages( string $host, array $links ): array {
		[ $items, $source ] = BrandSites::site_pages( $host, self::STEP_S );
		if ( $items === null ) {
			return [ null, $source ];
		}
		$have = array_flip( array_map( static fn( $i ) => self::key( (string) $i['url'] ), $items ) );
		$add  = [];
		foreach ( array_slice( $links, 0, self::MAX_LINKS ) as $u ) {
			$u    = (string) strtok( esc_url_raw( (string) $u, [ 'http', 'https' ] ), '?#' );
			$file = pathinfo( (string) wp_parse_url( $u, PHP_URL_PATH ), PATHINFO_EXTENSION );
			$item = $u !== '' && ( $file === '' || preg_match( self::PAGE_FILE, $file ) ) ? VendorCatalog::item_from_url( $u, $host ) : null;
			if ( $item && ! isset( $have[ self::key( $u ) ] ) ) {
				$have[ self::key( $u ) ] = true;
				$add[]                   = $item;
			}
		}
		if ( $items || ! $add ) {
			return [ array_merge( $items, $add ), $source ];
		}
		return [ self::product_folder( $host, $add ), 'page' ];
	}

	/**
	 * With no list, a page's links are its whole menu. When our products' pages on the site share a folder (/products/), only
	 * the links in it are product pages. @param array<int,array{url:string,name:string}> $items
	 */
	private static function product_folder( string $host, array $items ): array {
		$dirs = array_count_values( array_map( static fn( $p ) => '/' . strtok( ltrim( (string) wp_parse_url( (string) $p['url'], PHP_URL_PATH ), '/' ), '/' ) . '/', VendorMaps::site_products( $host ) ) );
		arsort( $dirs );
		$dir = (string) array_key_first( $dirs );
		$in  = $dir !== '' ? array_values( array_filter( $items, static fn( $i ) => str_starts_with( (string) wp_parse_url( $i['url'], PHP_URL_PATH ), $dir ) ) ) : [];
		return $in ?: $items;
	}

	/**
	 * How the brands' products stand, counted as the sheet lists them. @param int[] $terms
	 * @return array{linked:int,gone:int,open:int,none:int,elsewhere:int} open: no page and no decision; elsewhere: of `none`, those with a page on another site
	 */
	public static function standing( array $terms ): array {
		$n = [ 'linked' => 0, 'gone' => 0, 'open' => 0, 'none' => 0, 'elsewhere' => 0 ];
		foreach ( self::products( $terms ) as $x ) {
			++$n[ $x['gone'] ? 'gone' : ( $x['url'] !== '' ? 'linked' : ( $x['none'] ? 'none' : 'open' ) ) ];
			$n['elsewhere'] += $x['none'] && $x['other'] !== '' ? 1 : 0;
		}
		return $n;
	}

	/** Of these products, those whose stored page the site answers 404 or 410 for. @param int[] $ids @return array<int,true> */
	public static function gone( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return [];
		}
		$in = implode( ',', $ids );
		// audit-ok: $in is intval()ed ids; the page table is joined on its url_hash key
		return array_fill_keys( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT u.post_id FROM {$wpdb->postmeta} u JOIN " . PageStore::table() . " pg ON pg.url_hash = MD5( u.meta_value ) WHERE u.meta_key = 'vendor_product_url' AND u.post_id IN ({$in}) AND pg.status IN (%s, %s)", ...VendorMaps::GONE ) ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL -- table names and ints only
	}

	/** products() with what the sheet's rows show beside them. @param int[] $terms @return array<int,array> */
	private static function rows( array $terms ): array {
		$rows  = self::products( $terms );
		$stock = Store::stock_statuses( array_column( $rows, 'id' ) );
		return array_map( static fn( $x ) => $x + [ 'stock' => isset( $stock[ $x['id'] ] ) ? Store::stock_said( [ $stock[ $x['id'] ] ] ) : null ], $rows );
	}

	/**
	 * The brands' products by title, one more than MAX_PRODUCTS so the sheet can say there are more.
	 * @param int[] $terms @return array<int,array{id:int,title:string,url:string,ok:bool,gone:bool,none:bool,live:bool,other:string}> gone: the site no longer has its page
	 */
	private static function products( array $terms ): array {
		global $wpdb;
		$terms = array_values( array_filter( array_map( 'intval', $terms ) ) );
		if ( ! $terms ) {
			return [];
		}
		$rows = (array) $wpdb->get_results( // audit-ok: one indexed query (term_relationships, postmeta by post), capped at MAX_PRODUCTS
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, MAX( u.meta_value ) url, MAX( v.meta_value ) ok, MAX( o.meta_value ) other FROM {$wpdb->posts} p
				JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand'
				LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = 'vendor_product_url'
				LEFT JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = 'vendor_product_url_verified'
				LEFT JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = '" . BackupSource::PAGE_META . "'
				WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private')
				AND tt.term_id IN (" . implode( ',', array_fill( 0, count( $terms ), '%d' ) ) . ')
				GROUP BY p.ID ORDER BY p.post_title LIMIT %d',
				array_merge( $terms, [ self::MAX_PRODUCTS + 1 ] )
			),
			ARRAY_A
		);
		$none  = UrlFinder::no_page_ids();
		$gone  = self::gone( array_column( $rows, 'ID' ) );
		return array_map(
			static function ( $r ) use ( $none, $gone ) {
				$id  = (int) $r['ID'];
				$url = str_starts_with( (string) $r['url'], 'http' ) ? (string) $r['url'] : '';
				return [
					'id'    => $id,
					'title' => html_entity_decode( (string) $r['post_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'url'   => $url,
					'ok'    => $url !== '' && UrlFinder::is_verified( $r['ok'] ),
					'gone'  => $url !== '' && isset( $gone[ $id ] ),
					'none'  => $url === '' && isset( $none[ $id ] ),
					'live'  => $r['post_status'] === 'publish',
					'other' => (string) $r['other'], // its page elsewhere
				];
			},
			$rows
		);
	}

	/** The product's page as the sheet lists it ('' when it has none). */
	public static function page_of( int $id ): string {
		$url = (string) get_post_meta( $id, 'vendor_product_url', true );
		return str_starts_with( $url, 'http' ) ? $url : '';
	}
}
