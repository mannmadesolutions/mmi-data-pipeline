<?php
/**
 * Data Type Handler Interface
 *
 * One implementation per exportable/importable WP/WC entity type (product,
 * order, customer, coupon, post, page, cpt:{slug}, taxonomy:{slug}, comment,
 * user). The registry (class-data-type-registry.php) looks handlers up by
 * their type key; the exporter/importer orchestrators drive every data type
 * through this same interface so adding a new type never requires touching
 * the core engine.
 *
 * @package MannMade\DataPipeline\DataTypes
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

interface MMI_Data_Type_Handler {

    /**
     * Stable machine key, e.g. 'product', 'order', 'cpt:book', 'taxonomy:product_cat'.
     */
    public function get_type_key(): string;

    /**
     * Human label for the data-type picker UI, e.g. "WooCommerce Orders".
     */
    public function get_label(): string;

    /**
     * Field schema for the mapping UI + preview columns.
     *
     * Two optional keys decide what an export profile that never saved a choice does with a field:
     * 'enabled' => false leaves it out, and 'on_new' => true turns it on in profiles made from now on
     * (MMI_Pipeline_Field_Schema_Resolver::start_profile()). A field added to an existing type needs both,
     * or the files of a customer's scheduled export change shape with an update.
     *
     * @return array<string, array{label:string,type:string,group:string,required:bool}>
     */
    public function get_field_schema(): array;

    /**
     * The field_schema() key that uniquely identifies a record (e.g. 'ID',
     * 'term_id', 'comment_ID'). Lets generic UI (export preview's default
     * visible column) single out the identifier without guessing per type.
     */
    public function get_id_field(): string;

    /**
     * The wp-admin edit-screen URL for a given record ID (e.g. post.php,
     * user-edit.php, term.php — whichever this type uses). Lets generic UI
     * (export preview's clickable ID/title cells) link out without knowing
     * per-type admin routing.
     */
    public function get_edit_url( $id ): string;

    /**
     * EXPORT: query records matching the profile's scope/filter configuration.
     * Returns raw native objects (WC_Order[], WP_Post[], WP_Term[], etc.) —
     * intentionally not pre-flattened, so resolve_record() can pull fields
     * lazily.
     *
     * @param array $scope  Profile's scope/filter config (shape is per-handler).
     * @param int   $limit
     * @param int   $offset
     * @return array{records: array<int, mixed>, total: int}
     */
    public function query_records( array $scope, int $limit, int $offset ): array;

    /**
     * EXPORT: flatten one native record into [field_key => scalar/array value]
     * per this handler's field schema.
     *
     * @param mixed $record One item from query_records()['records'].
     * @return array<string, mixed>
     */
    public function resolve_record( $record ): array;

    /**
     * IMPORT: create-or-update a record from flat field values.
     *
     * @param array    $data        Flat field values keyed by this handler's field schema keys.
     * @param int|null $existing_id Null for pure-create; set when a prior lookup matched.
     * @return array{success:bool, id:int, message:string, action:string, notes?:string[]} 'notes': what of the
     *         record could not be followed, though it was saved.
     */
    public function upsert_record( array $data, ?int $existing_id ): array;

    /**
     * IMPORT: find an existing record ID by the profile's configured primary-key field.
     *
     * @param string $primary_key_field
     * @param mixed  $primary_value
     * @return int|null
     */
    public function find_existing_id( string $primary_key_field, $primary_value ): ?int;

    /**
     * Capability required to read/write this data type (for the AJAX gate).
     */
    public function required_capability(): string;
}

/**
 * A data type that can be exported but has nothing an import could write, such as the lines of an order. It isn't
 * offered for import profiles.
 */
interface MMI_Export_Only_Data_Type {
}

/**
 * A data type that is told which columns are wanted before its records are resolved, so it can leave out what costs a
 * query and nobody asked for, and fetch a field that get_field_schema() didn't come across.
 */
interface MMI_Selective_Data_Type {

    /** @param string[] $fields Field keys, as in get_field_schema(). */
    public function want( array $fields ): void;
}
