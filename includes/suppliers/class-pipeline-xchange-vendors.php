<?php

use MannMade\Integrations\HTTP\HTTPClient;
use MannMade\Integrations\Helpers\MMI_Updater_Trait;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class MMI_Pipeline_Xchange_Vendors
{
    use MMI_Updater_Trait;

    /** @var HTTPClient */
    protected $http;

    /** @var array */
    protected $creds;

    /** Sets up the HTTP client and loads the XChange credentials. */
    public function __construct()
    {
        $this->http = new HTTPClient();
        $this->creds = $this->load_xchange_credentials();
    }

    /**
     * Load Xchange credentials, preferring mmi-distributors' XChange facade
     * (MMI_Xchange_API) when it is installed and licensed, so a key rotated
     * through its settings page is reflected here immediately. Falls back
     * to the wp_mmi credential vault for pipeline installs without it.
     *
     * @throws Exception
     * @return array
     */
    protected function load_xchange_credentials(): array
    {
        if (class_exists('MMI_Xchange_API') && MMI_Xchange_API::is_active()) {
            $creds = MMI_Xchange_API::get_credentials();
            if ($creds !== null) {
                return [
                    'token_key' => $creds['token_key'],
                    'api_key' => $creds['api_key'],
                    'api_url' => rtrim($creds['api_url'], '/'),
                ];
            }
        }

        $map = $this->load_credentials('Credentials & API Keys', [
            'xchange-token-key',
            'xchange-api-key',
            'xchange-token-url',
            'xchange-api-url'
        ]);

        return [
            'token_key' => $map['xchange-token-key'],
            'api_key' => $map['xchange-api-key'],
            'token_url' => rtrim($map['xchange-token-url'], '/'),
            'api_url' => rtrim($map['xchange-api-url'], '/'),
        ];
    }

    /**
     * Entry point
     */
    public function run(): void
    {
        try {
            $etok = $this->fetch_timed_token();

            // Fetch and save vendors
            $vendors = $this->fetch_vendors($etok);
            $this->save_json($vendors, 'XchangeVendors.json');

            echo "SUCCESS: Xchange vendors updated\n";

        } catch (Exception $e) {
            $this->log('[XchangeVendors] ' . $e->getMessage());
            echo "ERROR: {$e->getMessage()}\n";
        }
    }

    /**
     * XChange issues no timed tokens: token_key is used directly as the
     * Basic-Auth password, with no HTTP round-trip (and so no request to
     * route through MMI_API_Throttler).
     *
     * @return string
     */
    protected function fetch_timed_token(): string
    {
        return $this->creds['token_key'];
    }

    /**
     * GET the vendor list via HTTPClient
     *
     * @param string $etok
     * @throws Exception
     * @return array
     */
    protected function fetch_vendors(string $etok): array
    {
        $url = $this->creds['api_url'] . '/vendors';

        // HTTPClient will throw on non-2xx or JSON parse errors
        return $this->http->getJson($url, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode("{$this->creds['api_key']}:{$etok}"),
            ],
            'timeout' => 60,
        ]);
    }
}

// If you want a WP‐CLI command too:
if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    \WP_CLI::add_command('mmi fetch-xchange-vendors', function () {
        (new MMI_Pipeline_Xchange_Vendors())->run();
    });
}
