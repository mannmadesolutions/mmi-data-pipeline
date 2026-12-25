<?php
/**
 * Names the SoundCloud audio demos a maker's page gave without a name, and makes one row of a demo saved twice (owner
 * 2026-12-25). The page readers save a player as { label: "SoundCloud", value: "https://api.soundcloud.com/playlists/123" }:
 * a number says nothing to a shopper, and the same playlist is often there again as its page address. SoundCloud's oEmbed
 * (SoundCloud::oembed(), free, no account) knows both: the title, and the id behind a page address.
 *
 * Runs once a day in short Action Scheduler batches, so demos read from now on are named too. Links are only ever merged
 * with the same item, never dropped: one SoundCloud no longer knows stays as it is. Each write is in the Workbench's
 * Recent changes, and an Undo there is kept: a product is not named again from the value it was named from.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AudioNames {

	const DAILY_HOOK = 'mmpt_audio_names_daily';
	const HOOK       = 'mmpt_audio_names_batch';
	const SOURCE     = 'product-audio-names';
	/** Product meta: the md5 of the demos as they were before they were named. */
	const META = '_mmpt_audio_named';
	/** The label the page readers give every SoundCloud demo. */
	const PLAIN = 'SoundCloud';
	/** Products and seconds in one batch: a batch waits SoundCloud::GAP_MS between look-ups. */
	const BATCH   = 25;
	const SECONDS = 20;

	/** The daily start and its batches. */
	public static function register_hooks(): void {
		add_action( self::DAILY_HOOK, [ __CLASS__, 'daily' ] );
		add_action( self::HOOK, [ __CLASS__, 'batch' ] );
	}

	/** Schedules the daily start at 05:40 site time (after the maker pages are read), unless it is scheduled. */
	public static function schedule_daily(): void {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			$ts = strtotime( 'tomorrow 05:40', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
			wp_schedule_event( $ts, 'daily', self::DAILY_HOOK );
		}
	}

	/** Starts at the first product, when one has an unnamed demo and no batch is waiting. */
	public static function daily(): void {
		if ( self::unnamed( 0, 1 ) && function_exists( 'as_get_scheduled_actions' )
			&& ! as_get_scheduled_actions( [ 'hook' => self::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ], 'ids' ) ) {
			self::next( 0 );
		}
	}

	/** Names the next products after $after, then queues the batch that goes on from there. */
	public static function batch( $after = 0 ): void {
		$until = microtime( true ) + self::SECONDS;
		$last  = 0;
		foreach ( self::unnamed( (int) $after, self::BATCH ) as $id ) {
			self::name( $id );
			$last = $id;
			if ( microtime( true ) > $until ) {
				break;
			}
		}
		if ( $last > 0 ) {
			self::next( $last );
		}
	}

	/** Queue the batch that starts after this product. */
	private static function next( int $after ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, [ $after ], Module::GROUP );
		}
	}

	/** Products with a SoundCloud demo that has no name, in id order. @return int[] */
	public static function unnamed( int $after, int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status <> 'trash'
					WHERE m.meta_key = %s AND m.meta_value LIKE %s AND m.post_id > %d ORDER BY m.post_id LIMIT %d",
					\MMI_Product_Content_Registry::canonical_key( 'audio' ),
					'%' . $wpdb->esc_like( '"label":"' . self::PLAIN . '"' ) . '%',
					$after,
					$limit
				)
			)
		);
	}

	/** Name one product's demos. True when something was written. */
	public static function name( int $id ): bool {
		$key = \MMI_Product_Content_Registry::canonical_key( 'audio' );
		$was = md5( (string) get_post_meta( $id, $key, true ) );
		if ( get_post_meta( $id, self::META, true ) === $was ) {
			return false; // named from this value before, and put back by a person
		}
		$have = (array) \MMI_Product_Content_Registry::canonical_value( $id, 'audio' );
		$now  = self::named( $have );
		if ( $now === $have || ! \MMI_Product_Content_Registry::store( $id, 'audio', $now, self::SOURCE ) ) {
			return false;
		}
		update_post_meta( $id, self::META, $was );
		return true;
	}

	/**
	 * The demos with SoundCloud's titles, one row per item, in the order they were. A name a person or page gave stays.
	 *
	 * @param array<int,array{label:string,value:string}> $rows
	 */
	public static function named( array $rows ): array {
		$out = [];
		foreach ( $rows as $i => $row ) {
			$url = is_array( $row ) ? SoundCloud::url( (string) ( $row['value'] ?? '' ) ) : '';
			if ( $url === '' ) {
				$out[ 'row:' . $i ] = $row;
				continue;
			}
			if ( in_array( (string) ( $row['label'] ?? '' ), [ '', self::PLAIN ], true ) ) {
				$title        = SoundCloud::title( $url );
				$row['label'] = $title !== '' ? $title : self::PLAIN;
			}
			$key = SoundCloud::key( $url );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $row;
				continue;
			}
			if ( $out[ $key ]['label'] === self::PLAIN ) {
				$out[ $key ]['label'] = $row['label'];
			}
			if ( strpos( $url, 'secret_token=' ) !== false ) { // a private playlist's own address
				$out[ $key ]['value'] = $row['value'];
			}
		}
		return array_values( $out );
	}
}
