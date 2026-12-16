<?php
/**
 * Old address forms and overview paging. Run: php tests/legacy-address.php
 *
 * @package FeuerEinsatz
 */
define( 'ABSPATH', '/x/' );
function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9-]+/', '-', strtolower( (string) $s ) ), '-' ); }
$src = dirname( __DIR__ ) . '/src/';
require $src . 'reports/class-legacy-routes.php';
require $src . 'reports/class-legacy-address.php';
require $src . 'reports/class-public-overview.php';
use FeuerEinsatz\Reports\Legacy_Address;
use FeuerEinsatz\Reports\Public_Overview;
$fail = 0;
$check = function ( $ok, $msg ) use ( &$fail ) { if ( ! $ok ) { echo "FAIL: $msg\n"; ++$fail; } };
$m = fn( array $pairs ) => array_map( fn( $v ) => array( $v ), $pairs );

$check( '' === Legacy_Address::prefix( $m( array( '_feu_einsatz_url_scheme' => 'legacy', '_feu_einsatz_legacy_path' => 'einsaetze/feuk-boettcherkamp/' ) ), 'feuk' ), 'legacy path with one part must stay /einsaetze/{slug}/' );
$check( '' === Legacy_Address::prefix( $m( array( '_feu_einsatz_url_scheme' => 'legacy' ) ), 'feu' ), 'legacy scheme without path must stay /einsaetze/{slug}/' );
$check( 'feu' === Legacy_Address::prefix( $m( array( '_feu_einsatz_legacy_path' => '/einsaetze/feu/feu-niekampsweg/' ) ), 'feuk' ), 'stored two-part path wins over the main keyword' );
$check( 'feuk' === Legacy_Address::prefix( $m( array( '_feu_einsatz_url_scheme' => 'keyword' ) ), 'feuk' ), 'newer scheme uses the main keyword' );
$check( '' === Legacy_Address::prefix( array(), 'feu' ), 'no scheme means the plain address' );
$check( '' === Legacy_Address::prefix( $m( array( '_feu_einsatz_url_scheme' => 'keyword' ) ), '' ), 'newer scheme without keyword falls back to the plain address' );

// ff-lurup.de: 211 reports → 27 pages, 2025 (103) → 13, 2024 (10) → 2, 7 or fewer → 1.
foreach ( array( 211 => 27, 103 => 13, 10 => 2, 7 => 1, 8 => 2, 15 => 2, 16 => 3, 0 => 1 ) as $total => $pages ) {
	$check( $pages === Public_Overview::page_count( $total ), "$total reports must give $pages pages" );
}
if ( $fail ) exit( 1 );
echo "Legacy address checks passed.\n";
