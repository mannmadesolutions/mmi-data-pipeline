<?php
/**
 * File list
 *
 * Finds every file of wp-content that belongs in a site package and writes
 * their names to a file, one per line. Works until a deadline: the folders
 * still to look in are a list in a file too, so nothing grows in memory and
 * the next request goes on where this one stopped.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_File_List {

    const START = [ 'folder' => 0, 'folders' => 0, 'names' => 0, 'files' => 0, 'bytes' => 0, 'links' => [ 0, [] ], 'missed' => [ 0, [] ], 'odd' => [ 0, [] ] ];
    const TOLD  = 10; // Names kept of links and files that stay behind; the rest are counted.

    /** Top-level wp-content folders a site rebuilds by itself, logs, and other backups. */
    const SKIP_DIRS = [ 'cache', 'upgrade', 'upgrade-temp-backup', 'backups', 'backup', 'updraft', 'ai1wm-backups', 'aiowps_backups', 'backups-dup-lite', 'backups-dup-pro', 'wpvividbackups', 'wflogs', 'mmi-logs' ];

    /** Cache files made for this server. On a host without the same cache service they can stop the site loading. */
    const SKIP_FILES = [ 'object-cache.php', 'advanced-cache.php', 'runcache-config.php' ];

    /** Folders of the suite's private directory that hold logs, other packages and exports, not the site's own data. */
    const SKIP_PRIVATE = [ 'content-exports', 'content-imports', 'site-exports', 'data-pipeline-exports', 'logs', 'mmpt-logs', 'heavy-jobs', 'check-runner' ];

    private string $content;
    private string $own;
    private array $left_out;
    private string $names;
    private string $folders;
    private array $at;

    /**
     * @param string   $content  the site's wp-content folder
     * @param string   $own      folder the packages are kept in, never packed
     * @param string[] $left_out top-level folders a person left out
     * @param string   $names    file the names go in; lines that are there already stay
     */
    public function __construct( string $content, string $own, array $left_out, string $names ) {
        $this->content  = untrailingslashit( $content ) . '/';
        $this->own      = (string) realpath( $own );
        $this->left_out = array_flip( array_merge( $left_out, self::SKIP_DIRS ) );
        $this->names    = $names;
        $this->folders  = $names . '.folders';
    }

    /**
     * Goes on from $at until $deadline.
     *
     * @param array $at START, or what the last call returned
     * @return array $at from here; finished when 'folder' equals 'folders'
     */
    public function walk( array $at, float $deadline ): array {
        $names   = self::open( $this->names, $at['names'] );
        $folders = self::open( $this->folders, $at['folders'] );
        if ( $at['folders'] === 0 ) {
            $at['folders'] += self::put( $folders, "\n" ); // wp-content itself
        }
        $this->at = $at;
        do {
            fseek( $folders, $this->at['folder'] );
            $folder = (string) fgets( $folders );
            if ( $folder === '' ) {
                break;
            }
            $this->at['folder'] += strlen( $folder );
            [ $files, $inside ]  = $this->look_in( rtrim( $folder, "\n" ) );
            fseek( $folders, $this->at['folders'] );
            $this->at['folders'] += self::put( $folders, $inside );
            $this->at['names']   += self::put( $names, $files );
        } while ( microtime( true ) < $deadline );
        fclose( $names ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
        fclose( $folders ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
        return $this->at;
    }

    /**
     * Opens a list for adding at $size, less what a killed request wrote after that.
     *
     * @return resource
     */
    private static function open( string $file, int $size ) {
        $list = fopen( $file, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a list too long for memory
        if ( ! $list || ! ftruncate( $list, $size ) || fseek( $list, $size ) !== 0 ) {
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        return $list;
    }

    /** @param resource $list */
    private static function put( $list, string $lines ): int {
        if ( fwrite( $list, $lines ) !== strlen( $lines ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        return strlen( $lines );
    }

    /**
     * One folder's files and folders that belong in the package, as lines for the two lists.
     *
     * @param string $folder inside wp-content, '' for wp-content itself
     * @return array{0: string, 1: string}
     */
    private function look_in( string $folder ): array {
        $path  = $this->content . ( $folder === '' ? '' : $folder . '/' );
        $found = is_readable( $path ) && is_executable( $path ) ? scandir( $path ) : false;
        if ( $found === false ) {
            $this->tell( 'missed', $folder . '/' );
            return [ '', '' ];
        }
        $files = $folders = '';
        foreach ( array_diff( $found, [ '.', '..' ] ) as $name ) {
            $inner = $folder === '' ? $name : "$folder/$name";
            $kind  = $this->belongs( $path . $name, $name, $inner );
            if ( $kind === 'folder' ) {
                $folders .= $inner . "\n";
            } elseif ( $kind === 'file' ) {
                $files .= "wp-content/$inner\n";
                $this->at['files']++;
                $this->at['bytes'] += (int) @filesize( $path . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- deleted since it was listed: packing it says so
            }
        }
        return [ $files, $folders ];
    }

    /** Whether $path goes in the package: file, folder, or '' when it stays behind. */
    private function belongs( string $path, string $name, string $inner ): string {
        $top    = $inner === $name;
        // A host that keeps PHP inside some folders answers no to everything about a link that leaves them, with a warning.
        $link   = @is_link( $path ) || ( (string) ini_get( 'open_basedir' ) !== '' && ! @file_exists( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- see above
        $folder = ! $link && is_dir( $path );
        if ( $top && ( $folder ? isset( $this->left_out[ $name ] ) || isset( $this->left_out[ strtolower( $name ) ] ) || strpos( $name, 'mmi-restore-' ) === 0 : in_array( $name, self::SKIP_FILES, true ) ) ) { // audit-ok: three names, and only for wp-content's own files
            return '';
        }
        if ( $link ) {
            $this->tell( 'links', $inner );
            return '';
        }
        if ( $folder && ( $name === 'node_modules' || $name === '.git' || realpath( $path ) === $this->own || $this->is_working_folder( $inner ) ) ) {
            return '';
        }
        if ( ! $folder && ( ! is_file( $path ) || preg_match( '/\.(log|tmp)$/i', $name ) ) ) {
            return '';
        }
        if ( ! MMI_Package_Reader::is_safe( $name ) ) { // Restore refuses a package that holds one
            $this->tell( 'odd', (string) preg_replace( '/[\x00-\x1f]/', '?', $inner ) );
            return '';
        }
        return $folder ? 'folder' : 'file';
    }

    private function is_working_folder( string $inner ): bool {
        return preg_match( '#^uploads/mmi-private-[^/]+/([^/]+)$#', $inner, $m ) && isset( array_flip( self::SKIP_PRIVATE )[ $m[1] ] );
    }

    private function tell( string $what, string $name ): void {
        $this->at[ $what ] = self::told( $this->at[ $what ], $name );
    }

    /** Adds $name to a count that also holds its first names. */
    public static function told( array $list, string $name ): array {
        $list[0]++;
        if ( count( $list[1] ) < self::TOLD ) {
            $list[1][] = wp_check_invalid_utf8( $name, true );
        }
        return $list;
    }
}
