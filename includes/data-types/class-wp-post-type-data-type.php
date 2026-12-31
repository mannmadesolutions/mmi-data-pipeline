<?php
/**
 * Generic WP Post Type Data Type Handler (Phase 3)
 *
 * One class, parameterized by $post_type, covers Post, Page, and every
 * public Custom Post Type in the install (excluding product/shop_coupon/
 * shop_order/product_variation, which have dedicated handlers with richer
 * domain logic — see MMI_Data_Type_Registry::boot()). This is the "collapse
 * N types into 1 parameterized class" half of the handler-count minimization
 * goal from the architecture plan.
 *
 * Field schema is built dynamically per instance: core post fields common to
 * every post type, plus that post type's registered taxonomies, plus the
 * meta keys discovered by sampling a handful of existing posts of this type:
 * plain values as meta:{key}, arrays as meta:{key}:json (off until asked for).
 *  The meta-key discovery is
 * sample-based — a meta key that exists on zero of the sampled posts (e.g.
 * a rarely-used custom field) won't appear in the schema. This mirrors the
 * existing technique in class-pipeline-admin.php's build_import_settings_data(),
 * which already discovers custom product taxonomies the same way at render time.
 *
 * @package MannMade\DataPipeline\DataTypes
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_WP_Post_Type_Data_Type implements MMI_Data_Type_Handler, MMI_Selective_Data_Type {

    private string $post_type;

    /** @var string[]|null The columns asked for, or null for all of them. */
    private ?array $wanted = null;

    /** Set up for one post type: post, page or any registered CPT slug. */
    public function __construct( string $post_type ) {
        $this->post_type = $post_type;
    }

    /** 'post' or 'page' as-is; any other post type as 'cpt:{slug}'. */
    public function get_type_key(): string {
        if ( $this->post_type === 'post' || $this->post_type === 'page' ) {
            return $this->post_type;
        }
        return 'cpt:' . $this->post_type;
    }

    /** The post type's plural label, marked "(Custom Post Type)" for CPTs. */
    public function get_label(): string {
        $obj = get_post_type_object( $this->post_type );
        $label = $obj ? $obj->labels->name : $this->post_type;
        return $this->post_type === 'post' || $this->post_type === 'page'
            ? $label
            : sprintf( '%s (Custom Post Type)', $label );
    }

    /** Core post fields, one field per taxonomy on this post type, and one meta:{key} field per discovered custom-field key. */
    public function get_field_schema(): array {
        $schema = [
            'ID'           => [ 'label' => 'ID',          'type' => 'integer', 'group' => 'core', 'required' => true ],
            'post_title'   => [ 'label' => 'Title',        'type' => 'string',  'group' => 'core',  'required' => true ],
            'post_content' => [ 'label' => 'Content',      'type' => 'longtext', 'group' => 'core', 'required' => false ],
            'post_excerpt' => [ 'label' => 'Excerpt',      'type' => 'string',  'group' => 'core',  'required' => false ],
            'post_status'  => [ 'label' => 'Status',       'type' => 'string',  'group' => 'core',  'required' => false ],
            'post_date'    => [ 'label' => 'Date',         'type' => 'datetime', 'group' => 'core', 'required' => false ],
            'post_name'    => [ 'label' => 'Slug',         'type' => 'string',  'group' => 'core',  'required' => false ],
            'post_author'  => [ 'label' => 'Author (user login)', 'type' => 'string', 'group' => 'core', 'required' => false ],
        ];

        // Added later: off in profiles that were there before.
        $added = [ 'group' => 'core', 'required' => false, 'enabled' => false, 'on_new' => true ];
        if ( is_post_type_hierarchical( $this->post_type ) ) {
            $schema['post_parent'] = [ 'label' => 'Parent (ID)', 'type' => 'integer' ] + $added;
        }
        if ( is_post_type_hierarchical( $this->post_type ) || post_type_supports( $this->post_type, 'page-attributes' ) ) {
            $schema['menu_order'] = [ 'label' => 'Order', 'type' => 'integer' ] + $added;
        }
        if ( post_type_supports( $this->post_type, 'thumbnail' ) ) {
            $schema['featured_image'] = [ 'label' => 'Featured Image (address)', 'type' => 'url' ] + $added;
        }

        $schema += MMI_Taxonomy_Field_Helper::schema_fields( $this->post_type );

        foreach ( MMI_Meta_Key_Discovery::discover( $this->post_type ) as $meta_key => $is_list ) {
            $schema[ 'meta:' . $meta_key . ( $is_list ? ':json' : '' ) ] = [
                'label'    => $is_list ? $meta_key . ' (JSON)' : $meta_key,
                'type'     => 'string',
                'group'    => 'meta',
                'required' => false,
                'enabled'  => ! $is_list,
            ];
        }

        return $schema;
    }

    /** Only these columns are resolved from now on. */
    public function want( array $fields ): void {
        $this->wanted = $fields;
    }

    /** 'ID' — the post ID. */
    public function get_id_field(): string {
        return 'ID';
    }

    /** The post's wp-admin edit screen. */
    public function get_edit_url( $id ): string {
        return admin_url( 'post.php?post=' . absint( $id ) . '&action=edit' );
    }

    /**
     * @param array $scope Supports: status ('any' is every status but the trash), search, one tax_query clause per
     *                      'tax_{taxonomy}' key (array of term slugs — see
     *                      export-scope-fields.php's per-taxonomy tree), and
     *                      'meta_conditions' (array of key/operator/value
     *                      rows, built into a meta_query via
     *                      MMI_Pipeline_Meta_Query_Builder). A single
     *                      'taxonomy' + 'term' pair (the shape older saved
     *                      profiles hold) is still honored.
     */
    public function query_records( array $scope, int $limit, int $offset ): array {
        $args = [
            'post_type'      => $this->post_type,
            'post_status'    => ! empty( $scope['status'] ) ? $scope['status'] : 'publish',
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ];
        if ( ! empty( $scope['search'] ) ) {
            $args['s'] = $scope['search'];
        }

        $tax_query = [];
        if ( ! empty( $scope['taxonomy'] ) && ! empty( $scope['term'] ) ) {
            $tax_query[] = [
                'taxonomy' => $scope['taxonomy'],
                'field'    => is_numeric( $scope['term'] ) ? 'term_id' : 'slug',
                'terms'    => $scope['term'],
            ];
        }
        foreach ( $scope as $key => $value ) {
            if ( strpos( $key, 'tax_' ) === 0 && ! empty( $value ) ) {
                $tax_query[] = [
                    'taxonomy' => substr( $key, 4 ),
                    'field'    => 'slug',
                    'terms'    => MMI_Taxonomy_Tree_Renderer::normalize_scope_terms( $value ),
                ];
            }
        }
        if ( ! empty( $tax_query ) ) {
            if ( count( $tax_query ) > 1 ) {
                $tax_query['relation'] = 'AND';
            }
            $args['tax_query'] = $tax_query;
        }

        if ( ! empty( $scope['meta_conditions'] ) && is_array( $scope['meta_conditions'] ) ) {
            $meta_query = MMI_Pipeline_Meta_Query_Builder::build( $scope['meta_conditions'] );
            if ( ! empty( $meta_query ) ) {
                $args['meta_query'] = $meta_query;
            }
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

        $author = get_userdata( (int) $record->post_author );

        $flat = [
            'ID'           => $record->ID,
            'post_title'   => $record->post_title,
            'post_content' => $record->post_content,
            'post_excerpt' => $record->post_excerpt,
            'post_status'  => $record->post_status,
            'post_date'    => $record->post_date,
            'post_name'    => $record->post_name,
            'post_author'  => $author ? $author->user_login : '',
            'post_parent'  => $record->post_parent,
            'menu_order'   => $record->menu_order,
        ];

        $wanted = $this->wanted ?? array_keys( $this->get_field_schema() );
        $of     = static fn( string $prefix ): array => array_filter( $wanted, static fn( $f ) => strpos( $f, $prefix ) === 0 );

        if ( $of( 'featured_image' ) ) {
            $flat['featured_image'] = (string) get_the_post_thumbnail_url( $record, 'full' );
        }
        if ( $of( 'tax:' ) ) {
            $flat += MMI_Taxonomy_Field_Helper::resolve_fields( $record->ID, $this->post_type );
        }
        foreach ( $of( 'meta:' ) as $field ) {
            if ( substr( $field, -5 ) === ':json' ) {
                $value          = get_post_meta( $record->ID, substr( $field, 5, -5 ), true );
                $flat[ $field ] = $value === '' ? '' : MMI_Export_Text::json( $value );
            } else {
                $flat[ $field ] = get_post_meta( $record->ID, substr( $field, 5 ), true );
            }
        }

        return $flat;
    }

    /**
     * Create or update a post of this type from mapped core fields, taxonomy terms, a featured image and custom fields.
     * What can't be followed here (an unknown author, parent or image) is left as it was and told in 'notes'.
     */
    public function upsert_record( array $data, ?int $existing_id ): array {
        $post_args = [ 'post_type' => $this->post_type ];

        $core_map = [
            'post_title'   => 'post_title',
            'post_content' => 'post_content',
            'post_excerpt' => 'post_excerpt',
            'post_status'  => 'post_status',
            'post_name'    => 'post_name',
            'post_date'    => 'post_date',
            'menu_order'   => 'menu_order',
        ];
        foreach ( $core_map as $field => $wp_key ) {
            if ( array_key_exists( $field, $data ) ) {
                $post_args[ $wp_key ] = $data[ $field ];
            }
        }
        $notes = [];
        $told  = static fn( string $field ): string => trim( (string) ( $data[ $field ] ?? '' ) );
        if ( $told( 'post_author' ) !== '' ) {
            $author = get_user_by( 'login', $told( 'post_author' ) );
            if ( $author ) {
                $post_args['post_author'] = $author->ID;
            } else {
                $notes[] = sprintf( 'there is no user "%s" here', $told( 'post_author' ) );
            }
        }
        if ( $told( 'post_parent' ) !== '' ) {
            $parent = (int) $told( 'post_parent' );
            if ( $parent === 0 || ( $parent !== $existing_id && get_post_type( $parent ) === $this->post_type ) ) {
                $post_args['post_parent'] = $parent;
            } else {
                $notes[] = sprintf( 'there is no parent with ID %s here', $told( 'post_parent' ) );
            }
        }

        // WordPress takes slashes off what it is given, so they are put on first.
        if ( $existing_id ) {
            $post_args['ID'] = $existing_id;
            $post_id = wp_update_post( wp_slash( $post_args ), true );
        } else {
            $post_args += [ 'post_status' => 'publish' ];
            $post_id = wp_insert_post( wp_slash( $post_args ), true );
        }

        if ( is_wp_error( $post_id ) ) {
            return [ 'success' => false, 'id' => 0, 'message' => $post_id->get_error_message(), 'action' => 'error' ];
        }

        // If a row carries both 'tax:{taxonomy}' (names) and its
        // 'tax:{taxonomy}:id' companion (see MMI_Taxonomy_Field_Helper — this
        // plugin's own exports now produce both), the unambiguous ID column
        // wins for that taxonomy and the name column is skipped, rather than
        // resolving the same taxonomy twice from two possibly-inconsistent
        // values (e.g. a term renamed since the export was taken).
        $tax_id_taxonomies = [];
        foreach ( $data as $field => $value ) {
            if ( preg_match( '/^tax:(.+):id$/', $field, $m ) ) {
                $tax_id_taxonomies[] = $m[1];
            }
        }

        foreach ( $data as $field => $value ) {
            if ( preg_match( '/^tax:(.+):id$/', $field, $m ) ) {
                $term_ids = MMI_Pipeline_Field_Resolver::resolve_term_ids_smart( $m[1], $value );
                wp_set_object_terms( $post_id, $term_ids, $m[1] );
            } elseif ( strpos( $field, 'tax:' ) === 0 ) {
                $taxonomy = substr( $field, 4 );
                // audit-ok: haystack is the tax:*:id columns of one import row, a few taxonomies
                if ( in_array( $taxonomy, $tax_id_taxonomies, true ) ) {
                    continue;
                }
                // Auto-detects ID vs. slug vs. name per value — see
                // MMI_Pipeline_Field_Resolver::resolve_term_ids_smart().
                // Passing the raw comma-split value straight to
                // wp_set_object_terms() would treat every non-numeric entry as
                // a name (creating a term on any miss) and every numeric entry
                // as an ID without checking it exists.
                $term_ids = MMI_Pipeline_Field_Resolver::resolve_term_ids_smart( $taxonomy, $value );
                wp_set_object_terms( $post_id, $term_ids, $taxonomy );
            } elseif ( preg_match( '/^meta:(.+):json$/', $field, $m ) ) {
                $list = is_array( $value ) ? $value : json_decode( (string) $value, true );
                if ( is_array( $list ) ) {
                    update_post_meta( $post_id, $m[1], wp_slash( $list ) );
                } elseif ( trim( (string) $value ) !== '' ) {
                    $notes[] = sprintf( 'the custom field "%s" isn\'t valid JSON', $m[1] );
                }
            } elseif ( strpos( $field, 'meta:' ) === 0 ) {
                update_post_meta( $post_id, substr( $field, 5 ), wp_slash( $value ) );
            }
        }

        if ( $told( 'featured_image' ) !== '' ) {
            $image = MMI_Media_Data_Type::find( $told( 'featured_image' ) );
            if ( ! $image && ! ctype_digit( $told( 'featured_image' ) ) ) {
                $image = MMI_Media_Helper::sideload( $told( 'featured_image' ), (int) $post_id );
            }
            if ( $image && ! is_wp_error( $image ) ) {
                set_post_thumbnail( (int) $post_id, (int) $image );
            } else {
                $notes[] = sprintf( 'the featured image %s could not be added%s', $told( 'featured_image' ), is_wp_error( $image ) ? ': ' . $image->get_error_message() : '' );
            }
        }

        return [
            'success' => true,
            'id'      => (int) $post_id,
            'message' => $existing_id ? 'updated' : 'created',
            'action'  => $existing_id ? 'update' : 'create',
            'notes'   => $notes,
        ];
    }

    /** Existing post of this type by 'ID' or 'post_name' (slug); null for any other key or no match. */
    public function find_existing_id( string $primary_key_field, $primary_value ): ?int {
        if ( $primary_value === null || $primary_value === '' ) {
            return null;
        }
        if ( $primary_key_field === 'ID' ) {
            $post = get_post( (int) $primary_value );
            return ( $post && $post->post_type === $this->post_type ) ? (int) $post->ID : null;
        }
        if ( $primary_key_field === 'post_name' ) {
            $posts = get_posts( [
                'post_type'      => $this->post_type,
                'name'           => (string) $primary_value,
                'posts_per_page' => 1,
                'post_status'    => 'any',
                'fields'         => 'ids',
            ] );
            return ! empty( $posts ) ? (int) $posts[0] : null;
        }
        return null;
    }

    /** This post type's edit_posts capability (edit_posts when it has none). */
    public function required_capability(): string {
        $obj = get_post_type_object( $this->post_type );
        return $obj && $obj->cap->edit_posts ? $obj->cap->edit_posts : 'edit_posts';
    }
}
