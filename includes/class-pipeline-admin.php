<?php
/**
 * Pipeline Admin — menu registration and asset loading
 *
 * Registers a submenu page under the MannMade top-level menu (provided by
 * mmi-hub) and enqueues all CSS/JS required by the import pipeline UI.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Pipeline_Admin {

    /** Hooks the menu, the redirects for old addresses, the stock-override metabox and the primary-key default filter. */
    public static function init(): void {
        add_action( 'admin_menu', [ __CLASS__, 'register_menu' ], 20 );
        add_action( 'admin_init', [ __CLASS__, 'redirect_old_addresses' ] );
        add_action( 'add_meta_boxes',    [ __CLASS__, 'register_stock_override_metabox' ] );
        add_action( 'save_post_product', [ __CLASS__, 'save_stock_override_metabox' ], 10, 1 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_stock_override_metabox_style' ] );
        add_filter( 'mmi_primary_key_source_default', [ __CLASS__, 'known_primary_key_source_default' ], 10, 2 );
    }

    /**
     * Answers MMI_DB::get_primary_key()'s 'mmi_primary_key_source_default'
     * filter for every hard-wired supplier this plugin integrates. Reuses
     * MMI_Pipeline_Field_Mapping_Defaults::DEFAULTS['_sku']['source'] — the
     * single existing source of truth for "which feed field holds this
     * supplier's SKU" — rather than a second, parallel map that could drift
     * out of sync with it. A supplier with no '_sku' DEFAULTS entry (a
     * genuinely custom/uploaded source) falls through to $default unchanged.
     *
     * @param  string $default     The value MMI_DB::get_primary_key() would
     *                             otherwise fall back to.
     * @param  string $supplier_id Supplier ID.
     * @return string
     */
    public static function known_primary_key_source_default( string $default, string $supplier_id ): string {
        return MMI_Pipeline_Field_Mapping_Defaults::DEFAULTS['_sku']['source'][ $supplier_id ] ?? $default;
    }

    /**
     * The stock-override metabox renders on the core WooCommerce product edit
     * screen, not this plugin's own admin page — enqueue_assets() (and the
     * mmi-suite-common dependency chain it pulls in) never runs there, so a
     * shared utility class like .mmi-w-full would silently not apply. A
     * scoped wp_add_inline_style() on a core handle keeps this one rule in
     * real CSS without a new stylesheet file or an inline style="" attribute.
     */
    public static function enqueue_stock_override_metabox_style( string $hook ): void {
        if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen || $screen->post_type !== 'product' ) {
            return;
        }
        wp_add_inline_style( 'common', '#mmi_stock_override{width:100%}' );
    }

    /* ── Menu ─────────────────────────────────────────────────────────────── */

    /** Adds Data Pipeline under the shared 'mmi-dashboard' menu (see mmi-shared/bootstrap.php). */
    public static function register_menu(): void {
        add_submenu_page(
            'mmi-dashboard',
            __( 'Data Pipeline', 'mmi-data-pipeline' ),
            __( 'Data Pipeline', 'mmi-data-pipeline' ),
            mmi_data_pipeline_required_capability( 'manage_options' ),
            'mmi-data-pipeline',
            [ __CLASS__, 'render_page' ]
        );
    }

    /**
     * Addresses of screens that moved, sent on to where they are now. Runs on admin_init: by the time the page
     * callback runs, the admin header has been sent and a redirect can't go out.
     */
    public static function redirect_old_addresses(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation, no state changes
        if ( 'mmi-data-pipeline' !== ( $_GET['page'] ?? '' ) || ! mmi_data_pipeline_user_can() ) {
            return;
        }
        $tab = sanitize_key( wp_unslash( $_GET['pipeline_tab'] ?? '' ) );
        $to  = '';
        if ( isset( $_GET['vip_tab'] ) ) {
            $to = admin_url( 'admin.php?page=mmi-data-pipeline' );
        } elseif ( ( 'taxonomy' === $tab || isset( $_GET['open_taxonomy'] ) ) && function_exists( 'mmi_taxmap_url' ) ) {
            // Taxonomy Mapping: its own tab until 2026-08-30, an Import tab panel (open_taxonomy=1) until 2026-11-25,
            // now the Workbench's Category & brand mapping. ?profile= still preselects new variations' profile.
            $to = mmi_taxmap_url( '', sanitize_text_field( wp_unslash( $_GET['profile'] ?? '' ) ) );
        } elseif ( ( isset( $_GET['open_duplicates'] ) || 'duplicates' === $tab ) && function_exists( 'mmi_canonical_candidates_queue_url' ) ) {
            // Duplicates: its own tab until 2026-09-02, an Import tab section (open_duplicates=1, dupes_status,
            // dupes_brand, detection=collisions) until 2026-11-25, now a pill of the Workbench's Needs a decision.
            // mmi-admin's Product Paths links leave pipeline_tab out.
            $to = mmi_canonical_candidates_queue_url( [
                'chip'  => 'collisions' === ( $_GET['detection'] ?? '' ) ? 'collisions' : sanitize_key( wp_unslash( $_GET['dupes_status'] ?? '' ) ),
                'brand' => sanitize_text_field( wp_unslash( $_GET['dupes_brand'] ?? '' ) ),
            ] );
        } elseif ( isset( $_GET['open_catalog'] ) ) {
            // Catalog Maintenance moved into the Workbench as Standing rules + Catalog upkeep (2026-10-30).
            $to = admin_url( 'admin.php?page=mmi-data-pipeline&pipeline_tab=workbench&wb_sec=standing' );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( '' !== $to ) {
            wp_safe_redirect( $to );
            exit;
        }
    }

    /* ── Page render ──────────────────────────────────────────────────────── */

    /** Renders the Data Pipeline page, or the license/trial panel alone when the plugin is neither licensed nor trialing. */
    public static function render_page(): void {
        // The menu itself is always registered (see mmi-data-pipeline.php's
        // boot), so this can be reached with none of the feature classes
        // loaded — everything main.php's tabs reference lives behind the
        // mmi_is_licensed_or_trialing() gate further down in the main file.
        // Render the license/trial panel alone in that case rather than
        // including a page that assumes those classes exist.
        $licensed_or_trialing = function_exists( 'mmi_is_licensed_or_trialing' )
            && mmi_is_licensed_or_trialing( 'mmi-data-pipeline' );

        if ( ! $licensed_or_trialing ) {
            self::render_unlicensed_page();
            return;
        }

        self::enqueue_assets();
        include MMI_PIPELINE_PATH . 'admin/views/main.php';
    }

    /**
     * Minimal fallback shown once a trial has expired and no license has
     * been activated — deliberately touches nothing from the gated feature
     * set below, only the shared license panel and Restore, which needs no license.
     */
    private static function render_unlicensed_page(): void {
        echo '<div class="wrap mmi-page">';
        echo '<div class="mmi-header"><h1><span class="dashicons dashicons-database-import"></span> ' . esc_html__( 'Data Pipeline', 'mmi-data-pipeline' ) . '</h1>';
        echo '<p class="mmi-header-description">' . esc_html__( 'Unified product data workflow for WooCommerce.', 'mmi-data-pipeline' ) . '</p></div>';
        echo '<div class="wp-header-end"></div>';

        if ( class_exists( 'MMI_License_UI' ) ) {
            MMI_License_UI::render_panel( 'mmi-data-pipeline', 'Data Pipeline' );
        }

        self::enqueue_style( 'mmi-pipeline-settings', 'assets/css/import-settings.css', [ 'mmi-suite-common' ] );
        self::enqueue_restore();
        include MMI_PIPELINE_PATH . 'admin/views/partials/section-site-restore.php';

        echo '</div>';
    }

    /** What a section that follows a job needs (MMI_Step_Job). */
    private static function enqueue_step_job(): void {
        self::enqueue_style( 'mmi-pipeline-step-job', 'assets/css/step-job.css', [ 'mmi-pipeline-settings' ] );
        self::enqueue_script( 'mmi-pipeline-step-job-js', 'assets/js/step-job.js', [] );
    }

    /** Content export (Export tab) or Content import (Import tab): one script, as each tab has one of them. */
    private static function enqueue_content_transfer( string $object, string $action ): void {
        self::enqueue_step_job();
        self::enqueue_script( 'mmi-pipeline-content-transfer-js', 'assets/js/content-transfer.js', [ 'mmi-pipeline-step-job-js' ] );
        wp_localize_script( 'mmi-pipeline-content-transfer-js', $object, MMI_Content_Transfer_Admin::script_data( $action ) );
    }

    /** The Restore section's script. */
    private static function enqueue_restore(): void {
        self::enqueue_step_job();
        self::enqueue_script( 'mmi-pipeline-site-restore-js', 'assets/js/site-restore.js', [ 'mmi-pipeline-step-job-js' ] );
        wp_localize_script( 'mmi-pipeline-site-restore-js', 'mmiSiteRestore', MMI_Site_Restore_Admin::script_data() );
    }

    /* ── Asset loading ────────────────────────────────────────────────────── */

    /**
     * Enqueues the current tab's CSS and JS only. main.php renders one
     * top-level tab per request, so each tab's assets are gated behind the
     * same $_GET['pipeline_tab'] check: the Export tab, for example, doesn't
     * download and parse the Import pipeline core and its feature modules
     * for markup that isn't on the page.
     */
    private static function enqueue_assets(): void {
        $valid_tabs  = [ 'import', 'export', 'workbench', 'taxonomy', 'duplicates' ];
        $current_tab = isset( $_GET['pipeline_tab'] ) ? sanitize_text_field( wp_unslash( $_GET['pipeline_tab'] ) ) : 'import';
        if ( ! in_array( $current_tab, $valid_tabs, true ) ) {
            $current_tab = 'import';
        }
        // 'taxonomy' and 'duplicates' are old tab values that
        // redirect_old_addresses() sends elsewhere on admin_init. One can still
        // reach here when the redirect's target isn't loaded; it gets the
        // Import tab's assets, the tab main.php shows for it.
        if ( 'taxonomy' === $current_tab || 'duplicates' === $current_tab ) {
            $current_tab = 'import';
        }

        /* ── Shared base CSS (design tokens the other tabs' CSS builds on) ── */

        self::enqueue_style( 'mmi-pipeline-settings',
            'assets/css/import-settings.css', [ 'mmi-suite-common' ] );

        /* ── Run Insights + page notices (every tab — main.php renders both) ── */

        // On the Import tab it loads after the pipeline core, so a deep link
        // (?source_preview=) can open the source preview that core owns.
        self::enqueue_script( 'mmi-pipeline-run-insights',
            'assets/js/import-run-insights.js',
            'import' === $current_tab ? [ 'jquery', 'mmi-modal', 'mmi-escape-html', 'mmi-pipeline-core' ] : [ 'jquery', 'mmi-modal', 'mmi-escape-html' ] );
        wp_localize_script( 'mmi-pipeline-run-insights', 'mmiRunInsights', [
            'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'mmi_pipeline_nonce' ),
            'importTabUrl'  => admin_url( 'admin.php?page=mmi-data-pipeline&pipeline_tab=import' ),
            'supplierNames' => array_map(
                static fn( $source ) => (string) ( $source['supplier_name'] ?? '' ),
                self::get_configured_suppliers()
            ),
        ] );

        /* ── Product Workbench tab ─────────────────────────────────────── */

        if ( 'workbench' === $current_tab ) {
            self::enqueue_rule_builder();
            // The media library: a brand created from an issue's fix picks or uploads its logo (2026-11-12).
            wp_enqueue_media();
            self::enqueue_style( 'mmi-pipeline-workbench',
                'assets/css/product-workbench.css', [ 'mmi-pipeline-settings', 'mmi-pipeline-rule-builder' ] );
            // The React app (src/workbench → build/workbench.js); the view
            // shows self::$built_script_problem instead when it can't load.
            if ( self::enqueue_built_script( 'mmi-pipeline-workbench', 'workbench' ) ) {
                wp_localize_script( 'mmi-pipeline-workbench', 'mmiWorkbench', self::workbench_ui_config() );
                foreach ( self::workbench_panels() as $p ) { // a store's own panels bring their scripts and styles
                    if ( $p['script'] !== '' && wp_script_is( $p['script'], 'registered' ) ) {
                        wp_enqueue_script( $p['script'] );
                    }
                    if ( $p['style'] !== '' && wp_style_is( $p['style'], 'registered' ) ) {
                        wp_enqueue_style( $p['style'] );
                    }
                }
            }
        }

        /* ── Import tab ────────────────────────────────────────────────── */

        if ( 'import' === $current_tab ) {
            // No wp_enqueue_media(): the Configure Source modal's "Choose File"
            // (#mmi-upload-choose-btn) uploads through the same private
            // file-input path as Add Source and the wizard, so the ~1 MB media
            // library stack doesn't load with this tab.

            self::enqueue_content_transfer( 'mmiContentImport', MMI_Content_Transfer_Admin::IMPORT );
            self::enqueue_style( 'mmi-pipeline-preview',
                'assets/css/import-preview.css', [ 'mmi-pipeline-settings' ] );

            self::enqueue_style( 'mmi-pipeline-save-indicator',
                'assets/css/import-settings-save-indicator.css', [ 'mmi-pipeline-settings' ] );

            self::enqueue_rule_builder();

            self::enqueue_style( 'mmi-pipeline-pipeline',
                'assets/css/import-pipeline.css', [ 'mmi-pipeline-settings', 'mmi-pipeline-rule-builder' ] );

            self::enqueue_style( 'mmi-pipeline-attributes',
                'assets/css/attribute-mapping.css', [ 'mmi-pipeline-settings' ] );

            self::enqueue_script( 'mmi-pipeline-product-import',
                'assets/js/product-import.js', [ 'jquery', 'mmi-wc-filter-bar' ] );

            self::enqueue_script( 'mmi-pipeline-settings-js',
                'assets/js/import-settings.js', [ 'jquery', 'mmi-pipeline-core', 'mmi-escape-html', 'mmi-pagination', 'mmi-condition-builder' ] );

            self::enqueue_script( 'mmi-pipeline-save-indicator-js',
                'assets/js/import-settings-save-indicator.js',
                [ 'jquery', 'mmi-pipeline-settings-js' ] );

            self::enqueue_script( 'mmi-pipeline-preview-js',
                'assets/js/import-preview.js', [ 'jquery', 'mmi-modal' ] );

            self::enqueue_script( 'mmi-pipeline-pk-quality-js',
                'assets/js/pk-quality-modal.js', [ 'jquery', 'mmi-pipeline-core' ] );

            /* ── Pipeline core ──────────────────────────────────────────── */

            $core_path = MMI_PIPELINE_PATH . 'assets/js/import-pipeline.js';
            if ( file_exists( $core_path ) ) {
                wp_enqueue_script(
                    'mmi-pipeline-core',
                    MMI_PIPELINE_URL . 'assets/js/import-pipeline.js',
                    [ 'jquery', 'jquery-ui-sortable', 'mmi-modal' ],
                    filemtime( $core_path ),
                    true
                );

                // Localize before feature modules are enqueued
                wp_localize_script( 'mmi-pipeline-core', 'mmiImportSettings',
                    self::build_import_settings_data()
                );

                // Feature modules — extend window.MMIDataPipeline
                $modules = [
                    'mmi-pipeline-config'              => 'import-pipeline-config.js',
                    'mmi-pipeline-test'                => 'import-pipeline-test.js',
                    'mmi-pipeline-sources'              => 'import-pipeline-sources.js',
                    'mmi-pipeline-csv'                  => 'import-pipeline-csv.js',
                    'mmi-pipeline-ui'                    => 'import-pipeline-ui.js',
                    'mmi-pipeline-attributes'           => 'import-pipeline-attributes.js',
                ];
                foreach ( $modules as $handle => $file ) {
                    $deps = [ 'jquery', 'mmi-pipeline-core', 'mmi-escape-html' ];
                    self::enqueue_script( $handle, 'assets/js/' . $file, $deps );
                }

                // Attribute & variation mapping panel data
                wp_localize_script( 'mmi-pipeline-attributes', 'mmiAttributeMapping',
                    self::build_attribute_mapping_data()
                );
            } else {
                MMI_Logger::warn( 'import-pipeline.js not found', [ 'path' => $core_path ], 'general', 'MMI_Pipeline_Admin' );
            }

            // Localize preview data (profile + enabled suppliers) after core
            wp_localize_script( 'mmi-pipeline-preview-js', 'mmiProductImportData',
                self::build_preview_data()
            );


        }

        /* ── Export tab ───────────────────────────────────────────────────── */

        if ( 'export' === $current_tab ) {
            self::enqueue_style( 'mmi-pipeline-export',
                'assets/css/export.css', [ 'mmi-pipeline-settings' ] );

            self::enqueue_script( 'mmi-pipeline-export-settings-js',
                'assets/js/export-settings.js', [ 'jquery', 'mmi-modal' ] );

            self::enqueue_script( 'mmi-pipeline-export-preview-js',
                'assets/js/export-preview.js', [ 'jquery', 'mmi-column-customizer' ] );

            wp_localize_script( 'mmi-pipeline-export-settings-js', 'mmiExportSettings',
                self::build_export_settings_data()
            );

            self::enqueue_script( 'mmi-pipeline-site-export-js',
                'assets/js/site-export.js', [] );
            wp_localize_script( 'mmi-pipeline-site-export-js', 'mmiSiteExport', [
                'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
                'nonce'       => wp_create_nonce( 'mmi_pipeline_site_export' ),
                'pollMs'      => 10000,
                'armMs'       => 4000,
            ] );
            self::enqueue_content_transfer( 'mmiContentExport', MMI_Content_Transfer_Admin::EXPORT );
            self::enqueue_restore();
        }
    }

    /**
     * Build the mmiExportSettings JS object for the Export tab.
     *
     * @return array<string, mixed>
     */
    /**
     * Where the duplicates review opens a listing's SKU and "Compare side
     * by side": the Distributors page's All › Catalog (mmi-distributors),
     * with each feed's name for its Distributor filter. Empty when that
     * plugin isn't active or the user can't open it, so no link shows.
     *
     * @return array{url?:string,sources?:array<string,string>}
     */
    private static function distributors_catalog_link(): array {
        if ( ! class_exists( 'MMI_Distributors_Page' ) || ! method_exists( 'MMI_Distributors_Page', 'catalog' ) || ! method_exists( 'MMI_Distributors_Page', 'url' ) ) {
            return [];
        }
        $group = MMI_Distributors_Page::catalog();
        if ( ! $group instanceof MMI_Pipeline_Feed_Catalog_Group || ! $group->user_can() ) {
            return [];
        }
        $sources = [];
        foreach ( $group->members() as $id => $member ) {
            $sources[ $id ] = $member->label();
        }
        return $sources ? [ 'url' => MMI_Distributors_Page::url( 'all', 'catalog' ), 'sources' => $sources ] : [];
    }

    /** Localized data for the Export tab's script: the AJAX URL, a nonce, and the export profile to open (the ?profile= one when it exists, else the first). */
    private static function build_export_settings_data(): array {
        $current_profile = isset( $_GET['profile'] ) ? sanitize_text_field( wp_unslash( $_GET['profile'] ) ) : '';

        if ( class_exists( 'MMI_DB' ) ) {
            $export_profiles = MMI_DB::get_profiles_by_direction( 'export' );
            if ( ! isset( $export_profiles[ $current_profile ] ) ) {
                $current_profile = array_key_first( $export_profiles ) ?? '';
            }
        }

        return [
            'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
            'nonce'           => wp_create_nonce( 'mmi_pipeline_nonce' ),
            'currentProfile'  => $current_profile,
        ];
    }

    /**
     * Annotate saved alias rules with their current term name for initial JS render.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function build_taxmap_alias_rules_data(): array {
        $rules = MMI_DB::get_taxmap_alias_rules();
        foreach ( $rules as &$rule ) {
            $tid = (int) ( $rule['wc_term_id'] ?? 0 );
            // A deleted term: name left empty and the missing id flagged, so the
            // rule panel shows the rule as broken (match_taxmap_alias_rule()
            // already skips it at import).
            $rule['missing_term_id'] = 0;
            if ( $tid > 0 ) {
                $t    = get_term( $tid, $rule['wc_taxonomy'] ?? '' );
                $live = $t && ! is_wp_error( $t );
                $rule['wc_term_name']    = $live ? $t->name : '';
                $rule['missing_term_id'] = $live ? 0 : $tid;
            } elseif ( $tid === -1 ) {
                $rule['wc_term_name'] = '__skip__';
            } else {
                $rule['wc_term_name'] = '';
            }
        }
        unset( $rule );
        return $rules;
    }

    /* ── Localization helpers ─────────────────────────────────────────────── */

    /**
     * Whether WooCommerce is active — the single check every WooCommerce-only
     * feature in this plugin gates on. Import/Export support any data type
     * (Posts, taxonomies, orders, arbitrary CPTs — see MMI_Data_Type_Registry),
     * so this plugin can run on a site without WooCommerce; Catalog
     * Maintenance/Stock Overrides/Custom Rules are WC-product-specific and
     * must degrade gracefully, not fatal on an undefined
     * wc_get_product()/wc_get_products() call, on a site running this plugin
     * purely for a non-Product data type.
     *
     * @return bool
     */
    public static function is_woocommerce_active(): bool {
        return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
    }

    /**
     * Known JSON file option sets per built-in supplier_id — the single
     * canonical source for "which files can this source's field-mapping/
     * primary-key selectors offer to browse." build_import_settings_data()
     * localizes this same array to JS as mmiImportSettings.knownSupplierFiles,
     * so the PHP and JS lists can't drift apart: a feed file listed here
     * (xchange-web-assets.json, say) is offered by both the Field Mapping
     * panel's per-supplier file dropdown and the wizard's primary-key file
     * selector.
     *
     * @return array<string, array<string, string>>
     */
    public static function known_supplier_json_files(): array {
        return [
            'skuport' => [
                'skuport-products.json' => 'Products',
                'skuport-promos.json'   => 'Promotions',
            ],
            'xchange' => [
                'xchange-products.json'   => 'Products',
                'xchange-promotions.json' => 'Promotions',
                'xchange-web-assets.json' => 'Web Assets (Enrichment)',
            ],
            'plugivery' => [
                'plugivery-products.json'   => 'Products',
                'plugivery-promotions.json' => 'Promotions',
            ],
        ];
    }

    /**
     * Files that enrich an already-matched product (merged onto the item by
     * MMI_Pipeline_Field_Resolver::enrich_item_with_web_assets(), keyed by
     * whichever primary-key value the main feed already resolved) rather
     * than being an independent record source with a primary key of their
     * own. Excluded from get_configured_suppliers()'s pk_file_options so the
     * Import wizard's primary-key selector can't offer a file the resolution
     * code has no way to match a primary key against — Field Mapping's own
     * file browser (and every other file_options consumer) is unaffected,
     * since those files still hold real, mappable fields.
     */
    private const ENRICHMENT_ONLY_FILES = [
        'xchange-web-assets.json',
        // Promotions files are the same shape as web-assets — always a
        // side-lookup dictionary keyed by a primary-key value already
        // resolved from the Products feed (MMI_Pipeline_Field_Resolver::
        // load_and_index_promotions()/inject_promotion()), never iterated
        // as an independent record source.
        'xchange-promotions.json',
        'skuport-promos.json',
        'plugivery-promotions.json',
    ];

    /**
     * All currently-configured data sources, keyed by supplier_id — the
     * single source of truth for "what sources exist right now" wherever
     * a fresh, non-stale read is needed (as opposed to build_import_settings_data()
     * below, whose output is baked into the page's HTML once at load time via
     * mmiImportSettings.configuredSuppliers and goes stale the moment a source
     * is added or edited anywhere else without a full page reload).
     *
     * Extracted from tab-pipeline.php's own former inline copy of this exact
     * query so both the page's initial render and any later on-demand refresh
     * (see mmi_pipeline_get_wizard_sources_html in ImportSettingsController.php)
     * compute it identically — see the Wizard Source List Went Stale incident
     * in AGENTS.md for why an on-demand refresh needed to exist at all.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function get_configured_suppliers(): array {
        global $wpdb;
        $ds_table = $wpdb->prefix . 'mmi_data_sources';

        $configured_suppliers = [];
        $known_supplier_json_files = self::known_supplier_json_files();

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$ds_table}'" ) === $ds_table ) {
            $ds_rows = $wpdb->get_results(
                "SELECT supplier_id, supplier_name, source_type, enabled, config_status, configuration
                   FROM {$ds_table} ORDER BY display_order ASC, supplier_name ASC",
                ARRAY_A
            );
            foreach ( $ds_rows as $ds_row ) {
                $sid = $ds_row['supplier_id'];
                $cfg = json_decode( $ds_row['configuration'] ?: '{}', true ) ?: [];
                // Use explicit json_files from config, known defaults, or a convention-based fallback
                if ( ! empty( $cfg['json_files'] ) && is_array( $cfg['json_files'] ) ) {
                    $file_options = $cfg['json_files'];
                } elseif ( isset( $known_supplier_json_files[ $sid ] ) ) {
                    $file_options = $known_supplier_json_files[ $sid ];
                } else {
                    $file_options = [ "{$sid}-products.json" => 'Products' ];
                }
                // Same three-tier resolution as $file_options, minus any
                // enrichment-only file — see ENRICHMENT_ONLY_FILES's own
                // docblock for why those don't belong in a primary-key
                // selector. Never empty in practice: the only supplier with
                // an enrichment-only file today (Xchange) also has 2 real
                // source files.
                $pk_file_options = array_diff_key( $file_options, array_flip( self::ENRICHMENT_ONLY_FILES ) );
                $configured_suppliers[ $sid ] = [
                    'supplier_id'   => $sid,
                    'supplier_name' => $ds_row['supplier_name'],
                    // A source is "enabled" the moment it's validated — no
                    // separate manual step (see AGENTS.md's "Enabled Toggle
                    // Eliminated" entry). The raw `enabled` column is vestigial.
                    'enabled'       => $ds_row['config_status'] === 'validated',
                    'config_status' => $ds_row['config_status'],
                    'source_type'   => $ds_row['source_type'],
                    'file_options'  => $file_options,
                    'pk_file_options' => $pk_file_options,
                    // Per-source Taxonomy Mapping toggle (2026-08-31) — unlike
                    // the removed import-wide "Enabled" toggle above, this is a
                    // narrow, well-defined gate (does this source's alias table
                    // get consulted at all), not a second invisible switch on
                    // top of validation that can silently zero out an entire
                    // import. Defaults true (existing behavior, unaffected)
                    // for any source that predates this key.
                    'taxonomy_mapping_enabled' => ! array_key_exists( 'taxonomy_mapping_enabled', $cfg ) || (bool) $cfg['taxonomy_mapping_enabled'],
                    // Which raw feed fields hold this source's brand/category
                    // (2026-10-07) — the one declaration Field Mapping's
                    // "Enable for X" toggles, Taxonomy Mapping's source list
                    // and the Data Sources table all read. See
                    // resolve_source_taxonomy_fields().
                    'taxonomy_fields' => self::resolve_source_taxonomy_fields( $sid, $cfg ),
                ];
            }
        }

        return $configured_suppliers;
    }

    /**
     * A data source's declared taxonomy fields: which raw feed field feeds
     * which WooCommerce taxonomy (brand, category, ...). Read from the row's
     * own `configuration.taxonomy_fields` when it has ever been saved —
     * including an explicitly emptied list, which means "this source has no
     * taxonomy field" and must not fall through; otherwise the fields its feed
     * names (MMI_Pipeline_Supplier_Feeds), and nothing for a source that has
     * declared none yet.
     *
     * @param string $sid Supplier id.
     * @param array  $cfg Decoded configuration column.
     * @return array<int, array{source_field:string, wc_taxonomy:string}>
     */
    public static function resolve_source_taxonomy_fields( string $sid, array $cfg ): array {
        if ( array_key_exists( 'taxonomy_fields', $cfg ) && is_array( $cfg['taxonomy_fields'] ) ) {
            return MMI_Pipeline_Field_Mapping_Defaults::normalize_taxonomy_fields( $cfg['taxonomy_fields'] );
        }
        return MMI_Pipeline_Field_Mapping_Defaults::normalize_taxonomy_fields( MMI_Pipeline_Supplier_Feeds::get( $sid )['taxonomy_fields'] ?? [] );
    }

    /**
     * Build the mmiImportSettings JS object.
     *
     * @return array<string, mixed>
     */
    private static function build_import_settings_data(): array {
        global $wpdb;

        // Configured suppliers from data sources table
        $configured_suppliers = [];
        $ds_table = $wpdb->prefix . 'mmi_data_sources';
        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$ds_table}'" ) === $ds_table ) {
            $known_json = self::known_supplier_json_files();
            $rows = $wpdb->get_results(
                "SELECT supplier_id, supplier_name, source_type, enabled, config_status, configuration
                 FROM {$ds_table} ORDER BY display_order ASC, supplier_name ASC",
                ARRAY_A
            );
            foreach ( $rows as $row ) {
                $sid  = $row['supplier_id'];
                $cfg  = json_decode( $row['configuration'] ?: '{}', true ) ?: [];
                $file_options = ! empty( $cfg['json_files'] ) && is_array( $cfg['json_files'] )
                    ? $cfg['json_files']
                    : ( $known_json[ $sid ] ?? [ "{$sid}-products.json" => 'Products' ] );
                $configured_suppliers[] = [
                    'supplier_id'   => $sid,
                    'supplier_name' => $row['supplier_name'],
                    // A source is "enabled" the moment it's validated — no
                    // separate manual step (see AGENTS.md's "Enabled Toggle
                    // Eliminated" entry). The raw `enabled` column is vestigial.
                    'enabled'       => $row['config_status'] === 'validated',
                    'config_status' => $row['config_status'],
                    'source_type'   => $row['source_type'],
                    'fileOptions'   => $file_options,
                    'taxonomyFields' => self::resolve_source_taxonomy_fields( $sid, $cfg ),
                ];
            }
        }

        // Distinct product-scoped meta keys, for the "Custom Post Meta" identifier
        // field's suggestion datalist. wp_postmeta has no full (non-prefix) index
        // on meta_key, so a bare "SELECT DISTINCT meta_key" here would be a full
        // table scan on a table that runs into the millions of rows on this site
        // (confirmed via EXPLAIN — forbidden by this project's Server Load rules).
        // Joining through wp_posts.post_type first keeps it index-driven; caching
        // behind an hour-long transient means the join itself only actually runs
        // once an hour regardless of how many times this page loads.
        $meta_keys_cache_key = 'mmi_pipeline_product_meta_keys';
        $product_meta_keys   = get_transient( $meta_keys_cache_key );
        if ( $product_meta_keys === false ) {
            $query_start = microtime( true );
            $product_meta_keys = $wpdb->get_col(
                "SELECT DISTINCT pm.meta_key
                   FROM {$wpdb->postmeta} pm
                   INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE p.post_type = 'product'
                  ORDER BY pm.meta_key
                  LIMIT 300"
            );
            set_transient( $meta_keys_cache_key, $product_meta_keys, HOUR_IN_SECONDS );
            if ( class_exists( 'MMI_Logger' ) ) {
                MMI_Logger::info(
                    'Rebuilt product meta-key suggestion cache',
                    [ 'seconds' => round( microtime( true ) - $query_start, 3 ), 'keys_found' => count( $product_meta_keys ) ],
                    'database',
                    'MMI_Pipeline_Admin'
                );
            }
        }

        // Custom product taxonomies (exclude WC built-ins)
        $built_in = [ 'product_cat', 'product_tag', 'product_type', 'product_visibility', 'product_shipping_class' ];
        $taxes    = get_object_taxonomies( 'product', 'objects' );
        $product_taxonomies = [];
        foreach ( $taxes as $tax ) {
            // audit-ok: haystack is the 5 fixed WC built-in taxonomy names
            if ( in_array( $tax->name, $built_in, true ) ) {
                continue;
            }
            $product_taxonomies[] = [ 'slug' => $tax->name, 'label' => $tax->label ];
        }

        // Initial profile meta for the edit-profile modal. Scoped to
        // direction='import' so an export-created profile can never become
        // "current" here via the array_key_first() fallback below.
        $profile_id = isset( $_GET['profile'] ) ? sanitize_text_field( $_GET['profile'] ) : 'default';
        if ( class_exists( 'MMI_DB' ) ) {
            $profiles = MMI_DB::get_profiles_by_direction( 'import' );
            if ( ! isset( $profiles[ $profile_id ] ) ) {
                $profile_id = array_key_first( $profiles ) ?? 'default';
            }
            $meta = $profiles[ $profile_id ] ?? [];
        } else {
            $meta = [];
        }

        return [
            'ajaxurl'             => admin_url( 'admin-ajax.php' ),
            'nonce'               => wp_create_nonce( 'mmi_pipeline_import_settings' ),
            'importNonce'         => wp_create_nonce( 'mmi_pipeline_nonce' ),
            // The sizes handle_get_field_change_products() accepts, so the pager offers only those.
            'fieldChangePageSizes' => class_exists( '\MannMade\DataPipeline\AJAX\ProductImportController' )
                ? \MannMade\DataPipeline\AJAX\ProductImportController::FIELD_CHANGE_PAGE_SIZES
                : [],
            'badgeMap'          => [
                'validated'    => [ 'class' => 'info',    'label' => 'Ready' ],
                'configured'   => [ 'class' => 'warning', 'label' => 'Needs Test' ],
                'error'        => [ 'class' => 'error',   'label' => 'Error' ],
                'unconfigured' => [ 'class' => '',        'label' => 'Needs Setup' ],
                'enabled'      => [ 'class' => 'success', 'label' => 'Active' ],
            ],
            'configuredSuppliers' => $configured_suppliers,
            // mmi_discover_taxonomy_candidates (TaxonomyMappingController.php)
            // checks Taxonomy Mapping's own nonce; the Configure modal's
            // Taxonomies tab calls it from import-pipeline-config.js.
            'taxmapNonce'         => wp_create_nonce( 'mmi_pipeline_taxonomy_mapping' ),
            // Category & brand mapping's address (the Workbench); the scripts add wb_source for one source.
            // TaxonomyMappingController.php defines it: it loads with the other controllers, before any page renders.
            'taxmapUrl'           => mmi_taxmap_url(),
            // The same canonical per-supplier file-option map known_supplier_json_files()
            // provides server-side, localized so import-pipeline-sources.js's
            // client-side "add a source without reloading" row-injection path
            // reads live data instead of maintaining its own hand-copied object.
            'knownSupplierFiles'  => self::known_supplier_json_files(),
            'productTaxonomies'   => $product_taxonomies,
            'productMetaKeys'     => $product_meta_keys,
            'profileNames'        => class_exists( 'MMI_DB' ) ? array_map( fn( $p ) => $p['name'], MMI_DB::get_profiles_by_direction( 'import' ) ) : [],
            // Saved + builtin Field Mapping presets — reusable, explicitly-applied
            // starting points a user can save from one profile and apply to
            // another, rather than profiles implicitly sharing mapping state.
            // Merges user-saved presets with whatever sibling plugins ship via
            // the 'mmi_pipeline_builtin_field_mapping_presets' filter — see
            // mmi_get_all_field_mapping_presets() in ImportSettingsController.php,
            // the single read path every consumer of this data uses.
            'fieldMappingPresets' => function_exists( 'mmi_get_all_field_mapping_presets' ) ? array_map(
                static fn( $p ) => [
                    'id'        => $p['id'] ?? '',
                    'name'      => $p['name'] ?? '',
                    'data_type' => $p['data_type'] ?? 'product',
                    'sources'   => $p['sources'] ?? [],
                    'builtin'   => ! empty( $p['builtin'] ),
                ],
                mmi_get_all_field_mapping_presets()
            ) : [],
            'initialProfileMeta'  => [
                'profile_id'         => $profile_id,
                'name'               => $meta['name']               ?? $profile_id,
                'import_mode'        => $meta['import_mode']        ?? 'update-only',
                'mode_settings'      => $meta['mode_settings']      ?? [],
                'product_scope'      => $meta['product_scope']      ?? 'all_products',
                'product_identifier' => $meta['product_identifier'] ?? null,
                'sources'            => $meta['sources']            ?? [],
                // Mirrors mmi_load_import_profile's own profile_meta shape —
                // see that handler's comment (ImportSettingsController.php)
                // for why the wizard needs this (Milestone 3, Attributes
                // step skip for non-Product profiles).
                'data_type'          => $meta['data_type']           ?? 'product',
            ],
        ];
    }

    /**
     * Build the mmiProductImportData JS object.
     *
     * @return array<string, mixed>
     */
    private static function build_preview_data(): array {
        global $wpdb;

        $profile_id = isset( $_GET['profile'] ) ? sanitize_text_field( $_GET['profile'] ) : 'default';
        if ( class_exists( 'MMI_DB' ) ) {
            $profiles = MMI_DB::get_profiles_by_direction( 'import' );
            if ( ! isset( $profiles[ $profile_id ] ) ) {
                $profile_id = array_key_first( $profiles ) ?? 'default';
            }
        }

        // Prefer authoritative data sources table over settings. A source
        // counts the moment it's validated — there is no separate manual
        // "enabled" step (see AGENTS.md's "Enabled Toggle Eliminated" entry).
        $ds_table = $wpdb->prefix . 'mmi_data_sources';
        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$ds_table}'" ) === $ds_table ) {
            $enabled = $wpdb->get_col(
                "SELECT supplier_id FROM {$ds_table} WHERE config_status = 'validated' ORDER BY display_order ASC"
            ) ?: [];
        } else {
            $enabled = class_exists( 'MMI_DB' ) ? MMI_DB::get_setting( 'mmi_pipeline_enabled_suppliers', [] ) : [];
            if ( is_string( $enabled ) ) {
                $enabled = maybe_unserialize( $enabled );
            }
            if ( ! is_array( $enabled ) ) {
                $enabled = [];
            }
        }

        // Human labels for every show_ui product taxonomy, keyed by taxonomy
        // name — the Review filter bar builds its "Categories" checkboxes
        // dynamically client-side (see updateFilterBarAvailability() in
        // import-preview.js) from whichever taxonomies actually have terms
        // assigned on the products in the current preview, rather than
        // statically rendering every taxonomy the site has regardless of
        // relevance; it needs a real label to head each group with, since a
        // raw taxonomy slug like "pa_product-line" isn't presentable on its
        // own. Sent once here instead of per preview request since the set
        // of registered taxonomies doesn't change within a page load.
        $taxonomy_labels = [];
        foreach ( get_object_taxonomies( 'product', 'objects' ) as $tax ) {
            if ( $tax->show_ui ) {
                $taxonomy_labels[ $tax->name ] = $tax->label ?: $tax->name;
            }
        }

        return [
            'ajaxurl'          => admin_url( 'admin-ajax.php' ),
            'nonce'            => wp_create_nonce( 'mmi_product_importer_nonce' ),
            'currentProfile'   => $profile_id,
            'enabledSuppliers' => array_values( $enabled ),
            'taxonomyLabels'   => $taxonomy_labels,
        ];
    }

    /**
     * Build the mmiAttributeMapping JS object for the attribute/variation panel.
     *
     * @return array<string, mixed>
     */
    private static function build_attribute_mapping_data(): array {
        global $wpdb;

        $profile_id = isset( $_GET['profile'] ) ? sanitize_text_field( $_GET['profile'] ) : 'default';

        // Registered WooCommerce global attribute taxonomies
        $wc_attributes = [];
        if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
            foreach ( wc_get_attribute_taxonomies() as $tax ) {
                $wc_attributes[] = [
                    'slug'  => wc_attribute_taxonomy_name( $tax->attribute_name ),
                    'name'  => $tax->attribute_name,
                    'label' => $tax->attribute_label,
                ];
            }
        }

        // Configured suppliers (for "Discover from Sample Data" dropdown)
        $suppliers = [];
        $ds_table  = $wpdb->prefix . 'mmi_data_sources';
        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$ds_table}'" ) === $ds_table ) {
            $ds_rows = $wpdb->get_results(
                "SELECT supplier_id, supplier_name, configuration FROM {$ds_table} ORDER BY display_order ASC",
                ARRAY_A
            );
            foreach ( $ds_rows as $row ) {
                $sid = $row['supplier_id'];
                $cfg = json_decode( $row['configuration'] ?: '{}', true ) ?: [];
                $file_key = '';
                if ( ! empty( $cfg['json_files'] ) && is_array( $cfg['json_files'] ) ) {
                    $file_key = array_key_first( $cfg['json_files'] );
                } else {
                    $file_key = "{$sid}-products.json";
                }
                $suppliers[] = [
                    'id'      => $sid,
                    'name'    => $row['supplier_name'],
                    'fileKey' => $file_key,
                ];
            }
        }

        return [
            'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
            'nonce'        => wp_create_nonce( 'mmi_pipeline_import_settings' ),
            'profile'      => $profile_id,
            'wcAttributes' => $wc_attributes,
            'suppliers'    => $suppliers,
        ];
    }

    /* ── Stock Override Metabox ───────────────────────────────────────────── */

    /**
     * Register the MMI Stock Control metabox on the WooCommerce product edit screen.
     */
    public static function register_stock_override_metabox(): void {
        add_meta_box(
            'mmi_stock_override',
            'MMI Stock Control',
            [ __CLASS__, 'render_stock_override_metabox' ],
            'product',
            'side',
            'default'
        );
    }

    /**
     * Render the metabox content.
     *
     * @param WP_Post $post
     */
    public static function render_stock_override_metabox( \WP_Post $post ): void {
        $current = get_post_meta( $post->ID, '_mmi_stock_override', true );
        wp_nonce_field( 'mmi_stock_override_save_' . $post->ID, 'mmi_stock_override_nonce' );
        ?>
        <p class="mmi-metabox-description">
            Override the stock status set by imports. Takes priority over all bulk rules.
        </p>
        <label for="mmi_stock_override" class="screen-reader-text">MMI Stock Override</label>
        <select id="mmi_stock_override"
                name="mmi_stock_override">
            <option value=""              <?php selected( $current, '' ); ?>>
                Follow import data
            </option>
            <option value="force_instock" <?php selected( $current, 'force_instock' ); ?>>
                &#x2705; Force In Stock
            </option>
            <option value="force_outofstock" <?php selected( $current, 'force_outofstock' ); ?>>
                &#x1F6AB; Force Out of Stock
            </option>
        </select>
        <?php $embargo = class_exists( '\\MannMade\\DataPipeline\\Embargo' ) ? \MannMade\DataPipeline\Embargo::label( $post->ID ) : ''; ?>
        <?php if ( $embargo !== '' ) : ?>
            <p class="mmi-metabox-override-active">
                <span class="mmi-badge mmi-badge--warning"><?php echo esc_html( $embargo ); ?></span><br>
                The supplier's words: "<?php echo esc_html( (string) get_post_meta( $post->ID, '_mmi_embargo_note', true ) ); ?>". Released automatically at that time; changing this setting ends the hold now.
            </p>
        <?php endif; ?>
        <?php // Standing rules load only while the plugin is licensed; the box itself always shows.
        $rule_owner = self::standing_rules_available() ? \MannMade\DataPipeline\Workbench\Standing_Rules::owner_name( $post->ID ) : ''; ?>
        <?php if ( $rule_owner !== '' && $embargo === '' ) : ?>
            <p class="mmi-metabox-override-active">
                Set by the standing rule "<?php echo esc_html( $rule_owner ); ?>" (Product Workbench). Changing this setting takes it over from the rule; choosing Follow import data keeps that rule off this product.
            </p>
        <?php endif; ?>
        <?php if ( $current !== '' ) : ?>
            <p class="mmi-metabox-override-active">
                <strong>Override active</strong> — import data will not change this product's stock.
            </p>
        <?php endif; ?>
        <?php
    }

    /**
     * Persist the metabox value when a product is saved.
     *
     * @param int $post_id
     */
    public static function save_stock_override_metabox( int $post_id ): void {
        // Bail on autosave, bulk edit, or missing nonce.
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! isset( $_POST['mmi_stock_override_nonce'] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_key( $_POST['mmi_stock_override_nonce'] ), 'mmi_stock_override_save_' . $post_id ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        $allowed  = [ '', 'force_instock', 'force_outofstock' ];
        $raw      = sanitize_text_field( wp_unslash( $_POST['mmi_stock_override'] ?? '' ) );
        $override = in_array( $raw, $allowed, true ) ? $raw : '';

        if ( $override !== (string) get_post_meta( $post_id, '_mmi_stock_override', true ) ) {
            if ( self::standing_rules_available() ) {
                \MannMade\DataPipeline\Workbench\Standing_Rules::person_changed_override( $post_id, $override );
            } else {
                // Unlicensed: the override still saves, but a standing rule that owned it isn't told to let go.
                MMI_Logger::debug( 'Standing rules not loaded; override change not passed to them', [ 'post_id' => $post_id, 'override' => $override ], 'general', 'MMI_Pipeline_Admin' );
            }
        }
        if ( $override === '' ) {
            delete_post_meta( $post_id, '_mmi_stock_override' );
        } else {
            update_post_meta( $post_id, '_mmi_stock_override', $override );
        }
    }

    /* ── Helpers ──────────────────────────────────────────────────────────── */

    /**
     * Standing rules load only while the plugin is licensed, so this check
     * lives here: a helper on Standing_Rules couldn't be called without it.
     */
    private static function standing_rules_available(): bool {
        return class_exists( '\\MannMade\\DataPipeline\\Workbench\\Standing_Rules' );
    }

    /**
     * The suite-wide condition builder (shared library's
     * mmi-condition-builder.js, pointed at this plugin's cascade AJAX) plus
     * the action settings Custom Rules and Product Workbench share
     * (rule-builder.js/.css). Used by Catalog Maintenance, Product Workbench
     * and Field Mapping. Same nonce as the rest of the Import tab's AJAX.
     */
    private static function enqueue_rule_builder(): void {
        $nonce = wp_create_nonce( 'mmi_pipeline_import_settings' );
        wp_enqueue_script( 'mmi-condition-builder' );
        wp_localize_script( 'mmi-condition-builder', 'mmiConditionBuilder', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => $nonce,
            'actions' => [
                'fields' => 'mmi_get_custom_rule_source_fields',
                'values' => 'mmi_get_condition_meta_values',
                'terms'  => 'mmi_pipeline_get_taxonomy_terms',
            ],
        ] );
        self::enqueue_style( 'mmi-pipeline-rule-builder',
            'assets/css/rule-builder.css', [ 'mmi-pipeline-settings' ] );
        self::enqueue_script( 'mmi-pipeline-rule-builder',
            'assets/js/rule-builder.js', [ 'jquery', 'mmi-escape-html', 'mmi-condition-builder' ] );
        wp_localize_script( 'mmi-pipeline-rule-builder', 'mmiRuleBuilder', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => $nonce,
        ] );
    }

    /** Why a built React script didn't load (shown by its view), or '' when it did. */
    public static $built_script_problem = '';

    // Handles a built script can run without (it falls back), e.g. an older bundled shared library.
    const BUILT_OPTIONAL_DEPS = [ 'mmi-nonce-refresh' ];

    /**
     * Enqueue a React entry built by scripts/build-ui.mjs, using the
     * dependencies and content-hash version from its build/<entry>.asset.php.
     * Returns false (and records why) when the build is missing or WordPress
     * lacks a handle it needs: React's own (react, react-dom,
     * react-jsx-runtime) arrived in WordPress 6.6.
     */
    private static function enqueue_built_script( string $handle, string $entry ): bool {
        $js    = MMI_PIPELINE_PATH . "build/{$entry}.js";
        $asset = MMI_PIPELINE_PATH . "build/{$entry}.asset.php";
        if ( ! file_exists( $js ) || ! file_exists( $asset ) ) {
            self::$built_script_problem = "build/{$entry}.js is missing from this install of MMI Data Pipeline. Reinstall the plugin, or run scripts/ui.sh build from its source.";
            return false;
        }
        $meta    = require $asset;
        $deps    = [];
        $missing = [];
        foreach ( (array) ( $meta['dependencies'] ?? [] ) as $dep ) {
            if ( wp_script_is( $dep, 'registered' ) ) {
                $deps[] = $dep;
            } elseif ( ! in_array( $dep, self::BUILT_OPTIONAL_DEPS, true ) ) {
                $missing[] = $dep;
            }
        }
        if ( $missing ) {
            self::$built_script_problem = 'This screen needs WordPress 6.6 or later (missing script: ' . implode( ', ', $missing ) . ').';
            return false;
        }
        wp_enqueue_script( $handle, MMI_PIPELINE_URL . "build/{$entry}.js", $deps, (string) ( $meta['version'] ?? MMI_PIPELINE_VERSION ), true );
        return true;
    }

    /** Settings the Workbench app reads as window.mmiWorkbench (types: src/workbench/types.ts WorkbenchConfig). */
    private static function workbench_ui_config(): array {
        $suppliers = [];
        foreach ( self::get_configured_suppliers() as $id => $info ) {
            $suppliers[] = [ 'id' => (string) $id, 'name' => (string) ( $info['supplier_name'] ?? $id ) ];
        }
        $checks = [];
        foreach ( \MannMade\DataPipeline\Workbench\Health_Checks::all() as $id => $check ) {
            $checks[] = [ 'id' => (string) $id, 'label' => (string) $check['label'] ];
        }
        $config = [
            'suppliers'        => $suppliers,
            'statuses'         => [ 'publish' => 'Published', 'draft' => 'Draft', 'pending' => 'Pending', 'private' => 'Private' ],
            'stock'            => [ 'instock' => 'In stock', 'outofstock' => 'Out of stock', 'onbackorder' => 'Backorder' ],
            'healthChecks'     => $checks,
            'perPageOptions'   => \MannMade\DataPipeline\Workbench\Product_Workbench::PER_PAGE_OPTIONS,
            'defaultPerPage'   => 50,
            'maxSelection'     => \MannMade\DataPipeline\Workbench\Product_Workbench::MAX_SELECTION,
            // Which import fields each change writes, for the lock switches.
            'lockLabels'       => \MannMade\DataPipeline\Workbench\Product_Workbench::lock_labels(),
            'actionLockFields' => \MannMade\DataPipeline\Workbench\Product_Workbench::ACTION_LOCK_FIELDS,
            'stockActions'     => \MannMade\DataPipeline\Stock_Override_Resolver::VALID_OVERRIDES,
            'reservedMetaKeys' => \MannMade\DataPipeline\Custom_Rule_Actions::RESERVED_META_KEYS,
            'maxMetaColumns'   => \MannMade\DataPipeline\Workbench\Product_Workbench::MAX_META_COLUMNS,
            /**
             * Optional columns a module adds to the results table's Columns menu (key → label); their values come
             * from mmi_pipeline_workbench_column_values. Product Data offers its maker page, content and decisions.
             */
            'extraColumns'     => (object) array_map( 'strval', (array) apply_filters( 'mmi_pipeline_workbench_columns', [] ) ),
            // A store's own panels (mmi_pipeline_product_data_panels): a section each, drawn by the store's script.
            'panels'           => array_map( static fn( $p ) => array_intersect_key( $p, array_flip( [ 'id', 'title', 'desc', 'icon' ] ) ), self::workbench_panels() ),
            // Category & brand mapping (TaxonomyMappingController.php's endpoints and nonce): the sources it lists,
            // the taxonomies a value can map into, import profiles for variations, and the alias rules.
            'taxmap'           => [
                'nonce'      => wp_create_nonce( 'mmi_pipeline_taxonomy_mapping' ),
                'sources'    => array_map(
                    static fn( $r ) => [
                        'supplier'     => (string) $r['supplier'],
                        'source_field' => (string) $r['source_field'],
                        'wc_taxonomy'  => (string) $r['wc_taxonomy'],
                        'label'        => (string) $r['label'],
                        'suggested'    => ! empty( $r['suggested'] ),
                    ],
                    MMI_Pipeline_Field_Mapping_Defaults::get_taxonomy_mapping_sources()
                ),
                'taxonomies' => function_exists( 'mmi_taxmap_assignable_taxonomies' ) ? mmi_taxmap_assignable_taxonomies() : [],
                'profiles'   => array_values( array_map(
                    static fn( $id, $p ) => [ 'id' => (string) $id, 'name' => (string) ( $p['name'] ?? $id ) ],
                    array_keys( MMI_DB::get_profiles_by_direction( 'import' ) ),
                    MMI_DB::get_profiles_by_direction( 'import' )
                ) ),
                'aliasRules' => self::build_taxmap_alias_rules_data(),
            ],
            // Duplicates, a pill of Needs a decision (CanonicalCandidatesController.php's endpoints and nonce).
            'duplicates'       => [
                'nonce'   => wp_create_nonce( 'mmi_pipeline_canonical_candidates' ),
                'enabled' => (bool) MMI_DB::get_setting( 'mmi_duplicate_products_enabled', true ),
                'catalog' => self::distributors_catalog_link() ?: null,
                // Which listing customers see when nobody has picked (DuplicateRulings.php).
                'keepRule' => function_exists( 'mmi_dupes_keep_rule' ) ? mmi_dupes_keep_rule() : 'cost',
                // Brands whose groups open with one supplier's listing, whatever the rule.
                'brandPicks'     => function_exists( 'mmi_dupes_brand_picks' ) ? (object) mmi_dupes_brand_picks() : (object) [],
            ],
        ];
        // Title rules (Product Data): shown where the title rule routes (mmpt/v1) are registered; the plugin that
        // registers them answers the filter. Site-relative URLs; the REST nonce is fetched by the page when needed.
        if ( apply_filters( 'mmi_pipeline_title_rules_screen', false ) ) {
            $config['titleRules'] = [
                'rest'     => wp_make_link_relative( rest_url( 'mmpt/v1/' ) ),
                'nonceUrl' => wp_make_link_relative( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
            ];
            if ( class_exists( '\\MannMade\\DataPipeline\\ProductData\\ExtBridge', false ) && has_action( 'rest_api_init', [ \MannMade\DataPipeline\ProductData\ExtBridge::class, 'routes' ] ) ) {
                $config['titleRules']['extension'] = wp_make_link_relative( \MMI_Browser_Extension::page_url() );
            }
        }
        return $config;
    }

    /**
     * Panels a store's own plugin adds to the Product Workbench, after Product Data's sections (filter
     * mmi_pipeline_product_data_panels): each [ id, title, desc, icon (a dashicon), script, style ]. script and style
     * are handles the plugin registers (it may do so in its filter callback, which runs while this page enqueues);
     * the Workbench draws a section per panel and calls window.mmiWorkbenchPanels[id].mount(element). A script
     * that loads after the Workbench says so with the window event "mmi-wb:panel-ready" (detail: the id).
     * At most 12; answered once per request.
     *
     * @return array<int,array{id:string,title:string,desc:string,icon:string,script:string,style:string}>
     */
    private static function workbench_panels(): array {
        static $panels = null;
        if ( $panels !== null ) {
            return $panels;
        }
        $out = [];
        foreach ( (array) apply_filters( 'mmi_pipeline_product_data_panels', [] ) as $p ) {
            $id = is_array( $p ) ? sanitize_key( (string) ( $p['id'] ?? '' ) ) : '';
            if ( $id === '' || isset( $out[ $id ] ) ) {
                continue;
            }
            $out[ $id ] = [
                'id'     => $id,
                'title'  => sanitize_text_field( (string) ( $p['title'] ?? $id ) ),
                'desc'   => sanitize_text_field( (string) ( $p['desc'] ?? '' ) ),
                'icon'   => sanitize_key( (string) ( $p['icon'] ?? 'admin-generic' ) ),
                'script' => sanitize_key( (string) ( $p['script'] ?? '' ) ),
                'style'  => sanitize_key( (string) ( $p['style'] ?? '' ) ),
            ];
        }
        $panels = array_values( array_slice( $out, 0, 12 ) );
        return $panels;
    }

    /** Enqueues a plugin stylesheet, versioned by the file's modified time; does nothing when the file is missing. */
    private static function enqueue_style( string $handle, string $relative_path, array $deps ): void {
        $abs = MMI_PIPELINE_PATH . $relative_path;
        if ( ! file_exists( $abs ) ) {
            return;
        }
        wp_enqueue_style( $handle, MMI_PIPELINE_URL . $relative_path, $deps, filemtime( $abs ) );
    }

    /** Enqueues a plugin script in the footer, versioned by the file's modified time; does nothing when the file is missing. */
    private static function enqueue_script( string $handle, string $relative_path, array $deps ): void {
        $abs = MMI_PIPELINE_PATH . $relative_path;
        if ( ! file_exists( $abs ) ) {
            return;
        }
        wp_enqueue_script( $handle, MMI_PIPELINE_URL . $relative_path, $deps, filemtime( $abs ), true );
    }
}
