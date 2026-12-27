<?php
/**
 * A page that isn't a maker's (a retailer's) as a backup source for one product (owner 2026-12-17: yes to "a retailer's page
 * as a backup source for pictures and specs, picked by hand"). A person opens the page in Chrome, chooses the product, and
 * takes its pictures (the panel's picker) or the facts they selected on the page: system requirements, specifications.
 *
 * A backup fills what is missing and never replaces a fact the product has. The page's text is never stored, nor the page read
 * by the server, offered as the product's maker page or made a site's role: nothing here touches vendor_product_url or
 * BrandSites. Its address alone can be kept as the product's page elsewhere (PAGE_META, owner 2026-12-26: a product its maker
 * has no page for needs "whatever is available" chosen for it), so the panel can lead back to it. Where each
 * fact came from is kept on the product (META), with what Undo needs. Descriptions aren't taken: the same text as the shop's
 * helps nobody find this store.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BackupSource {

	const META      = '_mmpt_backup_facts'; // part => { url, at, by, was: concept => value, now: concept => value, locked: keys }
	const PAGE_META = '_mmpt_backup_page';  // the address of its page elsewhere
	const PARTS     = [ 'requirements' => 'System requirements', 'specs' => 'Specifications' ];
	const OS        = [ 'mac' => 'requirements_mac', 'windows' => 'requirements_windows', 'linux' => 'requirements_linux' ];
	const OS_NAMES  = [ 'requirements_mac' => 'Mac', 'requirements_windows' => 'Windows', 'requirements_linux' => 'Linux' ];
	const HTML_MAX  = 200000; // bytes of a selection
	const PAIRS_MAX = 80;
	const LABEL_MAX = 80;

	/** The panel's sections: the product to choose, or what can be taken for the one chosen. */
	public static function sections( int $id ): array {
		if ( ! $id ) {
			return [ [ 'title' => 'Use this page as a backup source', 'text' => 'This isn’t a maker’s site. You can still take a product’s pictures or facts from it by hand, when its maker gives none or poor ones.', 'find' => [ 'label' => 'Which product is it for?', 'placeholder' => 'Product name, SKU or #ID' ] ] ];
		}
		$n    = count( Pictures::current( $id ) );
		$rows = [ [ 'label' => 'Pictures', 'value' => $n ? sprintf( '%d now', $n ) : 'None now', 'state' => $n ? '' : 'missing', 'action' => [ 'kind' => 'pictures', 'product' => $id, 'title' => self::title( $id ), 'how' => 'add' ], 'hint' => 'Pick them on this page' ] ];
		$n      = count( (array) \MMI_Product_Content_Registry::canonical_value( $id, 'audio' ) );
		$rows[] = [ 'label' => 'Audio demos', 'value' => $n ? sprintf( '%d now', $n ) : 'None now', 'state' => $n ? '' : 'missing', 'action' => [ 'kind' => 'pictures', 'part' => 'audio', 'product' => $id, 'title' => self::title( $id ), 'how' => 'add' ], 'hint' => 'Pick its SoundCloud demos on this page' ];
		foreach ( self::PARTS as $part => $label ) {
			$now    = self::lines( self::stored( $id, $part ) );
			$rows[] = [ 'label' => $label, 'value' => $now ? mb_strimwidth( implode( ' · ', $now ), 0, 160, '…' ) : 'None now', 'state' => $now ? '' : 'missing', 'action' => [ 'kind' => 'backup', 'part' => $part, 'product' => $id ], 'hint' => 'Take the lines I selected' ];
		}
		return [ [ 'title' => self::title( $id ) . ' · #' . $id, 'rows' => $rows, 'text' => 'Take only what the maker made: its product pictures and its facts, not the shop’s own photos, reviews or text. Facts fill what the product lacks; what it has stays. Its maker page stays as it is.', 'undo' => self::undoable( $id ) ] ];
	}

	/** The product's page elsewhere ('' when none is kept). */
	public static function page( int $id ): string {
		return (string) get_post_meta( $id, self::PAGE_META, true );
	}

	/** Keeps $url, a backup source the caller has checked, as the product's page elsewhere. */
	public static function keep( int $id, string $url ): void {
		update_post_meta( $id, self::PAGE_META, wp_slash( esc_url_raw( $url, [ 'http', 'https' ] ) ) );
	}

	/** The product has no page elsewhere any more; what was taken from it stays. */
	public static function forget( int $id ): void {
		delete_post_meta( $id, self::PAGE_META );
	}

	private static function title( int $id ): string {
		return html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** What was taken and can be put back. */
	private static function undoable( int $id ): array {
		$out = [];
		foreach ( self::kept( $id ) as $part => $k ) {
			$out[] = [ 'text' => sprintf( '%s taken from %s.', self::PARTS[ $part ] ?? $part, BrandSites::host( (string) $k['url'] ) ), 'action' => [ 'id' => 'undo-backup-' . $part, 'label' => 'Undo', 'kind' => 'undo', 'product' => $id, 'what' => 'backup-' . $part ] ];
		}
		return $out;
	}

	/** @return array<string,array> */
	private static function kept( int $id ): array {
		$k = get_post_meta( $id, self::META, true );
		return is_array( $k ) ? array_intersect_key( $k, self::PARTS ) : [];
	}

	/** What the product has of a part: concept => value. */
	private static function stored( int $id, string $part ): array {
		$out = [];
		foreach ( $part === 'specs' ? [ 'specs' ] : array_values( self::OS ) as $concept ) {
			$v = \MMI_Product_Content_Registry::canonical_value( $id, $concept );
			if ( $v ) {
				$out[ $concept ] = $v;
			}
		}
		return $out;
	}

	/** Values as lines a person can compare: "Weight: 2 lb", "Mac: version macOS 13, ram 8". @return string[] */
	private static function lines( array $values ): array {
		$out = [];
		foreach ( $values as $concept => $v ) {
			if ( $concept === 'specs' ) {
				foreach ( (array) $v as $x ) {
					$out[] = ( (string) $x['label'] !== '' ? $x['label'] . ': ' : '' ) . $x['value'];
				}
				continue;
			}
			$words = [];
			foreach ( array_filter( (array) $v ) as $k => $x ) {
				$name    = str_replace( '_', ' ', (string) $k );
				$words[] = str_ends_with( (string) $k, '_required' ) ? $name : $name . ' ' . ( is_array( $x ) ? implode( ', ', array_filter( $x, 'is_scalar' ) ) : $x );
			}
			$out[] = self::OS_NAMES[ $concept ] . ': ' . implode( ', ', $words );
		}
		return $out;
	}

	/**
	 * What the selected lines give the product that it lacks: concept => the value it would have. @return array|\WP_Error
	 */
	public static function read( int $id, string $part, string $html ) {
		$html = trim( $html );
		if ( ! isset( self::PARTS[ $part ] ) || ! class_exists( '\MMI_Product_Content_Registry' ) ) {
			return new \WP_Error( 'mmpt_backup', 'That part can’t be taken from here.' );
		}
		if ( $html === '' || strlen( $html ) > self::HTML_MAX ) {
			return new \WP_Error( 'mmpt_backup', $html === '' ? 'Select the lines on the page first.' : 'That is too much at once. Select only the lines for this part.' );
		}
		$has = self::stored( $id, $part );
		if ( $part === 'specs' ) {
			$pairs = self::pairs( $html );
			if ( ! $pairs ) {
				return new \WP_Error( 'mmpt_backup', 'No specifications in what you selected: select the rows of its table, or lines like “Weight: 2 lb”.' );
			}
			$mine = (array) ( $has['specs'] ?? [] );
			$know = array_flip( array_map( static fn( $p ) => mb_strtolower( (string) $p['label'] ), $mine ) );
			$new  = array_values( array_filter( $pairs, static fn( $p ) => ! isset( $know[ mb_strtolower( $p['label'] ) ] ) ) );
			return $new ? [ 'specs' => array_merge( $mine, $new ) ] : new \WP_Error( 'mmpt_backup', 'The product has all of those specifications already.' );
		}
		$req = PageRequirements::extract( PageRequirements::PICKED . $html );
		$got = [];
		foreach ( self::OS as $os => $concept ) {
			if ( ! empty( $req[ $os ] ) ) {
				$got[ $concept ] = $req[ $os ];
			}
		}
		if ( ! $got ) {
			return new \WP_Error( 'mmpt_backup', 'No system requirements in what you selected: include the lines that name Mac or Windows and the version.' );
		}
		return array_diff_key( $got, $has ) ?: new \WP_Error( 'mmpt_backup', 'The product has requirements for ' . implode( ' and ', array_intersect_key( self::OS_NAMES, $got ) ) . ' already, and a backup source doesn’t replace them.' );
	}

	/** A selection's label and value pairs: table rows, definition lists, else lines with a colon. @return list<array{label:string,value:string}> */
	private static function pairs( string $html ): array {
		$out  = [];
		$add  = static function ( string $label, string $value ) use ( &$out ): void {
			[ $label, $value ] = array_map( static fn( $s ) => trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $s ), " \t\n\r\0\x0B:" ), [ $label, $value ] );
			if ( $label !== '' && $value !== '' && mb_strlen( $label ) <= self::LABEL_MAX && count( $out ) < self::PAIRS_MAX ) {
				$out[ mb_strtolower( $label ) ] ??= [ 'label' => $label, 'value' => $value ];
			}
		};
		$doc  = VendorPage::parse( $html );
		$x    = $doc ? new \DOMXPath( $doc ) : null;
		foreach ( $x ? $x->query( '//tr' ) : [] as $tr ) {
			$cells = $x->query( './th|./td', $tr );
			if ( $cells->length === 2 ) {
				$add( $cells->item( 0 )->textContent, $cells->item( 1 )->textContent );
			}
		}
		foreach ( $x && ! $out ? $x->query( '//dt' ) : [] as $dt ) {
			$dd = $x->query( './following-sibling::*[1][self::dd]', $dt )->item( 0 );
			$dd && $add( $dt->textContent, $dd->textContent );
		}
		foreach ( $out ? [] : PageRequirements::lines( $html ) as $line ) {
			if ( preg_match( '/^[•\-–*\s]*([^:]{2,' . self::LABEL_MAX . '}):\s+(.+)$/u', $line, $m ) ) {
				$add( $m[1], $m[2] );
			}
		}
		return array_values( $out );
	}

	/** Before and after, as the panel's examples show a part. $new: read()'s. */
	public static function example( int $id, string $part, array $new ): array {
		$now = self::stored( $id, $part );
		return [ 'key' => $part, 'label' => self::PARTS[ $part ], 'will' => 'write', 'kind' => 'lines', 'now' => self::lines( $now ), 'after' => self::lines( $new + $now ) ];
	}

	/** Writes read()'s values, locked against imports as a maker's are, and keeps what Undo needs. */
	public static function write( int $id, string $part, array $new, string $url ): void {
		$all  = self::kept( $id );
		$keep = $all[ $part ] ?? [ 'was' => [], 'now' => [], 'locked' => [] ];
		foreach ( $new as $concept => $value ) {
			$was = \MMI_Product_Content_Registry::canonical_value( $id, $concept );
			if ( ! array_key_exists( $concept, $keep['was'] ) || $keep['now'][ $concept ] != $was ) { // phpcs:ignore Universal.Operators.StrictComparisons -- a second helping goes back to before the first; numbers may differ in type only
				$keep['was'][ $concept ] = $was;
			}
			\MMI_Product_Content_Registry::store( $id, $concept, $value, 'product-extension' );
			$keep['now'][ $concept ] = \MMI_Product_Content_Registry::canonical_value( $id, $concept );
			$key                     = \MMI_Product_Content_Registry::canonical_key( $concept );
			if ( class_exists( 'MMI_Pipeline_Field_Locks' ) && ! \MMI_Pipeline_Field_Locks::is_locked( $id, $key ) ) {
				\MMI_Pipeline_Field_Locks::lock( $id, $key );
				$keep['locked'][] = $key;
			}
		}
		$all[ $part ] = [ 'url' => esc_url_raw( $url ), 'at' => current_time( 'mysql', true ), 'by' => get_current_user_id() ] + $keep;
		update_post_meta( $id, self::META, wp_slash( $all ) );
		self::changed( $id, $part );
		if ( class_exists( 'MMI_Audit_Log' ) ) {
			\MMI_Audit_Log::record( 'mmi-admin', 'product_data.backup_source', [ 'object_type' => 'product', 'object_id' => (string) $id, 'details' => [ 'part' => $part, 'host' => BrandSites::host( $url ) ] ] );
		}
	}

	/** Puts a part back as it was before this page's facts, unless it changed since. @return bool all of it */
	public static function undo( int $id, string $part ): bool {
		$all  = self::kept( $id );
		$keep = $all[ $part ] ?? null;
		$ok   = (bool) $keep;
		foreach ( $keep ? $keep['was'] : [] as $concept => $was ) {
			if ( \MMI_Product_Content_Registry::canonical_value( $id, $concept ) != $keep['now'][ $concept ] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- numbers may differ in type only
				$ok = false;
				continue;
			}
			\MMI_Product_Content_Registry::store( $id, $concept, $was, 'product-extension' );
			$key = \MMI_Product_Content_Registry::canonical_key( $concept );
			if ( in_array( $key, $keep['locked'], true ) && class_exists( 'MMI_Pipeline_Field_Locks' ) ) { // audit-ok: at most three keys
				\MMI_Pipeline_Field_Locks::unlock( $id, $key );
			}
		}
		unset( $all[ $part ] );
		$all ? update_post_meta( $id, self::META, wp_slash( $all ) ) : delete_post_meta( $id, self::META );
		self::changed( $id, $part );
		return $ok;
	}

	private static function changed( int $id, string $part ): void {
		if ( $part === 'requirements' ) {
			\MMI_Product_Content_Registry::sync_platforms( $id );
		}
		wc_delete_product_transients( $id );
		Pictures::purge_page( $id );
	}
}
