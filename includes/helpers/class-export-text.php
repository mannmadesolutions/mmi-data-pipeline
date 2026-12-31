<?php
/**
 * Export text
 *
 * One value of any kind as the text an export file holds, and the protection spreadsheets need: a program that opens
 * a CSV runs a cell that starts with =, +, - or @ as a formula, and a comment or an order note can be written by anyone.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Export_Text {

    /** What makes a spreadsheet read a cell as a formula (OWASP, CSV injection). */
    private const FORMULA = [ '=', '+', '-', '@', "\t", "\r" ];

    /** A value as text: a list of plain values joined with ", ", anything deeper as JSON. */
    public static function of( $value ): string {
        if ( is_array( $value ) || is_object( $value ) ) {
            $value = is_object( $value ) ? (array) $value : $value;
            return $value === array_filter( $value, 'is_scalar' ) && array_is_list( $value ) ? implode( ', ', $value ) : self::json( $value );
        }
        return (string) $value;
    }

    /** An array as JSON on one line, '' when it can't be written. */
    public static function json( $value ): string {
        return (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /** Puts an apostrophe before text a spreadsheet would run as a formula, as WooCommerce's own export does. Numbers stay as they are. */
    public static function guard( string $text ): string {
        return $text !== '' && in_array( $text[0], self::FORMULA, true ) && ! is_numeric( $text ) ? "'" . $text : $text;
    }

    /** Takes the apostrophe that guard() put there off again. */
    public static function unguard( $text ) {
        return is_string( $text ) && isset( $text[1] ) && $text[0] === "'" && in_array( $text[1], self::FORMULA, true ) ? substr( $text, 1 ) : $text;
    }

    /** Text escaped for XML, without the control characters XML has no way to hold. */
    public static function xml( string $text ): string {
        $text = htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
        return (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text );
    }
}
