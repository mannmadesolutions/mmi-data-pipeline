<?php
/**
 * Site Restore
 *
 * Puts a package from Site export in this site's place. Everything is made
 * ready beside the running site: files in a folder of their own in wp-content,
 * tables under a prefix of their own. Only the last step swaps the two, so a
 * restore that stops anywhere before it has changed nothing. The site's own
 * tables and folders are kept KEEP_DAYS days for Undo.
 *
 * run() does as much as fits in the time it gets and is called again until the
 * job is done: by the admin page (MMI_Site_Restore_Admin), one short request
 * after another, or by `wp mmi pipeline-site-restore`. The job's record is a
 * file, not a setting: the swap replaces the settings.
 *
 * Runs without a license: someone handed a package must be able to open it.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Restore extends MMI_Step_Job {

    const FOLDER       = 'mmi-restore-'; // In wp-content, so the swap is a rename; the random rest keeps it private.
    const KEEP_DAYS    = 7;
    const ABANDONED    = 2;              // Days until a restore nobody finished is cleared away.
    const CLEANUP_HOOK = 'mmi_pipeline_site_restore_cleanup';
    const STEPS        = [ 'unpack' => 'Unpacking and checking every file', 'load' => 'Loading the database', 'addresses' => 'Changing addresses to this site\'s', 'prepare' => 'Getting everything ready', 'swap' => 'Switching over' ];

    /** Plugins that charge cards or write to people, by a word in their name: worth a look on a copy. */
    const OUTGOING = '/pay|stripe|square|braintree|gateway|subscription|mail|smtp|newsletter|sms|crm|klaviyo|woocommerce/i';

    public static function init(): void {
        add_action( self::CLEANUP_HOOK, [ self::class, 'cleanup' ] );
        add_action( 'admin_init', [ self::class, 'settle' ] );
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'mmi pipeline-site-restore', \Closure::fromCallable( [ self::class, 'cli' ] ) ); // a closure: WP-CLI makes an object of a class
        }
    }

    /* ── The job ─────────────────────────────────────────────────────────── */

    /** The site's restore, whatever state it is in, or null. There is one at a time. */
    public static function current(): ?self {
        $job = self::find( WP_CONTENT_DIR . '/' . self::FOLDER . '*' );
        if ( $job && ! isset( $job->job['zips'] ) ) { // begun before 3.19.0, when a package was one ZIP
            $job->set( [ 'zips' => $job->job['status'] === 'receiving' ? [] : [ 1 => $job->job['file'] ], 'zip' => 1, 'package' => '', 'of' => 0, 'marks' => [], 'password' => '' ] );
        }
        return $job;
    }

    /** Starts a new job, waiting for its package. Throws when another one is still here. */
    public static function begin( string $from ): self {
        if ( self::current() ) {
            throw new \RuntimeException( 'Another restore is still here. Clear it first.' );
        }
        $dir = WP_CONTENT_DIR . '/' . self::FOLDER . bin2hex( random_bytes( 16 ) ) . '/';
        if ( ! wp_mkdir_p( $dir ) ) {
            throw new \RuntimeException( 'The wp-content folder isn\'t writable, so nothing can be restored here.' );
        }
        if ( function_exists( 'mmi_shared_lib_guard_dir' ) ) {
            mmi_shared_lib_guard_dir( $dir );
        }
        $tag = strtolower( wp_generate_password( 4, false, false ) );
        $job = new self( $dir, [] );
        $job->set( [ 'status' => 'receiving', 'from' => $from, 'file' => $dir . 'package.zip', 'zips' => [], 'package' => '', 'of' => 0, 'marks' => [], 'password' => '', 'new' => "n{$tag}_", 'old' => "o{$tag}_", 'step' => '', 'share' => 0, 'error' => '', 'notes' => [], 'created' => time() ] );
        self::audit( 'site_restore.begin', [ 'details' => [ 'from' => $from ] ] );
        return $job;
    }

    private function database(): MMI_Restore_Database {
        return new MMI_Restore_Database( (string) ( $this->job['prefix'] ?? '' ), $this->job['new'], $this->job['old'] );
    }

    /* ── The package's ZIPs ──────────────────────────────────────────────── */

    /**
     * Puts the ZIP that just arrived with the others of its package.
     *
     * @param string $mark what the page knows the file by, so it isn't sent twice
     * @return bool true when the whole package is here
     */
    public function take_in( string $mark = '' ): bool {
        $file = $this->job['file'];
        try {
            $part = ( new MMI_Package_Reader( $file ) )->part();
            if ( $this->job['zips'] && $part['id'] !== $this->job['package'] ) {
                throw new \RuntimeException( 'This ZIP is not from the same package as the others. Choose the files of one package.' );
            }
        } catch ( \RuntimeException $e ) {
            if ( ! $this->job['zips'] ) {
                $this->set( [ 'zips' => [ 1 => $file ] ] ); // check() says what is wrong with it
                return true;
            }
            wp_delete_file( $file );
            $this->set( [ 'total' => 0 ] );
            throw $e;
        }
        $to = $this->dir . "zip-{$part['number']}.zip";
        self::move( $file, $to );
        $this->set( [
            'zips'    => [ $part['number'] => $to ] + $this->job['zips'],
            'package' => $part['id'],
            'of'      => max( $this->job['of'], $part['of'] ),
            'marks'   => array_merge( $this->job['marks'], [ $mark ] ),
            'total'   => 0,
        ] );
        return $this->missing() === '';
    }

    /** Which ZIPs of the package haven't arrived, in words. */
    public function missing(): string {
        return MMI_Restore_Package::missing( array_keys( $this->job['zips'] ), $this->job['of'] );
    }

    /** Uses ZIPs that are on this server. They stay where they are. */
    public function use_files( array $files ): void {
        try {
            $this->set( [ 'zips' => MMI_Restore_Package::in_order( $files ) ] );
        } catch ( \RuntimeException $e ) {
            $this->refuse( $e->getMessage() );
            return;
        }
        $this->check();
    }

    private function refuse( string $why ): void {
        $this->set( [ 'status' => 'refused', 'checks' => [ [ 'stop', $why ] ] ] );
        self::audit( 'site_restore.refuse', [ 'outcome' => 'denied', 'details' => [ 'why' => $why ] ] );
    }

    /** Opens a locked package that has arrived, or throws when $password isn't the one. */
    public function unlock( string $password ): void {
        if ( $this->job['status'] !== 'locked' ) {
            throw new \RuntimeException( 'This package has been opened.' );
        }
        if ( $password === '' || ! ( new MMI_Package_Reader( $this->job['zips'][1], $password ) )->opens() ) {
            throw new \RuntimeException( 'That password doesn\'t open this package.' );
        }
        $this->set( [ 'password' => MMI_Credentials::seal( $password ) ] ); // until everything is unpacked
        $this->check();
    }

    private function password(): string {
        return (string) MMI_Credentials::reveal( $this->job['password'] );
    }

    /* ── Checks ──────────────────────────────────────────────────────────── */

    /** Reads the package that arrived and checks this site can take it. Leaves the job 'checked', 'locked' until its password is given, or 'refused' with why. */
    public function check(): void {
        if ( ! in_array( $this->job['status'], [ 'receiving', 'failed', 'locked' ], true ) ) {
            throw new \RuntimeException( 'This package has been checked.' );
        }
        try {
            if ( $this->job['password'] === '' && ( new MMI_Package_Reader( $this->job['zips'][1] ) )->is_locked() ) {
                if ( ! defined( 'ZipArchive::EM_AES_256' ) || ( method_exists( 'ZipArchive', 'isEncryptionMethodSupported' ) && ! \ZipArchive::isEncryptionMethodSupported( \ZipArchive::EM_AES_256, false ) ) ) {
                    throw new \RuntimeException( 'This package is locked with a password, and PHP on this host can\'t open such ZIPs. Ask for one without a password.' );
                }
                $this->set( [ 'status' => 'locked' ] );
                return;
            }
            $found = MMI_Restore_Package::inspect( $this->job['zips'], $this->password() );
        } catch ( \RuntimeException $e ) {
            $this->refuse( $e->getMessage() );
            return;
        }
        $manifest = $found['manifest'];
        $this->set( [
            'prefix'   => (string) $manifest['database']['prefix'],
            'manifest' => array_intersect_key( $manifest, array_flip( [ 'made', 'site', 'versions', 'plugins', 'theme', 'left_out' ] ) ),
            'files'    => $found['files'],
        ] );
        $checks  = $this->checks( $found );
        $refused = in_array( 'stop', array_column( $checks, 0 ), true );
        $this->set( [ 'status' => $refused ? 'refused' : 'checked', 'checks' => $checks ] );
    }

    /** @return array<int, array{0: string, 1: string}> [ ok|warn|stop, what ] */
    private function checks( array $found ): array {
        global $wpdb, $wp_version;
        $versions = $found['manifest']['versions'] ?? [];
        $short    = fn( string $v ): string => implode( '.', array_slice( explode( '.', $v ), 0, 2 ) );
        $checks   = [ [ 'ok', sprintf( 'The package opens: %s files and a database of %s.', number_format( $found['files'] ), size_format( $found['database'] ) ) ] ];

        if ( is_multisite() ) {
            $checks[] = [ 'stop', 'This is a network of sites (multisite). Restore onto a WordPress of its own.' ];
        }
        if ( ! wp_is_file_mod_allowed( 'mmi_site_restore' ) ) {
            $checks[] = [ 'stop', 'This site doesn\'t allow plugins or files to be changed (DISALLOW_FILE_MODS in wp-config.php).' ];
        }
        if ( defined( 'CUSTOM_USER_TABLE' ) || defined( 'CUSTOM_USER_META_TABLE' ) ) {
            $checks[] = [ 'stop', 'This site shares its users with another one (CUSTOM_USER_TABLE in wp-config.php).' ];
        }
        $theirs = (string) ( $versions['wordpress'] ?? '' );
        if ( $theirs !== '' && version_compare( $short( $wp_version ), $short( $theirs ), '<' ) ) {
            $checks[] = [ 'stop', "The package is from WordPress $theirs and this site has $wp_version. Update WordPress here first." ];
        } else {
            $checks[] = [ 'ok', "WordPress $wp_version" . ( $theirs !== '' ? " (the package is from $theirs)." : '.' ) ];
        }
        $theirs = (string) ( $versions['php'] ?? '' );
        if ( $theirs !== '' && version_compare( $short( PHP_VERSION ), $short( $theirs ), '<' ) ) {
            $checks[] = [ 'warn', sprintf( 'The package is from PHP %s and this host runs %s. Most sites are fine; if yours isn\'t, the old site comes back by itself. Your host can usually change the version.', $short( $theirs ), $short( PHP_VERSION ) ) ];
        }
        if ( ! $this->database()->may_restore() ) {
            $checks[] = [ 'stop', 'The database account in wp-config.php may not create and rename tables. Ask your host to allow it.' ];
        }
        foreach ( [ WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root(), WP_CONTENT_DIR . '/uploads' ] as $folder ) {
            if ( is_dir( $folder ) && ( ! wp_is_writable( $folder ) || is_link( $folder ) ) ) {
                $checks[] = [ 'stop', sprintf( 'The folder %s %s, so it can\'t be swapped. Ask your host about it.', basename( $folder ), is_link( $folder ) ? 'is a link to another place' : 'isn\'t writable' ) ];
            }
        }
        // The unpacked files, the SQL file, and the tables it becomes.
        $needs = $found['bytes'] + 2 * $found['database'];
        $free  = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- some hosts forbid the question
        if ( $free !== false && $free < $needs ) {
            $checks[] = [ 'stop', sprintf( 'This needs %s of free space and there is %s.', size_format( $needs ), size_format( $free ) ) ];
        } else {
            $checks[] = [ $free === false ? 'warn' : 'ok', sprintf( 'It needs %s of free space%s.', size_format( $needs, 1 ), $free === false ? '. This host doesn\'t say how much there is' : ', and there is ' . size_format( $free, 1 ) ) ];
        }
        if ( ! $wpdb->has_cap( 'utf8mb4' ) ) {
            $checks[] = [ 'stop', 'This database is too old to store every character (utf8mb4).' ];
        }
        array_push( $checks, ...$this->left_out_checks( $found['manifest'] ) );
        if ( ( $found['manifest']['theme']['parent'] ?? '' ) === 'bricks' ) {
            $checks[] = [ 'warn', 'The theme is Bricks, without a license key. The pages display, but to finish the move you need a paid Bricks account of your own: the Bricks editor and its updates work only with a license.' ];
        }
        return $checks;
    }

    /** What a package without uploads, plugins or themes means here: this site's own stay, and have to be enough. */
    private function left_out_checks( array $manifest ): array {
        $out    = array_flip( (array) ( $manifest['left_out']['parts'] ?? [] ) );
        $checks = [];
        if ( isset( $out['uploads'] ) ) {
            $checks[] = [ 'warn', 'The package has no uploaded files. The ones on this site stay, and pictures it doesn\'t have will be missing.' ];
        }
        if ( isset( $out['plugins'] ) ) {
            $missing  = array_filter( (array) ( $manifest['plugins'] ?? [] ), fn( $file ) => ! is_file( WP_PLUGIN_DIR . '/' . $file ), ARRAY_FILTER_USE_KEY );
            $checks[] = [ 'warn', 'The package has no plugins. The ones on this site stay.' . ( $missing ? ' These aren\'t here, so they will be switched off: ' . MMI_Site_Package::list_of( array_column( $missing, 'name' ) ) . '.' : '' ) ];
        }
        if ( isset( $out['themes'] ) ) {
            foreach ( array_unique( array_filter( [ $manifest['theme']['parent'] ?? '', $manifest['theme']['folder'] ?? '' ] ) ) as $folder ) {
                if ( ! wp_get_theme( $folder )->exists() ) {
                    $checks[] = [ 'stop', sprintf( 'The package has no themes, and this site doesn\'t have the one it needs. Install it here first: %s (folder %s).', $manifest['theme']['name'] ?? $folder, $folder ) ];
                }
            }
        }
        return $checks;
    }

    /* ── Running ─────────────────────────────────────────────────────────── */

    /** Starts the restore a person confirmed. $login: who is doing it, or ''. */
    public function start( string $login ): void {
        if ( $this->job['status'] !== 'checked' ) {
            throw new \RuntimeException( 'This restore can\'t be started.' );
        }
        $this->set( [ 'status' => 'running', 'step' => 'unpack', 'share' => 0, 'error' => '', 'zip' => 1, 'entry' => 0, 'was' => null, 'unreadable' => 0, 'notes' => [], 'login' => $login, 'started' => time() ] );
        self::audit( 'site_restore.start', [ 'details' => [ 'site' => $this->job['manifest']['site']['url'] ?? '' ] ] );
    }

    /** Clears what the restore made; the site is as it was. */
    protected function fail( string $why ): void {
        if ( $this->database()->holds_site() ) {
            // Putting the site back failed too: everything stays where it is, so Undo can be tried again.
            $this->set( [ 'status' => 'done', 'error' => $why, 'finished' => time() ] );
            self::audit( 'site_restore.finish', [ 'outcome' => 'failure', 'details' => [ 'step' => 'back', 'error' => $why ] ] );
            return;
        }
        self::remove( $this->dir . 'new', INF );
        self::remove( $this->dir . 'db', INF );
        try {
            $this->database()->drop( INF );
        } catch ( \RuntimeException $e ) {
            $why .= ' Some temporary tables are left (' . $this->job['new'] . '…).';
        }
        $this->set( [ 'status' => 'failed', 'error' => $why, 'finished' => time() ] );
        if ( class_exists( 'MMI_Logger' ) ) {
            MMI_Logger::error( 'Site restore failed', [ 'step' => $this->job['step'], 'error' => $why ], 'general', 'MMI_Site_Restore' );
        }
        self::audit( 'site_restore.finish', [ 'outcome' => 'failure', 'details' => [ 'step' => $this->job['step'], 'error' => $why ] ] );
    }

    protected function step_unpack( float $deadline ): float {
        $all = count( $this->job['zips'] );
        while ( $this->job['zip'] <= $all && microtime( true ) < $deadline ) {
            $package = new MMI_Restore_Package( $this->job['zips'][ $this->job['zip'] ], $this->password() ); // audit-ok: opens each ZIP of the package once a request
            $entries = $package->count();
            while ( $this->job['entry'] < $entries && microtime( true ) < $deadline ) {
                // Saved every second or so: what is unpacked again after a cut-off is written over.
                $this->set( [ 'entry' => $package->unpack( $this->job['entry'], $this->dir, min( $deadline, microtime( true ) + 1 ) ) ] );
            }
            if ( $this->job['entry'] < $entries ) {
                return ( $this->job['zip'] - 1 + $this->job['entry'] / $entries ) / $all;
            }
            $this->set( [ 'zip' => $this->job['zip'] + 1, 'entry' => 0 ] );
        }
        if ( $this->job['zip'] <= $all ) {
            return ( $this->job['zip'] - 1 ) / $all;
        }
        wp_mkdir_p( $this->dir . 'new' ); // a package may have left out all of wp-content
        $this->set( [ 'password' => '' ] );
        return 1.0;
    }

    protected function step_load( float $deadline ): float {
        $files = glob( $this->dir . 'db/*.sql' ) ?: [];
        sort( $files );
        return $this->database()->load( $files, $deadline );
    }

    protected function step_addresses( float $deadline ): float {
        $database = $this->database();
        $site     = $this->job['manifest']['site'];
        if ( ! isset( $this->job['was'] ) ) { // read once: this step changes it
            $was = [ 'url' => untrailingslashit( $database->option( 'siteurl' ) ), 'home' => untrailingslashit( $database->option( 'home' ) ) ];
            if ( $was['url'] === '' ) {
                throw new \RuntimeException( 'The package\'s database has no site address.' );
            }
            $this->set( [ 'was' => $was ] );
        }
        $was   = $this->job['was'];
        $urls  = array_filter( [ $was['url'] => untrailingslashit( site_url() ), $was['home'] => untrailingslashit( home_url() ) ], fn( $new, $old ) => $new !== $old, ARRAY_FILTER_USE_BOTH );
        $from  = untrailingslashit( (string) ( $site['path'] ?? '' ) );
        $to    = untrailingslashit( ABSPATH );
        $paths = ( strlen( $from ) > 1 && $from !== $to ? [ $from => $to ] : [] ) + $this->private_folder();
        if ( ! $urls && ! $paths ) {
            return 1.0;
        }
        $replacer = new MMI_Address_Replacer( $urls, $paths );
        $share    = $database->change_addresses( $replacer, $deadline );
        $this->set( [ 'unreadable' => $this->job['unreadable'] + $replacer->unreadable() ] );
        return $share;
    }

    /**
     * The package's private folder and this site's, by name. The suite uses the first one it finds, and this request's
     * log still goes to this site's: the package's takes that name, so there is only ever one.
     *
     * @return array<string, string> empty when there is nothing to rename
     */
    private function private_folder(): array {
        $theirs = glob( $this->dir . 'new/uploads/mmi-private-*', GLOB_ONLYDIR ) ?: [];
        $ours   = basename( mmi_shared_lib_private_dir() );
        if ( ! $theirs || $ours === '' || is_dir( $this->dir . 'new/uploads/' . $ours ) ) {
            return [];
        }
        sort( $theirs );
        return [ basename( $theirs[0] ) => $ours ];
    }

    /** Whether the restored site will answer at another address than the one it came from. */
    private function has_moved(): bool {
        return wp_parse_url( $this->job['was']['home'], PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST );
    }

    protected function step_prepare(): float {
        $new = $this->dir . 'new/';
        $this->bring_plugin( $new );
        $this->keep_host_files( $new );
        foreach ( $this->private_folder() as $theirs => $ours ) {
            self::move( $new . 'uploads/' . $theirs, $new . 'uploads/' . $ours );
        }

        $plugins   = is_dir( $new . 'plugins' ) ? $new . 'plugins/' : WP_PLUGIN_DIR . '/';
        $installed = [];
        foreach ( array_merge( glob( $plugins . '*.php' ) ?: [], glob( $plugins . '*/*.php' ) ?: [] ) as $file ) {
            $installed[] = substr( $file, strlen( $plugins ) );
        }
        $this->database()->make_ours( [
            'url'       => untrailingslashit( site_url() ),
            'home'      => untrailingslashit( home_url() ),
            'plugin'    => self::plugin_folder() . '/mmi-data-pipeline.php',
            'installed' => $installed,
            'login'     => $this->job['login'],
            'pause'     => $this->has_moved(),
        ] );

        $notes = [];
        if ( $this->has_moved() ) {
            $outgoing = array_values( array_filter( array_column( $this->job['manifest']['plugins'] ?? [], 'name' ), fn( $name ) => (bool) preg_match( self::OUTGOING, $name ) ) );
            $notes[]  = 'This site has a new address, so MMI Data Pipeline\'s schedules are switched off. Turn them on again under Import and Export.' . ( $outgoing ? ' If the old site is still running, both could now charge customers or write to them. Check: ' . MMI_Site_Package::list_of( $outgoing ) . '.' : '' );
        }
        $lost = $this->database()->lost_secrets();
        if ( $lost ) {
            $notes[] = sprintf( _n( '%d password or API key saved in an MMI plugin was encrypted for the old site. Enter it again in that plugin\'s settings.', '%d passwords and API keys saved in MMI plugins were encrypted for the old site. Enter them again in those plugins\' settings.', $lost, 'mmi-data-pipeline' ), $lost );
        }
        if ( $this->job['unreadable'] ) {
            $notes[] = sprintf( '%d settings were damaged before this copy was made, and may still hold the old address.', $this->job['unreadable'] );
        }
        // What comes from the package, and the page cache, which belongs to the site that is leaving.
        $names = array_fill_keys( array_diff( scandir( $new ), [ '.', '..' ] ), true ) + [ 'cache' => false ];
        $this->set( [ 'notes' => $notes, 'names' => $names, 'answers' => $this->answers() ] );
        return 1.0;
    }

    private static function plugin_folder(): string {
        return basename( untrailingslashit( MMI_PIPELINE_PATH ) );
    }

    /** Puts this plugin in the package when it has none, or an older one: without it there would be no Undo. A package without plugins leaves this site's. */
    private function bring_plugin( string $new ): void {
        if ( ! is_dir( $new . 'plugins' ) ) {
            return;
        }
        $to   = $new . 'plugins/' . self::plugin_folder();
        $main = $to . '/mmi-data-pipeline.php';
        if ( is_file( $main ) && version_compare( get_file_data( $main, [ 'v' => 'Version' ] )['v'], MMI_PIPELINE_VERSION, '>=' ) ) {
            return;
        }
        self::remove( $to, INF );
        self::copy( untrailingslashit( MMI_PIPELINE_PATH ), $to );
    }

    /** Hosts keep files of their own in mu-plugins; one the package doesn't have comes along. */
    private function keep_host_files( string $new ): void {
        foreach ( glob( WPMU_PLUGIN_DIR . '/*' ) ?: [] as $file ) {
            $to = $new . 'mu-plugins/' . basename( $file );
            if ( ! file_exists( $to ) ) {
                self::copy( $file, $to );
            }
        }
    }

    /** What visitors get now: address => HTTP code, 0 when the site can't reach itself. */ // audit-ok: this site's own two pages, twice per restore
    private function answers(): array {
        $answers = [];
        foreach ( [ home_url( '/' ), wp_login_url() ] as $url ) {
            $response        = wp_remote_get( add_query_arg( 'mmi-restore', wp_rand(), $url ), [ 'timeout' => 10, 'sslverify' => false, 'redirection' => 2 ] );
            $answers[ $url ] = (int) wp_remote_retrieve_response_code( $response );
        }
        return $answers;
    }

    /* ── Switching over, and back ────────────────────────────────────────── */

    protected function step_swap(): float {
        // The rest of this request belongs to the old site: nothing it saves on its way out may land in the new one.
        remove_all_actions( 'shutdown' );
        $this->database()->swap();
        $this->set( [ 'swapped' => time() ] );
        try {
            $this->place();
        } catch ( \RuntimeException $e ) {
            $this->back();
            throw $e;
        }
        self::forget_caches();
        if ( $this->has_moved() ) {
            $this->stop_schedules();
        }
        $notes = $this->job['notes'];
        foreach ( $this->answers() as $url => $code ) {
            $before = $this->job['answers'][ $url ] ?? 0;
            if ( $code >= 500 && $before < 500 ) { // 0, no answer before, doesn't excuse an error now
                $this->back();
                throw new \RuntimeException( "The restored site answered with an error ($code), so your site was put back as it was. The usual cause is a plugin or theme that doesn't run on this host's PHP version (" . PHP_VERSION . ').' );
            }
            if ( $code === 0 || $code >= 500 ) {
                $notes[ $url ] = "This site couldn't check $url by itself. Open it and see that it works.";
            }
        }
        self::remove( $this->dir . 'db', INF );
        foreach ( glob( $this->dir . '*.zip' ) ?: [] as $zip ) { // those that arrived; ones used where they are stay there
            wp_delete_file( $zip );
        }
        $this->set( [ 'notes' => array_values( $notes ), 'finished' => time() ] );
        self::audit( 'site_restore.finish', [ 'details' => [ 'site' => $this->job['manifest']['site']['url'] ?? '' ] ] );
        return 1.0;
    }

    /** One atomic move inside wp-content. */
    private static function move( string $from, string $to ): void {
        if ( ! rename( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- WP_Filesystem may copy and delete instead
            throw new \RuntimeException( 'The folder ' . basename( $from ) . ' in wp-content could not be moved. Ask your host whether the web server owns it.' );
        }
    }

    /** Puts the package's part of wp-content in place, and what was there in "old". Safe to repeat after a cut-off. */
    private function place(): void {
        wp_mkdir_p( $this->dir . 'old' );
        foreach ( $this->job['names'] as $name => $packed ) {
            $live = WP_CONTENT_DIR . '/' . $name;
            $new  = $this->dir . 'new/' . $name;
            $old  = $this->dir . 'old/' . $name;
            if ( file_exists( $live ) && ! file_exists( $old ) && ( ! $packed || file_exists( $new ) ) ) {
                self::move( $live, $old );
            }
            if ( file_exists( $new ) ) {
                self::move( $new, $live );
            }
        }
    }

    /** The reverse of place() and of the database swap, from wherever either got to. */
    private function back(): void {
        $this->database()->swap_back();
        foreach ( $this->job['names'] as $name => $packed ) {
            $live = WP_CONTENT_DIR . '/' . $name;
            $new  = $this->dir . 'new/' . $name;
            $old  = $this->dir . 'old/' . $name;
            if ( file_exists( $live ) && ! file_exists( $new ) && ( $packed || file_exists( $old ) ) ) {
                self::move( $live, $new );
            }
            if ( file_exists( $old ) ) {
                self::move( $old, $live );
            }
        }
        self::forget_caches();
    }

    /** Clears this plugin's own scheduled imports and exports from a copy that has a new address. */
    private function stop_schedules(): void {
        $hooks = [];
        foreach ( _get_cron_array() ?: [] as $events ) {
            $hooks += $events;
        }
        foreach ( preg_grep( '/^mmi_pipeline_(profile|export_profile|source_fetch|fetch|update_catalog|catalog)/', array_keys( $hooks ) ) as $hook ) {
            wp_unschedule_hook( $hook );
        }
    }

    /** The answer to Undo: the site as it was before the restore. */
    public function undo(): void {
        if ( $this->job['status'] !== 'done' && ! $this->database()->holds_site() ) {
            throw new \RuntimeException( 'There is nothing to undo.' );
        }
        remove_all_actions( 'shutdown' );
        $this->back();
        $this->set( [ 'status' => 'undone', 'finished' => time() ] );
        self::audit( 'site_restore.undo', [] );
    }

    private static function forget_caches(): void {
        wp_cache_flush();
        clearstatcache( true );
        if ( function_exists( 'opcache_reset' ) ) {
            opcache_reset();
        }
    }

    /* ── Clearing away ───────────────────────────────────────────────────── */

    /** Deletes everything this job left: temporary files and tables, and after a restore the old site. True when nothing is left. */
    public function clear( float $deadline ): bool {
        if ( $this->job['status'] !== 'done' && $this->database()->holds_site() ) {
            throw new \RuntimeException( 'The restore stopped while it was switching over. Continue it, or undo it.' );
        }
        $gone = $this->database()->drop( $deadline, true );
        foreach ( [ 'new', 'old', 'db' ] as $folder ) {
            $gone = $gone && self::remove( $this->dir . $folder, $deadline );
        }
        if ( $gone ) {
            self::remove( $this->dir, INF );
            self::audit( 'site_restore.clear', [ 'details' => [ 'status' => $this->job['status'] ] ] );
        }
        return $gone;
    }

    /** Whether Undo has run out, or nobody came back to finish. */
    private function is_over(): bool {
        $since = max( (int) $this->job['created'], (int) ( $this->job['started'] ?? 0 ), (int) ( $this->job['finished'] ?? 0 ) );
        return time() - $since > ( $this->job['status'] === 'done' ? self::KEEP_DAYS : self::ABANDONED ) * DAY_IN_SECONDS;
    }

    /** admin_init, while there is a restore: writes a restored site's permalinks once, and keeps the daily clean-up going. */
    public static function settle(): void {
        $job = self::current();
        if ( ! $job ) {
            return;
        }
        if ( $job->get( 'status' ) === 'done' && ! $job->get( 'settled' ) ) {
            $job->set( [ 'settled' => true ] );
            flush_rewrite_rules( true );
        }
        if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
        }
    }

    /** Daily: clears a restore whose time is over, in short runs, then stops looking. */
    public static function cleanup(): void {
        $job = self::current();
        if ( ! $job ) {
            wp_clear_scheduled_hook( self::CLEANUP_HOOK );
            return;
        }
        $job->alone( function () use ( $job ) {
            if ( $job->is_over() && ! $job->clear( microtime( true ) + 20 ) ) {
                wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CLEANUP_HOOK );
            }
        } );
    }

    /** Copies a file or folder, less what only a developer's copy of a plugin has. */
    private static function copy( string $from, string $to ): void {
        if ( is_dir( $from ) ) {
            wp_mkdir_p( $to );
            foreach ( array_diff( scandir( $from ) ?: [], [ '.', '..', '.git', 'node_modules', 'tests' ] ) as $name ) {
                self::copy( "$from/$name", "$to/$name" );
            }
            return;
        }
        wp_mkdir_p( dirname( $to ) );
        if ( ! copy( $from, $to ) ) {
            throw new \RuntimeException( 'Could not copy ' . basename( $from ) . ' (is the disk full?).' );
        }
    }

    /* ── WP-CLI ──────────────────────────────────────────────────────────── */

    /**
     * Puts a package from Site export in this site's place.
     *
     * ## OPTIONS
     *
     * [<file>...]
     * : The package: a ZIP, or all of its ZIPs.
     *
     * [--password=<password>]
     * : The password of a locked package. Asked for when it is left out.
     *
     * [--dry-run]
     * : Only check whether this site can take it.
     *
     * [--continue]
     * : Go on with a restore that was cut off.
     *
     * [--undo]
     * : Put the site back as it was before the last restore.
     *
     * [--clear]
     * : Delete what the last restore left, the old site included.
     *
     * [--yes]
     * : Don't ask first.
     */
    public static function cli( array $args, array $flags ): void {
        $job = self::current();
        if ( isset( $flags['undo'] ) || isset( $flags['clear'] ) ) {
            if ( ! $job ) {
                \WP_CLI::error( 'There is no restore here.' );
            }
            \WP_CLI::confirm( isset( $flags['undo'] ) ? 'Put the site back as it was? What was added since the restore is lost.' : 'Delete the old site for good?', $flags );
            try {
                $free = $job->alone( function () use ( $job, $flags ) {
                    isset( $flags['undo'] ) ? $job->undo() : $job->clear( INF );
                } );
            } catch ( \RuntimeException $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
            $free ? \WP_CLI::success( 'Done.' ) : \WP_CLI::error( 'Another process is working on it.' );
            return;
        }
        if ( isset( $flags['continue'] ) && $job && $job->get( 'status' ) === 'running' ) {
            self::cli_run( $job );
            return;
        }
        $files = array_filter( array_map( 'realpath', $args ) );
        if ( isset( $flags['continue'] ) || ! $args || count( $files ) < count( $args ) ) {
            \WP_CLI::error( isset( $flags['continue'] ) ? 'There is no restore to go on with.' : ( $args ? 'A file isn\'t there.' : 'Which package? wp mmi pipeline-site-restore <file>...' ) );
        }
        try {
            $job = self::begin( 'command line' );
        } catch ( \RuntimeException $e ) {
            \WP_CLI::error( $e->getMessage() . ( $job ? ' (--clear, or --undo)' : '' ) );
        }
        try {
            $job->use_files( $files );
            if ( $job->get( 'status' ) === 'locked' ) {
                if ( ! isset( $flags['password'] ) ) {
                    \WP_CLI::log( 'This package is locked. Its password:' );
                }
                $job->unlock( (string) ( $flags['password'] ?? rtrim( (string) fgets( STDIN ), "\r\n" ) ) );
            }
        } catch ( \RuntimeException $e ) {
            $job->clear( INF );
            \WP_CLI::error( $e->getMessage() );
        }
        foreach ( $job->get( 'checks' ) as [ $level, $text ] ) {
            \WP_CLI::log( str_pad( $level, 6 ) . $text );
        }
        if ( $job->get( 'status' ) === 'refused' || isset( $flags['dry-run'] ) ) {
            $refused = $job->get( 'status' ) === 'refused';
            $job->clear( INF );
            $refused ? \WP_CLI::error( 'This package can\'t be restored here.' ) : \WP_CLI::success( 'This package can be restored here. Nothing was changed.' );
            return;
        }
        \WP_CLI::confirm( 'Replace everything on ' . home_url() . ' with this package?', $flags );
        $job->start( wp_get_current_user()->user_login ?: '' );
        self::cli_run( $job );
    }

    /** Runs a started restore to its end. */
    private static function cli_run( self $job ): void {
        $free = $job->alone( function () use ( $job ) {
            while ( $job->get( 'status' ) === 'running' ) {
                \WP_CLI::log( sprintf( '%s (%d%%)', self::STEPS[ $job->get( 'step' ) ], 100 * $job->get( 'share' ) ) );
                $job->run( microtime( true ) + 5 );
            }
        } );
        if ( ! $free ) {
            \WP_CLI::error( 'Another process is working on it.' );
        }
        foreach ( $job->get( 'notes' ) as $note ) {
            \WP_CLI::log( '- ' . $note );
        }
        $job->get( 'status' ) === 'done'
            ? \WP_CLI::success( sprintf( 'Restored. The old site is kept for %d days: --undo puts it back.', self::KEEP_DAYS ) )
            : \WP_CLI::error( $job->get( 'error' ) );
    }
}
