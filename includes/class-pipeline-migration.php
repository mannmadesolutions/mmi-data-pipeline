<?php
/**
 * Pipeline Migration
 *
 * One-time migration that renames all mmi_vip_* identifiers left over from the
 * plugin's origin inside mmi-vip to the canonical mmi_pipeline_* namespace.
 *
 * Covers:
 *   1. wp_options keys — renamed in-place so existing settings are preserved.
 *   2. WP cron hooks  — old events are cancelled and rescheduled under the new
 *      hook name at the same time, so no scheduled run is lost.
 *
 * The migration runs at most once: after it completes successfully it sets the
 * `mmi_pipeline_migration_v1_done` option to prevent re-running on every load.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Pipeline_Migration {

    const FLAG = 'mmi_pipeline_migration_v1_done';

    /**
     * v2: adds wp_mmi_data_sources.distribution_term_slug, replacing the
     * hardcoded $distribution_map in ProductImportController::assign_distribution_term().
     */
    const FLAG_V2_DISTRIBUTION_TERM = 'mmi_pipeline_migration_v2_distribution_term_done';

    /**
     * v3: adds wp_mmi_vip_tax_mappings.profile_id so an alias row can
     * optionally be scoped to one Import Profile instead of always being
     * global — see MMI_DB::resolve_tax_mapping()'s profile-aware tiering.
     */
    const FLAG_V3_TAX_MAPPINGS_PROFILE_ID = 'mmi_pipeline_migration_v3_tax_mappings_profile_id_done';

    /** Set once the data source tables exist. */
    const FLAG_SOURCE_TABLES = 'mmi_pipeline_source_tables_done';

    /**
     * Hook into plugins_loaded (priority 20, after MMI_DB is available).
     */
    public static function init(): void {
        add_action( 'plugins_loaded', [ __CLASS__, 'maybe_run' ], 20 );
        // Called, not hooked: this plugin boots on plugins_loaded 20 itself, and a callback added to a
        // priority that is already running never fires.
        self::maybe_create_source_tables();
        self::maybe_run_v2_distribution_term();
        self::maybe_run_v3_tax_mappings_profile_id();
    }

    /**
     * The data source tables, on a site that never had them. Without them
     * nothing can be added on the Data Sources table. A site that has them
     * keeps them untouched.
     */
    public static function maybe_create_source_tables(): void {
        if ( MMI_Settings::get( self::FLAG_SOURCE_TABLES ) ) {
            return;
        }

        global $wpdb;
        $sources   = $wpdb->prefix . 'mmi_data_sources';
        $endpoints = $wpdb->prefix . 'mmi_data_source_endpoints';
        $charset   = $wpdb->get_charset_collate();

        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$sources} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            supplier_id varchar(50) NOT NULL,
            supplier_name varchar(100) NOT NULL,
            distribution_term_slug varchar(20) DEFAULT NULL,
            source_type varchar(30) NOT NULL,
            configuration longtext DEFAULT NULL,
            auth_config longtext DEFAULT NULL,
            file_config longtext DEFAULT NULL,
            enabled tinyint(1) NOT NULL DEFAULT 0,
            config_status varchar(20) NOT NULL DEFAULT 'unconfigured',
            display_order int(11) NOT NULL DEFAULT 0,
            last_fetch_at datetime DEFAULT NULL,
            last_fetch_duration int(11) DEFAULT NULL,
            last_fetch_status varchar(20) DEFAULT NULL,
            last_fetch_count int(11) DEFAULT NULL,
            last_validated_at datetime DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            field_mapping longtext DEFAULT NULL,
            validation_message text DEFAULT NULL,
            last_fetch_error text DEFAULT NULL,
            last_fetch_duration_ms int(11) DEFAULT NULL,
            fetch_count int(11) NOT NULL DEFAULT 0,
            last_data_hash varchar(64) DEFAULT NULL,
            last_change_detected_at datetime DEFAULT NULL,
            data_quality_score decimal(5,2) DEFAULT NULL,
            avg_response_time_ms int(11) DEFAULT NULL,
            success_rate decimal(5,2) DEFAULT NULL,
            consecutive_failures int(11) NOT NULL DEFAULT 0,
            notes text DEFAULT NULL,
            documentation_url varchar(500) DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY supplier_id (supplier_id),
            KEY enabled (enabled),
            KEY config_status (config_status),
            KEY display_order (display_order)
        ) {$charset}" );
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$endpoints} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_id bigint(20) unsigned NOT NULL,
            endpoint_name varchar(100) NOT NULL,
            endpoint_url varchar(500) NOT NULL,
            http_method varchar(10) NOT NULL DEFAULT 'GET',
            request_headers longtext DEFAULT NULL,
            response_format varchar(20) NOT NULL DEFAULT 'json',
            data_root_path varchar(255) DEFAULT '',
            enabled tinyint(1) NOT NULL DEFAULT 1,
            endpoint_type varchar(50) DEFAULT 'products',
            is_primary tinyint(1) DEFAULT 0,
            configuration longtext DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            request_body longtext DEFAULT NULL,
            PRIMARY KEY (id),
            KEY source_id (source_id),
            KEY is_primary (is_primary)
        ) {$charset}" );

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$sources}'" ) === $sources && $wpdb->get_var( "SHOW TABLES LIKE '{$endpoints}'" ) === $endpoints ) {
            MMI_Settings::set( self::FLAG_SOURCE_TABLES, time() );
        }
    }

    /**
     * Add profile_id to wp_mmi_vip_tax_mappings and widen its unique key to
     * include it, so a profile-specific alias row can coexist with the
     * existing global row for the same (supplier, field, value, taxonomy)
     * tuple instead of colliding on insert. The column defaults to '' (the
     * same "global" sentinel already used by this table's supplier_id
     * column), so every existing row becomes a global-fallback row with zero
     * backfill needed — see MMI_DB::resolve_tax_mapping()'s tiered lookup.
     */
    public static function maybe_run_v3_tax_mappings_profile_id(): void {
        if ( MMI_Settings::get( self::FLAG_V3_TAX_MAPPINGS_PROFILE_ID ) ) {
            return;
        }

        if ( ! class_exists( 'MMI_DB' ) ) {
            return; // mmi-hub not loaded yet — try again on a later load.
        }

        global $wpdb;
        $table = MMI_DB::tax_mappings_table();

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
            return; // Table not installed yet — try again on a later load.
        }

        $column_exists = $wpdb->get_var(
            "SHOW COLUMNS FROM {$table} LIKE 'profile_id'"
        );
        if ( ! $column_exists ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN profile_id varchar(100) NOT NULL DEFAULT '' AFTER supplier_id" );
        }

        // Widen the unique key so a profile-scoped row can coexist with the
        // global row for the same value — dbDelta() never alters an existing
        // index on upgrade, so this has to be done explicitly, and only once
        // (re-adding an index that already has profile_id is a no-op check,
        // not a re-run risk, but skip it cleanly either way).
        $existing_indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'src_map'" );
        $index_has_profile = false;
        foreach ( (array) $existing_indexes as $idx ) {
            if ( isset( $idx->Column_name ) && $idx->Column_name === 'profile_id' ) {
                $index_has_profile = true;
                break;
            }
        }
        if ( ! empty( $existing_indexes ) && ! $index_has_profile ) {
            $wpdb->query( "ALTER TABLE {$table} DROP INDEX src_map" );
            $wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY src_map (supplier_id, profile_id, source_field, source_value(255), wc_taxonomy)" );
        }

        MMI_Settings::set( self::FLAG_V3_TAX_MAPPINGS_PROFILE_ID, time() );
        MMI_Logger::info( 'Added wp_mmi_vip_tax_mappings.profile_id and widened src_map unique key.', [], 'general', 'MMI_Pipeline_Migration' );
    }

    /**
     * Add distribution_term_slug to wp_mmi_data_sources and backfill the
     * built-in suppliers' slugs (xchange → x, skuport → s, plugivery → p).
     */
    public static function maybe_run_v2_distribution_term(): void {
        if ( get_option( self::FLAG_V2_DISTRIBUTION_TERM ) ) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'mmi_data_sources';

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) !== $table ) {
            return; // Table not installed yet — try again on a later load.
        }

        $column_exists = $wpdb->get_var(
            "SHOW COLUMNS FROM {$table} LIKE 'distribution_term_slug'"
        );
        if ( ! $column_exists ) {
            $wpdb->query( "ALTER TABLE {$table} ADD COLUMN distribution_term_slug varchar(20) DEFAULT NULL AFTER supplier_name" );
        }

        // Backfill the built-in suppliers' distribution term slugs.
        $legacy_map = [ 'xchange' => 'x', 'skuport' => 's', 'plugivery' => 'p' ];
        foreach ( $legacy_map as $supplier_id => $slug ) {
            // audit-ok: one-time migration, one prepared UPDATE per the 3 built-in suppliers
            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table} SET distribution_term_slug = %s
                     WHERE supplier_id = %s AND ( distribution_term_slug IS NULL OR distribution_term_slug = '' )",
                    $slug,
                    $supplier_id
                )
            );
        }

        update_option( self::FLAG_V2_DISTRIBUTION_TERM, time(), false );
        MMI_Logger::info( 'Added wp_mmi_data_sources.distribution_term_slug and backfilled legacy suppliers.', [], 'general', 'MMI_Pipeline_Migration' );
    }

    /**
     * Run the migration if it hasn't already completed.
     */
    public static function maybe_run(): void {
        if ( get_option( self::FLAG ) ) {
            return;
        }
        self::migrate_options();
        self::migrate_cron_hooks();
        update_option( self::FLAG, time(), false );
        MMI_Logger::info( 'mmi_vip → mmi_pipeline migration completed.', [], 'general', 'MMI_Pipeline_Migration' );
    }

    // ── Option key migration ────────────────────────────────────────────────

    /**
     * Map of old option key → new option key.
     * Only simple scalar / array options stored directly in wp_options.
     * Field-mapping and profile data are handled by MMI_DB's own table layer
     * and do not need to be moved here.
     */
    private static function option_map(): array {
        return [
            // Import rule options
            'mmi_vip_import_duplicate_strategy'   => 'mmi_pipeline_import_duplicate_strategy',
            'mmi_vip_import_price_update'          => 'mmi_pipeline_import_price_update',
            'mmi_vip_import_stock_update'          => 'mmi_pipeline_import_stock_update',
            'mmi_vip_import_image_sync'            => 'mmi_pipeline_import_image_sync',
            'mmi_vip_import_category_mapping'      => 'mmi_pipeline_import_category_mapping',
            'mmi_vip_import_email_notifications'   => 'mmi_pipeline_import_email_notifications',
            'mmi_vip_import_allow_create_products' => 'mmi_pipeline_import_allow_create_products',

            // Scheduling options
            'mmi_vip_import_schedule_enabled'      => 'mmi_pipeline_import_schedule_enabled',
            'mmi_vip_import_schedule_frequency'    => 'mmi_pipeline_import_schedule_frequency',

            // Supplier list
            'mmi_vip_enabled_suppliers'            => 'mmi_pipeline_enabled_suppliers',
        ];
    }

    /** Moves each mmi_vip_* option, per-profile ones included, to its mmi_pipeline_* key without overwriting a key already set. */
    private static function migrate_options(): void {
        foreach ( self::option_map() as $old => $new ) {
            // Only migrate if the old key exists AND the new key doesn't yet.
            $old_value = get_option( $old, '__NOT_SET__' );
            if ( $old_value === '__NOT_SET__' ) {
                continue;
            }
            if ( get_option( $new, '__NOT_SET__' ) === '__NOT_SET__' ) {
                add_option( $new, $old_value );
            }
            delete_option( $old );
        }

        // Per-profile allow_create_products options (dynamic key count).
        // Scan all options with the old prefix and copy them.
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE 'mmi_vip_import_allow_create_products_%'"
        );
        foreach ( (array) $rows as $row ) {
            $suffix  = substr( $row->option_name, strlen( 'mmi_vip_import_allow_create_products_' ) );
            $new_key = 'mmi_pipeline_import_allow_create_products_' . $suffix;
            if ( get_option( $new_key, '__NOT_SET__' ) === '__NOT_SET__' ) {
                add_option( $new_key, $row->option_value );
            }
            delete_option( $row->option_name );
        }
    }

    // ── Cron hook migration ─────────────────────────────────────────────────

    /**
     * Map of old cron hook → new cron hook.
     */
    private static function cron_map(): array {
        return [
            'mmi_vip_import_cron'   => 'mmi_pipeline_import_cron',
            'mmi_vip_update_catalog' => 'mmi_pipeline_update_catalog',
            'mmi_vip_import_batch'  => 'mmi_pipeline_import_batch',
        ];
    }

    /** Re-registers the mmi_vip_* cron events, fixed and per-profile, under their mmi_pipeline_* hook names. */
    private static function migrate_cron_hooks(): void {
        $crons = _get_cron_array();
        if ( ! is_array( $crons ) ) {
            return;
        }

        // Rename fixed hooks.
        foreach ( self::cron_map() as $old_hook => $new_hook ) {
            self::reschedule_hook( $crons, $old_hook, $new_hook );
        }

        // Rename per-profile hooks: mmi_vip_profile_* → mmi_pipeline_profile_*
        foreach ( $crons as $timestamp => $hooks ) {
            foreach ( array_keys( (array) $hooks ) as $hook ) {
                if ( strpos( $hook, 'mmi_vip_profile_' ) === 0 ) {
                    $new_hook = 'mmi_pipeline_profile_' . substr( $hook, strlen( 'mmi_vip_profile_' ) );
                    self::reschedule_hook( $crons, $hook, $new_hook );
                }
            }
        }
    }

    /**
     * Cancel a single scheduled cron event and re-register it under a new hook name,
     * preserving the original next-run timestamp and recurrence.
     */
    private static function reschedule_hook( array $crons, string $old_hook, string $new_hook ): void {
        foreach ( $crons as $timestamp => $hooks ) {
            if ( ! isset( $hooks[ $old_hook ] ) ) {
                continue;
            }
            foreach ( $hooks[ $old_hook ] as $callback_key => $event ) {
                $schedule = $event['schedule'] ?? false;
                $args     = $event['args']     ?? [];

                // Cancel old event.
                wp_unschedule_event( $timestamp, $old_hook, $args );

                // Only re-schedule if the timestamp is in the future.
                if ( $timestamp > time() ) {
                    if ( $schedule ) {
                        wp_schedule_event( $timestamp, $schedule, $new_hook, $args );
                    } else {
                        // audit-ok: one-time rename re-registers each already-queued event once, no new events
                        wp_schedule_single_event( $timestamp, $new_hook, $args );
                    }
                }
            }
        }
    }
}
