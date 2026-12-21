<?php
/**
 * Supplier Feeds — product feeds another plugin fetches for Data Pipeline.
 *
 * MMI Distributors connects to XChange, SkuPort, Plugivery and JDS: it holds their credentials and API
 * code, and offers each feed through the 'mmi_pipeline_supplier_feeds' filter. A feed the store owner adds
 * becomes a data source of type 'api', the only kind there is of that type. Data Pipeline decides when it
 * is fetched (MMI_Pipeline_Cron) and imports what it wrote to mmi_shared_lib_json_dir(), and never talks
 * to the distributor itself.
 *
 * The filter's value, by supplier ID (MMI_Distributors_Feeds::register() documents each key):
 *   name, run, check, settings_url, distribution_term_slug, and optionally steps + run_step, taxonomy_fields.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class MMI_Pipeline_Supplier_Feeds {

    const SOURCE_TYPE = 'api';

    /** One supplier's feed, or null when no active plugin offers it. */
    public static function get( string $supplier_id ): ?array {
        $feeds = (array) apply_filters( 'mmi_pipeline_supplier_feeds', [] );
        return is_array( $feeds[ $supplier_id ] ?? null ) ? $feeds[ $supplier_id ] : null;
    }

    /** One supplier's feed, or an exception that says why it can't be fetched. */
    private static function require_feed( string $supplier_id ): array {
        $feed = self::get( $supplier_id );
        if ( ! $feed ) {
            throw new \RuntimeException( self::missing_message() );
        }
        return $feed;
    }

    /** Why a source of this type has no feed. */
    public static function missing_message(): string {
        return __( 'This source comes from MMI Distributors (2.22.0 or later). Activate or update that plugin and switch the distributor on there, and its feed is fetched again.', 'mmi-data-pipeline' );
    }

    /** Whether this data source is one of these feeds, offered right now or not. */
    public static function is_feed_source( string $supplier_id ): bool {
        global $wpdb;
        $type = $wpdb->get_var( $wpdb->prepare( "SELECT source_type FROM {$wpdb->prefix}mmi_data_sources WHERE supplier_id = %s", $supplier_id ) );
        return $type === self::SOURCE_TYPE;
    }

    /* ── Fetching ─────────────────────────────────────────────────────────── */

    /** Whether the feed is fetched one short request at a time. */
    public static function is_stepped( string $supplier_id ): bool {
        return isset( self::get( $supplier_id )['run_step'] );
    }

    /** @return string[] A stepped feed's steps, in order. */
    public static function steps( string $supplier_id ): array {
        return ( self::require_feed( $supplier_id )['steps'] )();
    }

    /** Runs one step of a stepped feed. */
    public static function run_step( string $supplier_id, string $step ): void {
        $feed = self::require_feed( $supplier_id );
        self::quietly( static fn() => ( $feed['run_step'] )( $step ) );
    }

    /** Fetches a whole feed. */
    public static function run( string $supplier_id ): void {
        self::quietly( self::require_feed( $supplier_id )['run'] );
    }

    /** Runs a fetch without the progress lines it prints for WP-CLI. */
    private static function quietly( callable $fetch ): void {
        ob_start();
        try {
            $fetch();
        } finally {
            ob_end_clean();
        }
    }

    /* ── The data source ──────────────────────────────────────────────────── */

    /** Whether the feed is a data source already. */
    public static function is_added( string $supplier_id ): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'mmi_data_sources';
        return $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table
            && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE supplier_id = %s", $supplier_id ) );
    }

    /**
     * Makes the feed a data source and checks its connection. The caller checks the capability and nonce.
     *
     * @return array{ok:bool, message:string}
     */
    public static function add( string $supplier_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'mmi_data_sources';
        $feed  = self::get( $supplier_id );
        if ( ! $feed ) {
            return [ 'ok' => false, 'message' => self::missing_message() ];
        }
        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
            return [ 'ok' => false, 'message' => __( 'Data Pipeline\'s tables are missing. Deactivate and activate it again.', 'mmi-data-pipeline' ) ];
        }
        if ( self::is_added( $supplier_id ) ) {
            /* translators: %s: supplier name */
            return [ 'ok' => false, 'message' => sprintf( __( '%s is a data source already.', 'mmi-data-pipeline' ), $feed['name'] ) ];
        }

        $now      = current_time( 'mysql' );
        $inserted = $wpdb->insert( $table, [
            'supplier_id'            => $supplier_id,
            'supplier_name'          => $feed['name'],
            'source_type'            => self::SOURCE_TYPE,
            'configuration'          => wp_json_encode( [
                'taxonomy_fields' => MMI_Pipeline_Field_Mapping_Defaults::normalize_taxonomy_fields( $feed['taxonomy_fields'] ?? [] ),
            ] ),
            'auth_config'            => '{}',
            'file_config'            => wp_json_encode( [ 'format' => 'json' ] ),
            'enabled'                => 0,
            'config_status'          => 'configured',
            'distribution_term_slug' => $feed['distribution_term_slug'],
            'display_order'          => 1 + (int) $wpdb->get_var( "SELECT MAX(display_order) FROM {$table}" ),
            'created_at'             => $now,
            'updated_at'             => $now,
        ] );
        if ( ! $inserted ) {
            return [ 'ok' => false, 'message' => __( 'Could not save the data source.', 'mmi-data-pipeline' ) ];
        }
        mmi_data_pipeline_audit( 'source.create', [
            'object_type' => 'data_source',
            'object_id'   => $supplier_id,
            'outcome'     => 'success',
            'details'     => [ 'source_type' => self::SOURCE_TYPE ],
        ] );

        $check = self::check( $supplier_id );
        return [
            'ok'      => $check['ok'],
            'message' => $check['ok']
                /* translators: %s: supplier name */
                ? sprintf( __( '%s is now a data source in Data Pipeline. Pick how often it is fetched there, under Schedules.', 'mmi-data-pipeline' ), $feed['name'] )
                /* translators: 1: supplier name, 2: what the supplier answered */
                : sprintf( __( '%1$s was added to Data Pipeline, but its connection isn\'t confirmed yet: %2$s Then press Test Connection on the source in Data Pipeline, and it is ready to fetch.', 'mmi-data-pipeline' ), $feed['name'], $check['message'] ),
        ];
    }

    /**
     * Asks the feed's own connection check, and marks the source active when it passes.
     *
     * @return array{ok:bool, message:string}
     */
    public static function check( string $supplier_id ): array {
        try {
            $check = ( self::require_feed( $supplier_id )['check'] )();
        } catch ( \Throwable $e ) {
            return [ 'ok' => false, 'message' => $e->getMessage() ];
        }
        if ( $check['ok'] ) {
            global $wpdb;
            $now = current_time( 'mysql' );
            $wpdb->update(
                $wpdb->prefix . 'mmi_data_sources',
                [ 'config_status' => 'validated', 'last_validated_at' => $now, 'updated_at' => $now ],
                [ 'supplier_id' => $supplier_id ]
            );
            \MannMade\DataPipeline\Controllers\AJAX\mmi_ds_sync_enabled_suppliers();
        }
        return [ 'ok' => (bool) $check['ok'], 'message' => (string) $check['message'] ];
    }
}
