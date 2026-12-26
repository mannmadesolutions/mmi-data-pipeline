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
	/** A part's chip by where its criteria come from (the extension panel and Makers say the same words). */
	const SOURCE_WORDS = [ 'layout' => 'Picked', 'site' => 'Site’s pick', 'generic' => 'General reader', 'none' => 'Not on this layout' ];
	/**
	 * A part's tier (owner 2026-12-06: "better clarification of what automated scripts detect and are considered acceptable
	 * vs what gaps exist to be attempted manually"): auto, what the readers do is fine as it is; hand, a REQUIRED part a
	 * person picks or marks not on the pages; option, any other part nothing is read for; blocked, the commit waits on it.
	 */
	const TIER_WORDS = [ 'hand' => [ 'Needs a pick', 'missing' ], 'option' => [ 'Optional', 'same' ], 'blocked' => [ 'Too small', 'missing' ] ]; // owner 2026-12-08: a part is right (green) or not (red, and the word says why)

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
		$why    = $check === null ? [] : self::blockers( $host, $m, (array) $l['urls'], $check );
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
			return new \WP_Error( 'mmpt_layout_blocked', self::blockers( $host, $m, [], 0 )['pending'] );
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
				$block = microtime( true ) < $until ? self::blockers( $host, $m, (array) $pages[ $v['i'] ]['urls'], 0, $until ) : [ 'pending' => '' ];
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
		$source = $none ? 'none' : ( ! empty( $own['sel'] ) ? 'layout' : ( ! empty( $own['generic'] ) ? 'generic' : ( ! empty( $sitef['sel'] ) ? 'site' : 'generic' ) ) );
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

	/**
	 * What stops a commit, keyed: `pending` for the re-read, else each part the map would take away (owner 2026-11-15: "Why not? What
	 * needs to happen for that to happen?": the panel names the part and says on its row what to do). @return array<string,string>
	 */
	private static function blockers( string $host, ?array $m, array $urls, int $max, ?float $until = null ): array { // $until: when a large layout's check stops for the next call
		if ( ! empty( $m['pending'] ) ) {
			$of = max( (int) $m['pending'], (int) ( $m['ready']['read'] ?? 0 ) );
			if ( ! empty( $m['held'] ) && empty( $m['reread'] ) ) {
				return [ 'pending' => sprintf( 'The map changed since the site’s pages were read: %d of %d wait to be read again with it, so the review can show what committing really writes. Press Read pages again; Commit opens when they’re done.', (int) $m['pending'], $of ) ];
			}
			return [ 'pending' => sprintf( 'The site’s pages are being read again with the map as it is now (%d of %d left), so the review can show what committing really writes. Commit opens when they’re done.', (int) $m['pending'], $of ) ];
		}
		$key  = 'mmpt_layout_loss_' . md5( (string) wp_json_encode( [ $host, SiteGaps::stamp( $host ), $urls, $max ] ) );
		$lost = get_transient( $key );
		if ( ! is_array( $lost ) ) {
			if ( $max || count( $urls ) <= self::CHECK_PAGES ) {
				$lost = VendorMaps::losses( $host, $urls, $max );
			} else {
				[ $lost, $done, $of ] = self::losses_in_steps( $host, $urls, $key, $until ?? microtime( true ) + Background::STEP_S );
				if ( $lost === null ) {
					return [ 'pending' => sprintf( 'Every page of this layout is being checked for what the map would take away (%d of %d checked). Press Commit again to go on.', $done, $of ) ];
				}
			}
			set_transient( $key, $lost, DAY_IN_SECONDS );
		}
		if ( ! $lost ) {
			return [];
		}
		$by = [];
		foreach ( $lost as $url => $parts ) {
			foreach ( $parts as $part => [ $was, $now ] ) {
				$by[ $part ][] = [ $url, $was, $now ];
			}
		}
		$out = [];
		foreach ( $by as $part => $pages ) {
			[ $url, $was, $now ] = $pages[0];
			$unit         = [ 'description' => 'characters', 'pictures' => 'pictures', 'features' => 'features' ][ $part ] ?? ''; // the other parts are there or not (VendorMaps::losses())
			$out[ $part ] = sprintf( '%s: your pick gets less than the general reader on %d %s (%s%s). Pick a bigger area, or switch it to Reader.', VendorMaps::FIELDS[ $part ][0] ?? ucfirst( $part ), count( $pages ), count( $pages ) === 1 ? 'page' : 'pages', self::short( $url ), $unit !== '' ? sprintf( ': %s → %s %s', number_format( $was ), number_format( $now ), $unit ) : '' );
		}
		return $out;
	}

	/**
	 * Every page's losses, CHECK_PAGES at a time until $until, kept under $key's steps: a large
	 * layout's full check spans Commit clicks instead of one request. @return array{0:?array,1:int,2:int} losses (null:
	 * not done), pages checked, pages
	 */
	private static function losses_in_steps( string $host, array $urls, string $key, float $until ): array {
		$s     = get_transient( $key . '_steps' );
		$s     = is_array( $s ) ? $s : [ 'done' => 0, 'lost' => [] ];
		$parts = array_chunk( $urls, self::CHECK_PAGES );
		while ( $s['done'] < count( $parts ) && microtime( true ) < $until ) {
			$s['lost'] += VendorMaps::losses( $host, $parts[ $s['done'] ], 0 );
			++$s['done'];
		}
		if ( $s['done'] < count( $parts ) ) {
			set_transient( $key . '_steps', $s, DAY_IN_SECONDS );
			return [ null, $s['done'] * self::CHECK_PAGES, count( $urls ) ];
		}
		delete_transient( $key . '_steps' );
		return [ $s['lost'], count( $urls ), count( $urls ) ];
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
