<?php
/**
 * Pipeline Field Schema Resolver
 *
 * Generalizes "effective field mappings for a profile" beyond the
 * product/import case that MMI_Pipeline_Field_Mapping_Defaults::get_effective()
 * already handles. For data_type=product + direction=import this is a pure
 * pass-through to that existing method (zero behavior change). For every
 * other data_type/direction combination it pulls the field schema from the
 * registered MMI_Data_Type_Handler and merges saved field mappings on top.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Pipeline_Field_Schema_Resolver {

    /**
     * @param string $profile_id
     * @param string $data_type  e.g. 'product', 'order', 'cpt:book'.
     * @param string $direction  'import' or 'export'.
     * @return array Effective field mappings/schema.
     */
    public static function get_effective( string $profile_id, string $data_type, string $direction ): array {
        if ( $data_type === 'product' && $direction === 'import' ) {
            return MMI_Pipeline_Field_Mapping_Defaults::get_effective( $profile_id );
        }

        $handler = MMI_Data_Type_Registry::get( $data_type );
        if ( ! $handler ) {
            return [];
        }

        $saved     = MMI_DB::get_field_mappings( $profile_id );
        $effective = self::merge( $handler->get_field_schema(), is_array( $saved ) ? $saved : [] );
        return $direction === 'export' ? self::in_order( $effective, $handler->get_id_field() ) : $effective;
    }

    /**
     * The columns in the order the profile saved: the record's ID first, then by position, then what came later.
     */
    private static function in_order( array $fields, string $id_field ): array {
        if ( ! $fields ) {
            return [];
        }
        $place = static fn( string $field ): int => $field === $id_field ? -1 : (int) ( $fields[ $field ]['position'] ?? PHP_INT_MAX );
        $keys  = array_map( 'strval', array_keys( $fields ) );
        $order = array_combine( $keys, range( 0, max( 0, count( $keys ) - 1 ) ) ); // PHP 7.4's sort doesn't keep equal ones in order.
        usort( $keys, static fn( $a, $b ) => [ $place( $a ), $order[ $a ] ] <=> [ $place( $b ), $order[ $b ] ] );
        return array_replace( array_flip( $keys ), $fields );
    }

    /**
     * The name each enabled column has in the file: the one the profile gave it, or the field's own key.
     * Two columns can't share a name: the second gets a number, or a JSON file would keep only one of them.
     *
     * @return array<string, string> Field => column name, in order.
     */
    public static function output_names( array $effective ): array {
        $names = [];
        $taken = [];
        foreach ( $effective as $field => $config ) {
            if ( empty( $config['enabled'] ) ) {
                continue;
            }
            $name = trim( (string) ( $config['output_column'] ?? '' ) );
            $name = $name === '' ? (string) $field : $name;
            for ( $free = $name, $n = 2; isset( $taken[ $free ] ); $n++ ) {
                $free = "$name $n";
            }
            $taken[ $free ]  = true;
            $names[ $field ] = $free;
        }
        return $names;
    }

    /**
     * Turns on, in an export profile that is made now (or changed to another data type), the fields that were added
     * to a type after its first release. Profiles from before keep the columns their files have always had.
     */
    public static function start_profile( string $profile_id, string $data_type ): void {
        $handler = MMI_Data_Type_Registry::get( $data_type );
        $on      = array_filter( $handler ? $handler->get_field_schema() : [], static fn( $f ) => ! empty( $f['on_new'] ) );
        if ( $on ) {
            MMI_DB::set_field_mappings( $profile_id, array_fill_keys( array_keys( $on ), [ 'enabled' => true ] ) );
        }
    }

    /**
     * Merge saved field mappings on top of a data type's schema defaults.
     *
     * Simpler than MMI_Pipeline_Field_Mapping_Defaults::merge() because the
     * schema here has no per-supplier 'source'/'enabled' sub-arrays to
     * deep-merge (that's an import-from-external-feed concept) — export
     * field config is flat: enabled/label/transform/output_column per field.
     *
     * @param array $schema Handler's get_field_schema() output.
     * @param array $saved  Saved overrides from MMI_DB::get_field_mappings().
     * @return array
     */
    public static function merge( array $schema, array $saved ): array {
        $effective = [];

        foreach ( $schema as $field => $defaults ) {
            $effective[ $field ] = array_merge(
                $defaults,
                [ 'enabled' => $defaults['enabled'] ?? true ],
                $saved[ $field ] ?? []
            );

            // A required field (the record's ID and title/name-equivalent —
            // see each handler's get_field_schema()) always exports, even if
            // a saved mapping has enabled:false — every export must carry
            // enough to identify which record each row is, regardless of
            // what the user toggled off in the Columns popover.
            if ( ! empty( $defaults['required'] ) ) {
                $effective[ $field ]['enabled'] = true;
            }
        }

        // Append any fully-custom fields the user added beyond the schema.
        foreach ( $saved as $field => $config ) {
            if ( ! isset( $effective[ $field ] ) ) {
                $effective[ $field ] = array_merge(
                    [ 'label' => $field, 'type' => 'string', 'group' => 'meta', 'required' => false, 'enabled' => true ],
                    $config
                );
            }
        }

        return $effective;
    }
}
