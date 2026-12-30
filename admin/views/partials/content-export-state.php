<?php
/**
 * The packages of the Content export section, and the one being made. Rendered by MMI_Content_Transfer_Admin.
 *
 * @var array $data jobs: MMI_Content_Export[], running: MMI_Content_Export|null
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div data-status="<?php echo $data['running'] ? 'running' : 'none'; ?>">
<?php if ( $data['running'] ) : ?>
    <p><strong><?php echo esc_html( $data['running']->where() ); ?></strong></p>
    <div class="mmi-progress-track"><progress class="mmi-job-bar" max="100" value="<?php echo (int) round( 100 * $data['running']->get( 'share' ) ); ?>"></progress></div>
    <p class="mmi-job-row">
        <button type="button" class="button button-primary mmi-job-resume" data-do="step" hidden>Go on</button>
        <button type="button" class="button" data-do="clear">Cancel</button>
        <span class="mmi-job-size">Keep this page open.</span>
    </p>
<?php endif; ?>
<?php $mmi_ready = array_filter( $data['jobs'], fn( $job ) => $job->get( 'status' ) !== 'running' ); ?>
<?php if ( $mmi_ready ) : ?>
    <div class="mmi-table-scroll-wrapper">
        <table class="mmi-uniform-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Made</th>
                    <th>Holds</th>
                    <th>Size</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $mmi_ready as $mmi_job ) : ?>
                    <tr>
                        <td><code><?php echo esc_html( substr( $mmi_job->get( 'id' ), -6 ) ); ?></code></td>
                        <td><?php echo esc_html( wp_date( 'M j, Y g:i a', (int) $mmi_job->get( 'created' ) ) ); ?></td>
                        <td>
                            <?php echo esc_html( $mmi_job->get( 'status' ) === 'failed' ? 'It stopped: ' . $mmi_job->get( 'error' ) : MMI_Content_Transfer_Admin::holds( (array) $mmi_job->get( 'counts' ) ) ); ?>
                            <?php foreach ( (array) $mmi_job->get( 'notes' ) as $mmi_note ) : ?>
                                <br><span class="mmi-job-size"><?php echo esc_html( $mmi_note ); ?></span>
                            <?php endforeach; ?>
                        </td>
                        <td><?php echo esc_html( $mmi_job->get( 'size' ) ? size_format( (int) $mmi_job->get( 'size' ), 1 ) : '–' ); ?></td>
                        <td>
                            <span class="mmi-job-row">
                                <?php if ( $mmi_job->get( 'status' ) === 'done' ) : ?>
                                    <a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'action' => MMI_Content_Transfer_Admin::EXPORT, 'job' => $mmi_job->get( 'id' ) ], admin_url( 'admin-post.php' ) ), MMI_Content_Transfer_Admin::EXPORT ) ); ?>">Download</a>
                                <?php endif; ?>
                                <button type="button" class="button" data-do="remove" data-job="<?php echo esc_attr( $mmi_job->get( 'id' ) ); ?>" data-ask="Click again to delete">Delete</button>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="mmi-job-size">Packages are deleted after <?php echo (int) MMI_Content_Export::KEEP_DAYS; ?> days.</p>
<?php endif; ?>
</div>
