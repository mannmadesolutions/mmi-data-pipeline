<?php
/**
 * What each supplier feed lists, and which products have left every feed that supplied them.
 *
 * The one place that answers "is this product still in its supplier's feed?" (owner, 2026-12-20). Catalog upkeep's
 * Feed sync acts on the answer and Needs a decision's "Gone from its source" reports what Feed sync was kept from
 * doing, so the two can't disagree. Before, the sync had its own list of two feeds, found their products by
 * Distribution tag and matched SkuPort by `_sku`, while the report read every feed by its supplier link.
 *
 * A source is any data source that isn't an uploaded list (a file says what it held that day, not what is sold now).
 * Its feed is `{id}-products.json`; its products carry their key there in `_mmi_supplier_sku_{id}`, which the importer
 * writes from the source's configured primary key. A new supplier needs no code here.
 *
 * A feed is believed only when it is fresh, lists something, and still lists at least half of the products it supplies
 * here (less is a fetch cut short, not a catalog gone). A product supplied by a feed that isn't believed, or listed by
 * any of its feeds, isn't gone.
 *
 * @package MannMade\DataPipeline\Catalog
 */

namespace MannMade\DataPipeline\Catalog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Supplier_Feeds {

	const FRESH = 7 * DAY_IN_SECONDS;  // a feed older than this says nothing about what is sold now
	const TRUST = 0.5;                 // the share of a source's products here its feed must still list
	const LINK  = '_mmi_supplier_sku_'; // + source id: the product's key in that source's feed
	const CACHE = 'mmi_supplier_feeds_'; // + md5 of the file: { sig, keys }; + 'gone': { sig, gone }

	/**
	 * Products held back from Feed sync until the owner has looked at them (owner, 2026-12-20: review first, then
	 * automatic). Seeded once with what was gone and in stock when this code first ran: products the old two-feed sync
	 * never touched. Stored as { ids: int[] }; an empty list means reviewed, so it is never seeded again.
	 */
	const HOLD = 'mmi_feed_sync_review_hold';

	/** Every source with a feed: id => { label, file }. Worked out once a request. */
	public static function sources(): array {
		static $out = null;
		if ( $out !== null ) {
			return $out;
		}
		$out = [];
		foreach ( class_exists( '\MMI_Pipeline_Admin' ) ? \MMI_Pipeline_Admin::get_configured_suppliers() : [] as $id => $s ) {
			if ( ( $s['source_type'] ?? '' ) !== 'upload' ) {
				$out[ (string) $id ] = [
					'label' => (string) ( $s['supplier_name'] ?? $id ),
					'file'  => mmi_shared_lib_json_dir() . $id . '-products.json',
				];
			}
		}
		return $out;
	}

	/** The keys a source's feed lists, as keys. Kept per file version: the Xchange feed is 14 MB. */
	public static function listed( string $id ): array {
		static $memo = [];
		$file = self::sources()[ $id ]['file'] ?? '';
		if ( $file === '' || ! is_readable( $file ) ) {
			return [];
		}
		$sig = filemtime( $file ) . ':' . filesize( $file );
		if ( isset( $memo[ $id ] ) && $memo[ $id ]['sig'] === $sig ) {
			return $memo[ $id ]['keys'];
		}
		$cache = self::CACHE . md5( $file );
		$kept  = get_transient( $cache );
		if ( is_array( $kept ) && ( $kept['sig'] ?? '' ) === $sig ) {
			$memo[ $id ] = $kept;
			return $kept['keys'];
		}
		$data  = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local JSON file in the shared lib's data folder, not a URL
		$items = is_array( $data ) ? ( $data['products'] ?? $data['items'] ?? ( isset( $data[0] ) ? $data : [] ) ) : [];
		$field = class_exists( '\MMI_DB' ) ? (string) \MMI_DB::get_primary_key( $id, 'source', 'id' ) : 'id';
		$keys  = [];
		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			// The configured primary key, as the importer reads it; a feed whose items lack it (JDS's default 'id')
			// falls back to the usual fields.
			$key = class_exists( '\MMI_Pipeline_Field_Resolver' ) ? \MMI_Pipeline_Field_Resolver::get_nested_value( $item, $field ) : ( $item[ $field ] ?? null );
			$key = ( is_scalar( $key ) && (string) $key !== '' ) ? $key : ( $item['sku'] ?? $item['product']['sku'] ?? $item['id'] ?? '' );
			if ( is_scalar( $key ) && (string) $key !== '' ) {
				$keys[ (string) $key ] = true;
			}
		}
		$memo[ $id ] = [ 'sig' => $sig, 'keys' => $keys ];
		set_transient( $cache, $memo[ $id ], DAY_IN_SECONDS );
		return $keys;
	}

	/** Every product linked to a source: source id => product id => its key there. One query a request. */
	private static function linked(): array {
		static $by = null;
		if ( $by !== null ) {
			return $by;
		}
		global $wpdb;
		$by = [];
		$rows = $wpdb->get_results(
			"SELECT m.meta_key, m.post_id, m.meta_value FROM {$wpdb->postmeta} m
			 JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type IN ( 'product', 'product_variation' )
			 WHERE m.meta_key LIKE '\_mmi\_supplier\_sku\_%' AND m.meta_value <> ''",
			ARRAY_A
		);
		foreach ( (array) $rows as $r ) {
			$by[ substr( $r['meta_key'], strlen( self::LINK ) ) ][ (int) $r['post_id'] ] = (string) $r['meta_value'];
		}
		return $by;
	}

	/**
	 * Whether a source's feed can be believed: { code, reason, products, listed }.
	 * code: ok | missing | no_products | empty | old | short; reason is '' when ok.
	 */
	public static function state( string $id ): array {
		static $memo = [];
		if ( isset( $memo[ $id ] ) ) {
			return $memo[ $id ];
		}
		$file     = self::sources()[ $id ]['file'] ?? '';
		$products = self::linked()[ $id ] ?? [];
		$n        = count( $products );
		$listed   = self::listed( $id );
		$here     = count( array_filter( $products, static fn( $key ) => isset( $listed[ $key ] ) ) );
		$age      = ( $file !== '' && is_readable( $file ) ) ? time() - (int) filemtime( $file ) : null;
		if ( $age === null ) {
			$state = [ 'missing', 'No feed file yet' ];
		} elseif ( ! $n ) {
			$state = [ 'no_products', 'No products linked to it yet' ];
		} elseif ( ! $listed ) {
			$state = [ 'empty', 'Its feed lists no products' ];
		} elseif ( $age > self::FRESH ) {
			/* translators: %s: how long ago, e.g. "9 days" */
			$state = [ 'old', sprintf( 'Its feed is %s old', human_time_diff( time() - $age ) ) ];
		} elseif ( $here < self::TRUST * $n ) {
			$state = [ 'short', sprintf( 'Its feed lists only %s of the %s products linked to it here, so it may have been cut short', number_format_i18n( $here ), number_format_i18n( $n ) ) ];
		} else {
			$state = [ 'ok', '' ];
		}
		return $memo[ $id ] = [ 'code' => $state[0], 'reason' => $state[1], 'products' => $n, 'listed' => $here ];
	}

	/**
	 * Every product, for sale or not, that none of its sources lists: id => source id => its key there. Kept until a
	 * feed file changes (or an hour), since the feeds are large.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function gone(): array {
		static $memo = null;
		$linked = self::linked();
		$sig    = md5( (string) wp_json_encode( [ array_map( static fn( $s ) => is_readable( $s['file'] ) ? [ $s['file'], filemtime( $s['file'] ), filesize( $s['file'] ) ] : $s['file'], self::sources() ), array_map( 'count', $linked ) ] ) );
		if ( $memo !== null && $memo['sig'] === $sig ) {
			return $memo['gone'];
		}
		$kept = get_transient( self::CACHE . 'gone' );
		if ( is_array( $kept ) && ( $kept['sig'] ?? '' ) === $sig ) {
			$memo = $kept;
			return $kept['gone'];
		}
		$gone = [];
		$held = []; // products a feed still lists, or one that can't be believed may
		foreach ( $linked as $id => $products ) {
			if ( self::state( (string) $id )['code'] !== 'ok' ) {
				$held += $products;
				continue;
			}
			$listed = self::listed( (string) $id );
			foreach ( $products as $product => $key ) {
				if ( isset( $listed[ $key ] ) ) {
					$held[ $product ] = true;
				} else {
					$gone[ $product ][ $id ] = $key;
				}
			}
		}
		$memo = [ 'sig' => $sig, 'gone' => array_diff_key( $gone, $held ) ];
		set_transient( self::CACHE . 'gone', $memo, HOUR_IN_SECONDS );
		return $memo['gone'];
	}

	/** The products linked to a source whose key its feed lists. @return int[] */
	public static function listed_ids( string $id ): array {
		$listed = self::listed( $id );
		return array_keys( array_filter( self::linked()[ $id ] ?? [], static fn( $key ) => isset( $listed[ $key ] ) ) );
	}

	/**
	 * The products held back for the owner's review that are still gone. Seeded on first use; a product that came back
	 * to its feed leaves the hold.
	 *
	 * @return int[]
	 */
	public static function held(): array {
		$stored = \MMI_DB::get_setting( self::HOLD, null );
		if ( ! is_array( $stored ) ) {
			$ids = self::gone_in_stock();
			\MMI_DB::set_setting( self::HOLD, [ 'ids' => $ids, 'since' => current_time( 'mysql' ) ] );
			return $ids;
		}
		$ids  = array_map( 'intval', (array) ( $stored['ids'] ?? [] ) );
		$kept = array_values( array_intersect( $ids, array_keys( self::gone() ) ) );
		if ( count( $kept ) !== count( $ids ) ) {
			\MMI_DB::set_setting( self::HOLD, [ 'ids' => $kept ] + $stored );
		}
		return $kept;
	}

	/** Takes products out of the hold (the owner set them out of stock), and says so when the last one goes. @param int[] $ids */
	public static function release( array $ids ): void {
		$stored = \MMI_DB::get_setting( self::HOLD, null );
		if ( ! is_array( $stored ) || empty( $stored['ids'] ) ) {
			return;
		}
		$was  = array_map( 'intval', (array) $stored['ids'] );
		$left = array_values( array_diff( $was, array_map( 'intval', $ids ) ) );
		if ( count( $left ) === count( $was ) ) {
			return;
		}
		\MMI_DB::set_setting( self::HOLD, [ 'ids' => $left ] + $stored );
		if ( ! $left && class_exists( '\MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-data-pipeline', 'feed_sync.review_done', [ 'object_type' => 'setting', 'object_id' => self::HOLD, 'details' => [ 'since' => (string) ( $stored['since'] ?? '' ) ] ] );
		}
	}

	/** Gone products that are published and in stock now. @return int[] */
	public static function gone_in_stock(): array {
		global $wpdb;
		$out = [];
		foreach ( array_chunk( array_keys( self::gone() ), 1000 ) as $ids ) { // audit-ok: one query per 1,000 products
			$in  = implode( ',', array_map( 'intval', $ids ) );
			$out = array_merge( $out, array_map( 'intval', $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status' AND s.meta_value = 'instock' WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.ID IN ({$in})" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in joins ints
		}
		return $out;
	}
}
