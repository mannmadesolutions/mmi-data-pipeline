<?php
/**
 * Customer Data Type Handler (Phase 2)
 *
 * Dedicated handler, not a filtered reuse of a generic User handler:
 * WC customers need lifetime-spend/order-count aggregate fields a generic
 * user export shouldn't carry, and billing/shipping is WC-specific user
 * meta, not a core user field.
 *
 * Registered customers are users with the 'customer' role. People who checked
 * out as guests have no user: they are the email addresses on orders without
 * one, one row per address, with the name and address of their last order.
 * Read from the orders themselves rather than wc_customer_lookup, which is
 * empty on a store that turned WooCommerce Analytics off. The profile's 'who'
 * scope picks registered customers (as before), guests, or both.
 *
 * @package MannMade\DataPipeline\DataTypes
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Customer_Data_Type implements MMI_Data_Type_Handler {

    /** Billing and shipping fields: user meta on a registered customer, get_{field}() on a guest's last order. */
    private const ADDRESS = [
        'billing_first_name', 'billing_last_name', 'billing_company', 'billing_phone', 'billing_address_1', 'billing_address_2',
        'billing_city', 'billing_state', 'billing_postcode', 'billing_country',
        'shipping_first_name', 'shipping_last_name', 'shipping_company', 'shipping_address_1', 'shipping_address_2',
        'shipping_city', 'shipping_state', 'shipping_postcode', 'shipping_country',
    ];

    /** Fields added later: on in new profiles, off in the ones that were there before (see MMI_Data_Type_Handler::get_field_schema()). */
    private const ADDED = [ 'enabled' => false, 'on_new' => true ];

    /** 'customer'. */
    public function get_type_key(): string {
        return 'customer';
    }

    /** Name shown in the data-type picker. */
    public function get_label(): string {
        return __( 'WooCommerce Customers', 'mmi-data-pipeline' );
    }

    /** Core user fields, order count and lifetime spend, and WooCommerce billing/shipping fields. */
    public function get_field_schema(): array {
        return [
            'ID'                  => [ 'label' => 'Customer ID',    'type' => 'integer', 'group' => 'core',     'required' => true ],
            'user_email'          => [ 'label' => 'Email',          'type' => 'string',  'group' => 'core',      'required' => true ],
            'user_login'          => [ 'label' => 'Username',       'type' => 'string',  'group' => 'core',      'required' => false ],
            'display_name'        => [ 'label' => 'Display Name',   'type' => 'string',  'group' => 'core',      'required' => false ],
            'user_registered'     => [ 'label' => 'Registered Date', 'type' => 'datetime', 'group' => 'core',    'required' => false ],
            'order_count'         => [ 'label' => 'Order Count',    'type' => 'integer',  'group' => 'stats',    'required' => false ],
            'total_spent'         => [ 'label' => 'Lifetime Spend', 'type' => 'decimal',  'group' => 'stats',    'required' => false ],
            'billing_first_name'  => [ 'label' => 'Billing First Name', 'type' => 'string', 'group' => 'billing', 'required' => false ],
            'billing_last_name'   => [ 'label' => 'Billing Last Name',  'type' => 'string', 'group' => 'billing', 'required' => false ],
            'billing_phone'       => [ 'label' => 'Billing Phone',  'type' => 'string',  'group' => 'billing',   'required' => false ],
            'billing_address_1'   => [ 'label' => 'Billing Address 1', 'type' => 'string', 'group' => 'billing', 'required' => false ],
            'billing_city'        => [ 'label' => 'Billing City',   'type' => 'string',  'group' => 'billing',   'required' => false ],
            'billing_state'       => [ 'label' => 'Billing State',  'type' => 'string',  'group' => 'billing',   'required' => false ],
            'billing_postcode'    => [ 'label' => 'Billing Postcode', 'type' => 'string', 'group' => 'billing',  'required' => false ],
            'billing_country'     => [ 'label' => 'Billing Country','type' => 'string',  'group' => 'billing',   'required' => false ],
            'shipping_first_name' => [ 'label' => 'Shipping First Name', 'type' => 'string', 'group' => 'shipping', 'required' => false ],
            'shipping_last_name'  => [ 'label' => 'Shipping Last Name',  'type' => 'string', 'group' => 'shipping', 'required' => false ],
            'shipping_address_1'  => [ 'label' => 'Shipping Address 1', 'type' => 'string', 'group' => 'shipping', 'required' => false ],
            'shipping_city'       => [ 'label' => 'Shipping City',  'type' => 'string',  'group' => 'shipping',   'required' => false ],
            'shipping_state'      => [ 'label' => 'Shipping State', 'type' => 'string',  'group' => 'shipping',   'required' => false ],
            'shipping_postcode'   => [ 'label' => 'Shipping Postcode', 'type' => 'string', 'group' => 'shipping', 'required' => false ],
            'shipping_country'    => [ 'label' => 'Shipping Country', 'type' => 'string', 'group' => 'shipping',  'required' => false ],
            'account'             => [ 'label' => 'Account (registered or guest)', 'type' => 'string', 'group' => 'core', 'required' => false ] + self::ADDED,
            'billing_company'     => [ 'label' => 'Billing Company', 'type' => 'string', 'group' => 'billing',    'required' => false ] + self::ADDED,
            'billing_address_2'   => [ 'label' => 'Billing Address 2', 'type' => 'string', 'group' => 'billing',  'required' => false ] + self::ADDED,
            'shipping_company'    => [ 'label' => 'Shipping Company', 'type' => 'string', 'group' => 'shipping',  'required' => false ] + self::ADDED,
            'shipping_address_2'  => [ 'label' => 'Shipping Address 2', 'type' => 'string', 'group' => 'shipping', 'required' => false ] + self::ADDED,
        ];
    }

    /** 'ID' — the user ID. */
    public function get_id_field(): string {
        return 'ID';
    }

    /** The customer's wp-admin user-edit screen. */
    public function get_edit_url( $id ): string {
        return admin_url( 'user-edit.php?user_id=' . absint( $id ) );
    }

    /**
     * @param array $scope Supports: who ('' registered, 'guests', 'all'), registered_after / registered_before
     *                      (Y-m-d; for a guest, the date of the first order), search (email/name).
     */
    public function query_records( array $scope, int $limit, int $offset ): array {
        $who = $scope['who'] ?? '';
        if ( $who === 'guests' ) {
            return $this->query_guests( $scope, $limit, $offset );
        }
        $found = $this->query_registered( $scope, $limit, $offset );
        if ( $who !== 'all' ) {
            return $found;
        }
        // The guests come after the last registered customer.
        $guests = $this->query_guests( $scope, max( 0, $limit - count( $found['records'] ) ), max( 0, $offset - $found['total'] ) );
        return [
            'records' => array_merge( $found['records'], $guests['records'] ),
            'total'   => $found['total'] + $guests['total'],
        ];
    }

    /** One batch of users with the customer role. */
    private function query_registered( array $scope, int $limit, int $offset ): array {
        $args = [
            'role'   => 'customer',
            'number' => $limit,
            'offset' => $offset,
            'fields' => 'all',
            'orderby' => 'ID',
            'order'   => 'ASC',
        ];

        if ( ! empty( $scope['search'] ) ) {
            $args['search'] = '*' . $scope['search'] . '*';
            $args['search_columns'] = [ 'user_email', 'user_login', 'display_name' ];
        }
        if ( ! empty( $scope['registered_after'] ) || ! empty( $scope['registered_before'] ) ) {
            $args['date_query'] = [ [
                'after'  => ! empty( $scope['registered_after'] ) ? $scope['registered_after'] : null,
                'before' => ! empty( $scope['registered_before'] ) ? $scope['registered_before'] : null,
            ] ];
        }

        $query = new \WP_User_Query( $args );

        return [ 'records' => $query->get_results(), 'total' => (int) $query->get_total() ];
    }

    /**
     * One batch of guests: the email addresses on orders without a customer, less those of registered customers and
     * the ones WordPress's eraser put there. An order still at the checkout doesn't make a customer.
     *
     * @return array{records: object[], total: int} each record has email, last_order, order_count and total_spent
     */
    private function query_guests( array $scope, int $limit, int $offset ): array {
        global $wpdb;

        $statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) );
        $paid     = array_map( static fn( $s ) => 'wc-' . $s, wc_get_is_paid_statuses() );
        $search   = ! empty( $scope['search'] ) ? '%' . $wpdb->esc_like( $scope['search'] ) . '%' : '';
        $after    = ! empty( $scope['registered_after'] ) ? $scope['registered_after'] . ' 00:00:00' : '';
        $before   = ! empty( $scope['registered_before'] ) ? $scope['registered_before'] . ' 23:59:59' : '';

        if ( MMI_Order_Item_Data_Type::own_tables() ) {
            $email  = 'o.billing_email';
            $select = 'o.id AS id, o.date_created_gmt AS made, o.total_amount AS amount, o.status AS status';
            $from   = "{$wpdb->prefix}wc_orders o WHERE o.type = 'shop_order' AND ( o.customer_id IS NULL OR o.customer_id = 0 )";
            $status = 'o.status';
            $named  = "o.id IN ( SELECT order_id FROM {$wpdb->prefix}wc_order_addresses WHERE address_type = 'billing' AND CONCAT_WS( ' ', first_name, last_name ) LIKE %s )";
            $after  = $after ? get_gmt_from_date( $after ) : '';
            $before = $before ? get_gmt_from_date( $before ) : '';
        } else {
            $email  = 'e.meta_value';
            $select = 'o.ID AS id, o.post_date AS made, t.meta_value AS amount, o.post_status AS status';
            $from   = "$wpdb->posts o JOIN $wpdb->postmeta e ON e.post_id = o.ID AND e.meta_key = '_billing_email'"
                . " LEFT JOIN $wpdb->postmeta c ON c.post_id = o.ID AND c.meta_key = '_customer_user'"
                . " LEFT JOIN $wpdb->postmeta t ON t.post_id = o.ID AND t.meta_key = '_order_total'"
                . " WHERE o.post_type = 'shop_order' AND ( c.meta_value IS NULL OR c.meta_value IN ( '', '0' ) )";
            $status = 'o.post_status';
            $named  = "o.ID IN ( SELECT f.post_id FROM $wpdb->postmeta f JOIN $wpdb->postmeta l ON l.post_id = f.post_id AND l.meta_key = '_billing_last_name' WHERE f.meta_key = '_billing_first_name' AND CONCAT_WS( ' ', f.meta_value, l.meta_value ) LIKE %s )";
        }

        // The two tables can have different collations, which MySQL refuses to compare.
        $same   = static fn( string $column ): string => "LOWER( CONVERT( $column USING utf8mb4 ) ) COLLATE utf8mb4_bin";
        $values = array_merge( $paid, $statuses, [ wp_privacy_anonymize_data( 'email' ), $wpdb->get_blog_prefix() . 'capabilities', '%"customer"%' ] );
        $groups = 'SELECT MIN( g.email ) AS email, MAX( g.id ) AS last_order, COUNT(*) AS order_count, SUM( CASE WHEN g.status IN ( ' . MMI_Order_Item_Data_Type::marks( $paid ) . " ) THEN g.amount ELSE 0 END ) AS total_spent, g.same
            FROM ( SELECT $select, $email AS email, " . $same( $email ) . " AS same FROM $from AND $email <> '' AND $status IN ( " . MMI_Order_Item_Data_Type::marks( $statuses ) . " ) AND $email <> %s
                AND " . $same( $email ) . ' NOT IN ( SELECT ' . $same( 'u.user_email' ) . " FROM $wpdb->users u JOIN $wpdb->usermeta m ON m.user_id = u.ID WHERE m.meta_key = %s AND m.meta_value LIKE %s )";
        if ( $search !== '' ) {
            $groups .= " AND ( $email LIKE %s OR $named )";
            array_push( $values, $search, $search );
        }
        $groups .= ' ) g GROUP BY g.same';
        $having  = [];
        foreach ( [ '>=' => $after, '<=' => $before ] as $compare => $when ) {
            if ( $when !== '' ) {
                $having[] = "MIN( g.made ) $compare %s";
                $values[] = $when;
            }
        }
        $groups .= $having ? ' HAVING ' . implode( ' AND ', $having ) : '';

        // phpcs:disable WordPress.DB -- table and column names from the two fixed lists above, every value a placeholder
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( $groups ) n", $values ) );
        $rows  = $limit > 0 ? $wpdb->get_results( $wpdb->prepare( "$groups ORDER BY g.same LIMIT %d OFFSET %d", array_merge( $values, [ $limit, $offset ] ) ) ) : [];
        // phpcs:enable
        if ( $wpdb->last_error !== '' ) {
            throw new \RuntimeException( 'The guest customers could not be read: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is shown
        }
        return [ 'records' => $rows, 'total' => $total ];
    }

    /** A guest's row: who and where is from the last order. No ID, as there is no user. */
    private function resolve_guest( object $guest ): array {
        $order = wc_get_order( (int) $guest->last_order );
        if ( ! $order instanceof \WC_Order ) {
            return [];
        }
        $flat = [
            'ID'              => '',
            'user_email'      => $guest->email,
            'user_login'      => '',
            'display_name'    => trim( $order->get_formatted_billing_full_name() ),
            'user_registered' => '',
            'order_count'     => (int) $guest->order_count,
            'total_spent'     => wc_format_decimal( $guest->total_spent, 2 ),
            'account'         => 'guest',
        ];
        foreach ( self::ADDRESS as $field ) {
            $flat[ $field ] = $order->{"get_$field"}();
        }
        return $flat;
    }

    /**
     * @param \WP_User|object $record A user, or a guest from query_guests().
     */
    public function resolve_record( $record ): array {
        if ( is_object( $record ) && isset( $record->last_order ) && ! $record instanceof \WP_User ) {
            return $this->resolve_guest( $record );
        }
        if ( ! $record instanceof \WP_User ) {
            return [];
        }

        $id   = $record->ID;
        $meta = [];
        foreach ( self::ADDRESS as $key ) {
            $meta[ $key ] = get_user_meta( $id, $key, true );
        }

        return array_merge( [
            'ID'              => $id,
            'user_email'      => $record->user_email,
            'user_login'      => $record->user_login,
            'display_name'    => $record->display_name,
            'user_registered' => $record->user_registered,
            'order_count'     => function_exists( 'wc_get_customer_order_count' ) ? wc_get_customer_order_count( $id ) : 0,
            'total_spent'     => function_exists( 'wc_get_customer_total_spent' ) ? wc_get_customer_total_spent( $id ) : 0,
            'account'         => 'registered',
        ], $meta );
    }

    /**
     * Writes core user fields via wp_insert_user()/wp_update_user() and
     * billing/shipping via update_user_meta() — the same storage WooCommerce
     * itself uses for customer address data (plain user meta, not a rich
     * domain-object contract like Product/Coupon/Order need).
     */
    public function upsert_record( array $data, ?int $existing_id ): array {
        if ( $existing_id ) {
            $user_id = wp_update_user( [
                'ID'           => $existing_id,
                'user_email'   => $data['user_email']   ?? null,
                'display_name' => $data['display_name'] ?? null,
            ] );
        } else {
            if ( empty( $data['user_email'] ) ) {
                return [ 'success' => false, 'id' => 0, 'message' => 'user_email is required to create a customer', 'action' => 'error' ];
            }
            $login = $data['user_login'] ?? $data['user_email'];
            $user_id = wp_insert_user( [
                'user_login'   => $login,
                'user_email'   => $data['user_email'],
                'user_pass'    => wp_generate_password( 20 ),
                'display_name' => $data['display_name'] ?? $login,
                'role'         => 'customer',
            ] );
        }

        if ( is_wp_error( $user_id ) ) {
            return [ 'success' => false, 'id' => 0, 'message' => $user_id->get_error_message(), 'action' => 'error' ];
        }

        foreach ( self::ADDRESS as $field ) {
            if ( array_key_exists( $field, $data ) ) {
                update_user_meta( $user_id, $field, $data[ $field ] );
            }
        }

        return [
            'success' => true,
            'id'      => (int) $user_id,
            'message' => $existing_id ? 'updated' : 'created',
            'action'  => $existing_id ? 'update' : 'create',
        ];
    }

    /** Existing user by 'user_email', 'user_login' or 'ID'; null for any other key or no match. */
    public function find_existing_id( string $primary_key_field, $primary_value ): ?int {
        if ( $primary_value === null || $primary_value === '' ) {
            return null;
        }
        if ( $primary_key_field === 'user_email' ) {
            $user = get_user_by( 'email', (string) $primary_value );
            return $user ? (int) $user->ID : null;
        }
        if ( $primary_key_field === 'user_login' ) {
            $user = get_user_by( 'login', (string) $primary_value );
            return $user ? (int) $user->ID : null;
        }
        if ( $primary_key_field === 'ID' ) {
            $user = get_user_by( 'id', (int) $primary_value );
            return $user ? (int) $user->ID : null;
        }
        return null;
    }

    /** manage_woocommerce. */
    public function required_capability(): string {
        return 'manage_woocommerce';
    }
}
