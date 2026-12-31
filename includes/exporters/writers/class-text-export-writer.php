<?php
/**
 * Text Export Writer
 *
 * What the CSV, TSV, JSON and XML writers share: one text file that grows a batch at a time.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/../interface-export-file-writer.php';

abstract class MMI_Text_Export_Writer implements MMI_Export_File_Writer {

    /** @var resource|null */
    private $handle = null;

    /** @var int Rows written so far, all batches together. */
    protected int $rows = 0;

    /** What a new file starts with. */
    abstract protected function head( array $columns ): string;

    /** One row. $this->rows is how many come before it. */
    abstract protected function line( array $row ): string;

    /** What ends the finished file. */
    protected function foot(): string {
        return '';
    }

    /** Starts the file with its head, or cuts off what a batch that died left after $state and goes on there. */
    public function open( string $file_path, array $columns, ?array $state ): void {
        $this->handle = self::at( $file_path, $state === null ? 0 : (int) $state['bytes'] );
        $this->rows   = (int) ( $state['rows'] ?? 0 );
        if ( $state === null ) {
            self::put( $this->handle, $this->head( $columns ) );
        }
    }

    /** Writes one row. */
    public function append_row( array $row ): void {
        self::put( $this->handle, $this->line( $row ) );
        $this->rows++;
    }

    /** Closes the file and says how far it got. */
    public function close(): array {
        $bytes = (int) ftell( $this->handle );
        self::end( $this->handle );
        return [ 'bytes' => $bytes, 'rows' => $this->rows ];
    }

    /** Writes the end of the file. */
    public function finalize( string $file_path, array $state ): void {
        $handle = self::at( $file_path, (int) $state['bytes'] );
        self::put( $handle, $this->foot() );
        self::end( $handle );
    }

    /** Nothing gets lost in a text file. */
    public function note( array $state ): string {
        return '';
    }

    /**
     * The file, opened for writing after its first $bytes; what comes after them is cut off.
     *
     * @return resource
     */
    public static function at( string $file, int $bytes ) {
        $handle = fopen( $file, $bytes ? 'r+b' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a private file that grows by batches
        if ( ! $handle || fstat( $handle )['size'] < $bytes || ! ftruncate( $handle, $bytes ) || fseek( $handle, $bytes ) !== 0 ) {
            throw new \RuntimeException( 'Could not write the export file. Check that the disk isn\'t full and the folder can be written to, then run the export again.' );
        }
        return $handle;
    }

    /** Writes all of $text, or says the disk is full. */
    public static function put( $handle, string $text ): void {
        if ( $text !== '' && fwrite( $handle, $text ) !== strlen( $text ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
            throw new \RuntimeException( 'Could not write the export file (is the disk full?).' );
        }
    }

    /** Closes a file; what was still in memory may not fit on the disk. */
    public static function end( $handle ): void {
        if ( ! fclose( $handle ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
            throw new \RuntimeException( 'Could not write the export file (is the disk full?).' );
        }
    }
}
