<?php
/**
 * Step job
 *
 * A long piece of work done in short requests: a folder of its own with
 * job.json (its state), a lock so one request works on it at a time, and named
 * steps that each go on until a deadline. A run cut off anywhere goes on from
 * what was last saved. Restore, content export and content import are jobs.
 *
 * @package MannMade\DataPipeline\Helpers
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class MMI_Step_Job {

    /** Step => what the screen says while it runs. Each has a method step_<name>( float $deadline ): float, the share that is done. */
    const STEPS = [];

    protected string $dir;
    protected array $job;

    final protected function __construct( string $dir, array $job ) {
        $this->dir = $dir;
        $this->job = $job;
    }

    /** Called when a step throws: puts right what it can and ends the job. */
    abstract protected function fail( string $why ): void;

    /**
     * The first job found in the folders $pattern names, or null.
     *
     * @return static|null
     */
    protected static function find( string $pattern ): ?self {
        foreach ( glob( $pattern, GLOB_ONLYDIR ) ?: [] as $dir ) {
            $job = self::read( "$dir/job.json" );
            if ( $job ) {
                return new static( $dir . '/', $job );
            }
        }
        return null;
    }

    protected static function read( string $file ): array {
        $data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a job's own local file
        return is_array( $data ) ? $data : [];
    }

    /** Writes $data as JSON so that a cut-off leaves the file as it was. */
    protected static function write( string $file, array $data ): void {
        $json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( $json === false || file_put_contents( "$file.new", $json ) !== strlen( $json ) || ! rename( "$file.new", $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- atomic swap of a job's own local file
            throw new \RuntimeException( 'Could not write to the wp-content folder (is the disk full?).' );
        }
    }

    /** @return mixed */
    public function get( string $key ) {
        return $this->job[ $key ] ?? null;
    }

    public function set( array $values ): void {
        $this->job = $values + $this->job;
        self::write( $this->dir . 'job.json', $this->job );
    }

    /** Runs $work with the job to itself; false when another request has it. */
    public function alone( callable $work ): bool {
        $lock = fopen( $this->dir . 'lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a lock file; WP_Filesystem has no flock
        if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
            return false;
        }
        $this->job = self::read( $this->dir . 'job.json' ); // what the last holder left
        try {
            $work();
        } finally {
            fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- lets go of the lock
        }
        return true;
    }

    /**
     * Goes on until $deadline. A step that throws ends the job, and one may change the status itself to stop there.
     *
     * @param callable|null $before called each time a step is about to go on
     */
    public function run( float $deadline, ?callable $before = null ): void {
        if ( function_exists( 'set_time_limit' ) ) {
            set_time_limit( 0 ); // audit-ok: run() stops itself at $deadline; the host's clock would cut a file in half
        }
        if ( function_exists( 'ignore_user_abort' ) ) {
            ignore_user_abort( true );
        }
        try {
            $names = array_keys( static::STEPS );
            $after = array_combine( $names, array_merge( array_slice( $names, 1 ), [ '' ] ) );
            while ( $this->job['status'] === 'running' && microtime( true ) < $deadline ) {
                if ( $before ) {
                    $before();
                }
                $share = $this->{ 'step_' . $this->job['step'] }( $deadline );
                if ( $this->job['status'] !== 'running' ) {
                    return;
                }
                if ( $share < 1 ) {
                    $this->set( [ 'share' => $share ] );
                    continue;
                }
                $next = $after[ $this->job['step'] ];
                $this->set( $next === '' ? [ 'status' => 'done', 'share' => 1 ] : [ 'step' => $next, 'share' => 0 ] );
            }
        } catch ( \Throwable $e ) {
            $this->fail( $e->getMessage() );
        }
    }

    /** "Step 2 of 5: Loading the database". */
    public function where(): string {
        $names = array_keys( static::STEPS );
        return sprintf( 'Step %d of %d: %s', array_search( $this->job['step'], $names, true ) + 1, count( $names ), static::STEPS[ $this->job['step'] ] );
    }

    /* ── A file sent in parts ────────────────────────────────────────────── */

    /** Bytes of the job's file that have arrived. */
    public function received(): int {
        $part = $this->job['file'] . '.part';
        clearstatcache( true, $part );
        return is_file( $part ) ? (int) filesize( $part ) : 0;
    }

    /** Adds one part at $offset. True once the file is $total bytes long and has its own name. */
    public function add_part( string $data, int $offset, int $total ): bool {
        $part = $this->job['file'] . '.part';
        if ( $offset !== $this->received() ) {
            return false; // a part sent twice: the answer says where to go on
        }
        if ( file_put_contents( $part, $data, FILE_APPEND ) !== strlen( $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- appends to a file too large for WP_Filesystem
            throw new \RuntimeException( 'Could not save the package (is the disk full?).' );
        }
        $this->set( [ 'total' => $total ] );
        return $this->received() >= $total && rename( $part, $this->job['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- it is whole now
    }

    /** Takes the part this request uploaded; the caller has checked the nonce and the person. True once the file is whole. */
    public function take_part(): bool {
        $file = $_FILES['part']['tmp_name'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification -- PHP's own path, checked on the next line
        if ( ! is_uploaded_file( $file ) ) {
            throw new \RuntimeException( 'That part of the file didn\'t arrive.' );
        }
        $total = absint( $_POST['total'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- checked by the caller
        if ( ! empty( $this->job['total'] ) && (int) $this->job['total'] !== $total ) {
            throw new \RuntimeException( 'This is another file than the one that was being uploaded. Choose that one, or cancel.' );
        }
        return $this->add_part( (string) file_get_contents( $file ), absint( $_POST['offset'] ?? 0 ), $total ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.NonceVerification -- one uploaded part
    }

    /* ── Helpers ─────────────────────────────────────────────────────────── */

    /** Deletes a file, or a folder and everything in it, until $deadline. True when it is gone. */
    protected static function remove( string $path, float $deadline ): bool {
        if ( is_link( $path ) || is_file( $path ) ) {
            return unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a job's own files
        }
        if ( ! is_dir( $path ) ) {
            return true;
        }
        foreach ( array_diff( scandir( $path ) ?: [], [ '.', '..' ] ) as $name ) {
            if ( microtime( true ) >= $deadline || ! self::remove( "$path/$name", $deadline ) ) {
                return false;
            }
        }
        return rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a job's own folders
    }

    /** Records an action in the suite audit log when MMI_Audit_Log is there. */
    protected static function audit( string $action, array $args ): void {
        if ( class_exists( 'MMI_Audit_Log' ) ) {
            MMI_Audit_Log::record( 'mmi-data-pipeline', $action, $args );
        }
    }
}
