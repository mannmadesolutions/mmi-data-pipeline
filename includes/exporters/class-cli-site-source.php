<?php
/**
 * CLI site source
 *
 * Reads a site through WP-CLI, which may be another install on this server.
 * Needs exec(), and a process that may take as long as each command does.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Cli_Site_Source implements MMI_Site_Source {

    const TIME_LIMIT = 3600; // Seconds the longest command may take.

    private string $site;
    private string $bin;
    private string $work;

    /**
     * @param string $site folder WordPress is in
     * @param string $work folder for temporary files, with a slash at the end
     */
    public function __construct( string $site, string $wp_bin, string $work ) {
        $this->site = $site;
        $this->bin  = $wp_bin;
        $this->work = $work;
    }

    /**
     * Runs a WP-CLI command in the site. The content export loads its plugins, so their post types are known; nothing else needs them.
     *
     * @return array{0: int, 1: string, 2: string} exit code, output, errors
     */
    private function wp( string $command, bool $with_plugins = false ): array {
        $limit = is_executable( '/usr/bin/timeout' ) ? '/usr/bin/timeout ' . self::TIME_LIMIT . ' ' : '';
        $error = $this->work . 'errors.txt';
        $out   = [];
        $code  = 0;
        exec( $limit . escapeshellarg( $this->bin ) . ' --path=' . escapeshellarg( $this->site ) . ' --skip-themes' . ( $with_plugins ? ' ' : ' --skip-plugins ' ) . $command . ' 2>' . escapeshellarg( $error ), $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- every argument is escaped here or by the caller
        return [ $code, implode( "\n", $out ), trim( (string) file_get_contents( $error ) ) ]; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a small local file
    }

    public function info( array $ask ): array {
        $code              = sprintf( 'echo "\nMMI_SITE_INFO" . wp_json_encode( ( require %s )( json_decode( %s, true ) ) ) . "\n";', var_export( __DIR__ . '/site-info.php', true ), var_export( (string) wp_json_encode( $ask ), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- writes two strings as PHP
        [ , $out, $error ] = $this->wp( 'eval ' . escapeshellarg( $code ) );
        $info              = preg_match( '/^MMI_SITE_INFO(.+)$/m', $out, $m ) ? json_decode( $m[1], true ) : null;
        if ( ! is_array( $info ) ) {
            throw new \RuntimeException( 'The site could not be read: ' . substr( $error !== '' ? $error : 'WordPress did not start.', 0, 300 ) );
        }
        return $info;
    }

    /** All at once: mysqldump gives one consistent copy, and is several times faster than PHP. */
    public function dump( array $tables, string $dir, array $at, float $deadline ): array {
        // One dump per condition: mysqldump applies --where to every table it is given.
        $groups = [];
        foreach ( $tables as $table => $condition ) {
            $groups[ $condition ][] = $table;
        }
        $out = fopen( $dir . '0001.sql', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a dump too large for WP_Filesystem
        if ( ! $out ) {
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        fwrite( $out, "-- Import this file into an empty database, or over a new WordPress install's.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        foreach ( $groups as $condition => $names ) {
            $part = $this->work . 'part.sql';
            [ $code, , $error ] = $this->wp(
                'db export ' . escapeshellarg( $part ) . ' --tables=' . escapeshellarg( implode( ',', $names ) )
                // One consistent copy without locking a busy store's tables, readable by MySQL and MariaDB alike.
                . ' --single-transaction --skip-lock-tables --skip-comments --skip-triggers --hex-blob --default-character-set=utf8mb4'
                . ( $condition === '' ? '' : ' --where=' . escapeshellarg( $condition ) )
            );
            if ( $code !== 0 || ! is_file( $part ) ) {
                throw new \RuntimeException( 'Database export failed: ' . substr( $error, 0, 300 ) );
            }
            self::append_portable( $part, $out );
            unlink( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- this class's own temporary file
        }
        if ( ! fclose( $out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        return [ 'table' => count( $tables ), 'rows' => $this->count_rows( $tables ) ];
    }

    /**
     * Copies a dump onto the end of $out, changing what only the server that made it understands: MariaDB's
     * "sandbox mode" first line, which MySQL's client refuses, and collations only one of MySQL and MariaDB has.
     *
     * @param resource $out
     */
    private static function append_portable( string $part, $out ): void {
        $in     = fopen( $part, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- read line by line
        $schema = false;
        while ( ( $line = fgets( $in ) ) !== false ) {
            if ( strpos( $line, 'enable the sandbox mode' ) !== false && strncmp( $line, '/*', 2 ) === 0 ) {
                continue;
            }
            if ( strncmp( $line, 'CREATE TABLE', 12 ) === 0 ) {
                $schema = true;
            }
            if ( $schema ) {
                $line   = MMI_Site_Package::portable_schema( $line );
                $schema = substr( rtrim( $line ), -1 ) !== ';';
            }
            if ( fwrite( $out, $line ) !== strlen( $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams the dump
                throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
            }
        }
        fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
    }

    /**
     * Rows per table, counted just after the dump.
     *
     * @param array<string, string> $tables
     * @return array<string, int>
     */
    private function count_rows( array $tables ): array {
        $sql = [];
        foreach ( $tables as $table => $condition ) {
            $sql[] = "SELECT '$table', COUNT(*) FROM `$table`" . ( $condition === '' ? '' : ' WHERE ' . $condition );
        }
        [ , $out ] = $this->wp( 'db query ' . escapeshellarg( implode( ' UNION ALL ', $sql ) ) . ' --skip-column-names' );
        preg_match_all( '/^(\S+)\t(\d+)$/m', $out, $m );
        return array_map( 'intval', array_combine( $m[1], $m[2] ) );
    }

    /** Never split: the parts would share this one name. */
    public function content( string $file ): bool {
        [ $code ] = $this->wp( 'export --dir=' . escapeshellarg( dirname( $file ) ) . ' --filename_format=' . escapeshellarg( basename( $file ) ) . ' --max_file_size=-1', true );
        return $code === 0 && is_file( $file );
    }
}
