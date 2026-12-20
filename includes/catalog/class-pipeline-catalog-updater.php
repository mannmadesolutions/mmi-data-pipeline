<?php
use MannMade\DataPipeline\Catalog\Supplier_Feeds;
use MannMade\Integrations\Helpers\MMI_Updater_Trait;
if (!defined('ABSPATH'))
    exit;

class MMI_Pipeline_Catalog_Updater
{
    use MMI_Updater_Trait;

    /**
     * Quantity given to a product restored to in stock whose quantity is
     * missing or zero. Catalog Maintenance owns stock STATUS only; quantity
     * belongs to the import profiles (Pricing). It is touched here solely
     * because WooCommerce recalculates a managed-stock product's status from
     * its quantity on every save, so "instock" with qty 0 flips straight back
     * to out of stock. A positive quantity is never overwritten.
     */
    private const RESTOCK_QUANTITY = '9999';

    /**
     * SQL: the product joined as `c` (its `canonical` meta) is a duplicate listing, in any spelling. Feed sync never
     * puts one back in stock; Rule_Efficacy counts by the same rule.
     */
    public const DUPLICATE_SQL = "UPPER( TRIM( COALESCE( c.meta_value, '' ) ) ) IN ( 'FALSE', '0', 'NOT APPLICABLE' )";

    /** @var string */
    protected $json_dir;

    /** Resolves the suite-wide JSON feed directory. */
    public function __construct()
    {
        // Suite-wide JSON feed directory — see mmi_shared_lib_json_dir()
        // for why every reader/writer of these files must resolve the same path.
        $this->json_dir = mmi_shared_lib_json_dir();
    }

    /**
     * Give products being restored to in stock a usable quantity — only
     * where theirs is missing, empty or not positive, and never on a
     * force_outofstock product. Overwriting every restored product's
     * quantity with 9999 fought the Pricing profile's own _stock mapping:
     * each hourly import "corrected" ~5,100 products back, re-saving them
     * all (2026-09-29 → 2026-10-03, ~80k attribute-lookup jobs a day).
     *
     * @param string $in Comma-joined product ids (ints only).
     * @return int Products whose quantity was set.
     */
    protected function ensure_restock_quantity( string $in ): int
    {
        global $wpdb;
        $held     = $this->held_ids_sql();
        $post_ids = $wpdb->get_col( "
            SELECT DISTINCT p.ID
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm_qty
                ON pm_qty.post_id = p.ID AND pm_qty.meta_key = '_stock'
            WHERE p.ID IN ({$in})
              AND p.ID NOT IN ({$held})
              AND ( pm_qty.meta_id IS NULL OR pm_qty.meta_value = '' OR CAST(pm_qty.meta_value AS DECIMAL(20,4)) <= 0 )
              AND NOT EXISTS (
                  SELECT 1 FROM {$wpdb->postmeta} pm_ov
                  WHERE pm_ov.post_id    = p.ID
                    AND pm_ov.meta_key   = '_mmi_stock_override'
                    AND pm_ov.meta_value = 'force_outofstock'
              )
        " ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in and $held join ints
        foreach ( $post_ids as $pid ) {
            update_post_meta( (int) $pid, '_stock', self::RESTOCK_QUANTITY );
        }
        return count( $post_ids );
    }

    /** Memo for held_ids_sql(): one read per run(), or per supplier sync. */
    private ?string $held_ids_sql_cache = null;

    /**
     * Held duplicates (suppressed_duplicate_ids(), the one rule) as a SQL id list,
     * for the restock writes below. Restock eligibility is decided per SKU, but
     * the writes match by SKU value, so a held listing sharing a supplier key with
     * its kept twin was put back on sale with it: Premier Sound Factory #12469-#12473
     * share XChange keys 1232-2…5 with #18607-#18610 and went back in stock, and
     * live on Reverb, every hourly run (2026-12-13).
     */
    protected function held_ids_sql(): string
    {
        if ( $this->held_ids_sql_cache === null ) {
            $ids = array_map( 'intval', array_keys( self::suppressed_duplicate_ids() ) );
            $this->held_ids_sql_cache = $ids ? implode( ',', $ids ) : '0';
        }
        return $this->held_ids_sql_cache;
    }

    /**
     * Clean up duplicate stock status and stock quantity meta entries.
     * This prevents the accumulation of NULL or duplicate entries that can cause issues.
     */
    protected function cleanup_duplicate_stock_meta(): int
    {
        global $wpdb;

        // Remove NULL or empty _stock_status entries where a valid entry exists
        $removed_status = $wpdb->query("
            DELETE pm1 FROM {$wpdb->postmeta} pm1
            INNER JOIN {$wpdb->postmeta} pm2
            WHERE pm1.post_id = pm2.post_id
              AND pm1.meta_key = '_stock_status'
              AND pm2.meta_key = '_stock_status'
              AND pm1.meta_id > pm2.meta_id
              AND (pm1.meta_value = '' OR pm1.meta_value IS NULL)
              AND pm2.meta_value IN ('instock', 'outofstock')
        ");

        // Remove duplicate identical _stock_status entries (keep the oldest)
        $removed_dups = $wpdb->query("
            DELETE pm1 FROM {$wpdb->postmeta} pm1
            INNER JOIN {$wpdb->postmeta} pm2
            WHERE pm1.post_id = pm2.post_id
              AND pm1.meta_key = '_stock_status'
              AND pm2.meta_key = '_stock_status'
              AND pm1.meta_id > pm2.meta_id
              AND pm1.meta_value = pm2.meta_value
        ");

        if ($removed_status > 0 || $removed_dups > 0) {
            $this->log("Cleaned up duplicate stock meta: {$removed_status} NULL entries, {$removed_dups} duplicate entries");
        }

        return (int) $removed_status + (int) $removed_dups;
    }

    /**
     * Copy _stock_status and _stock from postmeta into WooCommerce's wc_product_meta_lookup
     * for these products. The raw SQL / update_post_meta() stock writes in this class skip
     * WC_Product::save(), so the lookup table (which the shop's stock filters, sorting and
     * other plugins' queries read) would keep the old value: "instock" in postmeta but
     * "outofstock" in the lookup. Same SQL as WooCommerce's own
     * wc_update_product_lookup_tables_column(), limited to the given IDs.
     *
     * @param int[] $product_ids Product IDs whose stock meta was just written.
     */
    protected function sync_stock_lookup(array $product_ids): void
    {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $product_ids))));
        if (!$ids || empty($wpdb->wc_product_meta_lookup)) {
            return;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            $wpdb->query("
                UPDATE {$wpdb->wc_product_meta_lookup} lookup_table
                JOIN {$wpdb->postmeta} meta ON lookup_table.product_id = meta.post_id AND meta.meta_key = '_stock_status'
                SET lookup_table.stock_status = meta.meta_value
                WHERE lookup_table.product_id IN ({$in})
                  AND NOT (lookup_table.stock_status <=> meta.meta_value)
            ");
            $wpdb->query("
                UPDATE {$wpdb->wc_product_meta_lookup} lookup_table
                LEFT JOIN {$wpdb->postmeta} meta1 ON lookup_table.product_id = meta1.post_id AND meta1.meta_key = '_manage_stock'
                LEFT JOIN {$wpdb->postmeta} meta2 ON lookup_table.product_id = meta2.post_id AND meta2.meta_key = '_stock'
                SET lookup_table.stock_quantity = meta2.meta_value
                WHERE meta1.meta_value = 'yes' AND lookup_table.product_id IN ({$in})
                  AND NOT (lookup_table.stock_quantity <=> CAST(meta2.meta_value AS DECIMAL(19,4)))
            ");
        }
    }

    /**
     * Set product catalog visibility to exclude from search (shop only).
     * WooCommerce visibility: 'visible' = shop+search, 'catalog' = shop only, 'search' = search only, 'hidden' = neither
     *
     * @param int $product_id Product ID
     */
    protected function set_catalog_visibility_shop_only(int $product_id): void
    {
        // Set catalog visibility to 'catalog' (shop only, exclude from search)
        update_post_meta($product_id, '_visibility', 'catalog');

        // Also set the product visibility taxonomy term for WooCommerce 3.0+.
        // Append, never replace: a replace (append=false) also stripped the
        // 'outofstock' and 'rated-N' terms, un-hiding out-of-stock products
        // until finalize()'s reconcile put them back — or indefinitely when a
        // run died before finalize (found 2026-09-30: 97 canonical=FALSE
        // products missing 'outofstock').
        wp_set_object_terms($product_id, 'exclude-from-search', 'product_visibility', true);

        // 'catalog' = shown in shop; out-of-stock products shouldn't be featured.
        wp_remove_object_terms($product_id, ['exclude-from-catalog', 'featured'], 'product_visibility');
    }

    /**
     * Restore a product to full visibility (shop + search) when it comes back in stock.
     * Counterpart to set_catalog_visibility_shop_only().
     *
     * @param int $product_id Product ID
     */
    protected function set_catalog_visibility_visible(int $product_id): void
    {
        // Restore to 'visible' (shop + search)
        update_post_meta($product_id, '_visibility', 'visible');

        // Remove the exclude-from-search term so JetSearch and WC search can find it
        wp_remove_object_terms($product_id, 'exclude-from-search', 'product_visibility');
    }

    /**
     * Starts a catalog run: the phases, lock and Action Scheduler chain the
     * schedule and Run upkeep now use (MMI_Pipeline_Cron::run_catalog_update()).
     * MMI Admin's Catalog Updater button calls this. It used to run an older
     * copy of the whole update with a feed list of its own (removed 2026-12-20,
     * when Feed sync came to cover every supplier feed).
     */
    public function run(): void
    {
        MMI_Pipeline_Cron::run_catalog_update();
    }

    /**
     * Run the scripts/assign_brands_from_wordpress.php scanner via PHP CLI.
     * This delegates to the existing standalone scanner so we don't duplicate
     * the heuristics. Runs in dry-run by default (no --apply).
     * Now scans WordPress directly instead of JSON feed, processing ALL products
     * regardless of stock_status.
     *
     * @param string $prefix Distribution filter: 'all', 'x' (xchange), or 's' (skuport)
     * @param bool $apply Whether to pass --apply (will attempt write operations)
     * @param int $batchSize Batch size when running --apply
     */
    public function assign_brands_from_sku_prefix(string $prefix = 'all', bool $apply = false, int $batchSize = 50): array
    {
        $script = self::scanner_script('assign_brands_from_wordpress.php');
        if ($script === null) {
            $this->log('Brand scanner (scripts/assign_brands_from_wordpress.php) is not installed on this site; skipping.');
            return ['assigned' => 0, 'skipped' => true];
        }

        // Locate a working PHP CLI binary. PHP_BINARY may point to php-fpm on some hosts,
        // so probe a short list until we find a binary whose SAPI is 'cli'.
        $candidates = [];
        if (defined('PHP_BINARY')) $candidates[] = PHP_BINARY;
        $candidates = array_merge($candidates, ['php', '/usr/bin/php', '/usr/local/bin/php']);

        $php = null;

        // helper: robust shell-arg escaping even when escapeshellarg is disabled
        $shellArg = function(string $s) {
            if (function_exists('escapeshellarg')) return escapeshellarg($s);
            // POSIX-safe single-quote escaping fallback
            return "'" . str_replace("'", "'\"'\"'", $s) . "'";
        };

        foreach ($candidates as $cand) {
            $cand = trim((string)$cand);
            if ($cand === '') continue;
            // try to ask the binary what PHP_SAPI is
            $probeCmd = $cand . ' -r ' . $shellArg('echo PHP_SAPI;');
            $probeOut = null;
            $probeExit = 1;
            @exec($probeCmd . ' 2>&1', $probeOut, $probeExit);
            $probeStr = is_array($probeOut) ? trim(implode("\n", $probeOut)) : trim((string)$probeOut);
            if ($probeExit === 0 && $probeStr === 'cli') {
                $php = $cand;
                break;
            }
        }

        if ($php === null) {
            // fallback to PHP_BINARY or plain 'php' — may still work
            $php = defined('PHP_BINARY') ? PHP_BINARY : 'php';
            $this->log('Warning: could not find explicit php-cli binary via probes; falling back to ' . $php);
        } else {
            $this->log('Using PHP CLI binary: ' . $php);
        }

        // Build command safely using our shellArg helper
        // Note: $prefix is now 'all', 'x', or 's' for distribution filtering
        $cmd = $php . ' ' . $shellArg($script) . ' ' . $shellArg($prefix);
        if ($apply) {
            $cmd .= ' --apply';
        }
        $cmd .= ' --batch-size=' . intval($batchSize);

        // Log and execute
        $this->log("Executing scanner command: {$cmd}");
        $output = [];
        $exit = 0;
        @exec($cmd . ' 2>&1', $output, $exit);
        if (is_array($output)) {
            foreach ($output as $line) {
                $this->log('[assign-scanner] ' . $line);
            }
        }
        if ($exit !== 0) {
            throw new \RuntimeException('Scanner process exited with code ' . intval($exit) . '. See logs for details.');
        }

        // Parse the scanner's own summary line for a real count instead of
        // returning nothing — see scripts/assign_brands_from_wordpress.php:336
        // ("Apply mode: examined N candidates, applied: N ..."). Dry-run mode
        // (line 240-243) has no "applied:" line at all, so it correctly falls
        // through to 0 — this method is only ever called in --apply mode by
        // the catalog phase runner.
        $assigned = 0;
        $outputText = is_array($output) ? implode("\n", $output) : (string) $output;
        if (preg_match('/applied:\s*(\d+)/i', $outputText, $m)) {
            $assigned = (int) $m[1];
        }

        return ['assigned' => $assigned];
    }

    /**
     * Path of a brand/category scanner in the site root's scripts/ folder,
     * or null where it isn't installed. The scanners are mannmade.us's own
     * catalog heuristics and don't ship with this plugin, so on any other
     * site the brand and category phases skip instead of failing every run.
     */
    private static function scanner_script(string $file): ?string
    {
        if (!defined('ABSPATH')) {
            return null;
        }
        $script = rtrim(ABSPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . $file;
        return file_exists($script) ? $script : null;
    }

    /**
     * Takes products off sale: out of stock, quantity 0, out of search, the
     * lookup table and a Reverb resync for the ones that really changed. By
     * product id: a write by SKU value also hit every other listing sharing
     * that key (see held_ids_sql()).
     *
     * @param int[] $ids
     * @return int[] The products that were in stock before.
     */
    public function mark_out_of_stock_public( array $ids ): array
    {
        global $wpdb;
        $newly_out = [];
        foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 1000 ) as $chunk ) { // audit-ok: a few queries per 1,000 products
            $in = implode( ',', $chunk );
            // phpcs:disable WordPress.DB.PreparedSQL -- $in joins ints
            $was_in = array_map( 'intval', $wpdb->get_col( "
                SELECT p.ID FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status'
                WHERE p.ID IN ({$in}) AND COALESCE( s.meta_value, '' ) <> 'outofstock'
                GROUP BY p.ID
            " ) );
            // Search visibility only where it isn't already off: a taxonomy write per unchanged product is what timed out.
            $hidden = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "
                SELECT tr.object_id FROM {$wpdb->term_relationships} tr
                JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
                JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = %s
                WHERE tr.object_id IN ({$in})
            ", 'exclude-from-search' ) ) );
            $wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value = 'outofstock' WHERE meta_key = '_stock_status' AND post_id IN ({$in}) AND meta_value <> 'outofstock'" );
            $wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value = '0' WHERE meta_key = '_stock' AND post_id IN ({$in}) AND meta_value <> '0'" );
            $no_status = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status' WHERE p.ID IN ({$in}) AND s.meta_id IS NULL" );
            $no_qty    = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = '_stock' WHERE p.ID IN ({$in}) AND q.meta_id IS NULL" );
            // phpcs:enable
            foreach ( $no_status as $pid ) {
                update_post_meta( (int) $pid, '_stock_status', 'outofstock' );
            }
            foreach ( $no_qty as $pid ) {
                update_post_meta( (int) $pid, '_stock', '0' );
            }
            foreach ( array_diff( $chunk, $hidden ) as $pid ) {
                $this->set_catalog_visibility_shop_only( (int) $pid );
            }
            $this->sync_stock_lookup( $chunk );
            foreach ( $chunk as $pid ) {
                clean_post_cache( $pid );
            }
            $newly_out = array_merge( $newly_out, $was_in );
        }
        if ( $newly_out ) {
            $this->log( '[stock] Out of stock: ' . count( $newly_out ) . ' product(s): ' . implode( ', ', $newly_out ) );
            // Raw SQL writes never fire woocommerce_product_set_stock_status, which mmi-reverb-integration's change
            // detector listens on: queue the resync so the change reaches Reverb.
            if ( function_exists( 'mmi_reverb_queue_resync' ) ) {
                mmi_reverb_queue_resync( $newly_out );
            }
        }
        return $newly_out;
    }

    /**
     * Wall-clock budget for one canonical pass. Catalog phases run as Action
     * Scheduler actions, and when the claim lands on scripts/wp-cron.php the
     * whole process is killed at 45 s (crontab `timeout -k 3 45`, AGENTS.md
     * Rule 12) — no fatal, no log, the action just sits in-progress until AS
     * marks it failed and the run never finishes. Every run is idempotent, so
     * work left over when the budget runs out is picked up next run.
     */
    private const CANONICAL_TIME_BUDGET = 20.0;

    /**
     * Enforce canonical/stock status rules: every canonical=FALSE product, and
     * every non-canonical product listed in a canonical=TRUE product's
     * associated_product_ids, is out of stock, canonical=FALSE, and shop-only
     * (catalog visibility, excluded from search, not featured).
     *
     * Writes only products not already in that state. Rewriting all of them
     * every run (283 products, each with meta updates plus term replace +
     * recount, plus a Reverb resync lookup) took 34–48 s — so a run whose
     * phase was claimed by the 45 s wp-cron process was killed about 1 time in
     * 3 (2026-09-29/30). All state is read in bulk up front; the steady state
     * does no writes.
     *
     * @param int[]|null $only_ids Limit the writes to these products (the Duplicates
     *                            queue's actions pass the group they just changed).
     * @return array{targets:int,changed:int,deferred:int}
     */
    protected function enforce_canonical_stock_rules( ?array $only_ids = null ): array
    {
        global $wpdb;

        $deadline = microtime( true ) + ( function_exists( 'mmi_time_budget' ) ? mmi_time_budget( (int) self::CANONICAL_TIME_BUDGET ) : self::CANONICAL_TIME_BUDGET );

        $targets = self::suppressed_duplicate_ids();
        if ( $only_ids !== null ) {
            $targets = array_intersect_key( $targets, array_flip( array_map( 'intval', $only_ids ) ) );
        }

        $stats = [ 'targets' => count( $targets ), 'changed' => 0, 'deferred' => 0 ];
        if ( ! $targets ) {
            return $stats;
        }

        // Current state of every target in two bulk reads. Ids with no post row
        // (a deleted associated product) drop out here instead of getting
        // orphan meta written for them.
        $current = [];
        foreach ( array_chunk( array_keys( $targets ), 1000 ) as $chunk ) {
            $in = implode( ',', array_map( 'intval', $chunk ) );
            foreach ( $wpdb->get_results( "
                SELECT p.ID AS id,
                       MAX(CASE WHEN pm.meta_key = 'canonical'     THEN pm.meta_value END) AS canonical,
                       MAX(CASE WHEN pm.meta_key = '_stock_status' THEN pm.meta_value END) AS stock,
                       MAX(CASE WHEN pm.meta_key = '_visibility'   THEN pm.meta_value END) AS visibility
                FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN ('canonical', '_stock_status', '_visibility')
                WHERE p.ID IN ({$in})
                GROUP BY p.ID
            " ) as $r ) {
                $current[ (int) $r->id ] = [ 'canonical' => $r->canonical, 'stock' => $r->stock, 'visibility' => $r->visibility, 'terms' => [] ];
            }
            foreach ( $wpdb->get_results( "
                SELECT tr.object_id, t.slug
                FROM {$wpdb->term_relationships} tr
                JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
                JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
                WHERE tr.object_id IN ({$in})
                  AND t.slug IN ('exclude-from-search', 'exclude-from-catalog', 'featured', 'outofstock')
            " ) as $r ) {
                if ( isset( $current[ (int) $r->object_id ] ) ) {
                    $current[ (int) $r->object_id ]['terms'][ $r->slug ] = true;
                }
            }
        }

        $touched_ids = [];
        $fixes       = [];
        foreach ( $current as $id => $s ) {
            $fix_canonical  = $targets[ $id ] && $s['canonical'] !== 'FALSE';
            // The 'outofstock' term is what "Hide out of stock items" filters on.
            $fix_stock      = $s['stock'] !== 'outofstock' || empty( $s['terms']['outofstock'] );
            $fix_visibility = $s['visibility'] !== 'catalog'
                || empty( $s['terms']['exclude-from-search'] )
                || ! empty( $s['terms']['exclude-from-catalog'] )
                || ! empty( $s['terms']['featured'] );
            if ( ! $fix_canonical && ! $fix_stock && ! $fix_visibility ) {
                continue;
            }
            if ( microtime( true ) > $deadline ) {
                $stats['deferred']++;
                continue;
            }
            $fixes[] = "#{$id} (" . implode( ', ', array_keys( array_filter( [
                'flag'       => $fix_canonical,
                'stock'      => $fix_stock,
                'visibility' => $fix_visibility,
            ] ) ) ) . ')';
            if ( $fix_canonical ) {
                update_post_meta( $id, 'canonical', 'FALSE' );
            }
            if ( $fix_stock ) {
                update_post_meta( $id, '_stock_status', 'outofstock' );
                wp_set_object_terms( $id, 'outofstock', 'product_visibility', true );
                $touched_ids[] = $id;
            }
            if ( $fix_visibility ) {
                $this->set_catalog_visibility_shop_only( $id );
            }
            clean_post_cache( $id ); // Release object-cache entries to free RAM.
            $stats['changed']++;
        }

        $this->sync_stock_lookup( $touched_ids );

        // Steady state corrects nothing, so anything here was undone by another writer.
        if ( $fixes ) {
            $this->log( 'Canonical rules: corrected ' . count( $fixes ) . ' duplicate listing(s): ' . implode( ' ', array_slice( $fixes, 0, 50 ) ) );
        }

        if ( $stats['deferred'] ) {
            $this->log( "Canonical rules: time budget reached — {$stats['deferred']} product(s) left for the next run" );
        }

        // update_post_meta() above never fires woocommerce_product_set_stock_status,
        // which mmi-reverb-integration's change detector listens on — queue an
        // explicit async resync so these stock changes actually reach Reverb.
        if (function_exists('mmi_reverb_queue_resync') && !empty($touched_ids)) {
            mmi_reverb_queue_resync(array_map('intval', $touched_ids));
        }

        return $stats;
    }

    /**
     * Every product that must stay out of stock as a duplicate listing: each
     * canonical=FALSE product, and each product a canonical=TRUE product names
     * in its associated_product_ids. Most of the catalog carries a default
     * canonical=TRUE with no group of its own, so a member with that flag is
     * still a duplicate; it is left alone only when it owns a group itself
     * (two half-linked groups of one product, which the Duplicates queue
     * flags for merging). Skipping every TRUE-flagged member would leave such
     * duplicates on sale beside their canonicals.
     *
     * Two bulk reads — per-post get_post_meta() fills the object cache with
     * every meta row of every product and exhausts the 256 MB memory limit.
     *
     * @return array<int,bool> Product id => whether its canonical flag must be set to FALSE.
     */
    public static function suppressed_duplicate_ids(): array
    {
        global $wpdb;

        $targets = [];
        foreach ( self::duplicate_groups() as $ids ) {
            foreach ( $ids as $aid ) {
                $targets[ $aid ] = true;
            }
        }
        foreach ( $wpdb->get_col( "
            SELECT pm.post_id
            FROM {$wpdb->postmeta} pm
            JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'product'
            WHERE pm.meta_key = 'canonical' AND pm.meta_value = 'FALSE'
        " ) as $pid ) {
            $targets[ (int) $pid ] = $targets[ (int) $pid ] ?? false;
        }

        return $targets;
    }

    /**
     * Every linked group: canonical=TRUE product id => the duplicate listings it
     * names in associated_product_ids. A named product that owns a group itself
     * (two half-linked groups of one product, which the Duplicates queue flags
     * for merging) is left out of the other group.
     *
     * Reads only the non-empty associated_product_ids rows, then their owners'
     * flags by id. Almost every canonical=TRUE product carries an empty row, and
     * joining those to the flags took 1.6-4 s (no composite postmeta index).
     *
     * @return array<int,int[]>
     */
    public static function duplicate_groups(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results( "
            SELECT post_id, meta_value
            FROM {$wpdb->postmeta}
            WHERE meta_key = 'associated_product_ids'
              AND meta_value NOT IN ('', 'a:0:{}')
        " );
        $owners = [];
        foreach ( array_chunk( array_unique( array_map( static fn( $r ) => (int) $r->post_id, $rows ) ), 2000 ) as $chunk ) {
            $in = implode( ',', $chunk );
            foreach ( $wpdb->get_col( "
                SELECT c.post_id
                FROM {$wpdb->postmeta} c
                JOIN {$wpdb->posts} p ON p.ID = c.post_id AND p.post_type = 'product'
                WHERE c.meta_key = 'canonical' AND c.meta_value = 'TRUE'
                  AND c.post_id IN ({$in})
            " ) as $pid ) {
                $owners[ (int) $pid ] = true;
            }
        }

        $group_ids = [];
        foreach ( $rows as $r ) {
            $pid = (int) $r->post_id;
            if ( ! isset( $owners[ $pid ] ) ) {
                continue;
            }
            $ids = array_values( array_unique( array_filter(
                self::parse_associated_product_ids( $r->meta_value ),
                static fn( int $aid ) => $aid > 0 && $aid !== $pid
            ) ) );
            if ( $ids ) {
                $group_ids[ $pid ] = $ids;
            }
        }

        foreach ( $group_ids as $pid => $ids ) {
            $group_ids[ $pid ] = array_values( array_filter( $ids, static fn( int $aid ) => ! isset( $group_ids[ $aid ] ) ) );
        }

        return array_filter( $group_ids );
    }

    /**
     * Parses associated_product_ids in whatever shape it's actually stored as.
     * Two real shapes exist in production data: a flat comma/pipe/whitespace-
     * delimited string (written by CanonicalCandidatesController.php's
     * mmi_approve_duplicate_group), and a PHP-serialized nested-array shape
     * (100% of the ~1,000 pre-existing real rows found on this install at the
     * time of this fix: ['item-0' => ['associated_product_id' => '6451'], ...],
     * origin tool not identified — predates the current AJAX handler). A raw
     * $wpdb->get_results() meta_value column is ALWAYS a string — a prior
     * version of this method's is_array() branch on that value was therefore
     * permanently dead code, and every canonical group in the serialized shape
     * silently suppressed nothing. maybe_unserialize() on a genuine flat string
     * returns it unchanged (not valid serialized PHP), so that shape still
     * falls through to the same preg_split as before. Mirrors the fallback-key
     * chain the canonical step already used for the array
     * shape, generalized to also accept the flat-string shape it doesn't.
     *
     * @param mixed $raw
     * @return int[]
     */
    private static function parse_associated_product_ids( $raw ): array
    {
        if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
            return [];
        }

        $unserialized = maybe_unserialize( $raw );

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

        return array_map( 'intval', preg_split( '/[\,\|\s]+/', trim( $raw ) ) );
    }

    /** Memo for associated_ids() — computed once per instance. */
    private ?array $associated_ids_cache = null;

    /**
     * Products associated with a canonical=TRUE "parent" product, as keys.
     * Feed sync leaves them alone: their stock follows their group
     * (enforce_canonical_stock_rules()), not their own feed. Two bulk
     * queries, no per-product get_post_meta() (object-cache growth on a large
     * catalog); memoized so a run's feed_sync phases compute it once.
     *
     * @return array<int,true>
     */
    protected function associated_ids(): array
    {
        if ( $this->associated_ids_cache !== null ) {
            return $this->associated_ids_cache;
        }
        global $wpdb;
        $rows = $wpdb->get_results( "
            SELECT a.post_id, a.meta_key, a.meta_value
            FROM {$wpdb->postmeta} a
            JOIN {$wpdb->postmeta} c ON c.post_id = a.post_id AND c.meta_key = 'canonical' AND c.meta_value = 'TRUE'
            JOIN {$wpdb->posts} p ON p.ID = a.post_id AND p.post_type = 'product'
            WHERE a.meta_key IN ('canonical_associated_products', 'associated_products', 'associated_product_ids')
        " );
        // First meta key found wins per parent: canonical_associated_products > associated_products > associated_product_ids.
        $priority = [ 'canonical_associated_products' => 0, 'associated_products' => 1, 'associated_product_ids' => 2 ];
        $chosen   = [];
        foreach ( $rows as $row ) {
            $pid = (int) $row->post_id;
            if ( ! isset( $chosen[ $pid ] ) || $priority[ $row->meta_key ] < $priority[ $chosen[ $pid ]['key'] ] ) {
                $chosen[ $pid ] = [ 'key' => $row->meta_key, 'value' => $row->meta_value ];
            }
        }
        $ids = [];
        foreach ( $chosen as $parent => $raw ) {
            foreach ( self::parse_associated_product_ids( $raw['value'] ) as $id ) {
                if ( $id && $id !== $parent ) {
                    $ids[ $id ] = true;
                }
            }
        }
        return $this->associated_ids_cache = $ids;
    }

    /** associated_ids(), for "Gone from its source" (a group member is one Feed sync leaves alone). @return array<int,true> */
    public function associated_ids_public(): array
    {
        return $this->associated_ids();
    }

    /* ── Public API for the phased AJAX catalog updater ─────────────────── */

    /**
     * Public wrapper: cleanup duplicate stock meta entries.
     * Called by CatalogUpdateController for the 'cleanup' phase.
     *
     * @return array{removed: int}
     */
    public function cleanup_duplicate_stock_meta_public(): array
    {
        $removed = $this->cleanup_duplicate_stock_meta();
        return ['removed' => (int) $removed];
    }

    /**
     * Public wrapper: enforce canonical stock rules.
     * Called by CatalogUpdateController for the 'canonical' phase.
     *
     * @param int[]|null $only_ids See enforce_canonical_stock_rules().
     * @return array{targets:int,changed:int,deferred:int}
     */
    public function enforce_canonical_stock_rules_public( ?array $only_ids = null ): array
    {
        return $this->enforce_canonical_stock_rules( $only_ids );
    }

    /**
     * Puts one listing back on sale the way a feed sync's "back" step does: in
     * stock (and the 'outofstock' visibility term gone), a restock quantity when
     * it manages stock and has none, shop + search visibility, the lookup table,
     * and a Reverb resync. The caller decides it should be on sale (the Duplicates
     * queue, when a listing its supplier still sells becomes canonical).
     */
    public function put_on_sale_public( int $product_id ): void
    {
        \MannMade\DataPipeline\Stock_Override_Resolver::force_stock_status( $product_id, 'instock' );
        if ( get_post_meta( $product_id, '_manage_stock', true ) === 'yes' && (float) get_post_meta( $product_id, '_stock', true ) <= 0 ) {
            update_post_meta( $product_id, '_stock', self::RESTOCK_QUANTITY );
        }
        $this->set_catalog_visibility_visible( $product_id );
        $this->sync_stock_lookup( [ $product_id ] );
        clean_post_cache( $product_id );
        if ( function_exists( 'mmi_reverb_queue_resync' ) ) {
            mmi_reverb_queue_resync( [ $product_id ] );
        }
    }

    /**
     * Feed sync for one source (Catalog upkeep runs one per source, each its
     * own short Action Scheduler action). What a feed lists and which products
     * have left every feed that supplied them is Supplier_Feeds' answer, the
     * same one Needs a decision's "Gone from its source" reports from.
     *
     * Out of stock: products this source supplied that no feed lists any more
     * and that are in stock, except bundle members (their group decides), a
     * product with Force In Stock, and the owner's review hold. Back in stock:
     * products this source lists that aren't, except duplicates (canonical
     * FALSE or held) and a product with Force Out of Stock.
     *
     * @return array{gone:int,back:int,held:int,skipped?:bool,reason?:string}
     */
    public function sync_supplier_feed_public( string $source ): array
    {
        global $wpdb;
        // The phase runner reuses one instance across a run's phases; re-read
        // held duplicates per source so a hold changed in between counts.
        $this->held_ids_sql_cache = null;

        $state = Supplier_Feeds::state( $source );
        if ( $state['code'] !== 'ok' ) {
            $this->log( "[{$source}] Feed sync skipped: {$state['reason']}." );
            return [ 'gone' => 0, 'back' => 0, 'held' => 0, 'skipped' => true, 'reason' => $state['reason'] ];
        }
        $skip = $this->associated_ids();

        // 1. Gone from every feed that supplied it.
        $gone   = array_keys( array_filter( Supplier_Feeds::gone(), static fn( $sources ) => isset( $sources[ $source ] ) ) );
        $review = array_flip( Supplier_Feeds::held() );
        $held   = count( array_intersect_key( array_flip( $gone ), $review ) );
        $out    = [];
        foreach ( array_chunk( array_keys( array_diff_key( array_flip( $gone ), $skip, $review ) ), 1000 ) as $chunk ) { // audit-ok: one query per 1,000 products
            $in  = implode( ',', array_map( 'intval', $chunk ) );
            $out = array_merge( $out, $wpdb->get_col( "
                SELECT DISTINCT s.post_id FROM {$wpdb->postmeta} s
                WHERE s.meta_key = '_stock_status' AND s.meta_value = 'instock' AND s.post_id IN ({$in})
                  AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} o WHERE o.post_id = s.post_id AND o.meta_key = '_mmi_stock_override' AND o.meta_value = 'force_instock' )
            " ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in joins ints
        }
        $out_count = count( $this->mark_out_of_stock_public( $out ) );

        // 2. Listed again.
        $back = [];
        $hold = $this->held_ids_sql();
        foreach ( array_chunk( array_keys( array_diff_key( array_flip( Supplier_Feeds::listed_ids( $source ) ), $skip ) ), 1000 ) as $chunk ) { // audit-ok: one query per 1,000 products
            $in   = implode( ',', array_map( 'intval', $chunk ) );
            $back = array_merge( $back, array_map( 'intval', $wpdb->get_col( "
                SELECT p.ID FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status'
                LEFT JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = 'canonical'
                WHERE p.ID IN ({$in}) AND p.ID NOT IN ({$hold})
                  AND COALESCE( s.meta_value, '' ) <> 'instock'
                  AND NOT " . self::DUPLICATE_SQL . "
                  AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} o WHERE o.post_id = p.ID AND o.meta_key = '_mmi_stock_override' AND o.meta_value = 'force_outofstock' )
                GROUP BY p.ID
            " ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in and $hold join ints
        }
        foreach ( array_chunk( $back, 1000 ) as $chunk ) { // audit-ok: a few writes per 1,000 products
            $in = implode( ',', $chunk );
            // phpcs:disable WordPress.DB.PreparedSQL -- $in joins ints
            $wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value = 'instock' WHERE meta_key = '_stock_status' AND post_id IN ({$in}) AND meta_value <> 'instock'" );
            $no_status = $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status' WHERE p.ID IN ({$in}) AND s.meta_id IS NULL" );
            // phpcs:enable
            foreach ( $no_status as $pid ) {
                update_post_meta( (int) $pid, '_stock_status', 'instock' );
            }
            $this->ensure_restock_quantity( $in );
            foreach ( $chunk as $pid ) {
                clean_post_cache( $pid );
            }
        }

        // 3. Search visibility back for listed products in stock and still out of search (not just this run's: one a
        // person put back in stock keeps its hidden term otherwise). Only those, not every listed product: a taxonomy
        // write for every product still in the Xchange feed outlasts PHP's limit.
        $shown = [];
        foreach ( array_chunk( Supplier_Feeds::listed_ids( $source ), 1000 ) as $chunk ) { // audit-ok: one query per 1,000 products
            $in    = implode( ',', array_map( 'intval', $chunk ) );
            $shown = array_merge( $shown, $wpdb->get_col( $wpdb->prepare( "
                SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr
                JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
                JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = %s
                JOIN {$wpdb->postmeta} s ON s.post_id = tr.object_id AND s.meta_key = '_stock_status' AND s.meta_value = 'instock'
                WHERE tr.object_id IN ({$in}) AND tr.object_id NOT IN ({$hold})
            ", 'exclude-from-search' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- $in and $hold join ints
        }
        foreach ( $shown as $pid ) {
            $this->set_catalog_visibility_visible( (int) $pid );
        }
        if ( $back ) {
            $this->sync_stock_lookup( $back );
            if ( function_exists( 'mmi_reverb_queue_resync' ) ) {
                mmi_reverb_queue_resync( $back );
            }
        }
        $this->log( "[{$source}] Feed sync: {$out_count} out of stock, " . count( $back ) . " back in stock, {$held} held for review." . ( $back ? ' Back: ' . implode( ', ', $back ) : '' ) );

        return [ 'gone' => $out_count, 'back' => count( $back ), 'held' => $held ];
    }

    /**
     * WP-CLI audit: validate canonical/associated setup without mutating anything.
     * Usage: wp mmi catalog-audit
     */
    public function audit(): void
    {
        if (!(defined('WP_CLI') && WP_CLI && class_exists('WP_CLI'))) {
            // Fallback logging if someone runs this outside CLI.
            $this->log('Audit is intended for WP-CLI (wp mmi catalog-audit).');
        }

        global $wpdb;

        // 1) Load canonicals
        $canonicalIds = $wpdb->get_col("
            SELECT DISTINCT pm.post_id
            FROM {$wpdb->postmeta} pm
            JOIN {$wpdb->posts} p ON p.ID = pm.post_id
            WHERE pm.meta_key = 'canonical'
              AND pm.meta_value = 'TRUE'
              AND p.post_type = 'product'
        ");

        $totalAssoc = 0;
        $canonWithNoAssoc = [];
        $invalidAssoc = []; // [canonId => [badId, ...]]
        $assocInStock = []; // [assocId => canonId]

        // 2) Inspect each canonical's associations
        foreach ($canonicalIds as $canonId) {
            $canonId = (int) $canonId;

            $assoc = get_post_meta($canonId, 'canonical_associated_products', true);
            if (empty($assoc)) $assoc = get_post_meta($canonId, 'associated_products', true);
            if (empty($assoc)) $assoc = get_post_meta($canonId, 'associated_product_ids', true);

            $validIds = [];
            $badIds = [];

            $extractAndValidate = function($raw) use ($canonId, &$validIds, &$badIds) {
                $pushIfValid = function($id) use ($canonId, &$validIds, &$badIds) {
                    $id = intval($id);
                    if (!$id || $id === $canonId) {
                        if ($id) $badIds[] = $id;
                        return;
                    }
                    $ptype = get_post_type($id);
                    $pstat = get_post_status($id);
                    if ($ptype === 'product' && in_array($pstat, ['publish','private'], true)) {
                        $validIds[] = $id;
                    } else {
                        $badIds[] = $id;
                    }
                };

                if (is_array($raw)) {
                    foreach ($raw as $row) {
                        if (is_array($row)) {
                            $pushIfValid($row['associated_product_id'] ?? $row['product_id'] ?? $row['ID'] ?? $row['id'] ?? 0);
                        } elseif (is_object($row)) {
                            $pushIfValid($row->associated_product_id ?? $row->product_id ?? $row->ID ?? $row->id ?? 0);
                        } else {
                            $pushIfValid($row);
                        }
                    }
                } elseif (is_string($raw) && trim($raw) !== '') {
                    $parts = preg_split('/[,\|\s]+/', $raw);
                    foreach ($parts as $part) {
                        $pushIfValid($part);
                    }
                }
            };

            $extractAndValidate($assoc);

            $validIds = array_values(array_unique(array_map('intval', $validIds)));
            $badIds   = array_values(array_unique(array_map('intval', $badIds)));

            if (empty($validIds)) {
                $canonWithNoAssoc[] = $canonId;
            }

            if (!empty($badIds)) {
                $invalidAssoc[$canonId] = $badIds;
            }

            // Check stock on valid associated products (for awareness)
            foreach ($validIds as $aid) {
                $status = get_post_meta($aid, '_stock_status', true);
                if ($status === 'instock') {
                    $assocInStock[$aid] = $canonId;
                }
            }

            $totalAssoc += count($validIds);
        }

        // 3) Report
        $canonCount = count($canonicalIds);
        $invalidCount = array_reduce($invalidAssoc, fn($c,$arr) => $c + count($arr), 0);
        $instockCount = count($assocInStock);

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            \WP_CLI::log("=== Catalog Audit ===");
            \WP_CLI::log("Canonical products: {$canonCount}");
            \WP_CLI::log("Total associated references: {$totalAssoc}");
            \WP_CLI::log("Canonicals with NO associated IDs: " . count($canonWithNoAssoc));
            \WP_CLI::log("Invalid associated IDs: {$invalidCount}");
            \WP_CLI::log("Associated products currently IN STOCK: {$instockCount}");

            if (!empty($canonWithNoAssoc)) {
                \WP_CLI::log("\n-- Canonicals missing associates --");
                foreach ($canonWithNoAssoc as $cid) {
                    \WP_CLI::log("  #{$cid} " . get_the_title($cid));
                }
            }

            if (!empty($invalidAssoc)) {
                \WP_CLI::log("\n-- Invalid associated IDs --");
                foreach ($invalidAssoc as $cid => $ids) {
                    \WP_CLI::log("  Canonical #{$cid} " . get_the_title($cid) . ': ' . implode(', ', $ids));
                }
            }

            if (!empty($assocInStock)) {
                \WP_CLI::log("\n-- Associated products currently IN STOCK (FYI) --");
                foreach ($assocInStock as $aid => $cid) {
                    \WP_CLI::log("  Assoc #{$aid} (" . get_the_title($aid) . ") for Canonical #{$cid} (" . get_the_title($cid) . ")");
                }
            }

            \WP_CLI::success('Audit complete.');
        } else {
            $this->log("Audit complete. Canonicals={$canonCount}, totalAssoc={$totalAssoc}, noAssoc=" . count($canonWithNoAssoc) . ", invalid={$invalidCount}, assocInStock={$instockCount}");
        }
    }

    /**
     * WP-CLI command wrapper.
     */
    public static function cli_audit($args, $assoc_args): void
    {
        $self = new self();
        $self->audit();
    }

    /**
     * WP-CLI wrapper to invoke the WordPress-based brand assignment scanner.
     * Now scans all WordPress products directly (not JSON feed), processing ALL products
     * regardless of stock_status.
     * 
     * Usage: wp mmi assign-brands --prefix=all [--apply] [--batch-size=200]
     *        wp mmi assign-brands --prefix=x --apply (Xchange only)
     *        wp mmi assign-brands --prefix=s --apply (SkuPort only)
     * 
     * @param string $prefix Distribution: 'all', 'x' (xchange), or 's' (skuport)
     */
    public static function cli_assign_brands($args, $assoc_args): void
    {
        $prefix = isset($assoc_args['prefix']) ? $assoc_args['prefix'] : 'all';
        $apply = isset($assoc_args['apply']) && ($assoc_args['apply'] === '1' || $assoc_args['apply'] === true || $assoc_args['apply'] === 'true');
        $batchSize = isset($assoc_args['batch-size']) ? intval($assoc_args['batch-size']) : (isset($assoc_args['batch']) ? intval($assoc_args['batch']) : 50);

        $self = new self();
        try {
            $self->assign_brands_from_sku_prefix($prefix, $apply, $batchSize);
            if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
                \WP_CLI::success('assign-brands completed. Check logs and scripts/ for CSV artifacts.');
            } else {
                $self->log('assign-brands completed. Check logs and scripts/ for CSV artifacts.');
            }
        } catch (\Exception $e) {
            if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
                \WP_CLI::error('assign-brands failed: ' . $e->getMessage());
            } else {
                $self->log('assign-brands failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Run the scripts/assign_categories_from_wordpress.php scanner via PHP CLI.
     * This delegates to the standalone comprehensive category scanner that analyzes
     * titles, descriptions, and metadata to assign appropriate product categories.
     *
     * @param string $scope 'all' or 'uncategorized' (default: uncategorized)
     * @param bool $apply Whether to pass --apply (will attempt write operations)
     * @param int $batchSize Batch size when running --apply
     */
    public function assign_categories_comprehensive(string $scope = 'uncategorized', bool $apply = false, int $batchSize = 50): array
    {
        $script = self::scanner_script('assign_categories_from_wordpress.php');
        if ($script === null) {
            $this->log('Category scanner (scripts/assign_categories_from_wordpress.php) is not installed on this site; skipping.');
            return ['assigned' => 0, 'skipped' => true];
        }

        // Locate a working PHP CLI binary
        $candidates = [];
        if (defined('PHP_BINARY')) $candidates[] = PHP_BINARY;
        $candidates = array_merge($candidates, ['php', '/usr/bin/php', '/usr/local/bin/php']);

        $php = null;

        $shellArg = function(string $s) {
            if (function_exists('escapeshellarg')) return escapeshellarg($s);
            return "'" . str_replace("'", "'\"'\"'", $s) . "'";
        };

        foreach ($candidates as $cand) {
            $cand = trim((string)$cand);
            if ($cand === '') continue;
            $probeCmd = $cand . ' -r ' . $shellArg('echo PHP_SAPI;');
            $probeOut = null;
            $probeExit = 1;
            @exec($probeCmd . ' 2>&1', $probeOut, $probeExit);
            $probeStr = is_array($probeOut) ? trim(implode("\n", $probeOut)) : trim((string)$probeOut);
            if ($probeExit === 0 && $probeStr === 'cli') {
                $php = $cand;
                break;
            }
        }

        if ($php === null) {
            $php = defined('PHP_BINARY') ? PHP_BINARY : 'php';
            $this->log('Warning: could not find explicit php-cli binary via probes; falling back to ' . $php);
        } else {
            $this->log('Using PHP CLI binary: ' . $php);
        }


        // Build command
        $cmd = $php . ' ' . $shellArg($script) . ' ' . $shellArg($scope);
        if ($apply) {
            $cmd .= ' --apply';
        }
        $cmd .= ' --batch-size=' . intval($batchSize);

        // Log and execute
        $this->log("Executing category scanner command: {$cmd}");
        $output = [];
        $exit = 0;
        @exec($cmd . ' 2>&1', $output, $exit);
        if (is_array($output)) {
            foreach ($output as $line) {
                $this->log('[category-scanner] ' . $line);
            }
        }
        if ($exit !== 0) {
            throw new \RuntimeException('Category scanner process exited with code ' . intval($exit) . '. See logs for details.');
        }

        // Parse the scanner's own summary line for a real count instead of
        // returning nothing — see scripts/assign_categories_from_wordpress.php:269
        // ("Applied:       N"). In dry-run mode this is the number of
        // proposed-but-not-applied assignments, which is still a meaningful
        // count to surface.
        $assigned = 0;
        $outputText = is_array($output) ? implode("\n", $output) : (string) $output;
        if (preg_match('/^Applied:\s*(\d+)/mi', $outputText, $m)) {
            $assigned = (int) $m[1];
        }

        return ['assigned' => $assigned];
    }

    /**
     * WP-CLI wrapper to invoke the WordPress-based comprehensive category assignment scanner.
     * Analyzes titles, descriptions, and metadata to assign categories.
     * 
     * Usage: wp mmi assign-categories --scope=uncategorized [--apply] [--batch-size=200]
     *        wp mmi assign-categories --scope=all --apply (all products)
     * 
     * @param string $scope 'all' or 'uncategorized'
     */
    public static function cli_assign_categories($args, $assoc_args): void
    {
        $scope = isset($assoc_args['scope']) ? $assoc_args['scope'] : 'uncategorized';
        $apply = isset($assoc_args['apply']) && ($assoc_args['apply'] === '1' || $assoc_args['apply'] === true || $assoc_args['apply'] === 'true');
        $batchSize = isset($assoc_args['batch-size']) ? intval($assoc_args['batch-size']) : (isset($assoc_args['batch']) ? intval($assoc_args['batch']) : 50);

        $self = new self();
        try {
            $self->assign_categories_comprehensive($scope, $apply, $batchSize);
            if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
                \WP_CLI::success('assign-categories completed. Check logs and scripts/ for CSV artifacts.');
            } else {
                $self->log('assign-categories completed. Check logs and scripts/ for CSV artifacts.');
            }
        } catch (\Exception $e) {
            if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
                \WP_CLI::error('assign-categories failed: ' . $e->getMessage());
            } else {
                $self->log('assign-categories failed: ' . $e->getMessage());
            }
        }
    }
}
// Register WP-CLI command: wp mmi catalog-audit
if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    \WP_CLI::add_command('mmi catalog-audit', [MMI_Pipeline_Catalog_Updater::class, 'cli_audit']);
    \WP_CLI::add_command('mmi assign-brands', [MMI_Pipeline_Catalog_Updater::class, 'cli_assign_brands']);
    \WP_CLI::add_command('mmi assign-categories', [MMI_Pipeline_Catalog_Updater::class, 'cli_assign_categories']);
}