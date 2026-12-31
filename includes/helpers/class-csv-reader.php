<?php
/**
 * CSV reader
 *
 * What an uploaded CSV or TSV needs before its rows are used: the mark Excel puts at the start of the file is not part
 * of the first column's name, the apostrophe of MMI_Export_Text::guard() is not part of a value, and a file in which
 * quotes are doubled, as spreadsheets and our own exports write them, must not be read with PHP's backslash rule.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_CSV_Reader {

    /** @var resource */
    private $handle;
    private string $delimiter;
    private string $escape;

    /** @throws \RuntimeException when the file can't be opened */
    public function __construct( string $file, string $delimiter ) {
        $handle = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- read row by row
        if ( ! $handle ) {
            throw new \RuntimeException( 'Could not open file.' );
        }
        $this->handle    = $handle;
        $this->delimiter = $delimiter;
        $this->escape    = self::escape_in( $file, $delimiter );
        if ( fread( $handle, 3 ) !== "\xEF\xBB\xBF" ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
            rewind( $handle );
        }
    }

    /** The column names in the first row, or null for an empty file. */
    public function headers(): ?array {
        $row = $this->row();
        return $row === null ? null : array_map( static fn( $name ) => trim( (string) $name ), $row );
    }

    /** The next row, or null after the last one. */
    public function row(): ?array {
        $row = fgetcsv( $this->handle, 0, $this->delimiter, '"', $this->escape );
        return is_array( $row ) ? array_map( [ 'MMI_Export_Text', 'unguard' ], $row ) : null;
    }

    /** Closes the file. */
    public function close(): void {
        fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened in the constructor
    }

    /**
     * PHP's escape setting for this file. It only matters where a backslash comes before a quote, as in JSON or C:\.
     * Then a file whose quotes are all doubled by the book is read by the book (''), any other as before ("\\").
     */
    private static function escape_in( string $file, string $delimiter ): string {
        $text = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local upload
        if ( strpos( $text, '\\"' ) === false ) {
            return '\\';
        }
        return self::doubles_quotes( $text, $delimiter ) ? '' : '\\';
    }

    /**
     * Whether every cell in quotes ends where a cell can end, with the quotes inside it doubled. Goes from quote to
     * quote rather than by one pattern for the whole file, which PHP gives up on when the file is large.
     */
    private static function doubles_quotes( string $text, string $delimiter ): bool {
        $ends = [ $delimiter => true, "\n" => true, "\r" => true, '' => true ]; // What can stand beside a cell; '' is the end of the file.
        $at   = strncmp( $text, "\xEF\xBB\xBF", 3 ) === 0 ? 3 : 0;
        $from = $at;
        while ( ( $open = strpos( $text, '"', $at ) ) !== false ) {
            if ( $open !== $from && ! isset( $ends[ $text[ $open - 1 ] ] ) ) {
                return false;
            }
            $close = $open;
            do {
                $close = strpos( $text, '"', $close + 1 );
                if ( $close === false ) {
                    return false;
                }
                $next = $text[ $close + 1 ] ?? '';
                $close += $next === '"' ? 1 : 0;
            } while ( $next === '"' );
            if ( ! isset( $ends[ $next ] ) ) {
                return false;
            }
            $at = $close + 1;
        }
        return true;
    }
}
