<?php
/**
 * Custom Rule Actions
 *
 * The action registry and executor for the Product Workbench's standing rules
 * and bulk edits — every action a rule can trigger once matched, beside the
 * two stock actions (force_instock/force_outofstock, owned by
 * Stock_Override_Resolver's tiered real-time resolution). Everything here is
 * bulk-apply only: it runs from Workbench\Standing_Rules::apply_all() and
 * Workbench\Product_Workbench's bulk edits, never from the real-time import
 * path — these are post-import catalog-maintenance actions, not import-time
 * stock resolution.
 *
 * ACTION_GROUPS is the single source of truth for the action <select>'s
 * <optgroup>s (Rule_Builder_View, Product Workbench) and for validating/sanitizing
 * a saved rule's action + action_params (StockOverrideController.php).
 *
 * @package MannMade\DataPipeline
 */

namespace MannMade\DataPipeline;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Custom_Rule_Actions {

    /**
     * group label => [ action key => [ 'label' => ..., 'needs_params' => bool, 'params' => 'taxonomy_term'|'price'|'date_range'|'copy_field_meta'|'wc_field'|'meta_value'|'meta_key'|'find_replace' ] ]
     *
     * The two 'Stock' entries are listed here too (so they render in the same
     * <select>), but are never dispatched by self::apply() — they're handled
     * exclusively by Stock_Override_Resolver's existing tiered resolve()/
     * apply_catalog_page() stock-resolution pass. See is_stock_action().
     */
    const ACTION_GROUPS = [
        'Stock' => [
            'force_outofstock' => [ 'label' => 'Force Out of Stock' ],
            'force_instock'    => [ 'label' => 'Force In Stock' ],
        ],
        'Stock Management' => [
            'set_stock_status_backorder' => [ 'label' => 'Set On Backorder' ],
            'set_backorders_yes'         => [ 'label' => 'Allow Backorders' ],
            'set_backorders_notify'      => [ 'label' => 'Allow Backorders (Notify Customer)' ],
            'set_backorders_no'          => [ 'label' => "Don't Allow Backorders" ],
            'enable_manage_stock'        => [ 'label' => 'Enable Managed Stock' ],
            'disable_manage_stock'       => [ 'label' => 'Disable Managed Stock' ],
        ],
        'Post Status' => [
            'set_status_publish' => [ 'label' => 'Set to Published' ],
            'set_status_draft'   => [ 'label' => 'Set to Draft' ],
            'set_status_pending' => [ 'label' => 'Set to Pending Review' ],
            'set_status_private' => [ 'label' => 'Set to Private' ],
        ],
        'Title' => [
            // Text found anywhere in the title replaced (or removed, with an
            // empty replacement); case-sensitive only when asked.
            'replace_in_title' => [ 'label' => 'Replace Text in Title', 'needs_params' => true, 'params' => 'find_replace' ],
        ],
        'Taxonomy' => [
            'set_taxonomy_term' => [ 'label' => 'Set Taxonomy Term', 'needs_params' => true, 'params' => 'taxonomy_term' ],
        ],
        'WooCommerce' => [
            // One action for every field in WC_FIELDS (shipping class, tax,
            // visibility, dimensions, …), written through the product's own
            // setters.
            'set_wc_field' => [ 'label' => 'Set WooCommerce Field', 'needs_params' => true, 'params' => 'wc_field' ],
        ],
        'Pricing' => [
            'set_regular_price' => [ 'label' => 'Set Regular Price', 'needs_params' => true, 'params' => 'price' ],
            'set_sale_price'    => [ 'label' => 'Set Sale Price', 'needs_params' => true, 'params' => 'price' ],
            'clear_sale_price'  => [ 'label' => 'Clear Sale Price' ],
            'set_sale_dates'    => [ 'label' => 'Set Sale Dates', 'needs_params' => true, 'params' => 'date_range' ],
        ],
        'Meta' => [
            // Writes a matched product's own raw supplier-feed value for
            // action_params.source_field into action_params.meta_key —
            // independent of whether that field is part of the profile's
            // normal Field Mapping/import config. Needs the per-product raw
            // feed record, so apply() takes an optional $raw_item param this
            // one action actually uses (every other action ignores it).
            'copy_source_field_to_meta' => [ 'label' => 'Copy Source Field to Meta', 'needs_params' => true, 'params' => 'copy_field_meta' ],
            // Any custom field but WooCommerce's own (RESERVED_META_KEYS):
            // those go through Set WooCommerce Field, pricing or stock.
            'set_meta'                  => [ 'label' => 'Set Meta Value', 'needs_params' => true, 'params' => 'meta_value' ],
            'delete_meta'               => [ 'label' => 'Delete Meta Key', 'needs_params' => true, 'params' => 'meta_key' ],
        ],
    ];

    /**
     * WooCommerce's own structural/CRUD-owned postmeta keys. The
     * "Copy Source Field to Meta" action must never target one of these —
     * update_post_meta() is a raw write that bypasses WC's own validation
     * (e.g. SKU uniqueness), lookup-table sync (price/stock filtering), and
     * cache invalidation entirely. Targeting _sku specifically would be a
     * direct route to the same duplicate-SKU/primary-key-collision problem
     * already documented elsewhere in this project's Incident History.
     */
    const RESERVED_META_KEYS = [
        '_sku', '_regular_price', '_sale_price', '_price',
        '_stock', '_stock_status', '_manage_stock', '_backorders',
        '_sold_individually', '_virtual', '_downloadable',
        '_weight', '_length', '_width', '_height',
        '_tax_status', '_tax_class', '_thumbnail_id',
        '_product_attributes', '_product_image_gallery',
        '_sale_price_dates_from', '_sale_price_dates_to',
        '_wc_average_rating', '_wc_rating_count', '_wc_review_count',
        '_product_version', '_downloadable_files', '_download_limit', '_download_expiry',
    ];

    /**
     * Product fields "Set WooCommerce Field" can write. field => label,
     * input type ('choice' | 'yesno' | 'decimal' | 'integer' | 'text'), the
     * WC_Product prop behind get_/set_{prop}(), and the import field it
     * writes (for Field Locks and field-conflict warnings). A blank decimal
     * clears the value; a blank low stock amount means the store default.
     * 'managed' fields only apply to products that manage stock: WooCommerce
     * ignores them on any other, so the rule would "change" it every run.
     * Price, stock status, backorders and manage stock have their own
     * actions; SKU is left out (WooCommerce refuses duplicates mid-run).
     */
    const WC_FIELDS = [
        'shipping_class'     => [ 'label' => 'Shipping class', 'type' => 'choice', 'prop' => 'shipping_class_id', 'writes' => 'product_shipping_class' ],
        'tax_status'         => [ 'label' => 'Tax status', 'type' => 'choice', 'prop' => 'tax_status', 'writes' => '_tax_status' ],
        'tax_class'          => [ 'label' => 'Tax class', 'type' => 'choice', 'prop' => 'tax_class', 'writes' => '_tax_class' ],
        'catalog_visibility' => [ 'label' => 'Catalog visibility', 'type' => 'choice', 'prop' => 'catalog_visibility', 'writes' => 'product_visibility' ],
        'featured'           => [ 'label' => 'Featured', 'type' => 'yesno', 'prop' => 'featured', 'writes' => 'product_visibility' ],
        'virtual'            => [ 'label' => 'Virtual', 'type' => 'yesno', 'prop' => 'virtual', 'writes' => '_virtual' ],
        'downloadable'       => [ 'label' => 'Downloadable', 'type' => 'yesno', 'prop' => 'downloadable', 'writes' => '_downloadable' ],
        'sold_individually'  => [ 'label' => 'Sold individually', 'type' => 'yesno', 'prop' => 'sold_individually', 'writes' => '_sold_individually' ],
        'reviews_allowed'    => [ 'label' => 'Reviews allowed', 'type' => 'yesno', 'prop' => 'reviews_allowed', 'writes' => 'comment_status' ],
        'weight'             => [ 'label' => 'Weight', 'type' => 'decimal', 'prop' => 'weight', 'writes' => '_weight', 'unit' => 'weight' ],
        'length'             => [ 'label' => 'Length', 'type' => 'decimal', 'prop' => 'length', 'writes' => '_length', 'unit' => 'dimension' ],
        'width'              => [ 'label' => 'Width', 'type' => 'decimal', 'prop' => 'width', 'writes' => '_width', 'unit' => 'dimension' ],
        'height'             => [ 'label' => 'Height', 'type' => 'decimal', 'prop' => 'height', 'writes' => '_height', 'unit' => 'dimension' ],
        'stock_quantity'     => [ 'label' => 'Stock quantity (managed stock only)', 'type' => 'integer', 'prop' => 'stock_quantity', 'writes' => '_stock', 'managed' => true ],
        'low_stock_amount'   => [ 'label' => 'Low stock threshold (managed stock only)', 'type' => 'integer', 'prop' => 'low_stock_amount', 'writes' => '_low_stock_amount', 'blank' => true, 'managed' => true ],
        'purchase_note'      => [ 'label' => 'Purchase note', 'type' => 'text', 'prop' => 'purchase_note', 'writes' => '_purchase_note', 'blank' => true ],
        'menu_order'         => [ 'label' => 'Menu order', 'type' => 'integer', 'prop' => 'menu_order', 'writes' => 'menu_order' ],
        'global_unique_id'   => [ 'label' => 'GTIN, UPC, EAN or ISBN', 'type' => 'text', 'prop' => 'global_unique_id', 'writes' => '_global_unique_id', 'blank' => true ],
    ];

    /** The action's name for WooCommerce's Standard tax class (stored as ''). */
    const STANDARD_TAX_CLASS = 'standard';

    /** WC_FIELDS this WooCommerce version has setters for, with units in the labels. */
    public static function wc_fields(): array {
        $out = [];
        foreach ( self::WC_FIELDS as $field => $def ) {
            if ( ! method_exists( 'WC_Product', 'set_' . $def['prop'] ) ) {
                continue;
            }
            if ( ! empty( $def['unit'] ) ) {
                $def['label'] .= ' (' . get_option( 'woocommerce_' . $def['unit'] . '_unit' ) . ')';
            }
            $out[ $field ] = $def;
        }
        return $out;
    }

    /** value => label for a 'choice' or 'yesno' field. */
    public static function wc_field_choices( string $field ): array {
        $def = self::wc_fields()[ $field ] ?? null;
        if ( ! $def ) {
            return [];
        }
        if ( $def['type'] === 'yesno' ) {
            return [ 'yes' => 'Yes', 'no' => 'No' ];
        }
        switch ( $field ) {
            case 'shipping_class':
                $choices = [ '0' => 'No shipping class' ];
                $terms   = get_terms( [ 'taxonomy' => 'product_shipping_class', 'hide_empty' => false, 'orderby' => 'name' ] );
                foreach ( is_wp_error( $terms ) ? [] : $terms as $term ) {
                    $choices[ (string) $term->term_id ] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
                }
                return $choices;
            case 'tax_status':
                return [ 'taxable' => 'Taxable', 'shipping' => 'Shipping only', 'none' => 'None' ];
            case 'tax_class':
                // WooCommerce's Standard class is '', the picker's "Choose…";
                // the action calls it 'standard' (see wc_field_value()).
                $choices = function_exists( 'wc_get_product_tax_class_options' ) ? wc_get_product_tax_class_options() : [ '' => 'Standard' ];
                $choices = [ self::STANDARD_TAX_CLASS => $choices[''] ?? 'Standard' ] + array_diff_key( $choices, [ '' => true ] );
                return $choices;
            case 'catalog_visibility':
                return function_exists( 'wc_get_product_visibility_options' ) ? wc_get_product_visibility_options() : [];
        }
        return [];
    }

    /** Whether the action can write $field on this product (see 'managed'). */
    public static function wc_field_applies( \WC_Product $product, string $field ): bool {
        return empty( self::WC_FIELDS[ $field ]['managed'] ) || $product->get_manage_stock( 'edit' );
    }

    /** A product's current value for a WC_FIELDS field, as the string the action stores. */
    public static function wc_field_value( \WC_Product $product, string $field ): string {
        $def = self::WC_FIELDS[ $field ] ?? null;
        if ( ! $def ) {
            return '';
        }
        $value = $product->{ 'get_' . $def['prop'] }( 'edit' );
        if ( $def['type'] === 'yesno' ) {
            return $value ? 'yes' : 'no';
        }
        if ( $field === 'tax_class' && (string) $value === '' ) {
            return self::STANDARD_TAX_CLASS;
        }
        return $value === null ? '' : (string) $value;
    }

    /** Set a WC_FIELDS field from its stored string (the caller saves). */
    public static function set_wc_field_value( \WC_Product $product, string $field, string $value ): void {
        $def = self::WC_FIELDS[ $field ] ?? null;
        if ( ! $def ) {
            return;
        }
        switch ( $def['type'] ) {
            case 'yesno':
                $value = $value === 'yes';
                break;
            case 'integer':
                $value = $value === '' ? '' : (int) $value;
                break;
        }
        if ( $field === 'shipping_class' ) {
            $value = (int) $value;
        }
        if ( $field === 'tax_class' && $value === self::STANDARD_TAX_CLASS ) {
            $value = '';
        }
        $product->{ 'set_' . $def['prop'] }( $value );
    }

    /** "Shipping class: Heavy" — a stored value as the page shows it. */
    public static function wc_field_display( string $field, string $value ): string {
        $choices = self::wc_field_choices( $field );
        if ( isset( $choices[ $value ] ) ) {
            return $choices[ $value ];
        }
        return $value !== '' ? $value : '—';
    }

    /** The import / lock field a WC_FIELDS field writes ('' for an unknown one). */
    public static function wc_field_writes( string $field ): string {
        return self::WC_FIELDS[ $field ]['writes'] ?? '';
    }

    /* ── Registry lookups ────────────────────────────────────────────────── */

    /** Whether the action is listed in ACTION_GROUPS. */
    public static function is_valid( string $action ): bool {
        foreach ( self::ACTION_GROUPS as $actions ) {
            if ( array_key_exists( $action, $actions ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether the action is a stock override, which Stock_Override_Resolver applies rather than apply(). */
    public static function is_stock_action( string $action ): bool {
        return in_array( $action, Stock_Override_Resolver::VALID_OVERRIDES, true );
    }

    /** The action's label for the rule builder, or the key itself when it is unknown. */
    public static function label_for( string $action ): string {
        foreach ( self::ACTION_GROUPS as $actions ) {
            if ( isset( $actions[ $action ] ) ) {
                return $actions[ $action ]['label'];
            }
        }
        return $action;
    }

    /** Whether the action needs action_params to be saved with it. */
    public static function needs_params( string $action ): bool {
        foreach ( self::ACTION_GROUPS as $actions ) {
            if ( isset( $actions[ $action ] ) ) {
                return ! empty( $actions[ $action ]['needs_params'] );
            }
        }
        return false;
    }

    /** The kind of params form an action needs ('' when it needs none). */
    public static function param_type( string $action ): string {
        foreach ( self::ACTION_GROUPS as $actions ) {
            if ( isset( $actions[ $action ] ) ) {
                return $actions[ $action ]['params'] ?? '';
            }
        }
        return '';
    }

    /* ── Sanitization (used by the AJAX save/apply handlers) ──────────────── */

    /**
     * @param  string $action
     * @param  array  $raw     Raw, unsanitized action_params from $_POST.
     * @return array           Sanitized params, or [] if the action needs none
     *                         or the supplied params don't pass validation.
     */
    public static function sanitize_params( string $action, array $raw ): array {
        switch ( self::param_type( $action ) ) {
            case 'taxonomy_term':
                $taxonomy = sanitize_key( $raw['taxonomy'] ?? '' );
                $term_id  = absint( $raw['term_id'] ?? 0 );
                $mode     = in_array( $raw['mode'] ?? '', [ 'replace', 'add', 'remove' ], true ) ? $raw['mode'] : 'replace';
                if ( $taxonomy === '' || $term_id <= 0 || ! taxonomy_exists( $taxonomy ) ) {
                    return [];
                }
                return [ 'taxonomy' => $taxonomy, 'term_id' => $term_id, 'mode' => $mode ];

            case 'price':
                $value = isset( $raw['value'] ) ? wc_format_decimal( sanitize_text_field( (string) $raw['value'] ) ) : '';
                return ( $value !== '' && is_numeric( $value ) ) ? [ 'value' => $value ] : [];

            case 'date_range':
                return [
                    'date_from' => self::sanitize_date( (string) ( $raw['date_from'] ?? '' ) ),
                    'date_to'   => self::sanitize_date( (string) ( $raw['date_to'] ?? '' ) ),
                ];

            case 'wc_field':
                $field = sanitize_key( (string) ( $raw['wc_field'] ?? '' ) );
                $def   = self::wc_fields()[ $field ] ?? null;
                if ( ! $def ) {
                    return [];
                }
                $value = trim( (string) ( $raw['wc_value'] ?? '' ) );
                switch ( $def['type'] ) {
                    case 'choice':
                    case 'yesno':
                        if ( ! array_key_exists( $value, self::wc_field_choices( $field ) ) ) {
                            return [];
                        }
                        break;
                    case 'decimal':
                        if ( $value === '' ) {
                            break; // Clears it.
                        }
                        // A typo must not turn into "clear": wc_format_decimal('abc') is ''.
                        $value = wc_format_decimal( sanitize_text_field( $value ) );
                        if ( $value === '' || ! is_numeric( $value ) || (float) $value < 0 ) {
                            return [];
                        }
                        break;
                    case 'integer':
                        if ( $value === '' && ! empty( $def['blank'] ) ) {
                            break;
                        }
                        if ( ! preg_match( '/^-?\d+$/', $value ) ) {
                            return [];
                        }
                        break;
                    default:
                        $value = $field === 'purchase_note' ? wp_kses_post( $value ) : sanitize_text_field( $value );
                        if ( $value === '' && empty( $def['blank'] ) ) {
                            return [];
                        }
                }
                return [ 'wc_field' => $field, 'wc_value' => $value ];

            case 'copy_field_meta':
                $source_field = sanitize_text_field( (string) ( $raw['source_field'] ?? '' ) );
                $meta_key     = Stock_Override_Resolver::sanitize_field_name( $raw['meta_key'] ?? '' );
                if ( $source_field === '' || $meta_key === '' || self::is_reserved_meta_key( $meta_key ) ) {
                    return [];
                }
                return [ 'source_field' => $source_field, 'meta_key' => $meta_key ];

            case 'meta_value':
            case 'meta_key':
                $meta_key = Stock_Override_Resolver::sanitize_field_name( $raw['meta_key'] ?? '' );
                if ( $meta_key === '' || self::is_reserved_meta_key( $meta_key ) ) {
                    return [];
                }
                return self::param_type( $action ) === 'meta_key'
                    ? [ 'meta_key' => $meta_key ]
                    : [ 'meta_key' => $meta_key, 'meta_value' => sanitize_textarea_field( (string) ( $raw['meta_value'] ?? '' ) ) ];

            case 'find_replace':
                // Kept as typed, spaces included (" - " is a find worth making):
                // wp_strip_all_tags() would trim them, so tags and line breaks go by hand.
                $plain = static fn( $v ): string => mb_substr( str_replace( [ "\r", "\n", "\t" ], ' ', strip_tags( (string) $v ) ), 0, 200 );
                $find  = $plain( $raw['find'] ?? '' );
                if ( trim( $find ) === '' ) {
                    return [];
                }
                return [
                    'find'           => $find,
                    'replace'        => $plain( $raw['replace'] ?? '' ),
                    'case_sensitive' => ! empty( $raw['case_sensitive'] ) && $raw['case_sensitive'] !== '0' ? '1' : '',
                ];

            default:
                return [];
        }
    }

    /**
     * Whether a meta key is one of WooCommerce's own. Compared without case:
     * the postmeta key column's collation treats "_Price" as "_price".
     */
    public static function is_reserved_meta_key( string $meta_key ): bool {
        return in_array( strtolower( $meta_key ), self::RESERVED_META_KEYS, true );
    }

    /** A valid Y-m-d date, or '' for anything else. */
    private static function sanitize_date( string $value ): string {
        $value = sanitize_text_field( $value );
        if ( $value === '' ) {
            return '';
        }
        $d = \DateTime::createFromFormat( 'Y-m-d', $value );
        return ( $d && $d->format( 'Y-m-d' ) === $value ) ? $value : '';
    }

    /* ── Execution ───────────────────────────────────────────────────────── */

    /**
     * Apply a non-stock custom-rule action to one product.
     *
     * Never called for a stock action (force_instock/force_outofstock) —
     * those run exclusively through Stock_Override_Resolver's existing
     * tiered resolve()/force_stock_status() path. See is_stock_action().
     *
     * @param  int    $product_id
     * @param  string $action
     * @param  array  $params      Already-sanitized action_params.
     * @param  array  $raw_item    The matched product's raw supplier feed
     *                             record, when available (only
     *                             copy_source_field_to_meta uses this;
     *                             every other action ignores it).
     * @param  bool   $force       A person's own change (Product Workbench row
     *                             edit or job, which has its own skip-locked
     *                             switch): writes a locked taxonomy too.
     *                             Automated callers (standing rules, catalog
     *                             runs) leave it false.
     * @return bool                True when the product was actually changed.
     */
    public static function apply( int $product_id, string $action, array $params, array $raw_item = [], bool $force = false ): bool {
        switch ( $action ) {

            case 'set_stock_status_backorder':
                $product = wc_get_product( $product_id );
                if ( ! $product || $product->get_stock_status() === 'onbackorder' ) {
                    return false;
                }
                Stock_Override_Resolver::force_stock_status( $product_id, 'onbackorder' );
                return true;

            case 'set_backorders_yes':
            case 'set_backorders_notify':
            case 'set_backorders_no':
                $target_map = [
                    'set_backorders_yes'    => 'yes',
                    'set_backorders_notify' => 'notify',
                    'set_backorders_no'     => 'no',
                ];
                $product = wc_get_product( $product_id );
                if ( ! $product ) {
                    return false;
                }
                $target = $target_map[ $action ];
                if ( $product->get_backorders( 'edit' ) === $target ) {
                    return false;
                }
                $product->set_backorders( $target );
                $product->save();
                return true;

            case 'enable_manage_stock':
            case 'disable_manage_stock':
                $product = wc_get_product( $product_id );
                if ( ! $product ) {
                    return false;
                }
                $target = ( $action === 'enable_manage_stock' );
                if ( (bool) $product->get_manage_stock( 'edit' ) === $target ) {
                    return false;
                }
                $product->set_manage_stock( $target );
                $product->save();
                return true;

            case 'set_status_publish':
            case 'set_status_draft':
            case 'set_status_pending':
            case 'set_status_private':
                $status_map = [
                    'set_status_publish' => 'publish',
                    'set_status_draft'   => 'draft',
                    'set_status_pending' => 'pending',
                    'set_status_private' => 'private',
                ];
                $target = $status_map[ $action ];
                $post   = get_post( $product_id );
                if ( ! $post || $post->post_status === $target ) {
                    return false;
                }
                wp_update_post( [ 'ID' => $product_id, 'post_status' => $target ] );
                return true;

            case 'set_taxonomy_term':
                return self::apply_taxonomy_term( $product_id, $params, $force );

            case 'set_regular_price':
            case 'set_sale_price':
                $product = wc_get_product( $product_id );
                if ( ! $product ) {
                    return false;
                }
                $value = isset( $params['value'] ) ? (string) $params['value'] : '';
                if ( $action === 'set_regular_price' ) {
                    if ( (string) $product->get_regular_price( 'edit' ) === $value ) {
                        return false;
                    }
                    $product->set_regular_price( $value );
                } else {
                    if ( (string) $product->get_sale_price( 'edit' ) === $value ) {
                        return false;
                    }
                    $product->set_sale_price( $value );
                }
                $product->save();
                return true;

            case 'clear_sale_price':
                $product = wc_get_product( $product_id );
                if ( ! $product || (string) $product->get_sale_price( 'edit' ) === '' ) {
                    return false;
                }
                $product->set_sale_price( '' );
                $product->save();
                return true;

            case 'set_sale_dates':
                return self::apply_sale_dates( $product_id, $params );

            case 'copy_source_field_to_meta':
                return self::apply_copy_source_field_to_meta( $product_id, $params, $raw_item );

            case 'set_wc_field':
                return self::apply_wc_field( $product_id, $params );

            case 'set_meta':
            case 'delete_meta':
            case 'replace_in_title':
                $after = self::changed_value( $product_id, $action, $params );
                if ( $after === null ) {
                    return false;
                }
                if ( $action === 'replace_in_title' ) {
                    wp_update_post( [ 'ID' => $product_id, 'post_title' => $after ] );
                } elseif ( $action === 'set_meta' ) {
                    update_post_meta( $product_id, $params['meta_key'], $after );
                } else {
                    delete_post_meta( $product_id, $params['meta_key'] );
                }
                return true;

            default:
                return false;
        }
    }

    /**
     * What a meta or title action would leave, or null when it changes
     * nothing (also what the Workbench preview shows). delete_meta returns ''.
     */
    public static function changed_value( int $product_id, string $action, array $params ): ?string {
        $key = (string) ( $params['meta_key'] ?? '' );
        switch ( $action ) {
            case 'set_meta':
                if ( $key === '' || self::is_reserved_meta_key( $key ) ) {
                    return null;
                }
                $value   = (string) ( $params['meta_value'] ?? '' );
                $current = get_post_meta( $product_id, $key, true );
                return metadata_exists( 'post', $product_id, $key ) && is_scalar( $current ) && (string) $current === $value ? null : $value;

            case 'delete_meta':
                return ( $key !== '' && ! self::is_reserved_meta_key( $key ) && metadata_exists( 'post', $product_id, $key ) ) ? '' : null;

            case 'replace_in_title':
                $title = (string) get_post_field( 'post_title', $product_id, 'raw' );
                $find  = (string) ( $params['find'] ?? '' );
                if ( $find === '' ) {
                    return null;
                }
                $new = ! empty( $params['case_sensitive'] )
                    ? str_replace( $find, (string) $params['replace'], $title )
                    : str_ireplace( $find, (string) $params['replace'], $title );
                $new = trim( preg_replace( '/\s{2,}/u', ' ', $new ) );
                return ( $new === $title || $new === '' ) ? null : $new;
        }
        return null;
    }

    /** Adds, removes or replaces one term on the product (mode add|remove|replace); false when nothing changed or the taxonomy is locked and $force is off. */
    private static function apply_taxonomy_term( int $product_id, array $params, bool $force = false ): bool {
        $taxonomy = $params['taxonomy'] ?? '';
        $term_id  = (int) ( $params['term_id'] ?? 0 );
        $mode     = $params['mode'] ?? 'replace';

        if ( $taxonomy === '' || $term_id <= 0 || ! taxonomy_exists( $taxonomy ) ) {
            return false;
        }

        // A locked taxonomy was set by a person; a standing rule re-applied by
        // every catalog run must not overwrite, add to or remove from it
        // (2026-11-12: it did, in all three modes).
        if ( ! $force && class_exists( '\\MMI_Pipeline_Field_Locks' ) && \MMI_Pipeline_Field_Locks::is_locked( $product_id, $taxonomy ) ) {
            return false;
        }

        $current = wp_get_object_terms( $product_id, $taxonomy, [ 'fields' => 'ids' ] );
        if ( is_wp_error( $current ) ) {
            $current = [];
        }
        $current = array_map( 'intval', $current );

        if ( $mode === 'remove' ) {
            if ( ! in_array( $term_id, $current, true ) ) {
                return false;
            }
            wp_remove_object_terms( $product_id, $term_id, $taxonomy );
            return true;
        }

        if ( $mode === 'add' ) {
            if ( in_array( $term_id, $current, true ) ) {
                return false;
            }
            wp_set_object_terms( $product_id, array_merge( $current, [ $term_id ] ), $taxonomy, true );
            return true;
        }

        // replace
        if ( count( $current ) === 1 && $current[0] === $term_id ) {
            return false;
        }
        wp_set_object_terms( $product_id, [ $term_id ], $taxonomy, false );
        return true;
    }

    /**
     * Write a matched product's own raw feed value for $params['source_field']
     * into the postmeta key $params['meta_key'] — literally, whatever the
     * supplier's feed currently says for that field on this product, not an
     * admin-typed constant. Works regardless of whether $params['source_field']
     * is part of the profile's normal Field Mapping config; $raw_item is
     * already scoped to the matched product's own feed record by the caller
     * (Standing_Rules::apply_all() reads it with
     * Stock_Override_Resolver::raw_feed_item()).
     */
    private static function apply_copy_source_field_to_meta( int $product_id, array $params, array $raw_item ): bool {
        $source_field = $params['source_field'] ?? '';
        $meta_key     = $params['meta_key']     ?? '';
        if ( $source_field === '' || $meta_key === '' ) {
            return false;
        }

        // Belt-and-suspenders for a rule saved before RESERVED_META_KEYS
        // existed, or before the source-field picker excluded array-shaped
        // feed fields — sanitize_params() already blocks both for any rule
        // saved from now on, but a rule saved earlier is still applied via
        // its stored action_params, not re-sanitized on every run.
        if ( self::is_reserved_meta_key( $meta_key ) ) {
            return false;
        }
        if ( isset( $raw_item[ $source_field ] ) && is_array( $raw_item[ $source_field ] ) ) {
            // Nested/array-shaped feed value — this flat action has no
            // dot/bracket path support. Casting it to string would silently
            // write the literal string "Array" via PHP's (string) cast.
            return false;
        }

        $new_value = isset( $raw_item[ $source_field ] ) ? (string) $raw_item[ $source_field ] : '';
        $current   = (string) get_post_meta( $product_id, $meta_key, true );
        if ( $current === $new_value ) {
            return false;
        }

        update_post_meta( $product_id, $meta_key, $new_value );
        return true;
    }

    /** Sets one WC_FIELDS field on the product; false when it doesn't apply to this product type, already holds the value, or WooCommerce rejects it. */
    private static function apply_wc_field( int $product_id, array $params ): bool {
        $field   = (string) ( $params['wc_field'] ?? '' );
        $value   = (string) ( $params['wc_value'] ?? '' );
        $product = wc_get_product( $product_id );
        if ( ! $product || ! isset( self::wc_fields()[ $field ] ) || ! self::wc_field_applies( $product, $field )
            || self::wc_field_value( $product, $field ) === $value ) {
            return false;
        }
        try {
            self::set_wc_field_value( $product, $field, $value );
            $product->save();
        } catch ( \WC_Data_Exception $e ) {
            // e.g. a GTIN another product already uses: leave this one as it is.
            return false;
        }
        return true;
    }

    /** Sets the product's sale start and end dates (Y-m-d, '' clears one); false when both already match. */
    private static function apply_sale_dates( int $product_id, array $params ): bool {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return false;
        }

        $from = $params['date_from'] ?? '';
        $to   = $params['date_to']   ?? '';

        $cur_from = $product->get_date_on_sale_from( 'edit' );
        $cur_to   = $product->get_date_on_sale_to( 'edit' );
        $cur_from_str = $cur_from ? $cur_from->date( 'Y-m-d' ) : '';
        $cur_to_str   = $cur_to   ? $cur_to->date( 'Y-m-d' )   : '';

        $changed = false;
        if ( $from !== $cur_from_str ) {
            $product->set_date_on_sale_from( $from !== '' ? $from : null );
            $changed = true;
        }
        if ( $to !== $cur_to_str ) {
            $product->set_date_on_sale_to( $to !== '' ? $to : null );
            $changed = true;
        }
        if ( $changed ) {
            $product->save();
        }
        return $changed;
    }
}
