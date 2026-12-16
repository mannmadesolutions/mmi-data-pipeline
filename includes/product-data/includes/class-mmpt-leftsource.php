<?php
/**
 * Products for sale here that their source no longer lists (owner, 2026-12-16: reported before anything acts on it).
 *
 * A product supplied by one or more data sources carries its SKU there (`_mmi_supplier_sku_{source}`). When every one of
 * those sources has a fresh feed and none lists the SKU, nobody sells it to the store any more: an order can't be
 * filled. It is reported as Needs a decision's "Gone from its source" (Waiting, Issues) and as one notice on the MMI
 * dashboard, which clears itself. A report only: nothing here changes stock, and it offers no button that does.
 *
 * Why they are still for sale (why(), and unwatched() for how many products it holds for): the catalog update's stock
 * sync (MMI_Pipeline_Catalog_Updater::sync_supplier_feed_public()) never sets a product out of stock when
 *   off        catalog maintenance is switched off
 *   source     the sync has no entry for its source (Catalog_Phase_Runner::FEEDS)
 *   tag        it has no Distribution tag: the sync finds a source's products by that, not by their SKU there
 *   canonical  its `canonical` field is empty: the sync leaves those alone as it does a duplicate (FALSE)
 *
 * Left out: products no source supplies (the store's own, added by hand), uploaded lists (a file says what it held
 * that day, not what is sold now), and a source whose feed is old, empty or suddenly lists under half of what it
 * supplied here (a feed cut short, not a catalog gone).
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

use MannMade\DataPipeline\Catalog\Catalog_Phase_Runner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LeftSource {

	const KEY    = 'left_source';        // Waiting's and Issues' key
	const CACHE  = 'mmpt_left_source';   // { sig, gone } as of the feed files' last change
	const NOTICE = 'left-source';
	const FRESH  = 7 * DAY_IN_SECONDS;   // a feed older than this says nothing about what is sold now
	const TRUST  = 0.5;                  // the share of a source's products here its feed must still list

	/**
	 * Why the stock sync didn't catch a product: an alert of its own beside "Gone from its source", so each cause has its
	 * pill and count. The list shows one text for every product under an alert, so no text names a product's source or SKU.
	 * reason (why()) => [ label, what it means ].
	 */
	const WHY = [
		'off'       => [ 'Stock sync is off', 'Catalog Maintenance is switched off, so nothing takes a product out of stock when its source drops it.' ],
		'source'    => [ 'Source not in the stock sync', 'The stock sync has no entry for this source, so it never takes its products out of stock.' ],
		'tag'       => [ 'No Distribution tag', 'The stock sync finds a source’s products by their Distribution tag. This product has none, so the sync doesn’t see it.' ],
		'canonical' => [ 'Empty canonical field', 'The stock sync leaves alone any product whose “canonical” field is empty, as if it were marked as a duplicate.' ],
	];

	/** Refreshes the notice with the daily product run. */
	public static function register_hooks(): void {
		add_action( Generator::DAILY_HOOK, [ __CLASS__, 'report' ], 20 );
	}

	/** The connected sources with a feed that says what is sold now: id => { label, file }. Worked out once a request. */
	private static function sources(): array {
		static $out = null;
		if ( $out !== null ) {
			return $out;
		}
		$out = [];
		foreach ( class_exists( '\MMI_Pipeline_Admin' ) ? \MMI_Pipeline_Admin::get_configured_suppliers() : [] as $id => $s ) {
			$file = mmi_shared_lib_json_dir() . $id . '-products.json';
			if ( ( $s['source_type'] ?? '' ) !== 'upload' && is_readable( $file ) && time() - (int) filemtime( $file ) < self::FRESH ) {
				$out[ (string) $id ] = [ 'label' => (string) ( $s['supplier_name'] ?? $id ), 'file' => $file ];
			}
		}
		return $out;
	}

	/** The SKUs a feed file lists, as keys. */
	private static function skus( string $file ): array {
		$data  = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local JSON file in the shared lib's data folder, not a URL
		$items = is_array( $data ) ? ( $data['products'] ?? $data['items'] ?? ( isset( $data[0] ) ? $data : [] ) ) : [];
		$out   = [];
		foreach ( $items as $item ) {
			$sku = is_array( $item ) ? $item['sku'] ?? $item['product']['sku'] ?? $item['id'] ?? '' : '';
			if ( is_scalar( $sku ) && (string) $sku !== '' ) {
				$out[ (string) $sku ] = true;
			}
		}
		return $out;
	}

	/**
	 * Every product, for sale or not, that none of its sources lists: id => source id => its SKU there. Worked out once
	 * per change of the feed files or an hour, since the feeds are large.
	 */
	private static function gone(): array {
		global $wpdb;
		$sources = self::sources();
		$sig     = md5( (string) wp_json_encode( array_map( static fn( $s ) => [ $s['file'], filemtime( $s['file'] ), filesize( $s['file'] ) ], $sources ) ) );
		$kept    = get_transient( self::CACHE );
		if ( is_array( $kept ) && ( $kept['sig'] ?? '' ) === $sig ) {
			return $kept['gone'];
		}
		$gone = [];
		$held = []; // products another source still lists, or one we can't read may
		$by   = []; // source id => product id => its SKU there
		foreach ( (array) $wpdb->get_results( "SELECT meta_key, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_mmi\_supplier\_sku\_%' AND meta_value <> ''", ARRAY_A ) as $r ) {
			$by[ substr( $r['meta_key'], strlen( '_mmi_supplier_sku_' ) ) ][ (int) $r['post_id'] ] = (string) $r['meta_value'];
		}
		foreach ( $by as $id => $products ) {
			$listed = isset( $sources[ $id ] ) ? self::skus( $sources[ $id ]['file'] ) : [];
			$here   = array_filter( $products, static fn( $sku ) => isset( $listed[ $sku ] ) );
			if ( ! $listed || count( $here ) < self::TRUST * count( $products ) ) {
				$held += $products;
				continue;
			}
			$held += $here;
			foreach ( array_diff_key( $products, $here ) as $product => $sku ) {
				$gone[ $product ][ $id ] = $sku;
			}
		}
		$gone = array_diff_key( $gone, $held );
		set_transient( self::CACHE, [ 'sig' => $sig, 'gone' => $gone ], HOUR_IN_SECONDS );
		return $gone;
	}

	/**
	 * Those of them published and in stock now.
	 *
	 * @param int[]|null $only Just these products, or all.
	 * @return array<int,array<string,string>> id => source id => its SKU there
	 */
	public static function products( ?array $only = null ): array {
		global $wpdb;
		$gone = self::gone();
		$gone = $only === null ? $gone : array_intersect_key( $gone, array_flip( array_map( 'intval', $only ) ) );
		if ( ! $gone ) {
			return [];
		}
		$sold = [];
		foreach ( array_chunk( array_keys( $gone ), 1000 ) as $ids ) { // audit-ok: one query per 1,000 products
			$in   = implode( ',', array_map( 'intval', $ids ) );
			$sold = array_merge( $sold, $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status' AND s.meta_value = 'instock' WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.ID IN ({$in})" ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in joins ints
		}
		return array_intersect_key( $gone, array_flip( array_map( 'intval', $sold ) ) );
	}

	/** Each product's waiting keys: gone, and why the sync missed it. @param int[]|null $only @return array<int,string[]> */
	public static function keys( ?array $only = null ): array {
		$out = [];
		foreach ( self::products( $only ) as $id => $skus ) {
			$why        = self::why( $id, (string) array_key_first( $skus ) );
			$out[ $id ] = $why === '' ? [ self::KEY ] : [ self::KEY, self::KEY . '_' . $why ];
		}
		return $out;
	}

	/** How a key of keys() reads as a badge, null for any other. @return array{0:string,1:string}|null label, tone */
	public static function label( string $key ): ?array {
		if ( $key === self::KEY ) {
			return [ 'Gone from its source', 'error' ];
		}
		$why = str_starts_with( $key, self::KEY . '_' ) ? self::WHY[ substr( $key, strlen( self::KEY ) + 1 ) ] ?? null : null;
		return $why ? [ $why[0], 'warning' ] : null;
	}

	/** Each product's alerts, reports without a fix. @param int[] $ids @return array<int,array<int,array>> */
	public static function issues( array $ids ): array {
		$out = [];
		foreach ( self::keys( $ids ) as $id => $keys ) {
			foreach ( $keys as $key ) {
				[ $label, $tone ] = self::label( $key );
				$out[ $id ][]     = Issues::normalize(
					[
						'key'   => $key,
						'label' => $label,
						'tone'  => $tone,
						'help'  => $key === self::KEY
							? 'In stock here, but its source’s feed no longer lists it, so an order may not be filled. Check with the source, then set it out of stock on the product if it is gone.'
							: self::WHY[ substr( $key, strlen( self::KEY ) + 1 ) ][1],
						'fixes' => [],
						'told'  => true,
					]
				);
			}
		}
		return $out;
	}

	/** Which of WHY's reasons keeps the stock sync from a product of this source. */
	private static function why( int $id, string $source ): string {
		$feed = Catalog_Phase_Runner::FEEDS[ $source ] ?? null;
		if ( ! Catalog_Phase_Runner::is_enabled() ) {
			return 'off';
		}
		if ( ! $feed ) {
			return 'source';
		}
		if ( ! taxonomy_exists( 'distribution' ) || ! has_term( $feed['term_slug'], 'distribution', $id ) ) {
			return 'tag';
		}
		return trim( (string) get_post_meta( $id, 'canonical', true ) ) === '' ? 'canonical' : '';
	}

	/** How many published products in stock the sync can't set out of stock, by reason (as why()). @return array<string,int> */
	private static function unwatched(): array {
		global $wpdb;
		$n = [];
		$on = Catalog_Phase_Runner::is_enabled();
		foreach ( array_keys( self::sources() ) as $source ) {
			$tag = (string) ( Catalog_Phase_Runner::FEEDS[ $source ]['term_slug'] ?? '' );
			// audit-ok: one query per connected source (a handful), once a day
			$r = (array) $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) n, SUM( d.object_id IS NULL ) untagged, SUM( d.object_id IS NOT NULL AND TRIM( COALESCE( c.meta_value, '' ) ) = '' ) bare
					 FROM {$wpdb->posts} p
					 JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s AND k.meta_value <> ''
					 JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status' AND s.meta_value = 'instock'
					 LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = 'canonical'
					 LEFT JOIN ( SELECT r.object_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id = r.term_taxonomy_id AND x.taxonomy = 'distribution' JOIN {$wpdb->terms} t ON t.term_id = x.term_id AND t.slug = %s ) d ON d.object_id = p.ID
					 WHERE p.post_type = 'product' AND p.post_status = 'publish'",
					'_mmi_supplier_sku_' . $source,
					$tag
				),
				ARRAY_A
			);
			$add = ! $on ? [ 'off' => $r['n'] ] : ( $tag === '' ? [ 'source' => $r['n'] ] : [ 'tag' => $r['untagged'], 'canonical' => $r['bare'] ] );
			foreach ( $add as $why => $c ) {
				$n[ $why ] = ( $n[ $why ] ?? 0 ) + (int) $c;
			}
		}
		$n = array_filter( $n );
		arsort( $n );
		return $n;
	}

	/** The dashboard notice: how many, at which source, and why; cleared when there are none. */
	public static function report(): void {
		if ( ! class_exists( '\MMI_Notifications' ) ) {
			return;
		}
		$products = array_diff_key( self::products(), array_flip( Exclusions::ids() ) ); // as the list it links to
		if ( ! $products ) {
			\MMI_Notifications::resolve( 'mmi-data-pipeline', self::NOTICE );
			return;
		}
		$n       = count( $products );
		$sources = self::sources();
		$per     = [];
		foreach ( $products as $skus ) {
			foreach ( array_keys( $skus ) as $source ) {
				$per[ $source ] = ( $per[ $source ] ?? 0 ) + 1;
			}
		}
		arsort( $per );
		$causes = [
			/* translators: %s: number of products */
			'off'       => __( '%s: the stock sync is off (Catalog Maintenance)', 'mmi-data-pipeline' ),
			/* translators: %s: number of products */
			'source'    => __( '%s: the stock sync doesn’t cover their source', 'mmi-data-pipeline' ),
			/* translators: %s: number of products */
			'tag'       => __( '%s: no Distribution tag, which is how the sync finds a source’s products', 'mmi-data-pipeline' ),
			/* translators: %s: number of products */
			'canonical' => __( '%s: an empty “canonical” field, which the sync takes for a duplicate', 'mmi-data-pipeline' ),
		];
		$blind  = self::unwatched();
		\MMI_Notifications::notify(
			[
				'source'   => 'mmi-data-pipeline',
				'key'      => self::NOTICE,
				'severity' => 'warning',
				/* translators: %s: number of products */
				'title'    => sprintf( _n( '%s product for sale is gone from its source', '%s products for sale are gone from their source', $n, 'mmi-data-pipeline' ), number_format_i18n( $n ) ),
				'body'     => __( 'They are in stock here, but their source no longer lists them, so an order may not be filled.', 'mmi-data-pipeline' )
					. ' ' . implode( ', ', array_map( static fn( $s, $c ) => ( $sources[ $s ]['label'] ?? $s ) . ': ' . number_format_i18n( $c ), array_keys( $per ), $per ) ) . '.'
					. ( $blind ? "\n\n" . __( 'Why they weren’t caught. Products in stock that the stock sync can never set out of stock:', 'mmi-data-pipeline' ) . "\n" . implode( "\n", array_map( static fn( $why, $c ) => '- ' . sprintf( $causes[ $why ], number_format_i18n( $c ) ), array_keys( $blind ), $blind ) ) : '' )
					. "\n\n" . __( 'Nothing was changed. The list is in Needs a decision.', 'mmi-data-pipeline' ),
				'url'      => add_query_arg( 'wb_kind', rawurlencode( 'key:' . self::KEY ), Module::workbench_url( [ 'sec' => 'decide' ] ) ),
			]
		);
	}
}
