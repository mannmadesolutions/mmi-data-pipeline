<?php
/**
 * Data Export Worker
 *
 * Per-batch execution logic invoked by ExportController's AJAX handler.
 * Mirrors class-product-import-worker.php's role on the import side.
 *
 * @package MannMade\DataPipeline\AJAX
 */

namespace MannMade\DataPipeline\AJAX;

use MMI_DB;
use MMI_Dynamic_Data_Exporter;
use MMI_Export_File_Manager;
use MMI_Logger;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Data_Export_Worker {

    /**
     * Process one time-bounded batch of the running export and persist
     * updated progress. Returns the current progress array.
     *
     * One at a time: the page asks again when it loses a connection, while the
     * request it gave up on can still be writing. Then this one only tells how
     * far the export is.
     */
    public static function process_batch(): array {
        $lock = fopen( MMI_Export_File_Manager::get_exports_dir() . '/.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- held with flock() for this request
        if ( $lock && ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
            return Batch_Export_State::get_progress() ?? [ 'status' => 'idle' ];
        }
        try {
            return self::next_batch();
        } finally {
            if ( $lock ) {
                fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
            }
        }
    }

    /** Runs the next batch; process_batch() holds the lock. */
    private static function next_batch(): array {
        $progress = Batch_Export_State::get_progress();

        if ( ! $progress || $progress['status'] !== 'running' ) {
            return $progress ?? [ 'status' => 'idle' ];
        }

        $profile_id = $progress['profile']   ?? 'default';
        $data_type  = $progress['data_type'] ?? 'product';
        $run_id     = $progress['run_id']    ?? '';
        $format     = $progress['format']    ?? 'csv';
        $offset     = (int) ( $progress['offset'] ?? 0 );

        $error = '';
        try {
            $exporter = new MMI_Dynamic_Data_Exporter( $profile_id, $data_type, $run_id, $format );
            $result   = $exporter->run( $offset, 300, Batch_Export_State::TIME_BUDGET );
        } catch ( \Throwable $e ) {
            $error = $e->getMessage();
            MMI_Logger::error( "Export failed: $error", [ 'run_id' => $run_id ], 'data-pipeline', 'Data_Export_Worker' );
        }
        // Cancelled while this batch ran, and perhaps another export started: its progress isn't this one's to change.
        $now = Batch_Export_State::get_progress() ?? [ 'status' => 'idle' ];
        if ( $now['status'] !== 'running' || $now['run_id'] !== $run_id ) {
            return $now;
        }
        if ( $error !== '' ) {
            return self::end( [ 'status' => 'failed', 'message' => $error ] + $progress );
        }

        $progress['offset']   = $result['next_offset'];
        $progress['total']    = $result['total_records'];
        $progress['exported'] = (int) ( $progress['exported'] ?? 0 ) + (int) ( $result['stats']['exported'] ?? 0 );
        $progress['errors']   = (int) ( $progress['errors']   ?? 0 ) + (int) ( $result['stats']['errors']   ?? 0 );

        if ( ! $result['has_more'] ) {
            return self::end( [
                'status'       => 'complete',
                'message'      => $result['note'],
                'download_url' => self::build_download_url( $run_id, $format ),
            ] + $progress );
        }

        Batch_Export_State::set_progress( $progress );

        return $progress;
    }

    /** Ends the run as 'complete' or 'failed' and adds it to the history. */
    private static function end( array $progress ): array {
        $progress['completed_at'] = current_time( 'mysql' );
        Batch_Export_State::set_progress( $progress );
        Batch_Export_State::release_lock();

        MMI_DB::append_export_history( [
            'profile_id'       => $progress['profile'],
            'data_type'        => $progress['data_type'],
            'format'           => $progress['format'],
            'started_at'       => $progress['started_at'] ?? $progress['completed_at'],
            'completed_at'     => $progress['completed_at'],
            'total_records'    => $progress['total'],
            'records_exported' => $progress['exported'],
            'records_failed'   => $progress['errors'],
            'status'           => $progress['status'] === 'failed' ? 'Failed' : ( $progress['errors'] > 0 ? 'Partial' : 'Success' ),
            'run_id'           => $progress['run_id'],
            'trigger'          => 'manual',
            'error'            => (string) ( $progress['message'] ?? '' ),
        ] );
        return $progress;
    }

    /** Nonced admin-post.php link that downloads a finished export file (MMI_Export_File_Manager::handle_download()). */
    public static function build_download_url( string $run_id, string $format ): string {
        return add_query_arg(
            [
                'action'  => 'mmi_pipeline_download_export',
                'run_id'  => $run_id,
                'ext'     => $format,
                '_wpnonce' => wp_create_nonce( 'mmi_pipeline_download_export' ),
            ],
            admin_url( 'admin-post.php' )
        );
    }
}
