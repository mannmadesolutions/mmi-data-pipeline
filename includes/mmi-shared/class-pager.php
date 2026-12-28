<?php
/**
 * The pager over and under a table the server pages (Style Manager → Pagination).
 *
 * Every paged table has two, each with the rows-per-page picker (owner, 2026-12-28). mmi-pagination.js draws what
 * html() prints, from the screen's own address, and again after a data-mmi-sort-region is loaded in place:
 *
 *     $per_page = MMI_Pager::per_page( 'my_table' );
 *     …query with $per_page and ?paged=…
 *     $pager = MMI_Pager::html( $page, $pages, $per_page );
 *     echo $pager; // above the table
 *     echo $pager; // below it
 *
 * A table a script pages calls MMIPagination.init() itself (see mmi-pagination.js).
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMI_Pager {

	/** Rows per page the picker offers. */
	const SIZES = array( 25, 50, 100, 250 );

	/** User meta the choices are kept under: [ table => rows ]. */
	const META = '_mmi_rows_per_page';

	/**
	 * Rows per page for one table: what the address asks for (kept for this person's next visit), else what they
	 * picked last, else the default.
	 *
	 * @param string $table   A name of its own for the table, e.g. "po_orders".
	 * @param int    $default Rows before anyone picks; offered in the picker too.
	 * @param string $param   The query argument that carries a pick.
	 */
	public static function per_page( string $table, int $default = 25, string $param = 'per_page' ): int {
		$user  = get_current_user_id();
		$saved = get_user_meta( $user, self::META, true );
		$saved = is_array( $saved ) ? $saved : array();
		$sizes = self::sizes( $default );
		$asked = isset( $_GET[ $param ] ) ? absint( wp_unslash( $_GET[ $param ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display preference, checked against the sizes offered
		if ( in_array( $asked, $sizes, true ) ) {
			if ( ( $saved[ $table ] ?? 0 ) !== $asked ) {
				$saved[ $table ] = $asked;
				update_user_meta( $user, self::META, $saved );
			}
			return $asked;
		}
		$kept = (int) ( $saved[ $table ] ?? 0 );
		return in_array( $kept, $sizes, true ) ? $kept : $default;
	}

	/**
	 * One pager's markup, escaped. Print it above the table and below it, with one page or many: a picker that went
	 * away once every row fits couldn't be set back.
	 *
	 * @param int   $page     The page shown, from 1.
	 * @param int   $pages    How many there are.
	 * @param int   $per_page Rows per page, from per_page().
	 * @param array $args     page_param and size_param (query arguments, default paged and per_page); hash (an
	 *                        element id the links return to); sizes (the picker's, for a table that can't show SIZES).
	 */
	public static function html( int $page, int $pages, int $per_page, array $args = array() ): string {
		wp_enqueue_script( 'mmi-pagination' );
		$pages = max( 1, $pages );
		$data  = array(
			'page'        => min( max( 1, $page ), $pages ),
			'total-pages' => $pages,
			'per-page'    => $per_page,
			'page-sizes'  => wp_json_encode( $args['sizes'] ?? self::sizes( $per_page ) ),
			'page-param'  => $args['page_param'] ?? 'paged',
			'size-param'  => $args['size_param'] ?? 'per_page',
			'hash'        => $args['hash'] ?? '',
		);
		$html = '<div class="mmi-pager"';
		foreach ( $data as $name => $value ) {
			$html .= ' data-' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return $html . '></div>';
	}

	/** The sizes offered, with one of the table's own among them. */
	private static function sizes( int $own ): array {
		$sizes = array_unique( array_merge( self::SIZES, array( $own ) ) );
		sort( $sizes );
		return $sizes;
	}
}
