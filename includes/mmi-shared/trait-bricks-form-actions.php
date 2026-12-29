<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reading a Bricks form and answering it. Field IDs are 'f_' plus the field's name. */
trait MMI_Bricks_Form_Actions {

	/** Adds actions to the form element's list and runs each through a method of the same name. */
	private static function offer( array $actions ): void {
		foreach ( array_keys( $actions ) as $action ) {
			add_action( 'bricks/form/action/' . $action, array( self::class, $action ) );
		}
		add_filter(
			'bricks/elements/form/controls',
			static function ( array $controls ) use ( $actions ): array {
				if ( isset( $controls['actions']['options'] ) && is_array( $controls['actions']['options'] ) ) {
					$controls['actions']['options'] += $actions;
				}
				return $controls;
			}
		);
	}

	/** Submitted values by field name, with the 'form-field-f_' prefix removed. */
	private static function fields( $form ): array {
		$out = array();
		foreach ( $form->get_fields() as $key => $value ) {
			if ( str_starts_with( (string) $key, 'form-field-f_' ) ) {
				$out[ substr( $key, 13 ) ] = is_scalar( $value ) ? wp_unslash( (string) $value ) : ( is_array( $value ) ? array_map( static fn( $v ) => is_string( $v ) ? wp_unslash( $v ) : '', $value ) : '' );
			}
		}
		return $out;
	}

	private static function text( array $f, string $key ): string {
		$v = $f[ $key ] ?? '';
		$v = is_array( $v ) ? ( reset( $v ) ?: '' ) : $v;
		return trim( sanitize_text_field( (string) $v ) );
	}

	private static function ok( $form, string $action, string $message ): void {
		$form->set_result( array( 'action' => $action, 'type' => 'success', 'message' => $message ) );
	}

	private static function error( $form, string $action, string $message ): void {
		$form->set_result( array( 'action' => $action, 'type' => 'error', 'message' => $message ) );
	}

	private static function go( $form, string $action, string $url ): void {
		$form->set_result( array( 'action' => $action, 'type' => 'redirect', 'redirectTo' => $url, 'message' => __( 'Saved.', 'mannmade' ) ) );
	}
}
