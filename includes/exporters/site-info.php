<?php
/**
 * What a site package needs to know about the site it copies: a function
 * ( array $ask ): array. MMI_Site_Source runs it inside that site, which may be
 * another install without this plugin, so it uses WordPress alone and only
 * reads. Names of settings leave here, never values.
 *
 * $ask: { private: [patterns], keys: regex } from MMI_Site_Package::step_read().
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return static function ( array $ask ): array {
    global $wpdb, $wp_version;

    require_once __DIR__ . '/class-site-tables.php';
    [ 'tables' => $tables, 'views' => $views, 'others' => $others ] = MMI_Site_Tables::of( $wpdb );

    $matches = static function ( string $name, array $patterns ): bool {
        foreach ( $patterns as $pattern ) {
            if ( fnmatch( $pattern, $name ) ) {
                return true;
            }
        }
        return false;
    };
    $names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_value <> '' AND LEFT( option_name, 11 ) <> '_transient_' AND LEFT( option_name, 16 ) <> '_site_transient_'" );
    if ( in_array( $wpdb->base_prefix . 'mmi', $tables, true ) ) {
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

    return [
        'multisite'   => is_multisite(),
        'prefix'      => $wpdb->base_prefix,
        'url'         => (string) get_option( 'siteurl' ),
        'home'        => (string) get_option( 'home' ),
        'path'        => ABSPATH,
        'content_dir' => WP_CONTENT_DIR,
        'elsewhere'   => array_values( array_filter( [ WP_PLUGIN_DIR, get_theme_root(), (string) wp_get_upload_dir()['basedir'] ], static fn( $folder ) => strpos( wp_normalize_path( $folder ), trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) ) !== 0 ) ),
        'charset'     => (string) $wpdb->charset,
        'wordpress'   => $wp_version,
        'php'         => PHP_VERSION,
        'database'    => (string) $wpdb->get_var( 'SELECT VERSION()' ),
        'plugins'     => $plugins,
        'theme'       => [ 'name' => $theme->get( 'Name' ), 'version' => $theme->get( 'Version' ), 'folder' => get_stylesheet(), 'parent' => get_template() ],
        'admins'      => wp_list_pluck( get_users( [ 'role' => 'administrator', 'number' => 10, 'fields' => [ 'user_login' ] ] ), 'user_login' ),
        'tables'      => $tables,
        'views'       => $views,
        'triggers'    => count( $wpdb->get_results( 'SHOW TRIGGERS' ) ),
        'others'      => $others,
        'private'     => $private,
        'keys'        => $keys,
    ];
};
