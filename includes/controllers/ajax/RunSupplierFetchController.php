<?php

namespace MannMade\DataPipeline\Controllers\AJAX;

if (!defined('ABSPATH')) {
    exit;
}

use MMI_DB;
use MMI_Logger;

/**
 * Run Supplier Fetch AJAX Controller
 * Handles manual supplier data fetching from the UI
 */

add_action('wp_ajax_mmi_run_supplier_fetch', function () {
    try {
        check_ajax_referer('mmi_pipeline_import_settings', 'nonce');

        if (!mmi_data_pipeline_user_can( 'manage_options' )) {
            wp_send_json_error(['message' => 'Unauthorized']);
            return;
        }

        $selected_suppliers = isset($_POST['suppliers']) && is_array($_POST['suppliers'])
            ? array_map('sanitize_text_field', $_POST['suppliers'])
            : [];

        mmi_data_pipeline_audit('source.fetch', [
            'object_type' => 'data_source',
            'outcome'     => 'success',
            'details'     => ['trigger' => 'manual', 'suppliers' => $selected_suppliers],
        ]);

        // Update tracking
        MMI_DB::set_setting( 'mmi_supplier_fetch_last_run', current_time( 'mysql' ) );
        MMI_DB::increment_setting( 'mmi_supplier_fetch_runs' );

        $results = [];
        $output  = '';

        // Upload sources need no
        // network fetch — the file is already on disk via its WP attachment —
        // so MMI_Pipeline_Upload_Source_Fetcher builds them; the other source
        // types go through Data_Source_Manager.
        if ($selected_suppliers) {
            $dsm_available = class_exists('MannMade\\Integrations\\Acquisition\\Data_Source_Manager');
            $upload_available = class_exists('MMI_Pipeline_Upload_Source_Fetcher');

            foreach ($selected_suppliers as $supplier_id) {
                // A distributor's feed is fetched in the background, like "Fetch now".
                if (\MMI_Pipeline_Supplier_Feeds::is_feed_source($supplier_id)) {
                    $queued = \MMI_Pipeline_Cron::queue_manual_fetch($supplier_id);
                    $output .= empty($queued['started'])
                        ? "WARNING: {$supplier_id} - a fetch is already running.\n"
                        : "SUCCESS: {$supplier_id} - fetch started in the background\n";
                    $results[$supplier_id] = empty($queued['started']) ? 'running' : 'queued';
                    continue;
                }

                $is_upload = $upload_available && \MMI_Pipeline_Upload_Source_Fetcher::is_upload_source($supplier_id);

                if (!$is_upload && !$dsm_available) {
                    $output .= "WARNING: No fetch mechanism available for '{$supplier_id}'.\n";
                    continue;
                }

                try {
                    if ($is_upload) {
                        $data = \MMI_Pipeline_Upload_Source_Fetcher::fetch($supplier_id);
                    } else {
                        $data = \MannMade\Integrations\Acquisition\Data_Source_Manager::instance()->fetch_from_supplier($supplier_id);
                    }
                    $count = is_array($data) ? count($data) : 0;
                    $output .= "SUCCESS: {$supplier_id} - {$count} items fetched\n";
                    $results[$supplier_id] = 'success';

                    // Update fetch metadata
                    global $wpdb;
                    $ds_table = $wpdb->prefix . 'mmi_data_sources';
                    $wpdb->update($ds_table, [
                        'last_fetch_at'    => current_time('mysql'),
                        'last_fetch_status' => 'success',
                        'last_fetch_count'  => $count,
                        'updated_at'        => current_time('mysql'),
                    ], ['supplier_id' => $supplier_id]);

                    // NOTE: fetch_count and consecutive_failures columns do not exist in this schema.
                } catch (\Throwable $e) {
                    $output .= "ERROR: {$supplier_id} - {$e->getMessage()}\n";
                    $results[$supplier_id] = 'error';

                    global $wpdb;
                    $ds_table = $wpdb->prefix . 'mmi_data_sources';
                    $wpdb->update($ds_table, [
                        'last_fetch_at'    => current_time('mysql'),
                        'last_fetch_status' => 'failed',
                        'updated_at'        => current_time('mysql'),
                    ], ['supplier_id' => $supplier_id]);

                    // NOTE: consecutive_failures column does not exist in this schema.
                }
            }

            // Stock follows the new feeds, as after a scheduled fetch.
            if (in_array('queued', $results, true) && 'disabled' !== MMI_DB::get_setting('mmi_schedule_catalog_update', 'sixhourly') && !wp_next_scheduled('mmi_scheduled_catalog_update')) {
                wp_schedule_single_event(time() + 300, 'mmi_scheduled_catalog_update');
            }
        }

        wp_send_json_success([
            'message' => 'Supplier fetch completed',
            'result' => 'Completed',
            'output' => $output,
            'results' => $results,
        ]);
    } catch (\Exception $e) {
        MMI_Logger::error( '[MMI Pipeline] Supplier Fetch Error: ' . $e->getMessage(), [], 'integrations', 'MMI_Pipeline_Run_Supplier_Fetch' );
        MMI_DB::increment_setting( 'mmi_supplier_fetch_errors' );
        wp_send_json_error(['message' => 'Error: ' . $e->getMessage()]);
    } catch (\Throwable $e) {
        MMI_Logger::error( '[MMI Pipeline] Supplier Fetch Fatal Error: ' . $e->getMessage(), [], 'integrations', 'MMI_Pipeline_Run_Supplier_Fetch' );
        MMI_DB::increment_setting( 'mmi_supplier_fetch_errors' );
        wp_send_json_error(['message' => 'Fatal error: ' . $e->getMessage()]);
    }
});

add_action('wp_ajax_mmi_pipeline_fetch_status', function () {
    check_ajax_referer('mmi_pipeline_import_settings', 'nonce');
    
    if (!mmi_data_pipeline_user_can( 'manage_options' )) {
        wp_send_json_error(['message' => 'Unauthorized']);
        return;
    }
    
    $running = MMI_DB::get_job_state( 'mmi_supplier_fetch_running' );
    $status = MMI_DB::get_job_state( 'mmi_supplier_fetch_status' );
    
    wp_send_json_success([
        'running' => (bool) $running,
        'status' => $status ?: 'idle',
        'last_run' => MMI_DB::get_setting( 'mmi_supplier_fetch_last_run' ),
        'runs' => MMI_DB::get_setting( 'mmi_supplier_fetch_runs', 0 ),
        'errors' => MMI_DB::get_setting( 'mmi_supplier_fetch_errors', 0 ),
    ]);
});

add_action('wp_ajax_mmi_pipeline_fetch_cancel', function () {
    check_ajax_referer('mmi_pipeline_import_settings', 'nonce');
    
    if (!mmi_data_pipeline_user_can( 'manage_options' )) {
        wp_send_json_error(['message' => 'Unauthorized']);
        return;
    }
    
    // Clear transients
    MMI_DB::delete_job_state( 'mmi_supplier_fetch_running' );
    MMI_DB::delete_job_state( 'mmi_supplier_fetch_status' );
    
    wp_send_json_success([
        'message' => 'Supplier fetch cancelled',
    ]);
});

add_action('wp_ajax_mmi_pipeline_fetch_log', function () {
    check_ajax_referer('mmi_pipeline_import_settings', 'nonce');

    if (!mmi_data_pipeline_user_can( 'manage_options' )) {
        wp_send_json_error(['message' => 'Unauthorized']);
        return;
    }

    $log_file = MMI_PIPELINE_PATH . 'storage/logs/supplier-fetch.log';
    
    if (!file_exists($log_file)) {
        wp_send_json_success(['log' => 'No log file yet...']);
        return;
    }

    $log_content = file_get_contents($log_file);
    
    // Get last 100 lines
    $lines = explode("\n", $log_content);
    $lines = array_slice($lines, -100);
    $log_content = implode("\n", $lines);

    wp_send_json_success(['log' => $log_content]);
});

