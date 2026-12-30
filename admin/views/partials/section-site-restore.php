<?php
/**
 * Restore section: put a package from Site export in this site's place (MMI_Site_Restore_Admin). On the Export tab, and
 * on the page shown without a license.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="mmi-process-section" data-section="site-restore" id="mmi-site-restore">
    <div class="mmi-section-header mmi-process-section-header-row">
        <div>
            <h3 class="mmi-process-section-header">
                <span class="dashicons dashicons-backup"></span>
                Restore a site
            </h3>
            <p class="mmi-process-section-description">Puts a Site export package in this site's place: its pages, settings, users, plugins, theme and files. Your site keeps running until the last second, and Undo brings it back for <?php echo (int) MMI_Site_Restore::KEEP_DAYS; ?> days.</p>
        </div>
    </div>
    <div class="mmi-section-content">
        <p class="mmi-site-restore-notice" role="status" hidden></p>
        <div class="mmi-site-restore-state">
            <?php echo MMI_Site_Restore_Admin::render(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in site-restore-state.php ?>
        </div>
    </div>
</div>
