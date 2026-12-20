<?php
/**
 * Issues a product shows in the Workbench, each with the fixes a person can make right there
 * (owner 2026-11-12: "from the Product Workbench, the user needs to be able to address and fix all
 * issues directly"). One list per product, built from what is live now (no brand, no category, no
 * SKU) and the title composer's flags (what they mean comes from the rule pack: TitleRules::issue()).
 *
 * A fix is one of:
 *   brand    the brand panel: pick a brand, or create one (name, logo, website, support page with
 *            MMI Distributors, description), and
 *            map the supplier's value to it so its other products and future imports get it too
 *   cats     the category panel: pick categories or create one, and map the supplier's value
 *   sku      type a SKU
 *   describe pick the descriptor phrase from the maker's or supplier's copy (word for word)
 *   title    edit the title (the Review table's editor)
 *   image    choose the featured picture in the media library
 *   action   one click, done on the server: `virtual:yes|no`, `add_cat:{term id}`, and
 *            `move_cat:{term id}:{within}`, which puts the product in that category and takes it out of every
 *            other category under {within} (owner 2026-11-13: a product put in Software Bundles leaves Plug-Ins),
 *            `pictures:find`, which queues the product for the picture runner (its suppliers' pictures, then its
 *            maker page's), and `stock:out`, which sets a product Feed sync held for review out of stock (LeftSource)
 *
 * Picture issues (owner 2026-11-13, "identify products without images"): `no_picture` (no featured picture and no
 * gallery) and `picture_error` (the runner failed on it last run), worded from the runner's own record of it.
 *
 * Routes (mmpt/v1, manage_woocommerce): GET /products/{id}/fix-context?kind=brand|cats|describe
 * and POST /products/{id}/fix. An `action` is only run when the product's own issues offer it.
 * POST /products/brand-groups takes several products (an alert's group, the ticked rows) and returns
 * them grouped by the brand value their supplier sends: the brand panel fixes one group at a time,
 * through /products/{first id}/fix with the rest of the group in `also` (owner 2026-12-02: one brand
 * process, choose or create, for one product or all of them).
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Issues {

	/** Live gaps (Store::missing_for()): what they cost, and the fix. */
	const MISSING = [
		'brand'    => [ 'No brand', 'The brand can’t be put first, the brand page doesn’t list it and Reverb won’t list it.', 'brand', 'Set the brand…' ],
		'category' => [ 'No category', 'Only the default category: the rules can’t tell what the product is and shoppers can’t browse to it.', 'cats', 'Set the category…' ],
		'sku'      => [ 'No SKU', 'Without a SKU the supplier’s data can’t be matched to it.', 'sku', 'Add a SKU…' ],
	];

	/** The engine's own flags (BasicTitleRules, Generator); a pack's issue() wins. */
	const ENGINE = [
		'over_length'      => [ 'Too long', 'Longer than search results show (about 70 characters): shorten it.' ],
		'claim_guard'      => [ 'Would drop a claim', 'The rules would take out words the current title promises, so the title is left alone. Edit it yourself.' ],
		'brand_elsewhere'  => [ 'Brand not first', 'The brand is in the title but not at the start.' ],
		'supplier_renamed' => [ 'Supplier renamed it', 'The supplier changed the product’s name since we wrote its title. Accept the new title or edit it.' ],
	];

	/** Stored flags that a live check replaces (the row's no_brand was composed earlier; `missing` is read now). */
	const SUPERSEDED = [ 'no_brand' ];

	/** Registers the REST routes. */
	public static function register_hooks(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
	}

	/** The fix-context, fix and brand-groups routes, all for Product Data admins. */
	public static function routes(): void {
		$admin = static fn() => current_user_can( Rest::CAP );
		$id    = [ 'id' => [ 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ] ];
		register_rest_route( Rest::NS, '/products/(?P<id>\d+)/fix-context', [ 'methods' => 'GET', 'permission_callback' => $admin, 'args' => $id, 'callback' => [ __CLASS__, 'context' ] ] );
		register_rest_route( Rest::NS, '/products/(?P<id>\d+)/fix', [ 'methods' => 'POST', 'permission_callback' => $admin, 'args' => $id, 'callback' => [ __CLASS__, 'fix' ] ] );
		register_rest_route( Rest::NS, '/products/brand-groups', [ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'brand_groups' ] ] );
	}

	/* ── The list ─────────────────────────────────────────────────────────── */

	/**
	 * A proposal row's issues: live gaps first, then its flags, then a shared title.
	 *
	 * @param array    $row     Proposal row (Store::get()), flags already split.
	 * @param string[] $missing Store::missing_for() keys for the product.
	 * @return array<int,array{key:string,label:string,help:string,tone:string,fixes:array}>
	 */
	public static function for_row( array $row, array $missing ): array {
		$id  = (int) $row['product_id'];
		$out = self::for_missing( $missing );
		foreach ( (array) $row['flags'] as $raw ) {
			$raw = (string) $raw;
			if ( $raw === '' ) {
				continue;
			}
			[ $flag, $detail ] = array_pad( explode( ':', $raw, 2 ), 2, '' );
			if ( in_array( $flag, self::SUPERSEDED, true ) ) {
				continue;
			}
			$out[] = self::describe_flag( $flag, $detail, $id ) + [ 'key' => $flag ];
		}
		if ( (int) ( $row['dupes'] ?? 0 ) > 0 ) {
			$n     = (int) $row['dupes'];
			$out[] = [
				'key'   => 'duplicate_title',
				'label' => 'Same title as another',
				'help'  => sprintf( _n( 'One other product would get this exact title. Make them differ, or link them as duplicates.', '%d other products would get this exact title. Make them differ, or link them as duplicates.', $n, 'mmi-data-pipeline' ), $n ),
				'tone'  => 'warning',
				'fixes' => [ self::title_fix() ],
			];
		}
		return array_map( [ __CLASS__, 'normalize' ], $out );
	}

	/** Issues for live gaps alone (the Workbench's results rows have no proposal). */
	public static function for_missing( array $missing ): array {
		$out = [];
		foreach ( $missing as $key ) {
			if ( isset( self::MISSING[ $key ] ) ) {
				[ $label, $help, $kind, $fix ] = self::MISSING[ $key ];
				$out[] = [ 'key' => $key, 'label' => $label, 'help' => $help, 'tone' => 'error', 'fixes' => [ [ 'kind' => $kind, 'label' => $fix, 'primary' => true ] ] ];
			}
		}
		return $out;
	}

	/** A flag as an issue (label, help, tone, fixes): the pack's words first, then the engine's (also Waiting). */
	public static function describe_flag( string $flag, string $detail, int $id ): array {
		$pack = TitleRules::pack()->issue( $flag, $detail, $id );
		if ( $pack ) {
			return $pack;
		}
		if ( isset( self::ENGINE[ $flag ] ) ) {
			[ $label, $help ] = self::ENGINE[ $flag ];
			$fixes            = [ self::title_fix() ];
			if ( $flag === 'brand_elsewhere' ) {
				$fixes[] = [ 'kind' => 'brand', 'label' => 'Change the brand…' ];
			}
			if ( $flag === 'claim_guard' && $detail !== '' ) {
				$help .= ' (' . str_replace( '+', ', ', $detail ) . ')';
			}
			return [ 'label' => $label, 'help' => $help, 'tone' => 'warning', 'fixes' => $fixes ];
		}
		// Nobody described it: say what it is called and let the person edit the title.
		return [ 'label' => ucfirst( str_replace( '_', ' ', $flag ) ), 'help' => $detail !== '' ? str_replace( '+', ', ', $detail ) : '', 'tone' => 'warning', 'fixes' => [ self::title_fix() ] ];
	}

	/** The fallback fix: open the title editor. */
	public static function title_fix( string $label = 'Edit the title' ): array {
		return [ 'kind' => 'title', 'label' => $label ];
	}

	/**
	 * Picture issues for products, read now: `no_picture` (neither a featured picture nor a gallery) and `picture_error`
	 * (the runner failed on it in its last pass), each worded from the runner's record of the product.
	 *
	 * @param int[] $ids
	 * @return array<int,array<int,array>> product id → issues
	 */
	public static function picture_issues( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return [];
		}
		Pictures::maybe_install();
		$in    = implode( ',', $ids );
		$since = (string) ( Module::state( Pictures::STATE )['started_at'] ?? '' );
		$rows  = $wpdb->get_results(
			"SELECT p.ID id, p.post_status st, a.ID att, COALESCE( g.meta_value, '' ) gal, l.status ls, l.reason lr, l.note ln, l.run_at lat
			 FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_thumbnail_id'
			 LEFT JOIN {$wpdb->posts} a ON a.ID = t.meta_value AND a.post_type = 'attachment'
			 LEFT JOIN {$wpdb->postmeta} g ON g.post_id = p.ID AND g.meta_key = '_product_image_gallery'
			 LEFT JOIN " . Pictures::table() . " l ON l.product_id = p.ID
			 WHERE p.ID IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL -- ints and table names
			ARRAY_A
		);
		$out = [];
		foreach ( $rows as $r ) {
			$id      = (int) $r['id'];
			$gallery = trim( (string) $r['gal'] ) !== '';
			$queued  = in_array( (string) $r['ls'], [ 'queued', 'working' ], true );
			$when    = $r['lat'] ? wp_date( get_option( 'date_format' ), strtotime( $r['lat'] . ' UTC' ) ) : '';
			$find    = $r['st'] === 'publish' && ! $queued ? [ [ 'kind' => 'action', 'action' => 'pictures:find', 'label' => 'Find pictures', 'primary' => true ] ] : [];
			if ( ! $r['att'] ) {
				if ( $queued ) {
					$why = 'It is queued for the picture runner, which tries its suppliers’ pictures, then its maker page’s.';
				} elseif ( $r['ls'] === 'skipped' && isset( Pictures::REASONS[ (string) $r['lr'] ] ) ) {
					$why = sprintf( 'The picture runner looked on %1$s: %2$s.', $when, lcfirst( Pictures::REASONS[ (string) $r['lr'] ] ) );
				} elseif ( $r['ls'] === 'error' ) {
					$why = sprintf( 'The picture runner failed on %1$s%2$s.', $when, $r['ln'] ? ': ' . $r['ln'] : '' );
				} elseif ( $r['st'] !== 'publish' ) {
					$why = 'The picture runner only looks for published products: choose one from the media library.';
				} else {
					$why = 'The picture runner hasn’t looked for it yet.';
				}
				$out[ $id ][] = [
					'key'   => 'no_picture',
					'label' => 'No picture',
					'help'  => ( $gallery ? 'Its gallery has pictures but none is featured, so the shop shows a placeholder. ' : 'No featured picture and no gallery: the shop shows a placeholder and Reverb and Google won’t list it. ' ) . $why,
					'tone'  => 'warning',
					'fixes' => array_merge( $find, [ [ 'kind' => 'image', 'label' => 'Choose from the media library…', 'primary' => ! $find ] ] ),
				];
			}
			if ( $r['ls'] === 'error' && $since !== '' && (string) $r['lat'] >= $since ) {
				$out[ $id ][] = [
					'key'   => 'picture_error',
					'label' => 'Pictures failed',
					'help'  => sprintf( 'The picture runner failed on it on %1$s%2$s.', $when, $r['ln'] ? ': ' . $r['ln'] : ( isset( Pictures::REASONS[ (string) $r['lr'] ] ) ? ': ' . lcfirst( Pictures::REASONS[ (string) $r['lr'] ] ) : '' ) ),
					'tone'  => 'error',
					'fixes' => $r['st'] === 'publish' ? [ [ 'kind' => 'action', 'action' => 'pictures:find', 'label' => 'Try again', 'primary' => true ] ] : [ [ 'kind' => 'image', 'label' => 'Choose from the media library…', 'primary' => true ] ],
				];
			}
		}
		return array_map( static fn( $list ) => array_map( [ __CLASS__, 'normalize' ], $list ), $out );
	}

	/** An issue made safe for the Workbench: a known tone, help text, and only fixes of a known kind (the title editor when none is left, unless the alert is `told` only). */
	public static function normalize( array $i ): array {
		$i['tone']  = in_array( $i['tone'] ?? '', [ 'error', 'warning', 'info' ], true ) ? $i['tone'] : 'warning';
		$i['help']  = (string) ( $i['help'] ?? '' );
		$i['fixes'] = array_values(
			array_filter(
				(array) ( $i['fixes'] ?? [] ),
				static fn( $f ) => is_array( $f ) && in_array( $f['kind'] ?? '', [ 'brand', 'cats', 'sku', 'describe', 'title', 'image', 'action' ], true ) && ( ( $f['kind'] ?? '' ) !== 'action' || ! empty( $f['action'] ) )
			)
		);
		if ( ! $i['fixes'] && empty( $i['told'] ) ) { // told: an alert that only reports (LeftSource)
			$i['fixes'] = [ self::title_fix() ];
		}
		return $i;
	}

	/* ── What a fix panel needs ──────────────────────────────────────────── */

	/** GET /products/{id}/fix-context: what the brand, category or describe panel shows for one product. */
	public static function context( \WP_REST_Request $r ) {
		$id   = (int) $r['id'];
		$kind = sanitize_key( (string) $r->get_param( 'kind' ) );
		if ( get_post_type( $id ) !== 'product' ) {
			return new \WP_Error( 'mmpt_bad', __( 'Unknown product.', 'mmi-data-pipeline' ), [ 'status' => 404 ] );
		}
		$base = [ 'id' => $id, 'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'can_create' => current_user_can( 'manage_product_terms' ) ];
		switch ( $kind ) {
			case 'brand':
				$feed = array_map( static fn( $f ) => $f + self::feed_seller( $f['supplier'], (string) get_post_meta( $id, '_mmi_supplier_sku_' . $f['supplier'], true ) ), self::feed_values( $id, 'product_brand' ) );
				return rest_ensure_response( $base + [ 'feed' => $feed, 'similar' => self::similar_brands( array_merge( array_column( $feed, 'value' ), array_filter( array_column( $feed, 'maker' ) ) ) ), 'suggested' => self::suggested_brand( $feed ), 'support_page' => self::support_page_on() ] );
			case 'cats':
				return rest_ensure_response( $base + [ 'feed' => self::feed_values( $id, 'product_cat' ) ] );
			case 'describe':
				$in     = Descriptions::inputs( [ $id ] )[ $id ] ?? [ 'blocks' => [] ];
				$labels = Descriptions::SOURCE_LABELS;
				$blocks = [];
				foreach ( (array) $in['blocks'] as $i => $b ) {
					$blocks[] = [ 'index' => $i, 'type' => (string) $b['type'], 'label' => ucfirst( $labels[ $b['type'] ] ?? str_replace( '_', ' ', (string) $b['type'] ) ), 'url' => (string) ( $b['url'] ?? '' ), 'text' => mb_substr( (string) $b['text'], 0, 4000 ) ];
				}
				return rest_ensure_response( $base + [ 'blocks' => $blocks ] );
		}
		return new \WP_Error( 'mmpt_bad', __( 'Unknown fix.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
	}

	/**
	 * What the product's suppliers send for $taxonomy, from the raw values imports keep in
	 * `_mmi_src_{field}`: which term that value maps to now (if any), and how many of that supplier's
	 * products sending the same value still have no such term (they get it when the mapping is saved).
	 *
	 * @return array<int,array{supplier:string,label:string,field:string,value:string,mapped:?array,others:int}>
	 */
	public static function feed_values( int $id, string $taxonomy ): array {
		global $wpdb;
		if ( ! class_exists( '\MMI_Pipeline_Field_Mapping_Defaults' ) || ! class_exists( '\MMI_DB' ) ) {
			return [];
		}
		$out = [];
		foreach ( \MMI_Pipeline_Field_Mapping_Defaults::get_taxonomy_source_fields() as $src ) {
			if ( $src['wc_taxonomy'] !== $taxonomy || get_post_meta( $id, '_mmi_supplier_sku_' . $src['supplier'], true ) === '' ) {
				continue;
			}
			$key   = '_mmi_src_' . str_replace( '+', '_', $src['source_field'] );
			$value = trim( (string) get_post_meta( $id, $key, true ) );
			if ( $value === '' ) {
				continue;
			}
			$mapped = (int) \MMI_DB::resolve_tax_mapping( $src['supplier'], $src['source_field'], $value, $taxonomy );
			$term   = $mapped > 0 ? get_term( $mapped, $taxonomy ) : null;
			$def    = (int) get_option( 'default_product_cat', 0 );
			$lacks  = $taxonomy === 'product_cat'
				? "NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' AND tt.term_id <> {$def} WHERE tr.object_id = m.post_id)"
				: "NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand' WHERE tr.object_id = m.post_id)";
			// audit-ok: loops the few taxonomy source fields of one product's suppliers, one count each
			$others = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT m.post_id) FROM {$wpdb->postmeta} m
					 JOIN {$wpdb->postmeta} s ON s.post_id = m.post_id AND s.meta_key = %s
					 JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft')
					 WHERE m.meta_key = %s AND m.meta_value = %s AND BINARY m.meta_value = %s AND m.post_id <> %d AND {$lacks}", // phpcs:ignore WordPress.DB.PreparedSQL -- $lacks is built from constants and an int
					'_mmi_supplier_sku_' . $src['supplier'],
					$key,
					$value,
					$value,
					$id
				)
			);
			$out[] = [
				'supplier' => (string) $src['supplier'],
				'label'    => (string) preg_replace( '/\s+—.*$/u', '', (string) $src['label'] ),
				'field'    => (string) $src['source_field'],
				'value'    => $value,
				'mapped'   => $term && ! is_wp_error( $term ) ? [ 'id' => (int) $term->term_id, 'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ] : null,
				'others'   => $others,
			];
		}
		return $out;
	}

	/** Most products the brand panel takes at once, as the Review table's bulk term change. */
	const MAX_GROUP = 200;

	/**
	 * Several products grouped by the brand value their supplier sends: one group per supplier, field and
	 * value (exactly, as the importer maps them), each with the value's mapping and the vendor the supplier
	 * buys it from; products whose suppliers send no brand come last in a group with no value. A product
	 * sending values from two suppliers is in the group of the first.
	 *
	 * @return \WP_REST_Response|\WP_Error { groups: [{key, supplier, label, field, value, vendor, mapped, ids}], can_create }
	 */
	public static function brand_groups( \WP_REST_Request $r ) {
		global $wpdb;
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $r->get_param( 'products' ) ) ) ) ), 0, self::MAX_GROUP );
		if ( ! $ids ) {
			return new \WP_Error( 'mmpt_bad', __( 'Choose at least one product.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$in     = implode( ',', $ids );
		$groups = [];
		$placed = [];
		$fields = class_exists( '\MMI_Pipeline_Field_Mapping_Defaults' ) && class_exists( '\MMI_DB' ) ? \MMI_Pipeline_Field_Mapping_Defaults::get_taxonomy_source_fields() : [];
		foreach ( $fields as $src ) {
			if ( $src['wc_taxonomy'] !== 'product_brand' ) {
				continue;
			}
			$key = '_mmi_src_' . str_replace( '+', '_', $src['source_field'] );
			// audit-ok: one query per brand source field (a supplier each, three today), not per product; $in is absint'd ids
			$found = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.post_id, m.meta_value, s.meta_value AS sku FROM {$wpdb->postmeta} m
					 JOIN {$wpdb->postmeta} s ON s.post_id = m.post_id AND s.meta_key = %s AND s.meta_value <> ''
					 WHERE m.meta_key = %s AND m.post_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL -- $in is absint'd ids
					'_mmi_supplier_sku_' . $src['supplier'],
					$key
				),
				ARRAY_A
			);
			foreach ( $found as $f ) {
				$pid   = (int) $f['post_id'];
				$value = trim( (string) $f['meta_value'] );
				if ( $value === '' || isset( $placed[ $pid ] ) ) {
					continue;
				}
				$placed[ $pid ] = true;
				$gk             = $src['supplier'] . '|' . $src['source_field'] . '|' . $value;
				if ( ! isset( $groups[ $gk ] ) ) {
					$groups[ $gk ] = [
						'key'      => $gk,
						'supplier' => (string) $src['supplier'],
						'label'    => (string) preg_replace( '/\s+—.*$/u', '', (string) $src['label'] ),
						'field'    => (string) $src['source_field'],
						'value'    => $value,
						'sku'      => (string) $f['sku'],
						'ids'      => [],
					];
				}
				$groups[ $gk ]['ids'][] = $pid;
			}
		}
		foreach ( $groups as &$g ) {
			// audit-ok: one lookup per distinct value among the chosen products (a handful), not per product
			$mapped      = (int) \MMI_DB::resolve_tax_mapping( $g['supplier'], $g['field'], $g['value'], 'product_brand' );
			$term        = $mapped > 0 ? get_term( $mapped, 'product_brand' ) : null;
			$g['mapped'] = $term instanceof \WP_Term ? [ 'id' => (int) $term->term_id, 'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ] : null;
			$g          += self::feed_seller( $g['supplier'], $g['sku'] );
			unset( $g['sku'] );
		}
		unset( $g );
		$groups = array_values( $groups );
		usort( $groups, static fn( $a, $b ) => count( $b['ids'] ) <=> count( $a['ids'] ) ?: strnatcasecmp( $a['value'], $b['value'] ) );
		// Asked-for order, so the group's first product is the first of them on the page.
		$order = array_flip( $ids );
		foreach ( $groups as &$g ) {
			usort( $g['ids'], static fn( $a, $b ) => $order[ $a ] <=> $order[ $b ] );
		}
		unset( $g );
		$rest = array_values( array_filter( $ids, static fn( $id ) => ! isset( $placed[ $id ] ) ) );
		if ( $rest ) {
			$groups[] = [ 'key' => '', 'supplier' => '', 'label' => '', 'field' => '', 'value' => '', 'mapped' => null, 'vendor' => '', 'maker' => '', 'ids' => $rest ];
		}
		return rest_ensure_response( [ 'groups' => $groups, 'can_create' => current_user_can( 'manage_product_terms' ) ] );
	}

	/**
	 * Who a supplier buys the product from, when its feed names a vendor apart from the brand (XChange's
	 * VENDOR column), and that vendor's own name as a maker when it makes what it sells ('' for a reseller:
	 * the brand is the maker then), from the supplier's saved feed catalog.
	 *
	 * @return array{vendor:string,maker:string}
	 */
	private static function feed_seller( string $supplier, string $sku ): array {
		$catalog = $sku !== '' && class_exists( '\MMI_Pipeline_Feed_Catalog' ) ? \MMI_Pipeline_Feed_Catalog::get( $supplier ) : null;
		$detail  = $catalog ? $catalog->detail( $sku ) : null;
		$vendor  = trim( (string) ( $detail['fields']['vendor'] ?? '' ) );
		return [ 'vendor' => $vendor, 'maker' => $vendor !== '' ? $catalog->vendor_maker( $vendor ) : '' ];
	}

	/** The name a new brand starts from: the vendor's own name when it makes what it sells, else the supplier's brand. */
	private static function suggested_brand( array $feed ): string {
		$first = $feed[0] ?? null;
		if ( ! $first ) {
			return '';
		}
		return (string) ( $first['maker'] ?? '' ) !== '' ? (string) $first['maker'] : self::brand_name( (string) $first['value'] );
	}

	/** Brands whose names are close to what the supplier sent (case, spacing, punctuation, a typo). */
	public static function similar_brands( array $values ): array {
		$norm   = static fn( string $s ) => (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( remove_accents( html_entity_decode( $s, ENT_QUOTES, 'UTF-8' ) ) ) );
		$wanted = array_values( array_filter( array_map( $norm, $values ) ) );
		if ( ! $wanted ) {
			return [];
		}
		$terms = get_terms( [ 'taxonomy' => 'product_brand', 'hide_empty' => false ] );
		$hits  = [];
		foreach ( is_wp_error( $terms ) ? [] : $terms as $t ) {
			$n = $norm( $t->name );
			if ( $n === '' ) {
				continue;
			}
			$best = 0;
			foreach ( $wanted as $w ) {
				if ( $n === $w ) {
					$best = 100;
				} elseif ( strlen( $w ) >= 4 && strlen( $n ) >= 4 && ( str_contains( $n, $w ) || str_contains( $w, $n ) ) ) {
					$best = max( $best, 80 );
				} elseif ( strlen( $w ) >= 5 && levenshtein( $n, $w ) <= 2 ) {
					$best = max( $best, 70 );
				}
			}
			if ( $best ) {
				$hits[] = [ 'id' => (int) $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ), 'score' => $best, 'count' => (int) $t->count ];
			}
		}
		usort( $hits, static fn( $a, $b ) => [ $b['score'], $b['count'] ] <=> [ $a['score'], $a['count'] ] );
		return array_slice( $hits, 0, 6 );
	}

	/** A supplier's brand value as a starting name: shouting is calmed ("FREQPORT" → "Freqport"), anything else kept. */
	public static function brand_name( string $value ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		return preg_match( '/\p{Ll}/u', $value ) || mb_strlen( $value ) <= 4 ? $value : mb_convert_case( mb_strtolower( $value ), MB_CASE_TITLE, 'UTF-8' );
	}

	/* ── Fixing ───────────────────────────────────────────────────────────── */

	/**
	 * POST /products/{id}/fix: makes one fix, then recomposes the product's title proposal, and the proposals of
	 * the supplier's other products a brand or category mapping just reached. Returns the message and the refreshed row.
	 */
	public static function fix( \WP_REST_Request $r ) {
		$id   = (int) $r['id'];
		$kind = sanitize_key( (string) $r->get_param( 'kind' ) );
		if ( get_post_type( $id ) !== 'product' ) {
			return new \WP_Error( 'mmpt_bad', __( 'Unknown product.', 'mmi-data-pipeline' ), [ 'status' => 404 ] );
		}
		switch ( $kind ) {
			case 'brand':
				$done = self::fix_terms( $id, 'product_brand', $r );
				break;
			case 'cats':
				$done = self::fix_terms( $id, 'product_cat', $r );
				break;
			case 'sku':
				$done = self::fix_sku( $id, (string) $r->get_param( 'sku' ) );
				break;
			case 'describe':
				$done = self::fix_describe( $id, (string) $r->get_param( 'phrase' ), (int) $r->get_param( 'block' ) );
				break;
			case 'image':
			case 'gallery':
				$done = self::fix_pictures( $id, $kind, array_values( array_filter( array_map( 'absint', (array) $r->get_param( 'attachments' ) ) ) ) );
				break;
			case 'props':
				$done = self::fix_props( $id, (array) $r->get_param( 'props' ) );
				break;
			case 'action':
				$done = self::fix_action( $id, (string) $r->get_param( 'action' ) );
				break;
			default:
				$done = new \WP_Error( 'mmpt_bad', __( 'Unknown fix.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		wc_delete_product_transients( $id );
		$row = Generator::recompose_one( $id );
		// The supplier's other products the mapping just gave the brand or category: their title
		// proposals were composed without it ("No brand", no "Brand first"). Recomposed now, in this
		// request, so the person sees them change with this one; the term-change hook had only queued
		// them for a background job that can wait behind a busy queue (2026-11-12: five Synapse Audio
		// proposals still read "No brand" an hour after the brand was created from the first).
		$others = array_values( array_diff( array_unique( (array) ( $done['others']['ids'] ?? [] ) ), [ $id ] ) );
		if ( $others ) {
			foreach ( $others as $o ) {
				wc_delete_product_transients( (int) $o );
			}
			$re = Generator::recompose_now( $others );
			$done['others']['ids'] = $others;
			$n  = (int) ( $re['changed'] ?? 0 ) + (int) ( $re['new'] ?? 0 ) + (int) ( $re['reopened'] ?? 0 );
			if ( $n ) {
				$done['message'] .= ' ' . sprintf( _n( '%d other title proposal was updated.', '%d other title proposals were updated.', $n, 'mmi-data-pipeline' ), $n );
			}
		}
		Module::info( 'Product issue fixed from the Workbench', [ 'product' => $id, 'kind' => $kind, 'by' => get_current_user_id() ] + array_diff_key( $done, [ 'message' => 1 ] ) );
		return rest_ensure_response(
			$done + [
				'id'      => $id,
				'row'     => $row ? Rest::shape( $row, Store::stock_statuses( [ $id ] ), Store::row_terms( [ $id ] ) ) : null,
				'removed' => ! $row,
				'missing' => Store::missing_for( [ $id ] )[ $id ] ?? [],
			]
		);
	}

	/**
	 * Brand or categories: an existing term or a new one, written to the product (locked against
	 * imports, as every person's term change from the Review table is), and, when asked, the
	 * supplier's value mapped to it so the supplier's other products with that value get it now and
	 * every import after does too (the Taxonomy Mapper's own save + apply). A brand also goes on the
	 * products in `also` (the rest of a group from brand_groups()), whatever their suppliers send.
	 */
	private static function fix_terms( int $id, string $taxonomy, \WP_REST_Request $r ) {
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', (array) $r->get_param( 'ids' ) ) ) ) );
		$create = $r->get_param( 'create' );
		$made   = null;
		if ( is_array( $create ) && trim( (string) ( $create['name'] ?? '' ) ) !== '' ) {
			$made = $taxonomy === 'product_brand' ? self::create_brand( $create ) : self::create_category( $create );
			if ( is_wp_error( $made ) ) {
				return $made;
			}
			$ids = $taxonomy === 'product_brand' ? [ $made ] : array_values( array_unique( array_merge( [ $made ], $ids ) ) );
		}
		if ( ! $ids ) {
			return new \WP_Error( 'mmpt_bad', $taxonomy === 'product_cat' ? __( 'Choose or create a category.', 'mmi-data-pipeline' ) : __( 'Choose or create a brand.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		foreach ( $ids as $t ) {
			if ( ! term_exists( $t, $taxonomy ) ) {
				return new \WP_Error( 'mmpt_bad', __( 'One of those terms no longer exists.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
			}
		}
		// A real category chosen: the default one ("Uncategorized") goes, or the product still reads as uncategorized.
		$def = (int) get_option( 'default_product_cat', 0 );
		$real = array_values( array_diff( $ids, [ $def ] ) );
		if ( $taxonomy === 'product_cat' && $real ) {
			$ids = $real;
		}
		$set = Rest::write_terms( $id, $taxonomy, $ids, false );
		if ( is_wp_error( $set ) ) {
			return $set;
		}

		// Map the supplier's values the person ticked (only values this product really carries).
		$mapped = [];
		$others = [ 'updated' => 0, 'locked' => 0, 'queued' => false, 'ids' => [] ];
		$want   = array_map( 'strval', (array) $r->get_param( 'remember' ) );
		if ( $want ) {
			$term = $ids[0]; // the new term, or the first one chosen
			foreach ( self::feed_values( $id, $taxonomy ) as $fv ) {
				// audit-ok: loop is one product's feed values; haystack is the few fields the person ticked
				if ( ! in_array( $fv['supplier'] . '|' . $fv['field'], $want, true ) ) {
					continue;
				}
				if ( ! \MMI_DB::set_tax_mapping( $fv['supplier'], $fv['field'], $fv['value'], $taxonomy, $term, false, '' ) ) {
					return new \WP_Error( 'mmpt_map', __( 'The product was changed, but saving the supplier mapping failed.', 'mmi-data-pipeline' ), [ 'status' => 500 ] );
				}
				$mapped[] = $fv['label'] . ' “' . $fv['value'] . '”';
				if ( class_exists( '\MannMade\DataPipeline\Importers\Taxonomy_Mapping_Handler' ) ) {
					$a = \MannMade\DataPipeline\Importers\Taxonomy_Mapping_Handler::apply_saved_mapping( $fv['supplier'], $fv['field'], $fv['value'], $taxonomy, $term, [ $taxonomy ] );
					$others['updated'] += (int) $a['updated'];
					$others['ids']      = array_merge( $others['ids'], array_map( 'intval', (array) ( $a['ids'] ?? [] ) ) );
					// This product sends the value too and was locked by the write above: it isn't one of the others.
					$others['locked'] += max( 0, (int) $a['locked'] - 1 );
					if ( (int) $a['too_many'] > 0 ) {
						$others['queued'] = (bool) \MannMade\DataPipeline\Importers\Taxonomy_Mapping_Handler::schedule_heal( [ 'mode' => 'value', 'supplier_id' => $fv['supplier'], 'source_field' => $fv['field'], 'source_value' => $fv['value'], 'wc_taxonomy' => $taxonomy, 'term_id' => $term ] );
					}
				}
			}
		}

		// The rest of the group: after the mapping, so its own count isn't read as products locked against it.
		$also  = [];
		$extra = 0;
		if ( $taxonomy === 'product_brand' ) {
			$also = array_slice( array_values( array_diff( array_unique( array_filter( array_map( 'absint', (array) $r->get_param( 'also' ) ) ) ), [ $id ] ) ), 0, self::MAX_GROUP );
			$set  = self::brand_also( $also, $ids, $others );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			$extra = $set;
		}
		$reverb = $taxonomy === 'product_brand' ? self::retry_reverb( array_merge( [ $id ], $also ) ) : 0;

		$names = array_map( static fn( $t ) => html_entity_decode( (string) get_term( $t, $taxonomy )->name, ENT_QUOTES, 'UTF-8' ), $ids );
		$msg   = sprintf( $taxonomy === 'product_brand' ? '%1$s brand %2$s.' : '%1$s %2$s.', $made ? 'Created and set' : 'Set', implode( ', ', $names ) );
		if ( $mapped ) {
			$msg .= ' ' . sprintf( 'Mapped %s to it', implode( ' and ', $mapped ) );
			$msg .= $others['updated'] ? sprintf( _n( '; %d other product got it too', '; %d other products got it too', $others['updated'], 'mmi-data-pipeline' ), $others['updated'] ) : '';
			$msg .= $others['locked'] ? sprintf( '; %d locked product%s kept %s own', $others['locked'], $others['locked'] === 1 ? '' : 's', $others['locked'] === 1 ? 'its' : 'their' ) : '';
			$msg .= $others['queued'] ? '; the rest are updated in the background' : '';
			$msg .= '.';
		}
		if ( $extra ) {
			$msg .= ' ' . sprintf( _n( 'Set on %d more product from the list.', 'Set on %d more products from the list.', $extra, 'mmi-data-pipeline' ), $extra );
		}
		if ( $reverb ) {
			$msg .= $reverb === 1 ? ' Reverb will try listing it again.' : sprintf( ' Reverb will try listing %d of them again.', $reverb );
		}
		return [ 'message' => $msg, 'term_ids' => $ids, 'created' => $made, 'others' => $others ];
	}

	/**
	 * The chosen brand on the rest of a group too (locked, as the product's own), each added to the products whose
	 * titles are recomposed.
	 *
	 * @param int[] $also   Products, the fixed one left out.
	 * @param int[] $terms  The brand.
	 * @param array $others fix_terms()'s others: `ids` gains each product written.
	 * @return int|\WP_Error How many the mapping hadn't reached already.
	 */
	private static function brand_also( array $also, array $terms, array &$others ) {
		$by_map = array_flip( $others['ids'] );
		$extra  = 0;
		foreach ( $also as $o ) {
			if ( get_post_type( $o ) !== 'product' ) {
				continue;
			}
			$set = Rest::write_terms( $o, 'product_brand', $terms, false );
			if ( is_wp_error( $set ) ) {
				/* translators: 1: product id, 2: error */
				return new \WP_Error( 'mmpt_terms', sprintf( __( 'The brand was set, but not on #%1$d: %2$s', 'mmi-data-pipeline' ), $o, $set->get_error_message() ), [ 'status' => 500 ] );
			}
			$others['ids'][] = $o;
			$extra          += isset( $by_map[ $o ] ) ? 0 : 1;
		}
		return $extra;
	}

	/** Reverb refused these listings for want of a brand: try them again now rather than at the next sweep. How many. */
	private static function retry_reverb( array $products ): int {
		if ( ! function_exists( 'mmi_reverb_schedule_async_sync' ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $products as $p ) {
			if ( get_post_meta( $p, 'reverb_last_sync_error_code', true ) === 'missing_make' ) {
				mmi_reverb_schedule_async_sync( $p, 'brand_set_in_workbench' );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Whether a new brand's support page can be saved: the field belongs to MMI Distributors
	 * (MMI_Distributors_Brand_Support, feature distributors.brand_support), whose license emails use it.
	 */
	private static function support_page_on(): bool {
		return class_exists( '\MMI_Feature_Gate' ) && \MMI_Feature_Gate::is_available( 'mmi-distributors' ) && class_exists( '\MMI_Distributors_Brand_Support' );
	}

	/** A new brand: name, optional slug, description, logo (an image from the media library), website and support page. */
	private static function create_brand( array $in ) {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return new \WP_Error( 'mmpt_cap', __( 'You can’t create brands.', 'mmi-data-pipeline' ), [ 'status' => 403 ] );
		}
		$name = trim( sanitize_text_field( (string) $in['name'] ) );
		$same = self::similar_brands( [ $name ] );
		if ( $same && $same[0]['score'] === 100 ) {
			return new \WP_Error( 'mmpt_exists', sprintf( __( 'A brand named “%s” already exists. Choose it instead.', 'mmi-data-pipeline' ), $same[0]['name'] ), [ 'status' => 409, 'term_id' => $same[0]['id'] ] );
		}
		$logo = absint( $in['logo_id'] ?? 0 );
		if ( $logo && ! wp_attachment_is_image( $logo ) ) {
			return new \WP_Error( 'mmpt_bad', __( 'The logo must be an image from the media library.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$site = trim( (string) ( $in['website'] ?? '' ) );
		if ( $site !== '' && ! wp_http_validate_url( esc_url_raw( $site ) ) ) {
			return new \WP_Error( 'mmpt_bad', __( 'The website isn’t a valid address (https://…).', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$support = self::support_page_on() ? trim( sanitize_text_field( (string) ( $in['support'] ?? '' ) ) ) : '';
		if ( $support !== '' && \MMI_Distributors_Brand_Support::clean( $support ) === '' ) {
			return new \WP_Error( 'mmpt_bad', __( 'The support page isn’t a web address (https://…) or an email address.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$args = [ 'description' => sanitize_textarea_field( (string) ( $in['description'] ?? '' ) ) ];
		$slug = sanitize_title( (string) ( $in['slug'] ?? '' ) );
		if ( $slug !== '' ) {
			$args['slug'] = $slug;
		}
		// The person typed this name in the Workbench.
		$t = \MMI_Pipeline_Term_Guard::allow( static fn() => wp_insert_term( $name, 'product_brand', $args ) );
		if ( is_wp_error( $t ) ) {
			return new \WP_Error( 'mmpt_bad', $t->get_error_message(), [ 'status' => 400 ] );
		}
		$term_id = (int) $t['term_id'];
		if ( $logo ) {
			update_term_meta( $term_id, 'thumbnail_id', $logo ); // WooCommerce Brands' logo
		}
		if ( $site !== '' && class_exists( '\MMI_Brand_Website' ) ) {
			\MMI_Brand_Website::set( $term_id, esc_url_raw( $site ) );
		}
		if ( $support !== '' ) {
			\MMI_Distributors_Brand_Support::set( $term_id, $support );
		}
		Module::info( 'Brand created from the Workbench', [ 'term' => $term_id, 'name' => $name, 'logo' => $logo, 'website' => $site, 'support' => $support, 'by' => get_current_user_id() ] );
		return $term_id;
	}

	/** A new category under a parent (0 = top level). */
	private static function create_category( array $in ) {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return new \WP_Error( 'mmpt_cap', __( 'You can’t create categories.', 'mmi-data-pipeline' ), [ 'status' => 403 ] );
		}
		$parent = absint( $in['parent'] ?? 0 );
		if ( $parent && ! term_exists( $parent, 'product_cat' ) ) {
			return new \WP_Error( 'mmpt_bad', __( 'That parent category no longer exists.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$t = \MMI_Pipeline_Term_Guard::allow( static fn() => wp_insert_term( trim( sanitize_text_field( (string) $in['name'] ) ), 'product_cat', [ 'parent' => $parent ] ) );
		if ( is_wp_error( $t ) ) {
			return new \WP_Error( 'mmpt_bad', $t->get_error_message(), [ 'status' => 400 ] );
		}
		Module::info( 'Category created from the Workbench', [ 'term' => (int) $t['term_id'], 'parent' => $parent, 'by' => get_current_user_id() ] );
		return (int) $t['term_id'];
	}

	/** Sets a typed SKU through WooCommerce, which refuses one another product already has; the old SKU goes to the write log. */
	private static function fix_sku( int $id, string $sku ) {
		$sku     = trim( wc_clean( $sku ) );
		$product = wc_get_product( $id );
		if ( ! $product || $sku === '' ) {
			return new \WP_Error( 'mmpt_bad', __( 'Type a SKU.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$was = (string) $product->get_sku( 'edit' );
		try {
			$product->set_sku( $sku ); // refuses a SKU another product has
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( 'mmpt_bad', $e->getMessage(), [ 'status' => 400 ] );
		}
		Write::logged( $id, '_sku', $was === '' ? null : $was, 'product-issue-fixes' );
		return [ 'message' => sprintf( 'SKU set to %s.', $sku ) ];
	}

	/** The descriptor phrase, picked word for word from one of the product's copy blocks (Descriptions::set_manual()). */
	private static function fix_describe( int $id, string $phrase, int $block ) {
		$in = Descriptions::inputs( [ $id ] )[ $id ] ?? null;
		$b  = $in['blocks'][ $block ] ?? null;
		if ( ! $b || trim( $phrase ) === '' ) {
			return new \WP_Error( 'mmpt_bad', __( 'Pick the words from one of the texts shown.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		$res = Descriptions::set_manual( [ $id ], (string) ( $b['url'] ?? '' ), (string) $b['text'], $phrase, (string) $b['type'] );
		if ( ! in_array( $id, $res['set'], true ) ) {
			$why = (string) ( $res['refused'][ $id ] ?? $res['refused'][0] ?? 'refused' );
			return new \WP_Error( 'mmpt_bad', $why === 'phrase not found word-for-word in the copy' ? __( 'Those words aren’t in that text word for word. Copy them from it.', 'mmi-data-pipeline' ) : ( $why === 'guard refuses the phrase for this title' ? __( 'That phrase doesn’t describe this product well enough (too long, or it only repeats the name).', 'mmi-data-pipeline' ) : $why ), [ 'status' => 400 ] );
		}
		return [ 'message' => sprintf( 'Description set to “%s”.', Descriptions::strip_article( trim( $phrase ) ) ) ];
	}

	/** The featured picture (one) or gallery pictures (added to the gallery), chosen in the media library. */
	private static function fix_pictures( int $id, string $kind, array $ids ) {
		$product = wc_get_product( $id );
		$ids     = array_values( array_filter( $ids, 'wp_attachment_is_image' ) );
		if ( ! $product || ! $ids ) {
			return new \WP_Error( 'mmpt_bad', __( 'Choose a picture from the media library.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
		}
		if ( $kind === 'image' ) {
			$was = (string) $product->get_image_id( 'edit' );
			$product->set_image_id( $ids[0] );
			$product->save();
			Write::logged( $id, '_thumbnail_id', $was === '' || $was === '0' ? null : $was, 'product-issue-fixes' );
			return [ 'message' => 'Featured picture set.' ];
		}
		$was  = array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) );
		$next = array_values( array_unique( array_merge( $was, array_diff( $ids, [ (int) $product->get_image_id( 'edit' ) ] ) ) ) );
		$product->set_gallery_image_ids( $next );
		$product->save();
		Write::logged( $id, '_product_image_gallery', $was ? implode( ',', $was ) : null, 'product-issue-fixes' );
		$n = count( $next ) - count( $was );
		return [ 'message' => sprintf( _n( '%d picture added to the gallery.', '%d pictures added to the gallery.', $n, 'mmi-data-pipeline' ), $n ) ];
	}

	/** Weight, dimensions and GTIN, through WooCommerce (its lookup table and GTIN uniqueness check stay right). */
	private static function fix_props( int $id, array $in ) {
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return new \WP_Error( 'mmpt_bad', __( 'Unknown product.', 'mmi-data-pipeline' ), [ 'status' => 404 ] );
		}
		$set  = [];
		$keys = [ 'weight' => '_weight', 'length' => '_length', 'width' => '_width', 'height' => '_height' ];
		try {
			foreach ( $keys as $prop => $meta ) {
				if ( ! isset( $in[ $prop ] ) || trim( (string) $in[ $prop ] ) === '' ) {
					continue;
				}
				$v = wc_format_decimal( (string) $in[ $prop ] );
				if ( $v === '' || (float) $v <= 0 ) {
					return new \WP_Error( 'mmpt_bad', sprintf( __( '%s must be a number above 0.', 'mmi-data-pipeline' ), ucfirst( $prop ) ), [ 'status' => 400 ] );
				}
				$set[ $meta ] = [ (string) $product->{'get_' . $prop}( 'edit' ), $prop ];
				$product->{'set_' . $prop}( $v );
			}
			if ( isset( $in['gtin'] ) && trim( (string) $in['gtin'] ) !== '' && method_exists( $product, 'set_global_unique_id' ) ) {
				$set['_global_unique_id'] = [ (string) $product->get_global_unique_id( 'edit' ), 'GTIN' ];
				$product->set_global_unique_id( wc_clean( (string) $in['gtin'] ) ); // refuses one another product has
			}
			if ( ! $set ) {
				return new \WP_Error( 'mmpt_bad', __( 'Fill in at least one value.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
			}
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			return new \WP_Error( 'mmpt_bad', $e->getMessage(), [ 'status' => 400 ] );
		}
		foreach ( $set as $meta => [ $was ] ) {
			Write::logged( $id, $meta, $was === '' ? null : $was, 'product-issue-fixes' );
		}
		return [ 'message' => ucfirst( implode( ', ', array_column( $set, 1 ) ) ) . ' saved.' ];
	}

	/** One-click fixes. Only run when this product's issues offer it. */
	private static function fix_action( int $id, string $action ) {
		$row     = Store::get( $id );
		$offered = [];
		$issues  = array_merge( $row ? self::for_row( $row, Store::missing_for( [ $id ] )[ $id ] ?? [] ) : [], self::picture_issues( [ $id ] )[ $id ] ?? [], LeftSource::issues( [ $id ] )[ $id ] ?? [] );
		foreach ( (array) ( apply_filters( 'mmi_pipeline_waiting_flags', [], [ $id ] )[ $id ] ?? [] ) as $flag => $detail ) {
			$issues[] = self::normalize( self::describe_flag( (string) $flag, (string) $detail, $id ) + [ 'key' => (string) $flag ] );
		}
		foreach ( $issues as $issue ) {
			foreach ( $issue['fixes'] as $f ) {
				if ( $f['kind'] === 'action' ) {
					$offered[] = (string) $f['action'];
				}
			}
		}
		if ( ! in_array( $action, $offered, true ) ) {
			return new \WP_Error( 'mmpt_bad', __( 'That fix isn’t offered for this product any more. Reload the list.', 'mmi-data-pipeline' ), [ 'status' => 409 ] );
		}
		if ( $action === LeftSource::FIX ) {
			return LeftSource::set_out( $id );
		}
		if ( $action === 'pictures:find' ) {
			$n = Pictures::enqueue( [ $id ], 'manual', true );
			if ( ! $n ) {
				return new \WP_Error( 'mmpt_bad', __( 'The picture runner won’t take this product (it is left alone or not published).', 'mmi-data-pipeline' ), [ 'status' => 409 ] );
			}
			Pictures::kick();
			return [ 'message' => 'Queued for the picture runner: it tries the suppliers’ pictures first, then the maker page’s, and adds what it finds (Product pictures can put back what it adds).' ];
		}
		if ( $action === 'virtual:yes' || $action === 'virtual:no' ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				return new \WP_Error( 'mmpt_bad', __( 'Unknown product.', 'mmi-data-pipeline' ), [ 'status' => 404 ] );
			}
			$was = $product->get_virtual( 'edit' ) ? 'yes' : 'no';
			$product->set_virtual( $action === 'virtual:yes' );
			$product->save();
			Write::logged( $id, '_virtual', $was, 'product-issue-fixes' );
			return [ 'message' => $action === 'virtual:yes' ? 'Marked as a download (virtual: nothing ships).' : 'Marked as a product that ships (not virtual).' ];
		}
		if ( preg_match( '/^add_cat:(\d+)$/', $action, $m ) ) {
			$term = get_term( (int) $m[1], 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				return new \WP_Error( 'mmpt_bad', __( 'That category no longer exists.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
			}
			$set = Rest::write_terms( $id, 'product_cat', [ (int) $term->term_id ], true );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			return [ 'message' => sprintf( 'Added to %s.', html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ) ];
		}
		if ( preg_match( '/^move_cat:(\d+):(\d+)$/', $action, $m ) ) {
			$term   = get_term( (int) $m[1], 'product_cat' );
			$within = get_term( (int) $m[2], 'product_cat' );
			if ( ! $term || is_wp_error( $term ) || ! $within || is_wp_error( $within ) ) {
				return new \WP_Error( 'mmpt_bad', __( 'That category no longer exists.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
			}
			$tree   = array_merge( [ (int) $within->term_id ], array_map( 'intval', (array) get_term_children( (int) $within->term_id, 'product_cat' ) ) );
			$before = wp_get_object_terms( $id, 'product_cat', [ 'fields' => 'ids' ] );
			$before = is_wp_error( $before ) ? [] : array_map( 'intval', $before );
			$left   = array_values( array_diff( array_intersect( $before, $tree ), [ (int) $term->term_id ] ) );
			// Categories outside {within} (a sale, a collection) stay; WooCommerce's default ("Uncategorized") doesn't.
			$keep   = array_values( array_diff( $before, $tree, [ (int) get_option( 'default_product_cat', 0 ) ] ) );
			$set    = Rest::write_terms( $id, 'product_cat', array_merge( [ (int) $term->term_id ], $keep ), false );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
			$names = array_map( static fn( int $t ) => html_entity_decode( (string) get_term_field( 'name', $t, 'product_cat' ), ENT_QUOTES, 'UTF-8' ), $left );
			return [ 'message' => $names ? sprintf( 'Moved to %1$s, out of %2$s.', html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ), implode( ', ', $names ) ) : sprintf( 'Moved to %s.', html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ) ];
		}
		return new \WP_Error( 'mmpt_bad', __( 'Unknown fix.', 'mmi-data-pipeline' ), [ 'status' => 400 ] );
	}
}
