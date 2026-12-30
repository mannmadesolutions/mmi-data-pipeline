<?php
/**
 * Site Export
 *
 * Packages a whole WordPress install as one ZIP its owner can take to any
 * host (MMI_Site_Package builds it). The default target is this site; the
 * `mmi_data_pipeline_site_export_targets` filter adds others on the same
 * server (a host exporting the sites it looks after).
 *
 * A package can take minutes, so "Export site" only queues a job and starts a
 * detached WP-CLI worker (`wp mmi pipeline-site-export <job>`); the admin page
 * polls its status. Packages live in the suite's private directory and are
 * handed out through signed, expiring links (admin-post.php, no login), so a
 * customer who has left can still download theirs. Each link's expiry is also
 * the package's: a daily cleanup deletes packages whose last link has expired,
 * or that never got one within RETENTION_DAYS.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Export {

    const JOBS_KEY          = 'mmi_pipeline_site_exports';
    const JOB_PREFIX        = 'mmi_pipeline_site_export_';
    const MAX_JOBS          = 50;
    const DOWNLOAD_ACTION   = 'mmi_pipeline_site_export_download';
    const CLEANUP_HOOK      = 'mmi_pipeline_site_export_cleanup';
    const SPAWN_HOOK        = 'mmi_pipeline_site_export_spawn';
    const MAX_DEFERS        = 5;    // Web-run cron hand-offs before a job gives up.
    const DEFAULT_LINK_DAYS = 30;
    const MAX_LINK_DAYS     = 90;
    const RETENTION_DAYS    = 7;    // A package nobody made a link for.
    const TURN_WAIT         = 7200; // Seconds a worker waits for another export or heavy job to finish.
    const TURN_POLL         = 30;   // Seconds between looks, each saved on the job.
    const WORKER_TIMEOUT    = 14400; // Seconds; the worker is killed after this: its wait, a quiet server, then the build.
    const STALE_AFTER       = 3900; // A job not heard from for this long died with its worker: a build's longest silent step, and some.

    /** Hooks the admin AJAX actions, the signed download, cleanup and worker cron events, and the WP-CLI command. */
    public static function init(): void {
        add_action( 'wp_ajax_mmi_pipeline_site_export_start', [ self::class, 'ajax_start' ] );
        add_action( 'wp_ajax_mmi_pipeline_site_export_rows', [ self::class, 'ajax_rows' ] );
        add_action( 'wp_ajax_mmi_pipeline_site_export_link', [ self::class, 'ajax_link' ] );
        add_action( 'wp_ajax_mmi_pipeline_site_export_delete', [ self::class, 'ajax_delete' ] );
        add_action( 'admin_post_' . self::DOWNLOAD_ACTION, [ self::class, 'handle_download' ] );
        add_action( 'admin_post_nopriv_' . self::DOWNLOAD_ACTION, [ self::class, 'handle_download' ] );
        add_action( self::CLEANUP_HOOK, [ self::class, 'cleanup' ] );
        add_action( self::SPAWN_HOOK, [ self::class, 'start_worker' ] );
        add_action( 'init', [ self::class, 'schedule_cleanup' ] );

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'mmi pipeline-site-export', [ self::class, 'cli_run' ] );
        }
    }

    /** Schedules the daily cleanup once, an hour from the first run. */
    public static function schedule_cleanup(): void {
        if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
        }
    }

    /* ── Targets ─────────────────────────────────────────────────────────── */

    /**
     * Sites that can be exported: key => [ label, path ]. Only entries whose
     * path holds a WordPress install (wp-content plus wp-config.php there or
     * one level up) survive.
     *
     * @return array<string, array{label: string, path: string}>
     */
    public static function targets(): array {
        $targets = [
            'this-site' => [
                'label' => sprintf( '%s (this site)', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
                'path'  => ABSPATH,
            ],
        ];
        $targets = (array) apply_filters( 'mmi_data_pipeline_site_export_targets', $targets );

        $valid = [];
        foreach ( $targets as $key => $target ) {
            $key  = sanitize_key( (string) $key );
            $path = wp_normalize_path( (string) ( $target['path'] ?? '' ) );
            if ( $key === '' || ! path_is_absolute( $path ) || strpos( $path, '..' ) !== false ) {
                continue;
            }
            $valid[ $key ] = [
                'label' => (string) ( $target['label'] ?? $key ),
                'path'  => trailingslashit( $path ),
            ];
        }
        return $valid;
    }

    /**
     * Whether a path holds a WordPress install. Checked by the worker: web
     * requests are often confined to their own site's folder (open_basedir)
     * and can't see other installs, so the target list only checks the form.
     */
    private static function is_install( string $path ): bool {
        return is_dir( $path . 'wp-content' ) && ( is_file( $path . 'wp-config.php' ) || is_file( dirname( $path ) . '/wp-config.php' ) );
    }

    /* ── Jobs ────────────────────────────────────────────────────────────── */

    /*
     * Each job is its own setting (JOB_PREFIX . id) and JOBS_KEY lists the IDs,
     * newest first. The worker only ever writes its own job, so its progress
     * saves can't overwrite a link made for another package meanwhile (each
     * process caches settings it has read).
     */

    /** @return string[] */
    private static function job_ids(): array {
        $ids = MMI_Settings::get( self::JOBS_KEY, [] );
        return is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : [];
    }

    /** @return array<string, array> newest first */
    public static function jobs(): array {
        $ids = self::job_ids();
        if ( $ids && method_exists( 'MMI_Settings', 'preload' ) ) {
            MMI_Settings::preload( array_map( fn( $id ) => self::JOB_PREFIX . $id, $ids ) );
        }
        $jobs = [];
        foreach ( $ids as $id ) {
            $job = self::job( $id );
            if ( $job ) {
                $jobs[ $id ] = $job;
            }
        }
        return $jobs;
    }

    /** One job by ID, or null when its setting is missing. */
    private static function job( string $id ): ?array {
        $job = MMI_Settings::get( self::JOB_PREFIX . $id, null );
        return is_array( $job ) ? $job : null;
    }

    /** Saves a job to its own setting (JOB_PREFIX . id). */
    private static function save_job( array $job ): void {
        MMI_Settings::set( self::JOB_PREFIX . $job['id'], $job );
    }

    /** Adds a new job at the top of the list, dropping the oldest finished ones past MAX_JOBS. */
    private static function add_job( array $job ): void {
        self::save_job( $job );
        $ids = array_merge( [ $job['id'] ], array_diff( self::job_ids(), [ $job['id'] ] ) );
        foreach ( array_slice( $ids, self::MAX_JOBS ) as $old ) {
            $old_job = self::job( $old );
            if ( $old_job ) {
                @unlink( self::package_path( $old_job ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the package may already be gone; a missing file needs no warning
            }
            MMI_Settings::delete( self::JOB_PREFIX . $old );
        }
        MMI_Settings::set( self::JOBS_KEY, array_slice( $ids, 0, self::MAX_JOBS ) );
    }

    /** Whether an ID has the form ajax_start() makes (date-time, optional label slug, 6-character suffix), so it is safe in a file path. */
    private static function valid_id( string $id ): bool {
        return (bool) preg_match( '/^\d{8}-\d{6}(-[a-z0-9-]{1,40})?-[a-z0-9]{6}$/', $id );
    }

    /** Folder the packages and worker logs live in: the suite's private site-exports folder, or one under the exports folder when the shared lib has none. */
    private static function dir(): string {
        $dir = function_exists( 'mmi_shared_lib_private_subdir' ) ? mmi_shared_lib_private_subdir( 'site-exports' ) : '';
        if ( $dir === '' ) {
            $dir = trailingslashit( MMI_Export_File_Manager::get_exports_dir() ) . 'site-exports/';
            wp_mkdir_p( $dir );
        }
        return trailingslashit( $dir );
    }

    /** Full path of a job's ZIP. */
    private static function package_path( array $job ): string {
        return self::dir() . $job['id'] . '.zip';
    }

    /* ── Admin actions ───────────────────────────────────────────────────── */

    /** Stops the AJAX request unless the user can manage options and the nonce is good; a refused user is audited. */
    private static function check_ajax(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            self::audit( 'site_export.denied', [ 'outcome' => 'denied' ] );
            wp_send_json_error( [ 'message' => 'You are not allowed to export sites.' ], 403 );
        }
        check_ajax_referer( 'mmi_pipeline_site_export', 'nonce' );
    }

    /** AJAX: queues an export of the chosen target and starts its worker. Refuses a target that already has a live job. */
    public static function ajax_start(): void {
        self::check_ajax();
        $key     = sanitize_key( wp_unslash( $_POST['target'] ?? '' ) );
        $targets = self::targets();
        if ( ! isset( $targets[ $key ] ) ) {
            wp_send_json_error( [ 'message' => 'Choose a site to export.' ] );
        }
        foreach ( self::jobs() as $job ) {
            if ( $job['target'] === $key && in_array( $job['status'], [ 'queued', 'running' ], true ) && ! self::is_stale( $job ) ) {
                wp_send_json_error( [ 'message' => 'That site is already being exported.' ] );
            }
        }

        $target = $targets[ $key ];
        $job    = [
            'id'           => gmdate( 'Ymd-His' ) . '-' . substr( sanitize_title( $target['label'] ), 0, 40 ) . '-' . strtolower( wp_generate_password( 6, false, false ) ),
            'target'       => $key,
            'label'        => $target['label'],
            'path'         => $target['path'],
            'status'       => 'queued',
            'step'         => 'Waiting for the worker',
            'created'      => time(),
            'started'      => 0,
            'finished'     => 0,
            'seen'         => 0,
            'size'         => 0,
            'error'        => '',
            'warnings'     => [],
            'keys'         => [],
            'secret'       => wp_generate_password( 40, false, false ),
            'link_expires' => 0,
            'downloads'    => 0,
            'user'         => get_current_user_id(),
        ];
        $job['id'] = preg_replace( '/-+/', '-', $job['id'] );
        self::add_job( $job );

        self::queue_worker( $job );
        self::audit( 'site_export.start', [ 'details' => [ 'job' => $job['id'], 'target' => $key ] ] );
        wp_send_json_success( [ 'html' => self::render_rows() ] );
    }

    /** AJAX: the job table rows, and whether any job is still queued or running (the page keeps polling while it is). */
    public static function ajax_rows(): void {
        self::check_ajax();
        wp_send_json_success( [ 'html' => self::render_rows(), 'busy' => self::any_busy() ] );
    }

    /** AJAX: makes a signed download link for a finished package, valid for 1 to MAX_LINK_DAYS days. The new expiry replaces the old, so earlier links stop working. */
    public static function ajax_link(): void {
        self::check_ajax();
        $id   = sanitize_text_field( wp_unslash( $_POST['job'] ?? '' ) );
        $days = max( 1, min( self::MAX_LINK_DAYS, absint( $_POST['days'] ?? self::DEFAULT_LINK_DAYS ) ) );
        $job  = self::valid_id( $id ) ? self::job( $id ) : null;
        if ( ! $job || $job['status'] !== 'done' || ! is_file( self::package_path( $job ) ) ) {
            wp_send_json_error( [ 'message' => 'That package is not available.' ] );
        }
        $expires             = time() + $days * DAY_IN_SECONDS;
        $job['link_expires'] = $expires;
        self::save_job( $job );
        self::audit( 'site_export.link', [ 'details' => [ 'job' => $id, 'days' => $days ] ] );
        wp_send_json_success( [
            'url'     => self::link_url( $job, $expires ),
            'expires' => wp_date( 'M j, Y', $expires ),
            'html'    => self::render_rows(),
        ] );
    }

    /** AJAX: deletes a package and its log. Refused while the job is live, unless it's stale. */
    public static function ajax_delete(): void {
        self::check_ajax();
        $id  = sanitize_text_field( wp_unslash( $_POST['job'] ?? '' ) );
        $job = self::valid_id( $id ) ? self::job( $id ) : null;
        if ( ! $job ) {
            wp_send_json_error( [ 'message' => 'That package is already gone.' ] );
        }
        if ( in_array( $job['status'], [ 'queued', 'running' ], true ) && ! self::is_stale( $job ) ) {
            wp_send_json_error( [ 'message' => 'Wait for the export to finish before deleting it.' ] );
        }
        self::delete_package( $job, 'deleted' );
        self::audit( 'site_export.delete', [ 'details' => [ 'job' => $id ] ] );
        wp_send_json_success( [ 'html' => self::render_rows() ] );
    }

    /* ── Worker ──────────────────────────────────────────────────────────── */

    /** WP-CLI executable, or '' when the server has none. */
    private static function wp_bin(): string {
        $bin = (string) apply_filters( 'mmi_data_pipeline_wp_cli_bin', '' );
        if ( $bin === '' && function_exists( 'exec' ) ) {
            $found = [];
            exec( 'command -v wp 2>/dev/null', $found ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- fixed command.
            $bin = trim( (string) ( $found[0] ?? '' ) );
        }
        if ( $bin === '' ) {
            foreach ( [ '/usr/local/bin/wp', '/usr/bin/wp' ] as $candidate ) {
                if ( is_executable( $candidate ) ) {
                    $bin = $candidate;
                    break;
                }
            }
        }
        return ( $bin !== '' && is_executable( $bin ) ) ? $bin : '';
    }

    /**
     * Starts the worker now from WP-CLI; from a web request, through a one-off
     * WP-Cron event instead. Web PHP is often barred from starting processes,
     * and where WP-Cron is run by the system cron under PHP CLI the event can.
     */
    private static function queue_worker( array $job ): void {
        if ( PHP_SAPI === 'cli' ) {
            self::start_worker( $job['id'] );
            return;
        }
        $job['step'] = 'Waiting for the background runner (usually under a minute)';
        self::save_job( $job );
        wp_schedule_single_event( time(), self::SPAWN_HOOK, [ $job['id'] ] );
    }

    /** WP-Cron (SPAWN_HOOK): starts a queued job's detached worker, or records why it can't. */
    public static function start_worker( string $id ): void {
        $job = self::valid_id( $id ) ? self::job( $id ) : null;
        if ( ! $job || $job['status'] !== 'queued' ) {
            return;
        }
        if ( PHP_SAPI !== 'cli' && ! function_exists( 'exec' ) && (int) ( $job['defers'] ?? 0 ) < self::MAX_DEFERS ) {
            // A web-run cron landed it; wait for a CLI run that may start processes.
            $job['defers'] = (int) ( $job['defers'] ?? 0 ) + 1;
            self::save_job( $job );
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SPAWN_HOOK, [ $id ] );
            return;
        }
        $started = self::spawn( $job );
        if ( $started !== true ) {
            $job['status']   = 'failed';
            $job['error']    = $started;
            $job['finished'] = time();
            self::save_job( $job );
        }
    }

    /** @return true|string true when the worker was started, else why not */
    private static function spawn( array $job ) {
        if ( ! function_exists( 'exec' ) ) {
            return 'This server does not allow PHP to start background processes (exec is disabled).';
        }
        $bin = self::wp_bin();
        if ( $bin === '' ) {
            return 'WP-CLI was not found on this server; site exports run through it.';
        }
        $detach = is_executable( '/usr/bin/setsid' ) ? '/usr/bin/setsid ' : '';
        $detach .= is_executable( '/usr/bin/nice' ) ? '/usr/bin/nice -n 19 ' : '';
        $limit  = is_executable( '/usr/bin/timeout' ) ? '/usr/bin/timeout ' . self::WORKER_TIMEOUT . ' ' : '';
        $cmd    = 'cd ' . escapeshellarg( ABSPATH ) . ' && ' . $detach . $limit . escapeshellarg( $bin )
            . ' mmi pipeline-site-export ' . escapeshellarg( $job['id'] )
            . ' > ' . escapeshellarg( self::dir() . $job['id'] . '.log' ) . ' 2>&1 &';
        exec( $cmd ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- fixed command, escaped args.
        return true;
    }

    /**
     * `wp mmi pipeline-site-export <job>` — builds the package for a queued job.
     *
     * @param array $args
     */
    public static function cli_run( $args ): void {
        $id  = (string) ( $args[0] ?? '' );
        $job = self::valid_id( $id ) ? self::job( $id ) : null;
        if ( ! $job || $job['status'] !== 'queued' ) {
            \WP_CLI::error( 'No queued site export with that ID.' );
        }
        $job['status']  = 'running';
        $job['started'] = time();
        $work           = self::dir() . $id . '.work/';
        $turn           = null;
        try {
            $turn = self::wait_turn( $job );
            $job  = self::build( $job, $work );
            $job['status']   = 'done';
            $job['step']     = '';
            $job['finished'] = time();
            self::save_job( $job );
            self::give_turn( $turn );
            $turn = null;
            self::audit( 'site_export.finish', [ 'details' => [ 'job' => $id, 'bytes' => $job['size'] ] ] );
            \WP_CLI::success( "Packed {$job['label']} ({$job['size']} bytes)." );
        } catch ( \Throwable $e ) {
            $job['status']   = 'failed';
            $job['error']    = $e->getMessage();
            $job['finished'] = time();
            self::save_job( $job );
            self::audit( 'site_export.finish', [ 'outcome' => 'failure', 'details' => [ 'job' => $id, 'error' => $e->getMessage() ] ] );
            if ( class_exists( 'MMI_Logger' ) ) {
                MMI_Logger::error( 'Site export failed', [ 'job' => $id, 'error' => $e->getMessage() ], 'general', 'MMI_Site_Export' );
            }
            \WP_CLI::warning( $e->getMessage() );
        } finally {
            if ( $turn !== null ) {
                self::give_turn( $turn );
            }
            self::remove_dir( $work );
        }
    }

    /**
     * Holds this worker until no other export runs, then until the server is free: exports read every file of a site,
     * so two together, or one beside another heavy job, slow the live site. Says on the job what it waits for. Both
     * locks are the kernel's, let go when the process ends, however it ends.
     *
     * @return array{0: resource, 1: resource|true|null} what give_turn() takes
     */
    private static function wait_turn( array $job ): array {
        $until = time() + self::TURN_WAIT;
        $own   = fopen( self::dir() . 'worker.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a lock file; WP_Filesystem has no flock
        if ( ! $own ) {
            throw new \RuntimeException( 'The export folder is not writable.' );
        }
        while ( ! flock( $own, LOCK_EX | LOCK_NB ) ) {
            self::keep_waiting( $job, 'Waiting for another site export to finish', $until );
        }
        if ( class_exists( 'MMI_Heavy_Slot' ) ) {
            // The server's own queue for heavy jobs, where the site has one.
            $said = fn( string $what, string $kind ) => self::step( $job, $kind === 'load' ? "Waiting for a quieter server (load $what)" : "Waiting for $what to finish" );
            while ( is_string( $slot = MMI_Heavy_Slot::take( 'site export of ' . $job['label'], 0, $said ) ) ) {
                self::keep_waiting( $job, "Not started yet: $slot", $until );
            }
            return [ $own, $slot ];
        }
        while ( class_exists( 'MMI_Resource_Guard' ) && ! MMI_Resource_Guard::can_proceed( [ 'name' => 'site export' ] ) ) {
            self::keep_waiting( $job, 'Waiting for a quieter server', $until );
        }
        return [ $own, null ];
    }

    /** Saves what the worker waits for and sleeps a little, or gives up after TURN_WAIT. */
    private static function keep_waiting( array $job, string $why, int $until ): void {
        if ( time() >= $until ) {
            throw new \RuntimeException( sprintf( 'The server was busy for %d hours, so the export was not started. Try again later.', self::TURN_WAIT / HOUR_IN_SECONDS ) );
        }
        self::step( $job, $why );
        sleep( self::TURN_POLL ); // audit-ok: a detached WP-CLI worker waiting for a lock, not a cron callback or an API
    }

    /** Lets the next export or heavy job start. */
    private static function give_turn( array $turn ): void {
        [ $own, $slot ] = $turn;
        if ( $slot !== null ) {
            MMI_Heavy_Slot::give( $slot );
        }
        fclose( $own ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- lets go of the lock wait_turn() took
    }

    /** Builds a job's package and returns the job with its size, file count and notes. */
    private static function build( array $job, string $work ): array {
        $bin = self::wp_bin();
        if ( $bin === '' ) {
            throw new \RuntimeException( 'WP-CLI is no longer available on this server.' );
        }
        if ( ! self::is_install( $job['path'] ) ) {
            throw new \RuntimeException( 'No WordPress install was found at that site\'s folder.' );
        }
        wp_mkdir_p( $work );
        $package = new MMI_Site_Package( $job['path'], $job['label'], $bin, $work, fn( string $step ) => self::step( $job, $step ) );
        $built   = $package->build( self::package_path( $job ) );

        $job['size']     = $built['size'];
        $job['files']    = $built['files'];
        $job['warnings'] = $built['notes'];
        $job['keys']     = $built['keys'];
        return $job;
    }

    /** Saves a new progress step on the job, so the admin page can show it and knows the worker is alive. */
    private static function step( array $job, string $step ): void {
        $job['step'] = $step;
        $job['seen'] = time();
        self::save_job( $job );
    }

    /** Deletes a folder and everything in it, quietly. */
    private static function remove_dir( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        $iter = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $iter as $f ) {
            $f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a temp file the worker made; one already gone needs no warning
        }
        @rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the temp folder may already be gone; that needs no warning
    }

    /** Whether a queued or running job hasn't been heard from for STALE_AFTER, so its worker must have died. */
    private static function is_stale( array $job ): bool {
        return in_array( $job['status'], [ 'queued', 'running' ], true ) && time() - max( (int) $job['created'], (int) ( $job['seen'] ?? 0 ) ) > self::STALE_AFTER;
    }

    /** Whether any job is queued or running and not stale. */
    private static function any_busy(): bool {
        foreach ( self::jobs() as $job ) {
            if ( in_array( $job['status'], [ 'queued', 'running' ], true ) && ! self::is_stale( $job ) ) {
                return true;
            }
        }
        return false;
    }

    /* ── Links and downloads ─────────────────────────────────────────────── */

    /** HMAC of the job ID and expiry, keyed by the job's own secret plus the site's auth salt. Clearing the secret kills every link to that package. */
    private static function signature( array $job, int $expires ): string {
        return hash_hmac( 'sha256', $job['id'] . '|' . $expires, $job['secret'] . wp_salt( 'auth' ) );
    }

    /** Signed admin-post.php download link for a package, valid until $expires. */
    private static function link_url( array $job, int $expires ): string {
        return add_query_arg( [
            'action' => self::DOWNLOAD_ACTION,
            'job'    => $job['id'],
            'exp'    => $expires,
            'sig'    => self::signature( $job, $expires ),
        ], admin_url( 'admin-post.php' ) );
    }

    /** Public: anyone holding an unexpired signed link may download that one package. */
    public static function handle_download(): void {
        $id      = sanitize_text_field( wp_unslash( $_GET['job'] ?? '' ) );
        $expires = absint( $_GET['exp'] ?? 0 );
        $sig     = sanitize_text_field( wp_unslash( $_GET['sig'] ?? '' ) );
        $job     = self::valid_id( $id ) ? self::job( $id ) : null;

        $ok = $job && $job['status'] === 'done' && $expires >= time() && $expires <= (int) $job['link_expires']
            && hash_equals( self::signature( $job, $expires ), $sig );
        $file = $ok ? self::package_path( $job ) : '';
        $real = $file !== '' ? realpath( $file ) : false;
        if ( ! $ok || ! $real || strpos( $real, realpath( self::dir() ) ) !== 0 ) {
            self::audit( 'site_export.download', [ 'outcome' => 'denied', 'details' => [ 'job' => $id ] ] );
            wp_die( esc_html__( 'This download link has expired or is not valid. Ask us for a new one.', 'mmi-data-pipeline' ), '', [ 'response' => 403 ] );
        }

        if ( self::asked_range( (int) filesize( $real ) )[0] === 0 ) { // a restore elsewhere fetches it in parts: that is one download
            $job['downloads'] = (int) $job['downloads'] + 1;
            self::save_job( $job );
            self::audit( 'site_export.download', [ 'details' => [ 'job' => $id ] ] );
        }

        self::send( $real, sanitize_title( $job['label'] ) . '-' . gmdate( 'Y-m-d', (int) $job['finished'] ) . '.zip' );
    }

    /** Sends $file as a download named $name, or the part of it a Range header asks for, and ends the request. */
    public static function send( string $file, string $name ): void {
        [ $from, $to ] = self::asked_range( (int) filesize( $file ) );
        while ( ob_get_level() ) {
            ob_end_clean();
        }
        set_time_limit( 0 );
        nocache_headers();
        header( 'Content-Type: application/zip' );
        header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name ) . '"' );
        header( 'Accept-Ranges: bytes' );
        header( 'Content-Length: ' . ( $to - $from + 1 ) );
        if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
            status_header( 206 );
            header( "Content-Range: bytes $from-$to/" . filesize( $file ) );
        }
        header( 'X-Robots-Tag: noindex' );
        // Chunked: hosts often disable fpassthru()/readfile(), and a package can be large.
        $fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- WP_Filesystem cannot stream a large file in chunks
        if ( $fh ) {
            fseek( $fh, $from );
        }
        for ( $left = $to - $from + 1; $fh && $left > 0 && ! feof( $fh ); $left -= MB_IN_BYTES ) {
            echo fread( $fh, min( MB_IN_BYTES, $left ) ); // phpcs:ignore WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions -- raw ZIP bytes sent as a download, not HTML; WP_Filesystem cannot read in chunks
            flush();
        }
        if ( $fh ) {
            fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the handle opened above for chunked streaming
        }
        exit;
    }

    /** First and last byte of the part a Range header asks for, or of the whole file. A part that isn't in it gets 416. */
    private static function asked_range( int $size ): array {
        $range = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ?? '' ) );
        if ( $range === '' ) {
            return [ 0, $size - 1 ];
        }
        if ( ! preg_match( '/^bytes=(\d+)-(\d*)$/', $range, $m ) || (int) $m[1] >= $size || ( $m[2] !== '' && (int) $m[2] < (int) $m[1] ) ) {
            status_header( 416 );
            exit;
        }
        return [ (int) $m[1], $m[2] === '' ? $size - 1 : min( $size - 1, (int) $m[2] ) ];
    }

    /** Packages that are ready on this site: job ID => [ label, file ]. */
    public static function packages(): array {
        $ready = [];
        foreach ( self::jobs() as $id => $job ) {
            if ( $job['status'] === 'done' ) {
                $ready[ $id ] = [ 'label' => $job['label'] . ', ' . wp_date( 'M j, Y g:i a', (int) $job['created'] ), 'file' => self::package_path( $job ) ];
            }
        }
        return $ready;
    }

    /* ── Cleanup ─────────────────────────────────────────────────────────── */

    /** Deletes the ZIP and log, marks the job with $status (deleted or expired) and clears its secret so no old link works. */
    private static function delete_package( array $job, string $status ): void {
        @unlink( self::package_path( $job ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the package may already be gone; a missing file needs no warning
        @unlink( self::dir() . $job['id'] . '.log' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the worker log may not exist; a missing file needs no warning
        $job['status']       = $status;
        $job['link_expires'] = 0;
        $job['secret']       = '';
        self::save_job( $job );
    }

    /** Daily: deletes packages past their last link (or never linked and RETENTION_DAYS old); fails stale jobs. */
    public static function cleanup(): void {
        foreach ( self::jobs() as $job ) {
            if ( self::is_stale( $job ) ) {
                $job['status'] = 'failed';
                $job['error']  = 'The worker stopped before finishing.';
                self::save_job( $job );
                self::remove_dir( self::dir() . $job['id'] . '.work' );
                @unlink( self::package_path( $job ) . '.part' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- half a package its worker left; it may have made none
                continue;
            }
            if ( $job['status'] !== 'done' ) {
                continue;
            }
            $ends = (int) $job['link_expires'] ?: (int) $job['finished'] + self::RETENTION_DAYS * DAY_IN_SECONDS;
            if ( $ends < time() ) {
                self::delete_package( $job, 'expired' );
                self::audit( 'site_export.expire', [ 'details' => [ 'job' => $job['id'] ] ] );
            }
        }
    }

    /* ── View ────────────────────────────────────────────────────────────── */

    /** What a row says under its status: why it failed, what it is doing, or what to know before handing the package over. */
    private static function notes( array $job, string $status ): array {
        if ( $status === 'failed' ) {
            return [ $job['error'] ?: 'The worker stopped before finishing.' ];
        }
        if ( in_array( $status, [ 'queued', 'running' ], true ) ) {
            return array_filter( [ $job['step'] ] );
        }
        $notes = $status === 'done' ? (array) $job['warnings'] : [];
        if ( $status === 'done' && ! empty( $job['keys'] ) ) {
            $notes[] = 'These settings look like keys and are in the package. Before you share it, check they are the site owner\'s own: ' . MMI_Site_Package::list_of( $job['keys'] ) . '.';
        }
        return $notes;
    }

    /** Table rows for every job, newest first, with status badge, size, link expiry and actions. Used by the admin page and every AJAX reply. */
    public static function render_rows(): string {
        $jobs = self::jobs();
        if ( ! $jobs ) {
            return '<tr class="mmi-site-export-empty"><td colspan="7">No site exports yet.</td></tr>';
        }
        $badges = [
            'queued'  => [ 'info', 'Queued' ],
            'running' => [ 'info', 'Running' ],
            'done'    => [ 'success', 'Ready' ],
            'failed'  => [ 'error', 'Failed' ],
            'expired' => [ 'unknown', 'Expired' ],
            'deleted' => [ 'unknown', 'Deleted' ],
        ];
        ob_start();
        foreach ( $jobs as $job ) {
            $status = self::is_stale( $job ) ? 'failed' : $job['status'];
            [ $badge, $label ] = $badges[ $status ] ?? [ 'unknown', ucfirst( $status ) ];
            $notes = self::notes( $job, $status );
            ?>
            <tr data-job="<?php echo esc_attr( $job['id'] ); ?>" data-status="<?php echo esc_attr( $status ); ?>">
                <td class="mmi-site-export-id"><code><?php echo esc_html( $job['id'] ); ?></code></td>
                <td><?php echo esc_html( $job['label'] ); ?></td>
                <td data-sort="<?php echo (int) $job['created']; ?>"><?php echo esc_html( wp_date( 'M j, Y g:i a', (int) $job['created'] ) ); ?></td>
                <td>
                    <span class="mmi-badge <?php echo esc_attr( $badge ); ?>"><?php echo esc_html( $label ); ?></span>
                    <?php foreach ( $notes as $note ) : ?><span class="mmi-site-export-note"><?php echo esc_html( $note ); ?></span><?php endforeach; ?>
                </td>
                <td data-sort="<?php echo (int) $job['size']; ?>"><?php echo $job['size'] ? esc_html( size_format( (int) $job['size'], 1 ) ) : '—'; ?></td>
                <td data-sort="<?php echo (int) $job['link_expires']; ?>">
                    <?php echo $job['link_expires'] ? esc_html( wp_date( 'M j, Y', (int) $job['link_expires'] ) ) : '—'; ?>
                    <?php if ( (int) $job['downloads'] > 0 ) : ?><span class="mmi-site-export-note"><?php echo esc_html( sprintf( _n( '%d download', '%d downloads', (int) $job['downloads'], 'mmi-data-pipeline' ), (int) $job['downloads'] ) ); ?></span><?php endif; ?>
                </td>
                <td class="mmi-site-export-actions">
                    <?php if ( $status === 'done' ) : ?>
                        <button type="button" class="button button-small mmi-site-export-link"><?php echo $job['link_expires'] ? 'New link' : 'Copy link'; ?></button>
                    <?php endif; ?>
                    <?php if ( ! in_array( $status, [ 'queued', 'running', 'expired', 'deleted' ], true ) ) : ?>
                        <button type="button" class="button button-small mmi-site-export-delete">Delete</button>
                    <?php endif; ?>
                </td>
            </tr>
            <?php
        }
        return (string) ob_get_clean();
    }

    /** Records an action in the suite audit log when MMI_Audit_Log is there. */
    private static function audit( string $action, array $args ): void {
        if ( class_exists( 'MMI_Audit_Log' ) ) {
            MMI_Audit_Log::record( 'mmi-data-pipeline', $action, $args );
        }
    }
}
