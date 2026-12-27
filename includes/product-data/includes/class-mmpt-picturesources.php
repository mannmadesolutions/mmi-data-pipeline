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
 * Owner 2026-12-18 (Dorico's pictures are on its Features page, and the panel forgot it once they were picked): the page a
 * person last picked a product's pictures on, when it isn't the product's own (PAGE_META), is remembered. It is offered
 * first among the links, and a layout counts that product as having its pictures (decided()). A layout's Pictures and
 * System requirements parts offer the pages under one of its pages that may hold them (near()), each opening in a new tab
 * so the layout's own tab stays as it was.
 *
 * Owner 2026-12-19 ("this should apply to all meta, and other resellers should be available from which to choose"): the links
 * sit under each part a page elsewhere may give (FOR), and the shops are a list to choose one from (each link says shop: true,
 * and the panel draws them as one chooser). A shop's page gives pictures, videos and system requirements (BackupSource);
 * under Description its links are for reading only, since a shop's text is never taken (owner, the same day).
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PictureSources {

	/**
	 * Shops to look a product up in: name => search address, %s the words. Two have no search address a link can open (their
	 * search is a form post or ignores its words), so a search engine looks on their site instead. A store changes them with
	 * the filter mmpt_picture_shops.
	 */
	const SHOPS     = [
		'B&H'               => 'https://www.bhphotovideo.com/c/search?q=%s',
		'Sweetwater'        => 'https://www.sweetwater.com/store/search?s=%s',
		'Thomann'           => 'https://www.thomannmusic.com/search_dir.html?sw=%s',
		'Guitar Center'     => 'https://www.guitarcenter.com/search?Ntt=%s',
		'Musician’s Friend' => 'https://www.musiciansfriend.com/search?Ntt=%s',
		'Amazon'            => 'https://www.amazon.com/s?k=%s',
		'Vintage King'      => 'https://vintageking.com/search?q=%s',
		'Perfect Circuit'   => 'https://www.perfectcircuit.com/catalogsearch/result?q=%s',
		'Plugin Boutique'   => 'https://www.pluginboutique.com/search?q=%s',
		'JRRshop'           => 'https://www.jrrshop.com/catalogsearch/result/?q=%s',
		'Best Service'      => 'https://www.google.com/search?q=site%3Abestservice.com+%s', // site-rules-ok: a shop in the default list, not one store's brand rule
		'KVR Marketplace'   => 'https://www.google.com/search?q=site%3Akvraudio.com%2Fmarketplace+%s',
	];
	/** Searches that aren't one shop's: the whole web, and where most makers keep their demos. */
	const WEB        = 'https://www.google.com/search?q=%s';
	const SOUNDCLOUD = 'https://soundcloud.com/search?q=%s';
	/** The parts a page elsewhere may give, as the panel's rows name them => what the links open the page for. */
	const FOR       = [ 'Description' => 'description', 'Pictures' => 'pictures', 'Videos' => 'videos', 'System requirements' => 'requirements', 'Audio demos' => 'audio' ];
	/** The words before a part's links. */
	const LEADS     = [
		'description'  => 'Read about it elsewhere:',
		'pictures'     => 'Look for pictures elsewhere:',
		'videos'       => 'Look for videos elsewhere:',
		'requirements' => 'Look for its system requirements elsewhere:',
		'audio'        => 'Look for audio demos elsewhere:',
	];
	const PAGES_MAX = 4;   // the maker's pages offered for one product
	const LINKS_MAX = 60;  // pages under one page kept, before either kind is chosen from them
	const UNDER_MAX = 8;   // products (or ways-to-buy groups) offered on a page that sits under theirs
	const LABEL_MAX = 40;  // characters of a link's words
	/** Pages under a product's that show what it looks like, offered first. */
	const FIRST     = '/feature|galler|screenshot|image|media|overview|tour|whats-?new|new-/i';
	/** Pages under a product's that may hold its system requirements (ReqPages reads them once a person names it so). */
	const REQ       = '/(?:^|[\/_-])(?:(?:system[-_]?)?requirements?|compatib[a-z]*|specs?|tech[-_]?specs?|specifications?)(?:[\/_.-]|$)/i';
	/**
	 * A page beside a product's that is one of its sections, named by the product page's own last folder and the section
	 * ("/cos-v2-videos" beside "/cos-v2", owner 2026-12-22: ayaicinc.com, a Wix site, keeps each product's videos there): it
	 * counts as under the product's page.
	 */
	const SIBLING   = '/^(.+?)-((?:system-?)?requirements|tech-?specs|specs|specifications|features|overview|videos?|tutorials?|images|gallery|screenshots|media|whats-?new)$/i';
	/** Pages under a product's that show its videos: offered first for Videos, never for Pictures (their pictures are videos' posters). */
	const VIDEO_PAGE = '/videos?|tutorials?|watch/i';
	/** Pages under a product's that may play it: "/pantheus/examples", "/audio-demos". */
	const AUDIO_PAGE = '/audio|sound-?(?:demo|example|sample|clip)|listen|(?:demos|examples)(?:[\/_.-]|$)/i';
	/** Where a person last picked a product's pictures, when it isn't its own page: { url, at, by }. */
	const PAGE_META = '_mmpt_picture_page';
	/** Pages under a product's that have no pictures of it. */
	const NEVER     = '/(?:^|[\/_-])(?:trial|demo|buy|shop|cart|checkout|order|download|downloads|install|support|help|faqs?|login|account|manual|docs?|documentation|forum|legal|terms|license|eula|reviews?|testimonials?|press|news|blog|pricing|prices?|compar[a-z]*|compatib[a-z]*|requirements?|specs?|specifications?|release-?notes|changelog|registration|audio-?demos?|getting-?started|tutorials?|free)(?:[\/_.-]|$)/i';

	/**
	 * The links for product $id's part $for (a FOR value), the maker's pages first, then the shops (shop: true); each opens its
	 * page in a new tab with the product in hand. $name: the words a shop is searched for, when its title says more than that.
	 * @return array<int,array{label:string,help:string,action:array,shop?:bool}>
	 */
	public static function of( int $id, string $name = '', string $for = 'pictures' ): array {
		$for   = in_array( $for, self::FOR, true ) ? $for : 'pictures';
		$title = html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$go    = static fn( string $url ) => [ 'kind' => 'hand', 'op' => 'start', 'url' => $url, 'product' => $id, 'title' => $title, 'for' => $for ];
		$out   = [];
		$kept  = $for === 'pictures' ? self::kept( $id ) : null;
		if ( $kept ) {
			$out[] = [ 'label' => 'Where you picked them', 'help' => sprintf( 'You picked its pictures on %s (%s). Opens it again in a new tab, ready to pick more there.', $kept['url'], mysql2date( 'M j, Y', $kept['at'] ) ), 'action' => $go( $kept['url'] ) ];
		}
		$else = BackupSource::page( $id );
		if ( $else !== '' && ( ! $kept || $kept['url'] !== $else ) ) {
			$out[] = [ 'label' => 'Its page on ' . BrandSites::host( $else ), 'help' => 'The page kept for it on another site. Opens it in a new tab, with this product in hand.', 'action' => $go( $else ) ];
		}
		$page = [
			'description'  => 'Opens this page of the maker’s site in a new tab, to read what it says of this product.',
			'pictures'     => 'Opens this page of the maker’s site in a new tab, ready to pick this product’s pictures there.',
			'videos'       => 'Opens this page of the maker’s site in a new tab, ready to pick this product’s videos there.',
			'requirements' => 'Opens this page of the maker’s site in a new tab. If it holds this product’s system requirements, its panel offers to read them from there.',
			'audio'        => 'Opens this page of the maker’s site in a new tab, ready to pick this product’s audio demos there.',
		][ $for ];
		$own  = (string) get_post_meta( $id, 'vendor_product_url', true );
		$pick = $for === 'requirements' && self::is_whole_site( $own ); // no page of its own to read them from: they are picked where they are
		foreach ( self::pages( $own, $for === 'description' ? 'pictures' : $for ) as $p ) {
			if ( ! $kept || self::path( $p['url'] ) !== self::path( $kept['url'] ) ) {
				$out[] = $pick
					? [ 'label' => $p['label'], 'help' => 'Opens this page of the maker’s site here, ready to pick this product’s system requirements on it.', 'action' => [ 'kind' => 'gopick', 'url' => $p['url'], 'part' => 'requirements', 'scope' => 'site' ] ]
					: [ 'label' => $p['label'], 'help' => $page, 'action' => $go( $p['url'] ) ];
			}
		}
		$words = $name !== '' ? $name : trim( (string) preg_replace( '/\s*\([^()]*\)\s*$/', '', $title ) );
		$then  = [
			'description'  => 'Open the product there to read about it. Nothing is taken from a shop’s text: write the product’s own.',
			'pictures'     => 'Open the product there, then pick its pictures. Take only the maker’s own pictures.',
			'videos'       => 'Open the product there, then pick its videos. Take only the maker’s own videos.',
			'requirements' => 'Open the product there, then select its system requirements on the page and take them. They fill what the product lacks.',
			'audio'        => 'Open the product there, then pick the SoundCloud demos it plays. Take only the maker’s own.',
		][ $for ];
		if ( $for === 'audio' && $words !== '' ) { // where most makers keep their demos, and what the shops' players play
			$out[] = [ 'label' => 'SoundCloud', 'help' => sprintf( 'Searches SoundCloud for “%s” in a new tab, ready to pick this product’s demos there. Take only the maker’s own.', $words ), 'action' => $go( str_replace( '%s', rawurlencode( $words ), self::SOUNDCLOUD ) ) ];
		}
		foreach ( $words !== '' ? self::shops( $id ) : [] as $shop => $search ) {
			$url   = str_replace( '%s', rawurlencode( $words ), $search );
			$out[] = [ 'label' => (string) $shop, 'help' => sprintf( 'Searches %s for “%s” in a new tab. %s', $shop, $words, $then ), 'action' => $go( $url ), 'shop' => true ];
		}
		return $out;
	}

	/** The shops this store looks products up in, name => search address. $id: the product, 0 when it is for any. @return array<string,string> */
	private static function shops( int $id = 0 ): array {
		return array_filter( (array) apply_filters( 'mmpt_picture_shops', self::SHOPS, $id ), static fn( $search ) => is_string( $search ) && preg_match( '#^https://[^/]+/.*%s#i', $search ) );
	}

	/**
	 * Where a product its maker has no page for can be looked up (owner 2026-12-26, airmusictech.com's older expansions), %s
	 * the words: the web, SoundCloud, then the shops. The Products and pages sheet opens them with the product in hand.
	 * @return array<int,array{label:string,search:string,shop:bool}>
	 */
	public static function searches(): array {
		$out = [ [ 'label' => 'Google', 'search' => self::WEB, 'shop' => false ], [ 'label' => 'SoundCloud', 'search' => self::SOUNDCLOUD, 'shop' => false ] ];
		foreach ( self::shops() as $shop => $search ) {
			$out[] = [ 'label' => (string) $shop, 'search' => $search, 'shop' => true ];
		}
		return $out;
	}

	/** Is this page one of those searches' results: a list to open a page from, never a product's page itself? */
	public static function is_search( string $url ): bool {
		$at = static fn( string $u ) => BrandSites::host( $u ) . self::path( $u );
		return in_array( $at( $url ), array_map( $at, array_column( self::searches(), 'search' ) ), true );
	}

	/** The words before part $for's links. */
	public static function lead( string $for ): string {
		return self::LEADS[ $for ] ?? self::LEADS['pictures'];
	}

	/**
	 * A layout's part ($for: pictures or requirements) on a page of the layout: links to the pages under $page that may hold
	 * it. Each opens in a new tab, where the panel offers the products under it (pictures) or to read requirements from it.
	 * @return array<int,array{label:string,help:string,action:array}>
	 */
	public static function near( string $page, string $for ): array {
		$help = $for === 'requirements' ? 'Opens this page in a new tab. If it holds some products’ system requirements, its panel offers to read them from there.' : 'Opens this page in a new tab. Its panel lists the products under it, each ready to pick its pictures there.';
		return array_map( static fn( $p ) => [ 'label' => $p['label'], 'help' => $help, 'action' => [ 'kind' => 'hand', 'op' => 'visit', 'url' => $p['url'], 'product' => 0, 'title' => '' ] ], self::pages( $page, $for ) );
	}

	/** Remembers $url, a page of the maker's site that isn't product $id's own, as where a person picked its pictures. */
	public static function remember( int $id, string $url ): void {
		$u = wp_get_current_user();
		update_post_meta( $id, self::PAGE_META, [ 'url' => esc_url_raw( $url, [ 'http', 'https' ] ), 'at' => current_time( 'mysql', true ), 'by' => $u && $u->exists() ? (string) $u->display_name : '' ] );
	}

	/** Where a person last picked product $id's pictures, when it wasn't its own page. @return array{url:string,at:string,by:string}|null */
	public static function kept( int $id ): ?array {
		$m = get_post_meta( $id, self::PAGE_META, true );
		return is_array( $m ) && str_starts_with( (string) ( $m['url'] ?? '' ), 'http' ) ? [ 'url' => (string) $m['url'], 'at' => (string) ( $m['at'] ?? '' ), 'by' => (string) ( $m['by'] ?? '' ) ] : null;
	}

	/** Of products $ids, those whose pictures a person picked on another page of the maker's site, in one query. @return array<int,true> */
	public static function decided( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return [];
		}
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$got = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ($in)", self::PAGE_META, ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is %d placeholders only
		return array_fill_keys( array_map( 'intval', $got ), true );
	}

	/**
	 * The maker's pages under $page that its stored copy links to, kept to those that may hold $for: pictures (the likeliest
	 * first, never a page that has none), videos (its video pages first, then those of pictures), requirements or audio.
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function pages( string $page, string $for ): array {
		$all = self::links_under( $page );
		if ( $for === 'requirements' ) {
			return array_slice( array_values( array_filter( $all, static fn( $rest ) => (bool) preg_match( self::REQ, $rest ), ARRAY_FILTER_USE_KEY ) ), 0, self::PAGES_MAX );
		}
		if ( $for === 'audio' ) {
			return array_slice( array_values( array_filter( $all, static fn( $rest ) => (bool) preg_match( self::AUDIO_PAGE, $rest ), ARRAY_FILTER_USE_KEY ) ), 0, self::PAGES_MAX );
		}
		$films = array_filter( $all, static fn( $rest ) => (bool) preg_match( self::VIDEO_PAGE, $rest ), ARRAY_FILTER_USE_KEY );
		$out   = array_filter( $all, static fn( $rest ) => ! preg_match( self::NEVER, $rest ) && ! isset( $films[ $rest ] ), ARRAY_FILTER_USE_KEY );
		$first = array_filter( $out, static fn( $rest ) => (bool) preg_match( self::FIRST, $rest ), ARRAY_FILTER_USE_KEY );
		return array_slice( array_values( ( $for === 'videos' ? $films : [] ) + $first + $out ), 0, self::PAGES_MAX );
	}

	/** Every page of the maker's site under $page that its stored copy links to, by the rest of its path. @return array<string,array{label:string,url:string}> */
	private static function links_under( string $page ): array {
		$row = $page !== '' ? PageStore::row( $page ) : null;
		$whole = self::is_whole_site( $page );
		if ( ! $row || $row['status'] !== 'ok' || ( self::path( $page ) === '' && ! $whole ) ) { // a home page: every page of the site is under it
			return [];
		}
		$key  = 'mmpt_pic_pages5_' . md5( $page . '|' . $row['content_hash'] );
		$kept = get_transient( $key );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$host = VendorMaps::host( $page );
		$base = self::path( $page ) . '/';
		$dir  = dirname( self::path( $page ) );
		$slug = basename( self::path( $page ) );
		$out  = [];
		preg_match_all( '~<a\s[^>]*?href=(["\'])([^"\'#?]+)[^"\']*\1[^>]*>(.*?)</a>~is', PageStore::read( (string) $row['html_file'] ), $m, PREG_SET_ORDER );
		foreach ( $m as [ , , $href, $words ] ) {
			$url   = \WP_Http::make_absolute_url( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $page );
			$path  = self::path( $url );
			$rest  = str_starts_with( $path . '/', $base ) ? trim( substr( $path, strlen( $base ) ), '/' ) : self::section_of( $path, $dir, $slug );
			$label = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $words ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( $rest === '' || isset( $out[ $rest ] ) || str_contains( $label, '[[' ) || VendorMaps::host( $url ) !== $host || ( $whole && preg_match( self::NEVER, sanitize_title( $label ) ) && ! preg_match( self::REQ, $rest ) && ! preg_match( self::AUDIO_PAGE, $rest ) ) || preg_match( '/\.(?!html?$|php$|aspx?$)[a-z0-9]{2,5}$/i', $rest ) ) {
				continue;
			}
			if ( count( $out ) >= self::LINKS_MAX ) {
				break;
			}
			$out[ $rest ] = [ 'label' => $label !== '' && mb_strlen( $label ) <= self::LABEL_MAX ? $label : ucfirst( str_replace( [ '-', '_', '/' ], ' ', $rest ) ), 'url' => esc_url_raw( $url, [ 'http', 'https' ] ) ];
		}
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
		$pages = [];
		$m     = [];
		if ( preg_match( self::SIBLING, (string) end( $parts ), $m ) ) { // "/cos-v2-videos": the page beside it first
			$pages[] = $root . implode( '/', array_slice( $parts, 0, -1 ) ) . '/' . $m[1];
		}
		while ( count( $parts ) > 2 ) { // '' and the first folder: the site's home is nobody's parent
			array_pop( $parts );
			$pages[] = $root . implode( '/', $parts );
		}
		if ( self::path( $url ) !== '' && self::is_whole_site( $root . '/' ) ) {
			$pages[] = $root . '/';
		}
		foreach ( $pages as $page ) {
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

	/**
	 * Is $page the home page of a site made for one product (owner 2026-12-24, pantheusplugin.com: its requirements are on
	 * /pantheus/specs, and nothing led there)? Every product of ours on the site has the home page as its own, so the
	 * site's other pages are about it. A maker's site with product pages of their own never is.
	 */
	private static function is_whole_site( string $page ): bool {
		static $known = [];
		if ( $page === '' || self::path( $page ) !== '' || (string) wp_parse_url( $page, PHP_URL_QUERY ) !== '' ) {
			return false;
		}
		$host = VendorMaps::host( $page );
		if ( ! isset( $known[ $host ] ) ) {
			$urls           = array_column( VendorMaps::site_products( $host ), 'url' );
			$known[ $host ] = $urls && ! array_filter( $urls, static fn( $u ) => self::path( (string) $u ) !== '' || (string) wp_parse_url( (string) $u, PHP_URL_QUERY ) !== '' );
		}
		return $known[ $host ];
	}

	/** The section ("videos") page $path is of the product page $slug in folder $dir, when it sits beside it (SIBLING); else ''. */
	private static function section_of( string $path, string $dir, string $slug ): string {
		$m = [];
		return dirname( $path ) === $dir && preg_match( self::SIBLING, basename( $path ), $m ) && strtolower( $m[1] ) === $slug ? strtolower( $m[2] ) : '';
	}

	/** An address's path without its last slash ('' for the home page). */
	private static function path( string $url ): string {
		return rtrim( strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
	}
}
