<?php
/**
 * Products for sale here that no feed lists any more, and that Feed sync was kept from setting out of stock.
 *
 * What a feed lists and which products have left every feed that supplied them is Supplier_Feeds' answer. Catalog
 * upkeep's Feed sync acts on it every run; this reports only the products it couldn't act on, each with the reason
 * (owner, 2026-12-20). A product gone with no reason isn't listed: the next run takes it out of stock. Shown as Needs a
 * decision's "Gone from its source" (Waiting, Issues) and as one notice on the MMI dashboard, which clears itself.
 *
 * Reasons (why()), the same checks MMI_Pipeline_Catalog_Updater::sync_supplier_feed_public() makes:
 *   review   held for the owner's review (Supplier_Feeds::held()): gone and in stock when Feed sync first covered every
 *            feed. The one alert with a fix, Set out of stock.
 *   kept     Force In Stock is set on it
 *   grouped  it belongs to a canonical group, whose main listing decides its stock
 *   off      Catalog upkeep is switched off
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

use MannMade\DataPipeline\Catalog\Catalog_Phase_Runner;
use MannMade\DataPipeline\Catalog\Supplier_Feeds;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LeftSource {

	const KEY    = 'left_source'; // Waiting's and Issues' key
	const NOTICE = 'left-source';
	const FIX    = 'stock:out';   // the review alert's one-click fix (Issues::fix_action())

	/** Why Feed sync left a gone product in stock: an alert of its own beside "Gone from its source". reason => [ label, what it means ]. */
	const WHY = [
		'review'  => [ 'Waiting for your review', 'Feed sync held this product back for you to look at: it was in stock and gone from its source when Feed sync started covering every supplier feed. Set it out of stock here. To keep it on sale, set Force In Stock on it first.' ],
		'kept'    => [ 'Force In Stock is set', 'Force In Stock is set on this product, on the product itself or by a standing rule, so Feed sync leaves it in stock. Clear it if the product is gone.' ],
		'grouped' => [ 'Part of a canonical group', 'This product belongs to a canonical group, so its stock follows the group’s main listing, not its own feed.' ],
		'off'     => [ 'Catalog upkeep is off', 'Catalog upkeep is switched off, so Feed sync doesn’t run and nothing takes a product out of stock when its source drops it.' ],
	];

	/** Refreshes the notice with the daily product run. */
	public static function register_hooks(): void {
		add_action( Generator::DAILY_HOOK, [ __CLASS__, 'report' ], 20 );
	}

	/**
	 * Gone products that are published and in stock now.
	 *
	 * @param int[]|null $only Just these products, or all.
	 * @return array<int,array<string,string>> id => source id => its key there
	 */
	public static function products( ?array $only = null ): array {
		$gone = Supplier_Feeds::gone();
		if ( $only !== null ) {
			$gone = array_intersect_key( $gone, array_flip( array_map( 'intval', $only ) ) );
		}
		return $gone ? array_intersect_key( $gone, array_flip( Supplier_Feeds::gone_in_stock() ) ) : [];
	}

	/**
	 * Of those, the ones Feed sync couldn't set out of stock, with the reason.
	 *
	 * @param int[]|null $only
	 * @return array<int,string> id => reason (a WHY key)
	 */
	private static function blocked( ?array $only = null ): array {
		global $wpdb;
		$ids = array_keys( self::products( $only ) );
		if ( ! $ids ) {
			return [];
		}
		if ( ! Catalog_Phase_Runner::is_enabled() ) {
			return array_fill_keys( $ids, 'off' );
		}
		$review  = array_flip( Supplier_Feeds::held() );
		$grouped = ( new \MMI_Pipeline_Catalog_Updater() )->associated_ids_public();
		$kept    = [];
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) { // audit-ok: one query per 1,000 products
			$in   = implode( ',', array_map( 'intval', $chunk ) );
			$kept = array_merge( $kept, $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_mmi_stock_override' AND meta_value = 'force_instock' AND post_id IN ({$in})" ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in joins ints
		}
		$kept = array_flip( array_map( 'intval', $kept ) );
		$out  = [];
		foreach ( $ids as $id ) {
			$why = isset( $grouped[ $id ] ) ? 'grouped' : ( isset( $review[ $id ] ) ? 'review' : ( isset( $kept[ $id ] ) ? 'kept' : '' ) );
			if ( $why !== '' ) {
				$out[ $id ] = $why;
			}
		}
		return $out;
	}

	/** Each product's waiting keys: gone, and why Feed sync left it. @param int[]|null $only @return array<int,string[]> */
	public static function keys( ?array $only = null ): array {
		return array_map( static fn( $why ) => [ self::KEY, self::KEY . '_' . $why ], self::blocked( $only ) );
	}

	/** How a key of keys() reads as a badge, null for any other. @return array{0:string,1:string}|null label, tone */
	public static function label( string $key ): ?array {
		if ( $key === self::KEY ) {
			return [ 'Gone from its source', 'error' ];
		}
		$why = str_starts_with( $key, self::KEY . '_' ) ? self::WHY[ substr( $key, strlen( self::KEY ) + 1 ) ] ?? null : null;
		return $why ? [ $why[0], 'warning' ] : null;
	}

	/** Each product's alerts. Only "Waiting for your review" has a fix. @param int[] $ids @return array<int,array<int,array>> */
	public static function issues( array $ids ): array {
		$out = [];
		foreach ( self::blocked( $ids ) as $id => $why ) {
			$out[ $id ][] = Issues::normalize(
				[
					'key'   => self::KEY,
					'label' => 'Gone from its source',
					'tone'  => 'error',
					'help'  => 'In stock here, but no feed that supplied it lists it any more, so an order may not be filled. Feed sync didn’t set it out of stock: the alert beside this one says why.',
					'fixes' => [],
					'told'  => true,
				]
			);
			$out[ $id ][] = Issues::normalize(
				[
					'key'   => self::KEY . '_' . $why,
					'label' => self::WHY[ $why ][0],
					'tone'  => 'warning',
					'help'  => self::WHY[ $why ][1],
					'fixes' => $why === 'review' ? [ [ 'kind' => 'action', 'action' => self::FIX, 'label' => 'Set out of stock', 'primary' => true ] ] : [],
					'told'  => true,
				]
			);
		}
		return $out;
	}

	/** The review fix for one product: off sale the way Feed sync does it, logged for Recent changes, out of the hold. */
	public static function set_out( int $id ): array {
		$status = get_post_meta( $id, '_stock_status', true );
		$qty    = get_post_meta( $id, '_stock', true );
		( new \MMI_Pipeline_Catalog_Updater() )->mark_out_of_stock_public( [ $id ] );
		Write::logged( $id, '_stock_status', $status === '' ? null : (string) $status, 'product-issue-fixes' );
		Write::logged( $id, '_stock', $qty === '' ? null : (string) $qty, 'product-issue-fixes' );
		Supplier_Feeds::release( [ $id ] );
		return [ 'message' => 'Set out of stock. Feed sync keeps it that way while no feed lists it.' ];
	}

	/** The dashboard notice: how many, at which source, and why; cleared when there are none. */
	public static function report(): void {
		if ( ! class_exists( '\MMI_Notifications' ) ) {
			return;
		}
		$blocked = array_diff_key( self::blocked(), array_flip( Exclusions::ids() ) ); // as the list it links to
		if ( ! $blocked ) {
			\MMI_Notifications::resolve( 'mmi-data-pipeline', self::NOTICE );
			return;
		}
		$n       = count( $blocked );
		$sources = Supplier_Feeds::sources();
		$per     = [];
		foreach ( array_intersect_key( self::products(), $blocked ) as $skus ) {
			foreach ( array_keys( $skus ) as $source ) {
				$per[ $source ] = ( $per[ $source ] ?? 0 ) + 1;
			}
		}
		arsort( $per );
		$why = array_count_values( $blocked );
		arsort( $why );
		\MMI_Notifications::notify(
			[
				'source'   => 'mmi-data-pipeline',
				'key'      => self::NOTICE,
				'severity' => 'warning',
				/* translators: %s: number of products */
				'title'    => sprintf( _n( '%s product for sale is gone from its source', '%s products for sale are gone from their source', $n, 'mmi-data-pipeline' ), number_format_i18n( $n ) ),
				'body'     => __( 'They are in stock here, but no feed that supplied them lists them any more, so an order may not be filled.', 'mmi-data-pipeline' )
					. ' ' . implode( ', ', array_map( static fn( $s, $c ) => ( $sources[ $s ]['label'] ?? $s ) . ': ' . number_format_i18n( $c ), array_keys( $per ), $per ) ) . '.'
					. "\n\n" . __( 'Why Feed sync left them in stock:', 'mmi-data-pipeline' ) . "\n"
					. implode( "\n", array_map( static fn( $w, $c ) => '- ' . self::WHY[ $w ][0] . ': ' . number_format_i18n( $c ), array_keys( $why ), $why ) )
					. "\n\n" . __( 'The list is in Needs a decision.', 'mmi-data-pipeline' ),
				'url'      => add_query_arg( 'wb_kind', rawurlencode( 'key:' . self::KEY ), Module::workbench_url( [ 'sec' => 'decide' ] ) ),
			]
		);
	}
}
