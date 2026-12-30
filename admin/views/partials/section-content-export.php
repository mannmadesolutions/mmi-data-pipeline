<?php
/**
 * Export tab — Content export: chosen pages, templates and menus with what they use, in one ZIP for another site
 * (MMI_Content_Export).
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$mmi_types = [];
foreach ( MMI_Content_Records::types() as $mmi_type => $mmi_label ) {
    $mmi_count = array_sum( array_intersect_key( (array) wp_count_posts( $mmi_type ), array_flip( MMI_Content_Export::STATUSES ) ) );
    if ( $mmi_count ) {
        $mmi_types[ $mmi_type ] = [ $mmi_label, $mmi_count ];
    }
}
$mmi_menus = wp_get_nav_menus();
?>
<div class="mmi-process-section" data-section="content-export" id="mmi-content-export">
    <div class="mmi-section-header mmi-process-section-header-row">
        <div>
            <h3 class="mmi-process-section-header">
                <span class="dashicons dashicons-admin-page"></span>
                Content export
            </h3>
            <p class="mmi-process-section-description">Pages, posts, templates and menus in one ZIP, to add to another site without replacing it. The images, templates, fonts, categories and Bricks classes they use come along. On the other site: Import, Content import.</p>
        </div>
        <div>
            <button type="button" class="button button-primary" data-do="start">Export content</button>
        </div>
    </div>
    <div class="mmi-section-content">
        <p class="mmi-job-notice" role="status" hidden></p>
        <div class="mmi-table-scroll-wrapper">
            <table class="mmi-uniform-table" id="mmi-content-types">
                <thead>
                    <tr>
                        <th>Export</th>
                        <th>Content</th>
                        <th>Items</th>
                        <th>Which</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $mmi_types as $mmi_type => [ $mmi_label, $mmi_count ] ) : ?>
                        <tr data-type="<?php echo esc_attr( $mmi_type ); ?>">
                            <td><input type="checkbox" id="mmi-content-<?php echo esc_attr( $mmi_type ); ?>"></td>
                            <td><label for="mmi-content-<?php echo esc_attr( $mmi_type ); ?>"><?php echo esc_html( $mmi_label ); ?></label></td>
                            <td><?php echo esc_html( number_format_i18n( $mmi_count ) ); ?></td>
                            <td>
                                <select aria-label="Which <?php echo esc_attr( $mmi_label ); ?>">
                                    <option value="all">All of them</option>
                                    <option value="some">Only those I choose</option>
                                </select>
                                <div class="mmi-content-pick" hidden>
                                    <input type="search" placeholder="Search by title" aria-label="Search <?php echo esc_attr( $mmi_label ); ?>">
                                    <ul></ul>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="mmi-content-options">
            <?php if ( $mmi_menus ) : ?>
                <h4>Menus</h4>
                <div class="mmi-content-boxes">
                    <?php foreach ( $mmi_menus as $mmi_menu ) : ?>
                        <label><input type="checkbox" name="menu" value="<?php echo (int) $mmi_menu->term_id; ?>"> <?php echo esc_html( $mmi_menu->name ); ?></label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <details>
                <summary>All categories, tags and other terms of a kind (those your pages use come along by themselves)</summary>
                <div class="mmi-content-boxes">
                    <?php foreach ( MMI_Content_Records::taxonomies() as $mmi_taxonomy => $mmi_label ) : ?>
                        <label><input type="checkbox" name="taxonomy" value="<?php echo esc_attr( $mmi_taxonomy ); ?>"> <?php echo esc_html( $mmi_label ); ?></label>
                    <?php endforeach; ?>
                </div>
            </details>
            <h4>Also pack</h4>
            <label><input type="checkbox" name="media" checked> The images and files they use</label>
            <?php if ( get_option( MMI_Content_Styles::THEME ) ) : ?>
                <label><input type="checkbox" name="theme"> Bricks theme styles, which can change the look of the other site's own pages</label>
            <?php endif; ?>
        </div>
        <div class="mmi-job-state">
            <?php echo MMI_Content_Transfer_Admin::render_export(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in content-export-state.php ?>
        </div>
    </div>
</div>
