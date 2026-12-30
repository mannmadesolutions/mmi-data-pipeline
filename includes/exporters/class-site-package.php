<?php
/**
 * Site package
 *
 * Builds the ZIP a site leaves with: its database, its wp-content, a content
 * export (WXR), checksums, a manifest and the steps to put it on another host.
 * MMI_Site_Export runs it for a job; it knows nothing about jobs or links.
 *
 * The site may be another install on this server, so everything about it is
 * read through WP-CLI. The site itself is only read: license keys and other
 * rows that must not leave with a copy are left out while its tables are
 * dumped, never changed in its database.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Package {

    const FORMAT         = 1;
    const TIME_LIMIT     = 3600; // Seconds a build may take, and the longest any one command in it may.
    const PROGRESS_EVERY = 500;  // Files packed between progress reports.
    const LIST_MAX       = 10;   // Names shown in a note before "and N more".

    /** Top-level wp-content folders a site rebuilds by itself, logs, and other backups. */
    const SKIP_DIRS = [ 'cache', 'upgrade', 'upgrade-temp-backup', 'backups', 'backup', 'updraft', 'ai1wm-backups', 'aiowps_backups', 'backups-dup-lite', 'backups-dup-pro', 'wpvividbackups', 'wflogs', 'mmi-logs' ];

    /** Cache files made for this server. On a host without the same cache service they can stop the site loading. */
    const SKIP_FILES = [ 'object-cache.php', 'advanced-cache.php', 'runcache-config.php' ];

    /** Folders of the suite's private directory that hold logs, other packages and exports, not the site's own data. */
    const SKIP_PRIVATE = [ 'content-exports', 'content-imports', 'site-exports', 'data-pipeline-exports', 'logs', 'mmpt-logs', 'heavy-jobs', 'check-runner' ];

    /** License settings that belong to whoever bought the license, by name; * at either end matches anything. */
    const PRIVATE_OPTIONS = [ 'bricks_license_key', 'bricks_license_status_key_hash', 'mmi_license_*', '*_license_status' ];

    /** Settings that mean nothing in a copy: caches, locks, and this plugin's own export jobs. */
    const STALE_OPTIONS = [ '_transient_*', '_site_transient_*', '*.lock', 'mmi_pipeline_site_export*' ];

    /** Sign-in keys WordPress keeps in the database when wp-config.php has none. They stay with the site they belong to; a copy makes new ones. */
    const SIGN_IN_KEYS = [ 'secret_key', 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt' ];

    /** Tables copied without their rows (name after the prefix): sessions, logs and queues' leftovers. */
    const EMPTY_TABLES = [ 'woocommerce_sessions', 'woocommerce_log', 'actionscheduler_logs', 'actionscheduler_claims', 'wc_rate_limits' ];

    /** Setting names that look like a key someone should check before the copy is handed over. */
    const KEY_NAMES = '/licen[sc]e.*(key|data|code)|purchase_code|api_?key$/i';

    private string $site;
    private string $label;
    private string $bin;
    private string $work;
    private int $deadline;
    /** @var callable(string): void */
    private $progress;
    /** What site-info.php found. */
    private array $info = [];
    /** Shown to the site's owner in README.txt, and on the job. */
    private array $notes = [];
    private int $files = 0;

    /**
     * @param string                 $site     folder WordPress is in
     * @param string                 $work     empty folder for this build's temporary files; the caller deletes it
     * @param callable(string): void $progress told each step
     */
    public function __construct( string $site, string $label, string $wp_bin, string $work, callable $progress ) {
        $this->site     = trailingslashit( $site );
        $this->label    = $label;
        $this->bin      = $wp_bin;
        $this->work     = trailingslashit( $work );
        $this->progress = $progress;
        $this->deadline = time() + self::TIME_LIMIT;
    }

    /**
     * Writes the package to $zip. Throws RuntimeException when it can't be whole.
     *
     * @return array{size: int, files: int, notes: string[], keys: string[]} keys: settings to check before handing the copy over
     */
    public function build( string $zip ): array {
        ( $this->progress )( 'Reading the site' );
        $this->info = $this->read_site();

        ( $this->progress )( 'Exporting the database' );
        $rows = $this->dump_database( $this->work . 'database.sql' );

        ( $this->progress )( 'Exporting the content (WXR)' );
        $this->export_content();

        $writer = new MMI_Zip_Writer( $zip );
        try {
            $sums = $this->pack_files( $writer, dirname( $zip ) );
            $this->note_root_files();
            $sums['manifest.json'] = $writer->add_string( 'manifest.json', $this->manifest( $rows ) );
            $sums['README.txt']    = $writer->add_string( 'README.txt', $this->readme() );
            $list                  = '';
            foreach ( $sums as $name => $sum ) {
                $list .= $sum . '  ' . $name . "\n";
            }
            $writer->add_string( 'SHA256SUMS.txt', $list );
            $size = $writer->close();
        } catch ( \Throwable $e ) {
            @unlink( $zip . '.part' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- half a package; already gone is fine
            throw $e;
        }
        return [ 'size' => $size, 'files' => $this->files, 'notes' => $this->notes, 'keys' => $this->info['keys'] ];
    }

    /* ── Reading the site ────────────────────────────────────────────────── */

    /**
     * Runs a WP-CLI command in the site. The content export loads its plugins, so their post types are known; nothing else needs them.
     *
     * @return array{0: int, 1: string, 2: string} exit code, output, errors
     */
    private function wp( string $command, bool $with_plugins = false ): array {
        $left  = max( 1, $this->deadline - time() );
        $limit = is_executable( '/usr/bin/timeout' ) ? '/usr/bin/timeout ' . $left . ' ' : '';
        $error = $this->work . 'errors.txt';
        $out   = [];
        $code  = 0;
        exec( $limit . escapeshellarg( $this->bin ) . ' --path=' . escapeshellarg( $this->site ) . ' --skip-themes' . ( $with_plugins ? ' ' : ' --skip-plugins ' ) . $command . ' 2>' . escapeshellarg( $error ), $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- every argument is escaped here or by the caller
        return [ $code, implode( "\n", $out ), trim( (string) file_get_contents( $error ) ) ]; // phpcs:ignore WordPress.WP.AlternativeFunctions -- a small local file
    }

    /** What site-info.php says about the site. Refuses a network, whose tables and uploads hold every site on it. */
    private function read_site(): array {
        $ask           = wp_json_encode( [ 'private' => $this->private_options(), 'keys' => self::KEY_NAMES ] );
        [ , $out, $error ] = $this->wp( 'eval-file ' . escapeshellarg( __DIR__ . '/site-info.php' ) . ' ' . escapeshellarg( $ask ) );
        $info          = preg_match( '/^MMI_SITE_INFO(.+)$/m', $out, $m ) ? json_decode( $m[1], true ) : null;
        if ( ! is_array( $info ) ) {
            throw new \RuntimeException( 'The site could not be read: ' . substr( $error !== '' ? $error : 'WordPress did not start.', 0, 300 ) );
        }
        if ( $info['multisite'] ) {
            throw new \RuntimeException( 'This is a network of sites (multisite). A package would hold every site on it, so it was not made. Move the site to its own WordPress first.' );
        }
        if ( $info['others'] > 0 ) {
            $this->notes[] = sprintf( 'The database also holds %d tables that don\'t start with "%s" or belong to another WordPress. They are not in this package.', $info['others'], $info['prefix'] );
        }
        if ( $info['views'] || $info['triggers'] ) {
            $this->notes[] = 'Database views and triggers are not in this package: ' . ( $info['views'] ? self::list_of( $info['views'] ) : $info['triggers'] . ' triggers' ) . '. A plugin that made them can make them again when it is switched off and on.';
        }
        return $info;
    }

    /**
     * License settings left out of the package, as name patterns.
     *
     * @return string[]
     */
    private function private_options(): array {
        return self::private_patterns( $this->site );
    }

    /**
     * @param string $site folder of the site being copied or restored
     * @return string[]
     */
    public static function private_patterns( string $site ): array {
        return array_values( array_filter( (array) apply_filters( 'mmi_data_pipeline_site_export_private_options', self::PRIVATE_OPTIONS, $site ), 'is_string' ) );
    }

    /* ── Database ────────────────────────────────────────────────────────── */

    /** SQL that keeps the rows whose $column matches none of $patterns. */
    private static function without( string $column, array $patterns ): string {
        $quote = fn( string $text ): string => "'" . strtr( $text, [ '\\' => '\\\\', "'" => "''" ] ) . "'";
        $sql   = [];
        foreach ( $patterns as $pattern ) {
            $text = trim( $pattern, '*' );
            $side = $pattern[0] === '*' ? 'RIGHT' : ( substr( $pattern, -1 ) === '*' ? 'LEFT' : '' );
            $sql[] = ( $side ? "$side($column, " . strlen( $text ) . ')' : $column ) . ' <> ' . $quote( $text );
        }
        return implode( ' AND ', $sql );
    }

    /**
     * Dumps the site's own tables into one SQL file, less the rows that stay behind.
     *
     * @return array<string, int> rows per table, counted just after the dump
     */
    private function dump_database( string $file ): array {
        $prefix  = $this->info['prefix'];
        $options = array_merge( $this->private_options(), self::STALE_OPTIONS, self::SIGN_IN_KEYS );
        $where   = array_fill_keys( array_map( fn( $name ) => $prefix . $name, self::EMPTY_TABLES ), '1=0' );
        $where  += [
            $prefix . 'options'  => self::without( 'option_name', $options ),
            $prefix . 'mmi'      => self::without( 'field_name', $options ),
            $prefix . 'usermeta' => "meta_key <> 'session_tokens'",
        ];
        $where   = array_intersect_key( $where, array_flip( $this->info['tables'] ) );

        // One dump per condition: mysqldump applies --where to every table it is given.
        $groups = [ '' => array_diff( $this->info['tables'], array_keys( $where ) ) ];
        foreach ( $where as $table => $condition ) {
            $groups[ $condition ][] = $table;
        }
        $out = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a dump too large for WP_Filesystem
        fwrite( $out, "-- Import this file into an empty database, or over a new WordPress install's.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        foreach ( $groups as $condition => $tables ) {
            $part = $this->work . 'part.sql';
            [ $code, , $error ] = $this->wp(
                'db export ' . escapeshellarg( $part ) . ' --tables=' . escapeshellarg( implode( ',', $tables ) )
                // One consistent copy without locking a busy store's tables, readable by MySQL and MariaDB alike.
                . ' --single-transaction --skip-lock-tables --skip-comments --skip-triggers --hex-blob --default-character-set=utf8mb4'
                . ( $condition === '' ? '' : ' --where=' . escapeshellarg( $condition ) )
            );
            if ( $code !== 0 || ! is_file( $part ) ) {
                throw new \RuntimeException( 'Database export failed: ' . substr( $error, 0, 300 ) );
            }
            self::append_portable( $part, $out );
            unlink( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- this build's own temporary file
        }
        if ( ! fclose( $out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
            throw new \RuntimeException( 'Could not write the database export (is the disk full?).' );
        }
        return $this->count_rows( $where );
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
                $line   = self::portable_schema( $line );
                $schema = substr( rtrim( $line ), -1 ) !== ';';
            }
            if ( fwrite( $out, $line ) !== strlen( $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams the dump
                throw new \RuntimeException( 'Could not write the database export (is the disk full?).' );
            }
        }
        fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- opened above
    }

    /** A table's definition with the nearest collations every supported MySQL and MariaDB has. */
    public static function portable_schema( string $sql ): string {
        return (string) preg_replace_callback( '/\butf8(mb[34])?_(?:uca1400|0900)_\w+/', static function ( array $m ): string {
            $charset = ( $m[1] ?? '' ) === 'mb4' ? 'utf8mb4' : 'utf8';
            return $charset . ( preg_match( '/_(as_cs|bin)$/', $m[0] ) ? '_bin' : '_unicode_520_ci' );
        }, $sql );
    }

    /**
     * @param array<string, string> $where table => condition its dump had
     * @return array<string, int>
     */
    private function count_rows( array $where ): array {
        $sql = [];
        foreach ( $this->info['tables'] as $table ) {
            $sql[] = "SELECT '$table', COUNT(*) FROM `$table`" . ( isset( $where[ $table ] ) ? ' WHERE ' . $where[ $table ] : '' );
        }
        [ , $out ] = $this->wp( 'db query ' . escapeshellarg( implode( ' UNION ALL ', $sql ) ) . ' --skip-column-names' );
        preg_match_all( '/^(\S+)\t(\d+)$/m', $out, $m );
        return array_map( 'intval', array_combine( $m[1], $m[2] ) );
    }

    /* ── Files ───────────────────────────────────────────────────────────── */

    /** WordPress's own export, a second way in. Never split: the parts would share this one name. */
    private function export_content(): void {
        [ $code ] = $this->wp( 'export --dir=' . escapeshellarg( $this->work ) . ' --filename_format=content.xml --max_file_size=-1', true );
        if ( $code !== 0 || ! is_file( $this->work . 'content.xml' ) ) {
            $this->notes[] = 'The WordPress content export (content.xml) could not be made. Everything is still in database.sql.';
        }
    }

    /**
     * Packs the database, the content export and wp-content, reading each file once.
     *
     * @param string $own folder the packages are kept in, never packed
     * @return array<string, string> name in the package => SHA-256
     */
    private function pack_files( MMI_Zip_Writer $writer, string $own ): array {
        $sums = [];
        foreach ( [ 'database.sql', 'content.xml' ] as $name ) {
            if ( is_file( $this->work . $name ) ) {
                $sums[ $name ] = $writer->add_file( $this->work . $name, $name )['sha256'];
            }
        }

        $content = untrailingslashit( $this->info['content_dir'] );
        $links   = [];
        $missed  = [];
        foreach ( self::files_in( $content, (string) realpath( $own ), $links, $missed ) as $file ) {
            $inner = substr( $file->getPathname(), strlen( $content ) + 1 );
            $added = $writer->add_file( $file->getPathname(), 'wp-content/' . $inner );
            if ( ! $added ) {
                $missed[] = $inner;
                continue;
            }
            $sums[ 'wp-content/' . $inner ] = $added['sha256'];
            if ( ! $added['whole'] ) {
                $this->notes[] = "$inner changed while it was being copied. Check it on the new site.";
            }
            if ( ++$this->files % self::PROGRESS_EVERY === 0 ) {
                if ( time() > $this->deadline ) {
                    throw new \RuntimeException( sprintf( 'The export was stopped after %d minutes, at %s files.', self::TIME_LIMIT / 60, number_format( $this->files ) ) );
                }
                ( $this->progress )( sprintf( 'Packing files (%s so far)', number_format( $this->files ) ) );
            }
        }
        if ( $links ) {
            $this->notes[] = sprintf( 'Links to other places on the server are not in this package, and neither is what they point to: %s. Copy those by hand if the site needs them.', self::list_of( $links ) );
        }
        if ( $missed ) {
            $this->notes[] = sprintf( 'These could not be read, so they are not in this package: %s.', self::list_of( $missed ) );
        }
        return $sums;
    }

    /**
     * Every file of wp-content that belongs in the package. Fills $links and $missed (folders it may not open) as it goes.
     *
     * @return iterable<\SplFileInfo>
     */
    private static function files_in( string $content, string $own, array &$links, array &$missed ): iterable {
        $keep = function ( \SplFileInfo $file ) use ( $content, $own, &$links, &$missed ): bool {
            $name  = $file->getFilename();
            $inner = substr( $file->getPathname(), strlen( $content ) + 1 );
            $top   = $inner === $name;
            if ( $file->isLink() ) {
                if ( ! $top || ! in_array( $name, self::SKIP_FILES, true ) ) {
                    $links[] = $inner;
                }
                return false;
            }
            if ( ! $file->isDir() ) {
                return ! ( $top && in_array( $name, self::SKIP_FILES, true ) ) && ! preg_match( '/\.(log|tmp)$/i', $name );
            }
            if ( in_array( $name, [ 'node_modules', '.git' ], true ) || ( $top && ( in_array( strtolower( $name ), self::SKIP_DIRS, true ) || strpos( $name, 'mmi-restore-' ) === 0 ) ) || $file->getRealPath() === $own ) {
                return false;
            }
            if ( preg_match( '#^uploads/mmi-private-[^/]+/([^/]+)$#', $inner, $m ) && in_array( $m[1], self::SKIP_PRIVATE, true ) ) {
                return false;
            }
            if ( ! $file->isReadable() || ! $file->isExecutable() ) {
                $missed[] = $inner . '/';
                return false;
            }
            return true;
        };
        return new \RecursiveIteratorIterator( new \RecursiveCallbackFilterIterator( new \RecursiveDirectoryIterator( $content, \FilesystemIterator::SKIP_DOTS ), $keep ) );
    }

    /** Notes files beside WordPress's own (a search engine's proof file, a hand-made robots.txt), which stay behind. */
    private function note_root_files(): void {
        $extra = [];
        foreach ( new \DirectoryIterator( $this->info['path'] ) as $file ) {
            if ( $file->isFile() && ! preg_match( '/^(\.|wp-|index\.php$|license\.txt$|readme\.html$|xmlrpc\.php$)/', $file->getFilename() ) ) {
                $extra[] = $file->getFilename();
            }
        }
        if ( $extra ) {
            sort( $extra );
            $this->notes[] = sprintf( 'Files in the site\'s main folder that aren\'t part of WordPress are not in this package: %s.', self::list_of( $extra ) );
        }
    }

    /** "a, b, c and 4 more". */
    public static function list_of( array $names ): string {
        $more = count( $names ) - self::LIST_MAX;
        return implode( ', ', array_slice( $names, 0, self::LIST_MAX ) ) . ( $more > 0 ? " and $more more" : '' );
    }

    /* ── What the package says about itself ──────────────────────────────── */

    /** manifest.json: what a restore has to know before it touches anything. */
    private function manifest( array $rows ): string {
        $info = $this->info;
        return (string) wp_json_encode( [
            'format'   => self::FORMAT,
            'made_by'  => 'MMI Data Pipeline ' . MMI_PIPELINE_VERSION,
            'made'     => gmdate( 'c' ),
            'site'     => [ 'name' => $this->label, 'url' => $info['url'], 'home' => $info['home'], 'path' => $info['path'], 'content_dir' => $info['content_dir'] ],
            'versions' => [ 'wordpress' => $info['wordpress'], 'php' => $info['php'], 'database' => $info['database'] ],
            'database' => [ 'files' => [ 'database.sql' ], 'prefix' => $info['prefix'], 'charset' => $info['charset'], 'rows' => $rows ],
            'plugins'  => $info['plugins'],
            'theme'    => $info['theme'],
            'files'    => $this->files,
            'left_out' => [ 'settings' => $info['private'], 'notes' => $this->notes ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /** README.txt: what is inside, and the steps to put the site on another host, with and without WP-CLI. */
    private function readme(): string {
        $info   = $this->info;
        $php    = implode( '.', array_slice( explode( '.', $info['php'] ), 0, 2 ) );
        $url    = untrailingslashit( $info['url'] );
        $path   = untrailingslashit( $info['path'] );
        $admins = $info['admins'] ? self::list_of( $info['admins'] ) : 'none found';
        $plain  = 'http://' . preg_replace( '#^https?://#', '', $url );
        $lines  = [
            'Website copy: ' . $this->label,
            'Made: ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
            'Site address: ' . $url,
            "WordPress {$info['wordpress']}, PHP $php, database {$info['database']}",
            '',
            'KEEP THIS FILE PRIVATE. It holds everything on the site, including its users, any customers and',
            'orders, and the passwords it uses for services such as email and payments.',
            '',
            'WHAT IS INSIDE',
            '  database.sql     Pages, posts, settings, users, orders and everything else the site stores.',
            '  wp-content/      The theme, the plugins and the uploaded files (' . number_format( $this->files ) . ' files).',
            '  content.xml      Pages and posts in WordPress\'s own export format, as a second way in (Tools > Import).',
            '  manifest.json    Versions, plugins and table sizes, for software that restores this copy.',
            '  SHA256SUMS.txt   A checksum for every file. To check them all: sha256sum -c SHA256SUMS.txt',
            '',
            'Left out on purpose: wp-config.php (the old server\'s passwords), caches, logs, sign-in sessions',
            'and other backups.',
            '',
            'PUTTING THE SITE ON A NEW HOST, THE SHORT WAY',
            '  Install WordPress on the new host, then the plugin MMI Data Pipeline ' . MMI_PIPELINE_VERSION . ' or newer (mannmade.us/plugins). Open', // site-rules-ok: the publisher's download page
            '  MannMade > Data Pipeline, go to Restore a site and upload this ZIP. It needs no license for this, changes', // site-rules-ok: the menu's name
            '  the addresses, and can undo it for 7 days. Remove the plugin afterwards if you like.',
            '',
            'PUTTING THE SITE ON A NEW HOST BY HAND',
            '  Whoever runs the new hosting can do this. Nothing here changes the old site.',
            '',
            "  1. Install WordPress {$info['wordpress']} or newer on the new host, with PHP $php or the closest it has. Most hosts have a button for it.",
            '  2. Unpack this ZIP. On the new host, delete the wp-content folder and upload this one in its place.',
            '  3. In the new host\'s database tool (usually phpMyAdmin), open the new site\'s database, delete the',
            '     tables in it, and import database.sql.',
            "  4. In the new site's wp-config.php, make this line read exactly:",
            "         \$table_prefix = '{$info['prefix']}';",
            '     Leave the rest of that file as the new host made it.',
            '  5. If the address stays the same, go on to step 6. If it changes, use either way:',
            '     With WP-CLI (change the new address and folder to yours):',
            "         wp search-replace '$url' 'https://new-address' --all-tables-with-prefix",
            // Links typed before the site had https.
            ...( $plain === $url ? [] : [ "         wp search-replace '$plain' 'https://new-address' --all-tables-with-prefix" ] ),
            "         wp search-replace '$path' '/new/folder' --all-tables-with-prefix",
            '     Without it: add these two lines to wp-config.php, above "That\'s all, stop editing":',
            "         define( 'WP_HOME', 'https://new-address' );",
            "         define( 'WP_SITEURL', 'https://new-address' );",
            '     Sign in, install the free plugin Better Search Replace, choose every table, and replace',
            "         $url",
            '     with the new address (untick "Run as dry run"). Then take the two lines out again.',
            '  6. Sign in at /wp-login.php with an administrator account from the old site: ' . $admins . '.',
            '     No password? "Lost your password?" sends a link to that account\'s email address. If that isn\'t your',
            "     address, first put yours in its user_email in the table {$info['prefix']}users (phpMyAdmin), or make an",
            '     account of your own: wp user create NAME EMAIL --role=administrator',
            '  7. Open Settings > Permalinks and press Save Changes. Until then, inner pages may say "not found".',
            '  8. Look through the site and send yourself a message from each form. Then point your domain at the',
            '     new host, and switch the old site off so the two don\'t both answer customers.',
        ];
        return implode( "\n", array_merge( $lines, $this->license_lines(), $this->note_lines() ) ) . "\n";
    }

    /** README.txt's section on licenses that stayed behind. */
    private function license_lines(): array {
        $lines = [];
        if ( $this->info['theme']['parent'] === 'bricks' ) {
            array_push(
                $lines,
                '  Bricks (the theme) is in this package without a license key. Every page displays without one. To',
                '  edit pages in the Bricks editor and to get its updates, buy a license at bricksbuilder.io and',
                '  enter it under Bricks > License.'
            );
        }
        if ( $this->info['private'] ) {
            $lines[] = '  License settings taken out of the database: ' . implode( ', ', $this->info['private'] ) . '.';
        }
        $lines[] = '  Any other paid plugin or theme needs a license of its own on the new host to be updated.';
        return array_merge( [ '', 'LICENSES' ], $lines );
    }

    /** README.txt's list of what couldn't be copied. */
    private function note_lines(): array {
        return $this->notes ? array_merge( [ '', 'NOTES' ], array_map( fn( $note ) => '  - ' . $note, $this->notes ) ) : [];
    }
}
