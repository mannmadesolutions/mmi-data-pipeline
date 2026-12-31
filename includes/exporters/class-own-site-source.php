<?php
/**
 * Own site source
 *
 * Reads the site this code runs in, with nothing but PHP: for hosts that have
 * no WP-CLI or don't let PHP start programs.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Own_Site_Source implements MMI_Site_Source {

    public function info( array $ask ): array {
        return ( require __DIR__ . '/site-info.php' )( $ask );
    }

    public function dump( array $tables, string $dir, array $at, float $deadline ): array {
        return ( new MMI_Database_Dump( $dir ) )->write( $tables, $at ?: MMI_Database_Dump::START, $deadline );
    }

    /** WordPress can only make this in one go. On a large site a host may stop it; the package does without it then. */
    public function content( string $file ): bool {
        require_once ABSPATH . 'wp-admin/includes/export.php';
        if ( function_exists( 'wxr_cdata' ) ) {
            return false; // it can run once in a request
        }
        $out  = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- an export too large for memory
        $full = ! $out;
        ob_start( static function ( string $text ) use ( $out, &$full ): string {
            $full = $full || fwrite( $out, $text ) !== strlen( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams what export_wp() prints
            return '';
        }, MB_IN_BYTES );
        export_wp();
        ob_end_flush(); // the last piece goes to the file too, and nothing to the page
        foreach ( [ 'Content-Description', 'Content-Disposition', 'Content-Type' ] as $header ) { // export_wp() answers as a download
            header_remove( $header );
        }
        return ! $full && fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
    }
}
