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
 * catalog, so a fetch covers the SKUs the store owner follows plus every
 * product already linked to JDS (_mmi_supplier_sku_jds). Followed SKUs come
 * from JDS's price list, an ordinary uploaded data source: the owner ticks
 * its catalogs (CATALOGS_KEY), and SKUS_KEY holds any extra ones.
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
    const CATALOGS_KEY = 'mmi_pipeline_jds_catalogs';
    const STATE_KEY = 'mmi_pipeline_jds_fetch_state';
    /** The SKU list a run's first step took (job state), so every later step cuts the same list. */
    const RUN_SKUS_KEY = 'mmi_pipeline_jds_fetch_skus';

    /** JDS's price list as { source, read_at, catalogs: { code: [skus] } }, remade whenever the list is read. */
    const LIST_FILE    = 'jds-price-list-index.json';
    const LIST_COLUMNS = ['SKU', 'CATALOG', 'PRICE EACH', 'PRICE BREAK 1'];

    /** The most SKUs to follow: the whole price list (37,000) twice a day is what JDS calls excessive. */
    const MAX_FOLLOWED = 10000;

    // JDS publishes no limits, only that it may cut off "wasteful and excessive" calls.
    // It takes up to 20 s over 100 SKUs it hasn't looked up lately (2026-12-21), and a cron
    // runner may kill a step at 45 s, so a step is one small request that fits twice.
    const SKUS_PER_REQUEST  = 50;
    const REQUESTS_PER_STEP = 1;
    const MIN_GAP_MS        = 1000;
    const TIMEOUT           = 20;
    const ATTEMPTS          = 2;

    /** What JDS writes in every field of a SKU it doesn't sell. */
    const UNAVAILABLE = 'unavailable';

    const NUMBER_FIELDS = ['caseQuantity', 'lessThanCasePrice', 'oneCase', 'fiveCases', 'tenCases', 'twentyCases', 'fortyCases', 'availableQuantity', 'localQuantity', 'weight'];
    const TEXT_FIELDS   = ['name', 'description', 'image', 'thumbnail', 'quickImage'];

    const SKU_PATTERN = '~^[A-Za-z0-9][A-Za-z0-9._/+-]{0,49}$~';

    /* ── Which SKUs ───────────────────────────────────────────────────── */

    /** Hooks the reading of JDS's price list. */
    public static function register_hooks(): void
    {
        add_action('mmi_pipeline_upload_source_read', [__CLASS__, 'index_price_list'], 10, 2);
    }

    /** Keeps an uploaded JDS price list's SKUs by catalog; any other uploaded file is ignored. */
    public static function index_price_list(string $source, array $records): void
    {
        if (array_diff(self::LIST_COLUMNS, array_keys((array) ($records[0] ?? [])))) {
            return;
        }
        $catalogs = [];
        foreach ($records as $record) {
            $sku = trim((string) $record['SKU']);
            if (preg_match(self::SKU_PATTERN, $sku)) {
                $catalogs[trim((string) $record['CATALOG'])][$sku] = $sku;
            }
        }
        ksort($catalogs, SORT_NATURAL);
        MMI_Pipeline_Upload_Source_Fetcher::write_json(self::LIST_FILE, [
            'source'   => $source,
            'read_at'  => current_time('mysql'),
            'catalogs' => array_map('array_values', $catalogs),
        ]);
    }

    /** @return array{source:string, read_at:string, catalogs:array<string,string[]>}|null The price list, or null before one is uploaded. */
    public static function price_list(): ?array
    {
        $path = mmi_shared_lib_json_dir() . self::LIST_FILE;
        $list = file_exists($path) ? json_decode((string) file_get_contents($path), true) : null;
        return is_array($list) && isset($list['catalogs']) ? $list : null;
    }

    /** @return string[] The price list's catalogs the store owner follows, by code. */
    public static function followed_catalogs(): array
    {
        return array_values(array_filter((array) MMI_Settings::get(self::CATALOGS_KEY, []), 'is_string'));
    }

    /** @return string[] Every SKU of these price list catalogs. */
    private static function catalog_skus(array $codes): array
    {
        $list = $codes ? self::price_list() : null;
        return $list ? array_merge([], ...array_values(array_intersect_key($list['catalogs'], array_flip($codes)))) : [];
    }

    /** @return string[] The SKUs the store owner entered one by one. */
    public static function followed_skus(): array
    {
        return array_values(array_filter((array) MMI_Settings::get(self::SKUS_KEY, []), 'is_string'));
    }

    /**
     * Replaces what is followed: the price list catalogs in $codes, and the
     * SKUs in $text (a pasted column, or separated by spaces, commas or
     * semicolons). Case is kept: JDS treats "lpb004" as a SKU it doesn't
     * sell. Nothing is saved when it comes to more than MAX_FOLLOWED.
     *
     * @param string[] $codes
     * @return array{ok:bool, followed:int, rejected:string[]}
     */
    public static function save_followed(string $text, array $codes): array
    {
        $entries  = array_unique(preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $skus     = preg_grep(self::SKU_PATTERN, $entries);
        $rejected = array_diff($entries, $skus);
        $followed = count(array_unique(array_merge(array_values($skus), self::catalog_skus($codes))));
        if ($followed > self::MAX_FOLLOWED) {
            return ['ok' => false, 'followed' => $followed, 'rejected' => []];
        }
        MMI_Settings::set(self::SKUS_KEY, array_values($skus));
        MMI_Settings::set(self::CATALOGS_KEY, array_values($codes));
        return ['ok' => true, 'followed' => $followed, 'rejected' => array_values($rejected)];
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
        $skus = array_values(array_unique(array_merge(self::followed_skus(), self::catalog_skus(self::followed_catalogs()), array_map('trim', $linked))));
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
        if (sscanf($step, 'SKUs %d-%d', $from, $to) !== 2) {
            throw new InvalidArgumentException("Unknown JDS fetch step \"{$step}\".");
        }
        $skus = $from <= 1 ? null : MMI_DB::get_job_state(self::RUN_SKUS_KEY);
        if (!is_array($skus)) {
            $skus = self::skus();
            MMI_DB::set_job_state(self::RUN_SKUS_KEY, $skus, DAY_IN_SECONDS);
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

        $rows       = [];
        $catalog_of = [];
        foreach (self::price_list()['catalogs'] ?? [] as $code => $listed) {
            $catalog_of += array_fill_keys($listed, (string) $code);
        }
        try {
            if (!$skus) {
                throw new RuntimeException('No JDS SKUs to fetch yet. Pick the catalogs to follow in Distributors › JDS › Settings.');
            }
            foreach (array_chunk(array_slice($skus, $from - 1, $to - $from + 1), self::SKUS_PER_REQUEST) as $batch) {
                $answer = $this->request($batch);
                foreach ($batch as $sku) {
                    if (!isset($answer[$sku])) {
                        $state['products_failed']++;
                    } elseif (self::is_sold($answer[$sku])) {
                        $rows[$sku] = self::feed_row($answer[$sku]) + ['catalog' => $catalog_of[$sku] ?? ''];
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
                MMI_DB::delete_job_state(self::RUN_SKUS_KEY); // the run is over: no later run may cut this list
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
     * for field mapping. fetch_range() adds the price list's `catalog`.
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
            \MMI_API_Throttler::throttle(self::THROTTLE_KEY, ['min_gap_ms' => static::MIN_GAP_MS]);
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
