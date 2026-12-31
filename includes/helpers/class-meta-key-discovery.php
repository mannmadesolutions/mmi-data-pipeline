<?php
/**
 * Meta Key Discovery
 *
 * Sample-based discovery of the custom-field meta keys used by a given post
 * type, and whether each holds a plain value or an array — skips WP/plugin-
 * internal keys and other serialized values.
 * Extracted from the private method that already existed on
 * MMI_WP_Post_Type_Data_Type (Phase 3) so both that handler and the Export
 * Step 1 scope UI's "Custom Field Filters" datalist can share one
 * implementation instead of drifting apart.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Meta_Key_Discovery {

    private const SAMPLE_SIZE = 10;
    private const EXCLUDE_PREFIXES = [ '_edit_', '_wp_', '_thumbnail_id', '_encloseme' ];

    /**
     * @return string[] Meta keys that hold plain values (unsorted, no guaranteed order).
     */
    public static function discover_for_post_type( string $post_type ): array {
        return array_map( 'strval', array_keys( self::discover( $post_type ), false, true ) );
    }

    /**
     * Every custom field of the sampled posts, read once per request.
     *
     * @return array<string, bool> Meta key => whether it holds an array.
     */
    public static function discover( string $post_type ): array {
        static $found = [];
        if ( isset( $found[ $post_type ] ) ) {
            return $found[ $post_type ];
        }
        $sample_ids = get_posts( [
            'post_type'      => $post_type,
            'posts_per_page' => self::SAMPLE_SIZE,
            'fields'         => 'ids',
            'post_status'    => 'any',
        ] );

        $keys = [];
        foreach ( $sample_ids as $post_id ) {
            self::collect_keys( get_post_meta( $post_id ), $keys );
        }

        return $found[ $post_type ] = $keys;
    }

    /**
     * @param array<string,array> $meta Raw get_post_meta()-shaped map.
     * @param array<string,bool>  $keys Accumulator, passed by reference.
     */
    private static function collect_keys( array $meta, array &$keys ): void {
        foreach ( $meta as $key => $values ) {
            if ( ! empty( $keys[ $key ] ) ) {
                continue;
            }
            foreach ( self::EXCLUDE_PREFIXES as $prefix ) {
                if ( strpos( $key, $prefix ) === 0 ) {
                    continue 2;
                }
            }
            // Only an array: an object can't come back from JSON as what it was. Read from its first letter, not unserialized.
            $value = (string) ( $values[0] ?? '' );
            if ( ! is_serialized( $value ) ) {
                $keys[ $key ] = false;
            } elseif ( $value[0] === 'a' ) {
                $keys[ $key ] = true;
            }
        }
    }
}
