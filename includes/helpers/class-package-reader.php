<?php
/**
 * Package reader
 *
 * Opens a ZIP this plugin made. Until it is used it is someone's upload: every
 * name in it is checked before anything is written, no file may be larger than
 * the ZIP says, and each is checked against SHA256SUMS.txt while it is read.
 *
 * @package MannMade\DataPipeline\Helpers
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Package_Reader {

    const MAX_FILES = 1000000;
    const CHUNK     = 1048576;

    protected \ZipArchive $zip;
    /** @var array<string, string>|null name => SHA-256 */
    private ?array $sums = null;

    public function __construct( string $file, string $password = '' ) {
        $this->zip = new \ZipArchive();
        if ( ! is_file( $file ) || true !== $this->zip->open( $file, \ZipArchive::RDONLY ) ) {
            throw new \RuntimeException( 'This file can\'t be opened as a ZIP. It may be incomplete: upload it again.' );
        }
        if ( $password !== '' ) {
            $this->zip->setPassword( $password );
        }
    }

    /* ── One of several ZIPs, and a password ─────────────────────────────── */

    /** The comment that says which ZIP of package $id this is. $of: how many there are, known only to the first. */
    public static function stamp( string $id, int $number, int $of = 0 ): string {
        return "MMI site package $id, file $number" . ( $of ? " of $of" : '' );
    }

    /**
     * What stamp() said.
     *
     * @return array{id: string, number: int, of: int} a ZIP without a stamp is a whole package
     */
    public function part(): array {
        return preg_match( '/^MMI site package ([0-9a-f]{12}), file (\d{1,4})(?: of (\d{1,4}))?$/', (string) $this->zip->comment, $m )
            ? [ 'id' => $m[1], 'number' => (int) $m[2], 'of' => (int) ( $m[3] ?? 0 ) ]
            : [ 'id' => '', 'number' => 1, 'of' => 1 ];
    }

    /** Whether it takes a password to read. */
    public function is_locked(): bool {
        $first = $this->zip->statIndex( 0 );
        return $first && ! empty( $first['encryption_method'] );
    }

    /** Whether the password it was opened with is the right one. Reads its smallest file. */
    public function opens(): bool {
        $small = null;
        for ( $i = 0; $i < $this->zip->numFiles; $i++ ) {
            $entry = $this->zip->statIndex( $i );
            if ( $entry['size'] > 0 && ( ! $small || $entry['size'] < $small['size'] ) ) {
                $small = $entry;
            }
        }
        return $small && @$this->zip->getFromIndex( $small['index'] ) !== false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a wrong password is a warning
    }

    /**
     * Every file's name and unpacked size. Throws on a name that could be written outside its folder.
     *
     * @return array<string, int>
     */
    public function files(): array {
        if ( $this->zip->numFiles > self::MAX_FILES ) {
            throw new \RuntimeException( 'This package holds more files than a site has.' );
        }
        $files = [];
        for ( $i = 0; $i < $this->zip->numFiles; $i++ ) {
            $entry = $this->zip->statIndex( $i );
            $name  = (string) ( $entry['name'] ?? '' );
            if ( ! self::is_safe( $name ) || $this->is_link( $i ) ) {
                throw new \RuntimeException( 'This package holds a file name that could write outside the site, so it was refused: ' . substr( $name, 0, 100 ) );
            }
            $files[ $name ] = (int) $entry['size'];
        }
        return $files;
    }

    /** manifest.json; empty when there is none. $newest: the newest format this plugin knows. */
    public function read_manifest( int $newest ): array {
        $json = $this->zip->getFromName( 'manifest.json' );
        if ( $json === false ) {
            return [];
        }
        $manifest = json_decode( $json, true );
        if ( ! is_array( $manifest ) || ! isset( $manifest['format'] ) ) {
            throw new \RuntimeException( 'The package\'s manifest.json can\'t be read.' );
        }
        if ( (int) $manifest['format'] > $newest ) {
            throw new \RuntimeException( 'This package was made by a newer version. Update MMI Data Pipeline first.' );
        }
        return $manifest;
    }

    /** Relative, going nowhere up, and with nothing in it that a server reads as something else. */
    public static function is_safe( string $name ): bool {
        return $name !== '' && $name[0] !== '/' && ! preg_match( '#(^|/)\.\.?(/|$)|\\\\|[\x00-\x1f]|^[A-Za-z]:#', $name );
    }

    private function is_link( int $index ): bool {
        return $this->zip->getExternalAttributesIndex( $index, $system, $attributes )
            && $system === \ZipArchive::OPSYS_UNIX && ( ( $attributes >> 16 ) & 0170000 ) === 0120000;
    }

    /** A JSON file in the package. */
    public function json( string $name ): array {
        $text = $this->zip->getFromName( $name );
        if ( $text === false || ! hash_equals( $this->sum( $name ), hash( 'sha256', $text ) ) ) {
            throw new \RuntimeException( self::changed( $name ) );
        }
        return (array) json_decode( $text, true );
    }

    /** Writes the file $name to $to, whose folder is made when it isn't there. */
    public function extract( string $name, string $to ): void {
        if ( substr( $name, -1 ) === '/' ) {
            wp_mkdir_p( $to );
            return;
        }
        wp_mkdir_p( dirname( $to ) );
        $stat = $this->zip->statName( $name );
        $in   = $this->zip->getStream( $name );
        $out  = $in ? fopen( $to, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams files of any size
        $hash = hash_init( 'sha256' );
        $left = (int) ( $stat['size'] ?? 0 );
        if ( ! $out ) {
            throw new \RuntimeException( "Could not write $name. Check that the wp-content folder is writable." );
        }
        while ( ! feof( $in ) ) {
            $data  = (string) fread( $in, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams files of any size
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
        if ( ! hash_equals( $this->sum( $name ), hash_final( $hash ) ) ) {
            throw new \RuntimeException( self::changed( $name ) );
        }
        touch( $to, (int) ( $stat['mtime'] ?? time() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- keeps the file's own date
    }

    private static function changed( string $name ): string {
        return "$name doesn't match its checksum: the package was changed or damaged on the way. Get it again.";
    }

    /** The checksum the package gives for $name; "none", which no file has, when it gives none. */
    public function sum( string $name ): string {
        if ( $this->sums === null ) {
            $number = $this->part()['number'];
            preg_match_all( '/^([0-9a-f]{64})  (.+)$/m', (string) $this->zip->getFromName( $number > 1 ? "SHA256SUMS-$number.txt" : 'SHA256SUMS.txt' ), $m );
            $this->sums = array_combine( $m[2], $m[1] );
        }
        return $this->sums[ $name ] ?? 'none';
    }
}
