<?php
/**
 * The detail a product's pictures lost on import (owner 2026-12-16: "it's confusing how other retailers have better images
 * than we do"). Every import is scaled to fit 800 px. Since 2026-11-02 it also keeps the maker's original and a zoom copy of
 * up to 1600 px; pictures from before have neither, and Replace can't give them one: a page's picture from the same address
 * counts as one the product has. Here the original is downloaded again and added to the picture the store already has. The
 * 800 px file, the picture's ID and every product's gallery stay as they are, so products that share a picture are all
 * helped at once.
 *
 * One product at a time, when a person asks for it in the Chrome extension's panel, in the background (Action Scheduler).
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

	public static function register_hooks(): void {
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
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
