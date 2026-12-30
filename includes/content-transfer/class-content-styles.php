<?php
/**
 * Content styles
 *
 * The parts of a design that Bricks keeps for the whole site: global classes,
 * variables, colors, components and queries. An export takes only those its
 * pages use. An import adds what is missing and leaves the site's own alone,
 * unless the person asks for the package's.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Styles {

    /** Option => what a person calls one of its items. Each is a list of items with an ID. */
    const LISTS = [
        'bricks_global_classes'              => 'class',
        'bricks_global_classes_categories'   => 'category',
        'bricks_global_variables'            => 'variable',
        'bricks_global_variables_categories' => 'category',
        'bricks_color_palette'               => 'color palette',
        'bricks_components'                  => 'component',
        'bricks_global_queries'              => 'query',
        'bricks_global_queries_categories'   => 'category',
    ];

    /** Applies to whole pages by itself, so it only travels when asked for. Keyed by name, not a list. */
    const THEME = 'bricks_theme_styles';

    /** Not a difference: when an item was last saved, and by whom. */
    const NOISE = [ 'modified' => 1, 'user_id' => 1 ];

    /**
     * An option's items by ID.
     *
     * @return array<string, array>
     */
    private static function items( string $option ): array {
        $all = get_option( $option );
        if ( ! is_array( $all ) ) {
            return [];
        }
        if ( $option === self::THEME ) {
            return $all;
        }
        $items = [];
        foreach ( $all as $item ) {
            if ( is_array( $item ) && isset( $item['id'] ) ) {
                $items[ (string) $item['id'] ] = $item;
            }
        }
        return $items;
    }

    /**
     * Notes the names in $data that could be an item's: Bricks' six-character IDs, and CSS variables.
     *
     * @param array<string, int> $names added to
     */
    public static function note( array $data, array &$names ): void {
        $text = (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
        preg_match_all( '/"([a-z0-9]{6})"|(--[A-Za-z0-9_-]+)/', $text, $m );
        $names += array_fill_keys( array_filter( array_merge( $m[1], $m[2] ) ), 1 );
    }

    /**
     * This site's items that $names mentions, and those they mention in turn.
     *
     * @param array<string, int> $names
     * @return array<string, array<string, array>> option => ID => item
     */
    public static function used( array $names, bool $theme ): array {
        $used = [];
        if ( $theme ) {
            $used[ self::THEME ] = self::items( self::THEME );
            self::note( $used[ self::THEME ], $names );
        }
        $left = array_combine( array_keys( self::LISTS ), array_map( [ self::class, 'items' ], array_keys( self::LISTS ) ) );
        do {
            $found = false;
            foreach ( $left as $option => $items ) {
                foreach ( $items as $id => $item ) {
                    if ( self::is_named( $option, (string) $id, $item, $names ) ) {
                        $used[ $option ][ $id ] = $item;
                        unset( $left[ $option ][ $id ] );
                        self::note( $item, $names );
                        $found = true;
                    }
                }
            }
        } while ( $found );
        return array_filter( $used );
    }

    private static function is_named( string $option, string $id, array $item, array $names ): bool {
        if ( $option === 'bricks_global_variables' ) {
            return isset( $names[ '--' . ltrim( (string) ( $item['name'] ?? '' ), '-' ) ] );
        }
        if ( isset( $names[ $id ] ) ) {
            return true;
        }
        foreach ( (array) ( $item['colors'] ?? [] ) as $color ) {
            if ( isset( $names[ $color['id'] ?? '' ] ) || ( preg_match( '/--[A-Za-z0-9_-]+/', (string) ( $color['raw'] ?? '' ), $m ) && isset( $names[ $m[0] ] ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Classes this site has under the same name with another ID: the page is to use this site's.
     *
     * @return array<string, string> ID in the package => ID here
     */
    public static function twins( array $styles ): array {
        $here  = self::items( 'bricks_global_classes' );
        $names = array_column( $here, 'id', 'name' );
        $twins = [];
        foreach ( $styles['bricks_global_classes'] ?? [] as $id => $item ) {
            $name = (string) ( $item['name'] ?? '' );
            if ( ! isset( $here[ $id ] ) && isset( $names[ $name ] ) ) {
                $twins[ $id ] = $names[ $name ];
            }
        }
        return $twins;
    }

    /**
     * What bringing $styles in would do.
     *
     * @return array{add: array<string, int>, differ: array<string, int>} option => how many
     */
    public static function compare( array $styles ): array {
        $twins = self::twins( $styles );
        $sums  = [ 'add' => [], 'differ' => [] ];
        foreach ( $styles as $option => $items ) {
            $here  = self::items( $option );
            $names = $option === 'bricks_global_variables' ? array_column( $here, 'id', 'name' ) : [];
            foreach ( $items as $id => $item ) {
                if ( isset( $twins[ $id ] ) || ( ! isset( $here[ $id ] ) && isset( $names[ $item['name'] ?? '' ] ) ) ) {
                    continue;
                }
                $what = ! isset( $here[ $id ] ) ? 'add' : ( self::plain( $here[ $id ] ) !== self::plain( $item ) ? 'differ' : '' );
                if ( $what !== '' ) {
                    $sums[ $what ][ $option ] = ( $sums[ $what ][ $option ] ?? 0 ) + 1;
                }
            }
        }
        return $sums;
    }

    private static function plain( array $item ): string {
        return (string) wp_json_encode( array_diff_key( $item, self::NOISE ) );
    }

    /**
     * Brings $styles in. What this site has is replaced only when $replace.
     *
     * @return array<string, array<string, array{was: array|null, is: array}>> what changed, for put_back()
     */
    public static function write( array $styles, bool $replace ): array {
        $twins = self::twins( $styles );
        $done  = [];
        foreach ( $styles as $option => $items ) {
            if ( $option !== self::THEME && ! isset( self::LISTS[ $option ] ) ) {
                continue; // a package can't name any other setting
            }
            $here  = self::items( $option );
            $names = $option === 'bricks_global_variables' ? array_column( $here, 'id', 'name' ) : [];
            foreach ( $items as $id => $item ) {
                if ( ! is_array( $item ) || isset( $twins[ $id ] ) || ( ! isset( $here[ $id ] ) && isset( $names[ $item['name'] ?? '' ] ) ) ) {
                    continue;
                }
                if ( isset( $here[ $id ] ) && ! $replace ) {
                    $item = self::with_missing_colors( $here[ $id ], $item );
                }
                if ( ! isset( $here[ $id ] ) || self::plain( $here[ $id ] ) !== self::plain( $item ) ) {
                    $done[ $option ][ $id ] = [ 'was' => $here[ $id ] ?? null, 'is' => $item ];
                    $here[ $id ]            = $item;
                }
            }
            if ( isset( $done[ $option ] ) ) {
                self::save( $option, $here );
            }
        }
        return $done;
    }

    /** This site's item; a palette also gets the package's colors it doesn't have. */
    private static function with_missing_colors( array $ours, array $theirs ): array {
        if ( isset( $ours['colors'], $theirs['colors'] ) ) {
            $have           = array_column( $ours['colors'], 'id', 'id' );
            $ours['colors'] = array_merge( $ours['colors'], array_values( array_filter( (array) $theirs['colors'], fn( $color ) => ! isset( $have[ $color['id'] ?? '' ] ) ) ) );
        }
        return $ours;
    }

    private static function save( string $option, array $items ): void {
        update_option( $option, $option === self::THEME ? $items : array_values( $items ) );
    }

    /** Undoes write(), less what someone changed since. Returns how many were left as they are. */
    public static function put_back( array $done ): int {
        $left = 0;
        foreach ( $done as $option => $changes ) {
            $here = self::items( $option );
            foreach ( $changes as $id => $change ) {
                if ( ! isset( $here[ $id ] ) || self::plain( $here[ $id ] ) !== self::plain( $change['is'] ) ) {
                    $left++;
                } elseif ( $change['was'] === null ) {
                    unset( $here[ $id ] );
                } else {
                    $here[ $id ] = $change['was'];
                }
            }
            self::save( $option, $here );
        }
        return $left;
    }
}
