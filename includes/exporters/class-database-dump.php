<?php
/**
 * Database dump
 *
 * Writes this site's tables as SQL files with PHP alone, for hosts without
 * WP-CLI. Works until a deadline and goes on from the last row it wrote: a
 * table is read in the order of its key, never by counting rows, so a row
 * added or deleted meanwhile moves nothing. Files are cut at a size any
 * database tool takes, always between two statements.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Database_Dump extends MMI_Database_Link {

    const PIECE     = 33554432; // Bytes of SQL in one file, more or less.
    const STATEMENT = 1000000;  // Bytes of rows in one INSERT, more or less: well under every server's packet limit.
    const READ      = 8388608;  // Bytes of rows asked for at a time, by the table's average.
    const NO_TABLE  = 1146;     // MySQL's number for a table that isn't there.
    const START     = [ 'table' => 0, 'after' => null, 'piece' => 1, 'size' => 0, 'rows' => [] ];

    /** Said first in every file: rows go in as they are, in any order of tables. Each is a line of its own. */
    const HEAD = "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET foreign_key_checks = 0;\nSET unique_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n";

    private string $dir;
    /** @var resource */
    private $out;
    private array $at;

    /** @param string $dir folder the files go in, with a slash at the end */
    public function __construct( string $dir ) {
        $this->dir = $dir;
        $this->connect();
        $this->run( "SET SESSION sql_mode = '', time_zone = '+00:00', sql_quote_show_create = 1" );
    }

    /**
     * Goes on from $at until $deadline.
     *
     * @param array<string, string> $tables table => SQL condition its rows must meet, or ''
     * @param array                 $at     START, or what the last call returned
     * @return array $at from here; finished when 'table' is the number of tables. 'rows': rows per table
     */
    public function write( array $tables, array $at, float $deadline ): array {
        $this->at = $at;
        $this->open();
        $names = array_keys( $tables );
        while ( isset( $names[ $this->at['table'] ] ) ) {
            $table = $names[ $this->at['table'] ];
            try {
                $done = $this->copy( $table, $tables[ $table ], $deadline );
            } catch ( \RuntimeException $e ) {
                if ( $e->getCode() !== self::NO_TABLE ) {
                    throw $e;
                }
                unset( $this->at['rows'][ $table ] );
                $done = true; // deleted since the site was read
            }
            if ( $done ) {
                $this->at['table']++;
                $this->at['after'] = null;
            }
            if ( microtime( true ) >= $deadline ) {
                break;
            }
        }
        if ( ! fclose( $this->out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened in open()
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        return $this->at;
    }

    /** Opens the current file where the last call left it; what a killed one wrote after that is cut off. */
    private function open(): void {
        $this->out = fopen( sprintf( '%s%04d.sql', $this->dir, $this->at['piece'] ), 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a dump too large for WP_Filesystem
        if ( ! $this->out || ! ftruncate( $this->out, $this->at['size'] ) || fseek( $this->out, $this->at['size'] ) !== 0 ) {
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        if ( $this->at['size'] === 0 ) {
            $this->put( self::HEAD );
        }
    }

    private function put( string $sql ): void {
        if ( fwrite( $this->out, $sql ) !== strlen( $sql ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams the dump
            throw new \RuntimeException( MMI_Site_Package::DISK_FULL );
        }
        $this->at['size'] += strlen( $sql );
        if ( $this->at['size'] >= self::PIECE ) {
            fclose( $this->out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened in open()
            $this->at['piece']++;
            $this->at['size'] = 0;
            $this->open();
        }
    }

    /** Copies a table, or what fits before $deadline. True when it is finished. */
    private function copy( string $table, string $where, float $deadline ): bool {
        $columns = $this->columns( $table );
        $keys    = $this->keys( $table, $columns );
        if ( $this->at['after'] === null ) {
            $create = array_values( $this->rows( "SHOW CREATE TABLE `$table`" )[0] )[1];
            $this->put( "DROP TABLE IF EXISTS `$table`;\n" . MMI_Site_Package::portable_schema( $create ) . ";\n" );
            $this->at['rows'][ $table ] = 0;
        }
        if ( $where === '1=0' ) {
            return true;
        }
        $limit  = $keys ? $this->rows_at_a_time( $table ) : 0; // without a key there is no going on half-way: all of it, or again
        $select = implode( ', ', array_map( fn( $name, $kind ) => $kind === 'bits' ? "`$name` + 0 AS `$name`" : "`$name`", array_keys( $columns ), $columns ) );
        do {
            $tests = array_filter( [ $where, $this->at['after'] ? self::after( $keys, $this->at['after'] ) : '' ] );
            $sql   = "SELECT $select FROM `$table`" . ( $tests ? ' WHERE ( ' . implode( ' ) AND ( ', $tests ) . ' )' : '' )
                . ( $keys ? ' ORDER BY `' . implode( '`, `', $keys ) . "` LIMIT $limit" : '' );
            $count = $this->copy_rows( $table, $sql, $columns, $keys );
            if ( $count < $limit || ! $keys ) {
                return true;
            }
        } while ( microtime( true ) < $deadline );
        return false;
    }

    /** Writes the rows $sql finds, one row in memory at a time, and remembers the last one's key. */
    private function copy_rows( string $table, string $sql, array $columns, array $keys ): int {
        $result = $this->run( $sql, MYSQLI_USE_RESULT );
        $insert = "INSERT INTO `$table` (`" . implode( '`, `', array_keys( $columns ) ) . '`) VALUES ';
        $text   = '';
        $count  = 0;
        $last   = null;
        while ( $row = mysqli_fetch_assoc( $result ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions -- this class's own connection
            $values = [];
            foreach ( $columns as $name => $kind ) {
                $values[ $name ] = $this->literal( $row[ $name ], $kind );
            }
            $text .= ( $text === '' ? $insert : ",\n" ) . '(' . implode( ',', $values ) . ')';
            $last  = $values;
            $count++;
            if ( strlen( $text ) >= self::STATEMENT ) {
                $this->put( $text . ";\n" );
                $text = '';
            }
        }
        if ( mysqli_errno( $this->db->dbh ) ) { // phpcs:ignore WordPress.DB.RestrictedFunctions -- a connection lost half-way ends the loop like the last row does
            throw new \RuntimeException( "The database stopped answering while $table was copied: " . mysqli_error( $this->db->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
        }
        if ( $text !== '' ) {
            $this->put( $text . ";\n" );
        }
        if ( $last && $keys ) {
            $this->at['after'] = array_map( fn( $key ) => $last[ $key ], $keys );
        }
        $this->at['rows'][ $table ] += $count;
        return $count;
    }

    /** A value as SQL. Binary data is written as hex, which no tool or connection can change on the way. */
    private function literal( ?string $value, string $kind ): string {
        if ( $value === null ) {
            return 'NULL';
        }
        if ( $kind === 'number' || $kind === 'bits' ) {
            return $value;
        }
        if ( $kind === 'binary' ) {
            return $value === '' ? "''" : '0x' . bin2hex( $value );
        }
        return $this->quote( $value );
    }

    /**
     * SQL for the rows after the one with these key values. Spelled out, because MySQL reads a whole index to answer
     * ( a, b ) > ( 1, 2 ).
     *
     * @param string[] $values SQL literals
     */
    private static function after( array $keys, array $values ): string {
        $any  = [];
        $same = '';
        foreach ( $keys as $i => $key ) {
            $any[] = "( $same`$key` > {$values[ $i ]} )";
            $same .= "`$key` = {$values[ $i ]} AND ";
        }
        return ( count( $keys ) > 1 ? "`{$keys[0]}` >= {$values[0]} AND " : '' ) . '( ' . implode( ' OR ', $any ) . ' )';
    }

    /** @return array<string, string> column => number, bits, binary, list or text; without those the database fills in itself */
    private function columns( string $table ): array {
        $columns = [];
        foreach ( $this->rows( "SHOW COLUMNS FROM `$table`" ) as $column ) {
            if ( preg_match( self::WORKED_OUT, $column['Extra'] ) ) {
                continue;
            }
            $type = strtolower( $column['Type'] );
            if ( preg_match( '/^(tiny|small|medium|big)?int|^decimal/', $type ) ) {
                $kind = 'number';
            } elseif ( strncmp( $type, 'bit', 3 ) === 0 ) {
                $kind = 'bits';
            } elseif ( preg_match( '/binary|blob|geometry|point|linestring|polygon|collection|^vector/', $type ) ) {
                $kind = 'binary';
            } else {
                $kind = preg_match( '/^(enum|set|float|double)/', $type ) ? 'list' : 'text'; // fine as text, but not to go on from
            }
            $columns[ $column['Field'] ] = $kind;
        }
        return $columns;
    }

    /** The columns that tell the table's rows apart: its primary key, or a unique one without empty values. */
    private function keys( string $table, array $columns ): array {
        $keys = [];
        foreach ( $this->rows( "SHOW INDEX FROM `$table` WHERE Non_unique = 0" ) as $part ) {
            $keys[ $part['Key_name'] ][ (int) $part['Seq_in_index'] ] = $part;
        }
        uksort( $keys, fn( $a, $b ) => ( $b === 'PRIMARY' ) <=> ( $a === 'PRIMARY' ) );
        foreach ( $keys as $parts ) {
            ksort( $parts );
            $fit = array_filter( $parts, fn( $part ) => $part['Null'] !== 'YES' && isset( $columns[ (string) $part['Column_name'] ] ) && $columns[ (string) $part['Column_name'] ] !== 'list' );
            if ( count( $fit ) === count( $parts ) ) {
                return array_column( $parts, 'Column_name' );
            }
        }
        return [];
    }

    private function rows_at_a_time( string $table ): int {
        $status = $this->rows( 'SHOW TABLE STATUS WHERE Name = ' . $this->quote( $table ) )[0] ?? [];
        return (int) max( 20, min( 5000, self::READ / max( 1, (int) ( $status['Avg_row_length'] ?? 0 ) ) ) );
    }
}
