<?php
/**
 * Restore package
 *
 * Reads a package Site export made. A package is someone's upload until it is
 * restored: every name in it is checked before the first file is written, and
 * every file is checked against its checksum while it is.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Restore_Package {

    const MAX_FILES = 1000000;
    const CHUNK     = 1048576;

    private \ZipArchive $zip;
    /** @var array<string, string>|null name => SHA-256 */
    private ?array $sums = null;

    public function __construct( string $file ) {
        $this->zip = new \ZipArchive();
        if ( ! is_file( $file ) || true !== $this->zip->open( $file, \ZipArchive::RDONLY ) ) {
            throw new \RuntimeException( 'This file can\'t be opened as a ZIP. It may be incomplete: upload it again.' );
        }
    }

    /**
     * Reads the list of files, and what the package says about itself. Throws when it isn't one that can be restored.
     *
     * @return array{manifest: array, files: int, bytes: int, database: int} bytes and database: unpacked sizes
     */
    public function inspect(): array {
        if ( $this->zip->numFiles > self::MAX_FILES ) {
            throw new \RuntimeException( 'This package holds more files than a site has.' );
        }
        $files = $bytes = $database = 0;
        for ( $i = 0; $i < $this->zip->numFiles; $i++ ) {
            $entry = $this->zip->statIndex( $i );
            $name  = (string) ( $entry['name'] ?? '' );
            if ( ! self::is_safe( $name ) || $this->is_link( $i ) ) {
                throw new \RuntimeException( 'This package holds a file name that could write outside the site, so it was refused: ' . substr( $name, 0, 100 ) );
            }
            $bytes += (int) $entry['size'];
            if ( self::is_database( $name ) ) {
                $database += (int) $entry['size'];
            } elseif ( strpos( $name, 'wp-content/' ) === 0 ) {
                $files++;
            }
        }
        if ( $database === 0 || $files === 0 ) {
            throw new \RuntimeException( 'This isn\'t a package Site export made: it has no ' . ( $database === 0 ? 'database' : 'wp-content folder' ) . '.' );
        }
        $manifest = $this->manifest();
        $prefix   = $manifest['database']['prefix'];
        if ( ! is_string( $prefix ) || ! preg_match( '/^[A-Za-z0-9_]{1,50}$/D', $prefix ) ) { // what WordPress itself allows
            throw new \RuntimeException( 'The package gives a database table prefix no WordPress site can have, so it was refused.' );
        }
        return [ 'manifest' => $manifest, 'files' => $files, 'bytes' => $bytes, 'database' => $database ];
    }

    /** manifest.json, or what a package older than 3.15.0 says in its README. */
    private function manifest(): array {
        $json = $this->zip->getFromName( 'manifest.json' );
        if ( $json !== false ) {
            $manifest = json_decode( $json, true );
            if ( ! is_array( $manifest ) || ! isset( $manifest['format'], $manifest['database']['prefix'] ) ) {
                throw new \RuntimeException( 'The package\'s manifest.json can\'t be read.' );
            }
            if ( (int) $manifest['format'] > MMI_Site_Package::FORMAT ) {
                throw new \RuntimeException( 'This package was made by a newer version. Update MMI Data Pipeline first.' );
            }
            return $manifest;
        }
        $readme = (string) $this->zip->getFromName( 'README.txt' );
        $says   = fn( string $label ): string => preg_match( '/^' . $label . ':\s*(\S+)/m', $readme, $m ) ? $m[1] : '';
        if ( $says( 'Database table prefix' ) === '' ) {
            throw new \RuntimeException( 'This isn\'t a package Site export made.' );
        }
        return [
            'format'   => 0,
            'site'     => [ 'name' => $says( 'Website export' ), 'url' => $says( 'Site address' ) ],
            'versions' => [ 'wordpress' => $says( 'WordPress version' ) ],
            'database' => [ 'prefix' => $says( 'Database table prefix' ) ],
        ];
    }

    private static function is_database( string $name ): bool {
        return (bool) preg_match( '#^(database\.sql|database/[A-Za-z0-9._-]+\.sql)$#', $name );
    }

    /** Relative, going nowhere up, and with nothing in it that a server reads as something else. */
    private static function is_safe( string $name ): bool {
        return $name !== '' && $name[0] !== '/' && ! preg_match( '#(^|/)\.\.?(/|$)|\\\\|[\x00-\x1f]|^[A-Za-z]:#', $name );
    }

    private function is_link( int $index ): bool {
        return $this->zip->getExternalAttributesIndex( $index, $system, $attributes )
            && $system === \ZipArchive::OPSYS_UNIX && ( ( $attributes >> 16 ) & 0170000 ) === 0120000;
    }

    /**
     * Unpacks from entry $index until $deadline: SQL files to $dir/db, wp-content to $dir/new.
     *
     * @return int the next entry; the number of entries when it is finished
     */
    public function unpack( int $index, string $dir, float $deadline ): int {
        for ( ; $index < $this->zip->numFiles && microtime( true ) < $deadline; $index++ ) {
            $name = (string) $this->zip->getNameIndex( $index );
            if ( self::is_database( $name ) ) {
                $this->write( $index, $name, $dir . 'db/' . basename( $name ) );
            } elseif ( strpos( $name, 'wp-content/' ) === 0 && self::is_safe( $name ) ) {
                $this->write( $index, $name, $dir . 'new/' . substr( $name, strlen( 'wp-content/' ) ) );
            }
        }
        return $index;
    }

    public function count(): int {
        return $this->zip->numFiles;
    }

    private function write( int $index, string $name, string $to ): void {
        if ( substr( $name, -1 ) === '/' ) {
            wp_mkdir_p( $to );
            return;
        }
        wp_mkdir_p( dirname( $to ) );
        $in   = $this->zip->getStream( $name );
        $out  = $in ? fopen( $to, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams files of any size
        $hash = hash_init( 'sha256' );
        $left = (int) $this->zip->statIndex( $index )['size'];
        if ( ! $out ) {
            throw new \RuntimeException( "Could not write $name. Check that the wp-content folder is writable." );
        }
        while ( ! feof( $in ) ) {
            $data = (string) fread( $in, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams files of any size
            $left -= strlen( $data );
            if ( $left < 0 ) { // the free space was checked against the size it gave
                throw new \RuntimeException( "$name is larger than the package says, so it was refused." );
            }
            hash_update( $hash, $data );
            if ( fwrite( $out, $data ) !== strlen( $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams files of any size
                throw new \RuntimeException( "Could not write $name (is the disk full?)." );
            }
        }
        fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
        fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
        $sum = $this->sums()[ $name ] ?? '';
        if ( $sum === '' || ! hash_equals( $sum, hash_final( $hash ) ) ) {
            throw new \RuntimeException( "$name doesn't match its checksum: the package was changed or damaged on the way. Get it again." );
        }
        touch( $to, (int) ( $this->zip->statIndex( $index )['mtime'] ?? time() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- keeps the file's own date
    }

    /** @return array<string, string> */
    private function sums(): array {
        if ( $this->sums === null ) {
            preg_match_all( '/^([0-9a-f]{64})  (.+)$/m', (string) $this->zip->getFromName( 'SHA256SUMS.txt' ), $m );
            $this->sums = array_combine( $m[2], $m[1] );
        }
        return $this->sums;
    }
}
