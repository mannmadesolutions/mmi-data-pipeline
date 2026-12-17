<?php
/**
 * The ways to buy one product, on the one maker page they share (owner 2026-12-16: "the user needs to be able to
 * bulk/quickly confirm and set product data for common elements … and set product meta/parameters which are unique").
 *
 * A group is the products on a page with the same name, version and edition once how they are sold is left out
 * ("Suite 7", "Suite 7 Bundle (Update from Suite 6)"). A person confirms it once (GROUP_META on each product): the page is
 * then each one's own page, and SharedPages reads them as one product sold several ways.
 *
 * What they share (PARTS) is set for all of them from one source: the page, or the one of them that has the most of it.
 * Nothing a product has is replaced by a copy: a part is copied where there is none. Pictures are the exception (owner
 * 2026-12-16): one set, in one order, can be given to all of them in place of theirs ('same'), or the ones each lacks added.
 * What sets them apart is OfferFacts'.
 *
 * A write (start()) runs in the background, product by product (run()), each recorded by FillRun, so one Undo takes all
 * of it back where it is still as the write left it.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PageGroups {

	const GROUP_META = '_mmpt_page_group';       // { url, key, was_ok, by, at }: a person said the page's group is one product
	const RUNS       = 'mmpt_page_group_runs';   // option: the last writes, run => record
	const RUNS_KEPT  = 40;
	const STALL_S    = 600;                      // a write that says nothing this long didn't finish
	const SOURCE     = 'product-extension';      // the change log's writer (Write::SOURCES)
	/** Words one way to buy a product carries and another leaves out. Only a person's yes makes such products one. */
	const LOOSE      = [ 'bundle', 'collection', 'software', 'plugin', 'plugins', 'virtual', 'instrument', 'instruments' ];
	/** The parts the group shares, as ProductPreview names them → label. */
	const PARTS      = [ 'description' => 'Description', 'pictures' => 'Pictures', 'requirements' => 'System requirements', 'features' => 'Features', 'manual' => 'Manuals', 'videos' => 'Videos', 'audio' => 'Audio demos' ];
	const OS         = [ 'mac' => 'requirements_mac', 'windows' => 'requirements_windows', 'linux' => 'requirements_linux' ];

	/* ── Which products are one ─────────────────────────────────────────── */

	/**
	 * The groups of two or more on a page, the largest first. $urls: the page's address in each form its products store it
	 * (LiveMapper::same_page()); each form's products are read together (SharedPages), so a group is within one.
	 * @param string[] $urls
	 * @return array<int,array{key:string,url:string,name:string,ids:int[],names:string[],confirmed:bool}>
	 */
	public static function on( array $urls ): array {
		$out = array_merge( [], ...array_map( static fn( $u ) => self::of( (string) $u ), array_values( $urls ) ) );
		usort( $out, static fn( $a, $b ) => count( $b['ids'] ) <=> count( $a['ids'] ) );
		return $out;
	}

	/** The groups among the products that store the page as $url. */
	private static function of( string $url ): array {
		$by = [];
		foreach ( SharedPages::members( $url ) as $m ) {
			if ( ! isset( $m['stem'] ) ) {
				return []; // one product: no groups
			}
			$core = SharedPages::stem( (string) preg_replace( '/\b(?:' . implode( '|', self::LOOSE ) . ')\b/i', ' ', $m['name'] ), $m['brand'] );
			$mark = preg_match_all( '/\b[a-z]-[a-z]+/i', $m['name'], $x ) ? strtolower( implode( ' ', $x[0] ) ) : ''; // "K-Pop Voices" isn't "Pop Voices": a name's one-letter words aren't in its stem
			$by[ strtolower( $m['brand'] ) . '|' . $mark . '|' . ( $core !== '' ? $core : $m['stem'] ) . '|' . $m['version'] . '|' . $m['edition'] ][] = $m;
		}
		$out = [];
		foreach ( $by as $k => $ms ) {
			if ( count( $ms ) < 2 ) {
				continue;
			}
			$key   = substr( md5( $url . '|' . $k ), 0, 10 );
			$names = array_values( array_unique( array_column( $ms, 'name' ) ) );
			usort( $names, static fn( $a, $b ) => strlen( $a ) <=> strlen( $b ) );
			$out[] = [
				'key'       => $key,
				'url'       => $url,
				'name'      => self::common( $names ),
				'ids'       => array_column( $ms, 'id' ),
				'names'     => $names,
				'confirmed' => ! array_filter( $ms, static fn( $m ) => $m['group'] !== $key ),
			];
		}
		return $out;
	}

	/** What every name in a group has: "Suite 7" of "Suite 7" and "Suite 7 Bundle", a cable without its length. @param string[] $names */
	private static function common( array $names ): string {
		$words = array_map( static fn( $n ) => (array) preg_split( '/\s+/u', $n, -1, PREG_SPLIT_NO_EMPTY ), $names );
		$all   = count( $words ) > 1 ? array_uintersect( ...array_merge( $words, [ static fn( $a, $b ) => strcasecmp( $a, $b ) ] ) ) : $words[0];
		return count( $all ) > 1 ? rtrim( implode( ' ', $all ), ' (,-' ) : $names[0];
	}

	/** The group a person said product $id is in on page $url ('' none). */
	public static function set_on( int $id, string $url ): string {
		$m = get_post_meta( $id, self::GROUP_META, true );
		return is_array( $m ) && ( $m['url'] ?? '' ) === $url ? (string) ( $m['key'] ?? '' ) : '';
	}

	/** A person says the page is the page of all of $g's products, and they are one product; or takes it back. */
	public static function confirm( array $g, bool $on ): void {
		$url = $g['url'];
		foreach ( $g['ids'] as $id ) {
			$was = get_post_meta( $id, self::GROUP_META, true );
			if ( $on ) {
				if ( self::set_on( $id, $url ) === $g['key'] ) {
					continue; // said before
				}
				update_post_meta( $id, self::GROUP_META, [ 'url' => $url, 'key' => $g['key'], 'was_ok' => (string) get_post_meta( $id, ExtBridge::PAGE_OK, true ), 'by' => get_current_user_id(), 'at' => current_time( 'mysql', true ) ] );
				update_post_meta( $id, ExtBridge::PAGE_OK, $url );
				UrlFinder::approve_same( $id, $url );
			} elseif ( is_array( $was ) ) {
				delete_post_meta( $id, self::GROUP_META );
				if ( (string) get_post_meta( $id, ExtBridge::PAGE_OK, true ) === $url && ( $was['was_ok'] ?? '' ) !== $url ) {
					delete_post_meta( $id, ExtBridge::PAGE_OK );
				}
			}
		}
		SharedPages::forget();
		SiteGaps::relations_changed( $url ); // what each reads from the page may have changed; nothing is read or written here
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_page.group', [ 'object_type' => 'vendor_page', 'object_id' => mb_substr( $url, 0, 100 ), 'details' => [ 'confirmed' => $on, 'products' => $g['ids'] ] ] );
		}
	}

	/* ── What they share ────────────────────────────────────────────────── */

	/**
	 * Each shared part over the group's products: what they have, and where it can come from.
	 * @param int[] $ids
	 * @return array{plans:array<int,array>,parts:array<string,array{have:array<int,int>,sources:array<string,int[]>,review:int[],holder:int,waiting:int}>}
	 *         sources: 'page', 'copy' or (pictures) 'same' → the products it would change; holder: the product a copy is taken from.
	 */
	public static function shared( string $host, array $ids ): array {
		$plans = [];
		foreach ( $ids as $id ) {
			$p = ProductPreview::plan( $host, $id, true );
			if ( $p && $p['skip'] === '' ) {
				$plans[ $id ] = $p;
			}
		}
		$writes = array_map( [ ProductPreview::class, 'writes' ], $plans );
		$parts  = [];
		foreach ( array_keys( self::PARTS ) as $k ) {
			$have = array_map( static fn( $p ) => self::size( $k, (array) ( $p['fields'][ $k ] ?? [] ) ), $plans );
			$page = array_keys( array_filter( $writes, static fn( $w ) => isset( $w[ $k ] ) ) );
			$sent = $k === 'description' ? self::in_review( $page, $plans ) : []; // proposed already: a person decides there
			$page = array_values( array_diff( $page, $sent ) );
			if ( ! $page && ! $sent && ! array_filter( $have ) ) {
				continue; // none has it and the page gives none: nothing to set for all
			}
			$most   = $have ? (int) array_search( max( $have ), $have, true ) : 0; // audit-ok: seven parts, over the few ways to buy one product
			$copy   = $most && $have[ $most ] > 0 ? array_values( array_filter( array_keys( $have ), static fn( $id ) => $id !== $most && self::lacks( $k, $id, $have[ $id ], $most ) ) ) : [];
			$same   = $k === 'pictures' && $most ? array_values( array_filter( array_keys( $plans ), static fn( $id ) => self::pictures_of( $plans[ $id ] ) !== self::pictures_of( $plans[ $most ] ) ) ) : [];
			$parts[ $k ] = [
				'have'    => $have,
				'sources' => array_filter( [ 'same' => $same, 'page' => $page, 'copy' => $copy ] ),
				'review'  => array_values( array_filter( $page, static fn( $id ) => $writes[ $id ][ $k ] === 'review' ) ),
				'holder'  => $most,
				'waiting' => count( $sent ),
			];
		}
		return [ 'plans' => $plans, 'parts' => $parts ];
	}

	/** A planned product's pictures, in order. @return int[] */
	public static function pictures_of( array $plan ): array {
		return array_map( 'intval', array_column( (array) ( $plan['fields']['pictures']['current']['images'] ?? [] ), 'id' ) );
	}

	/** The products whose page description is in Review already, word for word. @param int[] $ids @return int[] */
	private static function in_review( array $ids, array $plans ): array {
		if ( ! $ids ) {
			return [];
		}
		global $wpdb;
		$ids = array_map( 'intval', array_values( $ids ) );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out = [];
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, proposed_value FROM ' . Enrichment::table() . " WHERE kind = 'content' AND status = 'proposed' AND product_id IN ({$in})", ...$ids ), ARRAY_A ) as $x ) { // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders only; the table name is Enrichment's
			if ( Descriptions::plain( (string) $x['proposed_value'] ) === Descriptions::plain( (string) ( $plans[ (int) $x['product_id'] ]['raw']['description'] ?? '' ) ) ) {
				$out[] = (int) $x['product_id'];
			}
		}
		return $out;
	}

	/** How much of a part a product has: characters of text, else how many. */
	private static function size( string $part, array $f ): int {
		$c = (array) ( $f['current'] ?? [] );
		if ( $part === 'description' ) {
			return (int) ( $c['chars'] ?? mb_strlen( Descriptions::plain( (string) ( $c['html'] ?? '' ) ) ) );
		}
		if ( $part === 'pictures' ) {
			return count( (array) ( $c['images'] ?? [] ) );
		}
		return $part === 'requirements' ? count( array_filter( array_intersect_key( $c, self::OS ) ) ) : count( array_filter( (array) ( $c['items'] ?? [] ) ) );
	}

	/** A copy from $holder would give product $id something: the part where it has none (and no lock), or pictures it lacks. */
	private static function lacks( string $part, int $id, int $have, int $holder ): bool {
		if ( $part === 'pictures' ) {
			return (bool) self::missing_pictures( $id, $holder );
		}
		if ( $part === 'description' ) {
			return $have < Enrichment::THIN_CHARS && ! self::locked( $id, 'post_content' );
		}
		return $have === 0 && ! array_filter( self::concepts( $part ), static fn( $c ) => self::locked( $id, \MMI_Product_Content_Registry::canonical_key( $c ) ) );
	}

	private static function locked( int $id, string $key ): bool {
		return class_exists( 'MMI_Pipeline_Field_Locks' ) && \MMI_Pipeline_Field_Locks::is_locked( $id, $key );
	}

	/** The content registry's names for a part. @return string[] */
	private static function concepts( string $part ): array {
		return $part === 'requirements' ? array_values( self::OS ) : [ VendorMaps::FILLS[ $part ] ];
	}

	/** $holder's pictures product $id doesn't have: not the same file, not the same picture, and none a person took off it. @return int[] */
	public static function missing_pictures( int $id, int $holder ): array {
		$mine  = Pictures::current( $id );
		$rules = PictureChoices::for_product( $id );
		$fps   = array_filter( array_map( [ PictureMatch::class, 'of_attachment' ], $mine ) );
		$out   = [];
		foreach ( array_diff( Pictures::current( $holder ), $mine ) as $att ) {
			$fp = PictureMatch::of_attachment( $att );
			if ( PictureChoices::match( $rules, [ 'att' => $att, 'fp' => $fp ], 'veto' ) ) {
				continue;
			}
			foreach ( $fp ? $fps : [] as $have ) {
				if ( PictureMatch::relation( $have, $fp )[0] === 'same' ) {
					continue 2;
				}
			}
			$out[] = (int) $att;
			if ( $fp ) {
				$fps[] = $fp;
			}
		}
		return $out;
	}

	/* ── Writing it ─────────────────────────────────────────────────────── */

	/**
	 * Starts a write. $todo: part → { from: page|copy|same, holder, ids, review, set }, as the review showed it; $facts: product → changed
	 * OfferFacts fields, saved at once. @return array|\WP_Error the run's record
	 */
	public static function start( array $g, array $todo, array $facts ) {
		$url  = $g['url'];
		$now  = self::last( $g );
		if ( $now && $now['state'] === 'running' ) {
			return new \WP_Error( 'mmpt_group', 'A write to these products is under way.', [ 'status' => 409 ] );
		}
		$undo = [];
		foreach ( $facts as $id => $fields ) {
			$u = apply_filters( 'mmpt_offer_facts_save', null, (int) $id, $fields );
			if ( is_wp_error( $u ) || $u === null ) {
				foreach ( $undo as $done => $x ) {
					apply_filters( 'mmpt_offer_facts_undo', false, $done, $x );
				}
				return is_wp_error( $u ) ? $u : new \WP_Error( 'mmpt_group', 'This store has nowhere to keep what a customer must own, so nothing was written.', [ 'status' => 409 ] );
			}
			$undo[ (int) $id ] = $u;
		}
		$ids = array_values( array_unique( array_merge( [], ...array_values( array_column( $todo, 'ids' ) ) ) ) );
		$run = gmdate( 'YmdHis' ) . '-' . wp_generate_password( 4, false, false );
		$rec = [ 'run' => $run, 'url' => $url, 'key' => $g['key'], 'state' => $ids ? 'running' : 'done', 'todo' => $todo, 'left' => $ids, 'of' => count( $ids ), 'wrote' => 0, 'facts' => $undo, 'errors' => [], 'user' => get_current_user_id(), 'at' => time(), 'touched' => time() ];
		self::keep( $rec );
		if ( $ids && ! Scraper::spawn( 'mmpt maps write-group ' . $run, 'maps-runner.log' ) ) {
			foreach ( $undo as $id => $x ) {
				apply_filters( 'mmpt_offer_facts_undo', false, $id, $x );
			}
			self::keep( [ 'state' => 'error', 'facts' => [] ] + $rec );
			return new \WP_Error( 'mmpt_group', 'The writer could not be started, so nothing was written.', [ 'status' => 500 ] );
		}
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'vendor_page.group_write', [ 'object_type' => 'vendor_page', 'object_id' => mb_substr( $url, 0, 100 ), 'details' => [ 'run' => $run, 'parts' => array_map( static fn( $t ) => [ $t['from'], count( $t['ids'] ) ], $todo ), 'facts' => array_keys( $facts ) ] ] );
		}
		return $rec;
	}

	/** The background writer: the run's products one by one, until $budget seconds are used (0: all). @return array{more:bool} */
	public static function run( string $run, int $budget = 0 ): array {
		$rec = self::runs()[ $run ] ?? null;
		if ( ! $rec || $rec['state'] !== 'running' ) {
			return [ 'more' => false ];
		}
		wp_set_current_user( (int) $rec['user'] );
		$host = VendorMaps::host( $rec['url'] );
		$end  = $budget ? time() + $budget : PHP_INT_MAX;
		while ( $rec['left'] && time() < $end ) {
			$id = (int) array_shift( $rec['left'] );
			try {
				$rec['wrote'] += self::write_one( $run, $host, $id, $rec['todo'] ) ? 1 : 0;
			} catch ( \Throwable $e ) {
				$rec['errors'][] = $id;
				Module::warn( 'A product in a group write failed', [ 'product_id' => $id, 'run' => $run, 'error' => $e->getMessage() ] );
			}
			$rec['touched'] = time();
			$rec['state']   = $rec['left'] ? 'running' : 'done';
			self::keep( $rec );
		}
		return [ 'more' => (bool) $rec['left'] ];
	}

	/** One product: the parts copied to it, then the parts its page gives. @return bool something was written */
	private static function write_one( string $run, string $host, int $id, array $todo ): bool {
		if ( ProductPreview::skip( $id ) !== '' ) {
			return false; // left alone since the review
		}
		$before = ProductPreview::snapshot( $id );
		$fields = [];
		$page   = [];
		foreach ( $todo as $part => $t ) {
			// audit-ok: loop is the few parts of one write; haystack is one group's products
			if ( ! in_array( $id, $t['ids'], true ) ) {
				continue;
			}
			if ( $t['from'] === 'page' ) {
				$page[] = $part;
			} elseif ( $t['from'] === 'same' ) {
				Pictures::pick( $id, $t['set'], (string) get_post_meta( $id, 'vendor_product_url', true ), 'keep' );
				Pictures::write_picked( $id, true ); // recorded in the picture ledger, which the snapshots below compare
			} else {
				$fields += self::copy( $part, (int) $t['holder'], $id );
			}
		}
		if ( $page && ProductPreview::browser_copy( $host, $id ) ) {
			ProductPreview::write( $host, $id, $page );
		}
		$c = ProductPreview::changes( $before, ProductPreview::snapshot( $id ) ) + [ 'fields' => $fields, 'source' => self::SOURCE ];
		foreach ( array_keys( $fields ) as $f ) {
			$c['wrote'][] = $f === 'post_content' ? 'description' : 'pictures';
		}
		$c['wrote'] = array_values( array_unique( $c['wrote'] ) );
		FillRun::record( $host, $run, $id, $c );
		return (bool) $c['wrote'];
	}

	/**
	 * Copies a part from one product of the group to another that lacks it.
	 * @return array<string,array{was:mixed,now:mixed}> the post fields and picture meta changed (the registry's are in the snapshot)
	 */
	private static function copy( string $part, int $from, int $to ): array {
		if ( $part === 'pictures' ) {
			$add = self::missing_pictures( $to, $from );
			if ( ! $add ) {
				return [];
			}
			$has = Pictures::current( $to );
			$all = array_merge( $has, $add );
			$set = [ '_product_image_gallery' => implode( ',', array_slice( $all, 1 ) ) ] + ( $has ? [] : [ '_thumbnail_id' => $all[0] ] );
		} elseif ( $part === 'description' ) {
			$text = (string) get_post_field( 'post_content', $from, 'raw' );
			if ( $text === '' || mb_strlen( Descriptions::plain( (string) get_post_field( 'post_content', $to, 'raw' ) ) ) >= Enrichment::THIN_CHARS ) {
				return [];
			}
			$set = [ 'post_content' => $text ];
		} else {
			foreach ( self::concepts( $part ) as $c ) {
				$v = \MMI_Product_Content_Registry::canonical_value( $from, $c );
				if ( $v && ! \MMI_Product_Content_Registry::canonical_value( $to, $c ) && \MMI_Product_Content_Registry::store( $to, $c, $v, self::SOURCE ) && class_exists( 'MMI_Pipeline_Field_Locks' ) ) {
					\MMI_Pipeline_Field_Locks::lock( $to, \MMI_Product_Content_Registry::canonical_key( $c ) ); // as a page's fill: an import doesn't take it back
				}
			}
			if ( $part === 'requirements' ) {
				\MMI_Product_Content_Registry::merge_platforms( $to, (array) \MMI_Product_Content_Registry::canonical_value( $from, 'platforms' ), self::SOURCE );
			}
			return [];
		}
		$out = [];
		foreach ( $set as $field => $value ) {
			$was = $field === 'post_content' ? (string) get_post_field( 'post_content', $to, 'raw' ) : ( $field === '_thumbnail_id' ? (int) get_post_thumbnail_id( $to ) : ( metadata_exists( 'post', $to, $field ) ? (string) get_post_meta( $to, $field, true ) : null ) );
			if ( Write::field( $to, $field, $value, self::SOURCE, 'force' )['result'] === 'written' ) { // a person's choice, as accepting a proposal is
				$out[ $field ] = [ 'was' => $was, 'now' => $value ];
			}
		}
		return $out;
	}

	/** Takes the group's last write back: each product's, where it is still as written, and the facts saved with it. @return array{undone:int,kept:int}|\WP_Error */
	public static function undo( array $g ) {
		$rec = self::last( $g );
		if ( ! $rec || ! in_array( $rec['state'], [ 'done', 'stalled' ], true ) ) {
			return new \WP_Error( 'mmpt_group', 'There is no finished write to undo.', [ 'status' => 409 ] );
		}
		$u = FillRun::undo( VendorMaps::host( $g['url'] ), $rec['run'] );
		foreach ( array_keys( $u['items'] ) as $id ) {
			ProductPreview::forget_write( (int) $id ); // its own Undo would offer what is already back
		}
		$facts = 0;
		foreach ( (array) $rec['facts'] as $id => $x ) {
			$facts += apply_filters( 'mmpt_offer_facts_undo', false, (int) $id, $x ) ? 1 : 0;
		}
		self::keep( [ 'state' => 'undone' ] + $rec );
		return [ 'undone' => max( $u['undone'], $facts ), 'kept' => $u['kept'] ];
	}

	/* ── The last writes ────────────────────────────────────────────────── */

	/** @return array<string,array> */
	private static function runs(): array {
		wp_cache_delete( self::RUNS, 'options' ); // the writer is another process
		return (array) get_option( self::RUNS, [] );
	}

	/** The group's last write; `stalled` when its writer stopped saying anything. */
	public static function last( array $g ): ?array {
		foreach ( array_reverse( self::runs() ) as $r ) {
			if ( $r['key'] === $g['key'] ) { // the key names the page too
				return $r['state'] === 'running' && $r['touched'] < time() - self::STALL_S ? [ 'state' => 'stalled' ] + $r : $r;
			}
		}
		return null;
	}

	private static function keep( array $rec ): void {
		$all                = self::runs();
		$all[ $rec['run'] ] = $rec;
		update_option( self::RUNS, array_slice( $all, -self::RUNS_KEPT, null, true ), false );
	}
}
