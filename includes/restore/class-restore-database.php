<?php
/**
 * Restore database
 *
 * Loads a package's tables beside the site's own, under a prefix of their own,
 * and swaps the two sets with one RENAME TABLE, which MySQL does whole or not
 * at all. Until that moment nothing here touches a table the site uses.
 *
 * Every step can be cut off anywhere and run again: how far it got is kept in
 * a table of its own, written in the same transaction as the rows it covers.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Restore_Database {

    const BATCH_BYTES = 4194304; // SQL run between commits.
    const BATCH_ROWS  = 2000;    // Rows looked at between commits while addresses are changed.
    const WHOLE_ROWS  = 25;      // Rows held in memory at once.
    const LOCK_WAIT   = 20;      // Seconds the swap waits for other visitors' queries.

    private \wpdb $db;
    private string $live;
    private string $theirs;
    private string $new;
    private string $old;

    /**
     * @param string $theirs the package's table prefix
     * @param string $new    prefix the package's tables are loaded under
     * @param string $old    prefix the site's own tables get at the swap
     */
    public function __construct( string $theirs, string $new, string $old ) {
        global $wpdb;
        $this->live   = $wpdb->base_prefix;
        $this->theirs = $theirs;
        $this->new    = $new;
        $this->old    = $old;
        // A connection of its own: the settings a dump needs would change how the rest of this request writes.
        $this->db = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
        $this->db->suppress_errors();
        $this->run( 'SET NAMES utf8mb4' );
        $this->run( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00', foreign_key_checks = 0, unique_checks = 0, lock_wait_timeout = " . self::LOCK_WAIT );
    }

    /**
     * Runs one statement as it is. $wpdb->query() would check and strip the text of a package's rows.
     *
     * @return \mysqli_result|bool
     */
    private function run( string $sql ) {
        $result = mysqli_query( $this->db->dbh, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- see above
        if ( $result === false ) {
            throw new \RuntimeException( 'The database refused a step: ' . mysqli_error( $this->db->dbh ), mysqli_errno( $this->db->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
        }
        return $result;
    }

    /** @return array<int, array> */
    private function rows( string $sql ): array {
        return mysqli_fetch_all( $this->run( $sql ), MYSQLI_ASSOC ); // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
    }

    private function quote( string $value ): string {
        return "'" . mysqli_real_escape_string( $this->db->dbh, $value ) . "'"; // phpcs:ignore WordPress.DB.RestrictedFunctions -- same connection
    }

    /** @return string[] tables that start with $prefix */
    private function named( string $prefix ): array {
        return array_column( $this->rows( 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND LEFT( table_name, ' . strlen( $prefix ) . ' ) = ' . $this->quote( $prefix ) ), 'name' );
    }

    /** Whether this account may do what a restore needs. Leaves nothing behind. */
    public function may_restore(): bool {
        try {
            $this->run( "CREATE TABLE `{$this->new}try` ( id int PRIMARY KEY ) ENGINE=InnoDB" );
            $this->run( "RENAME TABLE `{$this->new}try` TO `{$this->new}try2`" );
            $this->run( "DROP TABLE `{$this->new}try2`" );
            return true;
        } catch ( \RuntimeException $e ) {
            return false;
        }
    }

    /* ── How far a step got ──────────────────────────────────────────────── */

    private function progress( string $step ): array {
        $this->run( "CREATE TABLE IF NOT EXISTS `{$this->new}progress` ( step varchar(20) PRIMARY KEY, data longtext ) ENGINE=InnoDB CHARACTER SET utf8mb4" );
        $row = $this->rows( "SELECT data FROM `{$this->new}progress` WHERE step = '$step'" );
        return $row ? (array) json_decode( $row[0]['data'], true ) : [];
    }

    private function save_progress( string $step, array $data ): void {
        $this->run( "REPLACE INTO `{$this->new}progress` VALUES ( '$step', " . $this->quote( (string) wp_json_encode( $data ) ) . ' )' );
    }

    /* ── Loading ─────────────────────────────────────────────────────────── */

    /**
     * Loads the SQL files until $deadline. Only CREATE TABLE and INSERT for the site's own tables are run, always
     * under the new prefix; anything else in a file is passed over.
     *
     * @param string[] $files
     * @return float how much is loaded, 0 to 1
     */
    public function load( array $files, float $deadline ): float {
        $at    = $this->progress( 'load' ) + [ 'file' => 0, 'pos' => 0 ];
        $sizes = array_map( 'filesize', $files );
        while ( $at['file'] < count( $files ) && microtime( true ) < $deadline ) {
            $in = fopen( $files[ $at['file'] ], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- read a line at a time
            fseek( $in, $at['pos'] );
            $this->run( 'START TRANSACTION' );
            $size = 0;
            while ( ( $sql = self::statement( $in ) ) !== '' ) {
                if ( strncmp( $sql, 'CREATE TABLE ', 13 ) === 0 ) {
                    // Creating a table commits what came before it, so its place is saved first.
                    $this->save_progress( 'load', $at );
                    $this->run( 'COMMIT' );
                    $this->create_table( $sql );
                    $this->run( 'START TRANSACTION' );
                } elseif ( strncmp( $sql, 'INSERT INTO ', 12 ) === 0 ) {
                    $this->insert_rows( $sql );
                }
                $size     += strlen( $sql );
                $at['pos'] = ftell( $in );
                if ( $size > self::BATCH_BYTES || microtime( true ) >= $deadline ) {
                    break;
                }
            }
            if ( $sql === '' ) {
                $at = [ 'file' => $at['file'] + 1, 'pos' => 0 ];
            }
            fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
            $this->save_progress( 'load', $at );
            $this->run( 'COMMIT' );
        }
        return $at['file'] >= count( $files ) ? 1.0 : ( array_sum( array_slice( $sizes, 0, $at['file'] ) ) + $at['pos'] ) / max( 1, array_sum( $sizes ) );
    }

    /**
     * The next statement of a dump, or '' at its end. mysqldump ends one with ; at the end of a line, and escapes line
     * breaks inside values, so no value can look like an end.
     *
     * @param resource $in
     */
    private static function statement( $in ): string {
        $lines = [];
        while ( ( $line = fgets( $in ) ) !== false ) {
            if ( ! $lines && ( trim( $line ) === '' || strncmp( $line, '--', 2 ) === 0 ) ) {
                continue;
            }
            $lines[] = $line;
            if ( substr( rtrim( $line ), -1 ) === ';' ) {
                break;
            }
        }
        return implode( '', $lines );
    }

    /** The name a package's table is loaded under, or '' for a table that isn't the site's. */
    private function loaded_as( string $sql, string $verb ): string {
        if ( ! preg_match( '/^' . $verb . ' `([A-Za-z0-9_$-]+)`/', $sql, $m ) || strpos( $m[1], $this->theirs ) !== 0 ) {
            return '';
        }
        $name = $this->new . substr( $m[1], strlen( $this->theirs ) );
        if ( strlen( $name ) > 64 ) {
            throw new \RuntimeException( "The table name {$m[1]} is too long to restore on this site." );
        }
        return $name;
    }

    private function create_table( string $sql ): void {
        $name = $this->loaded_as( $sql, 'CREATE TABLE' );
        if ( $name === '' ) {
            return;
        }
        $sql = "CREATE TABLE `$name`" . substr( $sql, strpos( $sql, '`', 14 ) + 1 );
        // Constraint names are unique in a database, and the site's own tables may have the same ones.
        $sql = preg_replace( '/CONSTRAINT `[^`]+` FOREIGN KEY/', 'FOREIGN KEY', $sql );
        $sql = str_replace( 'REFERENCES `' . $this->theirs, 'REFERENCES `' . $this->new, $sql );
        $this->run( "DROP TABLE IF EXISTS `$name`" );
        try {
            $this->run( $sql );
        } catch ( \RuntimeException $e ) {
            if ( $e->getCode() !== 1273 ) { // unknown collation
                throw $e;
            }
            $this->run( MMI_Site_Package::portable_schema( $sql ) );
        }
    }

    private function insert_rows( string $sql ): void {
        $name = $this->loaded_as( $sql, 'INSERT INTO' );
        if ( $name !== '' ) {
            $this->run( "INSERT INTO `$name`" . substr( $sql, strpos( $sql, '`', 13 ) + 1 ) );
        }
    }

    /* ── Addresses ───────────────────────────────────────────────────────── */

    /** The address the package's own settings give, e.g. option( 'home' ). */
    public function option( string $name ): string {
        $row = $this->rows( "SELECT option_value AS v FROM `{$this->new}options` WHERE option_name = " . $this->quote( $name ) );
        return $row ? (string) $row[0]['v'] : '';
    }

    /** How many passwords and API keys in the loaded settings this site can't read: they were encrypted with the old site's keys. */
    public function lost_secrets(): int {
        if ( ! $this->has( 'mmi' ) ) {
            return 0;
        }
        $lost = 0;
        foreach ( $this->rows( "SELECT field_value AS v FROM `{$this->new}mmi` WHERE field_value LIKE '%" . MMI_Credentials::PREFIX . "%'" ) as $row ) {
            preg_match_all( '#' . MMI_Credentials::PREFIX . '[A-Za-z0-9+/=]+#', $row['v'], $m );
            $lost += count( array_filter( $m[0], fn( $sealed ) => MMI_Credentials::reveal( $sealed ) === '' ) );
        }
        return $lost;
    }

    /**
     * Changes addresses in every text column of the loaded tables until $deadline.
     *
     * @return float how many tables are done, 0 to 1
     */
    public function change_addresses( MMI_Address_Replacer $replacer, float $deadline ): float {
        $tables = array_values( array_diff( $this->named( $this->new ), [ $this->new . 'progress' ] ) );
        sort( $tables );
        $at = $this->progress( 'addresses' ) + [ 'table' => 0, 'after' => null ];
        while ( $at['table'] < count( $tables ) && microtime( true ) < $deadline ) {
            $table = $tables[ $at['table'] ];
            [ $keys, $texts ] = $this->columns( $table );
            $this->run( 'START TRANSACTION' );
            $next = null;
            if ( $texts && $keys ) {
                $next = $this->change_rows( $table, $keys, $texts, $at['after'], $replacer );
            } elseif ( $texts ) {
                $this->change_values( $table, $texts, $replacer );
            }
            $at = $next === null ? [ 'table' => $at['table'] + 1, 'after' => null ] : [ 'table' => $at['table'], 'after' => $next ];
            $this->save_progress( 'addresses', $at );
            $this->run( 'COMMIT' );
        }
        return $tables ? $at['table'] / count( $tables ) : 1.0;
    }

    /** @return array{0: string[], 1: string[]} primary key columns, text columns */
    private function columns( string $table ): array {
        $keys = $texts = [];
        foreach ( $this->rows( "SHOW COLUMNS FROM `$table`" ) as $column ) {
            if ( $column['Key'] === 'PRI' ) {
                $keys[] = $column['Field'];
            }
            if ( preg_match( '/^(var)?char|text|^json/i', $column['Type'] ) && stripos( $column['Extra'], 'GENERATED' ) === false ) {
                $texts[] = $column['Field'];
            }
        }
        return [ $keys, $texts ];
    }

    /** SQL true for a row where one of $columns may hold an old address. */
    private function may_hold( array $columns, MMI_Address_Replacer $replacer ): string {
        $any = [];
        foreach ( $columns as $column ) {
            foreach ( $replacer->needles() as $needle ) {
                $any[] = 'LOCATE( ' . $this->quote( $needle ) . ", `$column` ) > 0";
            }
        }
        return '( ' . implode( ' OR ', $any ) . ' )';
    }

    /** One row's primary key, as SQL. */
    private function key_of( array $keys, array $row ): string {
        return '( ' . implode( ', ', array_map( fn( $k ) => $this->quote( (string) $row[ $k ] ), $keys ) ) . ' )';
    }

    /**
     * Changes the next BATCH_ROWS rows after $after.
     *
     * @return array|null the key to go on from, null when the table is done
     */
    private function change_rows( string $table, array $keys, array $texts, ?array $after, MMI_Address_Replacer $replacer ): ?array {
        $order = '`' . implode( '`, `', $keys ) . '`';
        $from  = $after ? "( $order ) > " . $this->key_of( $keys, $after ) : '1=1';
        $last  = $this->rows( "SELECT $order FROM `$table` WHERE $from ORDER BY $order LIMIT 1 OFFSET " . ( self::BATCH_ROWS - 1 ) )[0] ?? null;
        $to    = $last ? " AND ( $order ) <= " . $this->key_of( $keys, $last ) : '';
        $names = '`' . implode( '`, `', array_unique( array_merge( $keys, $texts ) ) ) . '`';
        // Which rows first, then a few whole rows at a time: page-builder rows can be a megabyte each.
        $found = $this->rows( "SELECT $order FROM `$table` WHERE $from$to AND " . $this->may_hold( $texts, $replacer ) );
        foreach ( array_chunk( $found, self::WHOLE_ROWS ) as $some ) {
            $these = implode( ', ', array_map( fn( $row ) => $this->key_of( $keys, $row ), $some ) );
            foreach ( $this->rows( "SELECT $names FROM `$table` WHERE ( $order ) IN ( $these )" ) as $row ) {
                $set = [];
                foreach ( $texts as $column ) {
                    $new = $row[ $column ] === null ? null : $replacer->replace( $row[ $column ] );
                    if ( $new !== $row[ $column ] ) {
                        $set[] = "`$column` = " . $this->quote( $new );
                    }
                }
                if ( $set ) {
                    $this->run( "UPDATE `$table` SET " . implode( ', ', $set ) . " WHERE ( $order ) = " . $this->key_of( $keys, $row ) );
                }
            }
        }
        return $last;
    }

    /** A table without a primary key: rows can't be told apart, but equal values change alike. */
    private function change_values( string $table, array $texts, MMI_Address_Replacer $replacer ): void {
        foreach ( $texts as $column ) {
            foreach ( $this->rows( "SELECT DISTINCT BINARY `$column` AS v FROM `$table` WHERE " . $this->may_hold( [ $column ], $replacer ) ) as $row ) {
                $new = $replacer->replace( $row['v'] );
                if ( $new !== $row['v'] ) {
                    $this->run( "UPDATE `$table` SET `$column` = " . $this->quote( $new ) . " WHERE BINARY `$column` = " . $this->quote( $row['v'] ) );
                }
            }
        }
    }

    /* ── Making the package's rows this site's ───────────────────────────── */

    /**
     * The last changes before the swap, in one transaction: this site's address, prefix and own license settings, this
     * plugin switched on, and the person restoring able to sign in as they do now.
     *
     * @param array $with url, home, plugin (its file, relative to the plugins folder), installed (plugin files that
     *                    exist), login (of the person restoring, or ''), pause (whether to stop this plugin's schedules)
     */
    public function make_ours( array $with ): void {
        $options = "`{$this->new}options`";
        $this->run( 'START TRANSACTION' );
        foreach ( [ 'siteurl' => $with['url'], 'home' => $with['home'], 'rewrite_rules' => '' ] as $name => $value ) {
            $this->run( "UPDATE $options SET option_value = " . $this->quote( $value ) . " WHERE option_name = '$name'" );
        }
        $this->run( "DELETE FROM $options WHERE LEFT( option_name, 11 ) = '_transient_' OR LEFT( option_name, 16 ) = '_site_transient_'" );
        if ( $this->theirs !== $this->live ) {
            $length = strlen( $this->theirs );
            $this->run( "UPDATE $options SET option_name = " . $this->quote( $this->live . 'user_roles' ) . ' WHERE option_name = ' . $this->quote( $this->theirs . 'user_roles' ) );
            $this->run( "UPDATE `{$this->new}usermeta` SET meta_key = CONCAT( " . $this->quote( $this->live ) . ', SUBSTRING( meta_key, ' . ( $length + 1 ) . " ) ) WHERE LEFT( meta_key, $length ) = " . $this->quote( $this->theirs ) );
        }
        $this->switch_on( $with['plugin'], array_flip( $with['installed'] ) );
        $this->keep_own_settings();
        if ( $with['login'] !== '' ) {
            $this->keep_login( $with['login'] );
        }
        if ( $with['pause'] && $this->has( 'mmi' ) ) {
            $often = implode( ', ', array_map( [ $this, 'quote' ], array_keys( wp_get_schedules() ) ) );
            $this->run( "UPDATE `{$this->new}mmi` SET field_value = 'disabled' WHERE LEFT( field_name, 13 ) = 'mmi_schedule_' AND field_value IN ( $often )" );
        }
        $this->run( 'COMMIT' );
    }

    private function has( string $table ): bool {
        return in_array( $this->new . $table, $this->named( $this->new . $table ), true );
    }

    /** Switches this plugin on, and off any whose files aren't there. The list is read as text: see MMI_Address_Replacer. */
    private function switch_on( string $plugin, array $installed ): void {
        preg_match_all( '/s:\d+:"([^"]+\.php)"/', $this->option( 'active_plugins' ), $m );
        $active = array_values( array_filter( $m[1], fn( $file ) => isset( $installed[ $file ] ) ) );
        if ( ! in_array( $plugin, $active, true ) ) {
            $active[] = $plugin;
        }
        sort( $active );
        $this->run( "UPDATE `{$this->new}options` SET option_value = " . $this->quote( serialize( $active ) ) . " WHERE option_name = 'active_plugins'" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- WordPress's own format for this option
    }

    /** This site's own licenses and sign-in keys stay: a package never has any, and new keys would sign everyone out. */
    private function keep_own_settings(): void {
        $patterns = array_merge( MMI_Site_Package::private_patterns( ABSPATH ), MMI_Site_Package::SIGN_IN_KEYS );
        foreach ( [ 'options' => [ 'option_name', 'option_name, option_value' ], 'mmi' => [ 'field_name', 'tab_name, field_name, field_value' ] ] as $table => [ $name, $columns ] ) {
            if ( ! $this->has( $table ) || ! in_array( $this->live . $table, $this->named( $this->live . $table ), true ) ) { // audit-ok: two tables, and at most one name each
                continue;
            }
            foreach ( array_column( $this->rows( "SELECT $name AS name FROM `{$this->live}$table`" ), 'name' ) as $setting ) {
                foreach ( $patterns as $pattern ) {
                    if ( fnmatch( $pattern, $setting ) ) {
                        $is = "$name = " . $this->quote( $setting );
                        $this->run( "DELETE FROM `{$this->new}$table` WHERE $is" );
                        $this->run( "INSERT INTO `{$this->new}$table` ( $columns ) SELECT $columns FROM `{$this->live}$table` WHERE $is" );
                        break;
                    }
                }
            }
        }
    }

    /** Gives $login the password and sign-in sessions it has here, as an administrator, adding the account when the package has none by that name. */
    private function keep_login( string $login ): void {
        $is   = 'user_login = ' . $this->quote( $login );
        $here = $this->rows( "SELECT * FROM `{$this->live}users` WHERE $is" )[0] ?? null;
        if ( ! $here ) {
            return;
        }
        $id = $this->rows( "SELECT ID FROM `{$this->new}users` WHERE $is" )[0]['ID'] ?? 0;
        if ( $id ) {
            $this->run( "UPDATE `{$this->new}users` SET user_pass = " . $this->quote( $here['user_pass'] ) . " WHERE ID = $id" );
        } else {
            $columns = [ 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_registered', 'display_name' ];
            $this->run( "INSERT INTO `{$this->new}users` ( " . implode( ', ', $columns ) . ' ) VALUES ( ' . implode( ', ', array_map( fn( $c ) => $this->quote( $here[ $c ] ), $columns ) ) . ' )' );
            $id = $this->rows( 'SELECT LAST_INSERT_ID() AS id' )[0]['id'];
        }
        $meta     = [ $this->live . 'capabilities' => 'a:1:{s:13:"administrator";b:1;}', $this->live . 'user_level' => '10' ];
        $sessions = $this->rows( "SELECT meta_value AS v FROM `{$this->live}usermeta` WHERE user_id = {$here['ID']} AND meta_key = 'session_tokens'" );
        if ( $sessions ) {
            $meta['session_tokens'] = $sessions[0]['v'];
        }
        foreach ( $meta as $key => $value ) {
            $this->run( "DELETE FROM `{$this->new}usermeta` WHERE user_id = $id AND meta_key = " . $this->quote( $key ) );
            $this->run( "INSERT INTO `{$this->new}usermeta` ( user_id, meta_key, meta_value ) VALUES ( $id, " . $this->quote( $key ) . ', ' . $this->quote( $value ) . ' )' );
        }
    }

    /* ── The swap ────────────────────────────────────────────────────────── */

    /** Puts the package's tables in the site's place and keeps the site's own under the old prefix. Safe to repeat. */
    public function swap(): void {
        if ( ! $this->has( 'options' ) ) {
            return; // already done
        }
        $this->run( "DROP TABLE IF EXISTS `{$this->new}progress`" );
        $this->exchange( $this->old, $this->new );
    }

    /** The reverse: the site's own tables come back, and the package's go where they were loaded. Safe to repeat. */
    public function swap_back(): void {
        if ( $this->holds_site() ) {
            $this->exchange( $this->new, $this->old );
        }
    }

    /** Whether the site's own tables are set aside, so the package's are in use. */
    public function holds_site(): bool {
        return in_array( $this->old . 'options', $this->named( $this->old . 'options' ), true );
    }

    /** One statement: the site's tables go to $away, those under $in take their place. */
    private function exchange( string $away, string $in ): void {
        $moves = [];
        foreach ( MMI_Site_Tables::of( $this->own_view() )['tables'] as $table ) {
            $moves[] = [ $table, $away . substr( $table, strlen( $this->live ) ) ];
        }
        foreach ( $this->named( $in ) as $table ) {
            $moves[] = [ $table, $this->live . substr( $table, strlen( $in ) ) ];
        }
        foreach ( $moves as [ , $to ] ) {
            if ( strlen( $to ) > 64 ) {
                throw new \RuntimeException( "The table name $to would be too long." );
            }
        }
        $this->run( 'RENAME TABLE ' . implode( ', ', array_map( fn( $move ) => "`{$move[0]}` TO `{$move[1]}`", $moves ) ) );
    }

    /** This connection, knowing the site's prefix. */
    private function own_view(): \wpdb {
        $this->db->base_prefix = $this->live;
        return $this->db;
    }

    /**
     * Drops the package's loaded tables, until $deadline, and only when asked the site's own that were set aside.
     *
     * @return bool true when nothing is left to drop
     */
    public function drop( float $deadline, bool $set_aside = false ): bool {
        foreach ( $set_aside ? [ $this->new, $this->old ] : [ $this->new ] as $prefix ) {
            foreach ( $this->named( $prefix ) as $table ) {
                if ( microtime( true ) >= $deadline ) {
                    return false;
                }
                $this->run( "DROP TABLE IF EXISTS `$table`" );
            }
        }
        return true;
    }
}
