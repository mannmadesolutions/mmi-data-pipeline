<?php
/**
 * What the Content import section shows for the state an import is in. Rendered by MMI_Content_Transfer_Admin.
 *
 * @var array $data job: MMI_Content_Import|null, status, rows: the plan
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$mmi_job    = $data['job'];
$mmi_status = $data['status'];
$mmi_from   = $mmi_job ? (string) ( $mmi_job->get( 'manifest' )['site']['url'] ?? '' ) : '';
$mmi_bar    = static function ( float $share ): void {
    echo '<div class="mmi-progress-track"><progress class="mmi-job-bar" max="100" value="' . (int) round( 100 * $share ) . '"></progress></div>';
};
?>
<div data-status="<?php echo esc_attr( $mmi_status ); ?>" data-received="<?php echo $mmi_job ? (int) $mmi_job->received() : 0; ?>">
<?php if ( $mmi_status === 'none' ) : ?>
    <p><label for="mmi-content-import-file">The ZIP file from Content export on the other site:</label></p>
    <p><input type="file" id="mmi-content-import-file" accept=".zip,application/zip"></p>

<?php elseif ( $mmi_status === 'receiving' ) : ?>
    <p><strong>Uploading the package</strong> <span class="mmi-job-size"><?php echo esc_html( ( size_format( $mmi_job->received(), 1 ) ?: '0 B' ) . ' of ' . size_format( (int) $mmi_job->get( 'total' ), 1 ) ); ?></span></p>
    <?php $mmi_bar( $mmi_job->get( 'total' ) ? $mmi_job->received() / $mmi_job->get( 'total' ) : 0 ); ?>
    <p class="mmi-job-row mmi-job-resume" hidden>
        <label for="mmi-content-import-file">It stopped part-way. Choose the same file to go on:</label>
        <input type="file" id="mmi-content-import-file" accept=".zip,application/zip">
    </p>
    <p><button type="button" class="button" data-do="clear">Cancel</button></p>

<?php elseif ( $mmi_status === 'running' ) : ?>
    <p><strong><?php echo esc_html( $mmi_job->where() ); ?></strong></p>
    <?php $mmi_bar( (float) $mmi_job->get( 'share' ) ); ?>
    <p>Keep this page open. If it closes, come back and go on from here.</p>
    <p class="mmi-job-row">
        <button type="button" class="button button-primary mmi-job-resume" data-do="step" hidden>Go on</button>
        <?php if ( ! $mmi_job->get( 'started' ) ) : ?>
            <button type="button" class="button" data-do="clear">Cancel</button>
        <?php endif; ?>
    </p>

<?php elseif ( $mmi_status === 'refused' ) : ?>
    <p><strong>This can't be brought in.</strong> <?php echo esc_html( $mmi_job->get( 'error' ) ); ?></p>
    <p><button type="button" class="button" data-do="clear">Choose another package</button></p>

<?php elseif ( $mmi_status === 'checked' ) : ?>
    <?php
    $mmi_plan   = MMI_Content_Transfer_Admin::plan( $data['rows'] );
    $mmi_counts = $mmi_plan['counts'];
    $mmi_styles = (array) $mmi_job->get( 'styles' ) + [ 'add' => [], 'differ' => [] ];
    $mmi_nothing = ! $mmi_counts['add'] && ! $mmi_counts['update'] && ! $mmi_counts['files'] && ! $mmi_counts['terms'] && ! $mmi_styles['add'];
    ?>
    <p>From <strong><?php echo esc_html( $mmi_from ); ?></strong><?php echo esc_html( ', made ' . wp_date( 'M j, Y g:i a', (int) strtotime( (string) ( $mmi_job->get( 'manifest' )['made'] ?? '' ) ) ) ); ?>.
        <?php if ( $mmi_nothing ) : ?>
            <strong>Everything in it is already here, and the same.</strong>
        <?php else : ?>
            <strong><?php echo esc_html( sprintf( '%d to add, %d to change, %d already the same.', $mmi_counts['add'], $mmi_counts['update'], $mmi_counts['same'] ) ); ?></strong>
            <?php echo esc_html( sprintf( 'Also new here: %1$s, %2$s.', sprintf( _n( '%d image or file', '%d images and files', $mmi_counts['files'], 'mmi-data-pipeline' ), $mmi_counts['files'] ), sprintf( _n( '%d category or other term', '%d categories, tags and other terms', $mmi_counts['terms'], 'mmi-data-pipeline' ), $mmi_counts['terms'] ) ) ); ?>
        <?php endif; ?>
    </p>
    <?php if ( $mmi_plan['listed'] ) : ?>
        <div class="mmi-table-scroll-wrapper">
            <table class="mmi-uniform-table">
                <thead>
                    <tr>
                        <th>Content</th>
                        <th>Type</th>
                        <th>On this site</th>
                        <th>What to do</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $mmi_plan['listed'] as $mmi_row ) : ?>
                        <?php $mmi_type = $mmi_row['kind'] === 'menu' ? 'Menu' : ( get_post_type_object( $mmi_row['type'] )->labels->singular_name ?? $mmi_row['type'] ); ?>
                        <tr>
                            <td><?php echo esc_html( $mmi_row['title'] ?: '(no title)' ); ?> <span class="mmi-content-path"><?php echo esc_html( $mmi_row['path'] !== '' ? '/' . $mmi_row['path'] : '' ); ?></span></td>
                            <td><?php echo esc_html( $mmi_type ); ?></td>
                            <td>
                                <?php if ( $mmi_row['do'] === 'add' ) : ?>
                                    Not here yet
                                <?php else : ?>
                                    <?php echo esc_html( $mmi_row['how'] === 'path' ? ( $mmi_row['kind'] === 'menu' ? 'A menu with this name is here' : 'A page is at this address' ) : 'Came from there before' ); ?>.
                                    Changes: <?php echo esc_html( MMI_Content_Transfer_Admin::changes( $mmi_row['changes'] ) ); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <select data-row="<?php echo esc_attr( $mmi_row['kind'] . '-' . $mmi_row['id'] ); ?>" aria-label="What to do with <?php echo esc_attr( $mmi_row['title'] ); ?>">
                                    <?php if ( $mmi_row['do'] === 'update' ) : ?>
                                        <option value="update">Replace what is here</option>
                                        <?php if ( $mmi_row['how'] === 'path' ) : ?>
                                            <option value="add">Add beside it</option>
                                        <?php endif; ?>
                                    <?php else : ?>
                                        <option value="add">Add</option>
                                    <?php endif; ?>
                                    <option value="skip">Leave out</option>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ( $mmi_plan['more'] ) : ?>
            <p class="mmi-job-size"><?php echo esc_html( sprintf( 'And %s more: added if they aren\'t here, replaced if they are.', number_format_i18n( $mmi_plan['more'] ) ) ); ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <ul class="mmi-job-notes">
        <?php foreach ( $mmi_plan['left'] as $mmi_left ) : ?>
            <li>Can't come along. <?php echo esc_html( $mmi_left ); ?></li>
        <?php endforeach; ?>
        <?php if ( $mmi_job->get( 'gone' ) ) : ?>
            <li>Linked to, but neither in the package nor on this site: <?php echo esc_html( MMI_Site_Package::list_of( $mmi_job->get( 'gone' ) ) ); ?>.</li>
        <?php endif; ?>
        <?php if ( ( $mmi_job->get( 'manifest' )['theme'] ?? '' ) === 'bricks' && get_template() !== 'bricks' ) : ?>
            <li>These pages were made with Bricks, and this site's theme isn't Bricks: they come in, but show empty until it is.</li>
        <?php endif; ?>
    </ul>
    <?php if ( $mmi_styles['add'] || $mmi_styles['differ'] ) : ?>
        <p class="mmi-job-row">
            <label for="mmi-content-styles"><?php echo esc_html( sprintf( 'Bricks classes, colors and variables: %d to add, %d that differ from this site\'s.', array_sum( $mmi_styles['add'] ), array_sum( $mmi_styles['differ'] ) ) ); ?></label>
            <select id="mmi-content-styles">
                <option value="missing">Add what is missing, keep mine</option>
                <?php if ( $mmi_styles['differ'] ) : ?>
                    <option value="all">Add, and replace mine where they differ</option>
                <?php endif; ?>
                <option value="none">Leave them out</option>
            </select>
        </p>
    <?php endif; ?>
    <p class="mmi-job-row">
        <?php if ( ! $mmi_nothing || $mmi_styles['differ'] ) : ?>
            <button type="button" class="button button-primary" data-do="start">Import</button>
        <?php endif; ?>
        <button type="button" class="button" data-do="clear"><?php echo $mmi_nothing ? 'Close' : 'Cancel'; ?></button>
    </p>

<?php elseif ( $mmi_status === 'done' ) : ?>
    <?php $mmi_counts = MMI_Content_Transfer_Admin::plan( $data['rows'] )['counts']; ?>
    <?php if ( $mmi_job->get( 'error' ) ) : ?>
        <p><strong>The import stopped part-way.</strong> <?php echo esc_html( $mmi_job->get( 'error' ) ); ?> Undo takes back what it did so far.</p>
    <?php else : ?>
        <p><strong><?php echo esc_html( sprintf( '%d added, %d changed, %d left as they were.', $mmi_counts['add'], $mmi_counts['update'], $mmi_counts['same'] ) ); ?></strong></p>
    <?php endif; ?>
    <ul class="mmi-job-notes">
        <?php foreach ( (array) $mmi_job->get( 'notes' ) as $mmi_note ) : ?>
            <li><?php echo esc_html( $mmi_note ); ?></li>
        <?php endforeach; ?>
    </ul>
    <p class="mmi-job-row">
        <button type="button" class="button" data-do="undo" data-ask="Click again to take it all back">Undo the import</button>
        <button type="button" class="button" data-do="clear" data-ask="Click again: Undo is gone then">Keep it</button>
        <span class="mmi-job-size"><?php echo esc_html( sprintf( 'Undo works until %s.', wp_date( 'M j, Y', (int) $mmi_job->get( 'finished' ) + MMI_Content_Import::KEEP_DAYS * DAY_IN_SECONDS ) ) ); ?></span>
    </p>

<?php elseif ( $mmi_status === 'undoing' ) : ?>
    <p><strong>Taking the import back</strong></p>
    <?php $mmi_bar( (float) $mmi_job->get( 'share' ) ); ?>
    <p><button type="button" class="button button-primary mmi-job-resume" data-do="undo" hidden>Go on</button></p>

<?php else : // undone ?>
    <p><strong>The import is taken back.</strong>
        <?php if ( $mmi_job->get( 'stayed' ) ) : ?>
            Someone worked on these since, so they were left as they are: <?php echo esc_html( MMI_Site_Package::list_of( $mmi_job->get( 'stayed' ) ) ); ?>.
        <?php endif; ?>
    </p>
    <p><button type="button" class="button" data-do="clear">Close</button></p>
<?php endif; ?>
</div>
