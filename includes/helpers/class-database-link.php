<?php
/**
 * Database link
 *
 * A second connection to this site's database, for copying whole tables out of
 * it or into it: the settings that takes would change how the rest of the
 * request reads and writes.
 *
 * @package MannMade\DataPipeline\Helpers
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class MMI_Database_Link {

    /** Columns whose value the database works out itself; MySQL's DEFAULT_GENERATED isn't one. */
    const WORKED_OUT = '/\b(VIRTUAL|STORED|PERSISTENT)\b/i';

    protected \wpdb $db;

    protected function connect(): void {
        $this->db = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
        $this->db->suppress_errors();
        $this->run( 'SET NAMES utf8mb4' );
    }

    /**
     * Runs one statement as it is. $wpdb->query() would check and strip the text of a package's rows.
     *
     * @param int $mode MYSQLI_USE_RESULT reads the rows one by one instead of holding them all
     * @return \mysqli_result|bool
     */
    protected function run( string $sql, int $mode = MYSQLI_STORE_RESULT ) {
        $result = mysqli_query( $this->db->dbh, $sql, $mode ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- see above
        if ( $result === false ) {
            throw new \RuntimeException( 'The database refused a step: ' . mysqli_error( $this->db->dbh ), mysqli_errno( $this->db->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
        }
        return $result;
    }

    /** @return array<int, array> */
    protected function rows( string $sql ): array {
        return mysqli_fetch_all( $this->run( $sql ), MYSQLI_ASSOC ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
    }

    protected function quote( string $value ): string {
        return "'" . mysqli_real_escape_string( $this->db->dbh, $value ) . "'"; // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
    }
}
