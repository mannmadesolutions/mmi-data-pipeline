<?php
/**
 * A layout's map (owner 2026-11-15, Sick Noise Instruments: "Some layouts will not have '.row.pick' content … the
 * extension should allow the user to quickly define rendered DOM elements if they exist and omit '.row.pick' if they
 * don't exist in the vendor product URL template. After selection, I want to see a 'Commit vendor product map' button
 * for whatever template the user is working on with a summary of how it will affect the … products … And if the user
 * commits, I want to see that reflected in [Makers] clearly").
 *
 * A layout (a vendor product page template: SiteGaps groups a site's stored pages by structure) reads each part with
 * its own pick (MapTypes), the site map's pick, or the general reader; here a person can also say a part isn't on its
 * pages at all ("Not on this layout"): its products' gaps for that part then read as the page having none (SiteGaps;
 * a page that shows it, with nothing reading it, keeps saying so),
 * and the map's steps stop asking for it (MapSteps). Commit puts the layout's map in use (its type confirmed, with the
 * site's picks it reads kept as they are: MapTypes::set_status()) and fills its products, through the same Fill run
 * Makers uses (FillRun: its Last fills list it, with Undo). It is refused while the map would take away anything the
 * general reader finds on the layout's pages (VendorMaps::losses(); owner 2026-10-10: data only augments).
 *
 * Owner 2026-12-26 (uaudio.com, 8 layouts committed one at a time): only pictures and a description are asked for
 * (REQUIRED); any other part is optional, so a layout without one isn't "to fix". commit_site() commits every layout that is
 * ready, and the site's own map for its other pages, as one Fill with one Undo. While auto_on(), the map runner does the
 * same by itself (auto_ask()) for the layouts where the reader finds both on most of their products.
 *
 * Kept in OPTION per host, per layout, matched by the layout's structure (MapTypes::alike()), so a regrouping that
 * renumbers the layouts keeps the decisions: [ host => [ [ sig, none: { part: {at, by} }, commit: {at, by, stamp,
 * products, scrape, pictures, run, auto?} ] ] ].
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LayoutMaps {

	const OPTION = 'mmpt_layout_maps';
	/** The parts a layout's map lists, as map parts → their gaps column (SiteGaps::FIELDS). */
	const PARTS = [ 'pictures' => 'images', 'description' => 'description', 'features' => 'features', 'requirements' => 'os', 'manual' => 'manual', 'videos' => 'videos' ];
	/** What a layout's map must read: any other part is there or it isn't, and nobody has to say so (owner 2026-12-26). */
	const REQUIRED = [ 'pictures', 'description' ];
	/** The MMI setting holding `auto_commit`; on until someone switches it off. */
	const SETTINGS = 'mmi_product_data_layout_commits';
	/** A part counts as found on a layout from this share of its products (found()): what a commit by itself asks of each REQUIRED part. */
	const AUTO_SHARE = 0.5;
	/** A site's map states with something to commit: a map in use reads every page already, one switched off or broken waits for a person. */
	const OPEN = [ 'needs', 'draft', 'refused', 'auto' ];
	/** Gaps cells by what they mean for the summary. */
	const ADDS   = [ 'A', 'Q' ];
	const HAS    = [ 'H', 'K', 'L' ];
	const UNREAD = [ 'S', 'P', 'N' ];
	/** Pages read twice for what the map would take away while the panel shows a layout (every page at commit). */
	const CHECK_PAGES = 40;
	/** A picture the general reader finds on this many of a layout's pages is the site's own, not one product's (issues()). */
	const SHARED_PAGES = 3;
	/** Pages an issue lists, the largest losses first. */
	const ISSUE_ROWS = 100;
	/** Seconds one ask from a screen spends checking a layout's pages (issues()); the next ask goes on. */
	const ISSUE_STEP_S = 8;
	/** Losing pages read again to find which pick causes a loss (cause()). */
	const CAUSE_PAGES = 2;
	/** A lost part in words: what the map does there, and what its numbers count ('' when it is there or not). */
	const LOSS_WORDS = [
		'pictures'     => [ 'reads fewer pictures than the general reader', 'pictures' ],
		'description'  => [ 'reads too little text where the general reader finds a description', 'characters' ],
		'features'     => [ 'leaves out the feature lists the general reader finds', 'features' ],
		'requirements' => [ 'finds no system requirements where the general reader does', '' ],
		'videos'       => [ 'finds no videos where the general reader does', '' ],
		'manual'       => [ 'finds no manuals where the general reader does', '' ],
	];
	/** A part's chip by where its criteria come from (the extension panel and Makers say the same words). */
	const SOURCE_WORDS = [ 'layout' => 'Picked', 'site' => 'Site’s pick', 'generic' => 'General reader', 'none' => 'Not on this layout' ];
	/**
	 * A part's tier (owner 2026-12-06: "better clarification of what automated scripts detect and are considered acceptable
	 * vs what gaps exist to be attempted manually"): auto, what the readers do is fine as it is; hand, a REQUIRED part a
	 * person picks or marks not on the pages; option, any other part nothing is read for; blocked, the commit waits on it.
	 */
	const TIER_WORDS = [ 'hand' => [ 'Needs a pick', 'missing' ], 'option' => [ 'Optional', 'same' ], 'blocked' => [ 'Leaves some out', 'missing' ] ]; // owner 2026-12-08: a part is right (green) or not (red, and the word says why)

	/** The layout's record (none, commit), or an empty one. */
	public static function entry( string $host, int $i ): array {
		$sig = (array) ( MapTypes::layout_pages( $host )[ $i ]['sig'] ?? [] );
		foreach ( self::all( $host ) as $e ) {
			if ( $sig && MapTypes::alike( (array) $e['sig'], $sig ) ) {
				return $e;
			}
		}
		return [ 'sig' => $sig, 'none' => [], 'commit' => null ];
	}

	/** The gaps columns each layout's pages don't have, by layout index (SiteGaps closes those gaps). @return array<int,string[]> */
	public static function none_by_layout( string $host ): array {
		$all = self::all( $host );
		if ( ! $all ) {
			return [];
		}
		$out = [];
		foreach ( MapTypes::layout_pages( $host ) as $i => $l ) {
			foreach ( $all as $e ) {
				if ( $e['none'] && $l['sig'] && MapTypes::alike( (array) $e['sig'], (array) $l['sig'] ) ) {
					$out[ (int) $i ] = array_values( array_intersect_key( self::PARTS, (array) $e['none'] ) );
				}
			}
		}
		return $out;
	}

	/** A part isn't (or is again, $on false) on layout $i's pages. @return true|\WP_Error */
	public static function set_none( string $host, int $i, string $part, bool $on ) {
		if ( ! isset( self::PARTS[ $part ] ) ) {
			return new \WP_Error( 'mmpt_layout_part', 'That part can’t be set for a layout.' );
		}
		$was = ! empty( self::entry( $host, $i )['none'][ $part ] );
		$res = self::change(
			$host,
			$i,
			static function ( array $e ) use ( $part, $on ): array {
				if ( $on ) {
					$e['none'][ $part ] = [ 'at' => current_time( 'mysql', true ), 'by' => get_current_user_id() ];
				} else {
					unset( $e['none'][ $part ] );
				}
				return $e;
			}
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		VendorMaps::queue( 'refresh', VendorMaps::host( $host ) ); // the site's numbers follow
		PartHistory::record( $host, 'layoutnone', (array) ( MapTypes::layout_pages( $host )[ $i ]['sig'] ?? [] ), $part, $was, $on );
		self::audit( $on ? 'vendor_maps.layout_none' : 'vendor_maps.layout_none_undo', $host, [ 'layout' => $i, 'part' => $part ] );
		return true;
	}

	/**
	 * Layout $i's map as a person reads it: each part's criteria (its own pick, the site's, the general reader, or not on
	 * its pages) with what it does on the layout's products now (the gaps), what a commit fills, what blocks it, and
	 * whether it is committed. $m: SiteGaps::matrix() when the caller has it. $check: what blocks it, read from its pages
	 * (CHECK_PAGES of them, kept under the map's stamp; 0: every page, over several requests on a large layout); null
	 * leaves it out (Makers' list, the steps).
	 */
	public static function view( string $host, int $i, ?array $m = null, ?int $check = null ): ?array {
		$host = VendorMaps::host( $host );
		$row  = VendorMaps::get( $host );
		$l    = MapTypes::layout_pages( $host )[ $i ] ?? null;
		if ( ! $row || ! $l ) {
			return null;
		}
		$m    ??= SiteGaps::matrix( $host, false );
		$rows   = array_values( array_filter( (array) ( $m['rows'] ?? [] ), static fn( $r ) => (int) $r['layout'] === $i ) );
		$t      = MapTypes::for_layout( $host, $i );
		$t      = $t && ! is_wp_error( $t ) ? $t : null;
		$e      = self::entry( $host, $i );
		$parts  = [];
		foreach ( self::PARTS as $part => $col ) {
			$parts[ $part ] = self::part_view( $part, $col, $rows, $t, $row, ! empty( $e['none'][ $part ] ) );
		}
		$ids    = array_map( static fn( $r ) => (int) $r['id'], $rows );
		$fill   = (array) ( $m['fill'] ?? [] );
		$scrape = array_values( array_intersect( (array) ( $fill['scrape'] ?? [] ), $ids ) );
		$pics   = array_values( array_intersect( (array) ( $fill['pictures'] ?? [] ), $ids ) );
		$stamp  = self::stamp( $t, $row, $e );
		$commit = $e['commit'] ? $e['commit'] + [ 'who' => self::who( (int) ( $e['commit']['by'] ?? 0 ) ) ] : null;
		$found  = $check === null ? null : self::checked( $host, $m, $i, $check );
		$why    = $found ? self::blockers( $found ) : [];
		$losses = array_diff_key( $why, [ 'pending' => 1 ] ); // part → why its commit waits on it
		foreach ( array_intersect_key( $parts, $losses ) as $part => $p ) {
			$parts[ $part ] = self::tiered( $p, 'blocked' );
		}
		return [
			'i'         => $i,
			'letter'    => self::letter( $i ),
			'pages'     => count( (array) $l['urls'] ),
			'url'       => (string) ( $l['urls'][0] ?? '' ), // one of its pages, to open in the extension
			'products'  => count( $rows ),
			'parts'     => $parts,
			'fills'     => count( array_unique( array_merge( $scrape, $pics ) ) ),
			'scrape'    => $scrape,
			'pictures'  => $pics,
			'blocked'   => array_values( $why ),
			'losses'    => $losses,
			'recheck'   => ! empty( $m['pending'] ) ? [ 'left' => (int) $m['pending'], 'of' => max( (int) $m['pending'], (int) ( $m['ready']['read'] ?? 0 ) ), 'held' => (int) ( $m['held'] ?? 0 ) ] : null, // the re-read a commit waits on; held: pages waiting for a person to start it
			'status'    => ! $commit ? 'draft' : ( (string) ( $commit['stamp'] ?? '' ) === $stamp && ( $t['status'] ?? '' ) === 'confirmed' ? 'committed' : 'changed' ),
			'committed' => $commit,
			'stamp'     => $stamp,
		];
	}

	/**
	 * Commit layout $i's map: put it in use on its pages (its type confirmed: its own picks, and the site's it reads as
	 * they are now) and fill its products (a Fill run, with Undo in Makers' Last fills). @return array|\WP_Error
	 */
	public static function commit( string $host, int $i ) {
		$host = VendorMaps::host( $host );
		return self::alone( $host, static fn() => self::commit_one( $host, $i ) );
	}

	/** commit(), with the site's lock held. @return array|\WP_Error */
	private static function commit_one( string $host, int $i ) {
		$m    = SiteGaps::matrix( $host, false );
		$v    = $m ? self::view( $host, $i, $m, 0 ) : null; // every page read for what it would take away
		if ( ! $v ) {
			return new \WP_Error( 'mmpt_layout', 'That layout is no longer measured: the site’s pages were grouped again. Open one of its pages again.' );
		}
		if ( $v['blocked'] ) {
			return new \WP_Error( 'mmpt_layout_blocked', implode( ' ', $v['blocked'] ) );
		}
		$ok = self::put_in_use( $host, $i );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$fill   = self::fill( $host, $m, $v['scrape'], $v['pictures'] );
		$record = self::record( $host, $i, [ 'products' => $v['products'] ] + $fill );
		self::audit( 'vendor_maps.layout_commit', $host, [ 'layout' => $i, 'products' => $v['products'] ] + $fill );
		return $record + [ 'letter' => $v['letter'], 'fills' => $v['fills'], 'writes' => ! empty( $m['writes']['enabled'] ) ];
	}

	/** Run $fn holding the site's commit lock: a person's commit and the automatic one don't fill the same products twice. @return array|\WP_Error */
	private static function alone( string $host, callable $fn ) {
		global $wpdb;
		$lock = Module::lock_name( 'mmpt_commit_' . substr( md5( $host ), 0, 12 ) );
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return new \WP_Error( 'mmpt_layout_busy', 'This site’s layouts are being committed right now. Look again in a moment.' );
		}
		try {
			return $fn();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** The reader uses layout $i's map on its pages. A rule made for it here has no picks, so the site's readings still hold. @return true|\WP_Error */
	private static function put_in_use( string $host, int $i ) {
		$was = SiteGaps::stamp( $host );
		$t   = MapTypes::for_layout( $host, $i, true );
		if ( is_wp_error( $t ) || ! $t ) {
			return is_wp_error( $t ) ? $t : new \WP_Error( 'mmpt_layout', 'The layout couldn’t be kept.' );
		}
		SiteGaps::restamp( $host, $was );
		return MapTypes::set_status( $host, (string) $t['type_key'], true );
	}

	/** One Fill of these products, when writing from vendor pages is on. @return array{scrape:int,pictures:int,run:string} */
	private static function fill( string $host, array $m, array $scrape, array $pictures ): array {
		if ( ( ! $scrape && ! $pictures ) || empty( $m['writes']['enabled'] ) ) {
			return [ 'scrape' => 0, 'pictures' => 0, 'run' => '' ];
		}
		$run = FillRun::start( $host, $scrape, $pictures );
		$n   = $scrape ? Scraper::enqueue( $scrape, 'scrape', false, 'manual' ) : 0;
		if ( $n ) {
			Scraper::kick();
		}
		return [ 'scrape' => $n, 'pictures' => $pictures ? (int) PageEvents::queue_pictures( $pictures, 'manual' )['queued'] : 0, 'run' => $run ];
	}

	/** Keep layout $i's commit, under the map as it is now. @return array the record */
	private static function record( string $host, int $i, array $what ): array {
		$t      = MapTypes::for_layout( $host, $i );
		$record = [ 'at' => current_time( 'mysql', true ), 'by' => get_current_user_id(), 'stamp' => self::stamp( is_array( $t ) ? $t : null, VendorMaps::get( $host ), self::entry( $host, $i ) ) ] + $what;
		self::change( $host, $i, static fn( array $e ) => array_merge( $e, [ 'commit' => $record ] ) );
		return $record;
	}

	/* ── The whole site at once (owner 2026-12-26) ─────────────────────── */

	/**
	 * Commit every layout that is ready, then the site's own map for the pages built like no other, once no layout is left
	 * over. Every page is read for what a map would take away before anything is committed; that check stops after
	 * Background::STEP_S with `more` set, and the next call goes on from there (what was checked is kept). $auto: only
	 * layouts the reader finds the REQUIRED parts on, never a product whose fill was undone. $dry: nothing is changed.
	 * @return array{more:bool,checked:int,of:int,done:string[],left:array<string,string>,site:bool,site_why:string,products:int,fills:int,scrape:int,pictures:int,run:string,writes:bool}|\WP_Error
	 */
	public static function commit_site( string $host, bool $auto = false, bool $dry = false ) {
		$host = VendorMaps::host( $host );
		return self::alone( $host, static fn() => self::commit_ready( $host, $auto, $dry ) );
	}

	/** commit_site(), with the site's lock held. @return array|\WP_Error */
	private static function commit_ready( string $host, bool $auto, bool $dry ) {
		$row = VendorMaps::get( $host );
		$m   = $row && in_array( VendorMaps::status_of( $row ), self::OPEN, true ) ? SiteGaps::matrix( $host, false ) : null;
		if ( ! $m ) {
			return new \WP_Error( 'mmpt_site_commit', 'This site has no map waiting to be committed.' );
		}
		if ( ! empty( $m['pending'] ) ) {
			return new \WP_Error( 'mmpt_layout_blocked', self::pending( $m ) );
		}
		$plan = self::ready( $host, $m, $auto );
		$out  = [ 'more' => $plan['more'], 'checked' => $plan['checked'], 'of' => $plan['of'], 'done' => [], 'left' => $plan['left'], 'site' => false, 'site_why' => '', 'products' => 0, 'fills' => 0, 'scrape' => 0, 'pictures' => 0, 'run' => '', 'writes' => ! empty( $m['writes']['enabled'] ) ];
		if ( $plan['more'] ) {
			return $out;
		}
		$done = [];
		foreach ( $plan['ready'] as $v ) {
			$ok = $dry ? true : self::put_in_use( $host, $v['i'] );
			if ( is_wp_error( $ok ) ) {
				$out['left'][ $v['letter'] ] = $ok->get_error_message();
			} else {
				$done[] = $v;
			}
		}
		$scrape   = array_merge( [], ...array_column( $done, 'scrape' ) );
		$pictures = array_merge( [], ...array_column( $done, 'pictures' ) );
		if ( ! $out['left'] && ! empty( $m['fill']['confirm'] ) ) { // its own map: the pages built like no other read with it
			$out['site_why'] = $dry ? SiteGaps::confirm_block( $row ) : VendorMaps::confirm( $row );
			$out['site']     = $out['site_why'] === '';
		}
		if ( ! $out['left'] && $out['site_why'] === '' && ( $done || $out['site'] ) ) {
			$other    = self::other_pages( $host, $m );
			$scrape   = array_merge( $scrape, array_intersect( (array) $m['fill']['scrape'], $other ) );
			$pictures = array_merge( $pictures, array_intersect( (array) $m['fill']['pictures'], $other ) );
		}
		if ( $auto ) {
			$undone   = FillRun::undone( array_merge( $scrape, $pictures ) );
			$scrape   = array_diff( $scrape, $undone );
			$pictures = array_diff( $pictures, $undone );
		}
		$out['done']     = array_column( $done, 'letter' );
		$out['products'] = array_sum( array_column( $done, 'products' ) );
		$out['fills']    = count( array_unique( array_merge( $scrape, $pictures ) ) );
		if ( $dry || ( ! $done && ! $out['site'] ) ) {
			return $out;
		}
		$fill = self::fill( $host, $m, array_values( $scrape ), array_values( $pictures ) );
		foreach ( $done as $v ) {
			self::record( $host, $v['i'], [ 'products' => $v['products'], 'scrape' => count( array_intersect( $v['scrape'], $scrape ) ), 'pictures' => count( array_intersect( $v['pictures'], $pictures ) ), 'run' => $fill['run'] ] + ( $auto ? [ 'auto' => 1 ] : [] ) );
		}
		self::audit( 'vendor_maps.site_commit', $host, [ 'layouts' => $out['done'], 'left' => array_keys( $out['left'] ), 'site' => $out['site'], 'products' => $out['products'], 'auto' => $auto ] + $fill );
		return $fill + $out;
	}

	/**
	 * The layouts a site commit takes, with why each of the others is left (by letter), and how far the check of their pages
	 * got. @return array{ready:array<int,array>,left:array<string,string>,more:bool,checked:int,of:int}
	 */
	private static function ready( string $host, array $m, bool $auto ): array {
		$pages = MapTypes::layout_pages( $host );
		$open  = [];
		foreach ( $pages as $i => $l ) {
			$v = count( (array) $l['urls'] ) >= 2 ? self::view( $host, (int) $i, $m ) : null;
			if ( $v && $v['products'] && $v['status'] !== 'committed' ) {
				$open[] = $v;
			}
		}
		$out   = [ 'ready' => [], 'left' => [], 'more' => false, 'checked' => 0, 'of' => count( $open ) ];
		$until = microtime( true ) + Background::STEP_S;
		foreach ( $open as $v ) {
			$why = self::missing( $v, $auto );
			if ( $why === '' ) {
				$block = microtime( true ) < $until ? self::blockers( self::checked( $host, $m, (int) $v['i'], 0, $until ) ) : [ 'pending' => '' ];
				if ( isset( $block['pending'] ) ) { // out of time: the next call goes on
					$out['more'] = true;
					break;
				}
				$why = implode( ' ', $block );
			}
			++$out['checked'];
			if ( $why === '' ) {
				$out['ready'][] = $v;
			} else {
				$out['left'][ $v['letter'] ] = $why;
			}
		}
		return $out;
	}

	/** Which REQUIRED parts keep a layout out of a site commit ('' none). $auto: each has to be found for AUTO_SHARE of its products, whatever a person marked. */
	private static function missing( array $v, bool $auto ): string {
		$out = [];
		foreach ( self::REQUIRED as $part ) {
			$p = $v['parts'][ $part ];
			if ( $p['tier'] === 'hand' || ( $auto && ( $p['source'] === 'none' || ! self::found( $v, $part ) ) ) ) {
				$out[] = sprintf( '%s found for %d of its %d products.', $p['label'], $p['counts']['has'] + $p['counts']['adds'], $v['products'] );
			}
		}
		return implode( ' ', $out );
	}

	/** Whether at least AUTO_SHARE of a layout's products have part $part, or get it from their pages. $v: view(). */
	public static function found( array $v, string $part ): bool {
		$n = $v['parts'][ $part ]['counts'];
		return $v['products'] > 0 && $n['has'] + $n['adds'] >= $v['products'] * self::AUTO_SHARE;
	}

	/** Products whose page is of no layout of 2+ pages. @return int[] */
	private static function other_pages( string $host, array $m ): array {
		$sizes = array_map( static fn( $l ) => count( (array) $l['urls'] ), MapTypes::layout_pages( $host ) );
		return array_map( static fn( $r ) => (int) $r['id'], array_filter( (array) $m['rows'], static fn( $r ) => ( $sizes[ (int) $r['layout'] ] ?? 0 ) < 2 ) );
	}

	/* ── By itself ─────────────────────────────────────────────────────── */

	/** Whether layouts the reader finds the REQUIRED parts on are committed by themselves. */
	public static function auto_on(): bool {
		return (bool) ( Module::state( self::SETTINGS )['auto_commit'] ?? true );
	}

	/** The switch, from the Workbench's Makers or the extension's settings. */
	public static function set_auto( bool $on ): void {
		Module::set_state( self::SETTINGS, [ 'auto_commit' => $on ] );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'settings.update', [ 'object_type' => 'layout_commits', 'details' => [ 'changed' => [ 'auto_commit' ], 'on' => $on ] ] );
		}
	}

	/** The switch as both settings screens say it. @return array{key:string,label:string,help:string,on:bool} */
	public static function auto_setting(): array {
		return [
			'key'   => 'auto_commit',
			'label' => 'Commit layouts automatically',
			'help'  => 'When the reader finds pictures and a description for most of a layout’s products, the layout is committed and what those products lack is filled in. It runs when a maker’s site is opened with the extension’s panel, and after you read its pages again. A layout that would lose anything waits for you, a product whose fill you undid is left alone, and everything written can be undone.',
			'on'    => self::auto_on(),
		];
	}

	/**
	 * A person is on this maker's site: have the map runner commit what is ready, once per state of its map, pages and commits.
	 * Nothing is worked out here. A browser check's own user (`_mmpt_ext_check`) starts nothing on the live store.
	 */
	public static function auto_ask( string $host, ?array $map ): void {
		if ( ! $map || ! self::auto_on() || ! in_array( VendorMaps::status_of( $map ), self::OPEN, true ) || get_user_meta( get_current_user_id(), '_mmpt_ext_check', true ) ) {
			return;
		}
		$host = VendorMaps::host( $host );
		$key  = 'mmpt_auto_commit_' . md5( (string) wp_json_encode( [ $host, SiteGaps::stamp( $host ), $map['gaps']['at'] ?? '', self::all( $host ) ] ) );
		if ( ! get_transient( $key ) ) {
			set_transient( $key, 1, DAY_IN_SECONDS );
			VendorMaps::queue( 'commit', $host );
		}
	}

	/** The runner's turn on a site (VendorMaps::run()). @return bool whether it has more to check */
	public static function auto_run( string $host ): bool {
		if ( ! self::auto_on() ) {
			return false; // switched off since it was asked for
		}
		$r = self::commit_site( $host, true );
		Module::info( 'Layouts committed automatically', [ 'host' => $host ] + ( is_wp_error( $r ) ? [ 'not' => $r->get_error_message() ] : array_intersect_key( $r, array_flip( [ 'more', 'done', 'left', 'site', 'site_why', 'fills', 'run' ] ) ) ) );
		return ! is_wp_error( $r ) && $r['more'];
	}

	/** Who committed it, after "Committed …": " automatically", " by Pat", or '' when unknown. */
	public static function by( array $commit ): string {
		return ! empty( $commit['auto'] ) ? ' automatically' : ( (string) ( $commit['who'] ?? '' ) !== '' ? ' by ' . $commit['who'] : '' );
	}

	/** How many of the site's layouts of 2+ pages there are, and how many have a commit (the site list's badge). */
	public static function tally( string $host ): array {
		$all = self::all( $host );
		$n   = 0;
		$k   = 0;
		foreach ( MapTypes::layout_pages( $host ) as $l ) {
			if ( count( (array) $l['urls'] ) < 2 ) {
				continue;
			}
			++$n;
			foreach ( $all as $e ) {
				if ( $e['commit'] && $l['sig'] && MapTypes::alike( (array) $e['sig'], (array) $l['sig'] ) ) {
					++$k;
					break;
				}
			}
		}
		return [ 'layouts' => $n, 'committed' => $k ];
	}

	/** Every layout of 2+ pages, as Makers lists them. @return array<int,array> */
	public static function views( string $host, ?array $m = null ): array {
		$m ??= SiteGaps::matrix( $host, false );
		$out = [];
		foreach ( MapTypes::layout_pages( $host ) as $i => $l ) {
			if ( count( (array) $l['urls'] ) >= 2 ) {
				$v = self::view( $host, (int) $i, $m );
				if ( $v ) {
					$out[] = array_diff_key( $v, [ 'scrape' => 1, 'pictures' => 1 ] );
				}
			}
		}
		return $out;
	}

	/** One part: where its criteria come from and what it does on the layout's products. */
	private static function part_view( string $part, string $col, array $rows, ?array $t, array $site, bool $none ): array {
		$own   = (array) ( $t['fields'][ $part ] ?? [] );
		$sitef = (array) ( $site['fields'][ $part ] ?? [] );
		$n     = [ 'adds' => 0, 'has' => 0, 'gap' => 0, 'unread' => 0, 'none' => 0 ];
		$took  = $part === 'pictures' ? PictureSources::decided( array_column( $rows, 'id' ) ) : []; // picked by a person on another page of the maker's site: decided, not a gap
		foreach ( $rows as $r ) {
			$c = (string) ( $r['cells'][ $col ][0] ?? '' );
			$c = $c === 'G' && isset( $took[ (int) $r['id'] ] ) ? 'H' : $c;
			$k = in_array( $c, self::ADDS, true ) ? 'adds' : ( in_array( $c, self::HAS, true ) ? 'has' : ( $c === 'G' ? 'gap' : ( in_array( $c, self::UNREAD, true ) ? 'unread' : ( $c === '-' ? 'none' : '' ) ) ) );
			if ( $k !== '' ) {
				++$n[ $k ];
			}
		}
		$source = $none ? 'none' : ( self::pick_of( $t, $site, $part ) ?: 'generic' );
		$sel    = $source === 'layout' ? (string) $own['sel'] : ( $source === 'site' ? (string) $sitef['sel'] : '' );
		$hand   = $source === 'generic' && ( $n['unread'] || ( $n['gap'] && ! $n['has'] && ! $n['adds'] ) ); // pages show it and nothing reads it, or none of them has it
		$view   = [ 'label' => VendorMaps::FIELDS[ $part ][0] ?? $part, 'source' => $source, 'sel' => $sel, 'found' => (int) ( ( $source === 'layout' ? $own : $sitef )['found'] ?? 0 ), 'of' => (int) ( ( $source === 'layout' ? $own : $sitef )['of'] ?? 0 ), 'counts' => $n ];
		return self::tiered( $view, ! $hand ? 'auto' : ( in_array( $part, self::REQUIRED, true ) ? 'hand' : 'option' ) );
	}

	/** A part view with its tier and chip (TIER_WORDS; an automatic part says where its criteria come from). */
	private static function tiered( array $p, string $tier ): array {
		[ $word, $kind ] = self::TIER_WORDS[ $tier ] ?? [ self::SOURCE_WORDS[ $p['source'] ] ?? '', $p['source'] === 'none' ? 'same' : 'ok' ];
		return array_merge( $p, [ 'tier' => $tier, 'word' => $word, 'kind' => $kind ] );
	}

	/** Whose pick reads $part on a layout's pages: 'layout' (its own), 'site' (the site's), or '' (the general reader). $t: its rule (MapTypes::for_layout()). */
	private static function pick_of( ?array $t, array $site, string $part ): string {
		$own = (array) ( $t['fields'][ $part ] ?? [] );
		return ! empty( $own['sel'] ) ? 'layout' : ( empty( $own['generic'] ) && ! empty( $site['fields'][ $part ]['sel'] ) ? 'site' : '' );
	}

	/** Why a commit waits while the site's pages are read again with the map as it is now ('' when they aren't). $m: SiteGaps::matrix(). */
	private static function pending( ?array $m ): string {
		if ( empty( $m['pending'] ) ) {
			return '';
		}
		$of = max( (int) $m['pending'], (int) ( $m['ready']['read'] ?? 0 ) );
		if ( ! empty( $m['held'] ) && empty( $m['reread'] ) ) {
			return sprintf( 'The map changed since the site’s pages were read: %d of %d wait to be read again with it, so the review can show what committing really writes. Press Read pages again; Commit opens when they’re done.', (int) $m['pending'], $of );
		}
		return sprintf( 'The site’s pages are being read again with the map as it is now (%d of %d left), so the review can show what committing really writes. Commit opens when they’re done.', (int) $m['pending'], $of );
	}

	/**
	 * What stops layout $i's commit, as facts (owner 2026-11-15: "Why not? What needs to happen for that to happen?"; owner
	 * 2026-12-28: the notice counted a sample as the whole layout, named one page, and told a part with no pick to pick a
	 * bigger area): `pending` while pages are read again or a large layout's check isn't done, else each part the map would
	 * take away with the pick that causes it (cause()), how many pages it loses on, and how many were checked. $max: an even
	 * spread of that many pages (0: every page, in steps until $until). $rows: each losing page too, largest loss first.
	 * A part a person marked not on this layout is `settled`, and stops nothing: a commit only adds to products, and the
	 * mark says what the general reader takes for it there isn't it.
	 * @return array{pending:string,checked:int,of:int,complete:bool,parts:array<string,array>,settled:array<string,array>}
	 */
	private static function checked( string $host, ?array $m, int $i, int $max, ?float $until = null, bool $rows = false ): array {
		$urls = (array) ( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] );
		$out  = [ 'pending' => $rows ? '' : self::pending( $m ), 'checked' => 0, 'of' => count( $urls ), 'complete' => false, 'parts' => [], 'settled' => [] ]; // the list ($rows) reads the map as it is now, whatever the site's own numbers still wait for
		if ( $out['pending'] !== '' || ! $urls ) {
			return $out;
		}
		[ $lost, $done, $every ] = self::lost( $host, $urls, $max, $until );
		$lost                    = $lost === null ? null : self::less_copies( $host, $lost );
		$out['checked']          = $done;
		$out['complete']         = $every;
		if ( $lost === null ) {
			$out['pending'] = sprintf( 'Every page of this layout is being checked for what the map would take away (%d of %d checked). Press Commit again to go on.', $done, count( $urls ) );
			return $out;
		}
		$row    = (array) VendorMaps::get( $host );
		$t      = MapTypes::for_layout( $host, $i );
		$t      = $t && ! is_wp_error( $t ) ? $t : null;
		$none   = (array) self::entry( $host, $i )['none'];
		$letter = self::letter( $i );
		foreach ( self::by_part( $lost ) as $part => $pages ) {
			if ( ! empty( $none[ $part ] ) ) {
				$name                     = VendorMaps::FIELDS[ $part ][0] ?? ucfirst( $part );
				$out['settled'][ $part ] = [ 'part' => $part, 'label' => $name, 'unit' => self::LOSS_WORDS[ $part ][1] ?? '', 'pages' => count( $pages ), 'text' => sprintf( '%s: marked not on Layout %s, so nothing waits on it. The general reader takes something for it on %d of the %d pages.', $name, $letter, count( $pages ), $done ) ] + ( $rows ? [ 'rows' => array_slice( $pages, 0, self::ISSUE_ROWS ) ] : [] );
				continue;
			}
			$cause = self::pick_of( $t, $row, $part ) !== '' ? $part : self::cause( $host, $t, $row, $part, array_column( array_slice( $pages, 0, self::CAUSE_PAGES ), 'url' ) );
			$whose = $cause !== '' ? self::pick_of( $t, $row, $cause ) : '';
			$label = VendorMaps::FIELDS[ $part ][0] ?? ucfirst( $part );
			$by_l  = $cause !== '' ? ( VendorMaps::FIELDS[ $cause ][0] ?? ucfirst( $cause ) ) : '';
			$does  = self::LOSS_WORDS[ $part ][0] ?? 'reads less than the general reader';
			$who   = $cause === '' ? 'the map' : ( $cause !== $part ? sprintf( 'the %s pick', $by_l ) : ( $whose === 'site' ? 'the site’s pick' : sprintf( 'Layout %s’s pick', $letter ) ) );
			$where = $every
				? sprintf( 'on %d of Layout %s’s %d pages', count( $pages ), $letter, $done )
				: sprintf( 'on %d of the %d pages checked so far (Layout %s has %d)', count( $pages ), $done, $letter, count( $urls ) );
			$out['parts'][ $part ] = [
				'part'   => $part,
				'label'  => $label,
				'unit'   => self::LOSS_WORDS[ $part ][1] ?? '',
				'cause'  => $cause,       // the part whose pick does it ('' when no single pick does)
				'by'     => $by_l,
				'whose'  => $whose,       // where that pick is kept: layout, site
				'pages'  => count( $pages ),
				'first'  => $pages[0],
				'text'   => sprintf( '%s: %s %s %s.', $label, $who, $does, $where ),
				'do'     => match ( true ) {
					$cause === ''      => sprintf( 'Open one of those pages and pick %s there.', $label ),
					$cause !== $part   => sprintf( 'Look at what is left out: if it isn’t %3$s, mark %2$s not on this layout. If it is, open one of those pages and add to the %1$s pick there, or pick %2$s.', $by_l, $label, strtolower( $label ) ),
					$part === 'pictures' => 'Look at the pictures it leaves out: mark the ones that aren’t the product’s, and add the rest to the pick.',
					default            => 'Open one of those pages and add to the pick there, or switch it to Reader.',
				},
			] + ( $rows ? [ 'rows' => array_slice( $pages, 0, self::ISSUE_ROWS ) ] : [] );
		}
		return $out;
	}

	/** Losses (VendorMaps::losses()) by part: its pages, the largest loss first. @return array<string,array<int,array{url:string,was:int,now:int}>> */
	private static function by_part( array $lost ): array {
		$by = [];
		foreach ( $lost as $url => $parts ) {
			foreach ( $parts as $part => [ $was, $now ] ) {
				$by[ $part ][] = [ 'url' => (string) $url, 'was' => (int) $was, 'now' => (int) $now ];
			}
		}
		foreach ( $by as &$pages ) {
			usort( $pages, static fn( $a, $b ) => ( $b['was'] - $b['now'] ) <=> ( $a['was'] - $a['now'] ) );
		}
		unset( $pages );
		return array_replace( array_intersect_key( self::PARTS, $by ), $by ); // in the map's order, whichever page came first
	}

	/**
	 * What stops a commit, in words, keyed: `pending`, else each part the map would take away. $found: checked().
	 * @return array<string,string>
	 */
	private static function blockers( array $found ): array {
		if ( $found['pending'] !== '' ) {
			return [ 'pending' => $found['pending'] ];
		}
		$out = [];
		foreach ( $found['parts'] as $part => $p ) {
			$f            = $p['first'];
			$out[ $part ] = sprintf( '%s For one: %s%s. %s', $p['text'], self::short( $f['url'] ), $p['unit'] !== '' ? sprintf( ', %s → %s %s', number_format( $f['was'] ), number_format( $f['now'] ), $p['unit'] ) : '', $p['do'] );
		}
		return $out;
	}

	/**
	 * The picked part that makes $part read less on $urls (two of the pages it loses on), when $part has no pick of its own:
	 * the map is read again there with the general reader laid over each picked part in turn, and the one without which
	 * nothing is lost is the cause. A description pick does it to Features, whose lists are read from the description
	 * (airmusictech.com 2026-12-28: Features 12 → 0, and its row had nothing to pick bigger or switch). '' when no single pick does.
	 */
	private static function cause( string $host, ?array $t, array $row, string $part, array $urls ): string {
		$key  = 'mmpt_layout_cause_' . md5( (string) wp_json_encode( [ MMI_PIPELINE_VERSION, $host, SiteGaps::stamp( $host ), $part, $urls ] ) );
		$kept = get_transient( $key );
		if ( is_string( $kept ) ) {
			return $kept;
		}
		$cause = '';
		foreach ( array_keys( self::PARTS ) as $other ) {
			if ( $other === $part || self::pick_of( $t, $row, $other ) === '' ) {
				continue;
			}
			$still = VendorMaps::with_trial( [ $other => [ 'generic' => true ] ], static fn() => VendorMaps::losses( $host, $urls ) );
			if ( ! array_filter( $still, static fn( $parts ) => isset( $parts[ $part ] ) ) ) {
				$cause = $other;
				break;
			}
		}
		set_transient( $key, $cause, DAY_IN_SECONDS );
		return $cause;
	}

	/** Where what the pages lose is kept once looked at (detailed()): per state of the map and a pick laid over it. */
	private static function left_key( string $host, array $trial = [] ): string {
		return 'mmpt_layout_left_' . md5( (string) wp_json_encode( [ MMI_PIPELINE_VERSION, $host, SiteGaps::stamp( $host ), $trial ] ) );
	}

	/**
	 * Losses with what a look at the pages found since (left_out()): VendorMaps::losses() counts pictures by address, and one
	 * the pick takes under another address isn't lost (airmusictech.com 2026-12-28: Multiband Filterbank's main picture was
	 * listed as left out of the pick that takes it). A page that leaves out nothing else loses no pictures. Pages not looked
	 * at yet keep their count, so a commit never goes ahead on a page nobody read.
	 */
	private static function less_copies( string $host, array $lost, array $trial = [] ): array {
		$kept = get_transient( self::left_key( $host, $trial ) );
		foreach ( is_array( $kept ) ? array_intersect_key( $lost, $kept ) : [] as $url => $parts ) {
			$n = count( $kept[ $url ]['pictures'] );
			if ( ! isset( $parts['pictures'] ) || ( ! $n && ! $kept[ $url ]['takes'] ) ) {
				continue; // no pictures lost, or the look found none at all: the stored page couldn't be opened, so its count stands
			}
			$lost[ $url ]['pictures'] = [ $parts['pictures'][1] + $n, $parts['pictures'][1] ];
			if ( ! $n ) {
				unset( $lost[ $url ]['pictures'] );
			}
		}
		return array_filter( $lost );
	}

	/** Where lost() keeps an answer: per pages, how many of them, the map's state, a pick laid over it and this version's reading of them. */
	private static function lost_key( string $host, string $stamp, array $urls, int $max, array $trial = [] ): string {
		return 'mmpt_layout_lost_' . md5( (string) wp_json_encode( [ MMI_PIPELINE_VERSION, $host, $stamp, $urls, $max, $trial ] ) );
	}

	/**
	 * What a layout's pages lose under the map as it is (VendorMaps::losses()), kept per state of the map: every page
	 * ($max 0; a large layout's in steps of CHECK_PAGES until $until, so its check spans asks instead of one request) or an
	 * even spread of $max. Once every page is checked that answer stands for a spread too, so the panel, the review and the
	 * commit count the same pages. $trial: a pick not saved yet, laid over the map (trial()). @return array{0:?array,1:int,2:bool}
	 * losses (null: every page isn't checked yet), pages checked, whether that is every page
	 */
	private static function lost( string $host, array $urls, int $max, ?float $until = null, array $trial = [] ): array {
		$stamp = SiteGaps::stamp( $host );
		$key   = static fn( int $n ) => self::lost_key( $host, $stamp, $urls, $n, $trial );
		$all   = get_transient( $key( 0 ) );
		if ( is_array( $all ) ) {
			return [ $all['lost'], (int) $all['read'], true ];
		}
		if ( $max && count( $urls ) > $max ) {
			$some = get_transient( $key( $max ) );
			if ( ! is_array( $some ) ) {
				$some = [ 'lost' => VendorMaps::losses( $host, $urls, $max, $read ), 'read' => (int) $read ];
				set_transient( $key( $max ), $some, DAY_IN_SECONDS );
			}
			return [ $some['lost'], (int) $some['read'], false ];
		}
		$steps = $key( 0 ) . '_steps';
		$s     = get_transient( $steps );
		$s     = is_array( $s ) ? $s : [ 'done' => 0, 'read' => 0, 'lost' => [] ];
		$parts = array_chunk( $urls, self::CHECK_PAGES );
		$until ??= microtime( true ) + Background::STEP_S;
		while ( $s['done'] < count( $parts ) && ( ! $s['done'] || microtime( true ) < $until ) ) { // a step always checks something
			$chunk      = $parts[ $s['done'] ];
			$s['lost'] += VendorMaps::with_trial( $trial, static function () use ( $host, $chunk, &$read ) {
				return VendorMaps::losses( $host, $chunk, 0, $read );
			} );
			$s['read'] += (int) $read;
			++$s['done'];
		}
		if ( $s['done'] < count( $parts ) ) {
			set_transient( $steps, $s, DAY_IN_SECONDS );
			return [ null, min( $s['done'] * self::CHECK_PAGES, count( $urls ) ), false ];
		}
		delete_transient( $steps );
		set_transient( $key( 0 ), [ 'lost' => $s['lost'], 'read' => $s['read'] ], DAY_IN_SECONDS );
		return [ $s['lost'], (int) $s['read'], true ];
	}

	/**
	 * What layout $i's commit waits on, for the screens that show it (the extension's review, Makers): checked() over every
	 * page, a step per ask (`more` while pages are left; what the panel's spread found stands in until then), each part with
	 * its pages, our products on them and what is left out there. A left-out picture with a `why` (PictureHints, or on
	 * SHARED_PAGES or more of the pages) is most likely the site's own, not one product's: the screens choose it already, and
	 * marking it "not a product picture" (MapCheck::set_skips()) is cleaning, where a bigger pick would take it for every
	 * product. `waits`: the re-read a commit waits on besides. Null: the
	 * layout isn't measured. `busy`: the server is, so the check waits: ask again in a while.
	 * @return array{letter:string,pending:string,more:bool,busy?:bool,waits:string,checked:int,of:int,complete:bool,parts:array<string,array>}|null
	 */
	public static function issues( string $host, int $i, ?float $until = null ): ?array {
		$host = VendorMaps::host( $host );
		$urls = (array) ( MapTypes::layout_pages( $host )[ $i ]['urls'] ?? [] );
		$m    = VendorMaps::get( $host ) && $urls ? SiteGaps::matrix( $host, false ) : null;
		if ( ! $m ) {
			return null;
		}
		$start = microtime( true );
		$stamp = SiteGaps::stamp( $host );
		if ( PageStore::server_busy() && ! get_transient( self::lost_key( $host, $stamp, $urls, 0 ) ) ) { // what is kept, one page looked at, and the screen asks again
			$some = count( $urls ) > self::CHECK_PAGES && get_transient( self::lost_key( $host, $stamp, $urls, self::CHECK_PAGES ) );
			$kept = $some ? self::checked( $host, $m, $i, self::CHECK_PAGES, null, true ) : [ 'pending' => '', 'checked' => 0, 'of' => count( $urls ), 'complete' => false, 'parts' => [], 'settled' => [] ];
			$unread = 0;
			foreach ( [ 'parts', 'settled' ] as $k ) {
				$kept[ $k ] = self::detailed( $host, self::with_products( $host, $kept[ $k ] ), 0.0, [], $unread );
			}
			return [ 'letter' => self::letter( $i ), 'more' => true, 'busy' => true, 'waits' => self::pending( $m ) ] + $kept;
		}
		$until ??= $start + self::ISSUE_STEP_S;
		$found   = self::checked( $host, $m, $i, 0, $until, true );
		$more    = $found['pending'] !== '';
		if ( $more ) { // every page isn't checked yet: the spread's answer meanwhile
			$done             = $found['checked'];
			$found            = self::checked( $host, $m, $i, self::CHECK_PAGES, null, true );
			$found['checked'] = max( $done, $found['checked'] );
		}
		$unread = 0;
		foreach ( [ 'parts', 'settled' ] as $k ) {
			$found[ $k ] = self::detailed( $host, self::with_products( $host, $found[ $k ] ), $until, [], $unread );
		}
		Module::info( 'Layout checked for its commit', [ 'host' => $host, 'layout' => $i, 'checked' => $found['checked'], 'ms' => (int) round( ( microtime( true ) - $start ) * 1000 ) ] );
		return [ 'letter' => self::letter( $i ), 'more' => $more || $unread, 'waits' => self::pending( $m ) ] + $found;
	}

	/**
	 * A pick checked before it is saved (owner 2026-12-28: "when selecting elements for entire layouts, the alert should happen
	 * then"): what the map would take away with $f read for $part on every page the pick reaches (layout $i's, or the site's
	 * but for layouts that read the part their own way), counted as the commit counts it, a step per ask. Losses of other
	 * parts aren't this pick's to answer for, except the feature lists a description leaves out. `before`: the pages the map
	 * as saved loses the part on, when that is known. Nothing is stored but the answer.
	 * @return array{more:bool,checked:int,of:int,before:?int,parts:array<string,array>}|null
	 */
	public static function trial( string $host, ?int $i, string $part, array $f, ?float $until = null ): ?array {
		$host = VendorMaps::host( $host );
		$row  = VendorMaps::get( $host );
		$urls = $row ? self::reach( $host, $i, $part ) : [];
		if ( ! $urls ) {
			return null;
		}
		$start   = microtime( true );
		$until ??= $start + self::ISSUE_STEP_S;
		$trial   = [ $part => $f ];
		[ $lost, $done ] = self::lost( $host, $urls, 0, $until, $trial );
		$kept    = get_transient( self::lost_key( $host, SiteGaps::stamp( $host ), $urls, 0 ) );
		$out     = [ 'more' => $lost === null, 'checked' => $done, 'of' => count( $urls ), 'before' => is_array( $kept ) ? count( array_filter( $kept['lost'], static fn( $p ) => isset( $p[ $part ] ) ) ) : null, 'parts' => [] ];
		if ( $lost === null ) {
			return $out;
		}
		$lost  = self::less_copies( $host, $lost, $trial );
		$t     = $i === null ? null : MapTypes::for_layout( $host, $i );
		$t     = $t && ! is_wp_error( $t ) ? $t : null;
		$mine  = [ $part => 1 ] + ( $part === 'description' && self::pick_of( $t, $row, 'features' ) === '' ? [ 'features' => 1 ] : [] );
		$parts = [];
		foreach ( array_intersect_key( self::by_part( $lost ), $mine ) as $k => $pages ) {
			$parts[ $k ] = [ 'part' => $k, 'label' => VendorMaps::FIELDS[ $k ][0] ?? ucfirst( $k ), 'unit' => self::LOSS_WORDS[ $k ][1] ?? '', 'pages' => count( $pages ), 'rows' => array_slice( $pages, 0, self::ISSUE_ROWS ) ];
		}
		$unread       = 0;
		$out['parts'] = self::detailed( $host, self::with_products( $host, $parts ), $until, $trial, $unread );
		$out['more']  = $unread > 0;
		Module::info( 'Pick checked on the pages it reaches', [ 'host' => $host, 'layout' => $i ?? 'site', 'part' => $part, 'checked' => $done, 'ms' => (int) round( ( microtime( true ) - $start ) * 1000 ) ] );
		return $out;
	}

	/** The pages a pick of $part reaches: layout $i's, or the site's but for those of layouts with their own way of reading it. @return string[] */
	private static function reach( string $host, ?int $i, string $part ): array {
		$pages = MapTypes::layout_pages( $host );
		if ( $i !== null ) {
			return (array) ( $pages[ $i ]['urls'] ?? [] );
		}
		$own = [];
		foreach ( $pages as $k => $l ) {
			$t = MapTypes::for_layout( $host, (int) $k );
			if ( $t && ! is_wp_error( $t ) && ! empty( $t['fields'][ $part ] ) ) {
				$own += array_flip( (array) $l['urls'] );
			}
		}
		$all = array_unique( array_map( static fn( $p ) => (string) $p['url'], array_filter( VendorMaps::pages( $host ), static fn( $p ) => $p['status'] === 'ok' ) ) );
		return array_values( array_filter( $all, static fn( $u ) => ! isset( $own[ $u ] ) ) );
	}

	/** Each part's rows with their short address and our products on them, and how many products that is. */
	private static function with_products( string $host, array $parts ): array {
		$ours = [];
		foreach ( $parts ? VendorMaps::pages( $host ) : [] as $p ) {
			$ours[ (string) $p['url'] ][] = [ 'id' => (int) $p['id'], 'title' => (string) $p['title'], 'edit' => (string) admin_url( 'post.php?post=' . (int) $p['id'] . '&action=edit' ) ];
		}
		foreach ( $parts as $part => $p ) {
			foreach ( $p['rows'] as $k => $r ) {
				$p['rows'][ $k ] += [ 'path' => self::short( $r['url'] ), 'products' => $ours[ $r['url'] ] ?? [] ];
			}
			$p['products']  = array_sum( array_map( static fn( $r ) => count( $r['products'] ), $p['rows'] ) );
			$parts[ $part ] = $p;
		}
		return $parts;
	}

	/**
	 * Each issue with what its pages lose (VendorMaps::left_out(), kept per page and state of the map, read until $until:
	 * $unread counts the pages not reached yet, and those whose count of pictures the look has just corrected, which the next
	 * ask counts again): a few lines of text, or for pictures every one left out, the most repeated first.
	 */
	private static function detailed( string $host, array $parts, float $until, array $trial, int &$unread ): array {
		$key  = self::left_key( $host, $trial );
		$kept = get_transient( $key );
		$kept = is_array( $kept ) ? $kept : [];
		$new  = false;
		foreach ( $parts as $part => $p ) {
			if ( ! in_array( $part, [ 'pictures', 'features', 'description' ], true ) ) {
				continue; // there or not: nothing to show
			}
			foreach ( $p['rows'] as $k => $r ) {
				$u = $r['url'];
				if ( ! isset( $kept[ $u ] ) && ( ! $new || microtime( true ) < $until ) ) { // an ask always reads one more
					$kept[ $u ] = VendorMaps::with_trial( $trial, static fn() => VendorMaps::left_out( $host, $u ) );
					$new        = true;
				}
				$left                    = (array) ( $kept[ $u ][ $part ] ?? [] );
				$takes                   = (array) ( $kept[ $u ]['takes'] ?? [] );
				$counted                 = $part !== 'pictures' || $r['was'] - $r['now'] === count( $left ) || ( ! $left && ! $takes ); // as less_copies() counts it
				$unread                 += isset( $kept[ $u ] ) && $counted ? 0 : 1;
				$p['rows'][ $k ]['left'] = $left;
				if ( $part === 'pictures' ) {
					$p['rows'][ $k ]['takes'] = $takes;
				}
			}
			$parts[ $part ] = $part === 'pictures' ? self::repeated( $p, $kept ) : $p;
		}
		if ( $new ) {
			set_transient( $key, $kept, DAY_IN_SECONDS );
		}
		return $parts;
	}

	/**
	 * A Pictures issue's pictures over all its pages, the most repeated first: each with the pages it is on and `why` it is
	 * most likely not the product's ('': nothing says so, or not on every page it is on). $kept: each page as left_out() has
	 * it. One a pick takes on another page is never chosen for being repeated. The rows name a picture by the list's address.
	 */
	private static function repeated( array $p, array $kept ): array {
		$on    = []; // MapCheck::mark() → [ address, pages ]
		$why   = [];
		$taken = [];
		foreach ( $p['rows'] as $k => $r ) {
			foreach ( $r['left'] as $n => $u ) {
				$at                            = MapCheck::mark( (string) $u );
				$on[ $at ]                     = [ $on[ $at ][0] ?? (string) $u, ( $on[ $at ][1] ?? 0 ) + 1 ];
				$p['rows'][ $k ]['left'][ $n ] = $on[ $at ][0];
				$why[ $at ]                    = ( $why[ $at ] ?? '-' ) === '' ? '' : (string) ( $kept[ $r['url'] ]['why'][ $at ] ?? '' );
			}
			$taken += array_flip( array_map( [ MapCheck::class, 'mark' ], $r['takes'] ) );
		}
		uasort( $on, static fn( $a, $b ) => $b[1] <=> $a[1] );
		$p['pictures'] = [];
		foreach ( $on as $at => [ $u, $pages ] ) {
			$p['pictures'][] = [ 'url' => $u, 'pages' => $pages, 'why' => $why[ $at ] ?: ( $pages >= self::SHARED_PAGES && ! isset( $taken[ $at ] ) ? 'Repeats' : '' ) ];
		}
		return $p;
	}

	/** What the layout's map is made of now: a commit of another one is out of date. */
	private static function stamp( ?array $t, ?array $row, array $e ): string {
		$picks = static fn( array $f ) => array_map( static fn( $x ) => [ (string) ( $x['sel'] ?? '' ), (string) ( $x['mode'] ?? '' ), ! empty( $x['generic'] ) ], $f );
		return substr( md5( (string) wp_json_encode( [ $picks( (array) ( $t['fields'] ?? [] ) ), $picks( MapTypes::usable( (array) ( $row['fields'] ?? [] ) ) ), array_keys( (array) $e['none'] ) ] ) ), 0, 12 );
	}

	/** @return array<int,array> the host's records */
	private static function all( string $host ): array {
		$all = get_option( self::OPTION, [] );
		return is_array( $all ) ? (array) ( $all[ VendorMaps::host( $host ) ] ?? [] ) : [];
	}

	/** Change layout $i's record. @return true|\WP_Error */
	private static function change( string $host, int $i, callable $edit ) {
		$host = VendorMaps::host( $host );
		$sig  = (array) ( MapTypes::layout_pages( $host )[ $i ]['sig'] ?? [] );
		if ( ! $sig ) {
			return new \WP_Error( 'mmpt_layout', 'That layout is no longer measured: the site’s pages were grouped again. Open one of its pages again.' );
		}
		$all  = get_option( self::OPTION, [] );
		$all  = is_array( $all ) ? $all : [];
		$list = (array) ( $all[ $host ] ?? [] );
		$at   = null;
		foreach ( $list as $k => $e ) {
			if ( MapTypes::alike( (array) $e['sig'], $sig ) ) {
				$at = $k;
				break;
			}
		}
		$e = $edit( $at === null ? [ 'sig' => $sig, 'none' => [], 'commit' => null ] : $list[ $at ] );
		if ( $at === null ) {
			$list[] = $e;
		} else {
			$list[ $at ] = $e;
		}
		$all[ $host ] = array_values( array_filter( $list, static fn( $x ) => $x['none'] || $x['commit'] ) );
		update_option( self::OPTION, $all, false );
		return true;
	}

	/** The user's display name, or '' when the id is 0 or the user is gone. */
	private static function who( int $id ): string {
		$u = $id ? get_userdata( $id ) : null;
		return $u ? (string) $u->display_name : '';
	}

	/** The address without scheme and www., for messages: host plus path. */
	private static function short( string $url ): string {
		$p = wp_parse_url( $url );
		return preg_replace( '/^www\./', '', (string) ( $p['host'] ?? '' ) ) . ( $p['path'] ?? '' );
	}

	/** Layout 0 → A, as the gaps name them. */
	public static function letter( int $i ): string {
		return $i < 26 ? chr( 65 + $i ) : (string) ( $i + 1 );
	}

	/** Records a map change in the MMI audit log, when mmi-admin's log is loaded. */
	private static function audit( string $action, string $host, array $details ): void {
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', $action, [ 'object_type' => 'vendor_map', 'object_id' => VendorMaps::host( $host ), 'details' => $details ] );
		}
	}
}
