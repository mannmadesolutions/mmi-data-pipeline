<?php
/**
 * The detail a product's pictures lost on import (owner 2026-12-16: "it's confusing how other retailers have better images
 * than we do"). Every import is scaled to fit 800 px. Since 2026-11-02 it also keeps the maker's original and a zoom copy of
 * up to 1600 px; pictures from before have neither, and Replace can't give them one: a page's picture from the same address
 * counts as one the product has. Here the original is downloaded again and added to the picture the store already has. The
 * 800 px file, the picture's ID and every product's gallery stay as they are, so products that share a picture are all
 * helped at once.
 *
 * For one product, when a person asks for it in the Chrome extension's panel (Action Scheduler); or for every product, when a
 * person starts it on Product pictures in the Workbench (owner 2026-12-17: yes to the whole catalog): then the picture runner
 * (Pictures::run()) gets them one at a time whenever no product waits for it, at its pace and under its one lock, DAY_CAP a
 * day, products in stock first.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PictureDetail {

	const HOOK     = 'mmpt_picture_detail';
	const META     = '_mmpt_detail_run'; // on the product: at, of, got, tries, running
	const FAILED   = '_mmpt_detail_why'; // on a picture: why its original couldn't be used, so it isn't offered again
	const BUDGET_S = 40;  // one background step
	const WAIT_S   = 60;  // the next try while the server is busy
	const PRIORITY = 1;   // ahead of the routine jobs: a person is watching the panel
	const TRIES    = 12;  // steps that got nothing, before it gives up
	const SHOWN_S  = HOUR_IN_SECONDS; // how long the panel says what the last run did

	/* The whole catalog (the sweep) */
	const SWEEP    = 'mmpt_detail_sweep'; // state: on, ids (left), of, got, tries (picture → no answers), streak (host → failures in a row), parked (host → pictures given up with it), day, today, started_at, done_at
	const DAY_CAP  = 600; // pictures a day
	const NO_REPLY = 3;   // times a picture's address may not answer before it is passed over
	const REFUSALS = 5;   // failures in a row before a site's other pictures are left alone
	const COUNT_S  = HOUR_IN_SECONDS;
	const COUNT_HOOK = 'mmpt_picture_detail_count';
	const COUNTING = 'mmpt_detail_counting'; // transient: count() was queued within the last COUNT_S
	const SMALL    = 'mmpt_detail_small'; // setting: the last count of pictures to get
	const LISTED   = 100; // of the ones that couldn't be had, on the screen

	public static function register_hooks(): void {
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
		add_action( self::COUNT_HOOK, [ __CLASS__, 'count' ] );
	}

	/**
	 * The pictures kept at 800 px whose original was large enough for a zoom copy, and can be asked for again: from a
	 * maker's address, never cropped (a zoom copy from the original would show what the crop took off), not tried in vain.
	 * @param int[] $atts @return int[]
	 */
	public static function lacking( array $atts ): array {
		update_meta_cache( 'post', $atts );
		return array_values(
			array_filter(
				$atts,
				static function ( int $att ) {
					$was = get_post_meta( $att, '_mmpt_source_size', true );
					return is_array( $was ) && empty( $was['standardised_from'] ) // a re-saved picture: the size is our old file's, not its address's
						&& max( (int) ( $was['width'] ?? 0 ), (int) ( $was['height'] ?? 0 ) ) >= ImageConvert::ZOOM_FROM
						&& preg_match( '#^https?://#i', (string) get_post_meta( $att, \MMI_Media_Helper::SOURCE_URL_META_KEY, true ) )
						&& ! get_post_meta( $att, '_wp_attachment_backup_sizes', true )
						&& (string) get_post_meta( $att, self::FAILED, true ) === ''
						&& ImageConvert::zoom_path( $att ) === '';
				}
			)
		);
	}

	/**
	 * Where a product's pictures stand, for the panel: n to get, busy while a run is under way, said: what it did.
	 * @param int[] $atts @return array{n:int,busy:bool,said:string}
	 */
	public static function state( int $id, array $atts ): array {
		$run  = get_post_meta( $id, self::META, true );
		$run  = is_array( $run ) ? $run : [];
		$n    = count( self::lacking( $atts ) );
		$busy = ! empty( $run['running'] ) && $n > 0;
		$said = '';
		if ( $busy ) {
			$said = sprintf( 'Getting the larger copies: %d of %d done.', $run['got'], $run['of'] );
		} elseif ( $run && $run['at'] > time() - self::SHOWN_S ) {
			$left = $run['of'] - $run['got'];
			$said = sprintf( '%d of %d now %s a larger copy for zoom and sharp screens.', $run['got'], $run['of'], $run['got'] === 1 ? 'has' : 'have' )
				. ( $left > 0 && ! $n ? sprintf( ' %d couldn’t be had: its address gives nothing, or another picture, now.', $left ) : '' );
		}
		return [ 'n' => $n, 'busy' => $busy, 'said' => $said ];
	}

	/** A person asked for this product's larger copies. @return int how many there are to get */
	public static function request( int $id ): int {
		$n = count( self::lacking( Pictures::current( $id ) ) );
		if ( $n && ! self::state( $id, Pictures::current( $id ) )['busy'] ) {
			update_post_meta( $id, self::META, [ 'at' => time(), 'of' => $n, 'got' => 0, 'tries' => 0, 'running' => 1 ] );
			self::next( $id, 0 );
		}
		return $n;
	}

	private static function next( int $id, int $wait ): void {
		$wait ? as_schedule_single_action( time() + $wait, self::HOOK, [ $id ], Module::GROUP, false, self::PRIORITY ) : as_enqueue_async_action( self::HOOK, [ $id ], Module::GROUP, false, self::PRIORITY );
	}

	/** One background step: its pictures one after another within BUDGET_S, then the next step while some are left. */
	public static function run( $id ): void {
		$id  = (int) $id;
		$run = get_post_meta( $id, self::META, true );
		if ( ! is_array( $run ) || empty( $run['running'] ) ) {
			return;
		}
		$until = microtime( true ) + self::BUDGET_S;
		$got   = [];
		$left  = self::lacking( Pictures::current( $id ) );
		$wait  = $left && PageStore::server_busy();
		while ( $left && ! $wait && microtime( true ) < $until ) {
			$att = (int) array_shift( $left );
			$res = self::restore( $att );
			if ( $res === 'wait' || ( is_wp_error( $res ) && $res->get_error_code() === 'http_request_failed' ) ) { // no answer is no reason to give up on it
				$left[] = $att;
				$wait   = true;
			} elseif ( is_wp_error( $res ) ) {
				update_post_meta( $att, self::FAILED, mb_substr( $res->get_error_message(), 0, 250 ) );
				Module::warn( 'A picture’s larger copy couldn’t be had', [ 'product_id' => $id, 'attachment_id' => $att, 'why' => $res->get_error_message() ] );
			} else {
				$got[] = $att;
			}
		}
		$run['at']      = time();
		$run['got']    += count( $got );
		$run['tries']   = $wait ? $run['tries'] + 1 : 0;
		$run['running'] = $left && $run['tries'] < self::TRIES ? 1 : 0;
		update_post_meta( $id, self::META, $run );
		array_map( [ Pictures::class, 'purge_page' ], self::users( $got ) ); // each page shows it now, not after the page cache's 8 hours
		if ( $run['running'] ) {
			self::next( $id, $wait ? self::WAIT_S : 0 );
		}
	}

	/* ── The whole catalog ─────────────────────────────────────────────── */

	/**
	 * Every picture lacking() keeps, on published products: the first pictures of products in stock, then their others, then
	 * the rest. One pass over the pictures this module imported, never a query per product. @return int[]
	 */
	private static function everywhere(): array {
		global $wpdb;
		$small = [];
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT z.post_id id, z.meta_value size FROM {$wpdb->postmeta} z JOIN {$wpdb->postmeta} s ON s.post_id = z.post_id AND s.meta_key = %s AND s.meta_value LIKE %s LEFT JOIN {$wpdb->postmeta} m ON m.post_id = z.post_id AND m.meta_key = '_wp_attachment_metadata' AND m.meta_value LIKE %s WHERE z.meta_key = '_mmpt_source_size' AND m.meta_id IS NULL", \MMI_Media_Helper::SOURCE_URL_META_KEY, 'http%', '%' . $wpdb->esc_like( ImageConvert::ZOOM_SIZE ) . '%' ), ARRAY_A ) as $r ) {
			$was = maybe_unserialize( $r['size'] );
			if ( is_array( $was ) && empty( $was['standardised_from'] ) && max( (int) ( $was['width'] ?? 0 ), (int) ( $was['height'] ?? 0 ) ) >= ImageConvert::ZOOM_FROM ) {
				$small[ (int) $r['id'] ] = true;
			}
		}
		$rank = [];
		foreach ( $small ? $wpdb->get_results( "SELECT m.meta_key k, m.meta_value v, l.stock_status st FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status = 'publish' LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID WHERE m.meta_key IN ( '_thumbnail_id', '_product_image_gallery' ) AND m.meta_value <> ''", ARRAY_A ) : [] as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- no input
			$at = $r['st'] === 'outofstock' ? 2 : ( $r['k'] === '_thumbnail_id' ? 0 : 1 );
			foreach ( array_map( 'intval', explode( ',', $r['v'] ) ) as $att ) {
				if ( isset( $small[ $att ] ) ) {
					$rank[ $att ] = min( $at, $rank[ $att ] ?? $at );
				}
			}
		}
		asort( $rank );
		$out = [];
		foreach ( array_chunk( array_keys( $rank ), 500 ) as $atts ) { // lacking() has the last word: cropped ones and ones tried in vain
			array_push( $out, ...self::lacking( $atts ) );
		}
		return $out;
	}

	/** The background job (COUNT_HOOK): how many there are to get, for sweep(). */
	public static function count(): void {
		\MMI_Settings::set( self::SMALL, count( self::everywhere() ) );
	}

	/** Starts it, or goes on with what a Stop left. @return int pictures to get */
	public static function start(): int {
		$ids = self::everywhere();
		Module::set_state( self::SWEEP, [ 'on' => $ids ? 1 : 0, 'ids' => $ids, 'of' => count( $ids ), 'got' => 0, 'missed' => 0, 'tries' => [], 'streak' => [], 'parked' => [], 'started_at' => current_time( 'mysql', true ), 'done_at' => '' ] );
		delete_transient( self::COUNTING );
		return count( $ids );
	}

	public static function stop(): void {
		Module::set_state( self::SWEEP, [ 'on' => 0 ] );
		delete_transient( self::COUNTING );
	}

	/** Today's count, starting at 0 each day (UTC). */
	private static function today( array $s ): int {
		return ( $s['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (int) $s['today'] : 0;
	}

	/** Started, with pictures left and room in the day. */
	public static function due(): bool {
		$s = Module::state( self::SWEEP );
		return ! empty( $s['on'] ) && ! empty( $s['ids'] ) && self::today( $s ) < self::DAY_CAP;
	}

	/** For the runner: one picture of the sweep. @return bool it has to wait (nothing answers now, or the converter can't run) */
	public static function next_one(): bool {
		\MMI_Settings::clear_cache(); // the runner lives for an hour: a Stop pressed since is seen
		if ( ! self::due() ) {
			return false;
		}
		$s    = Module::state( self::SWEEP );
		$ids  = (array) $s['ids'];
		$att  = (int) array_shift( $ids );
		$wait = false;
		if ( self::lacking( [ $att ] ) ) { // else a panel's button got it meanwhile, or it is gone
			$host       = VendorMaps::host( (string) get_post_meta( $att, \MMI_Media_Helper::SOURCE_URL_META_KEY, true ) );
			$res        = self::restore( $att );
			$wait       = $res === 'wait' || ( is_wp_error( $res ) && $res->get_error_code() === 'http_request_failed' );
			$s['day']   = gmdate( 'Y-m-d' );
			$s['today'] = self::today( Module::state( self::SWEEP ) ) + 1;
			if ( $res === true ) {
				++$s['got'];
				unset( $s['streak'][ $host ] );
				array_map( [ Pictures::class, 'purge_page' ], self::users( [ $att ] ) );
			} elseif ( $wait && ( $s['tries'][ $att ] = ( $s['tries'][ $att ] ?? 0 ) + 1 ) < self::NO_REPLY ) {
				$ids[] = $att; // after the others
			} else {
				++$s['missed'];
				if ( ! $wait ) {
					update_post_meta( $att, self::FAILED, mb_substr( $res->get_error_message(), 0, 250 ) );
				}
				$s['streak'][ $host ] = ( $s['streak'][ $host ] ?? 0 ) + 1;
				if ( $s['streak'][ $host ] >= self::REFUSALS ) { // the site refuses: its other pictures aren't asked for
					[ $ids, $n ]          = self::without( $ids, $host );
					$s['parked'][ $host ] = ( $s['parked'][ $host ] ?? 0 ) + $n;
					Module::warn( 'A site gives none of its pictures’ larger copies; the rest of them are left alone', [ 'host' => $host, 'left' => $n, 'why' => is_wp_error( $res ) ? $res->get_error_message() : $res ] );
				}
			}
		}
		$patch = array_intersect_key( $s, array_flip( [ 'got', 'missed', 'tries', 'streak', 'parked', 'day', 'today' ] ) ) + [ 'ids' => $ids ];
		if ( ! $ids ) {
			$patch += [ 'on' => 0, 'done_at' => current_time( 'mysql', true ) ];
			Module::info( 'Every picture’s larger copy was asked for', [ 'of' => $s['of'], 'got' => $s['got'], 'missed' => $s['missed'], 'parked' => $s['parked'] ] );
		}
		\MMI_Settings::clear_cache(); // `on` as it is now, not as it was before the download
		Module::set_state( self::SWEEP, $patch );
		return $wait;
	}

	/** $ids without one site's pictures, and how many those were. @return array{0:int[],1:int} */
	private static function without( array $ids, string $host ): array {
		update_meta_cache( 'post', $ids );
		$keep = array_values( array_filter( $ids, static fn( $att ) => VendorMaps::host( (string) get_post_meta( (int) $att, \MMI_Media_Helper::SOURCE_URL_META_KEY, true ) ) !== $host ) );
		return [ $keep, count( $ids ) - count( $keep ) ];
	}

	/**
	 * Where the whole catalog stands, for Product pictures. small: how many there are to get while it isn't on (counted by
	 * count() in the background, at most once an hour). @return array{on:bool,small:int,left:int,of:int,got:int,missed:int,parked:array<string,int>,today:int,cap:int,done_at:string,why:array}
	 */
	public static function sweep(): array {
		global $wpdb;
		$s     = Module::state( self::SWEEP );
		$on    = ! empty( $s['on'] );
		$small = $on ? 0 : (int) \MMI_Settings::get( self::SMALL, 0 );
		if ( ! $on && get_transient( self::COUNTING ) === false ) { // counted in the background, not while the screen waits
			set_transient( self::COUNTING, 1, self::COUNT_S );
			as_enqueue_async_action( self::COUNT_HOOK, [], Module::GROUP );
		}
		return [
			'on'      => $on,
			'small'   => (int) $small,
			'left'    => count( (array) ( $s['ids'] ?? [] ) ),
			'of'      => (int) ( $s['of'] ?? 0 ),
			'got'     => (int) ( $s['got'] ?? 0 ),
			'missed'  => (int) ( $s['missed'] ?? 0 ),
			'parked'  => (object) ( $s['parked'] ?? [] ),
			'today'   => self::today( $s ),
			'cap'     => self::DAY_CAP,
			'done_at' => (string) ( $s['done_at'] ?? '' ),
			'why'     => $wpdb->get_results( $wpdb->prepare( "SELECT f.post_id id, f.meta_value why, s.meta_value url FROM {$wpdb->postmeta} f JOIN {$wpdb->postmeta} s ON s.post_id = f.post_id AND s.meta_key = %s WHERE f.meta_key = %s ORDER BY f.meta_id DESC LIMIT %d", \MMI_Media_Helper::SOURCE_URL_META_KEY, self::FAILED, self::LISTED ), ARRAY_A ),
		];
	}

	/** One picture's original, at its site's pace. @return true|string|\WP_Error true, 'wait' or why not */
	private static function restore( int $att ) {
		$url = (string) get_post_meta( $att, \MMI_Media_Helper::SOURCE_URL_META_KEY, true );
		return Pictures::paced( $url, static fn() => ImageConvert::restore_detail( $att, $url ) );
	}

	/** The published products showing any of these pictures. @param int[] $atts @return int[] */
	private static function users( array $atts ): array {
		global $wpdb;
		if ( ! $atts ) {
			return [];
		}
		$any = implode( '|', array_map( 'intval', $atts ) );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status = 'publish' WHERE m.meta_key IN ( '_thumbnail_id', '_product_image_gallery' ) AND m.meta_value REGEXP %s", '(^|,)(' . $any . ')(,|$)' ) ) );
	}
}
