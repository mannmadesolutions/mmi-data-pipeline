<?php
/**
 * XML Export Writer
 *
 * A <records> element with a <record> per row. The tags are written by hand: XMLWriter can't go on in another request.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-text-export-writer.php';

class MMI_XML_Export_Writer extends MMI_Text_Export_Writer {

    /** The XML line and the root element. */
    protected function head( array $columns ): string {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<records>\n";
    }

    /** One <record> with a child element per column; a list is joined with ", ". */
    protected function line( array $row ): string {
        $xml = "  <record>\n";
        foreach ( $row as $column => $value ) {
            $tag  = self::tag( (string) $column );
            $xml .= "    <{$tag}>" . MMI_Export_Text::xml( MMI_Export_Text::of( $value ) ) . "</{$tag}>\n";
        }
        return $xml . "  </record>\n";
    }

    /** Closes the root element. */
    protected function foot(): string {
        return '</records>';
    }

    /**
     * A column name as an element name. Those can't hold most punctuation (tax:product_cat, meta:_custom_field) or
     * start with a digit, a hyphen or a dot.
     */
    private static function tag( string $name ): string {
        $tag = (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '_', $name );
        return $tag === '' || ! preg_match( '/^[a-zA-Z_]/', $tag ) ? 'field_' . $tag : $tag;
    }

    /** 'xml'. */
    public function get_extension(): string {
        return 'xml';
    }
}
