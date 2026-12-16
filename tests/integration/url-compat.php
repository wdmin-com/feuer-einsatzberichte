<?php
/**
 * Checks that the old public addresses answer on a WordPress with this plugin and an imported archive.
 *
 * Run on a copy of the site after the archive import:
 *   URLS=/path/to/old-urls.txt wp eval-file tests/integration/url-compat.php
 * old-urls.txt: one address per line, relative to the site (e.g. "einsaetze/feu/feu-niekampsweg/").
 * Without URLS the addresses of all published reports and keyword pages are checked.
 *
 * @package FeuerEinsatz
 */

if ( ! defined( 'ABSPATH' ) ) exit( 1 );

$feuer_paths = array();
$feuer_list  = (string) getenv( 'URLS' );
if ( '' !== $feuer_list ) {
	foreach ( preg_split( '/\s+/', (string) file_get_contents( $feuer_list ) ) as $feuer_line ) {
		if ( '' !== trim( $feuer_line ) ) $feuer_paths[] = ltrim( preg_replace( '#^https?://[^/]+/#', '', trim( $feuer_line ) ), '/' );
	}
} else {
	foreach ( get_posts( array( 'post_type' => 'feuer_einsatz', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids' ) ) as $feuer_id ) {
		$feuer_paths[] = \FeuerEinsatz\Reports\Legacy_Routes::relative_url( (int) $feuer_id );
	}
	foreach ( get_terms( array( 'taxonomy' => 'feuer_einsatz_category', 'hide_empty' => false ) ) as $feuer_term ) {
		$feuer_paths[] = 'einsaetze/' . $feuer_term->slug . '/';
	}
}
$feuer_paths = array_merge( array( 'einsaetze/', 'einsaetze/?jahr=' . gmdate( 'Y' ), 'einsaetze/?feu_page=2' ), $feuer_paths );
$feuer_bad = 0;
foreach ( $feuer_paths as $feuer_path ) {
	$feuer_response = wp_remote_get( home_url( '/' . $feuer_path ), array( 'redirection' => 0, 'timeout' => 20, 'sslverify' => false ) );
	$feuer_code     = is_wp_error( $feuer_response ) ? 0 : (int) wp_remote_retrieve_response_code( $feuer_response );
	if ( 200 !== $feuer_code ) {
		++$feuer_bad;
		$feuer_location = is_wp_error( $feuer_response ) ? $feuer_response->get_error_message() : (string) wp_remote_retrieve_header( $feuer_response, 'location' );
		echo esc_html( $feuer_code . ' ' . $feuer_path . ( '' !== $feuer_location ? ' -> ' . $feuer_location : '' ) ) . "\n";
	}
}
echo esc_html( sprintf( '%d Adressen geprüft, %d ohne Antwort 200.', count( $feuer_paths ), $feuer_bad ) ) . "\n";
exit( $feuer_bad ? 1 : 0 );
