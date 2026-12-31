<?php
/**
 * Dynamic Data Exporter
 *
 * Structural mirror of MMI_Dynamic_Product_Importer::run() — same resumable
 * batch contract (offset/limit/time_budget/memory_budget in, next_offset/
 * has_more out) — but reading FROM the DB via a MMI_Data_Type_Handler and
 * writing TO a file via a MMI_Export_File_Writer, instead of reading a supplier
 * feed and writing to WooCommerce.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Dynamic_Data_Exporter {

    private string $profile_id;
    private string $data_type;
    private string $run_id;
    private string $format;

    private array $profile;
    private array $scope;
    private array $field_mappings;
    private ?MMI_Data_Type_Handler $handler;
    private MMI_Export_File_Writer $writer;

    private array $stats = [ 'exported' => 0, 'errors' => 0 ];
    private array $log_entries = [];
    private string $note = '';
    private int $total_records = 0;
    private int $next_offset = 0;
    private bool $has_more = false;

    /**
     * Sets up an export run for one profile and data type: the profile's scope, its effective
     * export field mappings, the data-type handler and a writer for the format.
     */
    public function __construct( string $profile_id, string $data_type, string $run_id, string $format = 'csv' ) {
        $this->profile_id = $profile_id;
        $this->data_type  = $data_type;
        $this->run_id     = $run_id;
        $this->format     = MMI_Export_File_Manager::format( $format );

        $profiles       = MMI_DB::get_profiles();
        $this->profile  = $profiles[ $profile_id ] ?? [];
        $decoded_scope  = $this->profile['product_identifier'] ?? [];
        $this->scope    = is_array( $decoded_scope ) ? $decoded_scope : [];

        $this->field_mappings = MMI_Pipeline_Field_Schema_Resolver::get_effective( $profile_id, $data_type, 'export' );
        $this->handler         = MMI_Data_Type_Registry::get( $data_type );

        $this->writer = self::make_writer( $this->format );
    }

    /** A writer for one of MMI_Export_File_Manager::FORMATS; csv is the default. */
    private static function make_writer( string $format ): MMI_Export_File_Writer {
        switch ( $format ) {
            case 'xlsx':
                return new MMI_XLSX_Export_Writer();
            case 'tsv':
                return new MMI_CSV_Export_Writer( "\t" );
            case 'json':
                return new MMI_JSON_Export_Writer();
            case 'xml':
                return new MMI_XML_Export_Writer();
            case 'csv':
            default:
                return new MMI_CSV_Export_Writer();
        }
    }

    /** Adds a line to this run's log and writes it to MMI_Logger. */
    private function log( string $message, string $type = 'info' ): void {
        $this->log_entries[] = [ 'message' => $message, 'type' => $type, 'time' => current_time( 'mysql' ) ];
        if ( $type === 'error' ) {
            MMI_Logger::error( $message, [ 'run_id' => $this->run_id ], 'data-pipeline', 'MMI_Dynamic_Data_Exporter' );
        } else {
            MMI_Logger::info( $message, [ 'run_id' => $this->run_id ], 'data-pipeline', 'MMI_Dynamic_Data_Exporter' );
        }
    }

    /**
     * Mirrors MMI_Dynamic_Product_Importer::run()'s signature exactly.
     *
     * Where the file was at the end of the last batch is kept beside it (.at), so a batch that died halfway and is
     * run again cuts off what it wrote and starts over, instead of writing those rows twice.
     *
     * @return array Same shape as MMI_Dynamic_Product_Importer::get_results().
     * @throws \RuntimeException when there is nothing to write, the file can't be written, or the batch before isn't there to go on from.
     */
    public function run( int $offset = 0, ?int $limit = null, ?float $time_budget_seconds = null, ?int $memory_budget_bytes = null ): array {
        $start_time = microtime( true );
        $limit      = $limit ?? 300;

        // Memory budget is measured as GROWTH since this call started, not an
        // absolute memory_get_usage() ceiling — a fixed ceiling assumes every
        // execution context boots WordPress at roughly the same baseline
        // footprint, which is false in practice (confirmed on this install:
        // WP-CLI alone boots at ~255MB with the full plugin suite loaded,
        // already above a 200MB absolute ceiling before a single record is
        // processed). An absolute check that trips before any work happens
        // makes every batch report "memory budget reached" at offset 0
        // forever — a silent, permanently-stuck job, not a safety net.
        $memory_baseline = memory_get_usage( true );

        if ( ! $this->handler ) {
            throw new \RuntimeException( "This site has no data type '{$this->data_type}'." ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where it is shown
        }

        $columns = MMI_Pipeline_Field_Schema_Resolver::output_names( $this->field_mappings );
        if ( empty( $columns ) ) {
            throw new \RuntimeException( 'No fields enabled for export — nothing to write.' );
        }

        if ( $this->handler instanceof MMI_Selective_Data_Type ) {
            $this->handler->want( array_map( 'strval', array_keys( $columns ) ) );
        }

        $file_path = MMI_Export_File_Manager::file_path( $this->run_id, $this->writer->get_extension() );
        $at        = $offset > 0 && is_file( "$file_path.at" ) ? json_decode( (string) file_get_contents( "$file_path.at" ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- this class's own file
        if ( $offset > 0 && ( ! is_array( $at ) || (int) $at['next'] !== $offset ) ) {
            throw new \RuntimeException( 'The first part of the export file is gone. Run the export again.' );
        }

        $result        = $this->handler->query_records( $this->scope, $limit, $offset );
        $records       = $result['records'];
        $this->total_records = $result['total'];

        $types = [];
        foreach ( $columns as $field => $name ) {
            // A changed value isn't the number or date it was.
            $config         = $this->field_mappings[ $field ];
            $types[ $name ] = in_array( $config['transform'] ?? 'none', [ 'none', '', 'date_format' ], true ) ? (string) ( $config['type'] ?? 'string' ) : 'string';
        }
        $this->writer->open( $file_path, $types, $at['state'] ?? null );

        $processed = 0;
        foreach ( $records as $record ) {
            // At least one record a batch: after a slow query the time can be up before the first.
            if ( $processed > 0 && $time_budget_seconds !== null && ( microtime( true ) - $start_time ) >= $time_budget_seconds ) {
                break;
            }
            if ( $processed > 0 && $memory_budget_bytes !== null && ( memory_get_usage( true ) - $memory_baseline ) >= $memory_budget_bytes ) {
                $this->log( 'Memory budget reached — pausing batch.', 'warning' );
                break;
            }

            $row = [];
            try {
                $flat = $this->handler->resolve_record( $record );
                if ( ! $flat ) {
                    throw new \RuntimeException( 'it is no longer there' );
                }
                foreach ( $columns as $field => $name ) {
                    $config     = $this->field_mappings[ $field ] ?? [];
                    $transform  = $config['transform'] ?? 'none';
                    $params     = is_array( $config['transform_params'] ?? null ) ? $config['transform_params'] : [];
                    $value      = $flat[ $field ] ?? '';
                    $row[ $name ] = MMI_Pipeline_Field_Resolver::apply_transform( $value, $transform, $params, $flat );
                }
            } catch ( \Throwable $e ) {
                $row = [];
                $this->stats['errors']++;
                $this->log( 'Row export failed: ' . $e->getMessage(), 'error' );
            }
            // Outside the try: a full disk ends the run, it isn't one bad row.
            if ( $row ) {
                $this->writer->append_row( $row );
                $this->stats['exported']++;
            }

            $processed++;
        }

        $state = $this->writer->close();

        $this->next_offset = $offset + $processed;
        // Without records there is nothing to go on to, whatever the total says.
        $this->has_more     = $records && $this->next_offset < $this->total_records;

        // A closing bracket or tag, or the packing of an Excel file, comes once: after the last batch.
        if ( $this->has_more ) {
            MMI_Text_Export_Writer::end( self::write_at( "$file_path.at", (string) wp_json_encode( [ 'next' => $this->next_offset, 'state' => $state ] ) ) );
        } else {
            $this->writer->finalize( $file_path, $state );
            $this->note = $this->writer->note( $state );
            if ( is_file( "$file_path.at" ) ) {
                wp_delete_file( "$file_path.at" );
            }
        }

        $this->log( "Exported batch: {$processed} record(s), offset {$offset} -> {$this->next_offset} of {$this->total_records}" );

        return $this->get_results();
    }

    /**
     * Replaces a small file's contents.
     *
     * @return resource The file, still open.
     */
    private static function write_at( string $file, string $text ) {
        $handle = MMI_Text_Export_Writer::at( $file, 0 );
        MMI_Text_Export_Writer::put( $handle, $text );
        return $handle;
    }

    /** This batch's stats, log and paging state (next_offset, has_more); 'note' is what to tell about the finished file. */
    public function get_results(): array {
        return [
            'success'       => true,
            'profile'       => $this->profile_id,
            'data_type'     => $this->data_type,
            'run_id'        => $this->run_id,
            'format'        => $this->format,
            'stats'         => $this->stats,
            'log'           => $this->log_entries,
            'total_records' => $this->total_records,
            'next_offset'   => $this->next_offset,
            'has_more'      => $this->has_more,
            'note'          => $this->note,
        ];
    }
}
