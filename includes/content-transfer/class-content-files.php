<?php
/**
 * Content files
 *
 * One image or file from a content package, with all its sizes, put in this
 * site's uploads folder. Its folder, names and what WordPress notes about it
 * are checked or made here: a path from a package that ended up in an
 * attachment could later make WordPress delete another file.
 *
 * @package MannMade\DataPipeline\ContentTransfer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Content_Files {

    /** Bricks takes these for its custom fonts, though WordPress's own list doesn't have them. */
    const FONTS = [ 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf' ];

    private MMI_Package_Reader $package;
    private array $record;
    private string $folder;
    /** @var string[] the main file first */
    private array $names;

    public function __construct( MMI_Package_Reader $package, array $record ) {
        $folder        = dirname( (string) ( $record['file']['path'] ?? '' ) );
        $this->package = $package;
        $this->record  = $record;
        $this->folder  = $folder === '.' ? '' : $folder . '/';
        $this->names   = array_values( array_unique( array_map( 'strval', (array) ( $record['file']['names'] ?? [] ) ) ) );
    }

    /** Why this file can't be taken; '' when it can. */
    public function refusal(): string {
        if ( ! $this->names ) {
            return 'the package names no file for it';
        }
        if ( ! preg_match( '#^([A-Za-z0-9_-][A-Za-z0-9._-]*/)*$#D', $this->folder ) || $this->names[0] !== basename( (string) $this->record['file']['path'] ) ) {
            return 'its folder can\'t be used here';
        }
        foreach ( $this->names as $name ) {
            if ( $name === '' || $name !== basename( $name ) || $name[0] === '.' || preg_match( '#[\x00-\x1f/\\\\]|\.(php\d?|phtml|phar|pl|py|cgi|asp|aspx|sh|htaccess)(\.|$)#i', $name ) || ! self::type( $name ) ) {
                return 'this site doesn\'t accept files like ' . pathinfo( $name, PATHINFO_EXTENSION );
            }
        }
        return '';
    }

    private static function type( string $name ): string {
        return (string) ( self::FONTS[ strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ] ?? wp_check_filetype( $name )['type'] );
    }

    private static function uploads(): string {
        return trailingslashit( (string) wp_get_upload_dir()['basedir'] );
    }

    /**
     * Adds the file to the media library, or finishes adding it as $id. Returns its ID.
     *
     * @param array<string, string> $as see free_names()
     */
    public function add( array $as, int $id, string $origin ): int {
        $this->place( $as );
        $main = $this->folder . $as[ $this->names[0] ];
        $id   = $id ?: wp_insert_attachment( wp_slash( [
            'post_title'     => (string) $this->record['title'],
            'post_mime_type' => self::type( $main ),
            'post_status'    => 'inherit',
            'guid'           => trailingslashit( wp_get_upload_dir()['baseurl'] ) . $main,
            'meta_input'     => [ MMI_Content_Records::ORIGIN => $origin ],
        ] ), self::uploads() . $main, 0, true );
        if ( is_wp_error( $id ) ) {
            throw new \RuntimeException( 'WordPress refused a file: ' . $id->get_error_message() );
        }
        wp_update_attachment_metadata( $id, wp_slash( $this->notes( $as ) ) );
        return $id;
    }

    /**
     * Puts the package's files in the place of attachment $id's, whose own go to $keep first.
     *
     * @param array<string, string> $as see free_names()
     */
    public function replace( array $as, int $id, string $keep ): void {
        $now  = (string) get_post_meta( $id, '_wp_attached_file', true );
        $here = dirname( $now ) === '.' ? '' : dirname( $now ) . '/';
        $old  = MMI_Content_Records::read_post( $id )['file'];
        foreach ( $old['names'] as $name ) {
            if ( is_file( self::uploads() . $here . $name ) && ! is_file( "$keep$id/$name" ) && ! ( $here === $this->folder && in_array( $name, $as, true ) ) ) { // audit-ok: one image's sizes, a dozen names
                wp_mkdir_p( "$keep$id" );
                rename( self::uploads() . $here . $name, "$keep$id/$name" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- same disk, both this site's own
            }
        }
        $this->place( $as );
        update_attached_file( $id, self::uploads() . $this->folder . $as[ $this->names[0] ] );
        wp_update_attachment_metadata( $id, wp_slash( $this->notes( $as ) ) );
    }

    /** The reverse of replace(), when there is something in $keep. */
    public static function put_back( int $id, array $before, string $keep ): void {
        if ( ! is_dir( "$keep$id" ) || ! isset( $before['file'] ) ) {
            return;
        }
        $now    = MMI_Content_Records::read_post( $id )['file'];
        $folder = dirname( $now['path'] ) === '.' ? '' : dirname( $now['path'] ) . '/';
        foreach ( $now['names'] as $name ) {
            wp_delete_file( self::uploads() . $folder . $name );
        }
        $folder = dirname( $before['file']['path'] ) === '.' ? '' : dirname( $before['file']['path'] ) . '/';
        foreach ( $before['file']['names'] as $name ) {
            if ( is_file( "$keep$id/$name" ) ) {
                rename( "$keep$id/$name", self::uploads() . $folder . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- same disk, both this site's own
            }
        }
        update_attached_file( $id, self::uploads() . $before['file']['path'] );
        wp_update_attachment_metadata( $id, wp_slash( $before['file']['notes'] ) );
    }

    /** @param array<string, string> $as */
    private function place( array $as ): void {
        foreach ( $as as $name => $new ) {
            $this->package->extract( 'media/' . $this->folder . $name, self::uploads() . $this->folder . $new );
        }
    }

    /**
     * Names no file here has: photo.jpg and photo-300x200.jpg, or photo-1.jpg and photo-1-300x200.jpg.
     *
     * @return array<string, string> name in the package => name here
     */
    public function free_names(): array {
        $original = (string) ( $this->record['file']['notes']['original_image'] ?? $this->names[0] );
        $stem     = pathinfo( $original, PATHINFO_FILENAME );
        for ( $n = 0; ; $n++ ) {
            $as = [];
            foreach ( $this->names as $name ) {
                $own         = $stem !== '' && strpos( $name, $stem ) === 0 ? $stem : pathinfo( $name, PATHINFO_FILENAME );
                $as[ $name ] = $n === 0 ? $name : "$own-$n" . substr( $name, strlen( $own ) );
            }
            $taken = array_filter( $as, fn( $name ) => file_exists( self::uploads() . $this->folder . $name ) );
            if ( ! $taken ) {
                return $as;
            }
        }
    }

    /**
     * WordPress's notes about the image, with every file name in them one that was placed here.
     *
     * @param array<string, string> $as
     */
    private function notes( array $as ): array {
        $notes = (array) ( $this->record['file']['notes'] ?? [] );
        if ( ! $notes ) {
            return [];
        }
        $notes['file']  = $this->folder . $as[ $this->names[0] ];
        $notes['sizes'] = array_filter( (array) ( $notes['sizes'] ?? [] ), fn( $size ) => is_array( $size ) && isset( $as[ $size['file'] ?? '' ] ) );
        foreach ( $notes['sizes'] as $size => $about ) {
            $notes['sizes'][ $size ]['file'] = $as[ $about['file'] ];
        }
        if ( isset( $as[ $notes['original_image'] ?? '' ] ) ) {
            $notes['original_image'] = $as[ $notes['original_image'] ];
        } else {
            unset( $notes['original_image'] );
        }
        return $notes;
    }

    /**
     * The files that got another name: path in the package's uploads => path here.
     *
     * @param array<string, string> $as see free_names()
     * @return array<string, string>
     */
    public function renamed( array $as ): array {
        return self::moved( $this->folder, $as, $this->folder );
    }

    /** @param array<string, string> $as */
    private static function moved( string $from, array $as, string $to ): array {
        $moved = [];
        foreach ( $as as $name => $new ) {
            if ( $from . $name !== $to . $new ) {
                $moved[ $from . $name ] = $to . $new;
            }
        }
        return $moved;
    }

    /**
     * The same for an image that is here already, by size. A size this site doesn't have becomes the image itself.
     *
     * @param array $there the package's file record, $here this site's: MMI_Content_Records::read_file()
     * @return array<string, string>
     */
    public static function same_as( array $there, array $here ): array {
        $sizes = fn( array $file ): array => [ 'main' => basename( $file['path'] ), 'original' => $file['notes']['original_image'] ?? null ] + array_map( fn( $size ) => $size['file'] ?? null, (array) ( $file['notes']['sizes'] ?? [] ) );
        $ours  = $sizes( $here );
        $as    = [];
        foreach ( array_filter( $sizes( $there ), 'is_string' ) as $size => $name ) {
            $as[ $name ] = $as[ $name ] ?? $ours[ $size ] ?? $ours['main'];
        }
        $folder = fn( array $file ): string => dirname( $file['path'] ) === '.' ? '' : dirname( $file['path'] ) . '/';
        return self::moved( $folder( $there ), $as, $folder( $here ) );
    }
}
