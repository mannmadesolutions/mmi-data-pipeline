<?php
/**
 * WP-CLI: `wp mmi pipeline-content-export` and `wp mmi pipeline-content-import`, through the same jobs as the admin page.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Transfer_CLI {

    public static function init(): void {
        \WP_CLI::add_command( 'mmi pipeline-content-export', [ self::class, 'export' ] );
        \WP_CLI::add_command( 'mmi pipeline-content-import', [ self::class, 'import' ] );
    }

    /** @return string[] */
    private static function words( array $flags, string $name ): array {
        return array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $flags[ $name ] ?? '' ) ) ) ) );
    }

    /**
     * Packs chosen pages, templates and menus, with what they use, into one ZIP for another site.
     *
     * ## OPTIONS
     *
     * <file>
     * : Where to put the ZIP.
     *
     * [--types=<types>]
     * : Post types to take all of, separated by commas: page,bricks_template.
     *
     * [--ids=<ids>]
     * : Single posts to take, by ID, separated by commas.
     *
     * [--taxonomies=<taxonomies>]
     * : Taxonomies to take all terms of. Those the posts have come along by themselves.
     *
     * [--menus=<menus>]
     * : Menus to take, by name, slug or ID.
     *
     * [--no-media]
     * : Leave the images and files out.
     *
     * [--theme-styles]
     * : Take Bricks' theme styles too.
     */
    public static function export( array $args, array $flags ): void {
        $types = array_fill_keys( self::words( $flags, 'types' ), true );
        foreach ( array_map( 'intval', self::words( $flags, 'ids' ) ) as $id ) {
            $type = (string) get_post_type( $id );
            if ( ! isset( MMI_Content_Records::types()[ $type ] ) ) {
                \WP_CLI::error( "$id can't be exported here." );
            }
            if ( ( $types[ $type ] ?? [] ) !== true ) {
                $types[ $type ][] = $id;
            }
        }
        $menus = [];
        foreach ( self::words( $flags, 'menus' ) as $name ) {
            $menu = wp_get_nav_menu_object( $name );
            if ( ! $menu ) {
                \WP_CLI::error( "There is no menu \"$name\"." );
            }
            $menus[] = $menu->term_id;
        }
        try {
            $job = MMI_Content_Export::begin( [ 'types' => $types, 'taxonomies' => self::words( $flags, 'taxonomies' ), 'menus' => $menus, 'media' => $flags['media'] ?? true, 'theme' => isset( $flags['theme-styles'] ) ] );
        } catch ( \RuntimeException $e ) {
            \WP_CLI::error( $e->getMessage() );
        }
        $job->alone( fn() => $job->run( INF ) );
        if ( $job->get( 'status' ) !== 'done' ) {
            \WP_CLI::error( (string) $job->get( 'error' ) );
        }
        $moved = copy( $job->get( 'file' ), $args[0] );
        $job->delete();
        if ( ! $moved ) {
            \WP_CLI::error( "Could not write {$args[0]}." );
        }
        array_map( [ \WP_CLI::class, 'log' ], $job->get( 'notes' ) );
        \WP_CLI::success( MMI_Content_Transfer_Admin::holds( $job->get( 'counts' ) ) . ': ' . $args[0] );
    }

    /**
     * Adds a package from Content export to this site. Run it with --user=<an administrator>.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : The package (a ZIP).
     *
     * [--dry-run]
     * : Only show what would be added and changed.
     *
     * [--existing=<do>]
     * : A page or menu that is already here under the same address: update, add (beside it) or skip.
     * ---
     * default: update
     * options:
     *   - update
     *   - add
     *   - skip
     * ---
     *
     * [--styles=<which>]
     * : Bricks classes, colors and variables: missing, all (replace this site's where they differ) or none.
     * ---
     * default: missing
     * options:
     *   - missing
     *   - all
     *   - none
     * ---
     *
     * [--continue]
     * : Go on with an import that was cut off.
     *
     * [--undo]
     * : Take the last import back.
     *
     * [--clear]
     * : Forget the last import; it can't be undone after that.
     *
     * [--yes]
     * : Don't ask first.
     */
    public static function import( array $args, array $flags ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            \WP_CLI::error( 'Add --user=<an administrator>: WordPress and Bricks change what nobody in particular saves.' );
        }
        if ( ! current_user_can( 'unfiltered_html' ) ) {
            \WP_CLI::error( 'This account may not save any HTML (unfiltered_html), so parts of the pages would be lost. DISALLOW_UNFILTERED_HTML in wp-config.php, a network of sites, or a security plugin can be the reason.' );
        }
        $job = MMI_Content_Import::current();
        try {
            if ( isset( $flags['undo'] ) || isset( $flags['clear'] ) || isset( $flags['continue'] ) ) {
                if ( ! $job ) {
                    \WP_CLI::error( 'There is no import here.' );
                }
                self::go_on( $job, $flags );
                return;
            }
            $file = realpath( (string) ( $args[0] ?? '' ) );
            if ( ! $file ) {
                \WP_CLI::error( 'Which package? wp mmi pipeline-content-import <file>' );
            }
            if ( $job && $job->get( 'status' ) === 'undone' ) {
                $job->clear();
            }
            $job = MMI_Content_Import::begin( $file );
        } catch ( \RuntimeException $e ) {
            \WP_CLI::error( $e->getMessage() );
        }
        $job->alone( function () use ( $job ) {
            $job->check();
            $job->run( INF );
        } );
        if ( $job->get( 'status' ) !== 'checked' ) {
            $why = (string) $job->get( 'error' );
            $job->clear();
            \WP_CLI::error( $why );
        }
        $choices = self::show_plan( $job, $flags['existing'] );
        if ( isset( $flags['dry-run'] ) ) {
            $job->clear();
            return;
        }
        \WP_CLI::confirm( 'Go on?', $flags );
        $job->alone( function () use ( $job, $choices, $flags ) {
            $job->start( $choices, $flags['styles'] );
            $job->run( INF );
        } );
        self::finish( $job );
    }

    private static function go_on( MMI_Content_Import $job, array $flags ): void {
        if ( isset( $flags['continue'] ) ) {
            $job->alone( fn() => $job->run( INF ) );
            self::finish( $job );
            return;
        }
        if ( isset( $flags['undo'] ) ) {
            $job->alone( fn() => $job->undo( INF ) );
            $stayed = (array) $job->get( 'stayed' );
            \WP_CLI::success( 'Taken back.' . ( $stayed ? ' Left as they are, because someone worked on them since: ' . implode( ', ', $stayed ) : '' ) );
            return;
        }
        $job->clear();
        \WP_CLI::success( 'Done.' );
    }

    /** @return array<string, string> what --existing says to do with each row that is here already */
    private static function show_plan( MMI_Content_Import $job, string $existing ): array {
        $plan    = MMI_Content_Transfer_Admin::plan( $job->rows() );
        $choices = [];
        foreach ( $plan['listed'] as $row ) {
            \WP_CLI::log( sprintf( '%-7s %-16s %s%s', $row['do'] === 'add' ? 'add' : 'change', $row['type'], $row['title'], $row['do'] === 'add' ? '' : ': ' . MMI_Content_Transfer_Admin::changes( $row['changes'] ) ) );
        }
        foreach ( $job->rows() as $row ) {
            if ( ( $row['how'] ?? '' ) === 'path' && $row['do'] === 'update' && $existing !== 'update' ) {
                $choices[ $row['kind'] . '-' . $row['id'] ] = $existing;
            }
        }
        \WP_CLI::log( sprintf( '%d to add, %d to change, %d the same; with %d files and %d terms.', $plan['counts']['add'], $plan['counts']['update'], $plan['counts']['same'], $plan['counts']['files'], $plan['counts']['terms'] ) );
        foreach ( $plan['left'] as $left ) {
            \WP_CLI::log( "Can't come along. $left" );
        }
        return $choices;
    }

    private static function finish( MMI_Content_Import $job ): void {
        array_map( [ \WP_CLI::class, 'log' ], (array) $job->get( 'notes' ) );
        if ( $job->get( 'status' ) !== 'done' || $job->get( 'error' ) ) {
            \WP_CLI::error( 'It stopped: ' . $job->get( 'error' ) . ' (--undo takes back what it did)' );
        }
        $counts = MMI_Content_Transfer_Admin::plan( $job->rows() )['counts'];
        \WP_CLI::success( sprintf( '%d added, %d changed, %d left as they were.', $counts['add'], $counts['update'], $counts['same'] ) );
    }
}
