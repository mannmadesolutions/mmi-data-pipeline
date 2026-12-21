<?php
/**
 * MMI Data Pipeline — Admin Page Router
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Old addresses (vip_tab, the Taxonomy and Duplicates tabs, open_duplicates,
// open_catalog) are redirected before the page prints anything:
// MMI_Pipeline_Admin::redirect_old_addresses().

// Collect pipeline process errors to surface as admin notices.
// Every profile is checked (not just whichever one ?profile= happens to name) —
// a scheduled profile import runs with no browser context at all, so scoping
// this to only the currently-viewed profile meant a failure notice only ever
// appeared if a user happened to land on that exact profile's URL. Each
// source's own Data Fetch error is checked too (it was stored per source but
// never shown). See MMI_Pipeline_Run_Insights::get_page_notices().
$_mmi_pipeline_errors = class_exists( 'MMI_Pipeline_Run_Insights' ) ? MMI_Pipeline_Run_Insights::get_page_notices() : [];

// Real top-level tab bar: Import / Export / Product Workbench. Duplicates
// (a pill of the Workbench since 2026-11-25) and Taxonomy Mapping (in the
// Supplier Data Sources toolbar) were tabs once; their old addresses are
// redirected by MMI_Pipeline_Admin::redirect_old_addresses().
$_mmi_valid_tabs  = [ 'import', 'export', 'workbench' ];
$_mmi_current_tab = isset( $_GET['pipeline_tab'] ) ? sanitize_text_field( wp_unslash( $_GET['pipeline_tab'] ) ) : 'import';
if ( ! in_array( $_mmi_current_tab, $_mmi_valid_tabs, true ) ) {
    $_mmi_current_tab = 'import';
}

$_mmi_tab_labels = [
    'import' => [ 'label' => 'Import', 'icon' => 'dashicons-database-import' ],
    'export' => [ 'label' => 'Export', 'icon' => 'dashicons-database-export' ],
    'workbench' => [ 'label' => 'Product Workbench', 'icon' => 'dashicons-hammer' ],
];

$_mmi_tab_url = function ( string $tab ): string {
    $args = [ 'page' => 'mmi-data-pipeline', 'pipeline_tab' => $tab ];
    if ( isset( $_GET['profile'] ) ) {
        $args['profile'] = sanitize_text_field( wp_unslash( $_GET['profile'] ) );
    }
    return admin_url( 'admin.php?' . http_build_query( $args ) );
};

$_mmi_render_tabs = function () use ( $_mmi_tab_labels, $_mmi_current_tab, $_mmi_tab_url ): void {
    ?>
    <h2 class="nav-tab-wrapper mmi-pipeline-nav-tabs">
        <?php foreach ( $_mmi_tab_labels as $_mmi_tab_key => $_mmi_tab_meta ) :
            $_mmi_is_active = ( $_mmi_current_tab === $_mmi_tab_key );
        ?>
            <a href="<?php echo esc_url( $_mmi_tab_url( $_mmi_tab_key ) ); ?>"
               class="nav-tab<?php echo $_mmi_is_active ? ' nav-tab-active' : ''; ?>">
                <span class="dashicons <?php echo esc_attr( $_mmi_tab_meta['icon'] ); ?>"></span>
                <?php echo esc_html( $_mmi_tab_meta['label'] ); ?>
            </a>
        <?php endforeach; ?>
    </h2>
    <?php
};

// The Product Workbench has its own side menu, so its header is one row: title, tabs, alert chips, next run
// (2026-11-12, Workbench layout scope). On every tab the process notices wait behind a chip in the header, opened
// in place under it (2026-12-21).
$_mmi_compact = 'workbench' === $_mmi_current_tab;

// Soonest upcoming run across Data Fetch + every Import/Export profile schedule —
// surfaced here (rather than only inside each tab's own Schedules panel) so a user
// on Duplicate Products can still see and reach it.
$_mmi_next_schedule = class_exists( 'MMI_Pipeline_Cron' ) ? MMI_Pipeline_Cron::get_next_scheduled_summary() : null;
$_mmi_next_schedule_url = $_mmi_next_schedule
    ? admin_url( 'admin.php?' . http_build_query( [
        'page'          => 'mmi-data-pipeline',
        'pipeline_tab'  => $_mmi_next_schedule['tab'],
        'open_schedule' => 1,
    ] ) )
    : '';
?>

<div class="wrap mmi-page">
    <div class="mmi-header<?php echo $_mmi_compact ? ' mmi-header--compact' : ''; ?>">
        <h1><span class="dashicons dashicons-database-import"></span> Data Pipeline</h1>
        <?php if ( $_mmi_compact ) { $_mmi_render_tabs(); } ?>
        <?php if ( class_exists( 'MMI_License_UI' ) ) : ?>
            <div class="mmi-header-actions">
                <?php echo MMI_License_UI::render_header_badge( 'mmi-data-pipeline' ); // phpcs:ignore WordPress.Security.EscapeOutput -- render_header_badge() escapes the badge HTML it builds ?>
                <?php if ( $_mmi_next_schedule ) : ?>
                    <a href="<?php echo esc_url( $_mmi_next_schedule_url ); ?>" class="button mmi-action-btn" id="mmi-next-schedule-link">
                        <span class="dashicons dashicons-clock"></span>
                        Next run: <?php echo esc_html( $_mmi_next_schedule['label'] ); ?> — <?php echo esc_html( $_mmi_next_schedule['process'] ); ?>
                    </a>
                <?php endif; ?>
            </div>
        <?php elseif ( $_mmi_next_schedule ) : ?>
            <div class="mmi-header-actions">
                <a href="<?php echo esc_url( $_mmi_next_schedule_url ); ?>" class="button mmi-action-btn" id="mmi-next-schedule-link">
                    <span class="dashicons dashicons-clock"></span>
                    Next run: <?php echo esc_html( $_mmi_next_schedule['label'] ); ?> — <?php echo esc_html( $_mmi_next_schedule['process'] ); ?>
                </a>
            </div>
        <?php endif; ?>
        <?php if ( ! $_mmi_compact ) : ?>
        <p class="mmi-header-description">Unified product data workflow — import from supplier feeds or export your catalog, with profiles and a live preview for both directions</p>
        <?php if ( class_exists( 'MMI_Feature_Gate' ) ) { MMI_Feature_Gate::render_works_with( 'mmi-data-pipeline' ); } ?>
        <?php endif; ?>
        <?php
        $_mmi_no_sale = function_exists( 'mmi_canonical_candidates_nothing_on_sale_counts' ) ? mmi_canonical_candidates_nothing_on_sale_counts()['count'] : 0;
        // Stored grades only; a stale one is worked out in the background.
        \MannMade\DataPipeline\Workbench\Rule_Efficacy::refresh_later_if_stale();
        $_mmi_rule_alerts = \MannMade\DataPipeline\Workbench\Rule_Efficacy::alerts();
        $_mmi_notice_chip = null;
        if ( $_mmi_pipeline_errors ) {
            $_mmi_chip_errs   = array_values( $_mmi_pipeline_errors );
            $_mmi_chip_failed = array_filter( $_mmi_chip_errs, static fn( $e ) => empty( $e['partial'] ) );
            if ( count( $_mmi_chip_errs ) > 1 ) {
                $_mmi_chip_text = sprintf( 'Pipeline: %d problems', count( $_mmi_chip_errs ) );
            } else {
                $_mmi_chip_one  = $_mmi_chip_errs[0];
                $_mmi_chip_n    = (int) ( $_mmi_chip_one['counts']['errors'] ?? 0 );
                $_mmi_chip_text = ( ( $_mmi_chip_one['kind'] ?? '' ) === 'fetch' ? 'Fetch' : 'Import' ) . ': '
                    . ( ! empty( $_mmi_chip_one['partial'] ) && $_mmi_chip_n ? sprintf( '%s record%s skipped', number_format( $_mmi_chip_n ), 1 === $_mmi_chip_n ? '' : 's' ) : 'failed' );
            }
            $_mmi_notice_chip = [
                'text'  => $_mmi_chip_text,
                'class' => $_mmi_chip_failed ? 'error' : 'warning',
                'title' => implode( "\n", array_map( static fn( $e ) => (string) ( $e['process'] ?? 'Pipeline Process' ), $_mmi_chip_errs ) ),
            ];
        }
        if ( $_mmi_no_sale || $_mmi_rule_alerts || $_mmi_notice_chip ) : ?>
            <div class="mmi-header-alerts">
                <?php if ( $_mmi_notice_chip ) : ?>
                <button type="button" class="mmi-badge <?php echo esc_attr( $_mmi_notice_chip['class'] ); ?> mmi-process-notice-chip" aria-expanded="false" aria-controls="mmi-process-notices"
                        title="<?php echo esc_attr( $_mmi_notice_chip['title'] ); ?>"><?php echo esc_html( $_mmi_notice_chip['text'] ); ?></button>
                <?php endif; ?>
                <?php if ( $_mmi_no_sale ) : ?>
                <a class="mmi-badge warning" href="<?php echo esc_url( mmi_canonical_candidates_nothing_on_sale_url() ); ?>"
                   title="<?php esc_attr_e( 'Linked duplicates whose canonical listing is out of stock: customers can buy none of their listings', 'mmi-data-pipeline' ); ?>"><?php echo esc_html( 'Duplicates: ' . mmi_canonical_candidates_nothing_on_sale_label( $_mmi_no_sale ) ); ?></a>
                <?php endif; ?>
                <?php if ( $_mmi_rule_alerts ) : ?>
                <a class="mmi-badge warning" id="mmi-rule-efficacy-alert"
                   href="<?php echo esc_url( admin_url( 'admin.php?page=mmi-data-pipeline&pipeline_tab=workbench&wb_sec=standing' ) ); ?>"
                   title="<?php echo esc_attr( implode( "\n", array_map( static fn( $a ) => $a['name'] . ': ' . $a['text'], $_mmi_rule_alerts ) ) ); ?>"><?php
                    echo esc_html( 'Rules: ' . count( $_mmi_rule_alerts ) . ( count( $_mmi_rule_alerts ) === 1 ? ' needs' : ' need' ) . ' a look' );
                ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="wp-header-end"></div>

    <?php
    // Panel hides only when a paid license (direct or a bundle like MMI
    // Suite) covers this plugin — this plugin's own leftover trial entry
    // must not keep it on screen once a real key is active.
    $_mmi_pipeline_paid = function_exists( 'mmi_has_paid_license' )
        ? mmi_has_paid_license( 'mmi-data-pipeline' )
        : ( function_exists( 'mmi_is_licensed' ) && mmi_is_licensed( 'mmi-data-pipeline' ) && ! mmi_is_trial_active( 'mmi-data-pipeline' ) );
    ?>
    <?php if ( class_exists( 'MMI_License_UI' ) && ! $_mmi_pipeline_paid ) : ?>
        <?php MMI_License_UI::render_panel( 'mmi-data-pipeline', 'Data Pipeline' ); ?>
    <?php endif; ?>

    <?php
    // Each notice says what happened and offers the tool to investigate it:
    // a partial import opens Run Insights for that run (which records failed,
    // why, and which products are involved); a fetch failure opens that
    // source's preview (file age + Fetch Now). A run where most records
    // imported is a warning, not an error. Dismiss clears the stored notice;
    // it comes back when a fetch fails again, or an import fails on
    // different records.
    if ( $_mmi_pipeline_errors ) {
        echo '<div class="mmi-process-notices" id="mmi-process-notices" hidden>';
    }
    foreach ( $_mmi_pipeline_errors as $_mmi_err_key => $_mmi_err ) :
        $_mmi_err_kind    = $_mmi_err['kind'] ?? 'global';
        $_mmi_err_partial = ! empty( $_mmi_err['partial'] );
        $_mmi_err_counts  = $_mmi_err['counts'] ?? null;
        $_mmi_err_time    = ! empty( $_mmi_err['time'] ) ? mysql2date( 'M j \a\t g:i a', $_mmi_err['time'] ) : '';
        $_mmi_insights_url = ! empty( $_mmi_err['history_id'] )
            ? admin_url( 'admin.php?' . http_build_query( [ 'page' => 'mmi-data-pipeline', 'pipeline_tab' => 'import', 'run_insights' => (int) $_mmi_err['history_id'] ] ) )
            : '';
    ?>
        <?php // The notices are .inline, or WordPress's common.js moves them out of their box, above the page. ?>
        <div class="notice <?php echo $_mmi_err_partial ? 'notice-warning' : 'notice-error'; ?> inline mmi-process-notice" data-error-key="<?php echo esc_attr( $_mmi_err_key ); ?>">
            <p>
                <strong><?php echo esc_html( $_mmi_err['process'] ?? 'Pipeline Process' ); ?></strong>
                <?php if ( $_mmi_err_partial && $_mmi_err_counts ) : ?>
                    finished, but <?php echo esc_html( number_format( $_mmi_err_counts['errors'] ) ); ?> record<?php echo 1 === $_mmi_err_counts['errors'] ? ' was' : 's were'; ?> skipped because of errors.
                    Every other record was processed: <?php echo esc_html( number_format( $_mmi_err_counts['imported'] ) ); ?> created,
                    <?php echo esc_html( number_format( $_mmi_err_counts['updated'] ) ); ?> updated,
                    <?php echo esc_html( number_format( $_mmi_err_counts['skipped'] ) ); ?> unchanged or skipped.
                <?php elseif ( ! empty( $_mmi_err['unreachable'] ) ) : ?>
                    <span title="<?php echo esc_attr( $_mmi_err['message'] ?? '' ); ?>">didn't finish: <?php echo esc_html( $_mmi_err['supplier_name'] ); ?> took too long to answer or couldn't be reached.</span>
                <?php else : ?>
                    failed &mdash; <?php echo esc_html( $_mmi_err['message'] ?? 'Unknown error' ); ?>
                <?php endif; ?>
                <?php if ( ! empty( $_mmi_err['data_from'] ) ) : ?>
                    Its last complete data, from <?php echo esc_html( mysql2date( 'M j \a\t g:i a', $_mmi_err['data_from'] ) ); ?>, is still in use.
                <?php endif; ?>
                <?php if ( ! empty( $_mmi_err['next_try'] ) && $_mmi_err['next_try'] > time() ) : ?>
                    Next try in <?php echo esc_html( human_time_diff( $_mmi_err['next_try'] ) ); ?>.
                <?php endif; ?>
                <?php if ( $_mmi_err_time ) : ?>
                    <em>(<?php echo esc_html( $_mmi_err_time ); ?>)</em>
                <?php endif; ?>
            </p>
            <?php if ( ! empty( $_mmi_err['reasons'] ) ) : ?>
                <ul class="mmi-process-notice-reasons">
                    <?php foreach ( $_mmi_err['reasons'] as $_mmi_reason ) : ?>
                        <li><?php echo esc_html( $_mmi_reason['reason'] ); ?> <span class="mmi-process-notice-count">&times;<?php echo esc_html( number_format( $_mmi_reason['count'] ) ); ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="mmi-process-notice-actions">
                <?php if ( $_mmi_insights_url ) : ?>
                    <a href="<?php echo esc_url( $_mmi_insights_url ); ?>" class="button button-primary mmi-action-btn mmi-run-insights-open" data-history-id="<?php echo esc_attr( (int) $_mmi_err['history_id'] ); ?>">
                        <span class="dashicons dashicons-search"></span> Investigate <?php echo $_mmi_err_partial ? 'failed records' : 'this run'; ?>
                    </a>
                <?php elseif ( 'fetch' === $_mmi_err_kind ) : ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?' . http_build_query( [ 'page' => 'mmi-data-pipeline', 'pipeline_tab' => 'import', 'source_preview' => $_mmi_err['supplier_id'] ] ) ) ); ?>"
                       class="button button-primary mmi-action-btn mmi-source-preview-open" data-supplier="<?php echo esc_attr( $_mmi_err['supplier_id'] ); ?>" data-supplier-name="<?php echo esc_attr( $_mmi_err['supplier_name'] ); ?>">
                        <span class="dashicons dashicons-visibility"></span> Check source data
                    </a>
                <?php endif; ?>
                <button type="button" class="button mmi-action-btn mmi-process-notice-dismiss" data-error-key="<?php echo esc_attr( $_mmi_err_key ); ?>">Dismiss</button>
            </p>
        </div>
    <?php endforeach; ?>
    <?php if ( $_mmi_pipeline_errors ) { echo '</div>'; } ?>

    <?php if ( ! $_mmi_compact ) { $_mmi_render_tabs(); } ?>

    <?php
    switch ( $_mmi_current_tab ) {
        case 'export':
            include __DIR__ . '/tab-export.php';
            break;
        case 'workbench':
            include __DIR__ . '/tab-workbench.php';
            break;
        case 'import':
        default:
            include __DIR__ . '/tab-pipeline.php';
            break;
    }
    ?>

    <?php include __DIR__ . '/partials/modal-run-insights.php'; ?>
</div><!-- .wrap -->
