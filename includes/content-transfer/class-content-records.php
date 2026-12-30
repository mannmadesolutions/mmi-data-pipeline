<?php
/**
 * Content records
 *
 * A post, term or menu as plain data, read from this site and written to it.
 * The export saves what read() gives. The import compares that with what
 * read() gives here, writes only when they differ, and Undo writes back the
 * record read before.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Records {

    /** On what an import made: "<site>|<ID there>", so the next import finds it. */
    const ORIGIN = '_mmi_content_origin';

    /** Record field => WordPress's own. */
    const FIELDS = [
        'title'    => 'post_title',
        'slug'     => 'post_name',
        'status'   => 'post_status',
        'content'  => 'post_content',
        'excerpt'  => 'post_excerpt',
        'date'     => 'post_date',
        'date_gmt' => 'post_date_gmt',
        'parent'   => 'post_parent',
        'order'    => 'menu_order',
        'password' => 'post_password',
        'comments' => 'comment_status',
        'pings'    => 'ping_status',
    ];

    /** Custom fields that mean nothing in a copy, or that are written another way (an attachment's files). */
    const SKIP_META = '/^(_edit_lock|_edit_last|_wp_old_slug|_wp_old_date|_wp_trash_.*|_wp_desired_post_slug|_encloseme|_pingme|_oembed_.*|_wp_attached_file|_wp_attachment_metadata|_wp_attachment_backup_sizes|_mmi_content_origin|_menu_item_.*|_bricks_page_\w+_backup_.*)$/';

    /** Fields that hold Bricks data. */
    const BRICKS_META = [ '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2', '_bricks_page_settings', '_bricks_template_settings' ];

    /** Fields that hold image or file IDs, and nothing else. */
    const FILE_META = [ '_thumbnail_id', 'thumbnail_id', 'bricks_font_faces' ];

    /* ── What can travel ─────────────────────────────────────────────────── */

    /**
     * Post types a person may choose: those with a screen of their own, less what another export handles or the theme owns.
     *
     * @return array<string, string> name => label
     */
    public static function types(): array {
        $types = [];
        foreach ( get_post_types( [ 'show_ui' => true ], 'objects' ) as $type ) {
            if ( ! preg_match( '/^(attachment|product|product_variation|shop_.*|wc_.*|nav_menu_item|wp_template|wp_template_part|wp_global_styles|scheduled-action|acf-.*)$/', $type->name ) ) {
                $types[ $type->name ] = $type->labels->name;
            }
        }
        natcasesort( $types );
        return $types;
    }

    /** @return array<string, string> name => label */
    public static function taxonomies(): array {
        $taxonomies = [];
        foreach ( get_taxonomies( [ 'show_ui' => true ], 'objects' ) as $taxonomy ) {
            if ( ! in_array( $taxonomy->name, [ 'nav_menu', 'link_category' ], true ) ) {
                $taxonomies[ $taxonomy->name ] = $taxonomy->labels->name;
            }
        }
        natcasesort( $taxonomies );
        return $taxonomies;
    }

    /** This site's name in an origin: its address without the scheme. */
    public static function here(): string {
        return self::site( home_url() );
    }

    public static function site( string $url ): string {
        return strtolower( (string) preg_replace( '#^https?://(www\.)?#i', '', untrailingslashit( $url ) ) );
    }

    /* ── Reading ─────────────────────────────────────────────────────────── */

    public static function read_post( int $id ): ?array {
        $post = get_post( $id );
        if ( ! $post ) {
            return null;
        }
        $record = [ 'id' => $id, 'type' => $post->post_type ];
        foreach ( self::FIELDS as $name => $field ) {
            $record[ $name ] = $post->$field;
        }
        $record['path']   = is_post_type_hierarchical( $post->post_type ) ? get_page_uri( $post ) : $post->post_name;
        $record['author'] = (string) ( get_userdata( (int) $post->post_author )->user_login ?? '' );
        $record['origin'] = (string) get_post_meta( $id, self::ORIGIN, true );
        $record          += self::read_meta( 'post', $id );
        $record['terms']  = [];
        foreach ( array_intersect( get_object_taxonomies( $post->post_type ), array_keys( self::taxonomies() ) ) as $taxonomy ) {
            $record['terms'][ $taxonomy ] = self::ids( wp_get_object_terms( $id, $taxonomy, [ 'fields' => 'ids' ] ) );
        }
        if ( $post->post_type === 'attachment' ) {
            $record['mime'] = $post->post_mime_type;
            $record['file'] = self::read_file( $id );
        }
        return $record;
    }

    /** @param int[]|\WP_Error $ids */
    private static function ids( $ids ): array {
        $ids = is_wp_error( $ids ) ? [] : array_map( 'intval', $ids );
        sort( $ids );
        return $ids;
    }

    /**
     * An attachment's files: its path in the uploads folder, the names of it and its sizes, and what WordPress noted about them.
     *
     * @return array{path: string, names: string[], notes: array}
     */
    private static function read_file( int $id ): array {
        $path  = (string) get_post_meta( $id, '_wp_attached_file', true );
        $notes = wp_get_attachment_metadata( $id, true );
        $notes = is_array( $notes ) ? $notes : [];
        $names = array_merge( [ basename( $path ) ], array_column( (array) ( $notes['sizes'] ?? [] ), 'file' ), isset( $notes['original_image'] ) ? [ $notes['original_image'] ] : [] );
        return [ 'path' => $path, 'names' => array_values( array_unique( array_filter( $names, 'is_string' ) ) ), 'notes' => $notes ];
    }

    /**
     * Custom fields, arrays as arrays. A field holding a PHP object or bytes that aren't text can't travel as JSON.
     *
     * @return array{meta: array<string, array>, left: string[]}
     */
    private static function read_meta( string $of, int $id ): array {
        $meta = [];
        $left = [];
        foreach ( get_metadata( $of, $id ) ?: [] as $key => $values ) {
            if ( preg_match( self::SKIP_META, (string) $key ) ) {
                continue;
            }
            $values = array_map( 'maybe_unserialize', $values );
            if ( self::has_object( $values ) || json_encode( $values ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- wp_json_encode() would change the bytes to make them fit
                $left[] = (string) $key;
            } else {
                $meta[ $key ] = $values;
            }
        }
        ksort( $meta );
        return [ 'meta' => $meta, 'left' => $left ];
    }

    /** @param mixed $value */
    private static function has_object( $value ): bool {
        if ( ! is_array( $value ) ) {
            return is_object( $value );
        }
        foreach ( $value as $inner ) {
            if ( self::has_object( $inner ) ) {
                return true;
            }
        }
        return false;
    }

    public static function read_term( int $id ): ?array {
        $term = get_term( $id );
        if ( ! $term instanceof \WP_Term ) {
            return null;
        }
        return [
            'id'          => $id,
            'taxonomy'    => $term->taxonomy,
            'slug'        => $term->slug,
            'name'        => wp_specialchars_decode( $term->name, ENT_QUOTES ),
            'description' => $term->description,
            'parent'      => (int) $term->parent,
            'origin'      => (string) get_term_meta( $id, self::ORIGIN, true ),
        ] + self::read_meta( 'term', $id );
    }

    /** A menu with its items in order; an item's parent is its place in that list, counted from 1. */
    public static function read_menu( int $id ): ?array {
        $menu = wp_get_nav_menu_object( $id );
        if ( ! $menu ) {
            return null;
        }
        $items = wp_get_nav_menu_items( $id, [ 'post_status' => 'publish,draft' ] ) ?: [];
        $place = array_flip( array_column( $items, 'ID' ) );
        $rows  = [];
        foreach ( $items as $item ) {
            $parent = $place[ (int) $item->menu_item_parent ] ?? -1;
            $rows[] = [
                'type'        => $item->type,
                'object'      => $item->object,
                'object_id'   => $item->type === 'custom' ? 0 : (int) $item->object_id,
                'label'       => $item->title,
                'title'       => $item->post_title,
                'url'         => $item->url,
                'parent'      => $parent + 1,
                'target'      => $item->target,
                'attr_title'  => $item->attr_title,
                'description' => $item->post_content,
                'classes'     => implode( ' ', array_filter( (array) $item->classes ) ),
                'xfn'         => $item->xfn,
                'meta'        => self::read_meta( 'post', (int) $item->ID )['meta'],
            ];
        }
        return [
            'id'        => $id,
            'slug'      => $menu->slug,
            'name'      => wp_specialchars_decode( $menu->name, ENT_QUOTES ),
            'origin'    => (string) get_term_meta( $id, self::ORIGIN, true ),
            'locations' => array_keys( get_nav_menu_locations(), $id, true ),
            'items'     => $rows,
        ];
    }

    /* ── Changing what a record points to ────────────────────────────────── */

    /**
     * A post or term with every ID in it changed by $refs and every address by $address.
     *
     * @param callable( string ): string $address
     */
    public static function map( array $record, MMI_Content_References $refs, callable $address ): array {
        foreach ( [ 'content', 'excerpt', 'description' ] as $field ) {
            if ( isset( $record[ $field ] ) ) {
                $record[ $field ] = $address( $refs->text( $record[ $field ] ) );
            }
        }
        if ( ! empty( $record['parent'] ) ) {
            $record['parent'] = $refs->id( isset( $record['taxonomy'] ) ? 'term' : 'post', $record['parent'] );
        }
        foreach ( $record['terms'] ?? [] as $taxonomy => $ids ) {
            $ids = array_filter( $refs->all( 'term', $ids ) );
            sort( $ids );
            $record['terms'][ $taxonomy ] = $ids;
        }
        $record['meta'] = self::map_meta( $record['meta'] ?? [], $refs, $address );
        return $record;
    }

    private static function map_meta( array $meta, MMI_Content_References $refs, callable $address ): array {
        $meta = array_filter( $meta, fn( $key ) => ! preg_match( self::SKIP_META, (string) $key ), ARRAY_FILTER_USE_KEY ); // an attachment's path is never taken from a package
        foreach ( $meta as $key => $values ) {
            foreach ( $values as $i => $value ) {
                if ( in_array( $key, self::FILE_META, true ) ) {
                    $value = $refs->all( 'post', $value );
                } elseif ( is_array( $value ) && in_array( $key, self::BRICKS_META, true ) ) {
                    $value = $refs->bricks( $value );
                } elseif ( is_string( $value ) ) {
                    $value = $refs->text( $value );
                }
                $meta[ $key ][ $i ] = self::strings( $value, $address );
            }
        }
        return $meta;
    }

    /**
     * Every text inside $value, changed by $with.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function strings( $value, callable $with ) {
        if ( is_array( $value ) ) {
            return array_map( fn( $inner ) => self::strings( $inner, $with ), $value );
        }
        return is_string( $value ) ? $with( $value ) : $value;
    }

    /**
     * A menu's items for this site. One whose page or term isn't here becomes a plain link, or WordPress would drop it.
     *
     * @param callable( string ): string $address
     */
    public static function map_menu( array $menu, MMI_Content_References $refs, callable $address ): array {
        foreach ( $menu['items'] as $i => $item ) {
            $item['url'] = $address( (string) $item['url'] );
            if ( in_array( $item['type'], [ 'post_type', 'taxonomy' ], true ) ) {
                $item['object_id'] = (int) $refs->id( $item['type'] === 'taxonomy' ? 'term' : 'post', (int) $item['object_id'] );
                if ( ! $item['object_id'] ) {
                    $item = array_merge( $item, [ 'type' => 'custom', 'object' => 'custom', 'title' => $item['label'] ] );
                }
            }
            $item['meta']        = self::map_meta( $item['meta'] ?? [], $refs, $address );
            $menu['items'][ $i ] = $item;
        }
        return $menu;
    }

    /* ── Comparing ───────────────────────────────────────────────────────── */

    /**
     * What writing $want over $now would change, by name. Fields only this site has are left alone, so they don't count.
     *
     * @return string[]
     */
    public static function differs( array $want, array $now ): array {
        $want    = self::without_links( $want );
        $now     = self::without_links( $now );
        $changes = [];
        foreach ( array_merge( array_keys( self::FIELDS ), [ 'name', 'description', 'author', 'items' ] ) as $field ) {
            if ( array_key_exists( $field, $want ) && ! self::same( $want[ $field ], $now[ $field ] ?? null ) && ! ( $field === 'slug' && self::slug_is_taken( $want, $now ) ) ) {
                $changes[] = $field;
            }
        }
        foreach ( $want['meta'] ?? [] as $key => $values ) {
            if ( ! self::same( $values, $now['meta'][ $key ] ?? null ) ) {
                $changes[] = 'field ' . $key;
            }
        }
        foreach ( $want['terms'] ?? [] as $taxonomy => $ids ) {
            if ( taxonomy_exists( $taxonomy ) && ! self::same( $ids, $now['terms'][ $taxonomy ] ?? [] ) ) {
                $changes[] = $taxonomy;
            }
        }
        return $changes;
    }

    /** A menu item's label and address follow the page or term it leads to; only a plain link has its own. */
    private static function without_links( array $record ): array {
        foreach ( $record['items'] ?? [] as $i => $item ) {
            unset( $record['items'][ $i ]['label'] );
            if ( $item['type'] !== 'custom' ) {
                unset( $record['items'][ $i ]['url'] );
            }
        }
        return $record;
    }

    /** Whether $now has another slug only because something else here uses the one it wants: "about-2". */
    private static function slug_is_taken( array $want, array $now ): bool {
        return isset( $now['type'] ) && wp_unique_post_slug( $want['slug'], $now['id'], $now['status'], $now['type'], (int) $now['parent'] ) === $now['slug'];
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    private static function same( $a, $b ): bool {
        return self::plain( $a ) === self::plain( $b );
    }

    /** @param mixed $value */
    private static function plain( $value ): string {
        return (string) wp_json_encode( is_scalar( $value ) ? (string) $value : $value );
    }

    /**
     * One line for what a person edits in a record, to see later whether anyone did. Custom fields aren't in it, page-builder
     * data aside: other plugins keep counters and scores there.
     */
    public static function print_of( ?array $record ): string {
        if ( $record === null ) {
            return '';
        }
        $record = self::without_links( $record );
        $edited = array_intersect_key( $record, self::FIELDS + array_flip( [ 'name', 'description', 'items', 'terms' ] ) );
        return md5( self::plain( $edited + [ 'bricks' => array_intersect_key( $record['meta'] ?? [], array_flip( self::BRICKS_META ) ) ] ) );
    }

    /* ── Writing ─────────────────────────────────────────────────────────── */

    /** Adds an empty draft for a post that will be filled in later: others may point to it. */
    public static function add_post( string $type, string $title, string $origin ): int {
        $id = wp_insert_post( wp_slash( [ 'post_type' => $type, 'post_title' => $title !== '' ? $title : '-', 'post_status' => 'draft', 'meta_input' => [ self::ORIGIN => $origin ] ] ), true );
        return self::checked( $id );
    }

    /** Makes post $id what $want says. */
    public static function write_post( int $id, array $want ): void {
        $fields = [ 'ID' => $id, 'edit_date' => true ];
        foreach ( self::FIELDS as $name => $field ) {
            if ( isset( $want[ $name ] ) ) {
                $fields[ $field ] = $want[ $name ];
            }
        }
        $author = isset( $want['author'] ) ? get_user_by( 'login', $want['author'] ) : false;
        if ( $author ) {
            $fields['post_author'] = $author->ID;
        }
        self::checked( wp_update_post( wp_slash( $fields ), true ) );
        self::write_meta( 'post', $id, $want['meta'] ?? [] );
        foreach ( $want['terms'] ?? [] as $taxonomy => $ids ) {
            if ( taxonomy_exists( $taxonomy ) ) {
                wp_set_object_terms( $id, array_map( 'intval', $ids ), $taxonomy );
            }
        }
    }

    private static function write_meta( string $of, int $id, array $meta ): void {
        foreach ( $meta as $key => $values ) {
            if ( count( $values ) === 1 ) {
                update_metadata( $of, $id, $key, wp_slash( $values[0] ) );
                if ( count( get_metadata( $of, $id, $key ) ?: [] ) === 1 ) {
                    continue;
                }
            }
            delete_metadata( $of, $id, $key );
            foreach ( $values as $value ) {
                add_metadata( $of, $id, $key, wp_slash( $value ) );
            }
        }
    }

    /** Takes away the fields an import added to something that was here before. */
    public static function drop_meta( string $of, int $id, array $keep ): void {
        foreach ( array_keys( self::read_meta( $of, $id )['meta'] ) as $key ) {
            if ( ! isset( $keep[ $key ] ) ) {
                delete_metadata( $of, $id, $key );
            }
        }
    }

    public static function add_term( array $want, string $origin ): int {
        $made = wp_insert_term( wp_slash( $want['name'] ), $want['taxonomy'], [ 'slug' => $want['slug'] ] );
        $id   = is_wp_error( $made ) ? (int) $made->get_error_data( 'term_exists' ) : (int) $made['term_id'];
        if ( ! $id ) {
            return self::checked( $made );
        }
        if ( ! is_wp_error( $made ) ) {
            update_term_meta( $id, self::ORIGIN, wp_slash( $origin ) );
        }
        return $id;
    }

    public static function write_term( int $id, array $want ): void {
        self::checked( wp_update_term( $id, $want['taxonomy'], wp_slash( array_intersect_key( $want, array_flip( [ 'name', 'slug', 'description', 'parent' ] ) ) ) ) );
        self::write_meta( 'term', $id, $want['meta'] ?? [] );
    }

    /** Adds an empty menu under $name, or "name 2" when that one is taken. */
    public static function add_menu( string $name, string $origin ): int {
        for ( $n = 1; wp_get_nav_menu_object( $n > 1 ? "$name $n" : $name ); ) {
            $n++;
        }
        $id = self::checked( wp_create_nav_menu( wp_slash( $n > 1 ? "$name $n" : $name ) ) );
        update_term_meta( $id, self::ORIGIN, wp_slash( $origin ) );
        return $id;
    }

    /** Gives menu $id the items of $want in place of its own. */
    public static function write_menu( int $id, array $want ): void {
        foreach ( wp_get_nav_menu_items( $id, [ 'post_status' => 'publish,draft' ] ) ?: [] as $item ) {
            wp_delete_post( $item->ID, true );
        }
        $made = [ 0 ];
        foreach ( $want['items'] as $i => $item ) {
            $new = self::checked( wp_update_nav_menu_item( $id, 0, wp_slash( [
                'menu-item-object-id'   => $item['object_id'],
                'menu-item-object'      => $item['object'],
                'menu-item-parent-id'   => $made[ $item['parent'] ] ?? 0,
                'menu-item-position'    => $i + 1,
                'menu-item-type'        => $item['type'],
                'menu-item-title'       => $item['title'],
                'menu-item-url'         => $item['type'] === 'custom' ? $item['url'] : '',
                'menu-item-description' => $item['description'],
                'menu-item-attr-title'  => $item['attr_title'],
                'menu-item-target'      => $item['target'],
                'menu-item-classes'     => $item['classes'],
                'menu-item-xfn'         => $item['xfn'],
                'menu-item-status'      => 'publish',
            ] ) ) );
            self::write_meta( 'post', $new, $item['meta'] ?? [] );
            $made[] = $new;
        }
    }

    /** @param int|\WP_Error $id */
    private static function checked( $id ): int {
        if ( is_wp_error( $id ) || ! $id ) {
            throw new \RuntimeException( 'WordPress refused a change: ' . ( is_wp_error( $id ) ? $id->get_error_message() : 'no reason given' ) );
        }
        return (int) $id;
    }
}
