<?php
/**
 * Import tab — Content import: adds a Content export package to this site (MMI_Content_Import). Folded until there is one.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="mmi-process-section mmi-collapsible-section<?php echo MMI_Content_Import::current() ? '' : ' collapsed'; ?>" data-section="content-import" id="mmi-content-import">
    <div class="mmi-section-header mmi-process-section-header-row mmi-section-clickable">
        <div>
            <h3 class="mmi-process-section-header">
                <span class="dashicons dashicons-admin-page"></span>
                Content import
                <span class="mmi-collapse-toggle">
                    <span class="dashicons dashicons-arrow-down-alt2"></span>
                </span>
            </h3>
            <p class="mmi-process-section-description">Adds the pages, templates and menus of a Content export package to this site. You see what will be added or changed first, nothing is deleted, and Undo takes it back for <?php echo (int) MMI_Content_Import::KEEP_DAYS; ?> days.</p>
        </div>
    </div>
    <div class="mmi-section-content">
        <p class="mmi-job-notice" role="status" hidden></p>
        <div class="mmi-job-state">
            <?php echo MMI_Content_Transfer_Admin::render_import(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in content-import-state.php ?>
        </div>
    </div>
</div>
