<?php
/**
 * Checks the search engine metadata of all public report pages, keyword pages and the overview.
 *
 * Run on a test copy of the site (reads only, changes nothing):
 *   wp eval-file tests/integration/seo.php
 * LIMIT=20 checks only the first 20 reports.
 *
 * Per page: one title, one description, one canonical (= the report's own address, which
 * Legacy_Routes keeps), one robots tag, one og:title; JSON-LD parses and has the expected types;
 * no house number, postal code, coordinate or member name in the head unless the page shows it.
 * Sitemap: exactly the published reports, each once, each answering 200 without redirect.
 *
 * @package FeuerEinsatz
 */

if ( ! defined( 'ABSPATH' ) ) exit( 1 );

global $wpdb;
$feuer_fail  = 0;
$feuer_check = static function ( bool $ok, string $message ) use ( &$feuer_fail ): void {
	if ( ! $ok ) {
		++$feuer_fail;
		echo 'FEHLER: ' . $message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
};
$feuer_get = static function ( string $url ): array {
	$response = wp_remote_get( $url, array( 'redirection' => 0, 'timeout' => 30, 'sslverify' => false ) );
	return is_wp_error( $response ) ? array( 0, '' ) : array( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
};
$feuer_parse = static function ( string $html ): array {
	preg_match( '#<head\b.*?</head>#is', $html, $m );
	$head = $m[0] ?? '';
	$body = trim( preg_replace( '#\s+#', ' ', html_entity_decode( wp_strip_all_tags( preg_replace( '#<head\b.*?</head>#is', '', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	$attr = static function ( string $pattern ) use ( $head ): array {
		preg_match_all( $pattern, $head, $found );
		return array_map( static fn( $v ) => html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $found[1] );
	};
	$ld = array();
	preg_match_all( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#is', $head, $scripts );
	foreach ( $scripts[1] as $json ) {
		$ld[] = json_decode( $json, true );
	}
	preg_match_all( '#<title>(.*?)</title>#is', $head, $titles );
	return array(
		'head'        => $head,
		'body'        => $body,
		'titles'      => array_map( static fn( $v ) => html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $titles[1] ),
		'description' => $attr( '#<meta name=["\']description["\'] content=["\']([^"\']*)["\']#i' ),
		'canonical'   => $attr( '#<link rel=["\']canonical["\'] href=["\']([^"\']*)["\']#i' ),
		'robots'      => $attr( '#<meta name=["\']robots["\'] content=["\']([^"\']*)["\']#i' ),
		'og_title'    => $attr( '#<meta property=["\']og:title["\'] content=["\']([^"\']*)["\']#i' ),
		'og_url'      => $attr( '#<meta property=["\']og:url["\'] content=["\']([^"\']*)["\']#i' ),
		'ld'          => $ld,
	);
};
$feuer_types = static function ( array $ld ): array {
	$types = array();
	foreach ( $ld as $block ) {
		foreach ( is_array( $block ) ? ( $block['@graph'] ?? array( $block ) ) : array() as $node ) {
			$types[] = (string) ( $node['@type'] ?? '' );
		}
	}
	return $types;
};
$feuer_common = static function ( string $label, array $p ) use ( $feuer_check ): void {
	$feuer_check( 1 === count( $p['titles'] ), "$label: " . count( $p['titles'] ) . ' <title>' );
	$feuer_check( 1 === count( $p['description'] ), "$label: " . count( $p['description'] ) . ' meta description' );
	$feuer_check( 1 === count( $p['robots'] ), "$label: " . count( $p['robots'] ) . ' meta robots' );
	$feuer_check( 1 === count( $p['og_title'] ), "$label: " . count( $p['og_title'] ) . ' og:title' );
	$feuer_check( 1 === count( $p['og_url'] ), "$label: " . count( $p['og_url'] ) . ' og:url' );
	$desc = $p['description'][0] ?? '';
	$feuer_check( '' !== $desc && mb_strlen( $desc ) <= 160, "$label: description leer oder länger als 160 Zeichen (" . mb_strlen( $desc ) . ')' );
	$feuer_check( ! str_contains( $p['head'], 'Feuer Einsatzberichte SEO' ) || 1 === substr_count( $p['head'], 'Feuer Einsatzberichte SEO' ), "$label: Metadaten doppelt ausgegeben" );
	foreach ( $p['ld'] as $block ) {
		$feuer_check( is_array( $block ), "$label: JSON-LD ist kein gültiges JSON" );
		$feuer_check( ! is_array( $block ) || ! preg_match( '/&#\d+;|&[a-z]+;/', (string) wp_json_encode( $block, JSON_UNESCAPED_UNICODE ) ), "$label: HTML-Entities im JSON-LD" );
	}
	$feuer_check( 1 === count( $p['ld'] ), "$label: " . count( $p['ld'] ) . ' JSON-LD-Blöcke statt einem' );
};

// Reports.
$feuer_ids = get_posts( array( 'post_type' => 'feuer_einsatz', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'has_password' => false, 'orderby' => 'ID', 'order' => 'ASC' ) );
$feuer_limit = (int) getenv( 'LIMIT' );
if ( $feuer_limit > 0 ) $feuer_ids = array_slice( $feuer_ids, 0, $feuer_limit );
$feuer_tables  = \FeuerEinsatz\Infrastructure\Schema::table_names();
$feuer_titles  = array();
$feuer_descs   = array();
foreach ( $feuer_ids as $feuer_id ) {
	$feuer_url = (string) get_permalink( $feuer_id );
	$label     = "Bericht $feuer_id " . wp_parse_url( $feuer_url, PHP_URL_PATH );
	list( $code, $html ) = $feuer_get( $feuer_url );
	$feuer_check( 200 === $code, "$label: Antwort $code" );
	if ( 200 !== $code ) continue;
	$p = $feuer_parse( $html );
	$feuer_common( $label, $p );
	$feuer_check( array( $feuer_url ) === $p['canonical'], "$label: canonical " . implode( ', ', $p['canonical'] ) );
	$feuer_check( array( $feuer_url ) === $p['og_url'], "$label: og:url " . implode( ', ', $p['og_url'] ) );
	$feuer_check( ! str_contains( $p['robots'][0] ?? '', 'noindex' ), "$label: noindex" );
	$types = $feuer_types( $p['ld'] );
	foreach ( array( 'Article', 'WebPage', 'BreadcrumbList', 'Organization', 'WebSite' ) as $type ) {
		$feuer_check( in_array( $type, $types, true ), "$label: JSON-LD ohne $type" );
	}
	foreach ( $p['ld'][0]['@graph'] ?? array() as $node ) {
		if ( 'Article' === ( $node['@type'] ?? '' ) ) {
			$feuer_check( '' !== ( $node['headline'] ?? '' ) && mb_strlen( $node['headline'] ) <= 110, "$label: headline fehlt oder zu lang" );
			$feuer_check( false !== strtotime( (string) ( $node['datePublished'] ?? '' ) ) && false !== strtotime( (string) ( $node['dateModified'] ?? '' ) ), "$label: Datum fehlt" );
			$feuer_check( '' !== ( $node['author']['name'] ?? '' ), "$label: author ohne Namen" );
			$feuer_check( ( $node['url'] ?? '' ) === $feuer_url, "$label: Article-url weicht ab" );
		}
	}
	$feuer_titles[ $p['titles'][0] ?? '' ][] = $feuer_id;
	$feuer_descs[ $p['description'][0] ?? '' ][] = $feuer_id;

	// Private data: in the head only when the page itself shows it.
	$place   = get_post_meta( $feuer_id, '_feuer_einsatz_private_place', true );
	$private = array();
	if ( is_array( $place ) ) {
		if ( '' !== (string) ( $place['postal_code'] ?? '' ) ) $private[] = (string) $place['postal_code'];
		if ( '' !== (string) ( $place['house_number'] ?? '' ) && '' !== (string) ( $place['street'] ?? '' ) ) $private[] = $place['street'] . ' ' . $place['house_number'];
		foreach ( array( 'latitude', 'longitude' ) as $axis ) {
			if ( is_numeric( $place[ $axis ] ?? null ) ) $private[] = substr( number_format( (float) $place[ $axis ], 4, '.', '' ), 0, -1 );
		}
	}
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT person_name_snapshot FROM {$feuer_tables['assignments']} WHERE report_id = %d", $feuer_id ) ) as $name ) {
		if ( '' !== trim( (string) $name ) ) $private[] = trim( (string) $name );
	}
	$head_text = html_entity_decode( $p['head'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	foreach ( $private as $secret ) {
		if ( str_contains( $head_text, $secret ) && ! str_contains( $p['body'], $secret ) ) {
			$feuer_check( false, "$label: nicht öffentliches Detail im Kopf: $secret" );
		}
	}
}
foreach ( $feuer_titles as $title => $ids ) {
	$feuer_check( count( $ids ) < 2, 'Gleicher <title> bei Berichten ' . implode( ', ', $ids ) . ": $title" );
}
$feuer_dupes = array_filter( $feuer_descs, static fn( $ids ) => count( $ids ) > 1 );
echo esc_html( sprintf( '%d Berichte geprüft, %d gleiche Beschreibungen (Hinweis, kein Fehler).', count( $feuer_ids ), count( $feuer_dupes ) ) ) . "\n";

// Keyword pages and overview.
$feuer_lists = array();
foreach ( get_terms( array( 'taxonomy' => 'feuer_einsatz_category', 'hide_empty' => true ) ) as $term ) {
	$feuer_lists[] = array( (string) get_term_link( $term ), true, 'CollectionPage' );
}
$feuer_overview = get_page_by_path( 'einsaetze' );
if ( $feuer_overview instanceof WP_Post ) {
	$base = (string) get_permalink( $feuer_overview );
	$year = (int) gmdate( 'Y', strtotime( (string) get_post_field( 'post_date', $feuer_ids[0] ?? 0 ) ) );
	$feuer_lists[] = array( $base, true, 'CollectionPage' );
	$feuer_lists[] = array( add_query_arg( 'feu_page', 2, $base ), true, 'CollectionPage' );
	$feuer_lists[] = array( add_query_arg( 'jahr', $year, $base ), true, 'CollectionPage' );
	$feuer_lists[] = array( add_query_arg( 'jahr', 1901, $base ), false, 'CollectionPage' );
}
foreach ( $feuer_lists as list( $url, $index, $type ) ) {
	list( $code, $html ) = $feuer_get( $url );
	$feuer_check( 200 === $code, "$url: Antwort $code" );
	if ( 200 !== $code ) continue;
	$p = $feuer_parse( $html );
	$feuer_common( $url, $p );
	$noindex = str_contains( $p['robots'][0] ?? '', 'noindex' );
	$feuer_check( $index !== $noindex, "$url: robots " . ( $p['robots'][0] ?? '' ) );
	$feuer_check( $index ? array( $url ) === $p['canonical'] : array() === $p['canonical'], "$url: canonical " . implode( ', ', $p['canonical'] ) );
	$feuer_check( in_array( $type, $feuer_types( $p['ld'] ), true ), "$url: JSON-LD ohne $type" );
}
echo esc_html( sprintf( '%d Listen- und Stichwortseiten geprüft.', count( $feuer_lists ) ) ) . "\n";

// Sitemap.
list( $code, $index_xml ) = $feuer_get( home_url( '/wp-sitemap.xml' ) );
$feuer_check( 200 === $code, "wp-sitemap.xml: Antwort $code" );
preg_match_all( '#<loc>([^<]+)</loc>#', $index_xml, $maps );
$feuer_in_map = array();
$feuer_terms  = array();
foreach ( $maps[1] as $map ) {
	$map = html_entity_decode( $map );
	if ( ! str_contains( $map, 'feuer_einsatz' ) ) continue;
	list( , $xml ) = $feuer_get( $map );
	preg_match_all( '#<loc>([^<]+)</loc>#', $xml, $locs );
	foreach ( $locs[1] as $loc ) {
		if ( str_contains( $map, 'feuer_einsatz_category' ) ) $feuer_terms[] = html_entity_decode( $loc );
		else $feuer_in_map[] = html_entity_decode( $loc );
	}
}
$feuer_expected = array_map( static fn( $id ) => (string) get_permalink( $id ), get_posts( array( 'post_type' => 'feuer_einsatz', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'has_password' => false ) ) );
sort( $feuer_expected );
$feuer_sorted = $feuer_in_map;
sort( $feuer_sorted );
$feuer_check( count( $feuer_in_map ) === count( array_unique( $feuer_in_map ) ), 'Sitemap enthält Berichte doppelt' );
$feuer_check( $feuer_expected === $feuer_sorted, sprintf( 'Sitemap: %d Berichte, erwartet %d; fehlen: %s; zu viel: %s', count( $feuer_sorted ), count( $feuer_expected ), implode( ' ', array_slice( array_diff( $feuer_expected, $feuer_sorted ), 0, 5 ) ), implode( ' ', array_slice( array_diff( $feuer_sorted, $feuer_expected ), 0, 5 ) ) ) );
foreach ( array_merge( $feuer_limit > 0 ? array_slice( $feuer_in_map, 0, $feuer_limit ) : $feuer_in_map, $feuer_terms ) as $loc ) {
	list( $code ) = $feuer_get( $loc );
	$feuer_check( 200 === $code, "Sitemap-Adresse $loc: Antwort $code" );
}
echo esc_html( sprintf( 'Sitemap: %d Berichte, %d Stichwortseiten.', count( $feuer_in_map ), count( $feuer_terms ) ) ) . "\n";
echo $feuer_fail ? esc_html( "$feuer_fail Fehler." ) . "\n" : "SEO-Prüfung bestanden.\n";
exit( $feuer_fail ? 1 : 0 );
