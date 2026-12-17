<?php

use MannMade\Integrations\Helpers\MMI_Updater_Trait;

if (!defined('ABSPATH')) {
    exit;
}

/** Any JDS answer that isn't a product list: a refused key, an outage, an unreadable reply. */
class MMI_JDS_API_Exception extends RuntimeException {}

/**
 * MMI_Pipeline_JDS_Updater
 *
 * JDS Industries product API → jds-products.json. Contract:
 * mmi-admin/docs/api-reference/jds-api.md.
 *
 * JDS has one endpoint: send SKUs, get their details. It can't list its
 * catalog, so a fetch covers the SKUs the store owner follows (SKUS_KEY)
 * plus every product already linked to JDS (_mmi_supplier_sku_jds).
 *
 * A fetch is a chain of short steps (MMI_Pipeline_Cron's stepped fetch):
 * steps() names them, run_step() does one and saves what it got, so a step
 * that fails never loses the ones before it. run() does them all in a row,
 * for WP-CLI.
 */
class MMI_Pipeline_JDS_Updater {
    use MMI_Updater_Trait;

    const API_URL      = 'https://api.jdsapp.com/get-product-details-by-skus';
    const API_KEY      = 'jds-api-key'; // in the Credentials & API Keys vault
    const THROTTLE_KEY = 'jds';
    const LOG_CATEGORY = 'jds';
    const FEED_FILE    = 'jds-products.json';
    const LINK_KEY     = '_mmi_supplier_sku_jds';

    const SKUS_KEY  = 'mmi_pipeline_jds_skus';
    const STATE_KEY = 'mmi_pipeline_jds_fetch_state';

    // JDS publishes no limits, only that it may cut off "wasteful and excessive" calls.
    const SKUS_PER_REQUEST  = 100;
    const REQUESTS_PER_STEP = 5;
    const MIN_GAP_MS        = 1000;
    const TIMEOUT           = 15;
    const ATTEMPTS          = 2;

    /** What JDS writes in every field of a SKU it doesn't sell. */
    const UNAVAILABLE = 'unavailable';

    const NUMBER_FIELDS = ['caseQuantity', 'lessThanCasePrice', 'oneCase', 'fiveCases', 'tenCases', 'twentyCases', 'fortyCases', 'availableQuantity', 'localQuantity', 'weight'];
    const TEXT_FIELDS   = ['name', 'description', 'image', 'thumbnail', 'quickImage'];

    const SKU_PATTERN = '~^[A-Za-z0-9][A-Za-z0-9._/+-]{0,49}$~';

    /* ── Which SKUs ───────────────────────────────────────────────────── */

    /** @return string[] The SKUs the store owner follows, as entered. */
    public static function followed_skus(): array
    {
        return array_values(array_filter((array) MMI_Settings::get(self::SKUS_KEY, []), 'is_string'));
    }

    /**
     * Replaces the followed SKUs with the ones in $text (a pasted column, or
     * separated by spaces, commas or semicolons). Case is kept: JDS treats
     * "lpb004" as a SKU it doesn't sell.
     *
     * @return array{saved:int, rejected:string[]}
     */
    public static function save_followed_skus(string $text): array
    {
        $entries  = array_unique(preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $skus     = preg_grep(self::SKU_PATTERN, $entries);
        $rejected = array_diff_key($entries, $skus);
        MMI_Settings::set(self::SKUS_KEY, array_values($skus));
        return ['saved' => count($skus), 'rejected' => array_values($rejected)];
    }

    /** @return string[] Every SKU a fetch asks for: followed and linked ones, sorted so a run's steps cut the same list. */
    public static function skus(): array
    {
        global $wpdb;
        $linked = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash'
             WHERE pm.meta_key = %s AND pm.meta_value <> ''",
            self::LINK_KEY
        ));
        $skus = array_values(array_unique(array_merge(self::followed_skus(), array_map('trim', $linked))));
        sort($skus, SORT_STRING);
        return $skus;
    }

    /* ── Fetch ────────────────────────────────────────────────────────── */

    /** @return string[] The steps of one fetch, named as the screens show them ("SKUs 1-500"). Always at least one. */
    public static function steps(): array
    {
        $size  = self::SKUS_PER_REQUEST * self::REQUESTS_PER_STEP;
        $total = count(self::skus());
        $steps = [];
        for ($from = 1; $from <= max(1, $total); $from += $size) {
            $steps[] = sprintf('SKUs %d-%d', $from, min($total, $from + $size - 1));
        }
        return $steps;
    }

    /** Every step in a row, for WP-CLI. */
    public function run(): void
    {
        foreach (self::steps() as $step) {
            $this->run_step($step);
        }
        echo "SUCCESS: JDS data updated\n";
    }

    /** Fetches one steps() range, under a lock every way to start a fetch shares (the schedule, Fetch now, WP-CLI). */
    public function run_step(string $step): void
    {
        global $wpdb;
        $lock = 'mmi_jds_fetch_' . md5(DB_NAME . $wpdb->prefix);
        if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            throw new RuntimeException('Another JDS fetch is already running.');
        }
        try {
            $this->fetch_range($step);
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** The work of run_step(): asks for the range and merges it into the feed; what was fetched before a failure is kept. */
    private function fetch_range(string $step): void
    {
        $skus = self::skus();
        if (sscanf($step, 'SKUs %d-%d', $from, $to) !== 2) {
            throw new InvalidArgumentException("Unknown JDS fetch step \"{$step}\".");
        }
        $state = $from <= 1 ? [] : (array) MMI_Settings::get(self::STATE_KEY, []);
        $state = array_merge([
            'run_id'          => gmdate('Ymd-His'),
            'started_at'      => current_time('mysql'),
            'total_products'  => count($skus),
            'products_synced' => 0,
            'products_failed' => 0,
            'not_sold'        => [],
        ], $state, ['status' => 'running', 'completed_at' => null, 'last_error' => null]);

        $rows = [];
        try {
            if (!$skus) {
                throw new RuntimeException('No JDS SKUs to fetch yet. JDS can\'t list its catalog: add the SKUs you sell in Distributors › JDS › Settings.');
            }
            foreach (array_chunk(array_slice($skus, $from - 1, $to - $from + 1), self::SKUS_PER_REQUEST) as $batch) {
                $answer = $this->request($batch);
                foreach ($batch as $sku) {
                    if (!isset($answer[$sku])) {
                        $state['products_failed']++;
                    } elseif (self::is_sold($answer[$sku])) {
                        $rows[$sku] = self::feed_row($answer[$sku]);
                        $state['products_synced']++;
                    } else {
                        $state['not_sold'][] = $sku;
                    }
                }
            }
            $state['status'] = $to >= count($skus) ? 'complete' : 'running';
        } catch (\Throwable $e) {
            $state['status']     = 'failed';
            $state['last_error'] = $e->getMessage();
            MMI_Logger::error("JDS fetch failed at {$step}: " . $e->getMessage(), [], self::LOG_CATEGORY, __CLASS__);
            throw $e;
        } finally {
            if ($state['status'] !== 'running') {
                $state['completed_at'] = current_time('mysql');
            }
            $this->save_rows($rows, $skus, $state['not_sold']);
            MMI_Settings::set(self::STATE_KEY, $state);
        }

        if ($state['status'] === 'complete') {
            MMI_Logger::info(sprintf(
                'JDS fetch done: %d of %d SKUs found, %d JDS doesn\'t sell, %d without an answer',
                $state['products_synced'], $state['total_products'], count($state['not_sold']), $state['products_failed']
            ), [], self::LOG_CATEGORY, __CLASS__);
        }
    }

    /** Merges fetched rows into the feed, dropping SKUs no longer asked for and ones JDS says it doesn't sell. */
    private function save_rows(array $rows, array $skus, array $not_sold): void
    {
        if (!$rows && !$not_sold) {
            return;
        }
        $path = $this->init_json_dir() . self::FEED_FILE;
        $old  = file_exists($path) ? json_decode((string) file_get_contents($path), true) : [];
        $feed = array_replace(array_column(is_array($old) ? $old : [], null, 'sku'), $rows);
        $feed = array_diff_key(array_intersect_key($feed, array_flip($skus)), array_flip($not_sold));
        ksort($feed, SORT_STRING);
        $this->save_json(array_values($feed), self::FEED_FILE);
    }

    /** False for the row of "unavailable"s JDS sends for a SKU it doesn't sell. */
    private static function is_sold(array $row): bool
    {
        return trim((string) ($row['name'] ?? '')) !== '' && $row['name'] !== self::UNAVAILABLE;
    }

    /**
     * One JDS record as a feed row: JDS's own field names, numbers as
     * numbers, plus `cost` (one unit, below a full case) and `stock_status`
     * for field mapping.
     */
    private static function feed_row(array $raw): array
    {
        $row = ['sku' => (string) $raw['sku']];
        foreach (self::TEXT_FIELDS as $field) {
            $text        = trim((string) preg_replace('/\s+/u', ' ', (string) ($raw[$field] ?? '')));
            $row[$field] = $text === self::UNAVAILABLE ? '' : $text;
        }
        foreach (self::NUMBER_FIELDS as $field) {
            $row[$field] = is_numeric($raw[$field] ?? null) ? $raw[$field] + 0 : null;
        }
        $row['cost']         = $row['lessThanCasePrice'];
        $row['stock_status'] = $row['availableQuantity'] === null ? '' : ($row['availableQuantity'] > 0 ? 'instock' : 'outofstock');
        $row['fetched_at']   = current_time('mysql');
        return $row;
    }

    /* ── API ──────────────────────────────────────────────────────────── */

    /**
     * Asks for one SKU, so a wrong key shows without a fetch.
     *
     * @return array{ok:bool, message:string}
     */
    public function check_connection(): array
    {
        try {
            $this->request([self::skus()[0] ?? 'LPB004']); // LPB004: JDS's own documentation example
            return ['ok' => true, 'message' => 'Connected: JDS accepted the API key.'];
        } catch (MMI_JDS_API_Exception $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * One API call, tried again once when JDS is unreachable or busy.
     *
     * @param string[] $skus
     * @return array<string,array> SKU => JDS's record
     * @throws MMI_JDS_API_Exception
     */
    protected function request(array $skus): array
    {
        $error = '';
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            \MMI_API_Throttler::throttle(self::THROTTLE_KEY, ['min_gap_ms' => self::MIN_GAP_MS]);
            $response = $this->post($skus);
            if (is_wp_error($response)) {
                $error = $response->get_error_message();
                \MMI_API_Throttler::penalize(self::THROTTLE_KEY);
                continue;
            }
            $http = (int) wp_remote_retrieve_response_code($response);
            if ($http === 429 || $http >= 500) {
                $error = "HTTP {$http}";
                \MMI_API_Throttler::penalize(self::THROTTLE_KEY, (int) wp_remote_retrieve_header($response, 'retry-after'));
                continue;
            }
            \MMI_API_Throttler::clear_penalty(self::THROTTLE_KEY);
            return self::parse($http, (string) wp_remote_retrieve_body($response));
        }
        throw new MMI_JDS_API_Exception("JDS didn't answer after " . self::ATTEMPTS . " tries: {$error}");
    }

    /**
     * The request itself.
     *
     * @return array|WP_Error
     */
    // audit-ok: only caller request() runs MMI_API_Throttler::throttle(THROTTLE_KEY) right before it
    protected function post(array $skus)
    {
        $token = (string) MMI_Settings::get(self::API_KEY, '');
        if ($token === '') {
            throw new MMI_JDS_API_Exception('No JDS API key is saved. Add it on the JDS data source in MMI Data Pipeline.');
        }
        return wp_remote_post(self::API_URL, [
            'timeout' => self::TIMEOUT,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => wp_json_encode(['token' => $token, 'skus' => array_values($skus)]),
        ]);
    }

    /** A refused key comes back as HTTP 200 with plain text, so the body decides, not the status. */
    private static function parse(int $http, string $body): array
    {
        $records = json_decode($body, true);
        if ($http === 200 && is_array($records) && $records === array_values($records)) {
            return array_column(array_filter($records, static fn($r) => is_array($r) && isset($r['sku'])), null, 'sku');
        }
        if (in_array($http, [401, 403], true) || stripos($body, 'authentication failed') !== false) {
            throw new MMI_JDS_API_Exception('JDS refused the API key. Copy it again from the API page of your jdsindustries.com account.');
        }
        throw new MMI_JDS_API_Exception("JDS sent an answer that isn't a product list (HTTP {$http}).");
    }
}

if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    \WP_CLI::add_command('mmi fetch-jds', function () {
        try {
            (new MMI_Pipeline_JDS_Updater())->run();
            \WP_CLI::success('JDS data fetch completed');
        } catch (\Throwable $e) {
            \WP_CLI::error('JDS fetch failed: ' . $e->getMessage());
        }
    });
}
