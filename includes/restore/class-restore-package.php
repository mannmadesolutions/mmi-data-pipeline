<?php
/**
 * Restore package
 *
 * Reads a package Site export made: which of its files are the database and
 * which wp-content, and what it says about the site it came from.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Restore_Package extends MMI_Package_Reader {

    /**
     * Reads the list of files, and what the package says about itself. Throws when it isn't one that can be restored.
     *
     * @return array{manifest: array, files: int, bytes: int, database: int} bytes and database: unpacked sizes
     */
    public function inspect(): array {
        $files = $bytes = $database = 0;
        foreach ( $this->files() as $name => $size ) {
            $bytes += $size;
            if ( self::is_database( $name ) ) {
                $database += $size;
            } elseif ( strpos( $name, 'wp-content/' ) === 0 ) {
                $files++;
            }
        }
        if ( ( $this->read_manifest( PHP_INT_MAX )['kind'] ?? '' ) === 'content' ) {
            throw new \RuntimeException( 'This package holds content, not a whole site. Bring it in under Import, Content import.' );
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
        $manifest = $this->read_manifest( MMI_Site_Package::FORMAT );
        if ( $manifest ) {
            if ( ! isset( $manifest['database']['prefix'] ) ) {
                throw new \RuntimeException( 'The package\'s manifest.json can\'t be read.' );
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

    /**
     * Unpacks from entry $index until $deadline: SQL files to $dir/db, wp-content to $dir/new.
     *
     * @return int the next entry; the number of entries when it is finished
     */
    public function unpack( int $index, string $dir, float $deadline ): int {
        for ( ; $index < $this->zip->numFiles && microtime( true ) < $deadline; $index++ ) {
            $name = (string) $this->zip->getNameIndex( $index );
            if ( self::is_database( $name ) ) {
                $this->extract( $name, $dir . 'db/' . basename( $name ) );
            } elseif ( strpos( $name, 'wp-content/' ) === 0 && self::is_safe( $name ) ) {
                $this->extract( $name, $dir . 'new/' . substr( $name, strlen( 'wp-content/' ) ) );
            }
        }
        return $index;
    }

    public function count(): int {
        return $this->zip->numFiles;
    }
}
