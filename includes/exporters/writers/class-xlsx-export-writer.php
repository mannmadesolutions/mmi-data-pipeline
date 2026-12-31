<?php
/**
 * Excel Export Writer
 *
 * An .xlsx file is a ZIP of XML files. The rows go into a sheet file beside the export, a batch at a time, and the
 * last step packs it. Numbers and dates of the data's own number and date fields are real numbers and dates, so they
 * add up and sort; everything else is text, so a SKU keeps its zeros and nothing can run as a formula.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-text-export-writer.php';

class MMI_XLSX_Export_Writer implements MMI_Export_File_Writer {

    const MAX_ROWS = 1048576; // On one sheet, with its heading. The rest goes on the next.
    const MAX_TEXT = 32767;   // Characters in one cell.

    private const HEADING  = 1; // Styles, in the order of STYLES' cellXfs.
    private const DATE     = 2;
    private const DATETIME = 3;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PKG  = 'http://schemas.openxmlformats.org/package/2006/';
    private const TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
    private const XML  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";

    private const STYLES = '<numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/><numFmt numFmtId="165" formatCode="yyyy\-mm\-dd\ hh:mm:ss"/></numFmts>'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>';

    /** @var resource|null The sheet being written. */
    private $handle = null;
    private string $path = '';
    /** @var array<string, string> Column name => field type. */
    private array $columns = [];
    /** @var string[] Column letters, in order. */
    private array $letters = [];
    private int $sheet = 1;
    private int $row   = 0; // The last row written on this sheet.
    private int $cut   = 0; // Cells that held more than Excel takes.
    private int $max_rows;

    /** @param int $max_rows rows on one sheet, for a check that doesn't want to write a million */
    public function __construct( int $max_rows = self::MAX_ROWS ) {
        $this->max_rows = $max_rows;
    }

    /** Starts the first sheet, or goes on with the last one. */
    public function open( string $file_path, array $columns, ?array $state ): void {
        $this->path    = $file_path;
        $this->columns = $columns;
        $this->letters = array_map( [ self::class, 'letter' ], range( 1, max( 1, count( $columns ) ) ) );
        $this->sheet   = (int) ( $state['sheet'] ?? 1 );
        $this->row     = (int) ( $state['row'] ?? 0 );
        $this->cut     = (int) ( $state['cut'] ?? 0 );
        $this->handle  = MMI_Text_Export_Writer::at( self::sheet_file( $file_path, $this->sheet ), (int) ( $state['bytes'] ?? 0 ) );
        if ( $state === null ) {
            $this->start_sheet();
        }
    }

    /** Writes one row, on a new sheet when this one is full. */
    public function append_row( array $row ): void {
        if ( $this->row >= $this->max_rows ) {
            $this->end_sheet();
            $this->sheet++;
            $this->handle = MMI_Text_Export_Writer::at( self::sheet_file( $this->path, $this->sheet ), 0 );
            $this->start_sheet();
        }
        $this->row++;
        $xml = '<row r="' . $this->row . '">';
        $i   = 0;
        foreach ( $this->columns as $column => $type ) {
            $xml .= $this->cell( $this->letters[ $i++ ] . $this->row, $row[ $column ] ?? '', $type );
        }
        MMI_Text_Export_Writer::put( $this->handle, $xml . '</row>' );
    }

    /** Closes the sheet file and says how far it got. */
    public function close(): array {
        $bytes = (int) ftell( $this->handle );
        MMI_Text_Export_Writer::end( $this->handle );
        return [ 'bytes' => $bytes, 'sheet' => $this->sheet, 'row' => $this->row, 'cut' => $this->cut ];
    }

    /** Ends the last sheet, packs them all into the .xlsx and deletes the sheet files. */
    public function finalize( string $file_path, array $state ): void {
        $this->open( $file_path, $this->columns, $state );
        $this->end_sheet();

        $list  = '';
        $links = '';
        $types = '';
        $zip   = new MMI_Zip_Writer( $file_path );
        for ( $n = 1; $n <= $this->sheet; $n++ ) {
            $zip->add_file( self::sheet_file( $file_path, $n ), "xl/worksheets/sheet$n.xml" );
            $list  .= '<sheet name="' . ( $n === 1 ? 'Export' : "Export $n" ) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $links .= '<Relationship Id="rId' . $n . '" Type="' . self::REL . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="' . self::TYPE . 'worksheet+xml"/>';
        }
        $zip->add_string( 'xl/styles.xml', self::XML . '<styleSheet xmlns="' . self::MAIN . '">' . self::STYLES . '</styleSheet>' );
        $zip->add_string( 'xl/workbook.xml', self::XML . '<workbook xmlns="' . self::MAIN . '" xmlns:r="' . self::REL . '"><sheets>' . $list . '</sheets></workbook>' );
        $zip->add_string( 'xl/_rels/workbook.xml.rels', self::XML . '<Relationships xmlns="' . self::PKG . 'relationships">' . $links . '<Relationship Id="rId' . $n . '" Type="' . self::REL . '/styles" Target="styles.xml"/></Relationships>' );
        $zip->add_string( '_rels/.rels', self::XML . '<Relationships xmlns="' . self::PKG . 'relationships"><Relationship Id="rId1" Type="' . self::REL . '/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
        $zip->add_string( '[Content_Types].xml', self::XML . '<Types xmlns="' . self::PKG . 'content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="' . self::TYPE . 'sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="' . self::TYPE . 'styles+xml"/>' . $types . '</Types>' );
        $zip->close();
        for ( $n = 1; $n <= $this->sheet; $n++ ) {
            wp_delete_file( self::sheet_file( $file_path, $n ) );
        }
    }

    /** "xlsx". */
    public function get_extension(): string {
        return 'xlsx';
    }

    /** How many cells were cut to what Excel can hold. */
    public function note( array $state ): string {
        $cut = (int) ( $state['cut'] ?? 0 );
        return $cut === 0 ? '' : sprintf(
            /* translators: %s: number of cells */
            _n( '%s cell held more text than Excel can take (32,767 characters) and was cut off there. CSV, TSV, JSON and XML keep all of it.', '%s cells held more text than Excel can take (32,767 characters) and were cut off there. CSV, TSV, JSON and XML keep all of it.', $cut, 'mmi-data-pipeline' ),
            number_format_i18n( $cut )
        );
    }

    /** The top of a sheet: the heading row in bold, which stays in view. */
    private function start_sheet(): void {
        $xml = self::XML . '<worksheet xmlns="' . self::MAIN . '"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/><cols><col min="1" max="' . count( $this->letters ) . '" width="20" customWidth="1"/></cols><sheetData><row r="1">';
        foreach ( array_keys( $this->columns ) as $i => $name ) {
            $xml .= $this->text( $this->letters[ $i ] . '1', (string) $name, self::HEADING );
        }
        $this->row = 1;
        MMI_Text_Export_Writer::put( $this->handle, $xml . '</row>' );
    }

    /** The end of a sheet. */
    private function end_sheet(): void {
        MMI_Text_Export_Writer::put( $this->handle, '</sheetData></worksheet>' );
        MMI_Text_Export_Writer::end( $this->handle );
    }

    /** One cell: a number, a date or text; nothing for an empty value. */
    private function cell( string $at, $value, string $type ): string {
        $text = MMI_Export_Text::of( $value );
        if ( $text === '' ) {
            return '';
        }
        // Excel keeps 15 digits, so a longer number stays text.
        if ( ( $type === 'integer' || $type === 'decimal' ) && preg_match( '/^-?\d+(\.\d+)?$/', $text ) && strlen( preg_replace( '/\D/', '', $text ) ) <= 15 ) {
            return '<c r="' . $at . '"><v>' . $text . '</v></c>';
        }
        if ( $type === 'datetime' && preg_match( '/^(\d{4})-(\d\d)-(\d\d)(?: (\d\d):(\d\d):(\d\d))?$/', $text, $d ) && checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) && (int) $d[1] > 1900 ) {
            // Days since 1899-12-30, which is right for every date from March 1900.
            $days = gmmktime( (int) ( $d[4] ?? 0 ), (int) ( $d[5] ?? 0 ), (int) ( $d[6] ?? 0 ), (int) $d[2], (int) $d[3], (int) $d[1] ) / DAY_IN_SECONDS + 25569;
            return '<c r="' . $at . '" s="' . ( isset( $d[4] ) ? self::DATETIME : self::DATE ) . '"><v>' . rtrim( rtrim( number_format( $days, 10, '.', '' ), '0' ), '.' ) . '</v></c>';
        }
        return $this->text( $at, $text );
    }

    /** A cell with text, cut to what a cell can hold. */
    private function text( string $at, string $text, int $style = 0 ): string {
        if ( strlen( $text ) > self::MAX_TEXT ) {
            // Excel counts as JavaScript does: an emoji is two.
            $wide = mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
            if ( strlen( $wide ) > self::MAX_TEXT * 2 ) {
                $wide = substr( $wide, 0, self::MAX_TEXT * 2 );
                if ( ( ord( $wide[ self::MAX_TEXT * 2 - 1 ] ) & 0xFC ) === 0xD8 ) {
                    $wide = substr( $wide, 0, -2 ); // Half an emoji.
                }
                $text = mb_convert_encoding( $wide, 'UTF-8', 'UTF-16LE' );
                $this->cut++;
            }
        }
        // Excel reads _x0041_ in a text as the letter A.
        $text = MMI_Export_Text::xml( (string) preg_replace( '/_(?=x[0-9a-fA-F]{4}_)/', '_x005F_', $text ) );
        return '<c r="' . $at . '" t="inlineStr"' . ( $style ? ' s="' . $style . '"' : '' ) . '><is><t xml:space="preserve">' . $text . '</t></is></c>';
    }

    /** The letters of the nth column: 1 is A, 27 is AA. */
    private static function letter( int $n ): string {
        $letters = '';
        for ( ; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
            $letters = chr( 65 + ( $n - 1 ) % 26 ) . $letters;
        }
        return $letters;
    }

    /** Where a sheet's rows wait until the file is packed. */
    private static function sheet_file( string $file_path, int $n ): string {
        return "$file_path.sheet$n";
    }
}
