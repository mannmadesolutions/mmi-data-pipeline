<?php
/**
 * Site package
 *
 * Builds the ZIPs a site leaves with: its database, its wp-content, a content
 * export (WXR), checksums, a manifest and the steps to put it on another host.
 * MMI_Site_Export runs it for a job; it knows nothing about links or pages.
 *
 * Works in steps that each go on until a deadline, so it needs neither the
 * command line nor a long request; a run cut off anywhere goes on from what
 * was last saved. Past VOLUME bytes a package is several ZIPs, each whole and
 * ordinary: unpacked into one folder they are the site.
 *
 * The site itself is only read (MMI_Site_Source): license keys and other rows
 * that must not leave with a copy are left out while its tables are copied,
 * never changed in its database.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Package extends MMI_Step_Job {

    const FORMAT    = 2;         // 1 is one ZIP with everything in it; 2 may be several, locked, or without some parts.
    const VOLUME    = 200000000; // Bytes of one ZIP, more or less: a file is never split over two.
    const BIG_FILE  = 64000000;  // Bytes. Larger files of wp-content are stored as they are: compressing one can take longer than a host allows.
    const MAX_TRIES = 6;         // Runs in a row that never came back, before the job gives up.
    const FILE_TRIES = 3;        // The same, for one file.
    const LIST_MAX  = 10;        // Names shown in a note before "and N more".
    const DISK_FULL = 'Could not write the package (is the disk full?).';
    const STEPS     = [ 'read' => 'Reading the site', 'database' => 'Copying the database', 'content' => 'Making the content export', 'list' => 'Listing the files', 'files' => 'Packing the files', 'finish' => 'Finishing the package' ];

    /** Parts of a site a person can leave out => what the README and the notes call them. The first three are folders of wp-content. */
    const PARTS   = [ 'uploads' => 'uploaded files', 'plugins' => 'plugins', 'themes' => 'themes', 'revisions' => 'old versions of pages', 'spam' => 'spam comments' ];
    const FOLDERS = [ 'uploads', 'plugins', 'themes' ];

    /** License settings that belong to whoever bought the license, by name; * at either end matches anything. */
    const PRIVATE_OPTIONS = [ 'bricks_license_key', 'bricks_license_status_key_hash', 'mmi_license_*', '*_license_status' ];

    /** Settings that mean nothing in a copy: caches, locks, and this plugin's own export jobs. */
    const STALE_OPTIONS = [ '_transient_*', '_site_transient_*', '*.lock', 'mmi_pipeline_site_export*' ];

    /** Sign-in keys WordPress keeps in the database when wp-config.php has none. They stay with the site they belong to; a copy makes new ones. */
    const SIGN_IN_KEYS = [ 'secret_key', 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt' ];

    /** Tables copied without their rows (name after the prefix): sessions, logs and queues' leftovers. */
    const EMPTY_TABLES = [ 'woocommerce_sessions', 'woocommerce_log', 'actionscheduler_logs', 'actionscheduler_claims', 'wc_rate_limits' ];

    /** WordPress's own tables, which no site works without (name after the prefix). */
    const CORE_TABLES = [ 'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships', 'term_taxonomy', 'termmeta', 'terms', 'usermeta', 'users', 'mmi' ];

    /** Setting names that look like a key someone should check before the copy is handed over. */
    const KEY_NAMES = '/licen[sc]e.*(key|data|code)|purchase_code|api_?key$/i';

    /* ── The job ─────────────────────────────────────────────────────────── */

    /**
     * Starts a package in the folder $dir, which is its own and goes when it is deleted.
     *
     * @param array $what site (folder WordPress is in), label, own (whether that is this site), bin (WP-CLI, or ''),
     *                    skip (keys of PARTS), empty (tables copied without their rows), password ('' for none)
     */
    public static function begin( string $dir, array $what ): self {
        if ( ! wp_mkdir_p( $dir . 'db' ) ) {
            throw new \RuntimeException( 'The export folder isn\'t writable.' );
        }
        $what['site']     = trailingslashit( $what['site'] );
        $what['password'] = MMI_Credentials::seal( $what['password'] ); // gone with the folder, when the package is made
        $job              = new self( $dir, [] );
        $job->set( $what + [ 'status' => 'running', 'step' => 'read', 'share' => 0, 'error' => '', 'notes' => [], 'began' => time(), 'tries' => 0, 'volumes' => 0, 'zip' => [], 'sums' => 0, 'pos' => 0, 'packed' => 0, 'files' => 0, 'missed' => [ 0, [] ], 'busy' => [ '', 0 ] ] );
        return $job;
    }

    /** The package being made in $dir, or null. */
    public static function in( string $dir ): ?self {
        return self::find( untrailingslashit( $dir ) );
    }

    /** Whether this host can lock a package with a password, and keep that password safe while it does. */
    public static function can_lock(): bool {
        return MMI_Zip_Cipher::available() && MMI_Credentials::available();
    }

    protected function fail( string $why ): void {
        $this->set( [ 'status' => 'failed', 'error' => $why ] );
    }

    /**
     * As in every step job. A host that stops requests early is met half-way: after a run that never came back the next
     * one is shorter, and after MAX_TRIES of them the job says so.
     */
    public function run( float $deadline, ?callable $before = null ): void {
        $tries = $this->job['tries'] + 1;
        if ( $tries > self::MAX_TRIES ) {
            $this->fail( sprintf( 'This host stopped the export %d times at the same place: %s. Leave out what it stops at, or ask your host for a longer time limit.', self::MAX_TRIES, $this->says() ) );
            return;
        }
        $this->set( [ 'tries' => $tries ] );
        $now = microtime( true );
        parent::run( $now + ( $deadline - $now ) / 2 ** ( $tries - 1 ), $before );
        if ( $this->job['status'] === 'running' ) {
            $this->set( [ 'tries' => 0 ] );
        }
    }

    /** What it is doing, and how far it is. */
    public function says(): string {
        $detail = '';
        if ( $this->job['step'] === 'database' && isset( $this->job['dump'] ) ) {
            $tables = array_keys( $this->job['tables'] );
            $detail = sprintf( ' (table %d of %d, %s)', min( count( $tables ), $this->job['dump']['table'] + 1 ), count( $tables ), $tables[ $this->job['dump']['table'] ] ?? 'done' );
        } elseif ( $this->job['step'] === 'list' && isset( $this->job['list'] ) ) {
            $detail = sprintf( ' (%s so far)', number_format( $this->job['list']['files'] ) );
        } elseif ( $this->job['step'] === 'files' ) {
            $detail = sprintf( ' (%s of %s)', size_format( $this->job['packed'], 1 ) ?: '0 B', size_format( $this->job['bytes'], 1 ) );
        }
        return $this->where() . $detail;
    }

    private function source(): MMI_Site_Source {
        return $this->job['bin'] === ''
            ? new MMI_Own_Site_Source()
            : new MMI_Cli_Site_Source( $this->job['site'], $this->job['bin'], $this->dir );
    }

    private function skips( string $part ): bool {
        return isset( array_flip( $this->job['skip'] )[ $part ] );
    }

    private function note( string $note ): void {
        $this->job['notes'][] = $note;
    }

    /* ── Reading the site ────────────────────────────────────────────────── */

    /** What site-info.php says about the site. Refuses a network, whose tables and uploads hold every site on it. */
    protected function step_read(): float {
        $info = $this->source()->info( [ 'private' => self::private_patterns( $this->job['site'] ), 'keys' => self::KEY_NAMES ] );
        if ( $info['multisite'] ) {
            throw new \RuntimeException( 'This is a network of sites (multisite). A package would hold every site on it, so it was not made. Move the site to its own WordPress first.' );
        }
        $this->job['notes'] = []; // read again after a cut-off
        if ( $info['others'] > 0 ) {
            $this->note( sprintf( 'The database also holds %d tables that don\'t start with "%s" or belong to another WordPress. They are not in this package.', $info['others'], $info['prefix'] ) );
        }
        if ( $info['views'] || $info['triggers'] ) {
            $this->note( 'Database views and triggers are not in this package: ' . ( $info['views'] ? self::list_of( $info['views'] ) : $info['triggers'] . ' triggers' ) . '. A plugin that made them can make them again when it is switched off and on.' );
        }
        if ( $info['elsewhere'] ) {
            $this->note( 'This site keeps folders outside wp-content, and they are not in this package: ' . self::list_of( $info['elsewhere'] ) . '. Copy those by hand.' );
        }
        $this->set( [ 'info' => $info, 'tables' => $this->conditions( $info ) ] );
        return 1.0;
    }

    /**
     * License settings left out of a package, as name patterns.
     *
     * @param string $site folder of the site being copied or restored
     * @return string[]
     */
    public static function private_patterns( string $site ): array {
        return array_values( array_filter( (array) apply_filters( 'mmi_data_pipeline_site_export_private_options', self::PRIVATE_OPTIONS, $site ), 'is_string' ) );
    }

    /* ── Database ────────────────────────────────────────────────────────── */

    /** SQL that keeps the rows whose $column matches none of $patterns. */
    private static function without( string $column, array $patterns ): string {
        $quote = fn( string $text ): string => "'" . strtr( $text, [ '\\' => '\\\\', "'" => "''" ] ) . "'";
        $sql   = [];
        foreach ( $patterns as $pattern ) {
            $text = trim( $pattern, '*' );
            $side = $pattern[0] === '*' ? 'RIGHT' : ( substr( $pattern, -1 ) === '*' ? 'LEFT' : '' );
            $sql[] = ( $side ? "$side($column, " . strlen( $text ) . ')' : $column ) . ' <> ' . $quote( $text );
        }
        return implode( ' AND ', $sql );
    }

    /**
     * Which rows of each table are copied.
     *
     * @return array<string, string> table => SQL condition, '' for all of them
     */
    private function conditions( array $info ): array {
        $p       = $info['prefix'];
        $options = array_merge( self::private_patterns( $this->job['site'] ), self::STALE_OPTIONS, self::SIGN_IN_KEYS );
        $empty   = array_diff( $this->job['empty'], self::with_prefix( $p, self::CORE_TABLES ) );
        $where   = array_fill_keys( array_merge( self::with_prefix( $p, self::EMPTY_TABLES ), $empty ), '1=0' );
        $where  += [
            $p . 'options'  => self::without( 'option_name', $options ),
            $p . 'mmi'      => self::without( 'field_name', $options ),
            $p . 'usermeta' => "meta_key <> 'session_tokens'",
        ];
        if ( $this->skips( 'revisions' ) ) {
            $where[ $p . 'posts' ]    = "post_type <> 'revision'";
            $where[ $p . 'postmeta' ] = "post_id NOT IN ( SELECT ID FROM `{$p}posts` WHERE post_type = 'revision' )";
        }
        if ( $this->skips( 'spam' ) ) {
            $where[ $p . 'comments' ]    = "comment_approved <> 'spam'";
            $where[ $p . 'commentmeta' ] = "comment_id NOT IN ( SELECT comment_ID FROM `{$p}comments` WHERE comment_approved = 'spam' )";
        }
        return array_merge( array_fill_keys( $info['tables'], '' ), array_intersect_key( $where, array_flip( $info['tables'] ) ) );
    }

    /** @return string[] */
    public static function with_prefix( string $prefix, array $names ): array {
        return array_map( fn( $name ) => $prefix . $name, $names );
    }

    protected function step_database( float $deadline ): float {
        try {
            $at = $this->source()->dump( $this->job['tables'], $this->dir . 'db/', $this->job['dump'] ?? [], min( $deadline, microtime( true ) + 5 ) );
        } catch ( \RuntimeException $e ) {
            if ( $this->job['bin'] === '' || ! $this->job['own'] ) {
                throw $e;
            }
            // WP-CLI is here but can't dump (no mysqldump, usually). For its own site PHP can.
            $this->set( [ 'bin' => '', 'dump' => null ] );
            return 0.0;
        }
        $this->set( [ 'dump' => $at ] );
        return $at['table'] / max( 1, count( $this->job['tables'] ) );
    }

    /** A table's definition with the nearest collations every supported MySQL and MariaDB has. */
    public static function portable_schema( string $sql ): string {
        return (string) preg_replace_callback( '/\butf8(mb[34])?_(?:uca1400|0900)_\w+/', static function ( array $m ): string {
            $charset = ( $m[1] ?? '' ) === 'mb4' ? 'utf8mb4' : 'utf8';
            return $charset . ( preg_match( '/_(as_cs|bin)$/', $m[0] ) ? '_bin' : '_unicode_520_ci' );
        }, $sql );
    }

    /* ── Files ───────────────────────────────────────────────────────────── */

    /** WordPress's own export, a second way in. Tried once more after a run that never came back, then done without. */
    protected function step_content(): float {
        $file  = $this->dir . 'content.xml';
        $tried = ( $this->job['content'] ?? 0 ) + 1;
        $this->set( [ 'content' => $tried ] );
        $made = $tried < 3 && $this->source()->content( $file );
        if ( ! $made ) {
            self::remove( $file, INF );
            $this->note( 'The WordPress content export (content.xml) could not be made here. Everything is still in the database.' );
        }
        $this->set( [ 'has_xml' => $made ] );
        return 1.0;
    }

    /** Lists what goes in, in the order it is packed: the database, the content export, then wp-content. */
    protected function step_list( float $deadline ): float {
        $at = $this->job['list'] ?? MMI_File_List::START;
        if ( $at['names'] === 0 ) {
            $first = '';
            foreach ( $this->sql_files() as $name => $file ) {
                $first       .= "$name\t$file\n";
                $at['bytes'] += filesize( $file );
            }
            if ( $this->job['has_xml'] ) {
                $first       .= "content.xml\t{$this->dir}content.xml\n";
                $at['bytes'] += filesize( $this->dir . 'content.xml' );
            }
            if ( file_put_contents( $this->names(), $first ) !== strlen( $first ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- this job's own file
                throw new \RuntimeException( self::DISK_FULL );
            }
            $at['names'] = strlen( $first );
        }
        $walk = new MMI_File_List( $this->job['info']['content_dir'], dirname( $this->dir ), array_intersect( self::FOLDERS, $this->job['skip'] ), $this->names() );
        $at   = $walk->walk( $at, min( $deadline, microtime( true ) + 5 ) );
        $this->set( [ 'list' => $at, 'bytes' => $at['bytes'] ] );
        if ( $at['folder'] < $at['folders'] ) {
            return min( 0.99, $at['folder'] / $at['folders'] );
        }
        $free = function_exists( 'disk_free_space' ) ? @disk_free_space( $this->dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- some hosts forbid the question
        if ( $free !== false && $free < $at['bytes'] ) {
            throw new \RuntimeException( sprintf( 'The package may need %s and there is %s free on this server. Make room, or leave parts out.', size_format( $at['bytes'], 1 ), size_format( $free, 1 ) ) );
        }
        return 1.0;
    }

    private function names(): string {
        return $this->dir . 'names.txt';
    }

    /** @return array<string, string> name in the package => file. One file keeps the name it always had. */
    private function sql_files(): array {
        $files = glob( $this->dir . 'db/*.sql' ) ?: [];
        return count( $files ) === 1 ? [ 'database.sql' => $files[0] ] : array_combine( array_map( fn( $file ) => 'database/' . basename( $file ), $files ), $files );
    }

    protected function step_files( float $deadline ): float {
        $zip   = $this->open_zip();
        $sums  = $this->open_sums();
        $list  = fopen( $this->names(), 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- read line by line
        $root  = untrailingslashit( $this->job['info']['content_dir'] );
        $saved = microtime( true );
        fseek( $list, $this->job['pos'] );
        while ( ( $line = fgets( $list ) ) !== false ) {
            $parts = explode( "\t", rtrim( $line, "\n" ) );
            $file  = $parts[1] ?? $root . substr( $parts[0], strlen( 'wp-content' ) );
            $size  = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- deleted since it was listed: pack() says so
            if ( $zip->size() > 0 && $zip->size() + $size > self::VOLUME ) {
                $this->end_volume( $zip, $sums );
                $zip  = $this->open_zip();
                $sums = $this->open_sums();
            }
            if ( $size > self::BIG_FILE ) {
                $this->save_place( $zip, [ 'busy' => [ $parts[0], $this->job['busy'][0] === $parts[0] ? $this->job['busy'][1] + 1 : 1 ] ] );
            }
            $this->pack( $zip, $sums, $parts[0], $file, $size );
            $this->job['pos']     = ftell( $list );
            $this->job['packed'] += $size;
            $now                  = microtime( true );
            if ( $now - $saved > 1 || $now >= $deadline ) {
                $this->save_place( $zip, [ 'busy' => [ '', 0 ] ] );
                $saved = $now;
            }
            if ( $now >= $deadline ) {
                return min( 0.99, $this->job['packed'] / max( 1, $this->job['bytes'] ) );
            }
        }
        $this->save_place( $zip, [ 'busy' => [ '', 0 ] ] );
        return 1.0;
    }

    /**
     * Adds one file and its checksum. One that can't be read, or that this host stops at every time, is named in the notes.
     *
     * @param resource $sums
     */
    private function pack( MMI_Zip_Writer $zip, $sums, string $name, string $file, int $size ): void {
        $ours  = strpos( $name, 'wp-content/' ) !== 0;
        $stuck = $this->job['busy'][0] === $name && $this->job['busy'][1] > self::FILE_TRIES;
        $added = $stuck && ! $ours ? null : $zip->add_file( $file, $name, ! $ours && $size > self::BIG_FILE );
        if ( ! $added ) {
            if ( $ours ) {
                throw new \RuntimeException( "The export's own file $name is gone. Start again." );
            }
            $this->job['missed'] = MMI_File_List::told( $this->job['missed'], substr( $name, strlen( 'wp-content/' ) ) );
            return;
        }
        $this->put_sum( $sums, $added['sha256'], $name );
        $this->job['files'] += $ours ? 0 : 1;
        if ( ! $added['whole'] ) {
            $this->note( "$name changed while it was being copied. Check it on the new site." );
        }
    }

    /* ── ZIPs ────────────────────────────────────────────────────────────── */

    /*
     * The ZIP that ends first is number 2, the next 3, and the last is number 1: only at the end is it known how many
     * there are, and number 1, which a person opens first, says so and holds README.txt and the manifest. Each has the
     * checksums of its own files. Its number is in its comment, which ZIP tools show and Restore reads.
     */

    public function volume( int $number ): string {
        return $this->dir . "part-$number.zip";
    }

    /** Opens the ZIP being written where the last run left it. */
    private function open_zip(): MMI_Zip_Writer {
        $file = $this->volume( $this->job['volumes'] + 2 );
        if ( $this->job['zip'] && ! is_file( $file . '.part' ) && is_file( $file ) ) {
            // Cut off between ending that ZIP and saving that it had ended.
            $this->next_volume();
            $file = $this->volume( $this->job['volumes'] + 2 );
        }
        return new MMI_Zip_Writer( $file, $this->job['zip'], (string) MMI_Credentials::reveal( $this->job['password'] ) );
    }

    /** @return resource */
    private function open_sums() {
        $sums = fopen( $this->dir . 'sums.txt', 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a list too long for memory
        if ( ! $sums || ! ftruncate( $sums, $this->job['sums'] ) || fseek( $sums, $this->job['sums'] ) !== 0 ) {
            throw new \RuntimeException( self::DISK_FULL );
        }
        return $sums;
    }

    /** @param resource $sums */
    private function put_sum( $sums, string $sum, string $name ): void {
        $line = "$sum  $name\n";
        if ( fwrite( $sums, $line ) !== strlen( $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- as in open_sums()
            throw new \RuntimeException( self::DISK_FULL );
        }
        $this->job['sums'] += strlen( $line );
    }

    private function save_place( MMI_Zip_Writer $zip, array $more ): void {
        $this->set( [ 'zip' => $zip->pause() ] + $more );
    }

    /** @param resource $sums */
    private function end_volume( MMI_Zip_Writer $zip, $sums ): void {
        $this->save_place( $zip, [] );
        fclose( $sums ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened in open_sums()
        $number = $this->job['volumes'] + 2;
        $zip->add_file( $this->dir . 'sums.txt', "SHA256SUMS-$number.txt" );
        $zip->close( MMI_Package_Reader::stamp( $this->name(), $number ) );
        $this->next_volume();
    }

    private function next_volume(): void {
        $this->set( [ 'volumes' => $this->job['volumes'] + 1, 'zip' => [], 'sums' => 0 ] );
    }

    /** What the package's ZIPs know each other by. */
    private function name(): string {
        return substr( hash( 'sha256', $this->dir . $this->job['began'] ), 0, 12 );
    }

    protected function step_finish(): float {
        $last = $this->volume( $this->job['volumes'] + 2 );
        if ( ! is_file( $last ) && ! is_file( $this->volume( 1 ) ) ) {
            $zip  = $this->open_zip();
            $sums = $this->open_sums();
            $this->finish_notes();
            $this->put_sum( $sums, $zip->add_string( 'manifest.json', $this->manifest() ), 'manifest.json' );
            $this->put_sum( $sums, $zip->add_string( 'README.txt', ( new MMI_Site_Readme( $this->job ) )->text() ), 'README.txt' );
            fclose( $sums ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened in open_sums()
            $zip->add_file( $this->dir . 'sums.txt', 'SHA256SUMS.txt' );
            $zip->close( MMI_Package_Reader::stamp( $this->name(), 1, $this->job['volumes'] + 1 ) );
        }
        if ( is_file( $last ) && ! rename( $last, $this->volume( 1 ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- atomic, and this job's own file
            throw new \RuntimeException( self::DISK_FULL );
        }
        $this->finish_notes(); // the ZIPs may have been ended by a run that was cut off right after
        $this->set( [] );
        return 1.0;
    }

    /* ── What the package says about itself ──────────────────────────────── */

    /** Adds what only the end can tell to the notes. */
    private function finish_notes(): void {
        if ( isset( $this->job['told'] ) ) {
            return;
        }
        $this->job['told'] = true;
        [ 'links' => $links, 'missed' => $closed, 'odd' => $odd ] = $this->job['list'];
        if ( $links[0] ) {
            $this->note( sprintf( 'Links to other places on the server are not in this package, and neither is what they point to: %s. Copy those by hand if the site needs them.', self::list_of( ...array_reverse( $links ) ) ) );
        }
        $missed = [ $closed[0] + $this->job['missed'][0], array_merge( $closed[1], $this->job['missed'][1] ) ];
        if ( $missed[0] ) {
            $this->note( sprintf( 'These could not be read, so they are not in this package: %s.', self::list_of( ...array_reverse( $missed ) ) ) );
        }
        if ( $odd[0] ) {
            $this->note( sprintf( 'These have a name most systems can\'t store, so they are not in this package: %s.', self::list_of( ...array_reverse( $odd ) ) ) );
        }
        $this->note_root_files();
        $minutes = (int) round( ( time() - $this->job['began'] ) / MINUTE_IN_SECONDS );
        if ( $this->job['bin'] === '' && $minutes > 1 ) {
            $this->note( sprintf( 'The site stayed in use during the %d minutes this copy took. An order or page saved in that time may be in it only in part.', $minutes ) );
        }
    }

    /** Notes files beside WordPress's own (a search engine's proof file, a hand-made robots.txt), which stay behind. */
    private function note_root_files(): void {
        $extra = [];
        foreach ( new \DirectoryIterator( $this->job['info']['path'] ) as $file ) {
            if ( $file->isFile() && ! preg_match( '/^(\.|wp-|index\.php$|license\.txt$|readme\.html$|xmlrpc\.php$)/', $file->getFilename() ) ) {
                $extra[] = $file->getFilename();
            }
        }
        if ( $extra ) {
            sort( $extra );
            $this->note( sprintf( 'Files in the site\'s main folder that aren\'t part of WordPress are not in this package: %s.', self::list_of( $extra ) ) );
        }
    }

    /** "a, b, c and 4 more". $count: how many there are, when $names holds only the first. */
    public static function list_of( array $names, ?int $count = null ): string {
        $more = ( $count ?? count( $names ) ) - self::LIST_MAX;
        return implode( ', ', array_slice( $names, 0, self::LIST_MAX ) ) . ( $more > 0 ? " and $more more" : '' );
    }

    /** Whether a plugin that only knows whole packages in one ZIP would restore this one right. */
    private function is_simple(): bool {
        return $this->job['volumes'] === 0 && $this->job['password'] === '' && ! array_intersect( self::FOLDERS, $this->job['skip'] );
    }

    /** manifest.json: what a restore has to know before it touches anything. */
    private function manifest(): string {
        $info = $this->job['info'];
        return (string) wp_json_encode( [
            'format'   => $this->is_simple() ? 1 : self::FORMAT,
            'made_by'  => 'MMI Data Pipeline ' . MMI_PIPELINE_VERSION,
            'made'     => gmdate( 'c' ),
            'site'     => [ 'name' => $this->job['label'], 'url' => $info['url'], 'home' => $info['home'], 'path' => $info['path'], 'content_dir' => $info['content_dir'] ],
            'versions' => [ 'wordpress' => $info['wordpress'], 'php' => $info['php'], 'database' => $info['database'] ],
            'volumes'  => $this->job['volumes'] + 1,
            'database' => [ 'files' => array_keys( $this->sql_files() ), 'prefix' => $info['prefix'], 'charset' => $info['charset'], 'rows' => $this->job['dump']['rows'] ],
            'plugins'  => $info['plugins'],
            'theme'    => $info['theme'],
            'files'    => $this->job['files'],
            'left_out' => [ 'parts' => $this->job['skip'], 'tables' => $this->job['empty'], 'settings' => $info['private'], 'notes' => $this->job['notes'] ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }
}
