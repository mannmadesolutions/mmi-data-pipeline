<?php
/**
 * Media Data Type Handler
 *
 * The media library: every file with its address, alt text, caption, size and the page it was uploaded to. An import
 * updates those texts on files that are here, and adds a file from its address when it isn't.
 *
 * @package MannMade\DataPipeline\DataTypes
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Media_Data_Type implements MMI_Data_Type_Handler {

    /** Kinds of file offered as a filter => their MIME types. */
    public const KINDS = [
        'image'    => 'image',
        'video'    => 'video',
        'audio'    => 'audio',
        'document' => [ 'application', 'text' ],
    ];

    /** Registry key: 'media'. */
    public function get_type_key(): string {
        return 'media';
    }

    /** Name shown in the data-type picker. */
    public function get_label(): string {
        return __( 'Media Library', 'mmi-data-pipeline' );
    }

    /** The file, the texts that go with it, and any taxonomy the site has on media. */
    public function get_field_schema(): array {
        return [
            'ID'           => [ 'label' => 'ID',            'type' => 'integer',  'group' => 'core', 'required' => true ],
            'post_title'   => [ 'label' => 'Title',         'type' => 'string',   'group' => 'core', 'required' => true ],
            'url'          => [ 'label' => 'File Address',  'type' => 'url',      'group' => 'file', 'required' => false ],
            'file'         => [ 'label' => 'File (in the uploads folder)', 'type' => 'string', 'group' => 'file', 'required' => false ],
            'alt'          => [ 'label' => 'Alt Text',      'type' => 'string',   'group' => 'core', 'required' => false ],
            'post_excerpt' => [ 'label' => 'Caption',       'type' => 'string',   'group' => 'core', 'required' => false ],
            'post_content' => [ 'label' => 'Description',   'type' => 'longtext', 'group' => 'core', 'required' => false ],
            'mime_type'    => [ 'label' => 'File Type',     'type' => 'string',   'group' => 'file', 'required' => false ],
            'width'        => [ 'label' => 'Width',         'type' => 'integer',  'group' => 'file', 'required' => false ],
            'height'       => [ 'label' => 'Height',        'type' => 'integer',  'group' => 'file', 'required' => false ],
            'size'         => [ 'label' => 'Size (bytes)',  'type' => 'integer',  'group' => 'file', 'required' => false ],
            'post_date'    => [ 'label' => 'Uploaded',      'type' => 'datetime', 'group' => 'core', 'required' => false ],
            'post_name'    => [ 'label' => 'Slug',          'type' => 'string',   'group' => 'core', 'required' => false ],
            'post_author'  => [ 'label' => 'Uploaded By (user login)', 'type' => 'string', 'group' => 'core', 'required' => false ],
            'post_parent'  => [ 'label' => 'Uploaded To (ID)',    'type' => 'integer', 'group' => 'core', 'required' => false ],
            'parent_title' => [ 'label' => 'Uploaded To (title)', 'type' => 'string',  'group' => 'core', 'required' => false ],
        ] + MMI_Taxonomy_Field_Helper::schema_fields( 'attachment' );
    }

    /** 'ID', the attachment's post ID. */
    public function get_id_field(): string {
        return 'ID';
    }

    /** The file's own edit screen. */
    public function get_edit_url( $id ): string {
        return admin_url( 'post.php?post=' . absint( $id ) . '&action=edit' );
    }

    /**
     * @param array $scope Supports: kind (a key of KINDS), search, date_after / date_before (Y-m-d, both included),
     *                      no_alt (images without alt text).
     */
    public function query_records( array $scope, int $limit, int $offset ): array {
        $kind = ! empty( $scope['no_alt'] ) ? 'image' : (string) ( $scope['kind'] ?? '' );
        $args = [
            'post_type'      => 'attachment',
            'post_status'    => [ 'inherit', 'private' ],
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ];
        if ( isset( self::KINDS[ $kind ] ) ) {
            $args['post_mime_type'] = self::KINDS[ $kind ];
        }
        if ( ! empty( $scope['search'] ) ) {
            $args['s'] = $scope['search'];
        }
        if ( ! empty( $scope['date_after'] ) || ! empty( $scope['date_before'] ) ) {
            $args['date_query'] = [ array_filter( [
                'after'     => $scope['date_after'] ?? '',
                'before'    => $scope['date_before'] ?? '',
                'inclusive' => true,
            ] ) ];
        }
        if ( ! empty( $scope['no_alt'] ) ) {
            $args['meta_query'] = [
                'relation' => 'OR',
                [ 'key' => '_wp_attachment_image_alt', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_wp_attachment_image_alt', 'value' => '' ],
            ];
        }
        $query = new \WP_Query( $args );
        return [ 'records' => $query->posts, 'total' => (int) $query->found_posts ];
    }

    /**
     * @param \WP_Post $record
     */
    public function resolve_record( $record ): array {
        if ( ! $record instanceof \WP_Post ) {
            return [];
        }
        $about  = wp_get_attachment_metadata( $record->ID );
        $about  = is_array( $about ) ? $about : [];
        $path   = (string) get_attached_file( $record->ID );
        $author = get_userdata( (int) $record->post_author );

        return [
            'ID'           => $record->ID,
            'post_title'   => $record->post_title,
            'url'          => (string) wp_get_attachment_url( $record->ID ),
            'file'         => (string) get_post_meta( $record->ID, '_wp_attached_file', true ),
            'alt'          => (string) get_post_meta( $record->ID, '_wp_attachment_image_alt', true ),
            'post_excerpt' => $record->post_excerpt,
            'post_content' => $record->post_content,
            'mime_type'    => $record->post_mime_type,
            'width'        => $about['width'] ?? '',
            'height'       => $about['height'] ?? '',
            'size'         => $about['filesize'] ?? ( $path !== '' && is_file( $path ) ? (int) filesize( $path ) : '' ),
            'post_date'    => $record->post_date,
            'post_name'    => $record->post_name,
            'post_author'  => $author ? $author->user_login : '',
            'post_parent'  => $record->post_parent ?: '',
            'parent_title' => $record->post_parent ? get_post_field( 'post_title', $record->post_parent, 'raw' ) : '',
        ] + MMI_Taxonomy_Field_Helper::resolve_fields( $record->ID, 'attachment' );
    }

    /** Updates a file's texts; without a match, adds the file from its address first. The file itself, its size and its type are never changed. */
    public function upsert_record( array $data, ?int $existing_id ): array {
        $id  = (int) $existing_id;
        $url = trim( (string) ( $data['url'] ?? '' ) );
        if ( ! $id ) {
            $id = self::find( $url );
        }
        $new = ! $id;
        if ( $new ) {
            $added = $url === '' ? new \WP_Error( 'no_url', 'No file here matches, and there is no file address to add it from.' ) : MMI_Media_Helper::sideload( $url, 0 );
            if ( is_wp_error( $added ) ) {
                return [ 'success' => false, 'id' => 0, 'message' => ( $url !== '' ? "$url: " : '' ) . $added->get_error_message(), 'action' => 'error' ];
            }
            $id = (int) $added;
        }

        $post = array_intersect_key( $data, array_flip( [ 'post_title', 'post_excerpt', 'post_content', 'post_name', 'post_date' ] ) );
        if ( $post ) {
            $saved = wp_update_post( wp_slash( [ 'ID' => $id ] + $post ), true );
            if ( is_wp_error( $saved ) ) {
                return [ 'success' => false, 'id' => $id, 'message' => $saved->get_error_message(), 'action' => 'error' ];
            }
        }
        if ( array_key_exists( 'alt', $data ) ) {
            update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $data['alt'] ) ) );
        }
        return [ 'success' => true, 'id' => $id, 'message' => $new ? 'created' : 'updated', 'action' => $new ? 'create' : 'update' ];
    }

    /** Existing file by 'ID', 'url', 'file' (its path in the uploads folder) or 'post_name'; null for any other key or no match. */
    public function find_existing_id( string $primary_key_field, $primary_value ): ?int {
        $value = trim( (string) $primary_value );
        if ( $value === '' ) {
            return null;
        }
        switch ( $primary_key_field ) {
            case 'ID':
                return get_post_type( (int) $value ) === 'attachment' ? (int) $value : null;
            case 'url':
                return self::find( $value ) ?: null;
            case 'file':
            case 'post_name':
                $args = $primary_key_field === 'file' ? [ 'meta_key' => '_wp_attached_file', 'meta_value' => $value ] : [ 'name' => $value ];
                $ids  = get_posts( $args + [ 'post_type' => 'attachment', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids' ] );
                return $ids ? (int) $ids[0] : null;
        }
        return null;
    }

    /** upload_files. */
    public function required_capability(): string {
        return 'upload_files';
    }

    /** The file a value stands for: its ID, its address on this site, or the address it was once added from. 0 when it isn't here. */
    public static function find( string $value ): int {
        $value = trim( $value );
        if ( $value === '' ) {
            return 0;
        }
        if ( ctype_digit( $value ) ) {
            return get_post_type( (int) $value ) === 'attachment' ? (int) $value : 0;
        }
        return attachment_url_to_postid( $value ) ?: (int) MMI_Media_Helper::find_by_source_url( $value );
    }
}
