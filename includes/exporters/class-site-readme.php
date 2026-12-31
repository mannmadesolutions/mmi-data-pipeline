<?php
/**
 * Site readme
 *
 * README.txt of a site package: what is inside, and the steps to put the site
 * on another host, with this plugin, with WP-CLI, or by hand.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Site_Readme {

    private array $job;
    private array $info;

    /** @param array $job MMI_Site_Package's record of the package */
    public function __construct( array $job ) {
        $this->job  = $job;
        $this->info = $job['info'];
    }

    public function text(): string {
        $info   = $this->info;
        $php    = implode( '.', array_slice( explode( '.', $info['php'] ), 0, 2 ) );
        $url    = untrailingslashit( $info['url'] );
        $path   = untrailingslashit( $info['path'] );
        $admins = $info['admins'] ? MMI_Site_Package::list_of( $info['admins'] ) : 'none found';
        $plain  = 'http://' . preg_replace( '#^https?://#', '', $url );
        $pieces = ( $this->job['dump']['piece'] ?? 1 ) > 1;
        $some   = array_intersect( MMI_Site_Package::FOLDERS, $this->job['skip'] );
        $lines  = [
            'Website copy: ' . $this->job['label'],
            'Made: ' . gmdate( 'Y-m-d H:i' ) . ' UTC',
            'Site address: ' . $url,
            "WordPress {$info['wordpress']}, PHP $php, database {$info['database']}",
            '',
            'KEEP THIS FILE PRIVATE. It holds everything on the site, including its users, any customers and',
            'orders, and the passwords it uses for services such as email and payments.',
            '',
            'WHAT IS INSIDE',
            ...$this->volume_lines(),
            ( $pieces ? '  database/    ' : '  database.sql ' ) . '    Pages, posts, settings, users, orders and everything else the site stores.',
            '  wp-content/      The theme, the plugins and the uploaded files (' . number_format( $this->job['files'] ) . ' files).',
            ...( $this->job['has_xml'] ? [ '  content.xml      Pages and posts in WordPress\'s own export format, as a second way in (Tools > Import).' ] : [] ),
            '  manifest.json    Versions, plugins and table sizes, for software that restores this copy.',
            '  SHA256SUMS.txt   A checksum for every file. To check them all: sha256sum -c SHA256SUMS' . ( $this->job['volumes'] ? '*' : '' ) . '.txt',
            '',
            'Left out on purpose: wp-config.php (the old server\'s passwords), caches, logs, sign-in sessions',
            'and other backups.',
            ...$this->left_out_lines(),
            '',
            'PUTTING THE SITE ON A NEW HOST, THE SHORT WAY',
            '  Install WordPress on the new host, then the plugin MMI Data Pipeline ' . MMI_PIPELINE_VERSION . ' or newer (mannmade.us/plugins). Open', // site-rules-ok: the publisher's download page
            '  MannMade > Data Pipeline, go to Restore a site and upload ' . ( $this->job['volumes'] ? 'all these ZIPs together' : 'this ZIP' ) . '. It needs no license for this, changes', // site-rules-ok: the menu's name
            '  the addresses, and can undo it for 7 days. Remove the plugin afterwards if you like.',
            '',
            'PUTTING THE SITE ON A NEW HOST BY HAND',
            '  Whoever runs the new hosting can do this. Nothing here changes the old site.',
            '',
            "  1. Install WordPress {$info['wordpress']} or newer on the new host, with PHP $php or the closest it has. Most hosts have a button for it.",
            $some
                ? '  2. Unpack this ZIP. On the new host, replace each folder in wp-content that is in this one too.'
                : '  2. Unpack this ZIP. On the new host, delete the wp-content folder and upload this one in its place.',
            '  3. In the new host\'s database tool (usually phpMyAdmin), open the new site\'s database, delete the',
            '     tables in it, and import ' . ( $pieces ? 'every file in database/, one after another in the order of their names.' : 'database.sql.' ),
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

    /** Said when the copy is more than one ZIP. */
    private function volume_lines(): array {
        $count = $this->job['volumes'] + 1;
        return $count === 1 ? [] : [ "  This copy is $count ZIP files. Unpack them all into one folder; they hold different files of the same site.", '' ];
    }

    private function left_out_lines(): array {
        $lines = [];
        foreach ( $this->job['skip'] as $part ) {
            $lines[] = '  - ' . MMI_Site_Package::PARTS[ $part ] . ( isset( array_flip( MMI_Site_Package::FOLDERS )[ $part ] ) ? ": the new site needs a wp-content/$part folder of its own" : '' );
        }
        if ( $this->job['empty'] ) {
            $lines[] = '  - what is in these database tables: ' . MMI_Site_Package::list_of( $this->job['empty'] );
        }
        return $lines ? array_merge( [ '', 'Left out by whoever made this copy:' ], $lines ) : [];
    }

    /** The section on licenses that stayed behind. */
    private function license_lines(): array {
        $lines = [];
        if ( $this->info['theme']['parent'] === 'bricks' ) {
            array_push(
                $lines,
                '  Bricks (the theme) is in this package without a license key. Every page displays without one,',
                '  but to finish the move you need a paid Bricks account of your own: the Bricks editor opens only',
                '  with a license, and its updates need one too. Get the account at bricksbuilder.io, then enter',
                '  its license key under Bricks > License.'
            );
        }
        if ( $this->info['private'] ) {
            $lines[] = '  License settings taken out of the database: ' . implode( ', ', $this->info['private'] ) . '.';
        }
        $lines[] = '  Any other paid plugin or theme needs a license of its own on the new host to be updated.';
        return array_merge( [ '', 'LICENSES' ], $lines );
    }

    /** The list of what couldn't be copied. */
    private function note_lines(): array {
        return $this->job['notes'] ? array_merge( [ '', 'NOTES' ], array_map( fn( $note ) => '  - ' . $note, $this->job['notes'] ) ) : [];
    }
}
