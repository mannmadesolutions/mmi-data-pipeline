<?php
/**
 * Content references
 *
 * Knows where Bricks data, blocks and shortcodes hold the ID of another post,
 * image or term. One walk serves both ways: the export notes every ID it
 * passes, the import swaps each for the ID the same thing has on this site.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_References {

    /** Bricks settings that hold a post's ID, or a list of them. */
    const POST_KEYS = [ 'postId', 'templateId', 'popupId', 'no_results_template', 'templatePreviewPostId', 'post_parent', 'post__in', 'post__not_in', 'ids' ];

    /** Blocks whose attribute holds an ID: block => [ attribute => post|term ]. */
    const BLOCKS = [
        'image'              => [ 'id' => 'post' ],
        'cover'              => [ 'id' => 'post' ],
        'file'               => [ 'id' => 'post' ],
        'audio'              => [ 'id' => 'post' ],
        'video'              => [ 'id' => 'post' ],
        'media-text'         => [ 'mediaId' => 'post' ],
        'gallery'            => [ 'ids' => 'post' ],
        'block'              => [ 'ref' => 'post' ],
        'navigation'         => [ 'ref' => 'post' ],
        'page-list'          => [ 'parentPageID' => 'post' ],
        'navigation-link'    => [ 'id' => 'link' ],
        'navigation-submenu' => [ 'id' => 'link' ],
    ];

    /** @var callable( string, int|string ): (int|string) kind (post, term, class) and ID => the ID to put there */
    private $to;
    private string $home;

    /**
     * @param callable $to   see $to above
     * @param string   $home address of the site the content is from, for its own ?p=123 links
     */
    public function __construct( callable $to, string $home ) {
        $this->to   = $to;
        $this->home = (string) preg_replace( '#^https?://#i', '', untrailingslashit( $home ) );
    }

    /**
     * Any text: blocks, shortcodes, image classes and plain ?p= links.
     */
    public function text( string $text ): string {
        if ( strpos( $text, '<!-- wp:' ) !== false ) {
            $text = $this->swap( '#<!-- wp:([a-z][a-z0-9-]*) (\{.*?\}) (/?)-->#s', $text, function ( array $m ): string {
                $old = json_decode( $m[2], true );
                $new = is_array( $old ) ? $this->block( $m[1], $old ) : $old;
                return $new === $old ? $m[0] : "<!-- wp:{$m[1]} " . serialize_block_attributes( $new ) . " {$m[3]}-->";
            } );
        }
        $text = $this->swap( '#\b(wp-image-|attachment_|custom_font_)(\d+)\b#', $text, fn( $m ) => $m[1] . $this->id( 'post', $m[2] ) );
        if ( strpos( $text, '[' ) !== false ) {
            $text = $this->swap( '#(\[(?:gallery|playlist|audio|video|bricks_template)\b[^\]]*?\b(?:ids|include|exclude|id)=["\'])([\d,\s]+)(["\'])#', $text, fn( $m ) => $m[1] . $this->ids( 'post', $m[2] ) . $m[3] );
        }
        if ( $this->home !== '' && stripos( $text, $this->home ) !== false ) {
            $text = $this->swap( '#(' . preg_quote( $this->home, '#' ) . '/?\?(?:p|page_id|attachment_id)=)(\d+)#i', $text, fn( $m ) => $m[1] . $this->id( 'post', $m[2] ) );
        }
        return $text;
    }

    /** Bricks data: a page's elements, a template's settings, a class or a component. */
    public function bricks( array $data ): array {
        return $this->node( $data, '' );
    }

    /** A list of IDs nested in any way, all of the same kind: a font's files by weight. */
    public function all( string $kind, $value ) {
        return is_array( $value ) ? array_map( fn( $v ) => $this->all( $kind, $v ), $value ) : ( self::is_id( $value ) ? $this->id( $kind, $value ) : $value );
    }

    /**
     * One ID, keeping it text when it was text: Bricks and WordPress compare both ways.
     *
     * @param int|string $id
     * @return int|string
     */
    public function id( string $kind, $id ) {
        $new = ( $this->to )( $kind, $id );
        return is_string( $id ) ? (string) $new : $new;
    }

    private function ids( string $kind, string $list ): string {
        return implode( ',', array_map( fn( $id ) => $this->id( $kind, trim( $id ) ), array_filter( explode( ',', $list ), fn( $id ) => trim( $id ) !== '' ) ) );
    }

    private function swap( string $pattern, string $text, callable $with ): string {
        return preg_replace_callback( $pattern, $with, $text ) ?? $text;
    }

    /** @param mixed $value */
    private static function is_id( $value ): bool {
        return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && preg_match( '/^[1-9]\d*$/D', $value ) );
    }

    /* ── Blocks ──────────────────────────────────────────────────────────── */

    private function block( string $name, array $attributes ): array {
        foreach ( self::BLOCKS[ $name ] ?? [] as $key => $kind ) {
            if ( isset( $attributes[ $key ] ) ) {
                $kind               = $kind === 'link' ? ( ( $attributes['kind'] ?? '' ) === 'taxonomy' ? 'term' : 'post' ) : $kind;
                $attributes[ $key ] = $this->all( $kind, $attributes[ $key ] );
            }
        }
        if ( $name === 'latest-posts' && is_array( $attributes['categories'] ?? null ) ) {
            foreach ( $attributes['categories'] as $i => $category ) {
                if ( isset( $category['id'] ) ) {
                    $attributes['categories'][ $i ]['id'] = $this->all( 'term', $category['id'] );
                }
            }
        }
        if ( $name === 'query' && is_array( $attributes['query'] ?? null ) ) {
            foreach ( [ 'taxQuery' => 'term', 'exclude' => 'post', 'parents' => 'post' ] as $key => $kind ) {
                if ( isset( $attributes['query'][ $key ] ) ) {
                    $attributes['query'][ $key ] = $this->all( $kind, $attributes['query'][ $key ] );
                }
            }
        }
        return $attributes;
    }

    /* ── Bricks ──────────────────────────────────────────────────────────── */

    /** @param string $element name of the element this is part of */
    private function node( array $data, string $element ): array {
        if ( isset( $data['settings'], $data['name'] ) && is_string( $data['name'] ) ) {
            $element = $data['name'];
        }
        $new = [];
        foreach ( $data as $key => $value ) {
            $new[ $key ] = $this->setting( $key, $value, $data, $element );
        }
        return $new;
    }

    /**
     * One setting, by its name and what is beside it.
     *
     * @param int|string $key
     * @param mixed      $value
     * @return mixed
     */
    private function setting( $key, $value, array $beside, string $element ) {
        $kind = is_string( $key ) ? $this->kind( $key, $beside, $element ) : '';
        if ( $kind !== '' && ( self::is_id( $value ) || is_array( $value ) ) ) {
            return $kind === 'class' ? array_map( fn( $id ) => is_string( $id ) ? ( $this->to )( 'class', $id ) : $id, (array) $value ) : $this->all( $kind, $value );
        }
        if ( is_array( $value ) ) {
            return $this->node( $value, $element );
        }
        if ( ! is_string( $value ) ) {
            return $value;
        }
        if ( $kind !== '' && preg_match( '/^\d+(\s*,\s*\d+)+$/D', $value ) ) {
            return $this->ids( $kind, $value );
        }
        if ( preg_match( '/^([A-Za-z0-9_-]+)::([1-9]\d*)$/D', $value, $m ) ) { // Bricks' own way to name a term: category::12
            return $m[1] . '::' . $this->id( 'term', $m[2] );
        }
        return $this->text( $value );
    }

    /** Whose ID a setting holds: post, term, class, or '' for none. */
    private function kind( string $key, array $beside, string $element ): string {
        switch ( $key ) {
            case '_cssGlobalClasses':
                return 'class';
            case 'id':
                // An image or file. A color, an element and a class have an id too, but no file.
                return isset( $beside['url'] ) || isset( $beside['filename'] ) || isset( $beside['full'] ) ? 'post' : '';
            case 'template':
                return $element === 'template' ? 'post' : '';
            case 'menu':
                return $element === 'nav-menu' ? 'term' : '';
            case 'terms':
                return isset( $beside['taxonomy'] ) && in_array( $beside['field'] ?? 'term_id', [ 'term_id', 'id' ], true ) ? 'term' : '';
            case 'value': // of a condition
                return [ 'post_id' => 'post', 'post_parent' => 'post', 'woo_product_category' => 'term', 'woo_product_tag' => 'term' ][ is_string( $beside['key'] ?? null ) ? $beside['key'] : '' ] ?? '';
        }
        return in_array( $key, self::POST_KEYS, true ) ? 'post' : '';
    }
}
