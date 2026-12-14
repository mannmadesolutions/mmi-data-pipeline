<?php
/**
 * System requirements kept on a page of their own, for some of a maker's products (owner 2026-12-13: Overloud keeps
 * TH-U's requirements on /products/th-u-v1/compatibility, and its 190 rig libraries "for TH-U" have none on their own
 * pages). A site lists such pages; each says which of the site's products it is for: those whose title has its words
 * ("TH-U"), plus products a person added, less those a person left out. A product it is for reads its requirements
 * from that page instead of its own page's requirements part (VendorMaps::requirements_html()); the rest are read as
 * before. Set from the Chrome extension on the page itself, or on the Makers screen.
 *
 * Stored with the site's map (wp_mmpt_vendor_maps.req_pages). A change is part of the map's stamp, so the site's
 * pages wait to be read again with it (SiteGaps::reread_start()).
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReqPages {

	const MAX      = 30;  // pages per site
	const WORDS    = 120; // characters of a page's words
	const PICKS    = 500; // products a page names by hand, each way
	const SAMPLE   = 8;   // products a preview names
	const LISTED   = 400; // products a page's list names
	const MEMO_S   = 30;  // a request's or runner's copy of a site's pages, before it looks again
	/** A part of a page's address that only says what the page is ("/th-u-v1/compatibility" → th-u-v1 names the product). */
	const NOT_A_NAME = '/^(?:(?:system[-_]?)?requirements?|compatib\w*|specs?|tech[-_]?specs?|specifications?|support|products?|downloads?|kb|help|faq|v?\d+(?:\.\d+)*)$/i';

	/** host → [ at, hash, url key → entry ] */
	private static array $memo = [];
	/** host → [ at, the site's pages ]: stamp() runs for every page a reader stamps */
	private static array $lists = [];

	/**
	 * The site's requirements pages, each { url, sel, words, add[], drop[], by, at }.
	 * @return array<int,array{url:string,sel:string,words:string,add:int[],drop:int[],by:string,at:string}>
	 */
	public static function all( string $host ): array {
		$host = VendorMaps::site_of( $host );
		$kept = self::$lists[ $host ] ?? null;
		if ( $kept && time() - $kept[0] < self::MEMO_S ) {
			return $kept[1];
		}
		$row = VendorMaps::get( $host );
		$out = [];
		foreach ( (array) ( $row['req_pages'] ?? [] ) as $e ) {
			if ( is_array( $e ) && (string) ( $e['url'] ?? '' ) !== '' ) {
				$out[] = self::shape( $e );
			}
		}
		self::$lists[ $host ] = [ time(), $out ];
		return $out;
	}

	/** The site's requirements page at this address, or null. */
	public static function find( string $url ): ?array {
		foreach ( self::all( $url ) as $e ) {
			if ( UrlFinder::same_url( $e['url'], $url ) ) {
				return $e;
			}
		}
		return null;
	}

	/**
	 * Add a requirements page, or change one (the same address): its words and the products named by hand.
	 * @param array{url:string,sel?:string,words?:string,add?:int[],drop?:int[]} $in
	 * @return array|\WP_Error the page as saved
	 */
	public static function save( string $host, array $in ) {
		$host = VendorMaps::site_of( $host );
		$row  = VendorMaps::get( $host );
		if ( ! $row ) {
			return new \WP_Error( 'mmpt_req_nomap', 'This site has no map yet: start its map first.' );
		}
		$url = esc_url_raw( trim( (string) ( $in['url'] ?? '' ) ), [ 'http', 'https' ] );
		if ( $url === '' || VendorMaps::site_of( $url ) !== $host ) {
			return new \WP_Error( 'mmpt_req_url', sprintf( 'Enter the full address of a page on %s.', $host ) );
		}
		$list = self::all( $host );
		$at   = null;
		foreach ( $list as $i => $e ) {
			if ( UrlFinder::same_url( $e['url'], $url ) ) {
				$at = $i;
			}
		}
		if ( $at === null && count( $list ) >= self::MAX ) {
			return new \WP_Error( 'mmpt_req_max', sprintf( 'A site keeps at most %d requirements pages.', self::MAX ) );
		}
		$was = $at === null ? self::shape( [ 'url' => $url ] ) : $list[ $at ];
		$u   = wp_get_current_user();
		$new = self::shape(
			[
				'url'   => $at === null ? $url : $was['url'],
				'sel'   => array_key_exists( 'sel', $in ) ? (string) $in['sel'] : $was['sel'],
				'words' => array_key_exists( 'words', $in ) ? (string) $in['words'] : $was['words'],
				'add'   => array_key_exists( 'add', $in ) ? (array) $in['add'] : $was['add'],
				'drop'  => array_key_exists( 'drop', $in ) ? (array) $in['drop'] : $was['drop'],
				'by'    => $u && $u->exists() ? (string) $u->display_name : '',
				'at'    => current_time( 'mysql', true ),
			]
		);
		if ( $new['sel'] !== 'body' && is_wp_error( VendorMaps::css_to_xpath( $new['sel'] ) ) ) {
			return new \WP_Error( 'mmpt_req_sel', 'That part of the page isn’t a selector the reader understands. Leave it as body to read the whole page.' );
		}
		if ( $at === null ) {
			$list[] = $new;
		} else {
			$list[ $at ] = $new;
		}
		self::put( $host, $list, $at === null ? 'vendor_maps.req_page_add' : 'vendor_maps.req_page_change', $new['url'] );
		return $new;
	}

	/** Stop reading requirements from this page. */
	public static function remove( string $url ): bool {
		$host = VendorMaps::site_of( $url );
		$list = self::all( $host );
		$left = array_values( array_filter( $list, static fn( $e ) => ! UrlFinder::same_url( $e['url'], $url ) ) );
		if ( count( $left ) === count( $list ) ) {
			return false;
		}
		self::put( $host, $left, 'vendor_maps.req_page_remove', $url );
		return true;
	}

	/** One product put on or left off a page's list by hand (the extension, on the product's own page). */
	public static function pick( string $url, int $id, bool $on ) {
		$e = self::find( $url );
		if ( ! $e ) {
			return new \WP_Error( 'mmpt_req_none', 'That requirements page isn’t the site’s any more.' );
		}
		$by_words = self::words_match( $e['words'], (string) get_the_title( $id ) );
		$add      = array_values( array_diff( $e['add'], [ $id ] ) );
		$drop     = array_values( array_diff( $e['drop'], [ $id ] ) );
		if ( $on && ! $by_words ) {
			$add[] = $id;
		}
		if ( ! $on && $by_words ) {
			$drop[] = $id;
		}
		return self::save( $url, [ 'url' => $e['url'], 'add' => $add, 'drop' => $drop ] );
	}

	private static function put( string $host, array $list, string $action, string $url ): void {
		VendorMaps::update( $host, [ 'req_pages' => wp_json_encode( array_values( $list ) ), 'map_at' => current_time( 'mysql', true ) ] );
		unset( self::$memo[ $host ], self::$lists[ $host ] );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', $action, [ 'object_type' => 'vendor_site', 'object_id' => $host, 'details' => [ 'page' => $url, 'pages' => count( $list ) ] ] );
		}
		VendorMaps::queue( 'refresh', $host ); // the site's numbers as the reader now reads; its pages wait for Read pages again
	}

	/** An entry as stored: what it may hold, bounded. */
	private static function shape( array $e ): array {
		$ids = static fn( $v ) => array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $v ) ) ) ), 0, self::PICKS );
		$sel = trim( sanitize_text_field( (string) ( $e['sel'] ?? '' ) ) );
		return [
			'url'   => esc_url_raw( (string) ( $e['url'] ?? '' ), [ 'http', 'https' ] ),
			'sel'   => $sel !== '' ? mb_substr( $sel, 0, 300 ) : 'body',
			'words' => mb_substr( trim( sanitize_text_field( (string) ( $e['words'] ?? '' ) ) ), 0, self::WORDS ),
			'add'   => $ids( $e['add'] ?? [] ),
			'drop'  => $ids( $e['drop'] ?? [] ),
			'by'    => (string) ( $e['by'] ?? '' ),
			'at'    => (string) ( $e['at'] ?? '' ),
		];
	}

	/* ── Which products a page is for ─────────────────────────────────── */

	/** Lower case, words only, padded: "Rig Library for TH-U" → " rig library for th u ". */
	private static function norm( string $s ): string {
		$s = mb_strtolower( html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return ' ' . trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) ) . ' ';
	}

	/** Does a title have any of the words, each a phrase on word boundaries ("TH-U, TH-U Premium")? None: no title does. */
	public static function words_match( string $words, string $title ): bool {
		$t = self::norm( $title );
		foreach ( explode( ',', $words ) as $w ) {
			$w = self::norm( $w );
			if ( trim( $w ) !== '' && str_contains( $t, $w ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The ids of the site's products a page is for, each with why: words (its title), added (by hand).
	 * @param array $products VendorMaps::site_products()
	 * @return array<int,string> id → 'words' | 'added'
	 */
	public static function matches( array $e, array $products ): array {
		$drop = array_flip( $e['drop'] );
		$add  = array_flip( $e['add'] );
		$out  = [];
		foreach ( $products as $p ) {
			$id = (int) $p['id'];
			if ( isset( $drop[ $id ] ) ) {
				continue;
			}
			if ( isset( $add[ $id ] ) ) {
				$out[ $id ] = 'added';
			} elseif ( self::words_match( $e['words'], (string) $p['title'] ) ) {
				$out[ $id ] = 'words';
			}
		}
		return $out;
	}

	/**
	 * The words a page's address suggests: the name in it ("/products/th-u-v1/compatibility" → "th u"), without the
	 * parts that say what the page is or a version.
	 */
	public static function suggest( string $url ): string {
		$segs = array_values( array_filter( explode( '/', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
		foreach ( array_reverse( $segs ) as $s ) {
			$s = (string) preg_replace( '/\.(?:html?|php|aspx?)$/i', '', rawurldecode( $s ) );
			if ( preg_match( self::NOT_A_NAME, $s ) ) {
				continue;
			}
			$words = array_filter( preg_split( '/[-_\s]+/', $s ), static fn( $w ) => $w !== '' && ! preg_match( '/^v?\d+(?:\.\d+)*$/i', $w ) && ! preg_match( self::NOT_A_NAME, $w ) );
			if ( $words ) {
				$short = mb_strlen( implode( '', $words ) );
				return $short <= 3 || ( count( $words ) > 1 && $short <= 4 ) ? mb_strtoupper( implode( '-', $words ) ) : implode( ' ', $words ); // an initialism reads as one ("th-u" → TH-U); a name stays as written
			}
		}
		return '';
	}

	/**
	 * The requirements page a product page reads from: the first of the site's pages that is for a product with this
	 * address. Kept per request (and refreshed every MEMO_S in a long run, and whenever stamp() sees a change).
	 */
	public static function for_url( string $url ): ?array {
		$host = VendorMaps::site_of( $url );
		$m    = self::memo( $host );
		return $m['by'][ self::url_key( $url ) ] ?? null;
	}

	/** The page a product reads its requirements from, and why (words, added), or null. */
	public static function for_product( int $id, string $host ): ?array {
		$list = self::all( $host );
		$one  = $list ? ( self::products( $host )[ $id ] ?? null ) : null;
		foreach ( $one ? $list : [] as $e ) {
			$how = self::matches( $e, [ $one ] );
			if ( $how ) {
				return $e + [ 'how' => (string) $how[ $id ] ];
			}
		}
		return null;
	}

	/** What the site's requirements pages make the reader do, for the map's stamp ('' with none). */
	public static function stamp( string $host ): string {
		$host = VendorMaps::site_of( $host );
		$list = self::all( $host );
		if ( ! $list ) {
			return '';
		}
		$hash = md5( (string) wp_json_encode( array_map( static fn( $e ) => [ $e['url'], $e['sel'], $e['words'], $e['add'], $e['drop'] ], $list ) ) );
		if ( ( self::$memo[ $host ]['hash'] ?? '' ) !== $hash ) {
			unset( self::$memo[ $host ] ); // a pass reads with the pages its stamp says
		}
		return substr( $hash, 0, 8 );
	}

	private static function memo( string $host ): array {
		$m = self::$memo[ $host ] ?? null;
		if ( $m && time() - $m['at'] < self::MEMO_S ) {
			return $m;
		}
		$list = self::all( $host );
		$by   = [];
		if ( $list ) {
			$products = self::products( $host );
			foreach ( $list as $e ) {
				foreach ( self::matches( $e, $products ) as $id => $how ) {
					$by[ self::url_key( (string) $products[ $id ]['url'] ) ] ??= $e; // the first page that is for it
				}
			}
		}
		$hash = $list ? md5( (string) wp_json_encode( array_map( static fn( $e ) => [ $e['url'], $e['sel'], $e['words'], $e['add'], $e['drop'] ], $list ) ) ) : '';
		return self::$memo[ $host ] = [ 'at' => time(), 'hash' => $hash, 'by' => $by ];
	}

	/** The site's products (VendorMaps::site_products()), by id. @return array<int,array> */
	public static function products( string $host ): array {
		return array_column( VendorMaps::site_products( VendorMaps::site_of( $host ) ), null, 'id' );
	}

	/** An address as same_url() compares it. */
	private static function url_key( string $url ): string {
		$p = wp_parse_url( UrlFinder::clean_url( $url ) );
		return preg_replace( '/^www\./', '', strtolower( (string) ( $p['host'] ?? '' ) ) ) . rtrim( (string) ( $p['path'] ?? '' ), '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	/* ── For the screens ───────────────────────────────────────────────── */

	/**
	 * The site's requirements pages for the Makers screen and the panel: each with what is read there, whether it is
	 * stored, and the products it is for (named up to LISTED) and those left out.
	 */
	public static function view( string $host ): array {
		$host     = VendorMaps::site_of( $host );
		$products = self::products( $host );
		$out      = [];
		foreach ( self::all( $host ) as $e ) {
			$out[] = self::describe( $e, $products );
		}
		return $out;
	}

	/** One page as the screens show it. @param array<int,array> $products self::products() */
	public static function describe( array $e, array $products ): array {
		$hits = self::matches( $e, $products );
		$read = VendorMaps::source_reading( $e['url'], $e['sel'] );
		$name = static fn( int $id ) => [ 'id' => $id, 'title' => (string) ( $products[ $id ]['title'] ?? get_the_title( $id ) ) ];
		return $e + [
			'stored'   => (bool) $read['stored'],
			'summary'  => ! empty( $read['req'] ) ? VendorMaps::req_summary( (array) $read['req'] ) : '',
			'found'    => (bool) $read['found'],
			'n'        => count( $hits ),
			'by_words' => count( array_filter( $hits, static fn( $h ) => $h === 'words' ) ),
			'products' => array_map( static fn( $id ) => $name( (int) $id ) + [ 'how' => $hits[ $id ] ], array_slice( array_keys( $hits ), 0, self::LISTED ) ),
			'left'     => array_map( $name, array_values( array_filter( $e['drop'], static fn( $id ) => isset( $products[ $id ] ) ) ) ),
		];
	}

	/**
	 * What words would make a page for, before it is saved: how many of the site's products, some of their titles; or,
	 * with $q, the site's products whose title has $q (to add one by hand).
	 */
	public static function preview( string $host, string $words, string $q = '' ): array {
		$products = self::products( $host );
		$hits     = [];
		foreach ( $products as $p ) {
			if ( $q !== '' ? str_contains( self::norm( (string) $p['title'] ), self::norm( $q ) ) || (string) $p['id'] === trim( $q, '# ' ) : self::words_match( $words, (string) $p['title'] ) ) {
				$hits[] = [ 'id' => (int) $p['id'], 'title' => (string) $p['title'] ];
			}
		}
		return [ 'n' => count( $hits ), 'of' => count( $products ), 'sample' => array_slice( $hits, 0, $q !== '' ? 20 : self::SAMPLE ) ];
	}

	/* ── The Makers screen's routes ────────────────────────────────────── */

	/** GET/POST maps/<host>/req-pages, POST maps/<host>/req-pages/remove, GET maps/<host>/req-pages/preview. */
	public static function routes( callable $admin, array $host ): void {
		register_rest_route(
			Module::NS,
			'/maps/(?P<host>[a-z0-9.-]+)/req-pages',
			[
				[
					'methods'             => 'GET',
					'permission_callback' => $admin,
					'args'                => $host,
					'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( [ 'pages' => self::view( (string) $r['host'] ) ] ),
				],
				[
					'methods'             => 'POST',
					'permission_callback' => $admin,
					'args'                => $host,
					'callback'            => static function ( \WP_REST_Request $r ) {
						$url  = esc_url_raw( trim( (string) $r->get_param( 'url' ) ), [ 'http', 'https' ] );
						$site = VendorMaps::site_of( (string) $r['host'] );
						if ( $url === '' || VendorMaps::site_of( $url ) !== $site ) { // nothing is fetched from another site
							return new \WP_REST_Response( [ 'message' => sprintf( 'Enter the full address of a page on %s.', $site ) ], 400 );
						}
						if ( ! self::find( $url ) ) { // a new page: it must be readable now (stored, or fetched once)
							$ok = VendorMaps::kept_page_ok( $url );
							if ( is_wp_error( $ok ) ) {
								return new \WP_REST_Response( [ 'message' => $ok->get_error_message() ], 400 );
							}
						}
						$in = [ 'url' => $url ];
						foreach ( [ 'sel', 'words', 'add', 'drop' ] as $k ) {
							if ( $r->has_param( $k ) ) {
								$in[ $k ] = $r->get_param( $k );
							}
						}
						if ( ! isset( $in['words'] ) && ! self::find( $url ) ) {
							$in['words'] = self::suggest( $url );
						}
						$res = self::save( (string) $r['host'], $in );
						return is_wp_error( $res ) ? new \WP_REST_Response( [ 'message' => $res->get_error_message() ], 400 ) : rest_ensure_response( [ 'pages' => self::view( (string) $r['host'] ) ] );
					},
				],
			]
		);
		register_rest_route(
			Module::NS,
			'/maps/(?P<host>[a-z0-9.-]+)/req-pages/remove',
			[
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'args'                => $host,
				'callback'            => static function ( \WP_REST_Request $r ) {
					self::remove( (string) $r->get_param( 'url' ) );
					return rest_ensure_response( [ 'pages' => self::view( (string) $r['host'] ) ] );
				},
			]
		);
		register_rest_route(
			Module::NS,
			'/maps/(?P<host>[a-z0-9.-]+)/req-pages/preview',
			[
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'args'                => $host,
				'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( self::preview( (string) $r['host'], (string) $r->get_param( 'words' ), (string) $r->get_param( 'q' ) ) ),
			]
		);
	}
}
