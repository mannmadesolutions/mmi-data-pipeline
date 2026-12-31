<?php
/**
 * Content export
 *
 * Packs chosen pages, posts, templates, terms and menus into one ZIP, with
 * every image, template, font, pattern, class and variable they use, for
 * MMI_Content_Import on another site. Reads only. Runs in short steps, so it
 * needs no command line and no long request.
 *
 * In the ZIP: manifest.json (what it is and what it holds), content/posts,
 * content/terms and content/menus (one JSON file each), content/styles.json,
 * content/outside.json (what the content points to but doesn't bring), media/,
 * README.txt and SHA256SUMS.txt.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Export extends MMI_Step_Job {

    const FORMAT    = 1;
    const KEEP_DAYS = 30;
    const STEPS     = [ 'list' => 'Listing what was chosen', 'records' => 'Packing pages, images and what they use', 'finish' => 'Finishing the package' ];
    const STATUSES  = [ 'publish', 'draft', 'pending', 'private', 'future' ];

    /** Types that come along when something chosen uses them. */
    const COMES_ALONG = [ 'attachment', 'bricks_template', 'bricks_fonts', 'wp_block', 'wp_navigation' ];

    /** What is known so far, saved with the ZIP's own place: see save(). */
    private array $state = [];
    private ?MMI_Zip_Writer $zip = null;

    /* ── The jobs ────────────────────────────────────────────────────────── */

    private static function folder(): string {
        $dir = mmi_shared_lib_private_subdir( 'content-exports' );
        if ( $dir === '' ) {
            throw new \RuntimeException( 'The uploads folder isn\'t writable, so nothing can be packed.' );
        }
        return trailingslashit( $dir );
    }

    public static function job( string $id ): ?self {
        return preg_match( '/^[0-9]{14}-[a-z0-9]{6}$/D', $id ) ? self::find( self::folder() . $id ) : null;
    }

    /** @return self[] newest first */
    public static function all(): array {
        $jobs = array_filter( array_map( fn( $dir ) => self::job( basename( $dir ) ), glob( self::folder() . '*', GLOB_ONLYDIR ) ?: [] ) );
        return array_reverse( array_values( $jobs ) );
    }

    /**
     * Starts an export.
     *
     * @param array{types: array<string, true|int[]>, taxonomies: string[], menus: int[], media: bool, theme: bool} $choice
     *        types: a post type => all of it, or these IDs
     */
    public static function begin( array $choice ): self {
        $choice['types']      = array_intersect_key( $choice['types'], MMI_Content_Records::types() );
        $choice['taxonomies'] = array_values( array_intersect( $choice['taxonomies'], array_keys( MMI_Content_Records::taxonomies() ) ) );
        if ( ! array_filter( $choice['types'] ) && ! $choice['taxonomies'] && ! $choice['menus'] ) {
            throw new \RuntimeException( 'Choose at least one page, taxonomy or menu.' );
        }
        $id  = gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 6, false ) );
        $dir = self::folder() . $id . '/';
        wp_mkdir_p( $dir );
        $job = new self( $dir, [] );
        $job->set( [ 'id' => $id, 'status' => 'running', 'step' => 'list', 'share' => 0, 'choice' => $choice, 'file' => $dir . 'package.zip', 'error' => '', 'notes' => [], 'counts' => [], 'created' => time() ] );
        self::audit( 'content_export.start', [ 'details' => [ 'job' => $id, 'types' => array_keys( $choice['types'] ) ] ] );
        return $job;
    }

    protected function fail( string $why ): void {
        foreach ( array_merge( glob( $this->dir . 'package.zip*' ) ?: [], glob( $this->dir . 'state.json*' ) ?: [] ) as $file ) {
            self::remove( $file, INF );
        }
        $this->set( [ 'status' => 'failed', 'error' => $why ] );
        if ( class_exists( 'MMI_Logger' ) ) {
            MMI_Logger::error( 'Content export failed', [ 'step' => $this->job['step'], 'error' => $why ], 'general', 'MMI_Content_Export' );
        }
    }

    public function delete(): void {
        self::remove( $this->dir, INF );
        self::audit( 'content_export.delete', [ 'details' => [ 'job' => $this->job['id'] ] ] );
    }

    /** Daily: deletes packages KEEP_DAYS old. */
    public static function cleanup(): void {
        foreach ( self::all() as $job ) {
            if ( time() - (int) $job->get( 'created' ) > self::KEEP_DAYS * DAY_IN_SECONDS ) {
                $job->delete();
            }
        }
    }

    /* ── Packing ─────────────────────────────────────────────────────────── */

    /** Opens the state and the ZIP where the last request left them; what a killed one wrote after that is written over. */
    private function open(): void {
        $this->state = self::read( $this->dir . 'state.json' );
        $this->zip   = new MMI_Zip_Writer( $this->job['file'], $this->state['zip'] ?? [] );
    }

    private function save(): void {
        $this->state['zip'] = $this->zip->pause();
        self::write( $this->dir . 'state.json', $this->state );
    }

    protected function step_list( float $deadline ): float {
        $choice = $this->job['choice'];
        $queue  = [];
        foreach ( $choice['types'] as $type => $ids ) {
            // audit-ok: only IDs, and all of a type is what was asked for
            $query = [ 'post_type' => $type, 'post_status' => self::STATUSES, 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true, 'suppress_filters' => true ];
            foreach ( get_posts( $ids === true ? $query : $query + [ 'post__in' => $ids ?: [ 0 ] ] ) as $id ) { // audit-ok: one query per chosen post type, IDs only
                $queue[] = [ 'post', $id ];
            }
        }
        foreach ( $choice['taxonomies'] ? get_terms( [ 'taxonomy' => $choice['taxonomies'], 'hide_empty' => false, 'fields' => 'ids' ] ) : [] as $id ) {
            $queue[] = [ 'term', (int) $id ];
        }
        foreach ( $choice['menus'] as $id ) {
            $queue[] = [ 'menu', $id ];
        }
        $seen = [ 'post' => [], 'term' => [], 'menu' => [] ];
        foreach ( $queue as [ $kind, $id ] ) {
            $seen[ $kind ][ $id ] = 1;
        }
        $this->state = [ 'queue' => $queue, 'done' => 0, 'seen' => $seen, 'outside' => [], 'names' => [], 'styles' => [], 'sums' => [], 'packed' => [ 'posts' => [], 'terms' => [], 'menus' => [] ], 'left' => [], 'missing' => [], 'counts' => [] ];
        $this->zip   = new MMI_Zip_Writer( $this->job['file'] );
        $this->save();
        return 1.0;
    }

    protected function step_records( float $deadline ): float {
        $this->open();
        $refs  = new MMI_Content_References( fn( string $kind, $id ) => $this->meet( $kind, $id ), home_url() );
        $saved = microtime( true );
        while ( microtime( true ) < $deadline ) {
            if ( $this->state['done'] >= count( $this->state['queue'] ) && ! $this->pack_styles( $refs ) ) {
                $this->save();
                return 1.0;
            }
            [ $kind, $id ] = $this->state['queue'][ $this->state['done'] ];
            $this->state['done']++;
            $this->pack( $kind, $id, $refs );
            if ( microtime( true ) - $saved > 2 ) {
                $this->save();
                $saved = microtime( true );
            }
        }
        $this->save();
        return min( 0.99, $this->state['done'] / count( $this->state['queue'] ) );
    }

    /**
     * Something the content points to: it is packed too when it is of a kind that comes along, or noted as outside.
     *
     * @param int|string $id
     * @return int|string $id: an export changes nothing
     */
    private function meet( string $kind, $id ) {
        if ( $kind === 'class' ) {
            return $id; // MMI_Content_Styles::note() sees it
        }
        $number = (int) $id;
        if ( isset( $this->state['seen'][ $kind ][ $number ] ) ) {
            return $id;
        }
        if ( $kind === 'term' ) {
            $term = get_term( $number );
            if ( $term instanceof \WP_Term && $term->taxonomy === 'nav_menu' ) {
                $this->enqueue( 'menu', $number );
            } elseif ( $term instanceof \WP_Term ) {
                $this->enqueue( 'term', $number );
            }
            return $id;
        }
        $type = (string) get_post_type( $number );
        if ( in_array( $type, self::COMES_ALONG, true ) && ( $type !== 'attachment' || $this->job['choice']['media'] ) ) {
            $this->enqueue( 'post', $number );
        } elseif ( $type !== '' ) {
            $this->state['outside'][ $number ] = $type === 'attachment'
                ? [ 'type' => $type, 'path' => (string) get_post_meta( $number, '_wp_attached_file', true ), 'title' => get_post_field( 'post_title', $number, 'raw' ) ]
                : [ 'type' => $type, 'path' => is_post_type_hierarchical( $type ) ? get_page_uri( $number ) : (string) get_post_field( 'post_name', $number ), 'title' => get_post_field( 'post_title', $number, 'raw' ) ];
        }
        return $id;
    }

    private function enqueue( string $kind, int $id ): void {
        if ( ! isset( $this->state['seen'][ $kind ][ $id ] ) ) {
            $this->state['seen'][ $kind ][ $id ] = 1;
            $this->state['queue'][]              = [ $kind, $id ];
        }
    }

    private function pack( string $kind, int $id, MMI_Content_References $refs ): void {
        $same   = fn( string $text ): string => $text;
        $record = $kind === 'post' ? MMI_Content_Records::read_post( $id ) : ( $kind === 'term' ? MMI_Content_Records::read_term( $id ) : MMI_Content_Records::read_menu( $id ) );
        if ( ! $record ) {
            return; // deleted since it was listed
        }
        if ( $kind === 'menu' ) {
            MMI_Content_Records::map_menu( $record, $refs, $same ); // only to meet what it points to
        } else {
            // The page an image was first uploaded to is no reason to mention that page.
            MMI_Content_Records::map( isset( $record['file'] ) ? [ 'parent' => 0 ] + $record : $record, $refs, $same );
        }
        if ( $record['left'] ?? [] ) {
            $this->state['left'][] = ( $record['title'] ?? $record['name'] ) . ': ' . implode( ', ', $record['left'] );
        }
        unset( $record['left'] );
        if ( isset( $record['file'] ) && ! $this->pack_files( $record ) ) {
            return;
        }
        MMI_Content_Styles::note( $record, $this->state['names'] );
        $this->put( "content/{$kind}s/$id.json", $record );
        $this->state['packed'][ $kind . 's' ][] = $id;
        $label                                  = $kind === 'post' ? $record['type'] : $kind;
        $this->state['counts'][ $label ]        = ( $this->state['counts'][ $label ] ?? 0 ) + 1;
    }

    private function put( string $name, array $data ): void {
        $this->state['sums'][ $name ] = $this->zip->add_string( $name, (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
    }

    /** Packs an image's files, all its sizes too, so the other site shows the very same ones. False when the main one is gone. */
    private function pack_files( array &$record ): bool {
        $folder = trailingslashit( (string) wp_get_upload_dir()['basedir'] );
        $inside = dirname( $record['file']['path'] );
        $inside = $inside === '.' ? '' : $inside . '/';
        $names  = [];
        foreach ( $record['file']['names'] as $name ) {
            $real = realpath( $folder . $inside . $name );
            $sum  = $real && strpos( $real, (string) realpath( $folder ) ) === 0 ? $this->zip->add_file( $real, 'media/' . $inside . $name ) : null;
            if ( $sum ) {
                $names[]                                              = $name;
                $this->state['sums'][ 'media/' . $inside . $name ] = $sum['sha256'];
            }
        }
        $record['file']['names'] = $names;
        if ( ! $names || $names[0] !== basename( $record['file']['path'] ) ) {
            $this->state['missing'][] = $record['file']['path'];
            return false;
        }
        return true;
    }

    /** Once all is packed: finds the classes, variables, colors and components it used. True when those use something more. */
    private function pack_styles( MMI_Content_References $refs ): bool {
        $this->state['styles'] = MMI_Content_Styles::used( $this->state['names'], (bool) $this->job['choice']['theme'] );
        foreach ( $this->state['styles'] as $items ) {
            $refs->bricks( $items );
        }
        return $this->state['done'] < count( $this->state['queue'] );
    }

    protected function step_finish( float $deadline ): float {
        $this->open();
        $state = $this->state;
        $this->put( 'content/styles.json', $state['styles'] );
        $this->put( 'content/outside.json', $state['outside'] );
        $manifest = [
            'kind'     => 'content',
            'format'   => self::FORMAT,
            'made'     => gmdate( 'c' ),
            'site'     => [ 'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 'url' => home_url(), 'uploads' => (string) wp_get_upload_dir()['baseurl'] ],
            'versions' => [ 'wordpress' => get_bloginfo( 'version' ), 'plugin' => MMI_PIPELINE_VERSION, 'bricks' => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : '' ],
            'theme'    => get_template(),
            'front'    => get_option( 'show_on_front' ) === 'page' ? (int) get_option( 'page_on_front' ) : 0,
            'counts'   => $state['counts'],
            'content'  => $state['packed'],
        ];
        $this->put( 'manifest.json', $manifest );
        $this->state['sums']['README.txt'] = $this->zip->add_string( 'README.txt', self::readme( $manifest ) );
        $this->zip->add_string( 'SHA256SUMS.txt', implode( '', array_map( fn( $name, $sum ) => "$sum  $name\n", array_keys( $this->state['sums'] ), $this->state['sums'] ) ) );
        $size = $this->zip->close();
        self::remove( $this->dir . 'state.json', INF );
        $this->set( [ 'counts' => $state['counts'], 'size' => $size, 'finished' => time(), 'notes' => self::notes( $state ) ] );
        self::audit( 'content_export.finish', [ 'details' => [ 'job' => $this->job['id'], 'size' => $size ] + $state['counts'] ] );
        return 1.0;
    }

    /** What the person should know about the package. */
    private static function notes( array $state ): array {
        $notes = [];
        $pages = array_filter( $state['outside'], fn( $post ) => $post['type'] !== 'attachment' );
        if ( $pages ) {
            $notes[] = 'Linked to, but not in the package: ' . MMI_Site_Package::list_of( array_column( $pages, 'title' ) ) . '. The links work on the other site if it has a page at the same address.';
        }
        if ( $state['missing'] ) {
            $notes[] = 'In the media library, but the file is gone: ' . MMI_Site_Package::list_of( $state['missing'] ) . '.';
        }
        if ( $state['left'] ) {
            $notes[] = 'Custom fields that can\'t be moved as text: ' . MMI_Site_Package::list_of( $state['left'] ) . '.';
        }
        return $notes;
    }

    private static function readme( array $manifest ): string {
        $lines = [
            'Content export of ' . $manifest['site']['name'],
            'Site address: ' . $manifest['site']['url'],
            'Made: ' . $manifest['made'],
            '',
            'Pages, posts, templates, menus and the images they use, for another WordPress site.',
            'To bring them in: install MMI Data Pipeline ' . MMI_PIPELINE_VERSION . ' or newer there, open its Import tab,',
            'go to Content import and choose this ZIP. It shows what will be added or changed first.',
            '',
            '  content/        One JSON file for each page, term and menu',
            '  media/          The images and files, in the folders they had in uploads',
            '  manifest.json   What this package holds',
            '  SHA256SUMS.txt  A checksum for every file',
            '',
        ];
        return implode( "\n", $lines );
    }
}
