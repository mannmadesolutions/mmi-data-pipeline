<?php
/**
 * The Product Data module's own plumbing: its REST namespace, capability, background-job group, saved state and log.
 *
 * Part of the module that moves to mmi-data-pipeline (phase 5b). The values are the ones the data and
 * routes were first made under (`mmpt/v1`, the `mmi-product-titles` job group, the same settings keys and log
 * category), so nothing is renamed and the extension keeps working.
 *
 * @package MannMade\DataPipeline\ProductData
 */

namespace MannMade\DataPipeline\ProductData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Module {

	const NS    = 'mmpt/v1';            // REST namespace
	const CAP   = 'manage_woocommerce'; // who may use its screens and routes
	const GROUP = 'mmi-product-titles'; // Action Scheduler group of its background jobs

	/** A saved state array (an MMI setting). */
	public static function state( string $key ): array {
		$s = \MMI_Settings::get( $key, [] );
		return is_array( $s ) ? $s : [];
	}

	/** Merges $patch into a saved state array and returns the result. */
	public static function set_state( string $key, array $patch ): array {
		$s = array_merge( self::state( $key ), $patch );
		\MMI_Settings::set( $key, $s );
		return $s;
	}

	/**
	 * A MySQL named lock (GET_LOCK) for this site only. Those locks are the database server's, shared by every site on it:
	 * another store's busy maps runner held `mmpt_maps_runner`, so this store's Start queued a draft nothing ran.
	 */
	public static function lock_name( string $base ): string {
		global $wpdb;
		return $base . '_' . substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix ), 0, 12 ); // a name is at most 64 characters
	}

	/** Logs an info line to the MMI log. */
	public static function info( string $msg, array $ctx = [] ): void {
		self::log( 'info', $msg, $ctx );
	}

	/** The home folder of the account PHP runs as (for its tools' caches): $HOME, else the account's own, else the temp folder. */
	public static function home_dir(): string {
		$home = (string) getenv( 'HOME' );
		if ( $home === '' && function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ) {
			$home = (string) ( posix_getpwuid( posix_geteuid() )['dir'] ?? '' );
		}
		return $home !== '' ? $home : untrailingslashit( get_temp_dir() );
	}

	/** Logs a warning to the MMI log. */
	public static function warn( string $msg, array $ctx = [] ): void {
		self::log( 'warn', $msg, $ctx );
	}

	/** Logs an error to the MMI log. */
	public static function error( string $msg, array $ctx = [] ): void {
		self::log( 'error', $msg, $ctx );
	}

	/**
	 * A place in the Product Workbench (its landing keys, src/workbench/landing.ts): q (a product ID or words), brand
	 * (term ID), site (a maker host), bundle (a bundle's ID) and sec (data, titles, proposals, pictures, pages, sites,
	 * maps, rules, left, writing, bundles, advisories, parts). Without sec, the section follows what was given.
	 *
	 * @param array<string,mixed> $args
	 */
	public static function workbench_url( array $args = [] ): string {
		$get    = static fn( string $k ): string => isset( $args[ $k ] ) && is_scalar( $args[ $k ] ) && '0' !== (string) $args[ $k ] ? trim( (string) $args[ $k ] ) : '';
		$q      = $get( 'q' );
		$brand  = absint( $get( 'brand' ) );
		$site   = $get( 'site' );
		$bundle = absint( $get( 'bundle' ) );
		$sec    = sanitize_key( $get( 'sec' ) );
		$tab    = sanitize_key( $get( 'tab' ) ); // Makers: the open brand's tab (map, fill)
		if ( $sec === '' ) {
			$sec = $bundle ? 'bundles' : ( $q !== '' ? 'data' : ( $site !== '' ? 'maps' : ( $brand ? 'sites' : '' ) ) );
		}
		$out = [ 'page' => 'mmi-data-pipeline', 'pipeline_tab' => 'workbench' ];
		foreach ( [ 'sec' => $sec, 'q' => $q, 'brand' => $brand ? (string) $brand : '', 'site' => $site, 'bundle' => $bundle ? (string) $bundle : '', 'tab' => $tab ] as $k => $v ) {
			if ( $v !== '' ) {
				$out[ 'wb_' . $k ] = $v;
			}
		}
		return add_query_arg( array_map( 'rawurlencode', $out ), admin_url( 'admin.php' ) );
	}

	/** Writes one line to the MMI log under the ProductTitles source; nothing when MMI_Logger isn't loaded. */
	private static function log( string $level, string $msg, array $ctx ): void {
		if ( class_exists( 'MMI_Logger' ) ) {
			\MMI_Logger::$level( '[ProductTitles] ' . $msg, $ctx, 'sync', 'ProductTitles' );
		}
	}
}
