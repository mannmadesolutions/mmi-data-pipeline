<?php
/**
 * Duplicate Products (Canonical Candidates) AJAX Controller
 *
 * Detects products from supplier feeds that appear to be the same physical
 * item listed more than once (e.g. via different vendors/distributors at
 * different dealer costs) and lets the user review and link them using the
 * existing `canonical` / `associated_product_ids` postmeta that the catalog
 * updater already consumes (MMI_Pipeline_Catalog_Updater::enforce_canonical_stock_rules()
 * in includes/catalog/class-pipeline-catalog-updater.php). This controller only
 * automates the *discovery* of candidates; it does not change how they're
 * consumed downstream.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use MannMade\DataPipeline\Importers\Product_CRUD_Manager;
use MannMade\DataPipeline\Stock_Override_Resolver;

/* ── Nonce used by all duplicate-products AJAX calls ──────────────────────── */
const CANONICAL_CANDIDATES_NONCE = 'mmi_pipeline_canonical_candidates';

// The Workbench's Duplicates pill stays open for hours: MMINonces refreshes this nonce for users the plugin allows.
add_filter( 'mmi_refreshable_nonces', static function ( $nonces ) {
    return (array) $nonces + [ CANONICAL_CANDIDATES_NONCE => 'mmi_data_pipeline_user_can' ];
} );

/**
 * Per-supplier feed field map. Skuport has no distinct "vendor" signal (its
 * source data only has a developer/brand-like field), so vendor stays null
 * for it — the UI shows "—" for those rows. xchange has both.
 *
 * `maker_field` names the maker for grouping when the listing isn't on our
 * site: XChange's `brand` is its product line ("PLUGIN", "Stand Alone"), so
 * its maker is the vendor company. Plugivery joined on 2026-10-28: the same
 * product from two distributors, listed once for each, is the most common
 * duplicate (Moog's Moogerfooger effects at XChange and Plugivery).
 */
function mmi_canonical_candidates_feed_configs(): array {
    return [
        'xchange' => [
            'file'         => 'xchange-products.json',
            'sku_field'    => 'sku',
            'name_field'   => 'product',
            'brand_field'  => 'brand',
            'maker_field'  => 'vendor',
            'vendor_field' => 'vendor',
            'dealer_field' => 'dealer_price',
            'map_field'    => 'map_price',
            'msrp_field'   => 'msrp_price',
        ],
        'skuport' => [
            'file'         => 'skuport-products.json',
            'sku_field'    => 'id',
            'name_field'   => 'name',
            'brand_field'  => 'developer',
            'maker_field'  => 'developer',
            'vendor_field' => null,
            'dealer_field' => 'cost',
            'map_field'    => 'map',
            'msrp_field'   => 'msrp',
        ],
        'plugivery' => [
            'file'         => 'plugivery-products.json',
            'sku_field'    => 'id',
            'name_field'   => 'name',
            'brand_field'  => 'brand_name',
            'maker_field'  => 'brand_name',
            'vendor_field' => null,
            'dealer_field' => 'cost',
            'map_field'    => 'map',
            'msrp_field'   => 'msrp',
        ],
    ];
}

/**
 * A maker + product-name pair as one key across distributors: our brand when the listing is on our site,
 * else the feed's maker, both without case, punctuation or a company's legal form ("SONNOX LTD." = "Sonnox").
 */
function mmi_canonical_candidates_maker_key( string $maker, string $name ): string {
    $norm = static function ( string $s ): string {
        $s = strtolower( remove_accents( html_entity_decode( $s, ENT_QUOTES ) ) );
        $s = preg_replace( '/[^a-z0-9]+/', ' ', $s );
        $s = preg_replace( '/\b(ltd|limited|inc|incorporated|llc|gmbh|corp|corporation|co|sl|ab|as|srl|bv)\b/', ' ', (string) $s );
        return trim( (string) preg_replace( '/\s+/', ' ', (string) $s ) );
    };
    return $norm( $maker ) . '|' . $norm( $name );
}

/**
 * Whether a group holds a pair of listings that could be one product. A distributor doesn't sell one product twice
 * under one brand, so two of its listings from the same brand are different products, however alike their names (Hal
 * Leonard's three "Craig Anderton" books at XChange, SKUs 1143-717/718/719, owner 2026-12-01). A pair counts when the
 * distributors differ or the distributor names two brands. A listing with no distributor brand to read (out of every
 * feed, or added by hand) is compared with everything.
 */
function mmi_canonical_candidates_has_contender_pair( array $members ): bool {
    $sources = [];
    foreach ( $members as $i => $m ) {
        $maker = (string) ( $m['maker'] ?? '' );
        $sources[ '' === $maker ? 'unknown-' . $i : $m['supplier'] . '|' . mmi_canonical_candidates_maker_key( $maker, '' ) ] = true;
    }
    return count( $sources ) > 1;
}

/**
 * Our listing for each supplier SKU (`_mmi_supplier_sku_{supplier}`, one query per supplier), and the brand
 * each listing carries (one query).
 *
 * @return array{ids: array<string,array<string,int>>, brands: array<int,string>}
 */
function mmi_canonical_candidates_listing_map(): array {
    global $wpdb;
    $ids = [];
    foreach ( array_keys( mmi_canonical_candidates_feed_configs() ) as $supplier ) {
        // audit-ok: one prepared query per supplier in the fixed 3-feed config
        foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT pm.meta_value sku, pm.post_id id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type IN ('product','product_variation') AND p.post_status <> 'trash' WHERE pm.meta_key = %s AND pm.meta_value <> '' ORDER BY pm.post_id", '_mmi_supplier_sku_' . $supplier ), ARRAY_A ) as $r ) {
            $ids[ $supplier ][ (string) $r['sku'] ] = $ids[ $supplier ][ (string) $r['sku'] ] ?? (int) $r['id'];
        }
    }
    $brands = [];
    foreach ( $wpdb->get_results( "SELECT tr.object_id id, t.name FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand' JOIN {$wpdb->terms} t ON t.term_id = tt.term_id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL -- fixed query: $wpdb table names and a literal taxonomy, no input
        $brands[ (int) $r['id'] ] = (string) $r['name'];
    }
    return [ 'ids' => $ids, 'brands' => $brands ];
}

/** Normalize a brand+product-name pair into a stable, comparable group key. */
function mmi_canonical_candidates_group_key( string $brand, string $name ): string {
    $norm = static fn( string $s ): string => preg_replace( '/\s+/', ' ', trim( strtolower( $s ) ) );
    return $norm( $brand ) . '|' . $norm( $name );
}

/**
 * Generic "product data winner" field registry — the customer-facing data
 * points an admin can pick a per-field winner for across a duplicate
 * group's resolved members, independent of which member is chosen as
 * canonical (promote any candidate to canonical while still using the best
 * available data, field by field, from any member — see
 * Product_CRUD_Manager::apply_field_winners()). Deliberately a short,
 * explicit list rather than every postmeta key a product carries — more
 * fields can be added here later with no other code needing to change,
 * since both the review UI (src/workbench/dupesLogic.ts) and the apply step key
 * off this same list.
 */
function mmi_canonical_candidates_asset_field_defs(): array {
    return [
        'image'   => [ 'label' => 'Image' ],
        'gallery' => [ 'label' => 'Gallery' ],
        'content' => [ 'label' => 'Description' ],
        'title'   => [ 'label' => 'Title' ],
        'excerpt' => [ 'label' => 'Short Desc' ],
    ];
}

/**
 * Per-product snapshot of the fields mmi_canonical_candidates_asset_field_defs()
 * lists — presence + a short preview, so the review UI can show what each
 * resolved member actually has to offer without pulling the whole post body
 * over the wire. A product legitimately has none of these (the whole reason
 * this feature exists — "may or may not have been present with the data
 * source data which created whichever product is currently canonical").
 */
function mmi_canonical_candidates_asset_snapshot( int $product_id ): array {
    if ( ! $product_id ) {
        return [];
    }

    $thumb_id    = (int) get_post_thumbnail_id( $product_id );
    $gallery     = get_post_meta( $product_id, '_product_image_gallery', true );
    $gallery_ids = array_values( array_filter( array_map( 'intval', explode( ',', (string) $gallery ) ) ) );
    $content     = mmi_canonical_candidates_plain_text( (string) get_post_field( 'post_content', $product_id ) );
    $excerpt     = mmi_canonical_candidates_plain_text( (string) get_post_field( 'post_excerpt', $product_id ) );

    // The first few gallery pictures, so galleries can be compared by eye.
    $shown = array_slice( $gallery_ids, 0, 6 );
    if ( $shown ) {
        update_meta_cache( 'post', $shown );
    }
    $gallery_thumbs = array_values( array_filter( array_map(
        static fn( $id ) => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
        $shown
    ) ) );

    return [
        // Raw stored value (not get_the_title()) so the preview shown here
        // matches exactly what Product_CRUD_Manager::apply_field_winners()
        // would actually copy if this member is picked as the title winner.
        'title'           => (string) get_post_field( 'post_title', $product_id ),
        'has_image'       => $thumb_id > 0,
        'image_id'        => $thumb_id,
        'image_thumb_url' => $thumb_id ? (string) wp_get_attachment_image_url( $thumb_id, 'thumbnail' ) : '',
        'gallery_count'   => count( $gallery_ids ),
        'gallery_key'     => implode( ',', $gallery_ids ),
        'gallery_thumbs'  => $gallery_thumbs,
        // Previews long enough to judge a description by, plus a word count
        // and a fingerprint so the panel can say which listings hold the same text.
        'has_content'     => $content !== '',
        'content_preview' => mmi_canonical_candidates_text_preview( $content, 280 ),
        'content_words'   => mmi_canonical_candidates_word_count( $content ),
        'content_hash'    => $content !== '' ? md5( $content ) : '',
        'has_excerpt'     => $excerpt !== '',
        'excerpt_preview' => mmi_canonical_candidates_text_preview( $excerpt, 200 ),
        'excerpt_words'   => mmi_canonical_candidates_word_count( $excerpt ),
        'excerpt_hash'    => $excerpt !== '' ? md5( $excerpt ) : '',
    ];
}

/**
 * Post HTML as one line of plain text (tags stripped, whitespace collapsed).
 * A heading or block ending reads as " · " so it doesn't run into the next sentence.
 */
function mmi_canonical_candidates_plain_text( string $html ): string {
    // Blank lines too: plain-text descriptions get their paragraphs from wpautop().
    $html = (string) preg_replace( '#</(h[1-6]|p|div|li|tr)>|<br\s*/?>|\R[ \t]*\R#i', ' · ', $html );
    $text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
    // Collapse separators left by empty blocks and trim them from the ends.
    return trim( (string) preg_replace( '/(\s·\s?)+/u', ' · ', $text ), " ·" );
}

/** Number of whitespace-separated words; 0 for an empty string. */
function mmi_canonical_candidates_word_count( string $text ): int {
    return $text === '' ? 0 : count( preg_split( '/\s+/u', $text ) );
}

/** Plain-text preview cut at a word boundary — not a full render. */
function mmi_canonical_candidates_text_preview( string $text, int $length ): string {
    if ( mb_strlen( $text ) <= $length ) {
        return $text;
    }
    $cut   = mb_substr( $text, 0, $length );
    $space = mb_strrpos( $cut, ' ' );
    return rtrim( $space > $length * 0.6 ? mb_substr( $cut, 0, $space ) : $cut, " ,.;:-" ) . '…';
}

/**
 * Resolves a brand NAME (as it appears in feed data or a canonical product's
 * own product_brand terms — this controller never has a term_id directly, only
 * a display string) to its real WooCommerce term thumbnail, via the same
 * `thumbnail_id` term-meta convention WooCommerce's native Product Brands
 * taxonomy already uses for `product_cat` and `product_brand` alike (confirmed
 * live: `get_term_meta( $term_id, 'thumbnail_id', true )` → a real attachment
 * ID on this install's actual brand terms). Statically cached per request —
 * this is called once per group row, and many groups share the same brand.
 *
 * @param string $brand
 * @return string Thumbnail URL, or '' if the brand has no matching term or no image.
 */
function mmi_canonical_candidates_brand_thumbnail_url( string $brand ): string {
    static $cache = [];

    $brand = trim( $brand );
    if ( $brand === '' ) {
        return '';
    }
    $key = strtolower( $brand );
    if ( array_key_exists( $key, $cache ) ) {
        return $cache[ $key ];
    }

    $url  = '';
    $term = get_term_by( 'name', $brand, 'product_brand' );
    if ( $term instanceof WP_Term ) {
        $thumb_id = get_term_meta( $term->term_id, 'thumbnail_id', true );
        if ( $thumb_id ) {
            $url = (string) ( wp_get_attachment_image_url( (int) $thumb_id, 'thumbnail' ) ?: '' );
        }
    }

    $cache[ $key ] = $url;
    return $url;
}

/**
 * A WC product's own featured image, at thumbnail size. Statically cached per
 * request for the same reason as the brand lookup above — a group's
 * recommended/canonical member is looked up once but this whole scan can
 * touch hundreds of products.
 *
 * @param int $product_id
 * @return string Thumbnail URL, or '' if the product has no featured image.
 */
function mmi_canonical_candidates_product_thumbnail_url( int $product_id ): string {
    static $cache = [];

    if ( ! $product_id ) {
        return '';
    }
    if ( array_key_exists( $product_id, $cache ) ) {
        return $cache[ $product_id ];
    }

    $url      = '';
    $thumb_id = get_post_thumbnail_id( $product_id );
    if ( $thumb_id ) {
        $url = (string) ( wp_get_attachment_image_url( (int) $thumb_id, 'thumbnail' ) ?: '' );
    }

    $cache[ $product_id ] = $url;
    return $url;
}

/**
 * A group's row picture: the first of these products (canonical or recommended
 * listing first) that has a featured image, so a canonical with none still
 * shows the product (owner, 2026-10-22: DigiLink's new canonical had none).
 *
 * @param int[] $product_ids In order of preference.
 */
function mmi_canonical_candidates_group_image_url( array $product_ids ): string {
    foreach ( $product_ids as $id ) {
        $url = mmi_canonical_candidates_product_thumbnail_url( (int) $id );
        if ( $url !== '' ) {
            return $url;
        }
    }
    return '';
}

/**
 * Parses associated_product_ids into a clean int[] regardless of storage
 * shape. Two real shapes exist in production data: a flat delimited string
 * (written by mmi_approve_duplicate_group below) and a nested repeater-style
 * array (['item-0' => ['associated_product_id' => '6451'], ...] — the shape
 * ~1,000 pre-existing real links on this install use, origin tool unknown).
 * $raw may already be an unserialized array (get_post_meta()'s return value
 * auto-unserializes) or a raw string (a direct $wpdb column read never does).
 * Mirrors MMI_Pipeline_Catalog_Updater::parse_associated_product_ids()
 * (class-pipeline-catalog-updater.php) — kept as a separate small function
 * here rather than a cross-file call, since that method is private and this
 * controller shouldn't reach into another class's internals for a ~15-line
 * parse. A naive `array_map('intval', $assoc)` on the nested shape silently
 * produces [1,1,1] (PHP's array-to-int truthy cast), not real product IDs —
 * confirmed live against product #18521's real associated_product_ids before
 * this fix; this was already wrong for the pre-existing $already_linked
 * check below, not just for the new recommendation logic added alongside it.
 *
 * @param mixed $raw
 * @return int[]
 */
function mmi_canonical_candidates_parse_associated_ids( $raw ): array {
    if ( is_array( $raw ) ) {
        $unserialized = $raw;
    } elseif ( is_string( $raw ) && trim( $raw ) !== '' ) {
        $unserialized = maybe_unserialize( $raw );
    } else {
        return [];
    }

    if ( is_array( $unserialized ) ) {
        $ids = [];
        foreach ( $unserialized as $item ) {
            $id = is_array( $item )
                ? (int) ( $item['associated_product_id'] ?? $item['product_id'] ?? $item['ID'] ?? $item['id'] ?? 0 )
                : (int) $item;
            if ( $id ) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    return array_filter( array_map( 'intval', preg_split( '/[,\|\s]+/', trim( (string) $unserialized ) ) ) );
}

/**
 * Every linked set of listings and the listings kept off sale as duplicates, read once per request.
 * Links count in either direction: a canonical naming its duplicates, or duplicates naming their
 * canonical (many links have only the second shape, the canonical's own list empty).
 *
 * @return array{root: array<int,int>, suppressed: array<int,bool>} root: listing id => an id shared by its whole set.
 */
function mmi_canonical_candidates_link_index(): array {
    static $index = null;
    if ( $index !== null ) {
        return $index;
    }
    global $wpdb;
    $parent = [];
    $find   = static function ( int $id ) use ( &$parent ): int {
        while ( $parent[ $id ] !== $id ) {
            $parent[ $id ] = $parent[ $parent[ $id ] ];
            $id            = $parent[ $id ];
        }
        return $id;
    };
    $rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'associated_product_ids' AND meta_value NOT IN ('', 'a:0:{}')" );
    foreach ( $rows as $row ) {
        $owner             = (int) $row->post_id;
        $parent[ $owner ] ??= $owner;
        foreach ( mmi_canonical_candidates_parse_associated_ids( $row->meta_value ) as $id ) {
            $parent[ $id ] ??= $id;
            $parent[ $find( $id ) ] = $find( $owner );
        }
    }
    $root = [];
    foreach ( array_keys( $parent ) as $id ) {
        $root[ $id ] = $find( $id );
    }
    $index = [
        'root'       => $root,
        'suppressed' => class_exists( 'MMI_Pipeline_Catalog_Updater' ) ? MMI_Pipeline_Catalog_Updater::suppressed_duplicate_ids() : [],
    ];
    return $index;
}

/**
 * Whether these listings are already one product, needing no link from a person: links tie them all
 * into one set, and Catalog Maintenance's duplicate rule leaves at most one of them on sale. Checking
 * only the canonical's own list showed over half of one brand's queue groups as unlinked (2026-11-21).
 *
 * @param int[] $ids Listing ids; zeros (feed items not imported) are ignored.
 */
function mmi_canonical_candidates_one_product( array $ids ): bool {
    $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
    if ( count( $ids ) < 2 ) {
        return false;
    }
    $links  = mmi_canonical_candidates_link_index();
    $set    = $links['root'][ $ids[0] ] ?? 0;
    $unsold = 0;
    foreach ( $ids as $id ) {
        if ( ! $set || ( $links['root'][ $id ] ?? 0 ) !== $set ) {
            return false;
        }
        if ( ! isset( $links['suppressed'][ $id ] ) && ++$unsold > 1 ) {
            return false;
        }
    }
    return true;
}

/**
 * Recommends a group's canonical member by lowest non-zero dealer_price
 * among RESOLVED members only (a real wc_product_id — an unresolved,
 * feed-only row can't be picked as canonical, matching the review UI's own
 * resolved-only radio-button gating). Ties broken by lowest wc_product_id
 * (deterministic). Falls back to the first resolved member when every
 * resolved member's dealer_price is zero/missing, so a group with no cost
 * signal still gets a recommendation rather than none.
 *
 * @param array $members
 * @return array|null The recommended member, or null if no member resolved.
 */
function mmi_canonical_candidates_recommend( array $members ): ?array {
    $resolved = array_filter( $members, fn( $m ) => ! empty( $m['wc_product_id'] ) );
    if ( empty( $resolved ) ) {
        return null;
    }

    $with_price = array_filter( $resolved, fn( $m ) => (float) $m['dealer_price'] > 0 );
    if ( ! empty( $with_price ) ) {
        usort( $with_price, function ( $a, $b ) {
            $cmp = $a['dealer_price'] <=> $b['dealer_price'];
            return $cmp !== 0 ? $cmp : ( (int) $a['wc_product_id'] <=> (int) $b['wc_product_id'] );
        } );
        return reset( $with_price );
    }

    return reset( $resolved );
}

/**
 * A listing's regular store price (its sale price is temporary), else its
 * active price; 0 for an unimported feed item or a product with no price.
 */
function mmi_canonical_candidates_store_price( int $product_id ): float {
    if ( $product_id <= 0 ) {
        return 0.0;
    }
    $regular = (string) get_post_meta( $product_id, '_regular_price', true );
    return round( (float) ( $regular !== '' ? $regular : get_post_meta( $product_id, '_price', true ) ), 2 );
}

/**
 * The group's price comparison, which the review queue shows instead of a cost
 * spread: many listings have no cost, and two listings at the same selling
 * price say far more about being one item than two equal costs do.
 *
 * Sets each member's store_price and list_price (the feed's MAP, else the store
 * price; list_price_source says which) and returns the group fields. Listings
 * with no price are left out of min/max rather than read as $0, and so are
 * listings whose price is a leftover (price_stale): out of stock and gone from
 * their supplier's feed, so nobody can pay it. Many hold a $55.00 placeholder
 * (over half of one brand's listings, 2026-11-21), which faked "prices differ".
 *
 * @param  array $members Group members, by reference.
 * @return array{price_min: float, price_max: float, price_spread: float, price_count: int, price_stale: int, price_match: bool}
 */
function mmi_canonical_candidates_price_summary( array &$members ): array {
    $prices = [];
    $stale  = 0;
    foreach ( $members as &$m ) {
        $map                    = round( (float) ( $m['map_price'] ?? 0 ), 2 );
        $m['store_price']       = mmi_canonical_candidates_store_price( (int) ( $m['wc_product_id'] ?? 0 ) );
        $m['list_price']        = $map > 0 ? $map : $m['store_price'];
        $m['list_price_source'] = $map > 0 ? 'map' : ( $m['store_price'] > 0 ? 'store' : '' );
        $m['price_stale']       = $m['list_price'] > 0 && ( $m['in_feed'] ?? null ) === false
            && ! in_array( (string) ( $m['stock_status'] ?? '' ), [ 'instock', 'onbackorder' ], true );
        if ( $m['price_stale'] ) {
            $stale++;
        } elseif ( $m['list_price'] > 0 ) {
            $prices[] = $m['list_price'];
        }
    }
    unset( $m );

    $min = $prices ? min( $prices ) : 0.0;
    $max = $prices ? max( $prices ) : 0.0;

    return [
        'price_min'    => $min,
        'price_max'    => $max,
        'price_spread' => round( $max - $min, 2 ),
        'price_count'  => count( $prices ),
        'price_stale'  => $stale,
        'price_match'  => count( $prices ) >= 2 && count( $prices ) === count( $members ) - $stale && round( $max - $min, 2 ) == 0,
    ];
}

/* ── Scan all configured feeds for duplicate candidates ───────────────────── */
/**
 * Scans the supplier feeds for listings of the same product (brand + name) and
 * returns the review queue's groups. Cached for 10 minutes; each fresh scan also
 * saves the review index (mmi_canonical_candidates_review_index()).
 */
function mmi_canonical_candidates_scan( bool $force_refresh = false ): array {
    if ( ! $force_refresh ) {
        $cached = get_transient( 'mmi_canonical_candidates_scan_cache' );
        if ( $cached !== false ) {
            return $cached;
        }
    }

    @set_time_limit( 120 );

    $json_dir = mmi_shared_lib_json_dir();

    $dismissed = array_flip( (array) MMI_DB::get_setting( 'mmi_canonical_candidates_dismissed', [] ) );

    // group_key => [ 'brand' => ..., 'name' => ..., 'members' => [ ...rows... ] ]
    $groups   = [];
    $listings = mmi_canonical_candidates_listing_map();

    foreach ( mmi_canonical_candidates_feed_configs() as $supplier => $cfg ) {
        $json_file = $json_dir . $cfg['file'];
        if ( ! file_exists( $json_file ) ) {
            continue;
        }
        $data = json_decode( file_get_contents( $json_file ), true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            continue;
        }
        $items = $data['products'] ?? $data['items'] ?? ( is_array( $data ) ? $data : [] );

        foreach ( $items as $item ) {
            $brand = (string) ( $item[ $cfg['brand_field'] ] ?? '' );
            $name  = (string) ( $item[ $cfg['name_field']  ] ?? '' );
            $sku   = (string) ( $item[ $cfg['sku_field'] ] ?? '' );
            // Grouped by maker: our brand when the listing is on our site, else the feed's maker.
            $listed = $listings['ids'][ $supplier ][ $sku ] ?? 0;
            $maker  = $listed && isset( $listings['brands'][ $listed ] ) ? $listings['brands'][ $listed ] : (string) ( $item[ $cfg['maker_field'] ] ?? '' );
            if ( $maker === '' || $name === '' ) {
                continue;
            }

            $key = mmi_canonical_candidates_maker_key( $maker, $name );
            // A group dismissed under its brand-and-name key (the feed's raw brand + name) stays dismissed.
            if ( isset( $dismissed[ $key ] ) || ( $brand !== '' && isset( $dismissed[ mmi_canonical_candidates_group_key( $brand, $name ) ] ) ) ) {
                continue;
            }

            $vendor = $cfg['vendor_field'] ? (string) ( $item[ $cfg['vendor_field'] ] ?? '' ) : '';

            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = [ 'brand' => html_entity_decode( $maker, ENT_QUOTES ), 'name' => $name, 'members' => [] ];
            }
            $groups[ $key ]['members'][] = [
                'supplier'     => $supplier,
                'sku'          => $sku,
                'vendor'       => $vendor,
                'maker'        => (string) ( $item[ $cfg['maker_field'] ] ?? '' ),
                'dealer_price' => (float) ( $item[ $cfg['dealer_field'] ] ?? 0 ),
                'map_price'    => (float) ( $item[ $cfg['map_field']    ] ?? 0 ),
                'msrp_price'   => (float) ( $item[ $cfg['msrp_field']   ] ?? 0 ),
                'in_feed'      => true,
                '_listed'      => $listed,
                '_raw'         => $item,
            ];
        }
    }

    $result = [];
    foreach ( $groups as $key => $group ) {
        if ( count( $group['members'] ) < 2 || ! mmi_canonical_candidates_has_contender_pair( $group['members'] ) ) {
            continue; // One listing, or one distributor's listings under one brand: nothing to deduplicate.
        }

        $resolved_ids = [];
        foreach ( $group['members'] as &$member ) {
            $supplier   = $member['supplier'];
            $product_id = $member['_listed'];
            if ( ! $product_id ) {
                $wc_key     = MMI_DB::get_primary_key( $supplier, 'wc', '_sku' );
                $product_id = MMI_Pipeline_Field_Resolver::find_product_id_by_primary_key( $wc_key, $member['sku'] );
            }

            $member['wc_product_id'] = $product_id;
            $member['is_canonical']  = false;

            if ( $product_id ) {
                $resolved_ids[]         = $product_id;
                $member['is_canonical'] = get_post_meta( $product_id, 'canonical', true ) === 'TRUE';
                $member['assets']       = mmi_canonical_candidates_asset_snapshot( $product_id );
                // Same field mmi_canonical_candidates_build_existing_member() sets, so the review
                // table's Status column reads the same way for either source.
                $member['stock_status'] = (string) get_post_meta( $product_id, '_stock_status', true );
                $member['held_by']      = mmi_canonical_candidates_held_by_rule( (int) $product_id, $member['_raw'], $supplier );
            }
            unset( $member['_raw'], $member['_listed'] );
        }
        unset( $member );

        // The same product at two distributors is only a duplicate when we list it twice.
        if ( count( array_unique( array_column( $group['members'], 'supplier' ) ) ) > 1 && count( array_unique( array_filter( $resolved_ids ) ) ) < 2 ) {
            continue;
        }

        $already_linked = mmi_canonical_candidates_one_product( $resolved_ids );
        // Settled by a ruling (DuplicateRulings.php): left out; holding a listing the ruling doesn't name: reopened.
        $ruled = mmi_dupes_ruling_check( array_column( $group['members'], 'wc_product_id' ) );
        if ( $ruled['covered'] && ! $already_linked ) {
            continue;
        }

        $recommended           = mmi_canonical_candidates_recommend( $group['members'] );
        $recommended_product_id = $recommended['wc_product_id'] ?? null;
        foreach ( $group['members'] as &$member ) {
            $member['is_recommended'] = $recommended_product_id !== null
                && $member['wc_product_id'] === $recommended_product_id;
        }
        unset( $member );

        $price = mmi_canonical_candidates_price_summary( $group['members'] );

        $result[] = [
            'group_key'              => $key,
            'brand'                  => $group['brand'],
            'name'                   => $group['name'],
            'members'                => $group['members'],
        ] + $price + [
            'already_linked'         => $already_linked,
            'recommended_product_id' => $recommended_product_id,
            'brand_thumbnail_url'    => mmi_canonical_candidates_brand_thumbnail_url( $group['brand'] ),
            'image_url'              => mmi_canonical_candidates_group_image_url( array_merge( [ (int) $recommended_product_id ], $resolved_ids ) ),
        ] + mmi_dupes_reopens_field( $ruled );
    }

    // Biggest selling-price discrepancy first.
    usort( $result, fn( $a, $b ) => $b['price_spread'] <=> $a['price_spread'] );

    $response = [
        'groups' => $result,
        'total'  => count( $result ),
    ];

    set_transient( 'mmi_canonical_candidates_scan_cache', $response, 10 * MINUTE_IN_SECONDS );
    mmi_canonical_candidates_save_review_index( $result, 'candidate' );

    return $response;
}


/**
 * Durable record of the groups the Duplicates queue shows as needing review (not
 * dismissed, not already linked), so other screens can show a product's duplicate
 * status without re-reading the feeds. Each scan replaces its own source's groups:
 * 'candidate' (brand + name feed matches), 'mpn' (same part number), 'title' (same brand and title here) or 'older' (an old
 * listing of a product on sale, CanonicalOlderListings.php). Approving or dismissing a
 * group removes it.
 */
function mmi_canonical_candidates_save_review_index( array $groups, string $source ): void {
    $index = mmi_canonical_candidates_review_index();
    $kept  = array_filter( $index['groups'], static fn( $g ) => ( $g['source'] ?? 'candidate' ) !== $source );
    foreach ( $groups as $g ) {
        if ( ! empty( $g['already_linked'] ) ) {
            continue;
        }
        $kept[ $g['group_key'] ] = [
            'source'      => $source,
            'name'        => (string) $g['name'],
            'product_ids' => array_values( array_unique( array_filter( array_map( 'intval', array_column( $g['members'], 'wc_product_id' ) ) ) ) ),
            'skus'        => array_values( array_unique( array_filter( array_map( 'strval', array_column( $g['members'], 'sku' ) ) ) ) ),
            'recommended_id' => (int) ( $g['recommended_product_id'] ?? 0 ),
            // Every listing imported: only then can the group be judged as held by another (mmi_canonical_candidates_waiting()).
            'complete'    => ! in_array( 0, array_map( 'intval', array_column( $g['members'], 'wc_product_id' ) ), true ),
        ];
    }
    MMI_DB::set_setting( 'mmi_canonical_candidates_review_index', [ 'scanned_at' => time(), 'groups' => $kept ] );
}

/**
 * How many groups wait for a decision, as the Duplicates pill lists them: the review index's groups, less each one
 * whose listings all sit in a bigger group (Duplicates folds those into one row; dupesLogic.ts fold()). An older-listing
 * group can hold its same-title twin but is never held. Read from the durable index the scans write, never from the feeds, so the Workbench's counts can
 * ask for it; 0 while scanning is switched off.
 *
 * @return array{count:int, scanned_at:int|null}
 */
function mmi_canonical_candidates_waiting(): array {
    $index = mmi_canonical_candidates_review_index();
    if ( ! (bool) MMI_DB::get_setting( 'mmi_duplicate_products_enabled', true ) ) {
        return [ 'count' => 0, 'scanned_at' => $index['scanned_at'] ];
    }
    $rank = [ 'mpn' => 0, 'candidate' => 1, 'older' => 2, 'title' => 3 ];
    // Groups that can hold or be held, and for each listing the groups holding it.
    $sets = [];
    $by_id = [];
    foreach ( $index['groups'] as $key => $g ) {
        $ids = array_values( array_unique( array_map( 'intval', (array) ( $g['product_ids'] ?? [] ) ) ) );
        if ( ! $ids || ! isset( $rank[ $g['source'] ?? '' ] ) || false === ( $g['complete'] ?? true ) ) {
            continue;
        }
        $sets[ $key ] = [ 'ids' => $ids, 'set' => array_flip( $ids ), 'rank' => $rank[ $g['source'] ], 'older' => 'older' === $g['source'] ];
        foreach ( $ids as $id ) {
            $by_id[ $id ][] = (string) $key;
        }
    }
    $outranks = static fn( array $a, string $ak, array $b, string $bk ): bool => count( $a['ids'] ) !== count( $b['ids'] )
        ? count( $a['ids'] ) > count( $b['ids'] )
        : ( $a['rank'] !== $b['rank'] ? $a['rank'] < $b['rank'] : strcmp( $ak, $bk ) < 0 );
    $held = 0;
    foreach ( $sets as $key => $e ) {
        if ( $e['older'] ) {
            continue; // an older-listing row is never held: its bulk link works on it as it is
        }
        foreach ( $by_id[ $e['ids'][0] ] ?? [] as $other ) {
            $o = $sets[ $other ];
            if ( $other !== (string) $key && $outranks( $o, $other, $e, (string) $key ) && ! array_diff_key( $e['set'], $o['set'] ) ) {
                $held++;
                break;
            }
        }
    }
    return [ 'count' => count( $index['groups'] ) - $held, 'scanned_at' => $index['scanned_at'] ];
}

/**
 * One product's duplicates, for the Workbench's product drawer: the groups waiting for a decision that list it (from
 * the last scan's review index, no feed read) and the listings its own link names.
 *
 * @return array{groups: array<int,array{key:string,source:string,others:int[]}>, linked: int[]}
 */
function mmi_canonical_candidates_for_product( int $product_id ): array {
    $groups = [];
    foreach ( mmi_canonical_candidates_review_index()['groups'] as $key => $g ) {
        $ids = array_map( 'intval', (array) ( $g['product_ids'] ?? [] ) );
        if ( in_array( $product_id, $ids, true ) ) { // audit-ok: $ids is one group's listings (2-5), not a dataset
            $groups[] = [ 'key' => (string) $key, 'source' => (string) ( $g['source'] ?? 'candidate' ), 'others' => array_values( array_diff( $ids, [ $product_id ] ) ) ];
        }
    }
    $linked = array_values( array_diff( mmi_canonical_candidates_parse_associated_ids( get_post_meta( $product_id, 'associated_product_ids', true ) ), [ $product_id ] ) );
    return [ 'groups' => $groups, 'linked' => $linked ];
}

/**
 * The Duplicates pill's address (Product Workbench → Needs a decision → Duplicates), with its chip, brand or open
 * group: [ 'chip' => 'no_sale', 'brand' => 'Moog', 'group' => 'legacy-123' ].
 */
function mmi_canonical_candidates_queue_url( array $args = [] ): string {
    $query = [ 'page' => 'mmi-data-pipeline', 'pipeline_tab' => 'workbench', 'wb_sec' => 'duplicates' ];
    foreach ( [ 'chip' => 'wb_dupes', 'brand' => 'wb_dupes_brand', 'group' => 'wb_dupes_group' ] as $arg => $param ) {
        if ( isset( $args[ $arg ] ) && '' !== (string) $args[ $arg ] ) {
            $query[ $param ] = (string) $args[ $arg ];
        }
    }
    return add_query_arg( array_map( 'rawurlencode', $query ), admin_url( 'admin.php' ) );
}

/**
 * The review index: [ 'scanned_at' => int|null, 'groups' => group_key => [ name, product_ids, skus ] ].
 * scanned_at is null until the Duplicates section has scanned once.
 */
function mmi_canonical_candidates_review_index(): array {
    $index = MMI_DB::get_setting( 'mmi_canonical_candidates_review_index', [] );
    return [
        'scanned_at' => is_array( $index ) && ! empty( $index['scanned_at'] ) ? (int) $index['scanned_at'] : null,
        'groups'     => is_array( $index ) && is_array( $index['groups'] ?? null ) ? $index['groups'] : [],
    ];
}

/** Removes the groups $drop( group_key, group ) picks from the review index (approve / dismiss). */
function mmi_canonical_candidates_drop_from_review_index( callable $drop ): void {
    $index = mmi_canonical_candidates_review_index();
    if ( $index['scanned_at'] === null ) {
        return;
    }
    $groups = array_filter( $index['groups'], static fn( $g, $key ) => ! $drop( (string) $key, $g ), ARRAY_FILTER_USE_BOTH );
    if ( count( $groups ) !== count( $index['groups'] ) ) {
        MMI_DB::set_setting( 'mmi_canonical_candidates_review_index', [ 'scanned_at' => $index['scanned_at'], 'groups' => $groups ] );
    }
}

add_action( 'wp_ajax_mmi_scan_duplicate_candidates', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    if ( ! (bool) MMI_DB::get_setting( 'mmi_duplicate_products_enabled', true ) ) {
        wp_send_json_error( [ 'code' => 'disabled', 'message' => 'Duplicate Products scanning is disabled — enable it via the section toggle before scanning.' ] );
    }

    wp_send_json_success( mmi_canonical_candidates_scan( ! empty( $_POST['force_refresh'] ) ) );
} );

/**
 * Takes a group's duplicate listings off sale now (out of stock, canonical=FALSE,
 * shop-only), rather than at the next Catalog Maintenance run up to an hour away.
 * The same rule and writes as that run's canonical phase, limited to these products.
 *
 * @param int[] $product_ids Every member of the group, canonical included.
 * @return int Products changed.
 */
function mmi_canonical_candidates_suppress_now( array $product_ids ): int {
    if ( ! class_exists( 'MMI_Pipeline_Catalog_Updater' ) ) {
        return 0;
    }
    $result = ( new MMI_Pipeline_Catalog_Updater() )->enforce_canonical_stock_rules_public( $product_ids );
    return (int) ( $result['changed'] ?? 0 );
}

/* ── Groups with nothing on sale ──────────────────────────────────────────── */

const MMI_DUPES_NOTHING_ON_SALE_KEY = 'mmi_duplicates_nothing_on_sale';

/**
 * Linked groups a customer can buy nothing from: the canonical listing is
 * published but out of stock, and every duplicate is held out of stock. Usually
 * the supplier retired the canonical's SKU and still sells the product under a
 * duplicate's, so a duplicate still in a supplier feed is named: Make Canonical
 * on it puts the product back on sale at the next Catalog Maintenance run.
 *
 * @param array|null $feed_index From mmi_canonical_candidates_build_feed_index().
 * @return array<int,int> Canonical id => a published duplicate still in a feed (0 when none).
 */
function mmi_canonical_candidates_nothing_on_sale( ?array $feed_index = null ): array {
    global $wpdb;

    if ( ! class_exists( 'MMI_Pipeline_Catalog_Updater' ) ) {
        return [];
    }
    $groups = MMI_Pipeline_Catalog_Updater::duplicate_groups();
    if ( ! $groups ) {
        return [];
    }

    $all_ids = array_merge( array_keys( $groups ), ...array_values( $groups ) );
    $in      = implode( ',', array_map( 'intval', $all_ids ) );
    $rows    = $wpdb->get_results( "
        SELECT p.ID AS id, p.post_status AS status, s.meta_value AS stock
        FROM {$wpdb->posts} p
        LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status'
        WHERE p.ID IN ({$in})
    ", OBJECT_K );

    $dead = array_filter( $groups, static function ( $ids, $canonical_id ) use ( $rows ) {
        $c = $rows[ $canonical_id ] ?? null;
        return $c && $c->status === 'publish' && ! in_array( (string) $c->stock, [ 'instock', 'onbackorder' ], true );
    }, ARRAY_FILTER_USE_BOTH );
    if ( ! $dead ) {
        return [];
    }

    // A duplicate that names the canonical belongs to it too, though the canonical's own list leaves it out
    // (XChange's #18561 named #7417, which never named it back, so no listing was offered to switch to, 2026-12-02).
    // Only a direct claim counts: a set joined through a listing two canonicals claim can hold another product.
    $named = [];
    foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'associated_product_ids' AND meta_value NOT IN ('', 'a:0:{}')" ) as $r ) {
        foreach ( mmi_canonical_candidates_parse_associated_ids( $r->meta_value ) as $id ) {
            if ( isset( $dead[ $id ] ) && (int) $r->post_id !== $id && ! isset( $groups[ (int) $r->post_id ] ) ) { // a canonical of its own group is not its duplicate
                $named[ $id ][] = (int) $r->post_id;
            }
        }
    }
    if ( $named ) {
        $extra = array_diff( array_merge( ...array_values( $named ) ), array_keys( $rows ) );
        if ( $extra ) {
            $rows += $wpdb->get_results( "
                SELECT p.ID AS id, p.post_status AS status, s.meta_value AS stock
                FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status'
                WHERE p.ID IN (" . implode( ',', array_map( 'intval', $extra ) ) . ')
            ', OBJECT_K );
        }
        foreach ( $named as $canonical_id => $ids ) {
            $dead[ $canonical_id ] = array_values( array_unique( array_merge( $dead[ $canonical_id ], $ids ) ) );
        }
    }

    // Supplier SKUs of the dead groups' duplicates, in one read.
    $member_ids = array_merge( ...array_values( $dead ) );
    $skus       = [];
    foreach ( $wpdb->get_results( "
        SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
        WHERE post_id IN (" . implode( ',', array_map( 'intval', $member_ids ) ) . ")
          AND meta_key LIKE '\\_mmi\\_supplier\\_sku\\_%'
          AND meta_value <> ''
    " ) as $r ) {
        $skus[ (int) $r->post_id ][ substr( $r->meta_key, strlen( '_mmi_supplier_sku_' ) ) ] = (string) $r->meta_value;
    }

    $feed_index = $feed_index ?? mmi_canonical_candidates_build_feed_index();
    $result     = [];
    foreach ( $dead as $canonical_id => $ids ) {
        $result[ $canonical_id ] = 0;
        foreach ( $ids as $aid ) {
            if ( ( $rows[ $aid ]->status ?? '' ) !== 'publish' ) {
                continue;
            }
            foreach ( $skus[ $aid ] ?? [] as $supplier => $sku ) {
                if ( isset( $feed_index[ $supplier ][ $sku ] )
                    && mmi_canonical_candidates_held_by_rule( (int) $aid, $feed_index[ $supplier ][ $sku ], $supplier ) === '' ) {
                    $result[ $canonical_id ] = $aid;
                    continue 3;
                }
            }
        }
    }
    return $result;
}

/**
 * Stores mmi_canonical_candidates_nothing_on_sale() for the dashboard alert and
 * the Data Pipeline header, which read it on page render. Written by each Catalog
 * Maintenance run (after feed sync, so a just-switched canonical is counted as
 * back on sale) and by every Duplicates scan.
 *
 * @param array<int,int>|null $map Already computed, or null to compute it now.
 */
function mmi_canonical_candidates_save_nothing_on_sale( ?array $map = null ): array {
    $map  = $map ?? mmi_canonical_candidates_nothing_on_sale();
    $rows = [];
    foreach ( $map as $canonical_id => $candidate_id ) {
        $rows[] = [ 'canonical' => (int) $canonical_id, 'candidate' => (int) $candidate_id ];
    }
    MMI_DB::set_setting( MMI_DUPES_NOTHING_ON_SALE_KEY, [ 'checked_at' => time(), 'groups' => $rows ] );
    return $rows;
}

/** @return array{count:int,switchable:int} From the stored snapshot. */
function mmi_canonical_candidates_nothing_on_sale_counts(): array {
    $groups = (array) ( MMI_DB::get_setting( MMI_DUPES_NOTHING_ON_SALE_KEY, [] )['groups'] ?? [] );
    return [
        'count'      => count( $groups ),
        'switchable' => count( array_filter( $groups, static fn( $g ) => ! empty( $g['candidate'] ) ) ),
    ];
}

/** "3 products have nothing on sale" */
function mmi_canonical_candidates_nothing_on_sale_label( int $count ): string {
    return sprintf( _n( '%d product has nothing on sale', '%d products have nothing on sale', $count, 'mmi-data-pipeline' ), $count );
}

/** The Duplicates queue address, opened on its "nothing on sale" chip. */
function mmi_canonical_candidates_nothing_on_sale_url(): string {
    return mmi_canonical_candidates_queue_url( [ 'chip' => 'no_sale' ] );
}

/** Drops worked groups from the snapshot until the next run re-checks them. */
function mmi_canonical_candidates_forget_nothing_on_sale( array $canonical_ids ): void {
    $snapshot = (array) MMI_DB::get_setting( MMI_DUPES_NOTHING_ON_SALE_KEY, [] );
    if ( empty( $snapshot['groups'] ) ) {
        return;
    }
    $drop               = array_flip( array_map( 'intval', $canonical_ids ) );
    $snapshot['groups'] = array_values( array_filter( (array) $snapshot['groups'], static fn( $g ) => ! isset( $drop[ (int) ( $g['canonical'] ?? 0 ) ] ) ) );
    MMI_DB::set_setting( MMI_DUPES_NOTHING_ON_SALE_KEY, $snapshot );
}

/* mmi_dashboard_alerts: the MannMade dashboard's "Needs attention" panel. */
add_filter( 'mmi_dashboard_alerts', function ( $alerts ) {
    $counts = mmi_canonical_candidates_nothing_on_sale_counts();
    if ( ! $counts['count'] || ! mmi_data_pipeline_user_can() ) {
        return $alerts;
    }
    $alerts[] = [
        'severity'    => 'warning',
        'title'       => 'Duplicates: ' . mmi_canonical_candidates_nothing_on_sale_label( $counts['count'] ),
        'description' => 'Each one\'s canonical listing is out of stock and its duplicates are held out of stock, so customers can\'t buy it.'
            . ( $counts['switchable']
                ? ' For ' . $counts['switchable'] . ' of them a duplicate is still in a supplier feed: Make Canonical on it puts the product back on sale.'
                : '' ),
        'url'         => mmi_canonical_candidates_nothing_on_sale_url(),
        'page_slug'   => 'mmi-data-pipeline',
    ];
    return $alerts;
} );

/* ── Link a group: write canonical + associated_product_ids ──────────────────── */

/**
 * Links listings as one product from the open group's ruling (mmi_dupes_settle, DuplicateRulings.php): the
 * per-field winners first, then the link, which records the ruling.
 *
 * @param int   $canonical_id The listing customers see.
 * @param int[] $associated   The listings hidden behind it.
 * @param array $winners_raw  Field => listing whose value the canonical keeps.
 * @param bool  $merge        Fold a second canonical (and its links) in: same part number or title groups.
 * @param int[] $apart        Listings of the group that are a different product (kept on the ruling).
 * @return array{message: string, associated: int[], ruling: array}
 */
function mmi_canonical_candidates_approve( int $canonical_id, array $associated, array $winners_raw, bool $merge, array $apart = [] ): array {
    // Per-field winners: see mmi_canonical_candidates_asset_field_defs() and Product_CRUD_Manager::apply_field_winners().
    // Donors are the canonical or a listing being linked, so a tampered request can't pull data from another product.
    $allowed = array_flip( array_merge( [ $canonical_id ], $associated ) );
    $winners = [];
    foreach ( $winners_raw as $field => $donor_id ) {
        if ( isset( $allowed[ (int) $donor_id ] ) ) {
            $winners[ (string) $field ] = (int) $donor_id;
        }
    }
    // Winners go through the write gateway (locks kept, Recent changes with Undo); the
    // canonical's empty content fields are filled from the listings it is linked to.
    $applied = Product_CRUD_Manager::apply_field_winners( $canonical_id, $winners, $associated );

    // Same-MPN groups can hold a second canonical (two half-linked groups of one product). Folding it in:
    // its own links join the chosen canonical's, and it stops being a canonical (the same reset
    // mmi_canonical_remove_group_member makes), so one product never has two canonical listings.
    $merged = [];
    if ( $merge ) {
        foreach ( $associated as $aid ) {
            if ( get_post_meta( $aid, 'canonical', true ) !== 'TRUE' ) {
                continue;
            }
            foreach ( mmi_canonical_candidates_parse_associated_ids( get_post_meta( $aid, 'associated_product_ids', true ) ) as $sub ) {
                if ( $sub > 0 && $sub !== $canonical_id && get_post_type( $sub ) === 'product' ) {
                    $associated[] = $sub;
                }
            }
            delete_post_meta( $aid, 'canonical' );
            delete_post_meta( $aid, 'associated_product_ids' );
            $merged[] = $aid;
        }
        $associated = array_values( array_unique( $associated ) );
    }

    $done       = mmi_canonical_candidates_link_group( $canonical_id, $associated, $merged, true, $apart, "Settled as one product: customers see #{$canonical_id}" );
    $associated = $done['associated'];

    mmi_data_pipeline_audit( 'canonical.approve', [
        'object_type' => 'product',
        'object_id'   => $canonical_id,
        'outcome'     => 'success',
        'details'     => [ 'associated_product_ids' => array_values( $associated ), 'apart' => array_values( $apart ), 'suppressed' => $done['suppressed'] ],
    ] );
    $n = count( $associated );
    return [
        'message'    => "Settled: customers see #{$canonical_id}; {$n} " . ( 1 === $n ? 'listing is' : 'listings are' ) . ' hidden behind it' . ( $merged ? ' (folded in former canonical #' . implode( ', #', $merged ) . ')' : '' ) . '.' . $done['on_sale'] . mmi_canonical_candidates_winners_note( $applied ),
        'associated' => $associated,
        'ruling'     => $done['ruling'],
    ];
}

/**
 * What a winners apply did beyond its picks, for the row's notice: fields left
 * alone because they are locked, and empty fields filled from the group.
 *
 * @param array $applied Product_CRUD_Manager::apply_field_winners()'s result.
 * @param bool  $picks   Also say how many picks were written.
 */
function mmi_canonical_candidates_winners_note( array $applied, bool $picks = true ): string {
    $labels = array_map( static fn( $d ) => $d['label'], mmi_canonical_candidates_asset_field_defs() );
    $name   = static fn( string $f ): string => $labels[ $f ] ?? ucwords( str_replace( [ '_mmi_', '_' ], [ '', ' ' ], $f ) );
    $out    = '';
    if ( $picks && ! empty( $applied['fields_applied'] ) ) {
        $out .= ' Applied ' . count( $applied['fields_applied'] ) . ' picked field(s) to the canonical product.';
    }
    if ( ! empty( $applied['fields_locked'] ) ) {
        $out .= ' Left alone because locked: ' . implode( ', ', array_map( $name, $applied['fields_locked'] ) ) . ' (unlock the field first to replace it).';
    }
    if ( ! empty( $applied['fields_filled'] ) ) {
        $out .= ' Filled from the group where the canonical had none: ' . implode( ', ', array_map( $name, $applied['fields_filled'] ) ) . '.';
    }
    return $out;
}

add_action( 'init', [ Product_CRUD_Manager::class, 'register_write_sources' ], 2 );

/**
 * Makes one listing canonical over others: the writes every link shares, from the review panel
 * and from a bulk link of older listings. The listing's existing links stay.
 *
 * @param int   $canonical_id
 * @param int[] $associated   The listings to link.
 * @param int[] $merged       Former canonical listings folded in (their review state is forgotten too).
 * @param bool  $put_on_sale  Off where the link must change nothing a customer can buy.
 * @param int[] $apart        Listings of the group that are a different product (kept on the ruling).
 * @param string $what        The ruling's history line.
 * @return array{associated: int[], suppressed: int, on_sale: string, ruling: array}
 */
function mmi_canonical_candidates_link_group( int $canonical_id, array $associated, array $merged = [], bool $put_on_sale = true, array $apart = [], string $what = 'Linked as one product' ): array {
    $existing   = array_filter( mmi_canonical_candidates_parse_associated_ids( get_post_meta( $canonical_id, 'associated_product_ids', true ) ), static fn( $id ) => $id > 0 && $id !== $canonical_id && get_post_type( $id ) === 'product' );
    $associated = array_values( array_unique( array_merge( array_map( 'intval', $existing ), array_map( 'intval', $associated ) ) ) );

    update_post_meta( $canonical_id, 'canonical', 'TRUE' );
    update_post_meta( $canonical_id, 'associated_product_ids', implode( ',', $associated ) );
    $suppressed = mmi_canonical_candidates_suppress_now( array_merge( [ $canonical_id ], $associated ) );
    $on_sale    = $put_on_sale ? mmi_canonical_candidates_put_canonical_on_sale( $canonical_id ) : '';
    mmi_canonical_candidates_forget_nothing_on_sale( array_merge( [ $canonical_id ], $merged ) );
    // The ruling: who settled it and when (DuplicateRulings.php). A group is worked once every listing it found is in it.
    $ruling = mmi_dupes_record_link( $canonical_id, $what, $apart );
    mmi_dupes_drop_settled_from_index( $ruling ? $ruling['ids'] : array_merge( [ $canonical_id ], $associated ) );

    delete_transient( 'mmi_canonical_candidates_scan_cache' );
    delete_transient( 'mmi_canonical_existing_groups_scan_cache' );
    do_action( 'mmi_duplicate_groups_changed' );

    return [ 'associated' => $associated, 'suppressed' => $suppressed, 'on_sale' => $on_sale, 'ruling' => $ruling ?? [] ];
}

/**
 * Apply per-field winners to an already-linked group's (source 'legacy') CURRENT
 * canonical product, independent of reassigning who's canonical — see
 * mmi_canonical_candidates_asset_field_defs()/apply_field_winners() above.
 * Donor IDs are restricted to the canonical itself or a product actually
 * named in its own associated_product_ids, so this can't be used to pull
 * data from a product outside the group being reviewed.
 */
add_action( 'wp_ajax_mmi_canonical_apply_field_winners', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    $canonical_id = (int) ( $_POST['canonical_product_id'] ?? 0 );
    if ( ! $canonical_id || get_post_type( $canonical_id ) !== 'product' ) {
        wp_send_json_error( [ 'message' => 'Invalid canonical product' ] );
    }

    $assoc      = get_post_meta( $canonical_id, 'associated_product_ids', true );
    $assoc_ids  = mmi_canonical_candidates_parse_associated_ids( $assoc );
    $allowed    = array_merge( [ $canonical_id ], $assoc_ids );

    $field_winners_raw = json_decode( wp_unslash( (string) ( $_POST['field_winners'] ?? '' ) ), true );
    if ( ! is_array( $field_winners_raw ) || empty( $field_winners_raw ) ) {
        wp_send_json_error( [ 'message' => 'No winners selected' ] );
    }

    $winners = [];
    foreach ( $field_winners_raw as $field => $donor_id ) {
        $donor_id = (int) $donor_id;
        // audit-ok: haystack is one canonical's associated listing IDs, a handful
        if ( in_array( $donor_id, $allowed, true ) ) {
            $winners[ (string) $field ] = $donor_id;
        }
    }

    $applied = Product_CRUD_Manager::apply_field_winners( $canonical_id, $winners, $assoc_ids );

    delete_transient( 'mmi_canonical_existing_groups_scan_cache' );

    if ( empty( $applied['fields_applied'] ) && empty( $applied['fields_filled'] ) ) {
        wp_send_json_error( [ 'message' => $applied['fields_locked'] ? 'Nothing applied.' . mmi_canonical_candidates_winners_note( $applied, false ) : 'Nothing to apply — every selected winner already matches the canonical product' ] );
    }

    mmi_data_pipeline_audit( 'canonical.apply_field_winners', [
        'object_type' => 'product',
        'object_id'   => $canonical_id,
        'outcome'     => 'success',
    ] );
    wp_send_json_success( [
        'message'        => trim( mmi_canonical_candidates_winners_note( $applied ) ),
        'fields_applied' => $applied['fields_applied'],
        'fields_locked'  => $applied['fields_locked'],
        'fields_filled'  => $applied['fields_filled'],
        'group'          => mmi_canonical_candidates_refresh_legacy_group( $canonical_id ),
    ] );
} );

/**
 * Confirmed Collisions — a different detection mode from the candidate scan
 * above, sharing the same section under its generalized "Duplicates" name.
 * A candidate is "these might be the same item across two vendor feeds"
 * (fuzzy brand+name match, resolved by linking as canonical/associated). A
 * collision is "two separate WC products both carry the SAME supplier
 * tracking key" — a real data-integrity defect, not a legitimate multi-
 * vendor scenario, with only one of the two ever reachable by any future
 * import run (see MMI_Pipeline_Field_Resolver::find_product_id_by_primary_key()'s
 * unordered LIMIT 1). See the SKU 1035-2515 investigation this mode was
 * built for.
 *
 * Whole-catalog, not scoped to one import profile's feed — a collision is a
 * fact about the store's product table, independent of which profile (if
 * any) currently previews that value.
 */
add_action( 'wp_ajax_mmi_scan_pk_collisions', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    if ( ! (bool) MMI_DB::get_setting( 'mmi_duplicate_products_enabled', true ) ) {
        wp_send_json_error( [ 'code' => 'disabled', 'message' => 'Duplicates scanning is disabled — enable it via the section toggle before scanning.' ] );
    }

    $suppliers = class_exists( 'MMI_Pipeline_Admin' )
        ? array_keys( MMI_Pipeline_Admin::get_configured_suppliers() )
        : [ 'xchange', 'skuport' ];

    $collisions = MMI_Pipeline_Field_Resolver::scan_all_primary_key_collisions( $suppliers );

    $groups = [];
    foreach ( $collisions as $supplier => $values ) {
        // Same lookup the real importer uses (find_product_id_by_primary_key()'s
        // unordered LIMIT 1) — whichever product this resolves to is the one
        // that keeps receiving price/stock updates going forward regardless of
        // what a user picks below, so it's surfaced as the recommended
        // canonical rather than left for a blind guess.
        $primary_key_wc = MMI_DB::get_primary_key( $supplier, 'wc', '_sku' );

        foreach ( $values as $value => $product_ids ) {
            $recommended_id = MMI_Pipeline_Field_Resolver::find_product_id_by_primary_key( $primary_key_wc, $value );

            // NOTE: `canonical = 'TRUE'` alone is NOT a meaningful signal here —
            // confirmed live that it's the prevailing default across the whole
            // catalog (13,359 TRUE rows vs. 8,204 total products, i.e. most
            // products carry it with no grouping at all; only 697 products are
            // ever actually suppressed via 'FALSE'). The only real signal that
            // a product was DELIBERATELY chosen as this group's canonical is
            // its own `associated_product_ids` actually naming one of the
            // OTHER members below — checked in the loop after $members is built.
            $members = [];
            foreach ( $product_ids as $product_id ) {
                $post = get_post( $product_id );
                if ( ! $post ) {
                    continue;
                }
                $members[] = [
                    'product_id'        => $product_id,
                    'product_name'      => $post->post_title,
                    'product_url'       => get_edit_post_link( $product_id ),
                    'sku'               => get_post_meta( $product_id, '_sku', true ),
                    'regular_price'     => get_post_meta( $product_id, '_regular_price', true ),
                    'stock_status'      => get_post_meta( $product_id, '_stock_status', true ),
                    'post_status'       => $post->post_status,
                    'is_recommended'    => $product_id === $recommended_id,
                    // Surfaced explicitly — a collision where BOTH sides are
                    // independently Reverb-synced means two live listings for
                    // one physical item, not just a stale catalog row. See
                    // mmi-reverb-integration's mmi_reverb_get_product_id_by_sku(),
                    // which resolves an incoming Reverb order to whichever of
                    // these products holds the matching SKU — not necessarily
                    // this one.
                    'reverb_listing_id' => get_post_meta( $product_id, 'reverb_listing_id', true ),
                    'reverb_sync'       => (bool) get_post_meta( $product_id, 'reverb_sync', true ),
                ];
            }
            if ( count( $members ) < 2 ) {
                continue; // One side got trashed/deleted since the scan query — nothing to show.
            }

            // Resolved once one member's own associated_product_ids actually
            // names every OTHER member of this exact group — the only real
            // evidence someone deliberately linked this pair (not just the
            // ambient default 'TRUE', see the note above). Mirrors
            // mmi_scan_duplicate_candidates()'s own $already_linked check.
            $canonical_id = 0;
            $resolved     = false;
            foreach ( $product_ids as $candidate_id ) {
                // associated_product_ids is stored as either a delimited string
                // or (some rows) an already-serialized array, the same two shapes
                // MMI_Pipeline_Catalog_Updater::enforce_canonical_stock_rules() handles.
                // A bare
                // (string) cast on the array case would silently produce the
                // literal string "Array", not an empty/no-op value.
                $assoc = get_post_meta( $candidate_id, 'associated_product_ids', true );
                if ( is_array( $assoc ) ) {
                    $assoc_ids = array_filter( array_map( 'intval', $assoc ) );
                } elseif ( is_string( $assoc ) && trim( $assoc ) !== '' ) {
                    $assoc_ids = array_filter( array_map( 'intval', preg_split( '/[,\|\s]+/', $assoc ) ) );
                } else {
                    $assoc_ids = [];
                }
                if ( empty( $assoc_ids ) ) {
                    continue;
                }
                $others = array_diff( $product_ids, [ $candidate_id ] );
                if ( empty( array_diff( $others, $assoc_ids ) ) ) {
                    $canonical_id = $candidate_id;
                    $resolved     = true;
                    break;
                }
            }

            $groups[] = [
                'supplier'           => $supplier,
                'value'              => $value,
                'members'            => $members,
                'canonical_id'       => $canonical_id,
                'resolved'           => $resolved,
                'recommended_id'     => $recommended_id,
            ];
        }
    }

    wp_send_json_success( [
        'groups' => $groups,
        'total'  => count( $groups ),
    ] );
} );

/**
 * What keeps a listing out of stock although its supplier's feed lists it: a
 * per-product stock override or a Custom Rule that forces out of stock (the
 * owner's "Out of Stock Rule" holds every Apogee Digital and Prism Sound product,
 * which suppliers still list). The same resolver imports and Catalog Maintenance
 * use, asked what it would do with an in-stock feed row.
 *
 * @return string '' when nothing does, else a phrase naming it.
 */
function mmi_canonical_candidates_held_by_rule( int $product_id, array $raw_item, string $supplier ): string {
    static $rules = null, $resolver = null;
    if ( ! $product_id || ! class_exists( Stock_Override_Resolver::class ) ) {
        return '';
    }
    if ( $resolver === null ) {
        $rules    = (array) MMI_DB::get_setting( 'mmi_stock_override_rules', [] );
        $resolver = new Stock_Override_Resolver( $rules );
    }
    if ( $resolver->resolve( $product_id, 'instock', $raw_item, $supplier ) !== 'outofstock' ) {
        return '';
    }
    if ( get_post_meta( $product_id, '_mmi_stock_override', true ) === 'force_outofstock' ) {
        $owner = \MannMade\DataPipeline\Workbench\Standing_Rules::owner_name( $product_id );
        return $owner !== '' ? 'the standing rule "' . $owner . '"' : 'a per-product stock override';
    }
    foreach ( $rules as $rule ) {
        $n = Stock_Override_Resolver::normalize_rule( (array) $rule );
        if ( ! empty( $n['enabled'] ) && ( $n['action'] ?? '' ) === 'force_outofstock'
            && Stock_Override_Resolver::rule_matches_product( (array) $rule, $product_id, $raw_item ) ) {
            return 'the Custom Rule "' . ( $n['name'] ?? 'unnamed' ) . '"';
        }
    }
    return 'a stock rule';
}

/**
 * Puts a listing that just became canonical on sale now, when it should be: its
 * supplier's feed lists it and no stock override or Custom Rule holds it out.
 * Until 2.58.18 it waited for the next Catalog Maintenance run (hourly), still
 * shop-only and out of search from its time as a duplicate.
 *
 * @return string A sentence for the action's message ('' when already on sale).
 */
function mmi_canonical_candidates_put_canonical_on_sale( int $product_id ): string {
    if ( get_post_status( $product_id ) !== 'publish' || ! class_exists( 'MMI_Pipeline_Catalog_Updater' ) ) {
        return '';
    }
    $in_stock = in_array( get_post_meta( $product_id, '_stock_status', true ), [ 'instock', 'onbackorder' ], true );
    $hidden   = has_term( 'exclude-from-search', 'product_visibility', $product_id );
    if ( $in_stock && ! $hidden ) {
        return '';
    }
    $raw = Stock_Override_Resolver::raw_feed_item( $product_id );
    if ( ! $raw ) {
        return $in_stock ? '' : " #{$product_id} stays out of stock: no supplier feed lists it.";
    }
    $held = mmi_canonical_candidates_held_by_rule( $product_id, $raw, Stock_Override_Resolver::product_supplier( $product_id ) );
    if ( $held !== '' ) {
        return $in_stock ? '' : " #{$product_id} stays out of stock: {$held} keeps it off sale.";
    }
    ( new MMI_Pipeline_Catalog_Updater() )->put_on_sale_public( $product_id );
    return " #{$product_id} is on sale now.";
}

/**
 * Supplier feeds read only to tell whether a supplier still sells a listing
 * (SKU present), not for brand + name matching or prices: Plugivery's feed has
 * no MAP/cost fields the review compares.
 */
function mmi_canonical_candidates_presence_feeds(): array {
    return [
        'plugivery' => [ 'file' => 'plugivery-products.json', 'sku_field' => 'id' ],
    ];
}

/**
 * Builds a supplier => [sku => raw feed item] index from the same feed files
 * mmi_scan_duplicate_candidates() reads (plus the presence-only feeds), for the
 * existing-groups scan's cost enrichment and "still sold" check below. Read once
 * per scan (itself 10-minute transient-cached), not per product — the same
 * file-read-cost discipline the Candidates scan already follows. A supplier with
 * no readable feed has no key, which callers read as "unknown", not "dropped".
 *
 * @return array<string, array<string, array>>
 */
function mmi_canonical_candidates_build_feed_index(): array {
    $json_dir = mmi_shared_lib_json_dir();

    $index = [];
    foreach ( mmi_canonical_candidates_feed_configs() + mmi_canonical_candidates_presence_feeds() as $supplier => $cfg ) {
        $json_file = $json_dir . $cfg['file'];
        if ( ! file_exists( $json_file ) ) {
            continue;
        }
        $data = json_decode( file_get_contents( $json_file ), true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            continue;
        }
        $items = $data['products'] ?? $data['items'] ?? ( is_array( $data ) ? $data : [] );

        $by_sku = [];
        foreach ( $items as $item ) {
            $sku = (string) ( $item[ $cfg['sku_field'] ] ?? '' );
            if ( $sku !== '' ) {
                $by_sku[ $sku ] = $item;
            }
        }
        $index[ $supplier ] = $by_sku;
    }
    return $index;
}

/**
 * Builds one member row for a DATABASE-sourced group (existing canonical/
 * associated_product_ids links), converging on the same shape a Candidates-
 * scan member has (supplier/sku/vendor/dealer_price/map_price/msrp_price/
 * wc_product_id/is_canonical) plus the extra display fields a DB-sourced
 * member needs and a feed member gets for free from the review UI's existing
 * per-supplier text (product_name/stock_status/visibility) — see
 * changelog.md 1.72.0 for the design rationale.
 *
 * Supplier is detected by whichever configured supplier's own SKU-tracking
 * postmeta (`_mmi_supplier_sku_{supplier}`, the same convention
 * Stock_Override_Resolver::detect_product_supplier() already uses
 * independently — duplicated here in miniature rather than reaching into
 * that class's private internals, matching this file's own existing
 * precedent for mmi_canonical_candidates_parse_associated_ids()) is
 * populated first. Cost basis prefers a real feed match by that supplier's
 * SKU; falls back to the stored COG postmeta (mmi_get_cog_meta_key(),
 * mmi-hub) when the product is no longer in the live feed or has no
 * detected supplier at all (a "native"/hand-added product).
 *
 * @param  int   $product_id
 * @param  bool  $is_canonical
 * @param  array $feed_index    From mmi_canonical_candidates_build_feed_index().
 * @return array
 */
function mmi_canonical_candidates_build_existing_member( int $product_id, bool $is_canonical, array $feed_index ): array {
    $configs      = mmi_canonical_candidates_feed_configs();
    $supplier_ids = class_exists( 'MMI_Pipeline_Admin' )
        ? array_keys( MMI_Pipeline_Admin::get_configured_suppliers() )
        : array_keys( $configs );

    $supplier      = '';
    $supplier_sku  = '';
    foreach ( $supplier_ids as $sid ) {
        $val = get_post_meta( $product_id, '_mmi_supplier_sku_' . $sid, true );
        if ( $val !== '' ) {
            $supplier     = $sid;
            $supplier_sku = $val;
            break;
        }
    }

    $dealer_price = 0.0;
    $map_price    = 0.0;
    $msrp_price   = 0.0;
    $vendor       = '';
    $maker        = '';

    $in_feed = $supplier !== '' && isset( $feed_index[ $supplier ][ $supplier_sku ] );
    $cfg     = $in_feed ? ( $configs[ $supplier ] ?? null ) : null;
    if ( $cfg ) {
        $item         = $feed_index[ $supplier ][ $supplier_sku ];
        $dealer_price = (float) ( $item[ $cfg['dealer_field'] ] ?? 0 );
        $map_price    = (float) ( $item[ $cfg['map_field']    ] ?? 0 );
        $msrp_price   = (float) ( $item[ $cfg['msrp_field']   ] ?? 0 );
        $vendor       = $cfg['vendor_field'] ? (string) ( $item[ $cfg['vendor_field'] ] ?? '' ) : '';
        $maker        = (string) ( $item[ $cfg['maker_field'] ] ?? '' );
    } elseif ( function_exists( 'mmi_get_cog_meta_key' ) ) {
        $dealer_price = (float) get_post_meta( $product_id, mmi_get_cog_meta_key(), true );
    }

    return [
        'supplier'      => $supplier !== '' ? $supplier : 'native',
        'sku'           => (string) get_post_meta( $product_id, '_sku', true ),
        'vendor'        => $vendor,
        'maker'         => $maker,
        'dealer_price'  => $dealer_price,
        'map_price'     => $map_price,
        'msrp_price'    => $msrp_price,
        'wc_product_id' => $product_id,
        'is_canonical'  => $is_canonical,
        'product_name'  => get_the_title( $product_id ) ?: '(untitled)',
        'stock_status'  => (string) get_post_meta( $product_id, '_stock_status', true ),
        'visibility'    => (string) ( get_post_meta( $product_id, '_visibility', true ) ?: 'visible' ),
        // null: no feed to check (hand-added, or a supplier whose feed isn't read here).
        'in_feed'       => isset( $feed_index[ $supplier ] ) ? $in_feed : null,
        'held_by'       => $in_feed ? mmi_canonical_candidates_held_by_rule( $product_id, $feed_index[ $supplier ][ $supplier_sku ], $supplier ) : '',
        'assets'        => mmi_canonical_candidates_asset_snapshot( $product_id ),
    ];
}

/**
 * Same-brand, same-manufacturer-part-number groups: a third source for the
 * Duplicates queue (source 'mpn'), for brands whose part numbers are known to be
 * one-number-per-product. Most brands' MPNs are NOT (measured 2026-09-30: one
 * PreSonus number on 9 unrelated products, one FinalEffect code on 3 plug-ins,
 * MusicLab v3 and v6 sharing numbers, used and new Mogami cables sharing one), so
 * nothing is matched unless a site registers a brand's format:
 *
 *     add_filter( 'mmi_duplicate_mpn_formats', fn( $f ) => $f + [ 'avid' => '/^9\d{3}-\d{5}-\d{2}$/' ] );
 *
 * A database scan like the linked-groups scan (listings outside every live feed
 * count too). Only groups that aren't already one fully linked group are returned;
 * a group with more than one canonical member is flagged.
 *
 * @return array[] groups in the same shape as mmi_scan_existing_canonical_groups'
 */
function mmi_canonical_candidates_mpn_groups( array $feed_index ): array {
    $formats = (array) apply_filters( 'mmi_duplicate_mpn_formats', [] );
    if ( ! $formats ) {
        return [];
    }
    global $wpdb;
    $brands       = array_map( 'strtolower', array_keys( $formats ) );
    $placeholders = implode( ',', array_fill( 0, count( $brands ), '%s' ) );
    $rows         = $wpdb->get_results( $wpdb->prepare(
        "SELECT p.ID id, t.name brand, UPPER(TRIM(m.meta_value)) mpn
         FROM {$wpdb->postmeta} m
         JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status = 'publish'
         JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
         JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand'
         JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
         WHERE m.meta_key = 'mpn' AND TRIM(m.meta_value) <> '' AND LOWER(t.name) IN ({$placeholders})",
        ...$brands
    ), ARRAY_A );

    $dismissed = array_flip( (array) MMI_DB::get_setting( 'mmi_canonical_candidates_dismissed', [] ) );
    $by        = [];
    foreach ( $rows as $r ) {
        $rx = $formats[ strtolower( $r['brand'] ) ] ?? ( $formats[ $r['brand'] ] ?? '' );
        if ( $rx === '' || ! preg_match( $rx, $r['mpn'] ) ) {
            continue; // not in the brand's trusted format: never grouped on
        }
        $by[ $r['brand'] . '|' . $r['mpn'] ][] = (int) $r['id'];
    }

    $groups = [];
    foreach ( $by as $key => $ids ) {
        $ids = array_values( array_unique( $ids ) );
        $ruled = mmi_dupes_ruling_check( $ids );
        if ( count( $ids ) < 2 || isset( $dismissed[ 'mpn-' . $key ] ) || $ruled['covered'] || mmi_canonical_candidates_one_product( $ids ) ) {
            continue;
        }
        [ $brand, $mpn ] = explode( '|', $key, 2 );
        $members = [];
        foreach ( $ids as $id ) {
            $members[] = mmi_canonical_candidates_build_existing_member( $id, get_post_meta( $id, 'canonical', true ) === 'TRUE', $feed_index );
        }
        $canonicals = array_values( array_filter( $members, static fn( $m ) => ! empty( $m['is_canonical'] ) ) );
        $recommended           = mmi_canonical_candidates_recommend( $members );
        $recommended_product_id = $recommended['wc_product_id'] ?? null;
        foreach ( $members as &$member ) {
            $member['is_recommended'] = $recommended_product_id !== null && $member['wc_product_id'] === $recommended_product_id;
        }
        unset( $member );
        $price   = mmi_canonical_candidates_price_summary( $members );
        $name_id = $canonicals ? (int) $canonicals[0]['wc_product_id'] : (int) $ids[0];
        $groups[] = [
            'group_key'              => 'mpn-' . $key,
            'source'                 => 'mpn',
            'match'                  => $mpn,
            'multiple_canonicals'    => count( $canonicals ) > 1,
            'brand'                  => $brand,
            'name'                   => get_the_title( $name_id ) ?: '(untitled)',
            'members'                => $members,
        ] + $price + [
            'already_linked'         => false,
            'recommended_product_id' => $recommended_product_id,
            'brand_thumbnail_url'    => mmi_canonical_candidates_brand_thumbnail_url( $brand ),
            'image_url'              => mmi_canonical_candidates_group_image_url( array_merge( [ (int) ( $recommended_product_id ?: $name_id ) ], $ids ) ),
        ] + mmi_dupes_reopens_field( $ruled );
    }
    return $groups;
}

/**
 * Same-brand, same-title groups: a fourth source for the Duplicates queue (source 'title'). Listings this store titles
 * identically under one brand but that no feed match, part number or link groups (two distributors' SKUs of one
 * product whose feed names differ). Product Paths folded these into one path node with no screen to link them
 * (PRODUCT_DATA_PROGRAM.md §6 item 61); here a person picks the canonical and links them like any other group.
 * Published listings only; a dismissed group ('title-' + key) and a fully linked one are left out.
 *
 * @return array[] groups in the same shape as mmi_canonical_candidates_mpn_groups()'
 */
function mmi_canonical_candidates_title_groups( array $feed_index ): array {
    global $wpdb;
    $rows = $wpdb->get_results(
        "SELECT p.ID id, p.post_title title, t.name brand
         FROM {$wpdb->posts} p
         JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
         JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_brand'
         JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
         WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.post_title <> ''",
        ARRAY_A
    );
    $dismissed = array_flip( (array) MMI_DB::get_setting( 'mmi_canonical_candidates_dismissed', [] ) );
    $by        = [];
    foreach ( $rows as $r ) {
        $by[ mmi_canonical_candidates_group_key( (string) $r['brand'], html_entity_decode( (string) $r['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ][] = (int) $r['id'];
    }

    $groups = [];
    foreach ( $by as $key => $ids ) {
        $ids = array_values( array_unique( $ids ) );
        $ruled = mmi_dupes_ruling_check( $ids );
        if ( count( $ids ) < 2 || isset( $dismissed[ 'title-' . $key ] ) || isset( $dismissed[ $key ] ) || $ruled['covered'] || mmi_canonical_candidates_one_product( $ids ) ) {
            continue;
        }
        $members = [];
        foreach ( $ids as $id ) {
            $members[] = mmi_canonical_candidates_build_existing_member( $id, get_post_meta( $id, 'canonical', true ) === 'TRUE', $feed_index );
        }
        if ( ! mmi_canonical_candidates_has_contender_pair( $members ) ) {
            continue;
        }
        $canonicals = array_values( array_filter( $members, static fn( $m ) => ! empty( $m['is_canonical'] ) ) );
        $recommended           = mmi_canonical_candidates_recommend( $members );
        $recommended_product_id = $recommended['wc_product_id'] ?? null;
        foreach ( $members as &$member ) {
            $member['is_recommended'] = $recommended_product_id !== null && $member['wc_product_id'] === $recommended_product_id;
        }
        unset( $member );
        $price    = mmi_canonical_candidates_price_summary( $members );
        $brand    = explode( '|', $key, 2 )[0];
        $groups[] = [
            'group_key'              => 'title-' . $key,
            'source'                 => 'title',
            'multiple_canonicals'    => count( $canonicals ) > 1,
            'brand'                  => (string) ( wp_get_post_terms( $ids[0], 'product_brand', [ 'fields' => 'names' ] )[0] ?? $brand ),
            'name'                   => get_the_title( $ids[0] ) ?: '(untitled)',
            'members'                => $members,
        ] + $price + [
            'already_linked'         => false,
            'recommended_product_id' => $recommended_product_id,
            'brand_thumbnail_url'    => mmi_canonical_candidates_brand_thumbnail_url( $brand ),
            'image_url'              => mmi_canonical_candidates_group_image_url( array_merge( [ (int) ( $recommended_product_id ?: $ids[0] ) ], $ids ) ),
        ] + mmi_dupes_reopens_field( $ruled );
    }
    return $groups;
}

/**
 * One existing linked group (source 'legacy') in the queue's group shape: the
 * canonical plus every real product its associated_product_ids names. Null when
 * it names none (canonical=TRUE with no real link is the ambient default, not a
 * group). Used by the full scan and by the single-group refresh after a
 * Duplicates action.
 *
 * @param mixed $assoc_raw  associated_product_ids, either storage shape.
 * @param array $feed_index From mmi_canonical_candidates_build_feed_index().
 * @param array $no_sale    From mmi_canonical_candidates_nothing_on_sale().
 */
function mmi_canonical_candidates_legacy_group( int $canonical_id, $assoc_raw, array $feed_index, array $no_sale ): ?array {
    $assoc_ids = array_values( array_unique( array_filter(
        mmi_canonical_candidates_parse_associated_ids( $assoc_raw ),
        fn( $id ) => $id > 0 && $id !== $canonical_id && get_post_type( $id ) === 'product'
    ) ) );
    if ( empty( $assoc_ids ) ) {
        return null;
    }

    $members = [ mmi_canonical_candidates_build_existing_member( $canonical_id, true, $feed_index ) ];
    foreach ( $assoc_ids as $aid ) {
        $members[] = mmi_canonical_candidates_build_existing_member( $aid, false, $feed_index );
    }

    $brand_terms = wp_get_post_terms( $canonical_id, 'product_brand', [ 'fields' => 'names' ] );
    $brand       = ( ! is_wp_error( $brand_terms ) && ! empty( $brand_terms ) ) ? $brand_terms[0] : '';

    $recommended            = mmi_canonical_candidates_recommend( $members );
    $recommended_product_id = $recommended['wc_product_id'] ?? null;
    foreach ( $members as &$member ) {
        $member['is_recommended'] = $recommended_product_id !== null
            && $member['wc_product_id'] === $recommended_product_id;
    }
    unset( $member );

    $price  = mmi_canonical_candidates_price_summary( $members );
    $ruling = mmi_dupes_ruling_of_link( $canonical_id );

    return [
        'group_key'              => 'legacy-' . $canonical_id,
        'source'                 => 'legacy',
        'canonical_product_id'   => $canonical_id,
        'brand'                  => $brand,
        'name'                   => get_the_title( $canonical_id ) ?: '(untitled)',
        'members'                => $members,
    ] + $price + [
        'already_linked'         => true,
        'ruling'                 => $ruling ? mmi_dupes_ruling_public( $ruling ) : null, // null: linked before rulings were recorded
        'nothing_on_sale'        => isset( $no_sale[ $canonical_id ] ),
        'sale_candidate_id'      => (int) ( $no_sale[ $canonical_id ] ?? 0 ),
        'recommended_product_id' => $recommended_product_id,
        'brand_thumbnail_url'    => mmi_canonical_candidates_brand_thumbnail_url( $brand ),
        'image_url'              => mmi_canonical_candidates_group_image_url( array_merge( [ $canonical_id ], $assoc_ids ) ),
    ];
}

/**
 * A changed linked group re-read for the queue, so the page swaps that one row
 * instead of rescanning every group. Also drops the full scan's cache (the
 * next Reload rescans). Null when the group no longer exists.
 */
function mmi_canonical_candidates_refresh_legacy_group( int $canonical_id ): ?array {
    delete_transient( 'mmi_canonical_existing_groups_scan_cache' );
    if ( ! $canonical_id || get_post_meta( $canonical_id, 'canonical', true ) !== 'TRUE' ) {
        return null;
    }
    $feed_index = mmi_canonical_candidates_build_feed_index();
    $no_sale    = mmi_canonical_candidates_nothing_on_sale( $feed_index );
    mmi_canonical_candidates_save_nothing_on_sale( $no_sale );
    return mmi_canonical_candidates_legacy_group( $canonical_id, get_post_meta( $canonical_id, 'associated_product_ids', true ), $feed_index, $no_sale );
}

/**
 * Existing canonical/associated_product_ids groups: links made outside the
 * Duplicates queue (by hand, by script, or by the JetEngine workflow), most
 * shown nowhere else in this admin UI. See changelog.md 1.72.0 for the
 * background. This is
 * a DATABASE scan (mirrors enforce_canonical_stock_
 * rules()'s own two-query shape in class-pipeline-catalog-updater.php),
 * never a feed scan: it finds every canonical=TRUE product whose
 * associated_product_ids actually names at least one other real product,
 * completely independent of whether either side is still in any live feed.
 * Merged into the same Duplicates queue client-side (src/workbench/dupesLogic.ts fold())
 * alongside mmi_scan_duplicate_candidates()'s fresh feed-match groups, each
 * tagged by 'source' so the two origins stay visually distinguishable in one
 * unified queue.
 */
add_action( 'wp_ajax_mmi_scan_existing_canonical_groups', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    if ( ! (bool) MMI_DB::get_setting( 'mmi_duplicate_products_enabled', true ) ) {
        wp_send_json_error( [ 'code' => 'disabled', 'message' => 'Duplicates scanning is disabled — enable it via the section toggle before scanning.' ] );
    }

    $force_refresh = ! empty( $_POST['force_refresh'] );
    if ( ! $force_refresh ) {
        $cached = get_transient( 'mmi_canonical_existing_groups_scan_cache' );
        if ( $cached !== false ) {
            wp_send_json_success( $cached );
        }
    }

    @set_time_limit( 120 );
    mmi_dupes_rulings_backfill();

    global $wpdb;

    $true_rows = $wpdb->get_results( "
        SELECT pm.post_id
        FROM {$wpdb->postmeta} pm
        JOIN {$wpdb->posts} p ON p.ID = pm.post_id
        WHERE pm.meta_key = 'canonical' AND pm.meta_value = 'TRUE' AND p.post_type = 'product'
    " );
    $true_ids = array_map( static fn( $r ) => (int) $r->post_id, $true_rows );

    $groups = [];

    if ( ! empty( $true_ids ) ) {
        $placeholders = implode( ',', array_fill( 0, count( $true_ids ), '%d' ) );
        $assoc_rows   = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'associated_product_ids' AND post_id IN ({$placeholders})",
            ...$true_ids
        ) );

        $feed_index = mmi_canonical_candidates_build_feed_index();
        $no_sale    = mmi_canonical_candidates_nothing_on_sale( $feed_index );
        mmi_canonical_candidates_save_nothing_on_sale( $no_sale );

        foreach ( $assoc_rows as $row ) {
            $group = mmi_canonical_candidates_legacy_group( (int) $row->post_id, $row->meta_value, $feed_index, $no_sale );
            if ( $group ) {
                $groups[] = $group;
            }
        }
    }

    // Same-MPN groups ride in this response (a third request would break the ≤2 auto-fired AJAX limit).
    $mpn_groups = mmi_canonical_candidates_mpn_groups( $feed_index ?? mmi_canonical_candidates_build_feed_index() );
    mmi_canonical_candidates_save_review_index( $mpn_groups, 'mpn' );
    $groups = array_merge( $groups, $mpn_groups );

    // Same-title groups (§6 item 61) ride here too.
    $title_groups = mmi_canonical_candidates_title_groups( $feed_index ?? mmi_canonical_candidates_build_feed_index() );
    mmi_canonical_candidates_save_review_index( $title_groups, 'title' );
    $groups = array_merge( $groups, $title_groups );

    // Old listings of products on sale ride here too: they read the same index.
    $older_groups = mmi_canonical_candidates_older_groups( $feed_index ?? mmi_canonical_candidates_build_feed_index() );
    mmi_canonical_candidates_save_review_index( $older_groups, 'older' );
    $groups = array_merge( $groups, $older_groups );

    // Different products and left as they are: the Settled tab (DuplicateRulings.php).
    $groups = array_merge( $groups, mmi_dupes_ruled_groups( $feed_index ?? mmi_canonical_candidates_build_feed_index() ) );

    usort( $groups, fn( $a, $b ) => $b['price_spread'] <=> $a['price_spread'] );

    $response = [
        'groups' => $groups,
        'total'  => count( $groups ),
    ];

    set_transient( 'mmi_canonical_existing_groups_scan_cache', $response, 10 * MINUTE_IN_SECONDS );

    wp_send_json_success( $response );
} );

/**
 * Remove one member from an existing group — resets that member back to a
 * plain, unlinked product (delete_post_meta(), mirroring the cleanup
 * script's own approach documented in AGENTS.md's "What went wrong once, and
 * why it healed") rather than immediately touching its stock/visibility.
 * enforce_canonical_stock_rules() only ever acts on a product it finds in
 * its own canonical_map query — with both meta keys gone, this product is
 * simply left alone (whatever stock/visibility it currently has) until a
 * real import or a future Candidates scan naturally re-evaluates it.
 *
 * If removing this member empties the group entirely, the canonical itself
 * is also reset to blank — a "group" of one canonical with nothing
 * associated is meaningless, not a state worth leaving behind.
 */
add_action( 'wp_ajax_mmi_canonical_remove_group_member', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    $canonical_id = (int) ( $_POST['canonical_product_id'] ?? 0 );
    $member_id    = (int) ( $_POST['member_product_id'] ?? 0 );

    if ( ! $canonical_id || get_post_meta( $canonical_id, 'canonical', true ) !== 'TRUE' ) {
        wp_send_json_error( [ 'message' => 'Not a canonical product' ] );
    }
    if ( ! $member_id ) {
        wp_send_json_error( [ 'message' => 'Missing member_product_id' ] );
    }

    $ids = mmi_canonical_candidates_parse_associated_ids( get_post_meta( $canonical_id, 'associated_product_ids', true ) );
    if ( ! in_array( $member_id, $ids, true ) ) {
        wp_send_json_error( [ 'message' => 'That product is not a member of this group' ] );
    }

    $remaining = array_values( array_diff( $ids, [ $member_id ] ) );

    delete_post_meta( $member_id, 'canonical' );
    delete_post_meta( $member_id, 'associated_product_ids' );

    $dissolved = empty( $remaining );
    if ( $dissolved ) {
        delete_post_meta( $canonical_id, 'canonical' );
        delete_post_meta( $canonical_id, 'associated_product_ids' );
        mmi_canonical_candidates_forget_nothing_on_sale( [ $canonical_id ] );
        mmi_dupes_forget_link( $canonical_id );
    } else {
        update_post_meta( $canonical_id, 'associated_product_ids', implode( ',', $remaining ) );
        mmi_dupes_forget_link( $canonical_id ); // the removed listing can be asked about again
        mmi_dupes_record_link( $canonical_id, "#{$member_id} taken out of the group" );
    }
    mmi_dupes_rulings_flush();

    do_action( 'mmi_duplicate_groups_changed' );

    mmi_data_pipeline_audit( 'canonical.remove_member', [
        'object_type' => 'product',
        'object_id'   => $canonical_id,
        'outcome'     => 'success',
        'details'     => [ 'member_product_id' => $member_id ],
    ] );
    wp_send_json_success( [
        'message'              => 'Removed product #' . $member_id . ' from the group — it is now a plain, unlinked product.'
            . ( $dissolved ? ' The group had no members left and was dissolved.' : '' ),
        'dissolved'            => $dissolved,
        'remaining_member_ids' => $remaining,
        'group'                => mmi_canonical_candidates_refresh_legacy_group( $canonical_id ),
    ] );
} );

/**
 * Reassign which member is canonical. The old canonical becomes an ordinary
 * associated member of the new one and is suppressed at once
 * (mmi_canonical_candidates_suppress_now()). The new canonical keeps whatever
 * stock it had as a duplicate; its supplier feed's next import or Catalog
 * Maintenance run puts it back on sale and in search, now that it is no
 * longer a duplicate.
 */
add_action( 'wp_ajax_mmi_canonical_reassign_canonical', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    $old_canonical_id = (int) ( $_POST['canonical_product_id'] ?? 0 );
    $new_canonical_id = (int) ( $_POST['new_canonical_id'] ?? 0 );

    if ( ! $old_canonical_id || get_post_meta( $old_canonical_id, 'canonical', true ) !== 'TRUE' ) {
        wp_send_json_error( [ 'message' => 'Not a canonical product' ] );
    }
    if ( ! $new_canonical_id || get_post_type( $new_canonical_id ) !== 'product' ) {
        wp_send_json_error( [ 'message' => 'Invalid replacement product' ] );
    }

    $ids = mmi_canonical_candidates_parse_associated_ids( get_post_meta( $old_canonical_id, 'associated_product_ids', true ) );
    if ( ! in_array( $new_canonical_id, $ids, true ) ) {
        wp_send_json_error( [ 'message' => 'That product is not a member of this group' ] );
    }

    $new_associated = array_values( array_unique( array_merge(
        array_diff( $ids, [ $new_canonical_id ] ),
        [ $old_canonical_id ]
    ) ) );

    update_post_meta( $new_canonical_id, 'canonical', 'TRUE' );
    update_post_meta( $new_canonical_id, 'associated_product_ids', implode( ',', $new_associated ) );

    delete_post_meta( $old_canonical_id, 'canonical' );
    delete_post_meta( $old_canonical_id, 'associated_product_ids' );

    mmi_canonical_candidates_suppress_now( array_merge( [ $new_canonical_id ], $new_associated ) );
    $on_sale = mmi_canonical_candidates_put_canonical_on_sale( $new_canonical_id );
    mmi_canonical_candidates_forget_nothing_on_sale( [ $old_canonical_id ] );
    mmi_dupes_record_link( $new_canonical_id, "Customers now see #{$new_canonical_id} instead of #{$old_canonical_id}" );
    mmi_dupes_rulings_flush();

    do_action( 'mmi_duplicate_groups_changed' );

    mmi_data_pipeline_audit( 'canonical.reassign', [
        'object_type' => 'product',
        'object_id'   => $new_canonical_id,
        'outcome'     => 'success',
        'details'     => [ 'old_canonical_id' => $old_canonical_id ],
    ] );
    wp_send_json_success( [
        'message'                => 'Product #' . $new_canonical_id . ' is now canonical; the other member(s) are out of stock and off the shop search now.' . $on_sale,
        'canonical_product_id'   => $new_canonical_id,
        'associated_product_ids' => $new_associated,
        'old_group_key'          => 'legacy-' . $old_canonical_id,
        'group'                  => mmi_canonical_candidates_refresh_legacy_group( $new_canonical_id ),
    ] );
} );

/**
 * Unlink an entire group — every member (canonical included) resets to a
 * plain, unlinked product, matching the same "reset to blank" convention
 * as the single-member removal above, extended to the whole group at once.
 */
add_action( 'wp_ajax_mmi_canonical_unlink_group', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    $canonical_id = (int) ( $_POST['canonical_product_id'] ?? 0 );
    if ( ! $canonical_id || get_post_meta( $canonical_id, 'canonical', true ) !== 'TRUE' ) {
        wp_send_json_error( [ 'message' => 'Not a canonical product' ] );
    }

    $ids = mmi_canonical_candidates_parse_associated_ids( get_post_meta( $canonical_id, 'associated_product_ids', true ) );

    foreach ( $ids as $member_id ) {
        delete_post_meta( $member_id, 'canonical' );
        delete_post_meta( $member_id, 'associated_product_ids' );
    }
    delete_post_meta( $canonical_id, 'canonical' );
    delete_post_meta( $canonical_id, 'associated_product_ids' );
    mmi_canonical_candidates_forget_nothing_on_sale( [ $canonical_id ] );
    mmi_dupes_forget_link( $canonical_id ); // reopened: its listings come back to To decide
    mmi_dupes_rulings_flush();

    mmi_canonical_candidates_refresh_legacy_group( 0 ); // drops the scan cache

    do_action( 'mmi_duplicate_groups_changed' );

    mmi_data_pipeline_audit( 'canonical.unlink', [
        'object_type' => 'product',
        'object_id'   => $canonical_id,
        'outcome'     => 'success',
    ] );
    wp_send_json_success( [
        'message'    => 'Group unlinked — all ' . ( count( $ids ) + 1 ) . ' product(s) reset to plain, unlinked products.',
        'member_ids' => array_merge( [ $canonical_id ], $ids ),
    ] );
} );

/**
 * Master enable/disable switch for the whole Duplicate Products section —
 * gates the one real entry point into this feature's logic, the feed scan
 * above (mmi_scan_duplicate_candidates). Dismiss/Approve are left ungated:
 * they only act on groups a scan already surfaced (nothing to run without
 * one), and blocking them mid-review over a toggle flipped elsewhere would
 * strand an in-progress decision with no benefit.
 */
add_action( 'wp_ajax_mmi_toggle_duplicate_products', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }

    $enabled = ! empty( $_POST['enabled'] );
    MMI_DB::set_setting( 'mmi_duplicate_products_enabled', $enabled );

    MMI_Logger::info(
        'Duplicate Products master switch set to ' . ( $enabled ? 'enabled' : 'disabled' ),
        [], 'sync', 'CanonicalCandidatesController'
    );

    mmi_data_pipeline_audit( 'settings.update', [
        'outcome' => 'success',
        'details' => [ 'keys' => [ 'mmi_duplicate_products_enabled' ], 'enabled' => $enabled ],
    ] );
    wp_send_json_success( [ 'enabled' => $enabled ] );
} );
