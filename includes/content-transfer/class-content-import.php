<?php
/**
 * Content import
 *
 * Brings a package from MMI_Content_Export into this site: adds what isn't
 * here, updates what is, deletes nothing. It first works out what each page
 * and menu in the package is on this site and what would change, and stops
 * there until a person agrees. Everything it writes over is saved first, so
 * Undo puts it back for KEEP_DAYS.
 *
 * What a thing is here: the one an earlier import made from it, else (for a
 * package made on this very site) itself, else the page at the same address,
 * the term with the same slug, or the image with the same name and bytes.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Import extends MMI_Step_Job {

    const KEEP_DAYS = 7;
    const ABANDONED = 2; // Days until an import nobody finished is cleared away.
    const STEPS     = [
        'match'   => 'Looking for what is already here',
        'compare' => 'Comparing it with the package',
        'media'   => 'Adding images and files',
        'terms'   => 'Adding categories and tags',
        'styles'  => 'Adding classes, colors and variables',
        'places'  => 'Making a place for new pages and menus',
        'fill'    => 'Filling them in',
        'menus'   => 'Setting up menus',
        'finish'  => 'Finishing',
    ];

    /** One row for each post, term and menu in the package: see row(). */
    private ?array $plan = null;
    /** Kind => ID in the package => ID here. Below zero: will be added. 0: isn't here. Also 'renamed': file in the package's uploads => file here, and 'as': an image's file names here. */
    private array $ids = [];
    private ?MMI_Package_Reader $package = null;
    /** @var array<string, int>|null origin => post or term here */
    private ?array $origins = null;
    private ?MMI_Content_References $refs = null;
    /** @var callable|null see addresses(); made again when a file gets another name */
    private $address = null;

    /* ── The job ─────────────────────────────────────────────────────────── */

    private static function folder(): string {
        $dir = mmi_shared_lib_private_subdir( 'content-imports' );
        if ( $dir === '' ) {
            throw new \RuntimeException( 'The uploads folder isn\'t writable, so nothing can be brought in.' );
        }
        return trailingslashit( $dir );
    }

    /** The site's import, whatever state it is in, or null. There is one at a time. */
    public static function current(): ?self {
        return self::find( self::folder() . '*' );
    }

    public static function begin( string $file = '' ): self {
        if ( self::current() ) {
            throw new \RuntimeException( 'Another import is still here. Clear it first.' );
        }
        $dir = self::folder() . bin2hex( random_bytes( 8 ) ) . '/';
        wp_mkdir_p( $dir . 'before' );
        $job = new self( $dir, [] );
        $job->set( [ 'status' => 'receiving', 'file' => $file !== '' ? $file : $dir . 'package.zip', 'step' => '', 'share' => 0, 'error' => '', 'notes' => [], 'created' => time() ] );
        return $job;
    }

    private function package(): MMI_Package_Reader {
        return $this->package ??= new MMI_Package_Reader( $this->job['file'] );
    }

    /** The package has arrived: reads what it says about itself and starts working out what it would do here. */
    public function check(): void {
        try {
            $files    = $this->package()->files();
            $manifest = $this->package()->read_manifest( MMI_Content_Export::FORMAT );
            if ( ( $manifest['kind'] ?? '' ) !== 'content' || ! is_array( $manifest['content'] ?? null ) ) {
                throw new \RuntimeException( isset( $manifest['database'] ) ? 'This package holds a whole site. Put it in place under Export, Restore a site.' : 'This isn\'t a package Content export made.' );
            }
            $manifest = $this->package()->json( 'manifest.json' );
            $needs    = (int) ( 1.2 * array_sum( $files ) ); // the files, and room for the records and what Undo keeps
            $free     = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- some hosts forbid the question
            if ( $free !== false && $free < $needs ) {
                throw new \RuntimeException( sprintf( 'This needs %s of free space and there is %s.', size_format( $needs ), size_format( $free ) ) );
            }
        } catch ( \RuntimeException $e ) {
            $this->set( [ 'status' => 'refused', 'error' => $e->getMessage() ] );
            self::audit( 'content_import.refuse', [ 'outcome' => 'denied', 'details' => [ 'why' => $e->getMessage() ] ] );
            return;
        }
        $this->set( [ 'status' => 'running', 'step' => 'match', 'at' => 0, 'manifest' => array_intersect_key( $manifest, array_flip( [ 'made', 'site', 'theme', 'versions', 'counts', 'front' ] ) ) ] );
    }

    protected function fail( string $why ): void {
        $started = isset( $this->job['started'] );
        if ( class_exists( 'MMI_Logger' ) ) {
            MMI_Logger::error( 'Content import failed', [ 'step' => $this->job['step'], 'error' => $why ], 'general', 'MMI_Content_Import' );
        }
        self::audit( 'content_import.finish', [ 'outcome' => 'failure', 'details' => [ 'step' => $this->job['step'], 'error' => $why ] ] );
        // Stopped part-way: Undo takes away what it did so far.
        $this->set( $started ? [ 'status' => 'done', 'error' => $why, 'finished' => time() ] : [ 'status' => 'refused', 'error' => $why ] );
    }

    /* ── The plan ────────────────────────────────────────────────────────── */

    private function load(): void {
        $this->plan ??= self::read( $this->dir . 'plan.json' );
        $this->ids    = $this->ids ?: self::read( $this->dir . 'ids.json' ) + [ 'post' => [], 'term' => [], 'class' => [], 'renamed' => [] ];
    }

    private function save_plan(): void {
        self::write( $this->dir . 'ids.json', $this->ids );
        self::write( $this->dir . 'plan.json', $this->plan );
    }

    /**
     * The rows of the plan: kind, id, type, title, path, how it was found, to (its ID here, 0 for none), changes, why, and
     * do: add, update, same (nothing to do), use (this site's own, left alone) or skip.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array {
        $this->load();
        return (array) $this->plan;
    }

    /**
     * Goes through the plan's rows from where the last request stopped, saving every couple of seconds.
     *
     * @param callable( array ): array $work a row => the row
     */
    private function each( float $deadline, callable $work ): float {
        $saved = microtime( true );
        for ( $at = (int) ( $this->job['at'] ?? 0 ); $at < count( $this->plan ); ) {
            $this->plan[ $at ] = $work( $this->plan[ $at ] );
            $at++;
            if ( microtime( true ) >= $deadline || microtime( true ) - $saved > 2 ) {
                $this->save_plan();
                $this->set( [ 'at' => $at ] );
                $saved = microtime( true );
                if ( $saved >= $deadline ) {
                    return min( 0.99, $at / count( $this->plan ) );
                }
            }
        }
        $this->save_plan();
        $this->set( [ 'at' => 0 ] );
        return 1.0;
    }

    /** Works on the rows of $kind that are to be done one of the ways in $do. */
    private function each_of( float $deadline, string $kind, array $do, callable $work ): float {
        $this->load();
        return $this->each( $deadline, fn( array $row ): array => $row['kind'] === $kind && in_array( $row['do'], $do, true ) ? $work( $row ) : $row );
    }

    private function record( array $row ): array {
        return $this->package()->json( "content/{$row['kind']}s/{$row['id']}.json" );
    }

    protected function step_match( float $deadline ): float {
        $this->load();
        if ( ! $this->plan ) {
            // Undo goes through this backwards: a term goes after the pages that have it.
            foreach ( [ 'term' => 'terms', 'post' => 'posts', 'menu' => 'menus' ] as $kind => $list ) {
                foreach ( (array) ( $this->package()->json( 'manifest.json' )['content'][ $list ] ?? [] ) as $id ) {
                    $this->plan[] = [ 'kind' => $kind, 'id' => (int) $id, 'do' => 'skip' ];
                }
            }
            $this->plan = $this->plan ?: [];
        }
        $share = $this->each( $deadline, fn( array $row ): array => $this->match( $row ) );
        if ( $share >= 1 ) {
            $this->match_outside();
            $this->ids['class'] = MMI_Content_Styles::twins( $this->package()->json( 'content/styles.json' ) );
            $this->save_plan();
        }
        return $share;
    }

    private function match( array $row ): array {
        $record = $this->record( $row );
        $row   += [ 'type' => (string) ( $record['type'] ?? $record['taxonomy'] ?? 'nav_menu' ), 'title' => (string) ( $record['title'] ?? $record['name'] ?? '' ), 'path' => (string) ( $record['path'] ?? $record['slug'] ), 'how' => '', 'to' => 0, 'changes' => [], 'why' => '' ];
        $can    = $row['kind'] === 'post' ? isset( self::allowed_types()[ $row['type'] ] ) : ( $row['kind'] === 'menu' || isset( MMI_Content_Records::taxonomies()[ $row['type'] ] ) );
        if ( ! $can ) {
            $row['why'] = $row['kind'] === 'post' ? "This site has no content type \"{$row['type']}\"." : "This site has no taxonomy \"{$row['type']}\".";
            $this->remember( $row, 0 );
            return $row;
        }
        [ $row['how'], $row['to'] ] = $this->find_here( $row, $record );
        // A term with the same slug or an image with the same bytes is this site's own: used, not changed.
        $row['do'] = ! $row['to'] ? 'add' : ( in_array( $row['how'], [ 'slug', 'file' ], true ) ? 'use' : 'update' );
        $this->remember( $row, $row['to'] ?: -$row['id'] );
        if ( $row['to'] && $row['type'] === 'attachment' ) {
            $this->ids['renamed'] = MMI_Content_Files::same_as( $record['file'], MMI_Content_Records::read_post( $row['to'] )['file'] ) + $this->ids['renamed'];
        }
        return $row;
    }

    private function remember( array $row, int $id ): void {
        $this->ids[ $row['kind'] === 'post' ? 'post' : 'term' ][ $row['id'] ] = $id;
    }

    /** @return array<string, int> */
    private static function allowed_types(): array {
        return array_filter( array_fill_keys( array_merge( array_keys( MMI_Content_Records::types() ), MMI_Content_Export::COMES_ALONG ), 1 ), 'post_type_exists', ARRAY_FILTER_USE_KEY );
    }

    /** @return array{0: string, 1: int} how it was found, and its ID here (0: it isn't) */
    private function find_here( array $row, array $record ): array {
        $site    = MMI_Content_Records::site( (string) ( $this->job['manifest']['site']['url'] ?? '' ) );
        $here    = MMI_Content_Records::here();
        $origins = array_filter( [ $site . '|' . $row['id'], (string) ( $record['origin'] ?? '' ) ] );
        foreach ( $origins as $origin ) {
            $id = $this->origins()[ ( $row['kind'] === 'post' ? 'post ' : 'term ' ) . $origin ] ?? 0;
            [ $from, $was ] = explode( '|', $origin ) + [ 1 => 0 ];
            if ( ! $id && $from === $here && self::is_still( $row, (int) $was, (string) $record['slug'] ) ) {
                $id = (int) $was; // the package was made here, or from a copy of this
            }
            if ( $id && ( $row['kind'] !== 'post' || get_post_type( $id ) === $row['type'] ) ) {
                return [ 'origin', $id ];
            }
        }
        if ( $row['kind'] === 'term' ) {
            $term = get_term_by( 'slug', $record['slug'], $row['type'] );
            return [ 'slug', $term ? $term->term_id : 0 ];
        }
        if ( $row['kind'] === 'menu' ) {
            $menu = wp_get_nav_menu_object( $record['slug'] );
            return [ 'path', $menu ? $menu->term_id : 0 ];
        }
        return $row['type'] === 'attachment' ? [ 'file', $this->find_file( $record ) ] : [ 'path', self::find_page( $row['type'], $row['path'], $record ) ];
    }

    /** Whether $id here is the thing itself: the same kind, under the same slug. */
    private static function is_still( array $row, int $id, string $slug ): bool {
        if ( $row['kind'] === 'post' ) {
            return get_post_type( $id ) === $row['type'] && get_post_status( $id ) !== 'trash' && get_post_field( 'post_name', $id ) === $slug;
        }
        $term = get_term( $id );
        return $term instanceof \WP_Term && $term->taxonomy === $row['type'] && $term->slug === $slug;
    }

    /** @return array<string, int> "post <origin>" and "term <origin>" => ID, of everything an import made here */
    private function origins(): array {
        if ( $this->origins === null ) {
            global $wpdb;
            $this->origins = [];
            // audit-ok: only what imports made has this key, and it is indexed
            foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_value AS origin, m.post_id AS id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status <> 'trash' ORDER BY m.post_id DESC", MMI_Content_Records::ORIGIN ) ) as $row ) {
                $this->origins[ 'post ' . $row->origin ] = (int) $row->id;
            }
            foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_value AS origin, term_id AS id FROM {$wpdb->termmeta} WHERE meta_key = %s ORDER BY term_id DESC", MMI_Content_Records::ORIGIN ) ) as $row ) {
                $this->origins[ 'term ' . $row->origin ] = (int) $row->id;
            }
        }
        return $this->origins;
    }

    private static function find_page( string $type, string $path, array $record = [] ): int {
        global $wpdb;
        if ( $path === '' ) {
            return 0;
        }
        if ( is_post_type_hierarchical( $type ) ) {
            $page = get_page_by_path( $path, OBJECT, $type );
            return $page && $page->post_type === $type && $page->post_status !== 'trash' ? $page->ID : 0; // an attachment can answer too
        }
        $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) LIMIT 1", $path, $type ) );
        // A header and a page template can share a slug, and are not the same thing.
        $kind = $record['meta']['_bricks_template_type'][0] ?? '';
        return $id && ( $kind === '' || get_post_meta( $id, '_bricks_template_type', true ) === $kind ) ? $id : 0;
    }

    /** An image here with the same name and the very same bytes, whichever month's folder it is in. */
    private function find_file( array $record ): int {
        static $files = null;
        if ( $files === null ) {
            global $wpdb;
            $files = [];
            foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file'" ) as $row ) { // audit-ok: once per request, one short text per image
                $files[ basename( $row->meta_value ) ][] = [ (int) $row->post_id, $row->meta_value ];
            }
        }
        $sum = $this->package()->sum( 'media/' . $record['file']['path'] );
        foreach ( $files[ basename( $record['file']['path'] ) ] ?? [] as [ $id, $path ] ) {
            $file = trailingslashit( wp_get_upload_dir()['basedir'] ) . $path;
            if ( is_file( $file ) && hash_file( 'sha256', $file ) === $sum ) {
                return $id;
            }
        }
        return 0;
    }

    /** Pages the content links to that aren't in the package: the page here at the same address, if there is one. */
    private function match_outside(): void {
        global $wpdb;
        $gone = [];
        foreach ( $this->package()->json( 'content/outside.json' ) as $id => $post ) {
            $path = (string) ( $post['path'] ?? '' );
            $type = (string) ( $post['type'] ?? '' );
            $to   = $type === 'attachment'
                ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $path ) ) // audit-ok: only what a package links to and doesn't bring
                : ( post_type_exists( $type ) ? self::find_page( $type, $path ) : 0 );
            $this->ids['post'][ $id ] = $to;
            if ( ! $to ) {
                $gone[] = (string) ( $post['title'] ?? $path );
            }
        }
        $this->set( [ 'gone' => $gone ] );
    }

    /** What the package's $kind $id is here. Unknown there too: 0, so a link leads nowhere instead of to another page. */
    private function here( string $kind, $id ) {
        if ( $kind === 'class' ) {
            return $this->ids['class'][ $id ] ?? $id;
        }
        return $this->ids[ $kind ][ (int) $id ] ?? 0;
    }

    /** A record with this site's IDs and addresses. */
    private function mapped( array $row, array $record ): array {
        if ( isset( $record['author'] ) && ! get_user_by( 'login', $record['author'] ) ) {
            unset( $record['author'] ); // nobody by that name here: whoever imports, or whoever it was
        }
        return $row['kind'] === 'menu' ? MMI_Content_Records::map_menu( $record, $this->refs(), $this->addresses() ) : MMI_Content_Records::map( $record, $this->refs(), $this->addresses() );
    }

    private function refs(): MMI_Content_References {
        return $this->refs ??= new MMI_Content_References( fn( string $kind, $id ) => $this->here( $kind, $id ), (string) $this->job['manifest']['site']['url'] );
    }

    /** The package's classes, colors and the rest, with this site's IDs and addresses. */
    private function styles(): array {
        return array_map( fn( $items ) => MMI_Content_Records::strings( $this->refs()->bricks( (array) $items ), $this->addresses() ), $this->package()->json( 'content/styles.json' ) );
    }

    /** @return callable( string ): string changes the old site's addresses, and those of files that got another name here */
    private function addresses(): callable {
        if ( $this->address ) {
            return $this->address;
        }
        $site     = $this->job['manifest']['site'];
        $uploads  = (string) wp_get_upload_dir()['baseurl'];
        $urls     = array_filter( [ untrailingslashit( (string) ( $site['uploads'] ?? '' ) ) => $uploads, untrailingslashit( (string) $site['url'] ) => untrailingslashit( home_url() ) ], fn( $new, $old ) => $old !== '' && $new !== $old, ARRAY_FILTER_USE_BOTH );
        $replacer = $urls ? new MMI_Address_Replacer( $urls, [] ) : null;
        $folder   = preg_replace( '#^https?:#i', '', $uploads ) . '/';
        $renamed  = [];
        foreach ( $this->ids['renamed'] as $old => $new ) {
            $renamed[ $folder . $old ]                             = $folder . $new;
            $renamed[ str_replace( '/', '\/', $folder . $old ) ] = str_replace( '/', '\/', $folder . $new );
        }
        return $this->address = function ( string $text ) use ( $replacer, $renamed ): string {
            $text = $replacer ? $replacer->replace( $text ) : $text;
            return $renamed ? strtr( $text, $renamed ) : $text;
        };
    }

    private static function read_here( array $row ): ?array {
        return $row['kind'] === 'post' ? MMI_Content_Records::read_post( $row['to'] ) : ( $row['kind'] === 'term' ? MMI_Content_Records::read_term( $row['to'] ) : MMI_Content_Records::read_menu( $row['to'] ) );
    }

    protected function step_compare( float $deadline ): float {
        $this->load();
        $share = $this->each( $deadline, function ( array $row ): array {
            if ( $row['do'] === 'update' ) {
                $record         = $this->record( $row );
                $now            = self::read_here( $row );
                $row['changes'] = MMI_Content_Records::differs( $this->mapped( $row, $record ), (array) $now );
                if ( isset( $record['file'] ) && $this->file_differs( $record, (array) $now ) ) {
                    $row['changes'][] = 'file';
                }
                $row['do'] = $row['changes'] ? 'update' : 'same';
            }
            return $row;
        } );
        if ( $share >= 1 ) {
            $this->set( [ 'status' => 'checked', 'step' => 'media', 'share' => 0, 'styles' => MMI_Content_Styles::compare( $this->styles() ) ] );
        }
        return $share;
    }

    private function file_differs( array $record, array $now ): bool {
        $file = trailingslashit( wp_get_upload_dir()['basedir'] ) . ( $now['file']['path'] ?? '' );
        return ! is_file( $file ) || hash_file( 'sha256', $file ) !== $this->package()->sum( 'media/' . $record['file']['path'] );
    }

    /* ── What the person decides ─────────────────────────────────────────── */

    /**
     * Starts the import as agreed.
     *
     * @param array<string, string> $choices "post-12" => add, update or skip, for rows where the person chose
     * @param string                $styles  missing (add what isn't here), all (replace this site's too) or none
     */
    public function start( array $choices, string $styles ): void {
        if ( $this->job['status'] !== 'checked' ) {
            throw new \RuntimeException( 'This import can\'t be started.' );
        }
        $this->load();
        foreach ( $this->plan as $i => $row ) {
            $do = $choices[ $row['kind'] . '-' . $row['id'] ] ?? '';
            if ( $do === '' || ! in_array( $row['do'], [ 'add', 'update' ], true ) || $do === $row['do'] || ! in_array( $do, [ 'add', 'skip' ], true ) ) {
                continue;
            }
            $this->plan[ $i ]['do'] = $do;
            if ( $do === 'add' ) {
                $this->plan[ $i ]['to'] = 0;
                $this->remember( $row, -$row['id'] );
            } else {
                $this->plan[ $i ]['why'] = 'You left it out.';
                $this->remember( $row, (int) $row['to'] );
            }
        }
        $this->save_plan();
        $this->set( [ 'status' => 'running', 'step' => 'media', 'at' => 0, 'share' => 0, 'bring_styles' => $styles, 'started' => time() ] );
        self::audit( 'content_import.start', [ 'details' => [ 'site' => $this->job['manifest']['site']['url'] ?? '' ] ] );
    }

    /** Not while an import is under way: WP_IMPORTING tells other plugins not to announce each page as news. */
    public function run( float $deadline, ?callable $before = null ): void {
        if ( ! defined( 'WP_IMPORTING' ) ) {
            define( 'WP_IMPORTING', true );
        }
        wp_defer_term_counting( true );
        try {
            parent::run( $deadline, $before );
        } finally {
            wp_defer_term_counting( false );
        }
    }

    /* ── Writing ─────────────────────────────────────────────────────────── */

    private function origin( array $row ): string {
        return MMI_Content_Records::site( (string) $this->job['manifest']['site']['url'] ) . '|' . $row['id'];
    }

    /** What a request that was cut off had already added for this row, or 0. */
    private function made_before( array $row ): int {
        $id = $this->origins()[ ( $row['kind'] === 'post' ? 'post ' : 'term ' ) . $this->origin( $row ) ] ?? 0;
        return $id && $row['how'] !== 'origin' ? $id : 0;
    }

    /** Saves what is here before it is written over, once. */
    private function keep( array $row ): void {
        $file = "{$this->dir}before/{$row['kind']}-{$row['id']}.json";
        if ( ! is_file( $file ) ) {
            self::write( $file, (array) self::read_here( $row ) );
        }
    }

    private function note( string $about, string $what ): void {
        $notes             = $this->job['trouble'] ?? [];
        $notes[ $about ][] = $what;
        $this->set( [ 'trouble' => $notes ] );
    }

    protected function step_media( float $deadline ): float {
        return $this->each_of( $deadline, 'post', [ 'add', 'update' ], function ( array $row ): array {
            if ( $row['type'] !== 'attachment' || ( $row['do'] === 'update' && ! in_array( 'file', $row['changes'], true ) ) ) {
                return $row;
            }
            $record = $this->record( $row );
            $files  = new MMI_Content_Files( $this->package(), $record );
            $wrong  = $files->refusal();
            if ( $wrong !== '' ) {
                $this->note( 'files', $row['title'] . ' (' . $wrong . ')' );
                $this->remember( $row, (int) $row['to'] );
                return [ 'do' => $row['to'] ? 'same' : 'skip', 'why' => $wrong ] + $row;
            }
            // The names are settled and saved first: a request cut off here leaves no file behind, and no size without a note.
            $as                               = $this->ids['as'][ $row['id'] ] ?? $files->free_names();
            $this->ids['as'][ $row['id'] ] = $as;
            $this->ids['renamed']             = $files->renamed( $as ) + $this->ids['renamed'];
            $this->address                    = null;
            $this->save_plan();
            if ( $row['do'] === 'update' ) {
                $this->keep( $row );
                $files->replace( $as, $row['to'], $this->dir . 'before/files/' );
                return $row;
            }
            $row['to'] = $files->add( $as, $this->made_before( $row ), $this->origin( $row ) );
            $this->remember( $row, $row['to'] );
            return $row;
        } );
    }

    protected function step_terms( float $deadline ): float {
        $this->load();
        if ( empty( $this->job['terms_added'] ) ) {
            $share = $this->each_of( $deadline, 'term', [ 'add' ], function ( array $row ): array {
                $row['to'] = $this->made_before( $row ) ?: MMI_Content_Records::add_term( $this->record( $row ), $this->origin( $row ) );
                $this->remember( $row, $row['to'] );
                return $row;
            } );
            if ( $share >= 1 ) {
                $this->set( [ 'terms_added' => true ] );
            }
            return min( 0.5, $share / 2 );
        }
        // Now that all are here, their parents are too.
        return $this->each_of( $deadline, 'term', [ 'add', 'update' ], function ( array $row ): array {
            $want = $this->mapped( $row, $this->record( $row ) );
            if ( MMI_Content_Records::differs( $want, (array) self::read_here( $row ) ) ) {
                if ( $row['do'] === 'update' ) {
                    $this->keep( $row );
                }
                MMI_Content_Records::write_term( $row['to'], $want );
            }
            return $row;
        } );
    }

    protected function step_styles( float $deadline ): float {
        if ( $this->job['bring_styles'] === 'none' || is_file( $this->dir . 'before/styles.json' ) ) {
            return 1.0;
        }
        $this->load();
        self::write( $this->dir . 'before/styles.json', MMI_Content_Styles::write( $this->styles(), $this->job['bring_styles'] === 'all' ) );
        return 1.0;
    }

    /** Adds every page and menu empty, so that whatever points to one can be given its ID. */
    protected function step_places( float $deadline ): float {
        $this->load();
        return $this->each( $deadline, function ( array $row ): array {
            if ( $row['do'] === 'add' && ! $row['to'] ) {
                $row['to'] = $this->made_before( $row ) ?: ( $row['kind'] === 'menu' ? MMI_Content_Records::add_menu( $row['title'], $this->origin( $row ) ) : MMI_Content_Records::add_post( $row['type'], $row['title'], $this->origin( $row ) ) );
                $this->remember( $row, $row['to'] );
            }
            return $row;
        } );
    }

    protected function step_fill( float $deadline ): float {
        return $this->each_of( $deadline, 'post', [ 'add', 'update', 'same' ], function ( array $row ): array {
            $want = $this->mapped( $row, $this->record( $row ) );
            if ( ! MMI_Content_Records::differs( $want, (array) self::read_here( $row ) ) ) {
                return $row;
            }
            if ( $row['do'] !== 'add' ) {
                $this->keep( $row );
                $row['do'] = 'update';
            }
            MMI_Content_Records::write_post( $row['to'], $want );
            if ( $row['how'] === 'path' && $row['do'] === 'update' ) {
                update_post_meta( $row['to'], MMI_Content_Records::ORIGIN, wp_slash( $this->origin( $row ) ) );
            }
            // Another plugin can refuse or change what is saved: say so instead of guessing.
            $wrong = MMI_Content_Records::differs( $want, (array) self::read_here( $row ) );
            if ( $wrong ) {
                $this->note( 'changed', ( $row['title'] ?: $row['path'] ) . ' (' . implode( ', ', $wrong ) . ')' );
            }
            $code = preg_match_all( '/"signature":"/', (string) wp_json_encode( $want['meta'] ?? [] ) );
            if ( $code ) {
                $this->set( [ 'code' => (int) ( $this->job['code'] ?? 0 ) + $code ] );
            }
            return $row;
        } );
    }

    protected function step_menus( float $deadline ): float {
        return $this->each_of( $deadline, 'menu', [ 'add', 'update', 'same' ], function ( array $row ): array {
            $record = $this->record( $row );
            $want = array_diff_key( $this->mapped( $row, $record ), [ 'name' => 1, 'slug' => 1 ] );
            if ( MMI_Content_Records::differs( $want, (array) self::read_here( $row ) ) ) {
                if ( $row['do'] !== 'add' ) {
                    $this->keep( $row );
                    $row['do'] = 'update';
                }
                MMI_Content_Records::write_menu( $row['to'], $want );
                update_term_meta( $row['to'], MMI_Content_Records::ORIGIN, wp_slash( $this->origin( $row ) ) );
            }
            $this->place_menu( $row, (array) $record['locations'] );
            return $row;
        } );
    }

    /** Puts the menu in the places it had, where this theme has them and nothing is there yet. */
    private function place_menu( array $row, array $locations ): void {
        $now  = get_nav_menu_locations();
        $free = array_filter( array_intersect( $locations, array_keys( get_registered_nav_menus() ) ), fn( $place ) => empty( $now[ $place ] ) || ! wp_get_nav_menu_object( $now[ $place ] ) );
        if ( $free ) {
            set_theme_mod( 'nav_menu_locations', array_fill_keys( $free, $row['to'] ) + $now );
        }
    }

    protected function step_finish( float $deadline ): float {
        $this->load();
        $counts = [];
        $share  = $this->each( $deadline, function ( array $row ): array {
            // What it is now, for Undo to see whether someone worked on it since.
            $row['print'] = in_array( $row['do'], [ 'add', 'update' ], true ) ? MMI_Content_Records::print_of( self::read_here( $row ) ) : '';
            return $row;
        } );
        if ( $share < 1 ) {
            return $share;
        }
        $terms = [];
        foreach ( $this->plan as $row ) {
            $counts[ $row['do'] ] = ( $counts[ $row['do'] ] ?? 0 ) + 1;
            if ( $row['kind'] === 'term' && $row['to'] ) {
                $terms[ $row['type'] ][] = $row['to'];
            }
        }
        foreach ( $terms as $taxonomy => $ids ) { // a request that was cut off never got to counting
            wp_update_term_count_now( get_terms( [ 'taxonomy' => $taxonomy, 'include' => $ids, 'hide_empty' => false, 'fields' => 'tt_ids' ] ), $taxonomy ); // audit-ok: one query per taxonomy in the package
        }
        if ( $this->job['file'] === $this->dir . 'package.zip' ) {
            self::remove( $this->job['file'], INF );
        }
        $this->set( [ 'finished' => time(), 'notes' => $this->notes() ] );
        self::audit( 'content_import.finish', [ 'details' => $counts ] );
        return 1.0;
    }

    /** What the person should know when it is done. */
    private function notes(): array {
        $notes   = [];
        $trouble = $this->job['trouble'] ?? [];
        if ( $this->job['gone'] ) {
            $notes[] = 'Linked to, but not on this site: ' . MMI_Site_Package::list_of( $this->job['gone'] ) . '. Those links lead nowhere until you set them, or bring the pages in and import again.';
        }
        $front = $this->ids['post'][ $this->job['manifest']['front'] ?? 0 ] ?? 0;
        if ( $front > 0 && ( get_option( 'show_on_front' ) !== 'page' || (int) get_option( 'page_on_front' ) !== $front ) ) {
            $notes[] = sprintf( '"%s" was the home page there. To make it yours: Settings > Reading.', get_post_field( 'post_title', $front, 'raw' ) );
        }
        if ( isset( $trouble['files'] ) ) {
            $notes[] = 'Files left out: ' . MMI_Site_Package::list_of( $trouble['files'] ) . '.';
        }
        if ( isset( $trouble['changed'] ) ) {
            $notes[] = 'Saved, but something on this site changed or refused part of it: ' . MMI_Site_Package::list_of( $trouble['changed'] ) . '.';
        }
        if ( ! empty( $this->job['code'] ) ) {
            $notes[] = sprintf( _n( '%d piece of Bricks code came along. It doesn\'t run here until you look at it and sign it: Bricks > Settings > Custom code.', '%d pieces of Bricks code came along. They don\'t run here until you look at them and sign them: Bricks > Settings > Custom code.', $this->job['code'], 'mmi-data-pipeline' ), $this->job['code'] );
        }
        if ( class_exists( '\Bricks\Database' ) && \Bricks\Database::get_setting( 'cssLoading' ) === 'file' ) {
            $notes[] = 'Bricks keeps its CSS in files here. Make them again: Bricks > Settings > Performance > Regenerate CSS files.';
        }
        return $notes;
    }

    /* ── Undo ────────────────────────────────────────────────────────────── */

    /** Puts back what the import changed and takes away what it added, less what someone worked on since. True when it is finished. */
    public function undo( float $deadline ): bool {
        if ( ! in_array( $this->job['status'], [ 'done', 'undoing' ], true ) || ! isset( $this->job['started'] ) ) {
            throw new \RuntimeException( 'There is nothing to undo.' );
        }
        $this->load();
        if ( $this->job['status'] === 'done' ) {
            $this->set( [ 'status' => 'undoing', 'at' => count( $this->plan ), 'stayed' => [] ] );
        }
        $this->drop_menu_places();
        for ( $at = (int) $this->job['at']; $at > 0 && microtime( true ) < $deadline; ) {
            $at--;
            $this->undo_row( $this->plan[ $at ] );
            $this->set( [ 'at' => $at, 'share' => 1 - $at / count( $this->plan ) ] );
        }
        if ( $at > 0 ) {
            return false;
        }
        $styles = self::read( $this->dir . 'before/styles.json' );
        $left   = MMI_Content_Styles::put_back( $styles );
        self::remove( $this->dir . 'before/styles.json', INF );
        $stayed = $this->job['stayed'];
        if ( $left ) {
            $stayed[] = sprintf( _n( '%d class, color or variable', '%d classes, colors and variables', $left, 'mmi-data-pipeline' ), $left );
        }
        $this->set( [ 'status' => 'undone', 'finished' => time(), 'share' => 1, 'stayed' => $stayed ] );
        self::audit( 'content_import.undo', [ 'details' => [ 'left' => count( $stayed ) ] ] );
        return true;
    }

    private function undo_row( array $row ): void {
        $before = self::read( "{$this->dir}before/{$row['kind']}-{$row['id']}.json" );
        if ( ! $row['to'] || ( $row['do'] !== 'add' && ! $before ) ) {
            return;
        }
        $now = self::read_here( $row );
        if ( ! $now ) {
            return; // deleted since
        }
        if ( ! empty( $row['print'] ) && MMI_Content_Records::print_of( $now ) !== $row['print'] ) {
            $this->set( [ 'stayed' => array_merge( $this->job['stayed'], [ $row['title'] ?: $row['path'] ] ) ] );
            return;
        }
        if ( $row['do'] === 'add' ) {
            if ( $row['kind'] === 'term' && get_objects_in_term( $row['to'], $row['type'] ) ) {
                $this->set( [ 'stayed' => array_merge( $this->job['stayed'], [ $row['title'] ] ) ] ); // something here uses it now
                return;
            }
            $this->take_away( $row );
            return;
        }
        if ( $row['kind'] === 'menu' ) {
            MMI_Content_Records::write_menu( $row['to'], $before );
        } elseif ( $row['kind'] === 'term' ) {
            MMI_Content_Records::write_term( $row['to'], $before );
            MMI_Content_Records::drop_meta( 'term', $row['to'], $before['meta'] );
        } else {
            MMI_Content_Files::put_back( $row['to'], $before, $this->dir . 'before/files/' );
            MMI_Content_Records::write_post( $row['to'], $before );
            MMI_Content_Records::drop_meta( 'post', $row['to'], $before['meta'] );
        }
        if ( $row['how'] === 'path' ) {
            delete_metadata( $row['kind'] === 'post' ? 'post' : 'term', $row['to'], MMI_Content_Records::ORIGIN );
        }
    }

    private function take_away( array $row ): void {
        if ( $row['kind'] === 'menu' ) {
            wp_delete_nav_menu( $row['to'] );
        } elseif ( $row['kind'] === 'term' ) {
            wp_delete_term( $row['to'], $row['type'] );
        } elseif ( $row['type'] === 'attachment' ) {
            wp_delete_attachment( $row['to'], true );
        } else {
            wp_delete_post( $row['to'], true );
        }
    }

    /** Empties the places that show a menu this import added. */
    private function drop_menu_places(): void {
        $added = array_column( array_filter( $this->plan, fn( $row ) => $row['kind'] === 'menu' && $row['do'] === 'add' ), 'to' );
        $now   = get_nav_menu_locations();
        $kept  = array_diff( $now, $added );
        if ( $added && $kept !== $now ) {
            set_theme_mod( 'nav_menu_locations', $kept );
        }
    }

    /* ── Clearing away ───────────────────────────────────────────────────── */

    public function clear(): void {
        self::remove( $this->dir, INF );
    }

    /** Daily: clears an import whose Undo has run out, or that nobody finished. */
    public static function cleanup(): void {
        $job = self::current();
        if ( $job && time() - max( (int) $job->get( 'created' ), (int) $job->get( 'finished' ) ) > ( $job->get( 'status' ) === 'done' ? self::KEEP_DAYS : self::ABANDONED ) * DAY_IN_SECONDS ) {
            $job->alone( [ $job, 'clear' ] );
        }
    }
}
