<?php
/**
 * JSON Export Writer
 *
 * One array with an object per row, written a row at a time: encoding the whole array at once would keep every row in
 * memory, which the batches are there to avoid.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-text-export-writer.php';

class MMI_JSON_Export_Writer extends MMI_Text_Export_Writer {

    /** Opens the array. */
    protected function head( array $columns ): string {
        return '[';
    }

    /** One row as an object, with a comma between it and the one before. */
    protected function line( array $row ): string {
        return ( $this->rows ? ',' : '' ) . wp_json_encode( $row );
    }

    /** Closes the array. */
    protected function foot(): string {
        return ']';
    }

    /** "json". */
    public function get_extension(): string {
        return 'json';
    }
}
