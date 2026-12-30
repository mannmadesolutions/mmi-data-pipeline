<?php
/**
 * Which tables of a database are one site's own. Shared by Site export
 * (site-info.php, which runs it inside the site it copies, so it uses
 * WordPress alone) and Restore, which must never move another site's.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Tables {

    /**
     * Tables and views with the site's prefix, less those of another WordPress whose prefix starts with this one's
     * ("wp_" and "wp_shop_") in the same database.
     *
     * @return array{tables: string[], views: string[], others: int}
     */
    public static function of( wpdb $db ): array {
        $prefix = $db->base_prefix;
        $tables = [];
        $views  = [];
        $others = 0;
        foreach ( $db->get_results( 'SHOW FULL TABLES', ARRAY_N ) as [ $name, $kind ] ) {
            if ( strpos( $name, $prefix ) !== 0 ) {
                $others++;
            } elseif ( $kind === 'VIEW' ) {
                $views[] = $name;
            } else {
                $tables[ $name ] = true;
            }
        }
        foreach ( array_keys( $tables ) as $name ) {
            $inner = substr( $name, -7 ) === 'options' ? substr( $name, 0, -7 ) : $prefix;
            if ( $inner === $prefix || ! isset( $tables[ $inner . 'posts' ], $tables[ $inner . 'postmeta' ], $tables[ $inner . 'users' ] ) ) {
                continue;
            }
            foreach ( array_keys( $tables ) as $theirs ) {
                if ( strpos( $theirs, $inner ) === 0 ) {
                    unset( $tables[ $theirs ] );
                    $others++;
                }
            }
        }
        return [ 'tables' => array_keys( $tables ), 'views' => $views, 'others' => $others ];
    }
}
