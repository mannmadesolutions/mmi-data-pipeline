<?php
/**
 * What the Restore section shows for the state a restore is in. Rendered by MMI_Site_Restore_Admin::render().
 *
 * @var MMI_Site_Restore|null $restore
 * @var string                $status none|receiving|locked|refused|checked|running|done|undone|failed
 * @var array                 $data   just, site, received, packages
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$mmi_from = $restore ? (string) ( $restore->get( 'manifest' )['site']['url'] ?? '' ) : '';
$mmi_made = $restore ? (string) ( $restore->get( 'manifest' )['made'] ?? '' ) : '';
$mmi_bar  = static function ( float $share ): void {
    ?>
    <div class="mmi-progress-track"><progress class="mmi-job-bar" max="100" value="<?php echo (int) round( 100 * $share ); ?>"></progress></div>
    <?php
};
$mmi_notes = static function ( array $notes ): void {
    foreach ( $notes as $note ) {
        echo '<li>' . esc_html( $note ) . '</li>';
    }
};
?>
<div data-status="<?php echo esc_attr( $status ); ?>" data-from="<?php echo esc_attr( $restore ? $restore->get( 'from' ) : '' ); ?>" data-received="<?php echo (int) $data['received']; ?>" data-total="<?php echo (int) ( $restore ? $restore->get( 'total' ) : 0 ); ?>" data-marks="<?php echo esc_attr( implode( ' ', $restore ? (array) $restore->get( 'marks' ) : [] ) ); ?>">
<?php if ( $status === 'none' ) : ?>
    <div class="mmi-job-ways">
        <div>
            <h4><label for="mmi-site-restore-file">Upload a package</label></h4>
            <p>The ZIP file you were given. If there are several, choose them all together. They are sent in small parts, so your host's upload limit doesn't matter.</p>
            <input type="file" id="mmi-site-restore-file" accept=".zip,application/zip" multiple>
        </div>
        <div>
            <h4><label for="mmi-site-restore-link">Paste a download link</label></h4>
            <p>This site fetches the package from the old one. You don't have to download it.</p>
            <span class="mmi-job-row">
                <input type="url" id="mmi-site-restore-link" placeholder="https://…/wp-admin/admin-post.php?action=…" autocomplete="off">
                <button type="button" class="button" data-do="link">Fetch</button>
            </span>
        </div>
        <?php if ( $data['packages'] ) : ?>
            <div>
                <h4><label for="mmi-site-restore-own">Use one made on this server</label></h4>
                <p>A package from Site export above.</p>
                <span class="mmi-job-row">
                    <select id="mmi-site-restore-own">
                        <?php foreach ( $data['packages'] as $id => $package ) : ?>
                            <option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $package['label'] ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="button" data-do="own">Check it</button>
                </span>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ( $status === 'receiving' ) : ?>
    <?php if ( $data['received'] || ! $restore->get( 'zips' ) ) : ?>
        <p><strong><?php echo $restore->get( 'from' ) === 'link' ? 'Fetching the package from the old site' : 'Uploading the package'; ?></strong>
            <span class="mmi-job-size"><?php echo esc_html( size_format( $data['received'], 1 ) ?: '0 B' ); ?><?php echo $restore->get( 'total' ) ? esc_html( ' of ' . size_format( (int) $restore->get( 'total' ), 1 ) ) : ''; ?></span></p>
        <?php $mmi_bar( $restore->get( 'total' ) ? $data['received'] / $restore->get( 'total' ) : 0 ); ?>
    <?php endif; ?>
    <?php if ( $restore->get( 'zips' ) ) : ?>
        <p><?php echo esc_html( sprintf( 'File %d is here already. %s', max( array_keys( $restore->get( 'zips' ) ) ), $restore->missing() ) ); ?></p>
    <?php endif; ?>
    <p class="mmi-job-row mmi-job-resume" hidden>
        <?php if ( $restore->get( 'from' ) === 'link' ) : ?>
            <button type="button" class="button button-primary" data-do="fetch">Go on</button>
        <?php else : ?>
            <label for="mmi-site-restore-file"><?php echo $restore->get( 'zips' ) ? 'Choose the files again to go on. Those that are here aren\'t sent twice:' : 'It stopped part-way. Choose the same file to go on:'; ?></label>
            <input type="file" id="mmi-site-restore-file" accept=".zip,application/zip" multiple>
        <?php endif; ?>
    </p>
    <p><button type="button" class="button" data-do="clear">Cancel</button></p>

<?php elseif ( $status === 'locked' ) : ?>
    <p><strong>This package is locked with a password.</strong> Whoever made it has it; it isn't in the package or on the old site.</p>
    <p class="mmi-job-row">
        <label for="mmi-site-restore-password">Password</label>
        <input type="password" id="mmi-site-restore-password" autocomplete="off">
        <button type="button" class="button button-primary" data-do="unlock">Open it</button>
        <button type="button" class="button" data-do="clear">Cancel</button>
    </p>

<?php elseif ( in_array( $status, [ 'refused', 'checked' ], true ) ) : ?>
    <?php if ( $mmi_from !== '' ) : ?>
        <p>A copy of <strong><?php echo esc_html( $mmi_from ); ?></strong><?php echo $mmi_made !== '' ? esc_html( ', made ' . wp_date( 'M j, Y g:i a', (int) strtotime( $mmi_made ) ) ) : ''; ?>.</p>
    <?php endif; ?>
    <ul class="mmi-site-restore-checks">
        <?php foreach ( $restore->get( 'checks' ) as [ $level, $text ] ) : ?>
            <li class="is-<?php echo esc_attr( $level ); ?>"><span class="mmi-badge <?php echo esc_attr( [ 'ok' => 'success', 'warn' => 'warning', 'stop' => 'error' ][ $level ] ); ?>"><?php echo esc_html( [ 'ok' => 'OK', 'warn' => 'Note', 'stop' => 'Can\'t restore' ][ $level ] ); ?></span> <?php echo esc_html( $text ); ?></li>
        <?php endforeach; ?>
    </ul>
    <?php if ( $status === 'checked' ) : ?>
        <?php $mmi_stays = array_intersect_key( [ 'plugins' => 'plugins', 'themes' => 'themes', 'uploads' => 'uploaded files' ], array_flip( (array) ( $restore->get( 'manifest' )['left_out']['parts'] ?? [] ) ) ); ?>
        <p><strong>Everything on <?php echo esc_html( $data['site'] ); ?> will be replaced:</strong> its <?php echo esc_html( wp_sprintf( '%l', array_diff_key( [ 'pages', 'settings', 'users', 'orders', 'plugins' => 'plugins', 'themes' => 'theme', 'uploads' => 'files' ], $mmi_stays ) ) ); ?>.<?php echo $mmi_stays ? esc_html( ' Its ' . wp_sprintf( '%l', $mmi_stays ) . ' stay.' ) : ''; ?> For <?php echo (int) MMI_Site_Restore::KEEP_DAYS; ?> days you can undo it. You stay signed in, as <?php echo esc_html( wp_get_current_user()->user_login ); ?> with the password you use now.</p>
        <p class="mmi-job-row">
            <label for="mmi-site-restore-confirm">Type <code><?php echo esc_html( $data['site'] ); ?></code> to confirm</label>
            <input type="text" id="mmi-site-restore-confirm" autocomplete="off" spellcheck="false">
            <button type="button" class="button button-primary" data-do="start">Restore this package</button>
            <button type="button" class="button" data-do="clear">Cancel</button>
        </p>
    <?php else : ?>
        <p>Nothing was changed. <button type="button" class="button" data-do="clear">Choose another package</button></p>
    <?php endif; ?>

<?php elseif ( $status === 'running' ) : ?>
    <p><strong><?php echo esc_html( $restore->where() ); ?></strong></p>
    <?php $mmi_bar( (float) $restore->get( 'share' ) ); ?>
    <p>Keep this page open. If it closes, come back and go on from here; until the last step your site is unchanged.</p>
    <p class="mmi-job-row">
        <button type="button" class="button button-primary mmi-job-resume" data-do="step" hidden>Go on</button>
        <?php if ( ! $restore->get( 'swapped' ) ) : ?>
            <button type="button" class="button" data-do="clear">Cancel</button>
        <?php endif; ?>
    </p>

<?php elseif ( $status === 'done' ) : ?>
    <?php if ( $restore->get( 'error' ) ) : ?>
        <p><strong>The restore didn't finish, and your old site could not be put back by itself.</strong> <?php echo esc_html( $restore->get( 'error' ) ); ?> Try Undo.</p>
    <?php else : ?>
        <p><strong><?php echo esc_html( $mmi_from ?: 'The package' ); ?> is restored on <?php echo esc_html( $data['site'] ); ?>.</strong> Sign in as <strong><?php echo esc_html( $restore->get( 'login' ) ); ?></strong> with the password you used before. The other accounts from the package work too, with their own passwords.</p>
    <?php endif; ?>
    <ul class="mmi-job-notes">
        <?php $mmi_notes( (array) $restore->get( 'notes' ) ); ?>
        <li>Look through the pages and send yourself a message from each form.</li>
    </ul>
    <p class="mmi-job-row">
        <a class="button button-primary" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener">Open the site</a>
        <?php if ( $data['just'] ) : ?>
            <button type="button" class="button" data-reload>Go on</button>
        <?php else : ?>
            <button type="button" class="button" data-do="undo" data-ask="Click again: what was added since is lost">Undo the restore</button>
            <button type="button" class="button" data-do="clear" data-ask="Click again to delete the old site">Keep it, delete the old site</button>
            <span class="mmi-job-size"><?php echo esc_html( sprintf( 'The old site is kept until %s.', wp_date( 'M j, Y', (int) $restore->get( 'finished' ) + MMI_Site_Restore::KEEP_DAYS * DAY_IN_SECONDS ) ) ); ?></span>
        <?php endif; ?>
    </p>

<?php elseif ( $status === 'undone' ) : ?>
    <p><strong>Your site is back as it was before the restore.</strong></p>
    <p class="mmi-job-row">
        <?php if ( $data['just'] ) : ?>
            <button type="button" class="button" data-reload>Go on</button>
        <?php else : ?>
            <button type="button" class="button" data-do="clear">Clear the package away</button>
        <?php endif; ?>
    </p>

<?php else : // failed ?>
    <p><strong>The restore stopped, and your site is as it was.</strong> <?php echo esc_html( $restore->get( 'error' ) ); ?></p>
    <p class="mmi-job-row">
        <button type="button" class="button" data-do="again">Try again</button>
        <button type="button" class="button" data-do="clear">Clear it away</button>
    </p>
<?php endif; ?>
</div>
