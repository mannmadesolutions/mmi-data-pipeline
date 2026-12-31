<?php
/**
 * Order Item Data Type Handler
 *
 * One row per line of an order: each product, and unless the profile leaves them out each shipping charge and fee, so
 * the rows of an order WooCommerce made add up to its total. An order another program made can keep its tax or shipping
 * on the order alone, or have no lines at all; the order's own total is a column, to compare. Export only: a line can't
 * be imported without its order.
 *
 * Lines are found with one query on WooCommerce's own item table, so the rows are counted and paged as what they are,
 * and read through WC_Order and WC_Order_Item like everything else about an order.
 *
 * @package MannMade\DataPipeline\DataTypes
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Order_Item_Data_Type implements MMI_Data_Type_Handler, MMI_Export_Only_Data_Type {

    /** @var array<int, int> Item ID => order ID, for the edit links of the rows resolved in this request. */
    private array $order_of = [];

    /** Registry key: 'order_item'. */
    public function get_type_key(): string {
        return 'order_item';
    }

    /** Name shown in the data-type picker. */
    public function get_label(): string {
        return __( 'WooCommerce Order Items (one row per item)', 'mmi-data-pipeline' );
    }

    /** The line, then the order it belongs to. */
    public function get_field_schema(): array {
        $fields = [
            'ID'                   => [ 'Line ID', 'integer', 'line', true ],
            'order_id'             => [ 'Order ID', 'integer', 'order' ],
            'order_number'         => [ 'Order Number', 'string', 'order', true ],
            'order_date'           => [ 'Order Date', 'datetime', 'order' ],
            'order_status'         => [ 'Order Status', 'string', 'order' ],
            'line_type'            => [ 'Line Type (product, shipping or fee)', 'string', 'line' ],
            'name'                 => [ 'Name', 'string', 'line', true ],
            'options'              => [ 'Options (e.g. Color: Red)', 'string', 'line' ],
            'sku'                  => [ 'SKU', 'string', 'line' ],
            'product_id'           => [ 'Product ID', 'integer', 'line' ],
            'variation_id'         => [ 'Variation ID', 'integer', 'line' ],
            'quantity'             => [ 'Quantity', 'decimal', 'line' ],
            'unit_price'           => [ 'Price Each', 'decimal', 'amounts' ],
            'subtotal'             => [ 'Subtotal (before discount)', 'decimal', 'amounts' ],
            'discount'             => [ 'Discount', 'decimal', 'amounts' ],
            'total'                => [ 'Total (before tax)', 'decimal', 'amounts' ],
            'tax'                  => [ 'Tax', 'decimal', 'amounts' ],
            'total_with_tax'       => [ 'Total with Tax', 'decimal', 'amounts' ],
            'refunded_quantity'    => [ 'Quantity Refunded', 'decimal', 'amounts' ],
            'refunded_total'       => [ 'Refunded (before tax)', 'decimal', 'amounts' ],
            'order_total'          => [ 'Order Total (repeats on each of its rows)', 'decimal', 'order' ],
            'currency'             => [ 'Currency', 'string', 'order' ],
            'payment_method_title' => [ 'Payment Method', 'string', 'order' ],
            'transaction_id'       => [ 'Transaction ID', 'string', 'order' ],
            'customer_id'          => [ 'Customer ID', 'integer', 'customer' ],
            'billing_first_name'   => [ 'Billing First Name', 'string', 'customer' ],
            'billing_last_name'    => [ 'Billing Last Name', 'string', 'customer' ],
            'billing_company'      => [ 'Billing Company', 'string', 'customer' ],
            'billing_email'        => [ 'Billing Email', 'string', 'customer' ],
            'billing_state'        => [ 'Billing State', 'string', 'customer' ],
            'billing_postcode'     => [ 'Billing Postcode', 'string', 'customer' ],
            'billing_country'      => [ 'Billing Country', 'string', 'customer' ],
            'shipping_state'       => [ 'Shipping State', 'string', 'customer' ],
            'shipping_postcode'    => [ 'Shipping Postcode', 'string', 'customer' ],
            'shipping_country'     => [ 'Shipping Country', 'string', 'customer' ],
        ];
        return array_map(
            static fn( array $f ): array => [ 'label' => $f[0], 'type' => $f[1], 'group' => $f[2], 'required' => $f[3] ?? false ],
            $fields
        );
    }

    /** Lines are keyed by their own ID: two lines of one order can be the same product. */
    public function get_id_field(): string {
        return 'ID';
    }

    /** The edit screen of the order a line belongs to. */
    public function get_edit_url( $id ): string {
        $order_id = $this->order_of[ (int) $id ] ?? (int) wc_get_order_id_by_order_item_id( (int) $id );
        return $order_id ? ( new MMI_Order_Data_Type() )->get_edit_url( $order_id ) : '';
    }

    /**
     * @param array $scope Supports: status (order status slugs without 'wc-'), date_after / date_before (Y-m-d, both
     *                      included, in the site's own time), products_only.
     */
    public function query_records( array $scope, int $limit, int $offset ): array {
        global $wpdb;

        $statuses = array_filter( (array) ( $scope['status'] ?? [] ) );
        $statuses = $statuses ? array_map( static fn( $s ) => 'wc-' . $s, $statuses ) : array_keys( wc_get_order_statuses() );
        $types    = empty( $scope['products_only'] ) ? [ 'line_item', 'shipping', 'fee' ] : [ 'line_item' ];
        $after    = ! empty( $scope['date_after'] ) ? $scope['date_after'] . ' 00:00:00' : '';
        $before   = ! empty( $scope['date_before'] ) ? $scope['date_before'] . ' 23:59:59' : '';
        $values   = array_merge( $types, $statuses );

        if ( self::own_tables() ) {
            [ $table, $id, $type, $status, $date ] = [ $wpdb->prefix . 'wc_orders', 'id', 'type', 'status', 'date_created_gmt' ];
            $after  = $after ? get_gmt_from_date( $after ) : '';
            $before = $before ? get_gmt_from_date( $before ) : '';
        } else {
            [ $table, $id, $type, $status, $date ] = [ $wpdb->posts, 'ID', 'post_type', 'post_status', 'post_date' ];
        }

        $from = "FROM {$wpdb->prefix}woocommerce_order_items i JOIN $table o ON o.$id = i.order_id"
            . ' WHERE i.order_item_type IN (' . self::marks( $types ) . ") AND o.$type = 'shop_order' AND o.$status IN (" . self::marks( $statuses ) . ')';
        foreach ( [ '>=' => $after, '<=' => $before ] as $compare => $when ) {
            if ( $when !== '' ) {
                $from    .= " AND o.$date $compare %s";
                $values[] = $when;
            }
        }

        // phpcs:disable WordPress.DB -- table and column names from the fixed lists above, every value a placeholder
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $from", $values ) );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT i.order_item_id, i.order_id $from ORDER BY i.order_id, i.order_item_id LIMIT %d OFFSET %d", array_merge( $values, [ $limit, $offset ] ) ) );
        // phpcs:enable

        $orders  = [];
        $records = [];
        $ids     = array_values( array_unique( array_map( 'intval', array_column( $rows, 'order_id' ) ) ) );
        foreach ( $ids ? wc_get_orders( [ 'type' => 'shop_order', 'status' => $statuses, 'post__in' => $ids, 'limit' => count( $ids ) ] ) : [] as $order ) {
            $orders[ $order->get_id() ] = $order;
        }
        foreach ( $rows as $row ) {
            $order_id = (int) $row->order_id;
            $this->order_of[ (int) $row->order_item_id ] = $order_id;
            $records[] = [ 'order' => $orders[ $order_id ] ?? false, 'item_id' => (int) $row->order_item_id ];
        }
        return [ 'records' => $records, 'total' => $total ];
    }

    /**
     * @param array{order: \WC_Order|false, item_id: int} $record
     */
    public function resolve_record( $record ): array {
        $order = $record['order'] ?? null;
        $item  = $order instanceof \WC_Order ? $order->get_item( $record['item_id'], false ) : null;
        if ( ! $item ) {
            return [];
        }

        $product  = $item instanceof \WC_Order_Item_Product ? $item : null;
        $quantity = (float) $item->get_quantity();
        $total    = (float) $item->get_total(); // @phpstan-ignore-line -- products, shipping and fees all have it
        $subtotal = $product ? (float) $product->get_subtotal() : $total;
        $tax      = (float) $item->get_total_tax(); // @phpstan-ignore-line -- as above
        $options  = [];
        foreach ( $product ? $product->get_formatted_meta_data( '_', true ) : [] as $meta ) {
            $options[] = wp_strip_all_tags( $meta->display_key ) . ': ' . trim( wp_strip_all_tags( $meta->display_value ) );
        }
        $sold = $product ? $product->get_product() : null;
        $date = $order->get_date_created();

        return [
            'ID'                   => $item->get_id(),
            'order_id'             => $order->get_id(),
            'order_number'         => $order->get_order_number(),
            'order_date'           => $date ? $date->date( 'Y-m-d H:i:s' ) : '',
            'order_status'         => $order->get_status(),
            'line_type'            => $product ? 'product' : $item->get_type(),
            'name'                 => $item->get_name(),
            'options'              => implode( '; ', $options ),
            'sku'                  => $sold ? $sold->get_sku() : '',
            'product_id'           => $product ? $product->get_product_id() : '',
            'variation_id'         => $product && $product->get_variation_id() ? $product->get_variation_id() : '',
            'quantity'             => $quantity,
            'unit_price'           => self::amount( $quantity ? $subtotal / $quantity : $subtotal ),
            'subtotal'             => self::amount( $subtotal ),
            'discount'             => self::amount( $subtotal - $total ),
            'total'                => self::amount( $total ),
            'tax'                  => self::amount( $tax ),
            'total_with_tax'       => self::amount( $total + $tax ),
            'refunded_quantity'    => abs( $order->get_qty_refunded_for_item( $item->get_id(), $item->get_type() ) ),
            'refunded_total'       => self::amount( (float) $order->get_total_refunded_for_item( $item->get_id(), $item->get_type() ) ),
            'order_total'          => $order->get_total(),
            'currency'             => $order->get_currency(),
            'payment_method_title' => $order->get_payment_method_title(),
            'transaction_id'       => $order->get_transaction_id(),
            'customer_id'          => $order->get_customer_id() ?: '',
            'billing_first_name'   => $order->get_billing_first_name(),
            'billing_last_name'    => $order->get_billing_last_name(),
            'billing_company'      => $order->get_billing_company(),
            'billing_email'        => $order->get_billing_email(),
            'billing_state'        => $order->get_billing_state(),
            'billing_postcode'     => $order->get_billing_postcode(),
            'billing_country'      => $order->get_billing_country(),
            'shipping_state'       => $order->get_shipping_state(),
            'shipping_postcode'    => $order->get_shipping_postcode(),
            'shipping_country'     => $order->get_shipping_country(),
        ];
    }

    /** Not possible: the type is export only. */
    public function upsert_record( array $data, ?int $existing_id ): array {
        return [ 'success' => false, 'id' => 0, 'message' => 'Order items can only be exported.', 'action' => 'error' ];
    }

    /** Nothing to find: the type is export only. */
    public function find_existing_id( string $primary_key_field, $primary_value ): ?int {
        return null;
    }

    /** As orders: manage_woocommerce. */
    public function required_capability(): string {
        return 'manage_woocommerce';
    }

    /** Whether the store keeps its orders in WooCommerce's own tables (HPOS) rather than as posts. */
    public static function own_tables(): bool {
        return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /** "%s, %s" for a list of values. */
    public static function marks( array $values ): string {
        return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
    }

    /** An amount as WooCommerce calculates with it, without the noise of floating point. */
    private static function amount( float $amount ): string {
        return wc_format_decimal( $amount, wc_get_rounding_precision(), true );
    }
}
