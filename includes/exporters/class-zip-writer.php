<?php
/**
 * ZIP writer
 *
 * Writes a ZIP one file at a time, straight to disk. PHP's ZipArchive only
 * notes each file and reads them all when it closes, so a checksum needs a
 * second read of every file, one deleted meanwhile (a live site's cache)
 * fails the whole archive, and nothing can report progress. Here a file is
 * read once: its SHA-256, CRC and compressed bytes come out of the same pass.
 *
 * The archive is an ordinary ZIP any tool opens. ZIP64 records are written
 * only when a size or the number of files needs them. With a password every
 * file is encrypted (MMI_Zip_Cipher); their names are not.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Zip_Writer {

    const CHUNK     = 1048576;
    const LIMIT_32  = 0xFFFFFFFF;
    const LIMIT_16  = 0xFFFF;
    const BIG_FILE  = 4000000000; // Bytes. Room below 4 GB for data that grows when compressed.
    const UTF8_FLAG = 0x0800;
    const LOCKED    = 0x0001; // Flag of an encrypted file.
    const TINY      = 20;     // Bytes.
    const AES       = 99;     // Method of an encrypted file; its real one is in the extra field.

    /** Already compressed: storing them saves the CPU and loses nothing. */
    const STORED = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp3', 'm4a', 'ogg', 'mp4', 'm4v', 'mov', 'webm', 'zip', 'gz', 'br', 'zst', '7z', 'rar', 'woff', 'woff2', 'docx', 'xlsx', 'pptx' ];

    private string $path;
    /** @var resource */
    private $out;
    private int $offset      = 0;
    private int $entries     = 0;
    private string $central  = '';
    private int $listed      = 0; // Bytes of $central that pause() has saved.
    private string $password;

    /**
     * Opens $path.part; close() renames it to $path, so a half-written archive never has the final name.
     *
     * @param array $from what pause() returned, to go on where another request stopped; what was written after it is cut off
     */
    public function __construct( string $path, array $from = [], string $password = '' ) {
        $this->path     = $path;
        $this->password = $password;
        $out            = fopen( $path . '.part', $from ? 'r+b' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams an archive too large for WP_Filesystem
        if ( ! $out ) {
            throw new \RuntimeException( 'Could not create the ZIP file.' );
        }
        $this->out = $out;
        if ( $from ) {
            $this->offset  = (int) $from['offset'];
            $this->entries = (int) $from['entries'];
            $this->central = (string) file_get_contents( $path . '.list', false, null, 0, (int) $from['list'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- this class's own file
            if ( strlen( $this->central ) !== (int) $from['list'] || ! ftruncate( $out, $this->offset ) || fseek( $out, $this->offset ) !== 0 ) {
                throw new \RuntimeException( 'The half-written ZIP file is damaged. Start the export again.' );
            }
        }
        $this->listed = strlen( $this->central );
    }

    /**
     * Where the archive is, between two files, for another request to go on from.
     *
     * @return array{offset: int, entries: int, list: int}
     */
    public function pause(): array {
        // The list only grows: what is there up to the last pause is still right.
        $list = fopen( $this->path . '.list', 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- appends to this class's own file
        $new  = substr( $this->central, $this->listed );
        if ( ! $list || fseek( $list, $this->listed ) !== 0 || fwrite( $list, $new ) !== strlen( $new ) || ! fclose( $list ) || ! fflush( $this->out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
            throw new \RuntimeException( 'Could not write the ZIP file (is the disk full?).' );
        }
        $this->listed = strlen( $this->central );
        return [ 'offset' => $this->offset, 'entries' => $this->entries, 'list' => $this->listed ];
    }

    /** Bytes written so far. */
    public function size(): int {
        return $this->offset;
    }

    /**
     * Adds a file from disk. Reads no further than its size at the start, so a file still being written to can't hold it up.
     *
     * @param bool $as_is don't spend time compressing it
     * @return array{sha256: string, whole: bool}|null null when it can't be opened; whole is false when it shrank while it was read
     */
    public function add_file( string $file, string $name, bool $as_is = false ): ?array {
        $in = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- a file deleted or closed to us since it was listed: the caller reports it
        if ( ! $in ) {
            return null;
        }
        $stat = fstat( $in );
        $left = (int) $stat['size'];
        $ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        $sha  = $this->write_entry(
            $name,
            $left,
            (int) $stat['mtime'],
            $left > 0 && ! $as_is && ! in_array( $ext, self::STORED, true ),
            function () use ( $in, &$left ): string {
                $data  = $left > 0 ? (string) fread( $in, min( self::CHUNK, $left ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- chunked read
                $left -= strlen( $data );
                return $data;
            }
        );
        fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
        return [ 'sha256' => $sha, 'whole' => $left === 0 ];
    }

    /** Adds a small file from a string and returns its SHA-256. */
    public function add_string( string $name, string $data ): string {
        $next = $data;
        return $this->write_entry(
            $name,
            strlen( $data ),
            time(),
            $data !== '',
            function () use ( &$next ): string {
                $chunk = $next;
                $next  = '';
                return $chunk;
            }
        );
    }

    /** Writes the file list, gives the archive its name and returns its size in bytes. $comment: text that ZIP tools show with the archive. */
    public function close( string $comment = '' ): int {
        $start = $this->offset;
        $size  = strlen( $this->central );
        $this->write( $this->central );
        if ( $this->entries >= self::LIMIT_16 || $start >= self::LIMIT_32 || $size >= self::LIMIT_32 ) {
            $end = $this->offset;
            $this->write( pack( 'VPvvVVPPPP', 0x06064b50, 44, 0x0333, 45, 0, 0, $this->entries, $this->entries, $size, $start ) );
            $this->write( pack( 'VVPV', 0x07064b50, 0, $end, 1 ) );
        }
        $count = min( $this->entries, self::LIMIT_16 );
        $this->write( pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, min( $size, self::LIMIT_32 ), min( $start, self::LIMIT_32 ), strlen( $comment ) ) . $comment );
        if ( ! fclose( $this->out ) || ! rename( $this->path . '.part', $this->path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened in the constructor; atomic swap
            throw new \RuntimeException( 'Could not finish the ZIP file (is the disk full?).' );
        }
        if ( is_file( $this->path . '.list' ) ) {
            unlink( $this->path . '.list' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- this class's own file
        }
        return $this->offset;
    }

    /**
     * Writes one entry: a header with empty sizes, the data, then the header's sizes once they are known.
     *
     * @param callable(): string $read next piece of the file, '' at its end
     */
    private function write_entry( string $name, int $size, int $mtime, bool $deflate, callable $read ): string {
        $big    = $size > self::BIG_FILE;
        $method = $deflate ? 8 : 0;
        $when   = getdate( $mtime );
        $year   = min( 127, max( 0, $when['year'] - 1980 ) );
        $dos    = [ ( $when['hours'] << 11 ) | ( $when['minutes'] << 5 ) | ( $when['seconds'] >> 1 ), ( $year << 9 ) | ( $when['mon'] << 5 ) | $when['mday'] ];
        $lock   = $this->password === '' ? null : new MMI_Zip_Cipher( $this->password );
        $flags  = self::UTF8_FLAG | ( $lock ? self::LOCKED : 0 );
        // As WinZip does, and PHP's ZIP library expects: a checksum, except where the file is so small that it would give the text away.
        $tiny   = $lock && $size < self::TINY;
        $locked = $lock ? pack( 'vvva2Cv', 0x9901, 7, $tiny ? 2 : 1, 'AE', 3, $method ) : '';
        $method = $lock ? self::AES : $method;
        $needs  = $lock ? 51 : ( $big ? 45 : 20 );
        $header = $this->offset;
        $this->write( pack( 'VvvvvvVVVvv', 0x04034b50, $needs, $flags, $method, $dos[0], $dos[1], 0, 0, 0, strlen( $name ), ( $big ? 20 : 0 ) + strlen( $locked ) ) . $name . ( $big ? pack( 'vvPP', 1, 16, 0, 0 ) : '' ) . $locked );

        $sha    = hash_init( 'sha256' );
        $crc    = hash_init( 'crc32b' );
        $zip    = $deflate ? deflate_init( ZLIB_ENCODING_RAW, [ 'level' => 6 ] ) : null;
        $data   = $this->offset;
        $length = 0;
        $this->write( $lock ? $lock->head() : '' );
        while ( ( $chunk = $read() ) !== '' ) {
            $length += strlen( $chunk );
            hash_update( $sha, $chunk );
            hash_update( $crc, $chunk );
            $chunk = $zip ? deflate_add( $zip, $chunk, ZLIB_NO_FLUSH ) : $chunk;
            $this->write( $lock ? $lock->add( $chunk ) : $chunk );
        }
        if ( $zip ) {
            $chunk = deflate_add( $zip, '', ZLIB_FINISH );
            $this->write( $lock ? $lock->add( $chunk ) : $chunk );
        }
        $this->write( $lock ? $lock->tail() : '' );
        $packed = $this->offset - $data;
        $crc    = $tiny ? 0 : hexdec( hash_final( $crc ) );

        fseek( $this->out, $header + 14 );
        $this->put( pack( 'VVV', $crc, $big ? self::LIMIT_32 : $packed, $big ? self::LIMIT_32 : $length ) );
        if ( $big ) {
            fseek( $this->out, $header + 30 + strlen( $name ) + 4 );
            $this->put( pack( 'PP', $length, $packed ) );
        }
        fseek( $this->out, $this->offset );

        $extra = ( $big ? pack( 'PP', $length, $packed ) : '' ) . ( $header >= self::LIMIT_32 ? pack( 'P', $header ) : '' );
        $needs = $extra === '' ? $needs : max( $needs, 45 );
        $extra = ( $extra === '' ? '' : pack( 'vv', 1, strlen( $extra ) ) . $extra ) . $locked;
        // Made on Unix, a regular file with mode 0644.
        $this->central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0333, $needs, $flags, $method, $dos[0], $dos[1], $crc, $big ? self::LIMIT_32 : $packed, $big ? self::LIMIT_32 : $length, strlen( $name ), strlen( $extra ), 0, 0, 0, 0100644 << 16, min( $header, self::LIMIT_32 ) ) . $name . $extra;
        $this->entries++;
        return hash_final( $sha );
    }

    /** Appends to the archive. */
    private function write( string $data ): void {
        $this->put( $data );
        $this->offset += strlen( $data );
    }

    /** Writes at the current position; a short write means the disk is full. */
    private function put( string $data ): void {
        if ( $data !== '' && fwrite( $this->out, $data ) !== strlen( $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams the archive
            throw new \RuntimeException( 'Could not write the ZIP file (is the disk full?).' );
        }
    }
}
