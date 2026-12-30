<?php
/**
 * Site Restore on the admin page: takes the package in (uploaded in parts, picked from this site's own, or fetched
 * through a Site export link), shows the checks, and drives MMI_Site_Restore one short request after another.
 *
 * Loaded and shown without a license, like the restore itself.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Restore_Admin {

    const ACTION       = 'mmi_pipeline_site_restore';
    const PART         = 8388608; // Bytes of a package sent or fetched at a time, at most.
    const REQUEST_TIME = 15;      // Seconds one request works on a restore.

    public static function init(): void {
        add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'ajax' ] );
    }

    /** What the page's script needs. */
    public static function script_data(): array {
        return [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'action'  => self::ACTION,
            'nonce'   => wp_create_nonce( self::ACTION ),
            'part'    => (int) min( self::PART, 0.9 * wp_max_upload_size() ),
        ];
    }

    /** A restore replaces every file and setting, so it takes everything that adding a plugin and editing its code take. */
    private static function may(): bool {
        return current_user_can( 'manage_options' ) && current_user_can( 'install_plugins' ) && current_user_can( 'unfiltered_html' );
    }

    /** AJAX: one thing the page asks for (`do`). Answers with the section as it is now. */
    public static function ajax(): void {
        if ( ! self::may() ) {
            if ( class_exists( 'MMI_Audit_Log' ) ) {
                MMI_Audit_Log::denied( 'mmi-data-pipeline', 'site_restore' );
            }
            wp_send_json_error( [ 'message' => 'You are not allowed to restore this site.' ], 403 );
        }
        check_ajax_referer( self::ACTION, 'nonce' );
        $do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
        try {
            if ( in_array( $do, [ 'upload', 'link', 'own' ], true ) ) {
                self::{ "take_$do" }();
            } elseif ( $do !== 'show' ) {
                self::work_on( $do );
            }
        } catch ( \RuntimeException $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage(), 'html' => self::render() ] );
        }
        $job = MMI_Site_Restore::current();
        wp_send_json_success( [
            'html'     => self::render( $do === 'step' ),
            'status'   => $job ? $job->get( 'status' ) : '',
            'received' => $job ? self::received( $job ) : 0,
        ] );
    }

    /** Everything that needs a job, done while no other request has it. */
    private static function work_on( string $do ): void {
        $job = MMI_Site_Restore::current();
        if ( ! $job ) {
            throw new \RuntimeException( 'There is no restore here any more.' );
        }
        $until = microtime( true ) + self::seconds();
        $free  = $job->alone( function () use ( $job, $do, $until ) {
            switch ( $do ) {
                case 'fetch':
                    self::fetch_part( $job );
                    break;
                case 'again':
                    $job->check();
                    break;
                case 'start':
                    self::confirmed();
                    $job->start( wp_get_current_user()->user_login );
                    break;
                case 'step':
                    $job->run( $until );
                    break;
                case 'undo':
                    $job->undo();
                    break;
                case 'clear':
                    // Clearing a finished restore deletes the old site: a page that still showed Cancel didn't ask for that.
                    if ( $job->get( 'status' ) === 'done' && sanitize_key( $_POST['seen'] ?? '' ) !== 'done' ) {
                        throw new \RuntimeException( 'The restore had already finished, so nothing was deleted. Undo brings your old site back.' );
                    }
                    $job->clear( $until );
                    break;
            }
        } );
        if ( ! $free && $do !== 'step' ) {
            throw new \RuntimeException( 'This restore is being worked on in another window.' );
        }
    }

    /** How long a request may work: well inside the host's own limit. */
    private static function seconds(): float {
        $limit = (int) ini_get( 'max_execution_time' );
        return $limit > 0 ? min( self::REQUEST_TIME, $limit / 2 ) : self::REQUEST_TIME;
    }

    /** Refuses a start whose typed address isn't this site's. */
    private static function confirmed(): void {
        $typed = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ?? '' ) ) ) );
        if ( $typed !== self::site_name() ) {
            throw new \RuntimeException( 'Type ' . self::site_name() . ' to confirm that its content may be replaced.' );
        }
    }

    /** This site's address as a person types it. */
    private static function site_name(): string {
        return strtolower( untrailingslashit( preg_replace( '#^https?://#i', '', home_url() ) ) );
    }

    /* ── Taking the package in ───────────────────────────────────────────── */

    private static function received( MMI_Site_Restore $job ): int {
        $part = $job->get( 'file' ) . '.part';
        clearstatcache( true, $part );
        return is_file( $part ) ? (int) filesize( $part ) : 0;
    }

    /** Adds one part to the package at $offset, and checks the package once it is $total bytes long. */
    private static function add_part( MMI_Site_Restore $job, string $data, int $offset, int $total ): void {
        $part = $job->get( 'file' ) . '.part';
        if ( $offset !== self::received( $job ) ) {
            return; // a part sent twice: the answer says where to go on
        }
        if ( file_put_contents( $part, $data, FILE_APPEND ) !== strlen( $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- appends to a file too large for WP_Filesystem
            throw new \RuntimeException( 'Could not save the package (is the disk full?).' );
        }
        $job->set( [ 'total' => $total ] );
        if ( self::received( $job ) >= $total ) {
            rename( $part, $job->get( 'file' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- it is whole now
            $job->check();
        }
    }

    /** The job whose package is arriving $from there, or a new one. */
    private static function receiving( string $from ): MMI_Site_Restore {
        $job = MMI_Site_Restore::current();
        if ( $job && ( $job->get( 'status' ) !== 'receiving' || $job->get( 'from' ) !== $from ) ) {
            throw new \RuntimeException( 'Another restore is still here. Clear it first.' );
        }
        return $job ?? MMI_Site_Restore::begin( $from );
    }

    private static function take_upload(): void {
        $file = $_FILES['part']['tmp_name'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- PHP's own path, checked on the next line
        if ( ! is_uploaded_file( $file ) ) {
            throw new \RuntimeException( 'That part of the file didn\'t arrive.' );
        }
        $total = absint( $_POST['total'] ?? 0 );
        $job   = self::receiving( 'upload' );
        if ( $job->get( 'total' ) && (int) $job->get( 'total' ) !== $total ) {
            throw new \RuntimeException( 'This is another file than the one that was being uploaded. Choose that one, or cancel.' );
        }
        $job->alone( fn() => self::add_part( $job, (string) file_get_contents( $file ), absint( $_POST['offset'] ?? 0 ), $total ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- one uploaded part
    }

    private static function take_own(): void {
        $id    = sanitize_text_field( wp_unslash( $_POST['package'] ?? '' ) );
        $ready = class_exists( 'MMI_Site_Export' ) ? MMI_Site_Export::packages() : [];
        if ( ! isset( $ready[ $id ] ) ) {
            throw new \RuntimeException( 'Choose a package.' );
        }
        $job = MMI_Site_Restore::begin( 'this site' );
        $job->set( [ 'file' => $ready[ $id ]['file'] ] );
        $job->check();
    }

    /** Only an address Site export hands out is ever fetched. */
    private static function take_link(): void {
        $url = esc_url_raw( trim( (string) wp_unslash( $_POST['link'] ?? '' ) ), [ 'https', 'http' ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- esc_url_raw() is the sanitizing
        wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
        if ( ! preg_match( '#/admin-post\.php$#', (string) wp_parse_url( $url, PHP_URL_PATH ) ) || ( $query['action'] ?? '' ) !== 'mmi_pipeline_site_export_download'
            || empty( $query['job'] ) || empty( $query['exp'] ) || ! preg_match( '/^[0-9a-f]{64}$/', (string) ( $query['sig'] ?? '' ) ) ) {
            throw new \RuntimeException( 'That isn\'t a Site export link. Copy the whole link you were given.' );
        }
        self::receiving( 'link' )->set( [ 'link' => $url ] );
    }

    // audit-ok: not an API; one 8 MB part per request of the person watching, from the site they are moving
    private static function fetch_part( MMI_Site_Restore $job ): void {
        if ( $job->get( 'status' ) !== 'receiving' || ! $job->get( 'link' ) ) {
            return;
        }
        $offset   = self::received( $job );
        $response = wp_safe_remote_get( $job->get( 'link' ), [
            'timeout'             => 60,
            'redirection'         => 3,
            'limit_response_size' => self::PART,
            'headers'             => [ 'Range' => 'bytes=' . $offset . '-' . ( $offset + self::PART - 1 ) ],
        ] );
        if ( is_wp_error( $response ) ) {
            throw new \RuntimeException( 'The old site can\'t be reached: ' . $response->get_error_message() );
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code === 200 ) {
            throw new \RuntimeException( 'The old site has an older MMI Data Pipeline, which can\'t send a package in parts. Update it there, or download the package and upload it here.' );
        }
        if ( $code !== 206 || ! preg_match( '#^bytes (\d+)-\d+/(\d+)$#', (string) wp_remote_retrieve_header( $response, 'content-range' ), $m ) || (int) $m[1] !== $offset ) {
            throw new \RuntimeException( $code === 403 ? 'The link has expired or isn\'t whole. Ask for a new one.' : "The old site answered $code instead of sending the package." );
        }
        self::add_part( $job, wp_remote_retrieve_body( $response ), $offset, (int) $m[2] );
    }

    /* ── The section ─────────────────────────────────────────────────────── */

    /** The section's content for the state the restore is in. $just: rendered by the request that finished it. */
    public static function render( bool $just = false ): string {
        $restore = MMI_Site_Restore::current();
        $status  = $restore ? $restore->get( 'status' ) : 'none';
        $data    = [ 'just' => $just, 'site' => self::site_name(), 'received' => $restore ? self::received( $restore ) : 0, 'packages' => class_exists( 'MMI_Site_Export' ) ? MMI_Site_Export::packages() : [] ];
        ob_start();
        ( static function () use ( $restore, $status, $data ) {
            include MMI_PIPELINE_PATH . 'admin/views/partials/site-restore-state.php';
        } )();
        return (string) ob_get_clean();
    }
}
