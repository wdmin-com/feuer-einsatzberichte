<?php
/**
 * Minimal dbDelta fixture used only by the schema smoke test.
 *
 * @package FeuerEinsatz
 */

function dbDelta( string $statement ): void {
	global $wpdb;

	preg_match( '/^CREATE TABLE ([a-z0-9_]+) \(/', $statement, $table_match );
	preg_match_all( '/^\s+([a-z0-9_]+) /m', $statement, $column_matches );
	$table = $table_match[1] ?? '';
	$columns = $column_matches[1] ?? array();

	if ( $wpdb->omit_lehrgang && str_ends_with( $table, '_people' ) ) {
		$columns = array_values( array_diff( $columns, array( 'lehrgang_values' ) ) );
	}

	$wpdb->tables[ $table ] = array_values( array_unique( array_merge( $wpdb->tables[ $table ] ?? array(), $columns ) ) );

	preg_match_all( '/^\s+(PRIMARY KEY  |UNIQUE KEY ([a-z_]+) )\(([^)]+)\)/m', $statement, $index_matches, PREG_SET_ORDER );
	foreach ( $index_matches as $match ) {
		$key = '' === $match[2] ? 'PRIMARY' : $match[2];
		if ( $wpdb->omit_unique_identity && 'source_identity' === $key ) {
			continue;
		}
		$wpdb->indexes[ $table ][ $key ] = array_map( 'trim', explode( ',', $match[3] ) );
	}
}
