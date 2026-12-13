<?php
/**
 * Duplicates' rulings: what a person decided about a set of listings, kept so no scan asks again
 * (owner 2026-11-29: "Once a pairing has been made, it needs to be clearly marked as settled law").
 *
 * A ruling is one of three verdicts:
 * - one       the listings are one product: `kept` is the listing customers see, `hidden` the duplicates linked to
 *             it, `apart` any listing in the group that is a different product;
 * - different the listings are different products;
 * - leave     nothing in the group can be sold, so it is left as it is.
 *
 * A ruling is kept by listing number, not by the group key of the scan that found the listings, so every scan that
 * groups the same listings (brand + name in the feeds, the same title, the same part number, an older listing) reads
 * it. A group whose listings a ruling names, all of them, is settled; a group that also holds a listing the ruling
 * doesn't name reopens it ("reopens" on the group), asking about the new listing.
 *
 * A one-product ruling holds while its kept listing is still canonical (the link itself stays in the canonical /
 * associated_product_ids post meta, which the catalog reads); a leave-as-is ruling holds while nothing in it is in
 * stock. The link actions in CanonicalCandidatesController.php keep the rulings in step.
 *
 * Kept in one setting, keyed by the listing numbers sorted and joined (a few hundred rulings of about 400 bytes).
 * Changes are written once a request (mmi_dupes_rulings_flush(), also run on shutdown), so a batch of 25 is one write.
 *
 * @package MannMade\DataPipeline
 */

defined( 'ABSPATH' ) || exit;

const MMI_DUPES_RULINGS_KEY = 'mmi_duplicate_rulings';
/** Set once the links made before rulings were kept have been matched to the audit log (mmi_dupes_rulings_backfill()). */
const MMI_DUPES_BACKFILLED_KEY = 'mmi_duplicate_rulings_backfilled';
/** Which listing customers see when a person hasn't picked one (mmi_dupes_keep_rule()). */
const MMI_DUPES_KEEP_RULE_KEY = 'mmi_duplicates_keep_rule';
/** cost: the lowest cost (owner rule 2026-09-30, the default); earnings: the most left from the price after cost; price: the lowest price to customers. */
const MMI_DUPES_KEEP_RULES = [ 'cost', 'earnings', 'price' ];
/**
 * Brands whose groups open their own way, whatever the default: product_brand term id => a supplier or a keep rule
 * (mmi_dupes_brand_picks()). The stored name predates rules, when a brand could only name a supplier.
 */
const MMI_DUPES_BRAND_PICK_KEY = 'mmi_duplicates_brand_supplier';
const MMI_DUPES_VERDICTS = [ 'one', 'different', 'leave' ];
/** Rulings settled in one request: a page's batch, so a long review can't outrun a request. */
const MMI_DUPES_SETTLE_BATCH = 25;
/** Events kept on a ruling; the audit log keeps every one. */
const MMI_DUPES_HISTORY_MAX = 12;

/* ── The store ─────────────────────────────────────────────────────────────── */

/**
 * The rulings and, for each listing, the rulings that name it, read once a request.
 *
 * @param array|null $set   New rulings to hold (written by mmi_dupes_rulings_flush()).
 * @return array{rulings: array<string,array>, by_id: array<int,string[]>, dirty: bool}
 */
function &mmi_dupes_rulings_state( ?array $set = null ): array {
    static $state = null;
    if ( null === $state ) {
        $stored = MMI_DB::get_setting( MMI_DUPES_RULINGS_KEY, [] );
        $state  = [ 'rulings' => is_array( $stored ) ? $stored : [], 'by_id' => [], 'dirty' => false ];
        $set    = $set ?? $state['rulings'];
        $state['dirty'] = false;
    }
    if ( null !== $set ) {
        if ( $set !== $state['rulings'] ) {
            $state['dirty'] = true;
            if ( ! has_action( 'shutdown', 'mmi_dupes_rulings_flush' ) ) {
                add_action( 'shutdown', 'mmi_dupes_rulings_flush' );
            }
        }
        $state['rulings'] = $set;
        $state['by_id']   = [];
        foreach ( $set as $rid => $r ) {
            foreach ( (array) ( $r['ids'] ?? [] ) as $id ) {
                $state['by_id'][ (int) $id ][] = (string) $rid;
            }
        }
    }
    return $state;
}

/** Every saved ruling, keyed by ruling id, including changes not yet flushed. */
function mmi_dupes_rulings(): array {
    return mmi_dupes_rulings_state()['rulings'];
}

/** Writes changed rulings, once; drops the scans' caches so the queue reads them. */
function mmi_dupes_rulings_flush(): void {
    $state = &mmi_dupes_rulings_state();
    if ( ! $state['dirty'] ) {
        return;
    }
    MMI_DB::set_setting( MMI_DUPES_RULINGS_KEY, $state['rulings'] );
    $state['dirty'] = false;
    delete_transient( 'mmi_canonical_candidates_scan_cache' );
    delete_transient( 'mmi_canonical_existing_groups_scan_cache' );
}

/** A ruling's key: its listing numbers, sorted, joined. */
function mmi_dupes_ruling_id( array $ids ): string {
    $ids = mmi_dupes_ids( $ids );
    sort( $ids );
    return implode( ',', $ids );
}

/** Listing numbers: integers above 0, each once. */
function mmi_dupes_ids( array $ids ): array {
    return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) ) );
}

/* ── Reading ───────────────────────────────────────────────────────────────── */

/** Whether a ruling still holds: a one-product ruling while its kept listing is canonical, a leave-as-is ruling while nothing in it is in stock. */
function mmi_dupes_ruling_holds( array $r ): bool {
    if ( 'one' === $r['verdict'] ) {
        return get_post_meta( (int) $r['kept'], 'canonical', true ) === 'TRUE';
    }
    if ( 'leave' === $r['verdict'] ) {
        foreach ( (array) $r['ids'] as $id ) {
            if ( in_array( (string) get_post_meta( (int) $id, '_stock_status', true ), [ 'instock', 'onbackorder' ], true ) ) { // audit-ok: haystack is two stock words
                return false;
            }
        }
    }
    return true;
}

/**
 * What the rulings say about a group's listings. `covered`: a ruling names every one of them, so the group is
 * settled. Else `reopens`: a ruling names some of them, and the group holds a listing it doesn't. A listing not
 * imported yet (0) is never named, so a group with one is never settled.
 *
 * @param array $ids The group's listing numbers, 0 for one not imported.
 * @return array{covered: ?array, reopens: ?array}
 */
function mmi_dupes_ruling_check( array $ids ): array {
    $ids     = array_values( array_unique( array_map( 'intval', $ids ) ) );
    $state   = mmi_dupes_rulings_state();
    $seen    = [];
    $reopens = null;
    foreach ( $ids as $id ) {
        foreach ( $state['by_id'][ $id ] ?? [] as $rid ) {
            if ( isset( $seen[ $rid ] ) ) {
                continue;
            }
            $seen[ $rid ] = true;
            $r            = $state['rulings'][ $rid ];
            if ( ! mmi_dupes_ruling_holds( $r ) ) {
                continue;
            }
            if ( ! array_diff( $ids, array_map( 'intval', (array) $r['ids'] ) ) ) {
                return [ 'covered' => $r, 'reopens' => null ];
            }
            $reopens = $reopens ?? $r;
        }
    }
    return [ 'covered' => null, 'reopens' => $reopens ];
}

/** A group's `reopens` field, when a ruling names some of its listings. */
function mmi_dupes_reopens_field( array $check ): array {
    return $check['reopens'] ? [ 'reopens' => mmi_dupes_ruling_public( $check['reopens'] ) ] : [];
}

/** The one-product ruling whose kept listing this is, or null. */
function mmi_dupes_ruling_of_link( int $canonical_id ): ?array {
    $state = mmi_dupes_rulings_state();
    foreach ( $state['by_id'][ $canonical_id ] ?? [] as $rid ) {
        $r = $state['rulings'][ $rid ];
        if ( 'one' === $r['verdict'] && (int) $r['kept'] === $canonical_id ) {
            return $r;
        }
    }
    return null;
}

/** A ruling as the queue shows it: names for user ids. */
function mmi_dupes_ruling_public( array $r ): array {
    return [
        'id'      => (string) $r['id'],
        'verdict' => (string) $r['verdict'],
        'ids'     => array_map( 'intval', (array) $r['ids'] ),
        'kept'    => (int) ( $r['kept'] ?? 0 ),
        'hidden'  => array_map( 'intval', (array) ( $r['hidden'] ?? [] ) ),
        'apart'   => array_map( 'intval', (array) ( $r['apart'] ?? [] ) ),
        'at'      => (int) $r['at'],
        'by'      => mmi_dupes_user_name( (int) $r['by'] ),
        'history' => array_map( static fn( $h ) => [ 'at' => (int) $h['at'], 'by' => mmi_dupes_user_name( (int) $h['by'] ), 'what' => (string) $h['what'] ], (array) ( $r['history'] ?? [] ) ),
    ];
}

/** A user's display name, cached per request; '' for user 0 or a deleted user. */
function mmi_dupes_user_name( int $user_id ): string {
    static $names = [];
    if ( ! isset( $names[ $user_id ] ) ) {
        $u                  = $user_id ? get_userdata( $user_id ) : false;
        $names[ $user_id ] = $u ? (string) $u->display_name : '';
    }
    return $names[ $user_id ];
}

/* ── Writing ───────────────────────────────────────────────────────────────── */

/**
 * Records a ruling. It replaces any ruling it supersedes: one with the same listings, one of the same verdict (or any,
 * when the new ruling is a link) whose listings it wholly includes, or (for a link) the one-product ruling of the same
 * kept listing. Their history carries over. A different-products ruling over a link's listings and more never erases
 * the link's ruling: the link still stands.
 *
 * @param string $verdict one, different or leave.
 * @param int[]  $ids     Every listing the ruling names.
 * @param array  $o       kept, hidden, apart, keys (group keys dismissed with it), what (its history line), by, at.
 * @return array The ruling.
 */
function mmi_dupes_record_ruling( string $verdict, array $ids, array $o = [] ): array {
    $ids     = mmi_dupes_ids( $ids );
    $rid     = mmi_dupes_ruling_id( $ids );
    $kept    = (int) ( $o['kept'] ?? 0 );
    $rulings = mmi_dupes_rulings();
    $history = [];
    foreach ( $rulings as $key => $r ) {
        $old        = array_map( 'intval', (array) $r['ids'] );
        $same_link  = 'one' === $verdict && 'one' === $r['verdict'] && $kept && (int) $r['kept'] === $kept;
        $within     = ! array_diff( $old, $ids ) && ( 'one' === $verdict || $r['verdict'] === $verdict );
        $superseded = (string) $key === $rid || $same_link || $within;
        if ( $superseded ) {
            $history = array_merge( $history, (array) ( $r['history'] ?? [] ) );
            unset( $rulings[ $key ] );
        }
    }
    $at        = (int) ( $o['at'] ?? time() );
    $by        = (int) ( $o['by'] ?? get_current_user_id() );
    $history[] = [ 'at' => $at, 'by' => $by, 'what' => (string) ( $o['what'] ?? '' ) ];
    usort( $history, static fn( $a, $b ) => (int) $a['at'] <=> (int) $b['at'] );

    $in      = array_flip( $ids );
    $pick    = static fn( $list ) => array_values( array_filter( mmi_dupes_ids( (array) $list ), static fn( $id ) => isset( $in[ $id ] ) && $id !== $kept ) );
    $ruling  = [
        'id'      => $rid,
        'verdict' => $verdict,
        'ids'     => $ids,
        'kept'    => $kept,
        'hidden'  => $pick( $o['hidden'] ?? [] ),
        'apart'   => $pick( $o['apart'] ?? [] ),
        'keys'    => array_values( array_unique( array_map( 'strval', (array) ( $o['keys'] ?? [] ) ) ) ),
        'at'      => $at,
        'by'      => $by,
        'history' => array_slice( $history, -MMI_DUPES_HISTORY_MAX ),
    ];
    $rulings[ $rid ] = $ruling;
    mmi_dupes_rulings_state( $rulings );
    return $ruling;
}

/**
 * Records the link a canonical listing holds now as a one-product ruling: after a link, a change of the kept
 * listing or a listing removed. Listings an earlier ruling of it called a different product stay so.
 *
 * @param int    $canonical_id The listing customers see.
 * @param string $what         The history line.
 * @param int[]  $apart        Listings of the group that are a different product.
 */
function mmi_dupes_record_link( int $canonical_id, string $what, array $apart = [] ): ?array {
    $hidden = array_values( array_diff( mmi_dupes_ids( mmi_canonical_candidates_parse_associated_ids( get_post_meta( $canonical_id, 'associated_product_ids', true ) ) ), [ $canonical_id ] ) );
    if ( ! $hidden ) {
        return null;
    }
    $state = mmi_dupes_rulings_state();
    foreach ( array_merge( [ $canonical_id ], $hidden ) as $id ) {
        foreach ( $state['by_id'][ $id ] ?? [] as $rid ) {
            $r = $state['rulings'][ $rid ];
            if ( 'one' === $r['verdict'] ) {
                $apart = array_merge( $apart, (array) $r['apart'] );
            }
        }
    }
    $apart = array_values( array_diff( mmi_dupes_ids( $apart ), $hidden, [ $canonical_id ] ) );
    return mmi_dupes_record_ruling( 'one', array_merge( [ $canonical_id ], $hidden, $apart ), [
        'kept' => $canonical_id, 'hidden' => $hidden, 'apart' => $apart, 'what' => $what,
    ] );
}

/** A link undone: its one-product ruling goes (the audit log keeps it), and its listings can be asked about again. */
function mmi_dupes_forget_link( int $canonical_id ): void {
    $r = mmi_dupes_ruling_of_link( $canonical_id );
    if ( $r ) {
        $rulings = mmi_dupes_rulings();
        unset( $rulings[ $r['id'] ] );
        mmi_dupes_rulings_state( $rulings );
    }
}

/* ── Which listing customers see by default ─────────────────────────────────── */

/** The saved rule for which listing customers see by default (one of MMI_DUPES_KEEP_RULES), 'cost' when unset or unknown. */
function mmi_dupes_keep_rule(): string {
    $rule = (string) MMI_DB::get_setting( MMI_DUPES_KEEP_RULE_KEY, 'cost' );
    return in_array( $rule, MMI_DUPES_KEEP_RULES, true ) ? $rule : 'cost';
}

add_action( 'wp_ajax_mmi_dupes_keep_rule', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }
    $rule = sanitize_key( wp_unslash( (string) ( $_POST['rule'] ?? '' ) ) );
    if ( ! in_array( $rule, MMI_DUPES_KEEP_RULES, true ) ) {
        wp_send_json_error( [ 'message' => 'Unknown rule' ] );
    }
    $before = mmi_dupes_keep_rule();
    MMI_DB::set_setting( MMI_DUPES_KEEP_RULE_KEY, $rule );
    mmi_data_pipeline_audit( 'settings.update', [
        'outcome' => 'success',
        'details' => [ 'keys' => [ MMI_DUPES_KEEP_RULE_KEY ], 'from' => $before, 'to' => $rule ],
    ] );
    wp_send_json_success( [ 'rule' => $rule ] );
} );

/**
 * Brands whose groups open their own way, by lowercased brand name (the Workbench's key) => a supplier (its listing
 * wins while on sale) or a keep rule (cost, earnings, price). Kept by term id, so a renamed brand keeps its choice.
 * AIR Music Tech → Plugivery (owner 2026-11-30): its promotional pricing is what the market prices AIR by.
 */
function mmi_dupes_brand_picks(): array {
    $by_term = array_filter( (array) MMI_DB::get_setting( MMI_DUPES_BRAND_PICK_KEY, [] ), 'is_string' );
    if ( ! $by_term ) {
        return [];
    }
    $terms = get_terms( [ 'taxonomy' => 'product_brand', 'include' => array_map( 'intval', array_keys( $by_term ) ), 'hide_empty' => false ] );
    $out   = [];
    foreach ( is_array( $terms ) ? $terms : [] as $term ) {
        $out[ strtolower( trim( html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ] = $by_term[ $term->term_id ];
    }
    return $out;
}

/** Sets (or, with no pick, clears) the supplier or keep rule a brand's groups open with. */
add_action( 'wp_ajax_mmi_dupes_brand_pick', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
        return;
    }
    $brand = sanitize_text_field( wp_unslash( (string) ( $_POST['brand'] ?? '' ) ) );
    $pick  = sanitize_key( wp_unslash( (string) ( $_POST['pick'] ?? '' ) ) );
    if ( '' !== $pick && ! in_array( $pick, MMI_DUPES_KEEP_RULES, true ) && ! isset( mmi_canonical_candidates_feed_configs()[ $pick ] ) ) {
        wp_send_json_error( [ 'message' => 'Unknown supplier or rule' ] );
        return;
    }
    $term = '' !== $brand ? get_term_by( 'name', $brand, 'product_brand' ) : false;
    if ( ! $term ) {
        wp_send_json_error( [ 'message' => "{$brand} isn't a brand on the site yet, so it can't have its own pick." ] );
        return;
    }
    $by_term = (array) MMI_DB::get_setting( MMI_DUPES_BRAND_PICK_KEY, [] );
    $before  = (string) ( $by_term[ $term->term_id ] ?? '' );
    if ( '' === $pick ) {
        unset( $by_term[ $term->term_id ] );
    } else {
        $by_term[ $term->term_id ] = $pick;
    }
    MMI_DB::set_setting( MMI_DUPES_BRAND_PICK_KEY, $by_term );
    mmi_data_pipeline_audit( 'settings.update', [
        'outcome' => 'success',
        'details' => [ 'keys' => [ MMI_DUPES_BRAND_PICK_KEY ], 'brand' => $term->term_id, 'from' => $before, 'to' => $pick ],
    ] );
    wp_send_json_success( [ 'brands' => mmi_dupes_brand_picks() ] );
} );

/* ── Settling ──────────────────────────────────────────────────────────────── */

/**
 * Settles one group: links it (one), or records that its listings are different products or are left as they are.
 *
 * @param array $item ids, verdict, kept, hidden, keys, winners (one: field => listing), merge (one: fold a second
 *                    canonical in), bulk (a list's checkbox, not the open group: refused when the kept listing
 *                    went out of stock since the scan).
 * @return array|string What was settled, or why it wasn't.
 */
function mmi_dupes_settle_one( array $item ) {
    $verdict = in_array( $item['verdict'] ?? '', MMI_DUPES_VERDICTS, true ) ? (string) $item['verdict'] : '';
    $ids     = array_values( array_filter( mmi_dupes_ids( (array) ( $item['ids'] ?? [] ) ), static fn( $id ) => get_post_type( $id ) === 'product' ) );
    if ( ! $verdict || count( $ids ) < 2 ) {
        return 'Fewer than two listings to settle.';
    }
    $in     = array_flip( $ids );
    $kept   = (int) ( $item['kept'] ?? 0 );
    $hidden = array_values( array_filter( mmi_dupes_ids( (array) ( $item['hidden'] ?? [] ) ), static fn( $id ) => isset( $in[ $id ] ) && $id !== $kept ) );
    $keys   = array_slice( array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $item['keys'] ?? [] ) ) ) ) ), 0, 10 );

    if ( 'one' === $verdict ) {
        if ( ! isset( $in[ $kept ] ) ) {
            return 'Pick the listing customers see.';
        }
        if ( ! $hidden ) {
            return 'Pick at least one listing to hide.';
        }
        if ( ! empty( $item['bulk'] ) && get_post_meta( $kept, '_stock_status', true ) !== 'instock' ) {
            return "#{$kept} went out of stock since the scan: open the group to decide.";
        }
        $apart = array_values( array_diff( $ids, $hidden, [ $kept ] ) );
        $done  = mmi_canonical_candidates_approve( $kept, $hidden, is_array( $item['winners'] ?? null ) ? $item['winners'] : [], ! empty( $item['merge'] ), $apart );
        return [ 'key' => (string) ( $keys[0] ?? '' ), 'verdict' => 'one', 'ids' => $ids, 'kept' => $kept, 'message' => $done['message'], 'ruling' => $done['ruling'] ? mmi_dupes_ruling_public( $done['ruling'] ) : null ];
    }

    if ( 'leave' === $verdict ) {
        foreach ( $ids as $id ) {
            if ( get_post_meta( $id, '_stock_status', true ) === 'instock' ) {
                return "#{$id} is on sale now: open the group to decide.";
            }
        }
    }
    $ruling = mmi_dupes_record_ruling( $verdict, $ids, [
        'apart' => $ids,
        'keys'  => $keys,
        'what'  => 'leave' === $verdict ? 'Left as they are: nothing can be sold' : 'Settled as different products',
    ] );
    // Product Paths (mmi-admin) reads dismissed group keys; an older-listing key names no group of its own there.
    $plain = array_values( preg_grep( '/^older-\d+$/', $keys, PREG_GREP_INVERT ) );
    if ( $plain ) {
        $dismissed = (array) MMI_DB::get_setting( 'mmi_canonical_candidates_dismissed', [] );
        MMI_DB::set_setting( 'mmi_canonical_candidates_dismissed', array_values( array_unique( array_merge( $dismissed, $plain ) ) ) );
    }
    mmi_dupes_drop_settled_from_index( $ids );
    do_action( 'mmi_duplicate_groups_changed' );
    return [ 'key' => (string) ( $keys[0] ?? '' ), 'verdict' => $verdict, 'ids' => $ids, 'kept' => 0, 'message' => '', 'ruling' => mmi_dupes_ruling_public( $ruling ) ];
}

/** Takes the groups a ruling over these listings settles out of the review index (the pill's count). */
function mmi_dupes_drop_settled_from_index( array $ids ): void {
    $ruled = array_flip( mmi_dupes_ids( $ids ) );
    mmi_canonical_candidates_drop_from_review_index( static fn( string $key, array $g ) => ! empty( $g['product_ids'] ) && ! array_diff_key( array_flip( array_map( 'intval', $g['product_ids'] ) ), $ruled ) );
}

/** Settle up to 25 groups: the open group's ruling, a list's ticked pairs, a lane left as it is. */
add_action( 'wp_ajax_mmi_dupes_settle', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }
    $items = json_decode( wp_unslash( (string) ( $_POST['items'] ?? '' ) ), true );
    if ( ! is_array( $items ) || ! $items || count( $items ) > MMI_DUPES_SETTLE_BATCH ) {
        wp_send_json_error( [ 'message' => 'Send 1 to ' . MMI_DUPES_SETTLE_BATCH . ' groups to settle.' ] );
    }
    $settled = [];
    $skipped = [];
    foreach ( $items as $item ) {
        $item   = is_array( $item ) ? $item : [];
        $result = mmi_dupes_settle_one( $item );
        if ( is_string( $result ) ) {
            $skipped[] = [ 'ids' => mmi_dupes_ids( (array) ( $item['ids'] ?? [] ) ), 'why' => $result ];
        } else {
            $settled[] = $result;
        }
    }
    mmi_dupes_rulings_flush();
    // One event for every group settled apart or left (a link writes its own canonical.approve).
    $ruled = array_values( array_filter( $settled, static fn( $s ) => 'one' !== $s['verdict'] ) );
    if ( $ruled ) {
        mmi_data_pipeline_audit( 'canonical.rule', [
            'object_type' => 'product',
            'outcome'     => 'success',
            'details'     => [ 'rulings' => array_map( static fn( $s ) => [ 'verdict' => $s['verdict'], 'ids' => $s['ids'] ], $ruled ) ],
        ] );
    }
    wp_send_json_success( [ 'settled' => $settled, 'skipped' => $skipped ] );
} );

/** Reopen a different-products or left-as-is ruling: its groups come back to To decide at the next scan. A link reopens by Unlink. */
add_action( 'wp_ajax_mmi_dupes_reopen', function () {
    check_ajax_referer( CANONICAL_CANDIDATES_NONCE, 'nonce' );
    if ( ! mmi_data_pipeline_user_can() ) {
        wp_send_json_error( [ 'message' => 'Insufficient permissions' ] );
    }
    $rid     = mmi_dupes_ruling_id( explode( ',', sanitize_text_field( wp_unslash( (string) ( $_POST['ruling'] ?? '' ) ) ) ) );
    $rulings = mmi_dupes_rulings();
    $r       = $rulings[ $rid ] ?? null;
    if ( ! $r || 'one' === $r['verdict'] ) {
        wp_send_json_error( [ 'message' => 'No ruling to reopen. A linked group reopens with Unlink group.' ] );
    }
    unset( $rulings[ $rid ] );
    mmi_dupes_rulings_state( $rulings );
    if ( $r['keys'] ) {
        $drop = array_flip( (array) $r['keys'] );
        MMI_DB::set_setting( 'mmi_canonical_candidates_dismissed', array_values( array_filter( (array) MMI_DB::get_setting( 'mmi_canonical_candidates_dismissed', [] ), static fn( $k ) => ! isset( $drop[ $k ] ) ) ) );
    }
    mmi_dupes_rulings_flush();
    do_action( 'mmi_duplicate_groups_changed' );
    mmi_data_pipeline_audit( 'canonical.reopen', [
        'object_type' => 'product',
        'outcome'     => 'success',
        'details'     => [ 'verdict' => $r['verdict'], 'ids' => $r['ids'] ],
    ] );
    wp_send_json_success( [ 'message' => 'Reopened: these listings go back to To decide.' ] );
} );

/* ── The Settled tab's different-products and left-as-is groups ─────────────── */

/**
 * The rulings that aren't links, as groups for the Settled tab (they ride in the linked groups' scan).
 *
 * @param array $feed_index From mmi_canonical_candidates_build_feed_index().
 */
function mmi_dupes_ruled_groups( array $feed_index ): array {
    $groups = [];
    foreach ( mmi_dupes_rulings() as $r ) {
        if ( 'one' === $r['verdict'] || ! mmi_dupes_ruling_holds( $r ) ) {
            continue;
        }
        $ids = array_values( array_filter( array_map( 'intval', (array) $r['ids'] ), static fn( $id ) => get_post_type( $id ) === 'product' ) );
        if ( count( $ids ) < 2 ) {
            continue;
        }
        $members = array_map( static fn( $id ) => mmi_canonical_candidates_build_existing_member( $id, get_post_meta( $id, 'canonical', true ) === 'TRUE', $feed_index ), $ids );
        $price   = mmi_canonical_candidates_price_summary( $members );
        $terms   = wp_get_post_terms( $ids[0], 'product_brand', [ 'fields' => 'names' ] );
        $brand   = ! is_wp_error( $terms ) && $terms ? (string) $terms[0] : '';
        $groups[] = [
            'group_key' => 'ruled-' . str_replace( ',', '-', (string) $r['id'] ),
            'source'    => 'ruled',
            'brand'     => $brand,
            'name'      => get_the_title( $ids[0] ) ?: '(untitled)',
            'members'   => $members,
        ] + $price + [
            'already_linked'      => false,
            'ruling'              => mmi_dupes_ruling_public( $r ),
            'brand_thumbnail_url' => mmi_canonical_candidates_brand_thumbnail_url( $brand ),
            'image_url'           => mmi_canonical_candidates_group_image_url( $ids ),
        ];
    }
    return $groups;
}

/* ── Links made before rulings were kept ────────────────────────────────────── */

/**
 * Once: a link made by hand before rulings were kept gets its ruling from the audit log (who linked it, when). Links
 * the log doesn't know stay "linked before rulings were recorded". Marked done first, so a failure never repeats it.
 */
function mmi_dupes_rulings_backfill(): void {
    if ( MMI_DB::get_setting( MMI_DUPES_BACKFILLED_KEY, false ) || ! class_exists( 'MMI_Pipeline_Catalog_Updater' ) ) {
        return;
    }
    MMI_DB::set_setting( MMI_DUPES_BACKFILLED_KEY, time() );
    global $wpdb;
    $table = $wpdb->prefix . 'mmi_audit_log';
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
        return;
    }
    // Each canonical's latest link event, picked by SQL (one row per object), so no cap decides which events are seen.
    // The LIMIT bounds the answer at more canonicals than the catalog has links; were it ever reached, the newest stay.
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT a.created_at, a.user_id, a.action, a.object_id FROM {$table} a
         JOIN ( SELECT MAX(id) id FROM {$table} WHERE plugin = %s AND action IN ('canonical.approve', 'canonical.link_older', 'canonical.reassign') GROUP BY object_id ) m ON m.id = a.id
         ORDER BY a.id DESC
         LIMIT %d",
        'mmi-data-pipeline',
        20000
    ), ARRAY_A );
    $last = [];
    foreach ( (array) $rows as $row ) {
        $last[ (int) $row['object_id'] ] = $row;
    }
    $labels = [ 'canonical.approve' => 'Settled as one product', 'canonical.link_older' => 'Old listing linked to the listing on sale', 'canonical.reassign' => 'Changed which listing customers see' ];
    foreach ( MMI_Pipeline_Catalog_Updater::duplicate_groups() as $canonical => $ids ) {
        $row = $last[ (int) $canonical ] ?? null;
        if ( ! $row || mmi_dupes_ruling_of_link( (int) $canonical ) ) {
            continue;
        }
        $hidden = array_values( array_diff( mmi_dupes_ids( (array) $ids ), [ (int) $canonical ] ) );
        if ( ! $hidden ) {
            continue;
        }
        mmi_dupes_record_ruling( 'one', array_merge( [ (int) $canonical ], $hidden ), [
            'kept' => (int) $canonical, 'hidden' => $hidden, 'what' => $labels[ $row['action'] ] ?? 'Linked',
            'by'   => (int) $row['user_id'], 'at' => (int) strtotime( $row['created_at'] . ' UTC' ),
        ] );
    }
    mmi_dupes_rulings_flush();
}
