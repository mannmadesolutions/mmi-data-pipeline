<?php
/**
 * Plugin Name: MMI Data Pipeline
 * Plugin URI:  https://mannmade.us
 * Description: Import and export any WordPress or WooCommerce data (products, orders, customers, coupons, users, comments, posts, pages, custom post types and taxonomies) with guided field mapping, taxonomy mapping, supplier data sources, scheduling and run reports. Excel, CSV, TSV, JSON and XML.
 * Version:     3.19.0
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author:      MannMade Solutions
 * Author URI:  https://mannmade.us
 * Requires PHP: 7.4
 * Text Domain: mmi-data-pipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* ── Constants ────────────────────────────────────────────────────────────── */

define( 'MMI_PIPELINE_VERSION', '3.19.0' );
define( 'MMI_PIPELINE_PATH',    plugin_dir_path( __FILE__ ) );
define( 'MMI_PIPELINE_URL',     plugin_dir_url( __FILE__ ) );
define( 'MMI_PIPELINE_SLUG',    'mmi-data-pipeline' );

// ── MMI Shared Library (ADR-0006/ADR-0007, mmi-admin/docs/decisions/) ────────
// Registers this plugin's bundled copy of MMI_Settings/MMI_Logger/
// MMI_API_Throttler/MMI_Resource_Guard/MMI_Model/MMI_Product/MMI_Media_Helper/
// MMI_DB/HTTPClient/MMI_Updater_Trait as a version-negotiation candidate. This
// plugin has no hard MMI plugin dependency (WooCommerce is a soft, per-feature
// dependency already — see MMI_Pipeline_Admin::is_woocommerce_active()) — these
// classes resolve from the highest-versioned copy any active MMI plugin
// bundles, this one included (ADR-0006). Must load before anything below
// could reference any of those class names.
require_once MMI_PIPELINE_PATH . 'includes/mmi-shared/bootstrap.php';

// Product Data module: MannMade\DataPipeline\ProductData\X
// → includes/product-data/includes/class-mmpt-x.php. Its hooks register in includes/product-data/boot.php
// (inside the license gate), unless a store's own copy of the module runs instead (the host switch).
spl_autoload_register(
    static function ( $class ) {
        $prefix = 'MannMade\\DataPipeline\\ProductData\\';
        if ( strpos( $class, $prefix ) !== 0 ) {
            return;
        }
        $file = MMI_PIPELINE_PATH . 'includes/product-data/includes/class-mmpt-' . strtolower( str_replace( '_', '-', substr( $class, strlen( $prefix ) ) ) ) . '.php';
        if ( is_readable( $file ) ) {
            require_once $file;
        }
    }
);

// Action Scheduler priority (lower number = claimed first — see
// ActionScheduler_DBStore::claim_actions()'s "ORDER BY priority ASC, ...").
// Profile import/export batches are user-triggered and covered by this
// plugin's own stale-run alerting (see MMI_Pipeline_Cron's abandoned-run
// detector), so they deliberately run ABOVE Action Scheduler's default
// priority (10) — they shouldn't have to wait behind another plugin's
// routine background work (e.g. mmi-reverb-integration's
// MMI_REVERB_AS_PRIORITY_BACKGROUND-tier hooks) in the single-concurrency
// queue.
define( 'MMI_PIPELINE_AS_PRIORITY_BATCH', 5 );

/* ── Access control + audit helpers ───────────────────────────────────────── */

/**
 * The capability a Data Pipeline admin action requires.
 *
 * Every admin page, AJAX handler and download in this plugin routes its
 * capability check through here. $default_cap is the capability that handler
 * has always required ('manage_woocommerce' for import/catalog tooling,
 * 'manage_options' for exports, logs and other site-level actions), so the
 * unfiltered result is unchanged. Sites that want least-privilege roles can
 * remap either tier with the 'mmi_data_pipeline_required_capability' filter,
 * which receives the handler's default capability.
 *
 * @param string $default_cap Capability the calling handler requires by default.
 * @return string
 */
function mmi_data_pipeline_required_capability( string $default_cap = 'manage_woocommerce' ): string {
    $cap = apply_filters( 'mmi_data_pipeline_required_capability', $default_cap );
    return ( is_string( $cap ) && $cap !== '' ) ? $cap : $default_cap;
}

/**
 * Whether the current user may perform a Data Pipeline admin action.
 *
 * A refusal during an AJAX/admin-post request is written to the audit log
 * (once per request) as 'access.denied'.
 *
 * @param string $default_cap See mmi_data_pipeline_required_capability().
 * @return bool
 */
function mmi_data_pipeline_user_can( string $default_cap = 'manage_woocommerce' ): bool {
    $cap     = mmi_data_pipeline_required_capability( $default_cap );
    $allowed = current_user_can( $cap );

    static $denial_logged = false;
    if ( ! $allowed && ! $denial_logged && ( wp_doing_ajax() || 'admin-post.php' === ( $GLOBALS['pagenow'] ?? '' ) ) ) {
        $denial_logged = true;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- logging the requested action name only.
        $request_action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
        mmi_data_pipeline_audit( 'access.denied', [
            'outcome' => 'denied',
            'details' => [ 'request_action' => $request_action, 'capability' => $cap ],
        ] );
    }

    return $allowed;
}

/**
 * Write one entry to the shared append-only audit log, when present.
 *
 * Never pass secret values in $args['details'] — setting/credential changes
 * record key names only.
 *
 * @param string $action Dot-separated action name, e.g. 'export.download'.
 * @param array  $args   object_type, object_id, outcome, details.
 */
function mmi_data_pipeline_audit( string $action, array $args = [] ): void {
    if ( class_exists( 'MMI_Audit_Log' ) ) {
        MMI_Audit_Log::record( 'mmi-data-pipeline', $action, $args );
    }
}

/* ── Boot ─────────────────────────────────────────────────────────────────── */
// No hard MMI plugin dependency guard needed here — see the shared-library
// comment above. WooCommerce is checked per-feature at its own call sites
// (MMI_Pipeline_Admin::is_woocommerce_active()), not at boot time.

// Menu registration runs unconditionally, licensed or not — a customer with
// an expired trial and no active license must still be able to find this
// plugin's own settings page to see why nothing works and enter a real key.
// Everything ELSE below (the actual import/export machinery) stays behind
// the license/trial gate; MMI_Pipeline_Admin::render_page() itself checks
// mmi_is_licensed_or_trialing() before including a page that assumes those
// classes are loaded.
add_action( 'plugins_loaded', function () {
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-admin.php';
    MMI_Pipeline_Admin::init();
} );

// Private storage for uploaded supplier feeds. Outside the license gate: a
// lapsed license must never re-expose a dealer price list or the private
// folder's name.
add_action( 'plugins_loaded', function () {
    require_once MMI_PIPELINE_PATH . 'includes/suppliers/class-pipeline-private-uploads.php';
    MMI_Pipeline_Private_Uploads::register_hooks();
} );

// Restore: puts a Site export package in this site's place. Outside the
// license gate: whoever was handed a package must be able to open it (owner,
// 2026-12-30), and Undo has to work on a site restored without a license.
add_action( 'plugins_loaded', function () {
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-site-tables.php';
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-step-job.php';
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-package-reader.php';
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-database-link.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-site-package.php';
    require_once MMI_PIPELINE_PATH . 'includes/restore/class-address-replacer.php';
    require_once MMI_PIPELINE_PATH . 'includes/restore/class-restore-package.php';
    require_once MMI_PIPELINE_PATH . 'includes/restore/class-restore-database.php';
    require_once MMI_PIPELINE_PATH . 'includes/restore/class-site-restore.php';
    require_once MMI_PIPELINE_PATH . 'includes/restore/class-site-restore-admin.php';
    MMI_Site_Restore::init();
    MMI_Site_Restore_Admin::init();
} );

// Product Content Registry + its Bricks integration are read-only display of
// the store's own product data (specs, requirements, videos). Deliberately
// outside the license gate below: a lapsed license must never blank the
// specs on a live storefront's product pages.
add_action( 'plugins_loaded', function () {
    require_once MMI_PIPELINE_PATH . 'includes/content/class-product-content-registry.php';
    require_once MMI_PIPELINE_PATH . 'includes/content/class-product-content-bricks.php';
    MMI_Product_Content_Bricks::init();
    require_once MMI_PIPELINE_PATH . 'includes/content/class-product-audio-demos.php';
    MMI_Product_Audio_Demos::init();
    // The Product Specs metabox is the only editor for the registry's
    // canonical keys, so it lives outside the license gate with them.
    require_once MMI_PIPELINE_PATH . 'includes/content/class-product-content-editor.php';
    MMI_Product_Content_Editor::init();
} );

// Brand website field on the brand screen (shared library MMI_Brand_Website,
// 1.47.0). Shared with mmi-seo and mmi-admin: whichever plugin is here first
// shows it, the others use the same field and value. Outside the license gate:
// it is the store's own data.
add_action( 'plugins_loaded', function () {
    if ( class_exists( 'MMI_Brand_Website' ) ) {
        MMI_Brand_Website::init();
    }
} );

// The write gateway (MMI_Pipeline_Write) and Field Locks reading. Outside the
// license gate: other plugins write product fields through the gateway, and a
// lapsed license must not let them stop respecting locks (a store can have
// thousands of locked products) or stop keeping history. Class files only: the lock metabox,
// bulk actions and the Workbench screens stay inside the gate.
add_action( 'plugins_loaded', function () {
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-field-mapping-defaults.php';
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-field-locks.php';
    require_once MMI_PIPELINE_PATH . 'includes/workbench/class-workbench-change-log.php';
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-write.php';
    // What a bundle is and contains: product pages read it, so it is ungated too.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-bundles.php';
}, 5 );

// Duplicate listings point search engines at their main listing (mmi-seo's
// mmi_seo_canonical filter). Outside the license gate: a lapsed license must
// not turn hidden copies back into competing pages.
add_action( 'plugins_loaded', function () {
    require_once MMI_PIPELINE_PATH . 'includes/catalog/class-pipeline-seo-canonical.php';
    MMI_Pipeline_SEO_Canonical::register_hooks();
    // Ended campaigns leave search on their own (mmi-seo's mmi_seo_hidden filter); same reason to be ungated.
    require_once MMI_PIPELINE_PATH . 'includes/catalog/class-pipeline-seo-campaigns.php';
    MMI_Pipeline_SEO_Campaigns::register_hooks();
} );

/**
 * admin_notices while the license or trial has ended, on the Dashboard and the
 * Data Pipeline screen, for a site that once ran it: imports no longer run, so
 * supplier stock and prices stay as they were last imported. Embargo holds and
 * stock overrides are stored on the products and stay in force.
 */
function mmi_pipeline_locked_notice() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! current_user_can( 'manage_options' ) || ! $screen || ( $screen->id !== 'dashboard' && strpos( (string) $screen->id, 'mmi-data-pipeline' ) === false ) ) {
        return;
    }
    $last = (int) MMI_Settings::get( 'mmi_pipeline_last_open', 0 );
    if ( $last <= 0 ) {
        return; // never ran here: nothing was imported, so nothing is out of date
    }
    $buy = class_exists( 'MMI_Feature_Gate' ) ? MMI_Feature_Gate::plugin( 'mmi-data-pipeline' )['product_url'] : ''; // the license panel's Buy link
    $text = sprintf(
        /* translators: %s: date */
        __( 'MMI Data Pipeline’s license has ended, so your supplier imports stopped around %s. Stock and prices stay as they were last imported: a product a supplier runs out of or drops can still be sold. Update those by hand, or buy a license to start the imports again.', 'mmi-data-pipeline' ),
        wp_date( get_option( 'date_format' ), $last )
    );
    echo '<div class="notice notice-warning mmi-pipeline-locked-notice"><p>' . esc_html( $text );
    if ( $buy !== '' ) {
        echo ' <a class="button button-primary" href="' . esc_url( $buy ) . '" target="_blank" rel="noopener">' . esc_html__( 'Buy a License', 'mmi-data-pipeline' ) . '</a>';
    }
    echo '</p></div>';
}

add_action( 'plugins_loaded', function () {
    // License-or-trial guard (MMI_License_Gate, shared library): a trial counts
    // as licensed, and the plugin fails closed when the gate is absent (AGENTS.md,
    // Standalone Plugin Independence, "Fail-open licensing bug").
    if ( ! class_exists( 'MMI_License_Gate' ) || ! MMI_License_Gate::is_open( 'mmi-data-pipeline' ) ) {
        // Imports stop, so supplier stock and prices stay as last imported: say so (owner, 2026-12-20).
        add_action( 'admin_notices', 'mmi_pipeline_locked_notice' );
        // The Chrome extension still asks: it is told why nothing happens, instead of WordPress's "no route".
        add_action( 'rest_api_init', static function () {
            register_rest_route( 'mmpt/v1', '/ext/(?P<route>[a-z/-]+)', [
                'methods'             => 'GET, POST',
                // audit-ok: unlicensed fallback only returns a fixed 403 "license ended" notice, no data or writes
                'permission_callback' => '__return_true',
                'callback'            => static fn() => new WP_REST_Response( [
                    'code'    => 'mmpt_license',
                    'message' => sprintf(
                        /* translators: %s: the store's name */
                        __( 'MMI Data Pipeline’s license or trial on %s has ended, so Product Data is switched off there: nothing is read or written. A store admin can enter a license key on its Data Pipeline admin page.', 'mmi-data-pipeline' ),
                        wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
                    ),
                ], 403 ),
            ] );
        } );
        return;
    }

    // Seen open: a later lapse names what stopped (mmi_pipeline_locked_notice()). At most once every 6 hours.
    if ( time() - (int) MMI_Settings::get( 'mmi_pipeline_last_open', 0 ) > 6 * HOUR_IN_SECONDS ) {
        MMI_Settings::set( 'mmi_pipeline_last_open', time() );
    }

    // Self-contained helpers (no external plugin dependencies)
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-pipeline-rate-limiter.php';

    // Canonical field-value resolver (path walking, transforms, promo indexing,
    // change comparison) — single source of truth shared by the importer,
    // the preview generator, and the field-mapping test endpoints.
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-pipeline-field-resolver.php';

    // Refuses a category/brand named after a raw supplier value, from any caller.
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-pipeline-term-guard.php';
    MMI_Pipeline_Term_Guard::init();

    // Hierarchical taxonomy checkbox-tree renderer (Export Step 1 category
    // filter and any future taxonomy-scoped field).
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-taxonomy-tree-renderer.php';

    // Meta-key discovery + meta_query builder — shared by the postmeta-backed
    // data type handlers and the Export Step 1 "Custom Field Filters" UI.
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-meta-key-discovery.php';
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-meta-query-builder.php';

    // Data source acquisition for url/dropbox/gdrive types —
    // \MannMade\Integrations\Acquisition\Data_Source_Manager, called by its
    // fully-qualified name from RunSupplierFetchController.php,
    // SourceFetchController.php, ImportSettingsController.php, and
    // class-pipeline-cron.php. Those call sites guard with class_exists(),
    // so without this file every url/dropbox/gdrive source silently fails
    // to fetch.
    require_once MMI_PIPELINE_PATH . 'includes/acquisition/class-data-source-manager.php';

    // Feeds MMI Distributors fetches (XChange, SkuPort, Plugivery, JDS), as data sources.
    require_once MMI_PIPELINE_PATH . 'includes/acquisition/class-pipeline-supplier-feeds.php';

    require_once MMI_PIPELINE_PATH . 'includes/suppliers/class-pipeline-upload-source-fetcher.php';

    // Catalog updater (stock diff/reconcile against supplier feeds, canonical/
    // associated-product stock rules, category/brand auto-assignment). This
    // plugin is its only home, so it has one trigger and one registration.
    require_once MMI_PIPELINE_PATH . 'includes/catalog/class-pipeline-catalog-updater.php';

    // Stock override resolver (needed by the importer and the admin metabox)
    require_once MMI_PIPELINE_PATH . 'includes/class-stock-override-resolver.php';

    // Embargoed products ("[Embargoed Nov 5th 10am UK]" in a supplier's name): out of stock until that time,
    // through the resolver's per-product override above (owner 2026-10-29).
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-embargo.php';
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-product-state.php';
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-sale-windows.php';
    \MannMade\DataPipeline\Sale_Windows::init();
    \MannMade\DataPipeline\Embargo::init();

    // Campaigns: each supplier promotion window is a dated `mmi_campaign` term (URL base /deals/),
    // kept in step with the distributor feeds hourly and by `wp mmi campaigns sync` (owner 2026-10-29).
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-campaigns.php';
    \MannMade\DataPipeline\Campaigns::init();

    // Custom Rule action registry/executor — every non-stock action a
    // Catalog Maintenance custom rule can apply (taxonomy, post status,
    // pricing, etc). Depends on Stock_Override_Resolver above (stock-action
    // detection + the shared force_stock_status() writer).
    require_once MMI_PIPELINE_PATH . 'includes/class-custom-rule-actions.php';

    // Condition cascade + action picker markup, shared by Catalog
    // Maintenance's Custom Rules and Product Workbench.
    require_once MMI_PIPELINE_PATH . 'includes/rule-builder/class-rule-builder-view.php';

    // Product Workbench — search the catalog with the Custom Rule condition
    // engine and apply any Custom Rule action to the results, with undo.
    require_once MMI_PIPELINE_PATH . 'includes/workbench/class-workbench-change-log.php';
    require_once MMI_PIPELINE_PATH . 'includes/workbench/class-product-workbench.php';
    require_once MMI_PIPELINE_PATH . 'includes/workbench/class-health-checks.php';
    // Standing rules: Workbench searches + a change, re-applied by every catalog run.
    require_once MMI_PIPELINE_PATH . 'includes/workbench/class-standing-rules.php';
    require_once MMI_PIPELINE_PATH . 'includes/workbench/class-rule-efficacy.php';
    \MannMade\DataPipeline\Workbench\Rule_Efficacy::register();

    // Product Data (migration phase 9): its tables, hooks, review API, WP-CLI and daily jobs, inside the gate.
    require_once MMI_PIPELINE_PATH . 'includes/product-data/boot.php';

    // Catalog run state + phase runner — the single execution path shared by
    // the "Update Store Catalog" button, the scheduled cron/Action Scheduler
    // chain, and `wp mmi catalog`. Must load after the catalog updater and
    // the stock override resolver above, both of which it calls into.
    require_once MMI_PIPELINE_PATH . 'includes/catalog/class-catalog-run-state.php';
    // What each supplier feed lists and what has left them all: Feed sync acts on it, "Gone from its source" reports it.
    require_once MMI_PIPELINE_PATH . 'includes/catalog/class-supplier-feeds.php';
    require_once MMI_PIPELINE_PATH . 'includes/catalog/class-catalog-phase-runner.php';

    // Field mapping defaults — single source of truth for the Field Mapping UI,
    // the importer, and the pre-flight validator (must load before both).
    // Sibling plugins (e.g. mmi-xchange-integration) read this class directly
    // when contributing their own ready-made presets via the
    // 'mmi_pipeline_builtin_field_mapping_presets' filter — see
    // mmi_get_all_field_mapping_presets() in ImportSettingsController.php.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-field-mapping-defaults.php';

    // Per-product Field Locks — fields an import must never overwrite on an
    // existing product. Needs DEFAULTS (above) for its lockable-field list;
    // read by the worker, the dynamic importer and Import Preview below.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-field-locks.php';
    MMI_Pipeline_Field_Locks::init();

    // Source values left out of Taxonomy Mapping (a supplier's test vendor):
    // read by the mapper and by every import path that resolves a term.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-taxmap-exclusions.php';

    // Two automated writers on one field (profile vs profile, profile vs
    // Catalog Maintenance) — reported where the conflict is created.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-field-conflicts.php';

    // Pre-flight profile config validator (used before manual/scheduled imports)
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-config-validator.php';

    // Importer collaborators (must load before the importer that instantiates them)
    require_once MMI_PIPELINE_PATH . 'includes/importers/class-condition-evaluator.php';
    require_once MMI_PIPELINE_PATH . 'includes/importers/class-product-crud-manager.php';
    require_once MMI_PIPELINE_PATH . 'includes/importers/class-taxonomy-mapping-handler.php';
    require_once MMI_PIPELINE_PATH . 'includes/importers/class-variable-product-manager.php';

    // Self-contained product importer
    require_once MMI_PIPELINE_PATH . 'includes/importers/class-dynamic-product-importer.php';

    // Reads uploaded CSV and TSV files.
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-export-text.php';
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-csv-reader.php';

    // Data type handler abstraction (export + future generalized import).
    // Registered on 'init'@30 (after third-party CPTs/taxonomies), not here —
    // see MMI_Data_Type_Registry::boot(). Classes just need to be loaded.
    require_once MMI_PIPELINE_PATH . 'includes/data-types/interface-data-type-handler.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-data-type-registry.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-taxonomy-field-helper.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-product-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-order-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-order-item-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-customer-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-coupon-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-comment-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-user-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-wp-post-type-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-wp-taxonomy-data-type.php';
    require_once MMI_PIPELINE_PATH . 'includes/data-types/class-media-data-type.php';
    add_action( 'init', [ 'MMI_Data_Type_Registry', 'boot' ], 30 );

    // Field schema resolver — generalizes field-mapping defaults beyond product/import.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-field-schema-resolver.php';

    // Generic record importer (Phase 2 foundation) — non-product import
    // profiles only; the product import path above is untouched.
    require_once MMI_PIPELINE_PATH . 'includes/importers/class-dynamic-record-importer.php';

    // Export engine (writers -> exporter -> file manager)
    require_once MMI_PIPELINE_PATH . 'includes/exporters/interface-export-file-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/writers/class-text-export-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/writers/class-csv-export-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/writers/class-xlsx-export-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/writers/class-json-export-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/writers/class-xml-export-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-export-file-manager.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-dynamic-data-exporter.php';
    MMI_Export_File_Manager::init();

    // Site Export: a whole WordPress install as ZIPs with a signed download link.
    require_once MMI_PIPELINE_PATH . 'includes/helpers/class-zip-cipher.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-zip-writer.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/interface-site-source.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-cli-site-source.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-own-site-source.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-database-dump.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-file-list.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-site-readme.php';
    require_once MMI_PIPELINE_PATH . 'includes/exporters/class-site-export.php';
    MMI_Site_Export::init();

    // Content export and import: chosen pages, templates and menus, with what they use, from one site into another.
    foreach ( [ 'references', 'records', 'styles', 'files', 'export', 'import', 'transfer-admin' ] as $mmi_part ) {
        require_once MMI_PIPELINE_PATH . "includes/content-transfer/class-content-$mmi_part.php";
    }
    MMI_Content_Transfer_Admin::init();
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        require_once MMI_PIPELINE_PATH . 'includes/content-transfer/class-content-transfer-cli.php';
        MMI_Content_Transfer_CLI::init();
    }

    // One-time migration: runs DB migration if needed (mmi_pipeline_* namespace)
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-migration.php';
    MMI_Pipeline_Migration::init();

    // Core admin UI (class-pipeline-admin.php is already required and
    // initialized unconditionally above, outside this gate).

    // Cron: scheduled supplier fetch + catalog import (with professional emails).
    // Email HTML/CSS comes from MMI_Email_Templates, which now ships bundled
    // in the shared library (ADR-0006, added 2026-09-18 after being found
    // missing post mmi-hub-elimination — see changelog 1.187.0). The render
    // functions that call it still guard with class_exists() as defensive
    // dead code, matching how other shared-library classes are guarded
    // suite-wide even though they're always present.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-cron.php';
    MMI_Pipeline_Cron::init();

    // Supplier feed catalogs: the base each supplier plugin's Catalog tab
    // extends (they register on init when this class exists).
    require_once MMI_PIPELINE_PATH . 'includes/catalog-browser/class-pipeline-feed-catalog.php';
    require_once MMI_PIPELINE_PATH . 'includes/catalog-browser/class-pipeline-feed-catalog-group.php';

    // Export scheduling/recurrence — structural sibling of the above, export direction.
    require_once MMI_PIPELINE_PATH . 'includes/class-pipeline-export-cron.php';
    MMI_Pipeline_Export_Cron::init();

    // Admin helper classes (UI renderers, import preview, export preview)
    require_once MMI_PIPELINE_PATH . 'includes/admin/class-import-preview.php';
    require_once MMI_PIPELINE_PATH . 'includes/admin/class-export-preview.php';

    // ProductImportController collaborators (must load before the controllers below)
    require_once MMI_PIPELINE_PATH . 'includes/controllers/ajax/class-batch-import-state.php';
    require_once MMI_PIPELINE_PATH . 'includes/controllers/ajax/class-product-import-worker.php';

    // Export batching collaborators (must load before ExportController below)
    require_once MMI_PIPELINE_PATH . 'includes/controllers/ajax/class-batch-export-state.php';
    require_once MMI_PIPELINE_PATH . 'includes/controllers/ajax/class-data-export-worker.php';

    // AJAX controllers (self-contained)
    $pipeline_controllers = [
        'ImportSettingsController.php',
        'DataSourceController.php',
        'TaxonomyMappingController.php',
        'ProductImportController.php',
        'RunSupplierFetchController.php',
        'SourceFetchController.php',
        'CsvMappingController.php',
        'ProcessLogController.php',
        'StockOverrideController.php',
        'CatalogRulesController.php',
        'CatalogUpdateController.php',
        'AttributeMappingController.php',
        'FieldMappingPanelController.php',
        'GenericFieldMappingController.php',
        'CanonicalCandidatesController.php',
        'CanonicalOlderListings.php',
        'DuplicateRulings.php',
        'ExportController.php',
        'QuickImportController.php',
        'WorkbenchController.php',
        'StandingRulesController.php',
        'RunInsightsController.php',
    ];
    foreach ( $pipeline_controllers as $ctrl ) {
        require_once MMI_PIPELINE_PATH . 'includes/controllers/ajax/' . $ctrl;
    }

    // Boot process-log controller (explicit init needed; import controllers
    // self-register via their own constructor/add_action calls)
    MMI_Process_Log_Controller::init();
}, 20 );

