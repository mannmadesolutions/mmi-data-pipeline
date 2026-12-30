<?php
/**
 * What a site package needs to know about the site it copies. MMI_Site_Package
 * runs it inside that site with `wp eval-file`, which may be another install
 * without this plugin, so it uses WordPress alone and only reads. Prints one
 * line: MMI_SITE_INFO and JSON. Names of settings leave here, never values.
 *
 * $args[0]: JSON { private: [patterns], keys: regex } from MMI_Site_Package::info().
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

( static function ( array $ask ): void {
    global $wpdb, $wp_version;

    $tables = [];
    $views  = [];
    $others = 0;
    foreach ( $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ) as [ $name, $kind ] ) {
        if ( strpos( $name, $wpdb->base_prefix ) !== 0 ) {
            $others++;
        } elseif ( $kind === 'VIEW' ) {
            $views[] = $name;
        } else {
            $tables[ $name ] = true;
        }
    }

    // Another WordPress whose prefix starts with this one's ("wp_" and "wp_shop_") in the same database is not this site.
    foreach ( array_keys( $tables ) as $name ) {
        $inner = substr( $name, -7 ) === 'options' ? substr( $name, 0, -7 ) : $wpdb->base_prefix;
        if ( $inner === $wpdb->base_prefix || ! isset( $tables[ $inner . 'posts' ], $tables[ $inner . 'postmeta' ], $tables[ $inner . 'users' ] ) ) {
            continue;
        }
        foreach ( array_keys( $tables ) as $theirs ) {
            if ( strpos( $theirs, $inner ) === 0 ) {
                unset( $tables[ $theirs ] );
                $others++;
            }
        }
    }

    $matches = static function ( string $name, array $patterns ): bool {
        foreach ( $patterns as $pattern ) {
            if ( fnmatch( $pattern, $name ) ) {
                return true;
            }
        }
        return false;
    };
    $names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_value <> '' AND LEFT( option_name, 11 ) <> '_transient_' AND LEFT( option_name, 16 ) <> '_site_transient_'" );
    if ( isset( $tables[ $wpdb->base_prefix . 'mmi' ] ) ) {
        $names = array_merge( $names, $wpdb->get_col( "SELECT field_name FROM {$wpdb->base_prefix}mmi WHERE field_value <> ''" ) ); // audit-ok: the prefix is the site's own
    }
    $private = [];
    $keys    = [];
    foreach ( array_unique( $names ) as $name ) {
        if ( $matches( $name, $ask['private'] ) ) {
            $private[] = $name;
        } elseif ( preg_match( $ask['keys'], $name ) ) {
            $keys[] = $name;
        }
    }
    foreach ( (array) get_option( 'bricks_global_settings', [] ) as $name => $value ) {
        if ( is_string( $value ) && $value !== '' && preg_match( '/^api(Secret)?Key/', (string) $name ) ) {
            $keys[] = 'Bricks ' . $name;
        }
    }

    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $installed = get_plugins();
    $plugins   = [];
    foreach ( (array) get_option( 'active_plugins', [] ) as $file ) {
        $plugins[ $file ] = [ 'name' => $installed[ $file ]['Name'] ?? $file, 'version' => $installed[ $file ]['Version'] ?? '' ];
    }
    $theme = wp_get_theme();

    echo "\nMMI_SITE_INFO" . wp_json_encode( [
        'multisite'   => is_multisite(),
        'prefix'      => $wpdb->base_prefix,
        'url'         => (string) get_option( 'siteurl' ),
        'home'        => (string) get_option( 'home' ),
        'path'        => ABSPATH,
        'content_dir' => WP_CONTENT_DIR,
        'charset'     => (string) $wpdb->charset,
        'wordpress'   => $wp_version,
        'php'         => PHP_VERSION,
        'database'    => (string) $wpdb->get_var( 'SELECT VERSION()' ),
        'plugins'     => $plugins,
        'theme'       => [ 'name' => $theme->get( 'Name' ), 'version' => $theme->get( 'Version' ), 'folder' => get_stylesheet(), 'parent' => get_template() ],
        'admins'      => wp_list_pluck( get_users( [ 'role' => 'administrator', 'number' => 10, 'fields' => [ 'user_login' ] ] ), 'user_login' ),
        'tables'      => array_keys( $tables ),
        'views'       => $views,
        'triggers'    => count( $wpdb->get_results( 'SHOW TRIGGERS' ) ),
        'others'      => $others,
        'private'     => $private,
        'keys'        => $keys,
    ] ) . "\n";
} )( json_decode( (string) ( $args[0] ?? '' ), true ) );
