<?php
/**
 * Product Workbench
 *
 * Find products with the Custom Rule condition engine (supplier feed fields,
 * taxonomies, post fields/meta — any post status, optional Match case) and
 * apply any one-off Custom Rule action to the results: Replace/Add/Remove a
 * taxonomy term, change status, price, backorders and so on.
 *
 * Matching is Stock_Override_Resolver's (find_product_ids()) and writing is
 * Custom_Rule_Actions::apply(), so a Workbench search matches exactly what a
 * Custom Rule with the same conditions would, and an apply writes exactly
 * what that rule's action would. What this class adds is the per-action
 * snapshot (state()) that makes preview, the change log and Undo possible.
 *
 * @package MannMade\DataPipeline\Workbench
 */

namespace MannMade\DataPipeline\Workbench;

use MannMade\DataPipeline\Custom_Rule_Actions;
use MannMade\DataPipeline\Stock_Override_Resolver;
use MMI_Logger;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Product_Workbench {

    const PER_PAGE_OPTIONS = [ 25, 50, 100, 200 ];
    const BATCH_SIZE       = 50;
    const UNDO_BATCH_SIZE  = 100;
    const PREVIEW_SAMPLE   = 25;
    const MAX_SELECTION    = 20000;
    const SEARCH_CACHE_TTL = 15 * MINUTE_IN_SECONDS;
    const FACET_LIMIT      = 40;

    /** Every sortable results column (whitelist for the request's `sort`). */
    const SORTS = [ 'title', 'sku', 'categories', 'brand', 'status', 'stock', 'supplier', 'health', 'id', 'modified', 'regular', 'sale', 'stock_qty', 'type' ];

    /** Sorts compared as numbers (an empty value still goes last). */
    const NUMERIC_SORTS = [ 'regular', 'sale', 'stock_qty' ];

    /** Meta-key columns the table may show at once ("meta:{key}" sorts and edits). */
    const MAX_META_COLUMNS = 6;

    const QUICK_SEARCH_IN = [ 'title_sku', 'title', 'sku' ];

    const STOCK_STATUSES = [ 'instock', 'outofstock', 'onbackorder' ];

    /** Health filter modes: fails any / every chosen check, or passes them all. */
    const HEALTH_MODES = [ 'any', 'all', 'none' ];

    /* ── Input ─────────────────────────────────────────────────────────── */

    /**
     * Normalize a search filter from request input.
     *
     * @return array{supplier:string,match_logic:string,conditions:array,statuses:array,stock:array,health:array,health_mode:string,q:string,q_case:bool,q_in:string}
     */
    public static function sanitize_filter( array $raw ): array {
        $conditions = [];
        foreach ( (array) ( $raw['conditions'] ?? [] ) as $cond ) {
            $clean = Stock_Override_Resolver::sanitize_condition( $cond );
            if ( $clean !== null ) {
                $conditions[] = $clean;
            }
        }
        $statuses = array_values( array_intersect(
            Stock_Override_Resolver::SEARCHABLE_STATUSES,
            array_map( 'sanitize_key', (array) ( $raw['statuses'] ?? [ 'publish' ] ) )
        ) );
        $q_in        = sanitize_key( $raw['q_in'] ?? 'title_sku' );
        $health_mode = sanitize_key( $raw['health_mode'] ?? 'any' );
        return [
            'supplier'    => sanitize_text_field( $raw['supplier'] ?? 'all' ) ?: 'all',
            'match_logic' => ( $raw['match_logic'] ?? 'all' ) === 'any' ? 'any' : 'all',
            'conditions'  => $conditions,
            'statuses'    => $statuses ?: [ 'publish' ],
            // Empty = no stock / health filter.
            'stock'       => array_values( array_intersect( self::STOCK_STATUSES, array_map( 'sanitize_key', (array) ( $raw['stock'] ?? [] ) ) ) ),
            'health'      => array_values( array_intersect( array_keys( Health_Checks::all() ), array_map( 'sanitize_key', (array) ( $raw['health'] ?? [] ) ) ) ),
            'health_mode' => in_array( $health_mode, self::HEALTH_MODES, true ) ? $health_mode : 'any',
            'q'           => trim( sanitize_text_field( $raw['q'] ?? '' ) ),
            'q_case'      => ! empty( $raw['q_case'] ) && $raw['q_case'] !== '0',
            'q_in'        => in_array( $q_in, self::QUICK_SEARCH_IN, true ) ? $q_in : 'title_sku',
        ];
    }

    /* ── Search ────────────────────────────────────────────────────────── */

    /**
     * Every product ID matching the filter: the rule-engine conditions AND
     * the quick search AND the stock / health filters, within the chosen
     * statuses and supplier scope.
     *
     * @return int[]
     */
    public static function find_ids( array $filter ): array {
        $ids = Stock_Override_Resolver::find_product_ids( [
            'supplier'    => $filter['supplier'],
            'match_logic' => $filter['match_logic'],
            'conditions'  => $filter['conditions'],
        ], $filter['statuses'] );

        if ( ! empty( $filter['stock'] ) && $ids ) {
            $stock_ids = Stock_Override_Resolver::find_product_ids( [
                'supplier'    => 'all',
                'match_logic' => 'all',
                'conditions'  => [ [ 'source' => Stock_Override_Resolver::POSTMETA_SOURCE, 'field' => '_stock_status', 'operator' => 'in_list', 'value' => implode( '|', $filter['stock'] ) ] ],
            ], $filter['statuses'] );
            $ids = array_values( array_intersect( $ids, $stock_ids ) );
        }

        if ( ! empty( $filter['health'] ) && $ids ) {
            $ids = self::filter_by_health( $ids, $filter['health'], $filter['health_mode'] ?? 'any', $filter['statuses'] );
        }

        if ( $filter['q'] === '' ) {
            return $ids;
        }

        $quick = [];
        $base  = [ 'source' => Stock_Override_Resolver::POSTMETA_SOURCE, 'operator' => 'contains', 'value' => $filter['q'] ];
        if ( $filter['q_case'] ) {
            $base['case_sensitive'] = true;
        }
        if ( $filter['q_in'] !== 'sku' ) {
            $quick[] = $base + [ 'field' => '__post_title' ];
        }
        if ( $filter['q_in'] !== 'title' ) {
            $quick[] = $base + [ 'field' => '_sku' ];
        }
        $quick_ids = Stock_Override_Resolver::find_product_ids( [
            'supplier'    => 'all',
            'match_logic' => 'any',
            'conditions'  => $quick,
        ], $filter['statuses'] );

        // A product ID finds that product too (links from other screens land here with one, wb_q).
        if ( ctype_digit( $filter['q'] ) && in_array( (int) $filter['q'], array_map( 'intval', $ids ), true ) ) {
            $quick_ids[] = (int) $filter['q'];
        }
        return array_values( array_intersect( $ids, $quick_ids ) );
    }

    /**
     * Narrow $ids by data-health checks: 'any' keeps products failing at
     * least one chosen check, 'all' those failing every one, 'none' those
     * passing them all. One catalog match per check, not per product.
     *
     * @param  int[]    $ids
     * @param  string[] $checks
     * @param  string[] $statuses
     * @return int[]
     */
    private static function filter_by_health( array $ids, array $checks, string $mode, array $statuses ): array {
        $fails = [];
        foreach ( $checks as $check_id ) {
            foreach ( Health_Checks::matching_ids( $check_id, $statuses ) as $id ) {
                $fails[ $id ] = ( $fails[ $id ] ?? 0 ) + 1;
            }
        }
        $need = count( $checks );
        return array_values( array_filter( $ids, static function ( $id ) use ( $fails, $mode, $need ) {
            $n = $fails[ $id ] ?? 0;
            return $mode === 'all' ? $n === $need : ( $mode === 'none' ? $n === 0 : $n > 0 );
        } ) );
    }

    /**
     * One page of results, plus the total and category counts across the
     * whole result set. The sorted ID list is cached per user and filter so
     * paging doesn't re-run the match; Search (fresh = true) always does.
     */
    public static function search( array $filter, int $page, int $per_page, string $sort, string $dir, bool $fresh, array $meta_cols = [] ): array {
        $meta_cols = self::sanitize_meta_columns( $meta_cols );
        $sort      = ( in_array( $sort, self::SORTS, true ) || in_array( self::meta_sort_key( $sort ), $meta_cols, true ) ) ? $sort : 'title';
        $dir      = $dir === 'desc' ? 'DESC' : 'ASC';
        $per_page = in_array( $per_page, self::PER_PAGE_OPTIONS, true ) ? $per_page : 50;

        $cache_key = self::cache_key( [ $filter, $sort, $dir ] );
        $cached    = $fresh ? false : get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            $ids    = $cached['ids'];
            $facets = $cached['facets'];
        } else {
            $ids    = $sort === 'health'
                ? self::sort_ids_by_health( self::find_ids( $filter ), $filter['statuses'], $dir )
                : self::sort_ids( self::find_ids( $filter ), $sort, $dir );
            $facets = self::category_facets( $ids );
            set_transient( $cache_key, [ 'ids' => $ids, 'facets' => $facets ], self::SEARCH_CACHE_TTL );
        }

        $total = count( $ids );
        $pages = max( 1, (int) ceil( $total / $per_page ) );
        $page  = min( max( 1, $page ), $pages );

        return [
            'total'    => $total,
            'page'     => $page,
            'pages'    => $pages,
            'per_page' => $per_page,
            'rows'     => self::rows( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ), $meta_cols ),
            'facets'   => $facets,
            'checks'   => array_map(
                static fn( $c ) => [ 'chip' => $c['chip'], 'label' => $c['label'] ],
                Health_Checks::chip_checks()
            ),
        ];
    }

    /**
     * Search cache key, scoped to the user and to a generation counter that
     * every apply/undo bumps — so results never show pre-change data.
     */
    private static function cache_key( array $parts ): string {
        $generation = (int) get_transient( 'mmi_wb_generation' );
        return 'mmi_wb_s_' . md5( wp_json_encode( $parts ) . '|' . get_current_user_id() . '|' . $generation );
    }

    /** Makes every cached search stale by bumping the generation number cache_key() includes. */
    public static function invalidate_search_cache(): void {
        set_transient( 'mmi_wb_generation', (int) get_transient( 'mmi_wb_generation' ) + 1, DAY_IN_SECONDS );
    }

    /**
     * SQL for one sort column, evaluated per product row `p`. Each matches
     * what that column displays: Categories/Brand sort by the product's
     * alphabetically first term, Supplier by the same first-configured
     * supplier Stock_Override_Resolver::product_supplier() reports.
     */
    private static function sort_expression( string $sort ): string {
        global $wpdb;
        $first_term = static fn( string $taxonomy ): string => "(SELECT MIN(t.name) FROM {$wpdb->term_relationships} tr
            INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = '" . esc_sql( $taxonomy ) . "'
            INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
            WHERE tr.object_id = p.ID)";
        switch ( $sort ) {
            case 'id':         return 'p.ID';
            case 'status':     return 'p.post_status';
            case 'modified':   return 'p.post_modified';
            case 'sku':        return "(SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_sku' LIMIT 1)";
            case 'stock':      return "(SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_stock_status' LIMIT 1)";
            case 'categories': return $first_term( 'product_cat' );
            case 'type':       return $first_term( 'product_type' );
            case 'regular':    return "CAST(NULLIF((SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_regular_price' LIMIT 1), '') AS DECIMAL(20,4))";
            case 'sale':       return "CAST(NULLIF((SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_sale_price' LIMIT 1), '') AS DECIMAL(20,4))";
            case 'stock_qty':  return "CASE WHEN EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_manage_stock' AND meta_value = 'yes')
                THEN CAST(NULLIF((SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '_stock' LIMIT 1), '') AS DECIMAL(20,4)) END";
            case 'brand':      return taxonomy_exists( 'product_brand' ) ? $first_term( 'product_brand' ) : "''";
            case 'supplier':
                $case = [];
                foreach ( Stock_Override_Resolver::supplier_ids() as $sid ) {
                    $key    = esc_sql( '_mmi_supplier_sku_' . $sid );
                    $case[] = "WHEN EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = '{$key}' AND meta_value != '') THEN '" . esc_sql( $sid ) . "'";
                }
                return $case ? 'CASE ' . implode( ' ', $case ) . " ELSE '' END" : "''";
            default:
                $key = self::meta_sort_key( $sort );
                if ( $key !== '' ) {
                    return $wpdb->prepare( "(SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s LIMIT 1)", $key );
                }
                return 'p.post_title';
        }
    }

    /**
     * $ids by how many health checks each fails — most problems first when
     * descending — then by ID, so the order is stable between pages.
     *
     * @return int[]
     */
    private static function sort_ids_by_health( array $ids, array $statuses, string $dir ): array {
        $counts = Health_Checks::failure_counts( $ids, $statuses );
        $sign   = $dir === 'DESC' ? -1 : 1;
        uksort( $counts, static fn( $a, $b ) => ( ( $counts[ $a ] <=> $counts[ $b ] ) ?: ( $a <=> $b ) ) * $sign );
        return array_keys( $counts );
    }

    /** @return int[] $ids in the requested order, empty values last either way. */
    private static function sort_ids( array $ids, string $sort, string $dir ): array {
        if ( empty( $ids ) ) {
            return [];
        }
        global $wpdb;
        $expr  = self::sort_expression( $sort );
        $in    = implode( ',', array_map( 'intval', $ids ) );
        // A number column's empty value is NULL; comparing it with '' would put every 0 last too.
        $empty = in_array( $sort, self::NUMERIC_SORTS, true ) ? 'p.sort_value IS NULL' : "(p.sort_value IS NULL OR p.sort_value = '')";
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints + whitelisted or prepared expressions.
        $sorted = $wpdb->get_col(
            "SELECT p.ID FROM (SELECT p.ID, {$expr} AS sort_value FROM {$wpdb->posts} p WHERE p.ID IN ({$in})) p
             ORDER BY {$empty} ASC, p.sort_value {$dir}, p.ID {$dir}"
        );
        // phpcs:enable
        return array_map( 'intval', $sorted );
    }

    /**
     * How the matched products are currently categorized — the fastest way
     * to spot a wrong category across a result set. "(none)" counts products
     * with no product_cat term at all.
     *
     * @return list<array{id:int,name:string,count:int}>
     */
    public static function category_facets( array $ids ): array {
        if ( empty( $ids ) || ! taxonomy_exists( 'product_cat' ) ) {
            return [];
        }
        global $wpdb;
        $in = implode( ',', array_map( 'intval', $ids ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints only.
        $rows = $wpdb->get_results(
            "SELECT tt.term_id, COUNT(DISTINCT tr.object_id) AS n
             FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
             WHERE tr.object_id IN ({$in})
             GROUP BY tt.term_id ORDER BY n DESC LIMIT " . (int) self::FACET_LIMIT,
            ARRAY_A
        );
        $with_any = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT tr.object_id)
             FROM {$wpdb->term_relationships} tr
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
             WHERE tr.object_id IN ({$in})"
        );
        // phpcs:enable
        $out = [];
        foreach ( $rows ?: [] as $r ) {
            $term = get_term( (int) $r['term_id'], 'product_cat' );
            if ( $term && ! is_wp_error( $term ) ) {
                $out[] = [ 'id' => (int) $term->term_id, 'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ), 'count' => (int) $r['n'] ];
            }
        }
        $none = count( $ids ) - $with_any;
        if ( $none > 0 ) {
            $out[] = [ 'id' => 0, 'name' => '(none)', 'count' => $none ];
        }
        return $out;
    }

    /**
     * Table rows for a page of IDs, with caches primed in one pass each.
     *
     * @return list<array>
     */
    public static function rows( array $ids, array $meta_cols = [] ): array {
        if ( empty( $ids ) ) {
            return [];
        }
        _prime_post_caches( $ids, false, true );
        update_object_term_cache( $ids, 'product' );

        // Featured images, primed in one pass for the thumbnail column.
        $thumbs = [];
        foreach ( $ids as $id ) {
            $thumbs[ $id ] = (int) get_post_meta( $id, '_thumbnail_id', true );
        }
        _prime_post_caches( array_values( array_filter( $thumbs ) ), false, true );

        // "x:{key}": a module's column (mmi_pipeline_workbench_columns), filled below; the rest are meta keys.
        $extra_cols = array_values( array_filter( $meta_cols, static fn( $k ) => str_starts_with( (string) $k, 'x:' ) ) );
        $meta_cols  = array_values( array_diff( $meta_cols, $extra_cols ) );

        $failures  = Health_Checks::failures( $ids );
        $brand_tax = taxonomy_exists( 'product_brand' ) ? 'product_brand' : '';
        $locks     = class_exists( 'MMI_Pipeline_Field_Locks' );
        $rows      = [];
        foreach ( $ids as $id ) {
            $post = get_post( $id );
            if ( ! $post ) {
                continue;
            }
            $rows[] = [
                'id'         => $id,
                'title'      => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
                'status'     => $post->post_status,
                'sku'        => (string) get_post_meta( $id, '_sku', true ),
                'stock'      => (string) get_post_meta( $id, '_stock_status', true ),
                'price'      => (string) get_post_meta( $id, '_price', true ),
                'regular'    => (string) get_post_meta( $id, '_regular_price', true ),
                'sale'       => (string) get_post_meta( $id, '_sale_price', true ),
                'stock_qty'  => get_post_meta( $id, '_manage_stock', true ) === 'yes' ? (string) get_post_meta( $id, '_stock', true ) : null,
                'type'       => self::product_type( $id ),
                'modified'   => $post->post_modified,
                'meta'       => (object) array_combine( $meta_cols, array_map( static fn( $k ) => metadata_exists( 'post', $id, $k ) ? self::meta_text( $id, $k ) : null, $meta_cols ) ),
                'categories' => self::term_list( $id, 'product_cat' ),
                'brands'     => $brand_tax ? self::term_list( $id, $brand_tax ) : [],
                'supplier'   => Stock_Override_Resolver::product_supplier( $id ),
                'health'     => $failures[ $id ] ?? [],
                // Which editable taxonomies imports may not overwrite.
                'locked'     => $locks ? array_values( array_intersect( self::EDITABLE_TAXONOMIES, \MMI_Pipeline_Field_Locks::get( $id ) ) ) : [],
                'thumb'      => $thumbs[ $id ] ? (string) wp_get_attachment_image_url( $thumbs[ $id ], 'thumbnail' ) : '',
                'edit_url'   => get_edit_post_link( $id, 'raw' ),
                'view_url'   => get_permalink( $id ),
            ];
        }
        if ( $extra_cols && $rows ) {
            /**
             * Values for a module's optional columns in the results table, for the rows on screen only and only the
             * columns a person chose (a column may be slow to work out). A value is [ text, tone, title ]: tone is a
             * badge colour (success, info, warning, error or '').
             *
             * @param array<int,array<string,array>> $values id → column key → value
             * @param int[]                          $ids    the rows on screen
             * @param string[]                       $keys   the columns asked for (without "x:")
             */
            $values = (array) apply_filters( 'mmi_pipeline_workbench_column_values', [], array_column( $rows, 'id' ), array_map( static fn( $k ) => substr( $k, 2 ), $extra_cols ) );
            foreach ( $rows as $i => $r ) {
                $rows[ $i ]['extra'] = (object) ( $values[ $r['id'] ] ?? [] );
            }
        }
        return $rows;
    }

    /** A product's type (simple, variable, bundle…) from its product_type term. */
    private static function product_type( int $id ): string {
        $terms = get_the_terms( $id, 'product_type' );
        return is_array( $terms ) && $terms ? (string) $terms[0]->slug : 'simple';
    }

    /** A meta value as table text: arrays/objects as compact JSON. */
    private static function meta_text( int $id, string $key ): string {
        $v = get_post_meta( $id, $key, true );
        return is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v );
    }

    /** "meta:{key}" → key ('' for anything else). */
    private static function meta_sort_key( string $sort ): string {
        return strpos( $sort, 'meta:' ) === 0 ? substr( $sort, 5 ) : '';
    }

    /** @return string[] Distinct, cleaned meta keys, at most MAX_META_COLUMNS. */
    public static function sanitize_meta_columns( array $keys ): array {
        $keys  = array_values( array_unique( array_filter( array_map( [ Stock_Override_Resolver::class, 'sanitize_field_name' ], $keys ) ) ) );
        $extra = array_values( array_filter( $keys, static fn( $k ) => str_starts_with( $k, 'x:' ) ) ); // modules' columns: not meta keys, not in the cap
        return array_merge( array_slice( array_values( array_diff( $keys, $extra ) ), 0, self::MAX_META_COLUMNS ), array_slice( $extra, 0, 20 ) );
    }

    /** @return list<array{id:int,name:string}> */
    private static function term_list( int $id, string $taxonomy ): array {
        $terms = get_the_terms( $id, $taxonomy );
        if ( ! is_array( $terms ) ) {
            return [];
        }
        return array_map( static fn( $t ) => [ 'id' => (int) $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ) ], $terms );
    }

    /* ── Selection ─────────────────────────────────────────────────────── */

    /**
     * Resolve what the user selected to product IDs: either explicit IDs, or
     * "every product matching this filter" minus any unticked ones —
     * re-matched now, so the set is current when the job starts.
     *
     * @return int[]|\WP_Error
     */
    public static function resolve_selection( array $raw ) {
        if ( ( $raw['mode'] ?? '' ) === 'filter' ) {
            $filter  = self::sanitize_filter( (array) ( $raw['filter'] ?? [] ) );
            $exclude = array_flip( array_map( 'absint', (array) ( $raw['exclude'] ?? [] ) ) );
            $ids     = array_values( array_filter( self::find_ids( $filter ), static fn( $id ) => ! isset( $exclude[ $id ] ) ) );
        } else {
            $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $raw['ids'] ?? [] ) ) ) ) );
        }
        if ( empty( $ids ) ) {
            return new \WP_Error( 'empty', 'No products selected.' );
        }
        if ( count( $ids ) > self::MAX_SELECTION ) {
            return new \WP_Error( 'too_many', sprintf( 'That is %s products; the limit per run is %s. Narrow the search first.', number_format( count( $ids ) ), number_format( self::MAX_SELECTION ) ) );
        }
        return $ids;
    }

    /**
     * Validate a one-off action + its settings.
     *
     * @return array{action:string,params:array}|\WP_Error
     */
    public static function sanitize_action( string $action, array $raw_params ) {
        if ( ! Custom_Rule_Actions::is_valid( $action ) ) {
            return new \WP_Error( 'action', 'Pick what to change.' );
        }
        if ( Custom_Rule_Actions::is_stock_action( $action ) ) {
            return new \WP_Error( 'action', 'Force In/Out of Stock only holds as a standing rule (Keep applying); a one-off change would be undone by the next feed sync.' );
        }
        $params = Custom_Rule_Actions::needs_params( $action ) ? Custom_Rule_Actions::sanitize_params( $action, $raw_params ) : [];
        if ( Custom_Rule_Actions::needs_params( $action ) && empty( $params ) ) {
            return new \WP_Error( 'params', sprintf( '"%s" needs its settings filled in.', Custom_Rule_Actions::label_for( $action ) ) );
        }
        return [ 'action' => $action, 'params' => $params ];
    }

    /** Human summary of an action, e.g. "Product categories → Bundles (replace)". */
    public static function action_summary( string $action, array $params ): string {
        $label = Custom_Rule_Actions::label_for( $action );
        if ( $action === 'set_taxonomy_term' ) {
            $tax  = get_taxonomy( $params['taxonomy'] );
            $term = get_term( (int) $params['term_id'] );
            $verb = [ 'replace' => 'Replace with', 'add' => 'Add', 'remove' => 'Remove' ][ $params['mode'] ] ?? 'Set';
            return sprintf( '%s: %s "%s"', $tax ? $tax->labels->name : $params['taxonomy'], $verb, ( $term && ! is_wp_error( $term ) ) ? $term->name : '#' . $params['term_id'] );
        }
        if ( isset( $params['value'] ) && in_array( $action, [ 'set_regular_price', 'set_sale_price' ], true ) ) {
            return $label . ' ' . $params['value'];
        }
        if ( $action === 'set_sale_dates' ) {
            return sprintf( '%s %s → %s', $label, $params['date_from'] ?: '…', $params['date_to'] ?: '…' );
        }
        if ( $action === 'copy_source_field_to_meta' ) {
            return sprintf( 'Copy feed "%s" to meta "%s"', $params['source_field'], $params['meta_key'] );
        }
        if ( $action === 'set_meta' ) {
            return sprintf( 'Meta "%s" → "%s"', $params['meta_key'], $params['meta_value'] );
        }
        if ( $action === 'delete_meta' ) {
            return sprintf( 'Delete meta "%s"', $params['meta_key'] );
        }
        if ( $action === 'replace_in_title' ) {
            return sprintf( 'Title: "%s" → "%s"%s', $params['find'], $params['replace'], ! empty( $params['case_sensitive'] ) ? ' (match case)' : '' );
        }
        if ( $action === 'set_wc_field' ) {
            $def = Custom_Rule_Actions::wc_fields()[ $params['wc_field'] ] ?? [ 'label' => $params['wc_field'] ];
            return sprintf( '%s → %s', $def['label'], Custom_Rule_Actions::wc_field_display( $params['wc_field'], $params['wc_value'] ) );
        }
        return $label;
    }

    /* ── Snapshots — what an action reads and writes on one product ─────── */

    /**
     * The part of a product an action touches, in a comparable, restorable
     * shape. Undo writes `before` back only while the product still equals
     * `after`, so an edit made since the job ran is never clobbered.
     */
    public static function state( int $id, string $action, array $params ): array {
        switch ( $action ) {
            case 'set_taxonomy_term':
                $terms = wp_get_object_terms( $id, $params['taxonomy'], [ 'fields' => 'ids' ] );
                $terms = is_wp_error( $terms ) ? [] : array_map( 'intval', $terms );
                sort( $terms );
                return [ 'terms' => $terms ];

            case 'set_status_publish':
            case 'set_status_draft':
            case 'set_status_pending':
            case 'set_status_private':
                return [ 'status' => (string) get_post_status( $id ) ];

            case 'replace_in_title':
            case 'set_title':
                return [ 'title' => (string) get_post_field( 'post_title', $id, 'raw' ) ];

            case 'set_meta':
            case 'delete_meta':
                // The raw value: an array or object must come back as itself on Undo, not "Array".
                $value = get_post_meta( $id, $params['meta_key'], true );
                return [
                    'exists' => metadata_exists( 'post', $id, $params['meta_key'] ),
                    'value'  => is_scalar( $value ) || $value === null ? (string) $value : $value,
                ];

            case 'set_regular_price':
            case 'set_sale_price':
            case 'clear_sale_price':
                return [
                    'regular' => (string) get_post_meta( $id, '_regular_price', true ),
                    'sale'    => (string) get_post_meta( $id, '_sale_price', true ),
                ];

            case 'set_sale_dates':
                // Y-m-d, the same form Custom_Rule_Actions::apply_sale_dates()
                // compares and writes.
                $product = wc_get_product( $id );
                $from    = $product ? $product->get_date_on_sale_from( 'edit' ) : null;
                $to      = $product ? $product->get_date_on_sale_to( 'edit' ) : null;
                return [ 'from' => $from ? $from->date( 'Y-m-d' ) : '', 'to' => $to ? $to->date( 'Y-m-d' ) : '' ];

            case 'set_stock_status_backorder':
                return [ 'stock_status' => (string) get_post_meta( $id, '_stock_status', true ) ];

            case 'set_backorders_yes':
            case 'set_backorders_notify':
            case 'set_backorders_no':
                return [ 'backorders' => (string) get_post_meta( $id, '_backorders', true ) ];

            case 'enable_manage_stock':
            case 'disable_manage_stock':
                return [ 'manage_stock' => (string) get_post_meta( $id, '_manage_stock', true ) ];

            case 'copy_source_field_to_meta':
                $key = $params['meta_key'];
                return [
                    'exists' => metadata_exists( 'post', $id, $key ),
                    'value'  => is_scalar( $raw = get_post_meta( $id, $key, true ) ) || $raw === null ? (string) $raw : $raw,
                ];

            case 'set_wc_field':
                $product = wc_get_product( $id );
                return [ 'wc_field' => $params['wc_field'], 'value' => $product ? Custom_Rule_Actions::wc_field_value( $product, $params['wc_field'] ) : '' ];
        }
        return [];
    }

    /**
     * What state() would be after the action, without writing — for the
     * preview. Mirrors Custom_Rule_Actions::apply()'s own logic per action.
     */
    public static function predict( int $id, array $before, string $action, array $params ): array {
        switch ( $action ) {
            case 'set_taxonomy_term':
                $term  = (int) $params['term_id'];
                $terms = $before['terms'];
                if ( $params['mode'] === 'remove' ) {
                    $terms = array_values( array_diff( $terms, [ $term ] ) );
                } elseif ( $params['mode'] === 'add' ) {
                    $terms = array_values( array_unique( array_merge( $terms, [ $term ] ) ) );
                } else {
                    $terms = [ $term ];
                }
                sort( $terms );
                return [ 'terms' => $terms ];

            case 'set_status_publish':
            case 'set_status_draft':
            case 'set_status_pending':
            case 'set_status_private':
                return [ 'status' => substr( $action, strlen( 'set_status_' ) ) ];

            case 'replace_in_title':
                $title = Custom_Rule_Actions::changed_value( $id, $action, $params );
                return $title === null ? $before : [ 'title' => $title ];

            case 'set_meta':
                return Custom_Rule_Actions::changed_value( $id, $action, $params ) === null ? $before : [ 'exists' => true, 'value' => (string) $params['meta_value'] ];
            case 'delete_meta':
                return [ 'exists' => false, 'value' => '' ];

            case 'set_regular_price':
                return [ 'regular' => (string) $params['value'], 'sale' => $before['sale'] ];
            case 'set_sale_price':
                return [ 'regular' => $before['regular'], 'sale' => (string) $params['value'] ];
            case 'clear_sale_price':
                return [ 'regular' => $before['regular'], 'sale' => '' ];

            case 'set_sale_dates':
                return [ 'from' => $params['date_from'], 'to' => $params['date_to'] ];

            case 'set_stock_status_backorder':
                return [ 'stock_status' => 'onbackorder' ];

            case 'set_backorders_yes':
            case 'set_backorders_notify':
            case 'set_backorders_no':
                return [ 'backorders' => substr( $action, strlen( 'set_backorders_' ) ) ];

            case 'enable_manage_stock':
                return [ 'manage_stock' => 'yes' ];
            case 'disable_manage_stock':
                return [ 'manage_stock' => 'no' ];

            case 'copy_source_field_to_meta':
                $raw = Stock_Override_Resolver::raw_feed_item( $id )[ $params['source_field'] ] ?? null;
                if ( $raw === null || is_array( $raw ) ) {
                    return $before; // Nothing to copy; apply() leaves it alone too.
                }
                return [ 'exists' => true, 'value' => (string) $raw ];

            case 'set_wc_field':
                $product = wc_get_product( $id );
                if ( ! $product || ! Custom_Rule_Actions::wc_field_applies( $product, $params['wc_field'] ) ) {
                    return $before; // apply() leaves it alone too.
                }
                return [ 'wc_field' => $params['wc_field'], 'value' => (string) $params['wc_value'] ];
        }
        return $before;
    }

    /** Short display text for a state, e.g. "Plugins, Software Bundles". */
    public static function describe( array $state, string $action ): string {
        if ( isset( $state['terms'] ) ) {
            if ( empty( $state['terms'] ) ) {
                return '—';
            }
            $names = [];
            foreach ( $state['terms'] as $tid ) {
                $t       = get_term( (int) $tid );
                $names[] = ( $t && ! is_wp_error( $t ) ) ? html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ) : '#' . $tid;
            }
            return implode( ', ', $names );
        }
        if ( isset( $state['regular'] ) ) {
            return 'Regular ' . ( $state['regular'] !== '' ? $state['regular'] : '—' ) . ' · Sale ' . ( $state['sale'] !== '' ? $state['sale'] : '—' );
        }
        if ( array_key_exists( 'from', $state ) ) {
            return ( $state['from'] ?: '…' ) . ' → ' . ( $state['to'] ?: '…' );
        }
        if ( isset( $state['wc_field'] ) ) {
            return Custom_Rule_Actions::wc_field_display( $state['wc_field'], (string) $state['value'] );
        }
        if ( isset( $state['title'] ) ) {
            return $state['title'];
        }
        if ( array_key_exists( 'exists', $state ) ) {
            $value = is_scalar( $state['value'] ) ? (string) $state['value'] : (string) wp_json_encode( $state['value'] );
            return $state['exists'] ? ( $value !== '' ? $value : '(empty)' ) : '(not set)';
        }
        $value = (string) reset( $state );
        return $value !== '' ? $value : '—';
    }

    /* ── Preview ───────────────────────────────────────────────────────── */

    /**
     * How many of $ids the action would change, with before → after for the
     * first PREVIEW_SAMPLE that would.
     */
    public static function preview( array $ids, string $action, array $params ): array {
        $lock_fields = self::lock_fields( $action, $params );
        $will_change = 0;
        $locked      = 0;
        $sample      = [];
        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            update_object_term_cache( $chunk, 'product' );
            update_meta_cache( 'post', $chunk );
            foreach ( $chunk as $id ) {
                $before = self::state( $id, $action, $params );
                $after  = self::predict( $id, $before, $action, $params );
                if ( $after == $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array value equality.
                    continue;
                }
                $will_change++;
                $is_locked = self::has_locked_field( $id, $lock_fields );
                if ( $is_locked ) {
                    $locked++;
                }
                if ( count( $sample ) < self::PREVIEW_SAMPLE ) {
                    $sample[] = [
                        'id'     => $id,
                        'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
                        'before' => self::describe( $before, $action ),
                        'after'  => self::describe( $after, $action ),
                        'locked' => $is_locked,
                    ];
                }
            }
            wp_cache_flush_runtime();
        }
        return [
            'selected'    => count( $ids ),
            'will_change' => $will_change,
            'unchanged'   => count( $ids ) - $will_change,
            'summary'     => self::action_summary( $action, $params ),
            'sample'      => $sample,
            // Of the products that would change, how many have the field
            // locked against imports. The page subtracts them when the job
            // is set to skip locked products.
            'locked'      => $locked,
            'lock_label'  => self::lock_label( $lock_fields ),
            'lock_mode'   => $lock_fields ? ( self::always_locks( $action ) ? 'always' : 'optional' ) : '',
        ];
    }

    /* ── Field Locks ───────────────────────────────────────────────────── */

    /**
     * Import fields each fixed action writes. Status and backorders aren't
     * listed: no import writes them, so there is nothing to lock.
     */
    const ACTION_LOCK_FIELDS = [
        'set_regular_price'          => [ '_regular_price' ],
        'set_sale_price'             => [ '_sale_price' ],
        'clear_sale_price'           => [ '_sale_price' ],
        'set_sale_dates'             => [ '_sale_price_dates_from', '_sale_price_dates_to' ],
        'set_stock_status_backorder' => [ '_stock_status' ],
        'replace_in_title'           => [ 'post_title' ],
        'enable_manage_stock'        => [ '_manage_stock' ],
        'disable_manage_stock'       => [ '_manage_stock' ],
    ];

    /**
     * The Field Lock keys an action writes, so an import could write over the
     * change: the chosen taxonomy, the copy's target meta key, or the
     * action's fixed fields. Only lockable fields are returned.
     *
     * @return string[]
     */
    public static function lock_fields( string $action, array $params ): array {
        if ( ! class_exists( 'MMI_Pipeline_Field_Locks' ) ) {
            return [];
        }
        if ( $action === 'set_taxonomy_term' ) {
            $fields = [ (string) ( $params['taxonomy'] ?? '' ) ];
        } elseif ( in_array( $action, [ 'copy_source_field_to_meta', 'set_meta', 'delete_meta' ], true ) ) {
            $fields = [ (string) ( $params['meta_key'] ?? '' ) ];
        } elseif ( $action === 'set_wc_field' ) {
            $fields = [ Custom_Rule_Actions::wc_field_writes( (string) ( $params['wc_field'] ?? '' ) ) ];
        } else {
            $fields = self::ACTION_LOCK_FIELDS[ $action ] ?? [];
        }
        return array_values( array_intersect( $fields, array_keys( \MMI_Pipeline_Field_Locks::lockable_fields() ) ) );
    }

    /**
     * A taxonomy change always locks its taxonomy, as the row edit and
     * Product Content's pickers do. Other fields are locked only when the
     * job asks, because they usually follow the supplier feed (prices, stock).
     */
    public static function always_locks( string $action ): bool {
        return $action === 'set_taxonomy_term';
    }

    /** @return array<string,string> Every lockable field → the name the page shows for it. */
    public static function lock_labels(): array {
        if ( ! class_exists( 'MMI_Pipeline_Field_Locks' ) ) {
            return [];
        }
        $labels = [];
        foreach ( \MMI_Pipeline_Field_Locks::lockable_fields() as $field => $label ) {
            $tax              = taxonomy_exists( $field ) ? get_taxonomy( $field ) : null;
            $labels[ $field ] = $tax ? $tax->labels->name : $label;
        }
        return $labels;
    }

    /** "Sale Start Date and Sale End Date" for a list of lock fields. */
    public static function lock_label( array $fields ): string {
        $labels = self::lock_labels();
        return implode( ' and ', array_map( static fn( $f ) => $labels[ $f ] ?? $f, $fields ) );
    }

    /** Whether any of $fields is locked on the product (reads the primed meta cache). */
    private static function has_locked_field( int $id, array $fields ): bool {
        return $fields && array_intersect( $fields, \MMI_Pipeline_Field_Locks::get( $id ) );
    }

    /* ── Apply (job) ───────────────────────────────────────────────────── */

    /**
     * @param array{skip_locked?:bool,add_lock?:bool} $options skip_locked:
     *        leave products whose field is locked against imports alone.
     *        add_lock: lock the field on each changed product (taxonomy
     *        changes always do).
     */
    public static function start_job( array $ids, string $action, array $params, string $filter_label, array $options = [] ): array {
        Workbench_Change_Log::ensure_table();
        $lock_fields = self::lock_fields( $action, $params );
        $job = [
            'id'           => wp_generate_uuid4(),
            'created_at'   => current_time( 'mysql' ),
            'user'         => wp_get_current_user()->display_name,
            'action'       => $action,
            'params'       => $params,
            'summary'      => self::action_summary( $action, $params ),
            'filter_label' => mb_substr( $filter_label, 0, 200 ),
            'total'        => count( $ids ),
            'cursor'       => 0,
            'changed'      => 0,
            'unchanged'    => 0,
            'failed'       => 0,
            'skipped'      => 0,
            'skip_locked'  => $lock_fields && ! empty( $options['skip_locked'] ),
            'add_lock'     => $lock_fields && ( self::always_locks( $action ) || ! empty( $options['add_lock'] ) ),
            'status'       => 'running',
            'undo_cursor'  => 0,
            'undone'       => 0,
            'conflicts'    => 0,
        ];
        Workbench_Change_Log::save_job_ids( $job['id'], $ids );
        Workbench_Change_Log::save_job( $job );
        MMI_Logger::info( "Workbench job {$job['id']} started: {$job['summary']} on {$job['total']} product(s)", [ 'filter' => $job['filter_label'], 'skip_locked' => $job['skip_locked'], 'add_lock' => $job['add_lock'] ], 'sync', 'Product_Workbench' );
        if ( function_exists( 'mmi_data_pipeline_audit' ) ) {
            mmi_data_pipeline_audit( 'workbench.apply', [
                'object_type' => 'workbench_job',
                'object_id'   => $job['id'],
                'outcome'     => 'success',
                'details'     => [ 'action' => $action, 'summary' => $job['summary'], 'filter' => $job['filter_label'], 'products' => $job['total'], 'skip_locked' => $job['skip_locked'], 'add_lock' => $job['add_lock'] ],
            ] );
        }
        return $job;
    }

    /**
     * Process the job's next batch. One request per batch (the client loops),
     * so no single request runs long; a job left half-done can be resumed.
     */
    public static function run_batch( string $job_id, bool $resume = false ): array {
        $job = Workbench_Change_Log::job( $job_id );
        if ( ! $job ) {
            return [ 'error' => 'Unknown job.' ];
        }
        if ( $resume && $job['status'] === 'stopped' && $job['cursor'] < $job['total'] ) {
            $job['status'] = 'running';
            MMI_Logger::info( "Workbench job {$job_id} resumed at {$job['cursor']} of {$job['total']}", [], 'sync', 'Product_Workbench' );
        }
        if ( $job['status'] !== 'running' ) {
            return [ 'job' => $job ];
        }
        $lock = 'mmi_wb_lock_' . $job_id;
        if ( get_transient( $lock ) ) {
            return [ 'job' => $job, 'busy' => true ];
        }
        set_transient( $lock, 1, MINUTE_IN_SECONDS );

        try {
            $ids         = array_slice( Workbench_Change_Log::job_ids( $job_id ), (int) $job['cursor'], self::BATCH_SIZE );
            $rows        = [];
            $lock_fields = self::lock_fields( $job['action'], $job['params'] );
            $skip_locked = $lock_fields && ! empty( $job['skip_locked'] );
            // Jobs started before add_lock existed locked taxonomy changes only.
            $add_lock = $lock_fields && ( $job['add_lock'] ?? self::always_locks( $job['action'] ) );
            update_object_term_cache( $ids, 'product' );
            update_meta_cache( 'post', $ids );
            foreach ( $ids as $id ) {
                try {
                    $before = self::state( $id, $job['action'], $job['params'] );
                    if ( $skip_locked && self::has_locked_field( $id, $lock_fields ) ) {
                        // Counted as skipped only when the job would have
                        // changed it, so the total matches the preview's.
                        $would = self::predict( $id, $before, $job['action'], $job['params'] );
                        if ( $would == $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array value equality.
                            $job['unchanged']++;
                        } else {
                            $job['skipped'] = ( $job['skipped'] ?? 0 ) + 1;
                        }
                        continue;
                    }
                    $raw = $job['action'] === 'copy_source_field_to_meta' ? Stock_Override_Resolver::raw_feed_item( $id ) : [];
                    // A person's job: its own skip-locked switch decides about locks (2026-11-12).
                    Custom_Rule_Actions::apply( $id, $job['action'], $job['params'], $raw, true );
                    clean_post_cache( $id );
                    wp_cache_delete( $id, 'post_meta' );
                    $after = self::state( $id, $job['action'], $job['params'] );
                    if ( $after == $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array value equality.
                        $job['unchanged']++;
                    } else {
                        $job['changed']++;
                        // Lock the changed field against imports, or the next
                        // supplier import writes the feed's value back. Undo
                        // releases only the locks this job added.
                        if ( $add_lock ) {
                            $current = \MMI_Pipeline_Field_Locks::get( $id );
                            $added   = array_values( array_diff( $lock_fields, $current ) );
                            if ( $added ) {
                                \MMI_Pipeline_Field_Locks::set( $id, array_merge( $current, $added ) );
                                $before['locks_added'] = $added;
                            }
                        }
                        $rows[] = [ 'product_id' => $id, 'before' => $before, 'after' => $after ];
                    }
                } catch ( \Throwable $e ) {
                    $job['failed']++;
                    MMI_Logger::error( "Workbench job {$job_id}: product {$id} failed: " . $e->getMessage(), [], 'sync', 'Product_Workbench' );
                }
            }
            Workbench_Change_Log::record( $job_id, $rows );
            $job['cursor'] += count( $ids );
            if ( $job['cursor'] >= $job['total'] || empty( $ids ) ) {
                $job['status'] = 'done';
                $skipped = (int) ( $job['skipped'] ?? 0 );
                MMI_Logger::info( "Workbench job {$job_id} done: {$job['changed']} changed, {$job['unchanged']} unchanged, {$skipped} skipped (field locked against imports), {$job['failed']} failed", [], 'sync', 'Product_Workbench' );
            }
            Workbench_Change_Log::save_job( $job );
            self::invalidate_search_cache();
            wp_cache_flush_runtime();
        } finally {
            delete_transient( $lock );
        }
        return [ 'job' => $job ];
    }

    /** Stop a running job where it is (already-changed products stay changed and can be undone). */
    public static function stop_job( string $job_id ): ?array {
        $job = Workbench_Change_Log::job( $job_id );
        if ( $job && $job['status'] === 'running' ) {
            $job['status'] = 'stopped';
            Workbench_Change_Log::save_job( $job );
        }
        return $job;
    }

    /* ── Undo ──────────────────────────────────────────────────────────── */

    /**
     * Undoes a finished Workbench run, UNDO_BATCH_SIZE rows per call: puts
     * back each product's logged value, unless the product has changed since,
     * and releases the locks the run added. Refuses a running job; a call
     * while another undo batch holds the lock gets busy.
     */
    public static function undo_batch( string $job_id ): array {
        $job = Workbench_Change_Log::job( $job_id );
        if ( ! $job ) {
            return [ 'error' => 'Unknown job.' ];
        }
        if ( $job['status'] === 'running' ) {
            return [ 'error' => 'Stop or finish this run before undoing it.' ];
        }
        if ( $job['status'] === 'undone' ) {
            return [ 'job' => $job ];
        }
        $lock = 'mmi_wb_lock_' . $job_id;
        if ( get_transient( $lock ) ) {
            return [ 'job' => $job, 'busy' => true ];
        }
        set_transient( $lock, 1, MINUTE_IN_SECONDS );

        try {
            if ( $job['status'] !== 'undoing' ) {
                $job['status'] = 'undoing';
                MMI_Logger::info( "Workbench job {$job_id} undo started", [], 'sync', 'Product_Workbench' );
                if ( function_exists( 'mmi_data_pipeline_audit' ) ) {
                    mmi_data_pipeline_audit( 'workbench.undo', [
                        'object_type' => 'workbench_job',
                        'object_id'   => $job_id,
                        'outcome'     => 'success',
                        'details'     => [ 'action' => $job['action'], 'summary' => $job['summary'] ?? '' ],
                    ] );
                }
            }
            $rows = Workbench_Change_Log::rows_to_undo( $job_id, (int) $job['undo_cursor'], self::UNDO_BATCH_SIZE );
            $by_field = $job['action'] === \MMI_Pipeline_Write::ACTION; // a writer's job: each row names its own field
            foreach ( $rows as $row ) {
                $current = $by_field
                    ? \MMI_Pipeline_Write::read( $row['product_id'], (string) ( $row['after']['field'] ?? '' ) )
                    : self::state( $row['product_id'], $job['action'], $job['params'] );
                if ( $current == $row['after'] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array value equality.
                    if ( $by_field ) {
                        \MMI_Pipeline_Write::restore( $row['product_id'], $row['before'] );
                    } else {
                        self::restore( $row['product_id'], $job['action'], $job['params'], $row['before'] );
                    }
                    Workbench_Change_Log::mark( $row['id'], Workbench_Change_Log::ROW_UNDONE );
                    $job['undone']++;
                } else {
                    Workbench_Change_Log::mark( $row['id'], Workbench_Change_Log::ROW_CONFLICT );
                    $job['conflicts']++;
                }
                $job['undo_cursor'] = $row['id'];
            }
            if ( count( $rows ) < self::UNDO_BATCH_SIZE ) {
                $job['status'] = 'undone';
                MMI_Logger::info( "Workbench job {$job_id} undone: {$job['undone']} restored, {$job['conflicts']} left alone (changed since)", [], 'sync', 'Product_Workbench' );
            }
            Workbench_Change_Log::save_job( $job );
            self::invalidate_search_cache();
            wp_cache_flush_runtime();
        } finally {
            delete_transient( $lock );
        }
        return [ 'job' => $job ];
    }

    /** Write a before-state back. */
    private static function restore( int $id, string $action, array $params, array $state ): void {
        switch ( $action ) {
            case 'set_taxonomy_term':
                wp_set_object_terms( $id, array_map( 'intval', $state['terms'] ), $params['taxonomy'], false );
                break;

            case 'set_status_publish':
            case 'set_status_draft':
            case 'set_status_pending':
            case 'set_status_private':
                wp_update_post( [ 'ID' => $id, 'post_status' => $state['status'] ] );
                break;

            case 'replace_in_title':
            case 'set_title':
                wp_update_post( [ 'ID' => $id, 'post_title' => $state['title'] ] );
                break;

            case 'set_regular_price':
            case 'set_sale_price':
            case 'clear_sale_price':
                $product = wc_get_product( $id );
                if ( $product ) {
                    $product->set_regular_price( $state['regular'] );
                    $product->set_sale_price( $state['sale'] );
                    $product->save();
                }
                break;

            case 'set_sale_dates':
                $product = wc_get_product( $id );
                if ( $product ) {
                    $product->set_date_on_sale_from( $state['from'] !== '' ? $state['from'] : null );
                    $product->set_date_on_sale_to( $state['to'] !== '' ? $state['to'] : null );
                    $product->save();
                }
                break;

            case 'set_stock_status_backorder':
                Stock_Override_Resolver::force_stock_status( $id, $state['stock_status'] ?: 'instock' );
                break;

            case 'set_backorders_yes':
            case 'set_backorders_notify':
            case 'set_backorders_no':
                $product = wc_get_product( $id );
                if ( $product ) {
                    $product->set_backorders( $state['backorders'] ?: 'no' );
                    $product->save();
                }
                break;

            case 'enable_manage_stock':
            case 'disable_manage_stock':
                $product = wc_get_product( $id );
                if ( $product ) {
                    $product->set_manage_stock( $state['manage_stock'] === 'yes' );
                    $product->save();
                }
                break;

            case 'copy_source_field_to_meta':
            case 'set_meta':
            case 'delete_meta':
                if ( $state['exists'] ) {
                    update_post_meta( $id, $params['meta_key'], $state['value'] );
                } else {
                    delete_post_meta( $id, $params['meta_key'] );
                }
                break;

            case 'set_wc_field':
                $product = wc_get_product( $id );
                if ( $product ) {
                    try {
                        Custom_Rule_Actions::set_wc_field_value( $product, $params['wc_field'], (string) $state['value'] );
                        $product->save();
                    } catch ( \WC_Data_Exception $e ) {
                        // The value being restored isn't valid now (e.g. a GTIN another product took): leave it.
                    }
                }
                break;
        }

        // Release the locks the change added (`locks_added`). Rows logged
        // before 2.58.6 record a taxonomy lock as `lock_added` (bulk) or
        // `locked_here` (row edit, job-wide) instead, and are still read.
        $release = (array) ( $state['locks_added'] ?? [] );
        if ( $action === 'set_taxonomy_term' && ( ! empty( $params['locked_here'] ) || ! empty( $state['lock_added'] ) ) ) {
            $release[] = $params['taxonomy'];
        }
        if ( $release && class_exists( 'MMI_Pipeline_Field_Locks' ) ) {
            $locked = \MMI_Pipeline_Field_Locks::get( $id );
            \MMI_Pipeline_Field_Locks::set( $id, array_diff( $locked, $release ) );
        }
        clean_post_cache( $id );
    }

    /* ── Row edit: one product's categories or brand ───────────────────── */

    /** Taxonomies the results table can edit in place. */
    const EDITABLE_TAXONOMIES = [ 'product_cat', 'product_brand' ];

    /**
     * Set one product's terms in a taxonomy, from the results table. Locks
     * the field against imports (Field Locks), as Product Titles' category
     * picker does, so the next supplier import can't put the old terms back,
     * and records a one-product job so it appears in Recent changes with Undo.
     *
     * @param  int[] $term_ids
     * @return array|\WP_Error The product's refreshed results row.
     */
    public static function set_product_terms( int $id, string $taxonomy, array $term_ids, array $meta_cols = [] ) {
        if ( ! in_array( $taxonomy, self::EDITABLE_TAXONOMIES, true ) || ! taxonomy_exists( $taxonomy ) ) {
            return new \WP_Error( 'taxonomy', 'That field can’t be edited here.' );
        }
        if ( get_post_type( $id ) !== 'product' ) {
            return new \WP_Error( 'product', 'Unknown product.' );
        }
        $term_ids = array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) );
        if ( $taxonomy === 'product_cat' && empty( $term_ids ) ) {
            return new \WP_Error( 'empty', 'Choose at least one category.' );
        }
        foreach ( $term_ids as $term_id ) {
            if ( ! term_exists( $term_id, $taxonomy ) ) {
                return new \WP_Error( 'term', 'One of those terms no longer exists. Reload and try again.' );
            }
        }

        $params = [ 'taxonomy' => $taxonomy ];
        $before = self::state( $id, 'set_taxonomy_term', $params );
        $set    = wp_set_object_terms( $id, $term_ids, $taxonomy, false );
        if ( is_wp_error( $set ) ) {
            return $set;
        }
        clean_object_term_cache( $id, 'product' );
        $after = self::state( $id, 'set_taxonomy_term', $params );

        if ( $after != $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array value equality.
            if ( class_exists( 'MMI_Pipeline_Field_Locks' ) && ! \MMI_Pipeline_Field_Locks::is_locked( $id, $taxonomy ) ) {
                \MMI_Pipeline_Field_Locks::lock( $id, $taxonomy );
                $params['locked_here'] = true;
            }
            $tax = get_taxonomy( $taxonomy );
            self::record_row_edit( $id, 'set_taxonomy_term', $params, $before, $after,
                sprintf( '%s → %s', $tax ? $tax->labels->name : $taxonomy, self::describe( $after, 'set_taxonomy_term' ) ),
                [ 'taxonomy' => $taxonomy ] );
        }

        return self::rows( [ $id ], self::sanitize_meta_columns( $meta_cols ) )[0] ?? new \WP_Error( 'product', 'Unknown product.' );
    }

    /**
     * Record one product's in-table edit as a finished one-product job, so
     * Recent changes lists it and Undo restores it like any other.
     */
    private static function record_row_edit( int $id, string $action, array $params, array $before, array $after, string $summary, array $audit ): void {
        wc_delete_product_transients( $id );
        Workbench_Change_Log::ensure_table();
        $title = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
        $job   = [
            'id'           => wp_generate_uuid4(),
            'created_at'   => current_time( 'mysql' ),
            'user'         => wp_get_current_user()->display_name,
            'action'       => $action,
            'params'       => $params,
            'summary'      => $summary,
            'filter_label' => mb_substr( sprintf( 'Edited in the table: #%d %s', $id, $title ), 0, 200 ),
            'total'        => 1,
            'cursor'       => 1,
            'changed'      => 1,
            'unchanged'    => 0,
            'failed'       => 0,
            'status'       => 'done',
            'undo_cursor'  => 0,
            'undone'       => 0,
            'conflicts'    => 0,
        ];
        Workbench_Change_Log::save_job_ids( $job['id'], [ $id ] );
        Workbench_Change_Log::record( $job['id'], [ [ 'product_id' => $id, 'before' => $before, 'after' => $after ] ] );
        Workbench_Change_Log::save_job( $job );
        self::invalidate_search_cache();
        MMI_Logger::info( "Workbench row edit {$job['id']}: product {$id} {$summary}", [ 'before' => $before ], 'sync', 'Product_Workbench' );
        if ( function_exists( 'mmi_data_pipeline_audit' ) ) {
            mmi_data_pipeline_audit( 'workbench.edit', [
                'object_type' => 'product',
                'object_id'   => (string) $id,
                'outcome'     => 'success',
                'details'     => $audit + [ 'job' => $job['id'] ],
            ] );
        }
    }

    /**
     * Edit one field of one product from the results table: title, regular
     * or sale price, stock quantity, or a meta column ("meta:{key}"). Goes
     * through the same change actions a bulk job uses, is logged as a
     * one-product job (Undo in Recent changes), and with $lock locks the
     * field against imports.
     *
     * @return array|\WP_Error The product's refreshed row.
     */
    public static function set_product_field( int $id, string $field, string $value, bool $lock, array $meta_cols = [] ) {
        if ( get_post_type( $id ) !== 'product' ) {
            return new \WP_Error( 'product', 'Unknown product.' );
        }
        $meta_key = self::meta_sort_key( $field );
        if ( $meta_key !== '' ) {
            $meta_key = Stock_Override_Resolver::sanitize_field_name( $meta_key );
            if ( $meta_key === '' || Custom_Rule_Actions::is_reserved_meta_key( $meta_key ) ) {
                return new \WP_Error( 'field', 'WooCommerce’s own fields are edited through their columns or Set WooCommerce Field, not as meta.' );
            }
            $action = 'set_meta';
            $params = [ 'meta_key' => $meta_key, 'meta_value' => sanitize_textarea_field( $value ) ];
            $label  = sprintf( 'Meta "%s"', $meta_key );
        } elseif ( $field === 'title' ) {
            $value = trim( sanitize_text_field( $value ) );
            if ( $value === '' ) {
                return new \WP_Error( 'value', 'A product needs a title.' );
            }
            $action = 'set_title';
            $params = [];
            $label  = 'Title';
        } elseif ( $field === 'regular' || $field === 'sale' ) {
            $value = trim( $value );
            if ( $field === 'sale' && $value === '' ) {
                $action = 'clear_sale_price';
                $params = [];
            } else {
                $action = $field === 'regular' ? 'set_regular_price' : 'set_sale_price';
                $params = Custom_Rule_Actions::sanitize_params( $action, [ 'value' => $value ] );
                if ( empty( $params ) ) {
                    return new \WP_Error( 'value', 'Enter a price, e.g. 49.99.' );
                }
            }
            $label = $field === 'regular' ? 'Regular price' : 'Sale price';
        } elseif ( $field === 'stock_qty' ) {
            $action = 'set_wc_field';
            $params = Custom_Rule_Actions::sanitize_params( $action, [ 'wc_field' => 'stock_quantity', 'wc_value' => trim( $value ) ] );
            $product = wc_get_product( $id );
            if ( empty( $params ) ) {
                return new \WP_Error( 'value', 'Enter a whole number.' );
            }
            if ( ! $product || ! Custom_Rule_Actions::wc_field_applies( $product, 'stock_quantity' ) ) {
                return new \WP_Error( 'value', 'This product doesn’t manage stock, so it has no quantity. Turn on Manage stock first.' );
            }
            $label = 'Stock quantity';
        } else {
            return new \WP_Error( 'field', 'That field can’t be edited here.' );
        }

        $before = self::state( $id, $action, $params );
        if ( $action === 'set_title' ) {
            if ( $value !== $before['title'] ) {
                wp_update_post( [ 'ID' => $id, 'post_title' => $value ] );
            }
        } else {
            Custom_Rule_Actions::apply( $id, $action, $params, [], true ); // a person's row edit writes a locked field too
        }
        clean_post_cache( $id );
        wp_cache_delete( $id, 'post_meta' );
        $after = self::state( $id, $action, $params );

        if ( $after != $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array value equality.
            $fields = $action === 'set_title' ? [ 'post_title' ] : self::lock_fields( $action, $params );
            $fields = class_exists( 'MMI_Pipeline_Field_Locks' ) ? array_values( array_intersect( $fields, array_keys( \MMI_Pipeline_Field_Locks::lockable_fields() ) ) ) : [];
            if ( $lock && $fields ) {
                $current = \MMI_Pipeline_Field_Locks::get( $id );
                $added   = array_values( array_diff( $fields, $current ) );
                if ( $added ) {
                    \MMI_Pipeline_Field_Locks::set( $id, array_merge( $current, $added ) );
                    $before['locks_added'] = $added;
                }
            }
            self::record_row_edit( $id, $action, $params, $before, $after,
                sprintf( '%s → %s', $label, self::describe( $after, $action ) ), [ 'field' => $field ] );
        }

        return self::rows( [ $id ], self::sanitize_meta_columns( $meta_cols ) )[0] ?? new \WP_Error( 'product', 'Unknown product.' );
    }

    /** Recent jobs for the Recent Changes table. */
    public static function job_list(): array {
        return array_values( array_map( static function ( $job ) {
            unset( $job['params'] );
            return $job;
        }, Workbench_Change_Log::jobs() ) );
    }

    /* ── Saved searches ────────────────────────────────────────────────── */

    const SAVED_SEARCHES_SETTING = 'mmi_workbench_saved_searches';
    const SAVED_SEARCH_PREFIX    = 'wb:';
    const SAVED_SEARCH_DELETE    = 'mmi_workbench_delete_search';
    const MAX_SAVED_SEARCHES     = 100;

    /** @return array<string,array{label:string,match_logic:string,conditions:array}> slug => search. */
    private static function saved_searches(): array {
        $saved = \MMI_DB::get_setting( self::SAVED_SEARCHES_SETTING, [] );
        return is_array( $saved ) ? $saved : [];
    }

    /**
     * Save a search's conditions under a name. Saving under a name already
     * used replaces that search.
     *
     * @return string|\WP_Error The library id ("wb:slug").
     */
    public static function save_search( string $label, string $match_logic, array $raw_conditions ) {
        $label = trim( sanitize_text_field( $label ) );
        $slug  = sanitize_title( $label );
        if ( $label === '' || $slug === '' ) {
            return new \WP_Error( 'name', 'Give the search a name.' );
        }
        $conditions = array_values( array_filter( array_map( [ Stock_Override_Resolver::class, 'sanitize_condition' ], $raw_conditions ) ) );
        if ( empty( $conditions ) ) {
            return new \WP_Error( 'empty', 'Add at least one condition — a saved search keeps the conditions, not the title/SKU box.' );
        }
        $saved = self::saved_searches();
        if ( ! isset( $saved[ $slug ] ) && count( $saved ) >= self::MAX_SAVED_SEARCHES ) {
            return new \WP_Error( 'full', sprintf( 'There are already %d saved searches. Delete one first.', self::MAX_SAVED_SEARCHES ) );
        }
        $saved[ $slug ] = [
            'label'       => $label,
            'match_logic' => $match_logic === 'any' ? 'any' : 'all',
            'conditions'  => $conditions,
        ];
        \MMI_DB::set_setting( self::SAVED_SEARCHES_SETTING, $saved );
        return self::SAVED_SEARCH_PREFIX . $slug;
    }

    /** Delete a saved search by its library id. False when there was none. */
    public static function delete_search( string $id ): bool {
        if ( strpos( $id, self::SAVED_SEARCH_PREFIX ) !== 0 ) {
            return false;
        }
        $slug  = sanitize_title( substr( $id, strlen( self::SAVED_SEARCH_PREFIX ) ) );
        $saved = self::saved_searches();
        if ( ! isset( $saved[ $slug ] ) ) {
            return false;
        }
        unset( $saved[ $slug ] );
        \MMI_DB::set_setting( self::SAVED_SEARCHES_SETTING, $saved );
        return true;
    }

    /** 'mmi_condition_library' contribution: the Workbench's saved searches. */
    public static function library_sets( array $sets ): array {
        if ( ! class_exists( 'MMI_DB' ) ) {
            return $sets;
        }
        foreach ( self::saved_searches() as $slug => $search ) {
            $sets[] = [
                'id'            => self::SAVED_SEARCH_PREFIX . $slug,
                'group'         => 'Product Workbench',
                'label'         => (string) ( $search['label'] ?? $slug ),
                'match_logic'   => $search['match_logic'] ?? 'all',
                'conditions'    => (array) ( $search['conditions'] ?? [] ),
                'delete_action' => self::SAVED_SEARCH_DELETE,
            ];
        }
        return $sets;
    }
}

add_filter( 'mmi_condition_library', [ Product_Workbench::class, 'library_sets' ] );
