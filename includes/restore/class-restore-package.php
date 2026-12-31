<?php
/**
 * Restore package
 *
 * Reads a package Site export made: which of its files are the database and
 * which wp-content, and what it says about the site it came from. A package
 * may be several ZIPs; an object of this class reads one of them.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Restore_Package extends MMI_Package_Reader {

    /**
     * Puts ZIPs in the order of their numbers, and checks that they are one package and all of it.
     *
     * @param string[] $files
     * @return array<int, string> number => file
     */
    public static function in_order( array $files ): array {
        $found = [];
        $names = [];
        $of    = 0;
        foreach ( $files as $file ) {
            $part                     = ( new self( $file ) )->part();
            $found[ $part['number'] ] = $file;
            $names[ $part['id'] ]     = true;
            $of                       = max( $of, $part['of'] );
        }
        if ( count( $names ) > 1 ) {
            throw new \RuntimeException( 'These ZIPs are from different packages.' );
        }
        $missing = self::missing( array_keys( $found ), $of );
        if ( $missing !== '' ) {
            throw new \RuntimeException( $missing );
        }
        ksort( $found );
        return $found;
    }

    /**
     * Which of a package's ZIPs aren't here yet, in words; '' when all are.
     *
     * @param int[] $numbers those that are
     * @param int   $of      how many there are, 0 while the first, which says so, isn't here
     */
    public static function missing( array $numbers, int $of ): string {
        if ( $of === 0 ) {
            return 'This package is several ZIP files, and file 1 isn\'t here yet. Choose the others too.';
        }
        $rest = array_diff( range( 1, $of ), $numbers );
        return $rest ? sprintf( 'This package is %d ZIP files. Still missing: file %s.', $of, implode( ', ', $rest ) ) : '';
    }

    /**
     * Reads the lists of files, and what the package says about itself. Throws when it isn't one that can be restored.
     *
     * @param array<int, string> $zips from in_order()
     * @return array{manifest: array, files: int, bytes: int, database: int} bytes and database: unpacked sizes
     */
    public static function inspect( array $zips, string $password ): array {
        $first = new self( $zips[1], $password );
        $files = $bytes = $database = 0;
        foreach ( $zips as $number => $zip ) {
            foreach ( ( $number === 1 ? $first : new self( $zip, $password ) )->files() as $name => $size ) { // audit-ok: opens each ZIP of the package once
                $bytes += $size;
                if ( self::is_database( $name ) ) {
                    $database += $size;
                } elseif ( strpos( $name, 'wp-content/' ) === 0 ) {
                    $files++;
                }
            }
        }
        if ( ( $first->read_manifest( PHP_INT_MAX )['kind'] ?? '' ) === 'content' ) {
            throw new \RuntimeException( 'This package holds content, not a whole site. Bring it in under Import, Content import.' );
        }
        if ( $database === 0 ) {
            throw new \RuntimeException( 'This isn\'t a package Site export made: it has no database.' );
        }
        $manifest = $first->manifest();
        if ( $files === 0 && empty( $manifest['left_out']['parts'] ) ) {
            throw new \RuntimeException( 'This isn\'t a package Site export made: it has no wp-content folder.' );
        }
        $prefix = $manifest['database']['prefix'];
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
