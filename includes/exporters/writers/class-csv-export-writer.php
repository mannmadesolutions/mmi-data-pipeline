<?php
/**
 * CSV and TSV Export Writer
 *
 * Quotes are doubled and backslashes left alone, as every spreadsheet expects (RFC 4180). Text that a spreadsheet
 * would run as a formula gets an apostrophe in front, which the import takes off again (MMI_Export_Text::guard()).
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-text-export-writer.php';

class MMI_CSV_Export_Writer extends MMI_Text_Export_Writer {

    private string $delimiter;

    /** A comma for CSV, a tab for TSV. */
    public function __construct( string $delimiter = ',' ) {
        $this->delimiter = $delimiter;
    }

    /** The column names. Excel takes a file that starts with the letters ID for another format, unless they are in quotes. */
    protected function head( array $columns ): string {
        $line = $this->line( array_keys( $columns ) );
        return strncmp( $line, 'ID', 2 ) === 0 ? (string) preg_replace( '/^[^\r\n' . preg_quote( $this->delimiter, '/' ) . ']+/', '"$0"', $line ) : $line;
    }

    /** One row; a list is joined with ", ". */
    protected function line( array $row ): string {
        $cells = [];
        foreach ( $row as $value ) {
            $text    = MMI_Export_Text::guard( MMI_Export_Text::of( $value ) );
            $cells[] = strpbrk( $text, "\"\r\n\t" . $this->delimiter ) !== false || trim( $text ) !== $text ? '"' . str_replace( '"', '""', $text ) . '"' : $text;
        }
        return implode( $this->delimiter, $cells ) . "\n";
    }

    /** File extension: csv or tsv. */
    public function get_extension(): string {
        return $this->delimiter === "\t" ? 'tsv' : 'csv';
    }
}
