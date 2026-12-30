<?php
/**
 * Content export and import on the admin page: what to pack, the packages, and
 * bringing one in. Drives MMI_Content_Export and MMI_Content_Import one short
 * request after another (assets/js/step-job.js).
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Transfer_Admin {

    const EXPORT       = 'mmi_pipeline_content_export';
    const IMPORT       = 'mmi_pipeline_content_import';
    const CLEANUP_HOOK = 'mmi_pipeline_content_cleanup';
    const PART         = 8388608; // Bytes of a package sent at a time, at most.
    const REQUEST_TIME = 15;      // Seconds one request works.
    const FOUND_MAX    = 30;      // Pages a search shows.
    const ROWS_MAX     = 500;     // Rows the plan shows; the rest is done as proposed.

    public static function init(): void {
        add_action( 'wp_ajax_' . self::EXPORT, [ self::class, 'ajax_export' ] );
        add_action( 'wp_ajax_' . self::IMPORT, [ self::class, 'ajax_import' ] );
        add_action( 'admin_post_' . self::EXPORT, [ self::class, 'download' ] );
        add_action( self::CLEANUP_HOOK, [ MMI_Content_Export::class, 'cleanup' ] );
        add_action( self::CLEANUP_HOOK, [ MMI_Content_Import::class, 'cleanup' ] );
    }

    private static function keep_clean(): void {
        if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
        }
    }

    /** What the section's script needs. */
    public static function script_data( string $action ): array {
        return [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'action'  => $action,
            'nonce'   => wp_create_nonce( $action ),
            'part'    => (int) min( self::PART, 0.9 * wp_max_upload_size() ),
        ];
    }

    /** Stops the request unless the person may do this. Imported pages hold any HTML, so it takes unfiltered_html too. */
    private static function check_person( string $action ): void {
        if ( ! current_user_can( 'manage_options' ) || ( $action === self::IMPORT && ! current_user_can( 'unfiltered_html' ) ) ) {
            if ( class_exists( 'MMI_Audit_Log' ) ) {
                MMI_Audit_Log::denied( 'mmi-data-pipeline', $action );
            }
            if ( wp_doing_ajax() ) {
                wp_send_json_error( [ 'message' => 'You are not allowed to do this.' ], 403 );
            }
            wp_die( 'You are not allowed to do this.', '', [ 'response' => 403 ] );
        }
        if ( wp_doing_ajax() ) {
            check_ajax_referer( $action, 'nonce' );
        } else {
            check_admin_referer( $action );
        }
    }

    /** How long a request may work: well inside the host's own limit. */
    private static function until(): float {
        $limit = (int) ini_get( 'max_execution_time' );
        return microtime( true ) + ( $limit > 0 ? min( self::REQUEST_TIME, $limit / 2 ) : self::REQUEST_TIME );
    }

    /** Runs $work with $job to itself. Someone else at it is no error while it only goes on. */
    private static function alone( MMI_Step_Job $job, callable $work, bool $quiet ): void {
        if ( ! $job->alone( $work ) && ! $quiet ) {
            throw new \RuntimeException( 'This is being worked on in another window.' );
        }
    }

    /* ── Export ──────────────────────────────────────────────────────────── */

    /** AJAX: one thing the Content export section asks for (`do`). Answers with its packages as they are now. */
    public static function ajax_export(): void {
        self::check_person( self::EXPORT );
        $do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
        if ( $do === 'find' ) {
            wp_send_json_success( [ 'found' => self::find( sanitize_key( wp_unslash( $_POST['type'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) ) ) ] );
        }
        try {
            if ( $do === 'start' ) {
                if ( self::running() ) {
                    throw new \RuntimeException( 'Another export is under way. Wait for it, or cancel it.' );
                }
                self::keep_clean();
                MMI_Content_Export::begin( self::choice() );
            } elseif ( $do === 'step' && self::running() ) {
                $job = self::running();
                self::alone( $job, fn() => $job->run( self::until() ), true );
            } elseif ( $do === 'clear' && self::running() ) {
                $job = self::running();
                self::alone( $job, [ $job, 'delete' ], false );
            } elseif ( $do === 'delete' ) {
                $job = MMI_Content_Export::job( sanitize_text_field( wp_unslash( $_POST['job'] ?? '' ) ) );
                if ( $job ) {
                    self::alone( $job, [ $job, 'delete' ], false );
                }
            }
        } catch ( \RuntimeException $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage(), 'html' => self::render_export() ] );
        }
        wp_send_json_success( [ 'html' => self::render_export() ] );
    }

    private static function running(): ?MMI_Content_Export {
        foreach ( MMI_Content_Export::all() as $job ) {
            if ( $job->get( 'status' ) === 'running' ) {
                return $job;
            }
        }
        return null;
    }

    /** What the person ticked, from the request (nonce checked in check_person()). */
    private static function choice(): array {
        $asked = json_decode( (string) wp_unslash( $_POST['choice'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- JSON, each part cleaned below
        $types = [];
        foreach ( (array) ( $asked['types'] ?? [] ) as $type => $ids ) {
            $types[ sanitize_key( (string) $type ) ] = is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : true;
        }
        return [
            'types'      => $types,
            'taxonomies' => array_map( 'sanitize_key', array_filter( (array) ( $asked['taxonomies'] ?? [] ), 'is_string' ) ),
            'menus'      => array_values( array_filter( array_map( 'absint', (array) ( $asked['menus'] ?? [] ) ) ) ),
            'media'      => ! empty( $asked['media'] ),
            'theme'      => ! empty( $asked['theme'] ),
        ];
    }

    /** @return array<int, array{id: int, title: string}> newest first, or those whose title has $search */
    private static function find( string $type, string $search ): array {
        if ( ! isset( MMI_Content_Records::types()[ $type ] ) ) {
            return [];
        }
        $posts = get_posts( [ 'post_type' => $type, 'post_status' => MMI_Content_Export::STATUSES, 'posts_per_page' => self::FOUND_MAX, 's' => $search, 'search_columns' => [ 'post_title' ], 'orderby' => $search === '' ? 'modified' : 'relevance' ] );
        return array_map( fn( $post ) => [ 'id' => $post->ID, 'title' => ( get_the_title( $post ) ?: '(no title)' ) . ( $post->post_status === 'publish' ? '' : ' — ' . ( get_post_status_object( $post->post_status )->label ?? '' ) ) ], $posts );
    }

    /** Sends a package to the person who asked for it. */
    public static function download(): void {
        self::check_person( self::EXPORT );
        $job = MMI_Content_Export::job( sanitize_text_field( wp_unslash( $_GET['job'] ?? '' ) ) );
        if ( ! $job || $job->get( 'status' ) !== 'done' || ! is_file( $job->get( 'file' ) ) ) {
            wp_die( 'This package is gone. Make it again.', '', [ 'response' => 404 ] );
        }
        if ( class_exists( 'MMI_Audit_Log' ) ) {
            MMI_Audit_Log::record( 'mmi-data-pipeline', 'content_export.download', [ 'details' => [ 'job' => $job->get( 'id' ) ] ] );
        }
        MMI_Site_Export::send( $job->get( 'file' ), sanitize_title( get_bloginfo( 'name' ) ) . '-content-' . wp_date( 'Y-m-d', (int) $job->get( 'created' ) ) . '.zip' );
    }

    public static function render_export(): string {
        return self::view( 'content-export-state', [ 'jobs' => MMI_Content_Export::all(), 'running' => self::running() ] );
    }

    /** "12 pages, 3 images": what a package holds. */
    public static function holds( array $counts ): string {
        $parts = [];
        foreach ( $counts as $kind => $count ) {
            $type    = get_post_type_object( $kind );
            $label   = [ 'attachment' => _n( 'file', 'files', $count, 'mmi-data-pipeline' ), 'term' => _n( 'term', 'terms', $count, 'mmi-data-pipeline' ), 'menu' => _n( 'menu', 'menus', $count, 'mmi-data-pipeline' ) ][ $kind ]
                ?? ( $type ? strtolower( $count === 1 ? $type->labels->singular_name : $type->labels->name ) : $kind );
            $parts[] = number_format_i18n( $count ) . ' ' . $label;
        }
        return implode( ', ', $parts );
    }

    private static function view( string $name, array $data ): string {
        ob_start();
        ( static function () use ( $name, $data ) {
            include MMI_PIPELINE_PATH . "admin/views/partials/$name.php";
        } )();
        return (string) ob_get_clean();
    }

    /* ── Import ──────────────────────────────────────────────────────────── */

    /** AJAX: one thing the Content import section asks for (`do`). Answers with the section as it is now. */
    public static function ajax_import(): void {
        self::check_person( self::IMPORT );
        $do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
        try {
            $job = MMI_Content_Import::current();
            if ( $do === 'upload' ) {
                self::take_upload( $job );
            } elseif ( $job && in_array( $do, [ 'start', 'step', 'undo', 'clear' ], true ) ) {
                self::alone( $job, fn() => self::work_on( $job, $do ), $do === 'step' || $do === 'undo' );
            }
        } catch ( \RuntimeException $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage(), 'html' => self::render_import() ] );
        }
        $job = MMI_Content_Import::current();
        wp_send_json_success( [ 'html' => self::render_import(), 'status' => $job ? $job->get( 'status' ) : '', 'received' => $job ? $job->received() : 0 ] );
    }

    private static function take_upload( ?MMI_Content_Import $job ): void {
        if ( $job && $job->get( 'status' ) !== 'receiving' ) {
            throw new \RuntimeException( 'Another import is still here. Clear it first.' );
        }
        self::keep_clean();
        $job = $job ?? MMI_Content_Import::begin();
        self::alone( $job, function () use ( $job ) {
            if ( $job->take_part() ) {
                $job->check();
            }
        }, false );
    }

    private static function work_on( MMI_Content_Import $job, string $do ): void {
        if ( $do === 'start' ) {
            $choices = json_decode( (string) wp_unslash( $_POST['choices'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- JSON; start() takes only the words it knows. Nonce: check_person()
            $styles  = sanitize_key( $_POST['styles'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification -- as above
            $job->start( array_filter( (array) $choices, 'is_string' ), in_array( $styles, [ 'all', 'none' ], true ) ? $styles : 'missing' );
        } elseif ( $do === 'step' ) {
            $job->run( self::until() );
        } elseif ( $do === 'undo' ) {
            $job->undo( self::until() );
        } elseif ( $job->get( 'started' ) && ! in_array( $job->get( 'status' ), [ 'done', 'undone' ], true ) ) {
            throw new \RuntimeException( 'This import has already changed pages. Let it finish, then use Undo.' );
        } elseif ( $job->get( 'status' ) === 'done' && sanitize_key( $_POST['seen'] ?? '' ) !== 'done' ) { // phpcs:ignore WordPress.Security.NonceVerification -- as above
            throw new \RuntimeException( 'The import had already finished. Undo takes it back.' ); // a page that still showed Cancel
        } else {
            $job->clear();
        }
    }

    public static function render_import(): string {
        $job  = MMI_Content_Import::current();
        $rows = $job && in_array( $job->get( 'status' ), [ 'checked', 'done' ], true ) ? $job->rows() : [];
        return self::view( 'content-import-state', [ 'job' => $job, 'status' => $job ? $job->get( 'status' ) : 'none', 'rows' => $rows ] );
    }

    /**
     * The plan as the screen tells it.
     *
     * @return array{listed: array[], more: int, counts: array<string, int>, left: string[]}
     *         listed: pages and menus that would be added or changed; counts: "add", "update", "same" and, for what comes
     *         along, "files", "terms"; left: why something can't come, and what
     */
    public static function plan( array $rows ): array {
        $plan = [ 'listed' => [], 'more' => 0, 'counts' => [ 'add' => 0, 'update' => 0, 'same' => 0, 'files' => 0, 'terms' => 0 ], 'left' => [] ];
        foreach ( $rows as $row ) {
            $does = in_array( $row['do'], [ 'add', 'update' ], true );
            if ( $row['do'] === 'skip' ) {
                $plan['left'][ $row['why'] ?? '' ][] = $row['title'] ?? $row['id'];
            } elseif ( $row['kind'] === 'term' || $row['type'] === 'attachment' ) {
                $plan['counts'][ $row['kind'] === 'term' ? 'terms' : 'files' ] += (int) $does;
            } else {
                $plan['counts'][ $row['do'] ]++;
                if ( $does && count( $plan['listed'] ) < self::ROWS_MAX ) {
                    $plan['listed'][] = $row;
                } elseif ( $does ) {
                    $plan['more']++;
                }
            }
        }
        $plan['left'] = array_map( fn( $why, $names ) => $why . ' ' . MMI_Site_Package::list_of( $names ), array_keys( $plan['left'] ), $plan['left'] );
        return $plan;
    }

    /** "text, 2 custom fields": what would change, in a person's words. */
    public static function changes( array $changes ): string {
        $words  = [ 'title' => 'title', 'slug' => 'address', 'status' => 'status', 'content' => 'text', 'excerpt' => 'excerpt', 'parent' => 'parent page', 'author' => 'author', 'date' => 'date', 'password' => 'password', 'items' => 'menu items', 'field _bricks_page_content_2' => 'Bricks page', 'field _bricks_page_header_2' => 'Bricks header', 'field _bricks_page_footer_2' => 'Bricks footer', 'field _thumbnail_id' => 'featured image' ];
        $said   = array_values( array_unique( array_intersect_key( $words, array_flip( $changes ) ) ) );
        $fields = count( preg_grep( '/^field /', array_diff( $changes, array_keys( $words ) ) ) );
        if ( $fields ) {
            $said[] = sprintf( _n( '%d custom field', '%d custom fields', $fields, 'mmi-data-pipeline' ), $fields );
        }
        if ( array_filter( $changes, 'taxonomy_exists' ) ) {
            $said[] = 'categories or tags';
        }
        return $said ? implode( ', ', $said ) : 'settings';
    }
}
