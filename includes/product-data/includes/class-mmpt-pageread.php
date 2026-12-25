<?php
/**
 * How far the read of a product's maker page has got, for whoever just set it (owner 2026-12-25: "mmi-wb-drawer should
 * display either spinners or a progress tracker showing that it is fetching the mapped meta"): the Workbench's product
 * drawer follows one product part by part, the MannMade extension's Products and pages sheet follows many.
 *
 * Nothing is read here. The scrape queue (Scraper) reads the page and fills the product, the picture runner (Pictures)
 * takes its pictures; begin() keeps what the product had, so of() can say what the read added.
 *
 * REST (Rest::NS): GET /products/{id}/page-read   { read: of() }
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PageRead {

	const KEY     = 'mmpt_page_read_';     // transient per product: what it had when its page was set (begin())
	const FOLLOW  = 2 * HOUR_IN_SECONDS;   // a busy server's queue can take this long
	const SHOWN_S = 15 * MINUTE_IN_SECONDS; // a finished read still shows what it added
	/** The parts a read can bring, in the order the drawer lists them (labels: VendorMaps::FIELDS). */
	const PARTS   = [ 'description', 'pictures', 'features', 'requirements', 'manual', 'videos', 'audio' ];
	/** Picture runner modes in which a waiting product isn't about to be reached. */
	const HELD    = [ 'paused', 'limit', 'stopped' ];

	public static function register_hooks(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
	}

	public static function routes(): void {
		register_rest_route(
			Rest::NS,
			'/products/(?P<id>\d+)/page-read',
			[
				'methods'             => 'GET',
				'permission_callback' => static fn() => current_user_can( Rest::CAP ),
				'args'                => [ 'id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ] ],
				'callback'            => static fn( \WP_REST_Request $r ) => rest_ensure_response( [ 'read' => self::of( (int) $r['id'] ) ] ),
			]
		);
	}

	/** Product $id's page was just set and is about to be queued: keep what it has now. */
	public static function begin( int $id ): void {
		set_transient( self::KEY . $id, [ 'at' => time(), 'before' => ProductPreview::snapshot( $id ) ], self::FOLLOW );
	}

	/**
	 * The read of product $id's page, or null when none is under way or was finished lately.
	 *
	 * @return array{state:string,ahead:int,busy:bool,result:?array{kind:string,word:string},host:string,note:string,parts:array<int,array{key:string,label:string,state:string,word:string,mapped:bool}>}|null
	 *         state waiting | reading | pictures | done; a part's state wait | added | review | has | none | held
	 */
	public static function of( int $id ): ?array {
		$rec = get_transient( self::KEY . $id );
		$row = Scraper::queue_rows( [ $id ] )[ $id ] ?? null;
		if ( ! is_array( $rec ) && ( ! $row || $row['done_at'] ) ) {
			return null;
		}
		if ( $row && $row['done_at'] && strtotime( $row['done_at'] . ' UTC' ) < time() - self::SHOWN_S ) {
			return null;
		}
		$url    = (string) get_post_meta( $id, 'vendor_product_url', true );
		$host   = VendorMaps::host( $url );
		$map    = VendorMaps::get( $host );
		$mapped = $map ? array_flip( VendorMaps::with_editor_map( $host, static fn() => VendorMaps::mapped_parts( $url ) ) ) : [];
		$out    = [ 'state' => 'done', 'ahead' => 0, 'busy' => false, 'result' => null, 'host' => $host, 'note' => '', 'parts' => [] ];
		if ( $row && ! $row['done_at'] ) {
			Scraper::ensure();
			$out['state'] = $row['started_at'] ? 'reading' : 'waiting';
			$out['ahead'] = $row['started_at'] ? 0 : Scraper::ahead_of( $row );
			$out['busy']  = PageStore::server_busy();
			$out['parts'] = array_map( static fn( $k ) => self::part( $k, 'wait', '', $mapped ), self::PARTS );
			return $out;
		}
		$out['result'] = self::result( $id, $row );
		if ( ! in_array( $row['result'] ?? '', [ 'ok', 'no_copy' ], true ) ) {
			return $out; // nothing was read: the result says why, and no part is claimed
		}
		$wrote  = array_flip( is_array( $rec ) ? ProductPreview::changes( (array) $rec['before'], ProductPreview::snapshot( $id ) )['wrote'] : [] );
		$held   = ProductPreview::parts_held( $id );
		$waits  = array_flip( Waiting::map( [ $id ] )[ $id ] ?? [] );
		$in_use = array_flip( VendorMaps::mapped_parts( $url ) );
		$draft  = false;
		foreach ( self::PARTS as $k ) {
			[ $state, $word ] = match ( true ) {
				isset( $wrote[ $k ] ) => [ 'added', 'Added' ],
				isset( $waits[ $k ] ) => [ 'review', 'Waiting for your review' ],
				$held[ $k ] ?? false  => [ 'has', 'Has it already' ],
				default               => [ 'none', 'Nothing found on the page' ],
			};
			if ( $k === 'pictures' && $state !== 'added' ) {
				[ $state, $word, $going ] = self::pictures( $id, $state, $word );
				$out['state']             = $going ? 'pictures' : 'done';
			}
			if ( $state === 'none' && isset( $mapped[ $k ] ) && ! isset( $in_use[ $k ] ) ) {
				$word  = 'Picked on the map, not committed yet';
				$draft = true;
			}
			$out['parts'][] = self::part( $k, $state, $word, $mapped );
		}
		if ( $draft ) {
			$out['note'] = sprintf( 'Some of %s’s map isn’t committed yet, so those picks don’t fill products by themselves. Commit the page’s layout in the MannMade extension and they do.', $host );
		}
		return $out;
	}

	/** One line of the tracker. */
	private static function part( string $key, string $state, string $word, array $mapped ): array {
		return [ 'key' => $key, 'label' => VendorMaps::FIELDS[ $key ][0], 'state' => $state, 'word' => $word, 'mapped' => isset( $mapped[ $key ] ) ];
	}

	/**
	 * The product's pictures after its page was read: the picture runner takes them in its own queue.
	 * @return array{0:string,1:string,2:bool} state, word, whether they are still on their way
	 */
	private static function pictures( int $id, string $state, string $word ): array {
		$q  = Pictures::queue_status( [ $id ] );
		$it = ( (array) $q['items'] )[ $id ] ?? null;
		if ( ! $it || ! in_array( $it['status'], [ 'queued', 'working' ], true ) ) {
			return [ $state, $word, false ];
		}
		if ( $it['status'] === 'queued' && in_array( $q['runner']['mode'], self::HELD, true ) ) {
			return [ 'held', trim( 'Queued. The picture runner isn’t taking any now. ' . $q['runner']['note'] ), false ];
		}
		return [ 'wait', $it['ahead'] ? sprintf( 'Queued, %d ahead', $it['ahead'] ) : 'Being taken', true ];
	}

	/**
	 * Where each product's page read stands, for a list of them.
	 * @param int[] $ids
	 * @return array<int,array{state:string,kind:string,word:string}> state waiting | reading | done; kind as the extension's chips
	 */
	public static function progress( array $ids ): array {
		$rows = Scraper::queue_rows( $ids );
		if ( array_filter( $rows, static fn( $r ) => ! $r['done_at'] ) ) {
			Scraper::ensure();
		}
		$out = [];
		foreach ( $ids as $id ) {
			$row = $rows[ $id ] ?? null;
			if ( $row && ! $row['done_at'] ) {
				$out[ $id ] = [ 'state' => $row['started_at'] ? 'reading' : 'waiting', 'kind' => '', 'word' => $row['started_at'] ? 'Reading its page' : 'Waiting to be read' ];
				continue;
			}
			$out[ $id ] = [ 'state' => 'done' ] + self::result( $id, $row );
		}
		return $out;
	}

	/** What a finished read came to, in Maker pages' words. A product with no row was never queued: it is left alone. @return array{kind:string,word:string} */
	private static function result( int $id, ?array $row ): array {
		$res = (string) ( $row['result'] ?? 'skipped' );
		if ( $res === 'skipped' ) {
			return [ 'kind' => 'review', 'word' => get_post_status( $id ) !== 'publish' ? 'Not read: it isn’t published' : 'Not read: Product Data leaves it alone (excluded, or not sold)' ];
		}
		if ( $res === 'no_url' ) {
			return [ 'kind' => 'review', 'word' => 'Not read: it has no page' ];
		}
		[ $word, $badge ] = PageReview::RESULTS[ PageReview::result_of( $res, '', '', '' ) ];
		return [ 'kind' => [ 'success' => 'ok', 'error' => 'missing' ][ $badge ] ?? 'review', 'word' => $word ];
	}
}
