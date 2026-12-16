<?php
/**
 * Counting rules of the statistics without WordPress.
 *
 * Run: php tests/statistics-aggregate.php
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
function __( $text ) { return $text; }
require dirname( __DIR__ ) . '/src/statistics/class-statistics-service.php';

use FeuerEinsatz\Statistics\Statistics_Service;

$failures = 0;
function check( bool $ok, string $label ): void {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) ++$failures;
}

$report = static fn( int $id, string $date, array $extra = array() ) => array_merge( array( 'id' => $id, 'date' => $date, 'own_date' => true, 'time' => '', 'categories' => array(), 'orgs' => array(), 'people' => array() ), $extra );
$anna   = array( 'id' => 1, 'name' => 'Anna Muster', 'function' => 'Mannschaft' );
$anna2  = array( 'id' => 9, 'name' => 'Anna Muster', 'function' => 'AGT' ); // Same name, different person.
$bernd  = array( 'id' => 2, 'name' => 'Bernd Beispiel', 'function' => 'Gruppenführer' );

$reports = array(
	$report( 10, '2026-01-05', array( 'time' => '02:15', 'categories' => array( 3 => 'Brand' ), 'orgs' => array( 7 => 'RTW' ), 'people' => array( $anna, $bernd ) ) ),
	$report( 11, '2026-01-20', array( 'time' => '14:00', 'categories' => array( 3 => 'Brand', 4 => 'Technische Hilfe' ), 'people' => array( $anna, $anna2, array( 'id' => 1, 'name' => 'Anna Muster', 'function' => 'AGT' ) ) ) ),
	$report( 12, '2026-03-01', array( 'own_date' => false ) ),
	$report( 13, '2025-12-31', array( 'people' => array( $bernd ) ) ), // Outside the period.
);
$r = Statistics_Service::aggregate( $reports, '2026-01-01', '2026-12-31' );

check( 3 === $r['reports'], 'counts only reports inside the period' );
check( 5 === $r['assignments'], 'every assignment is one participation' );
check( 3 === $r['people'], 'people are counted by ID, not by name' );
check( 2 === $r['staffed_reports'] && abs( $r['avg_crew'] - 2.5 ) < 0.001, 'average crew only over reports with participants' );
check( 2 === $r['by_month']['2026-01'] && 1 === $r['by_month']['2026-03'] && 0 === $r['by_month']['2026-12'] && 12 === count( $r['by_month'] ), 'every month of the period is present' );
check( 2 === $r['by_category']['Brand'] && 1 === $r['by_category']['Technische Hilfe'], 'a report counts in each of its categories' );
check( array_key_first( $r['by_category'] ) === 'Brand', 'categories sorted by count' );
check( 1 === $r['by_hour'][2] && 1 === $r['by_hour'][14] && 2 === array_sum( $r['by_hour'] ), 'time of day only for reports with time' );
check( 1 === $r['quality']['without_time'] && 1 === $r['quality']['without_own_date'] && 1 === $r['quality']['without_category'] && 1 === $r['quality']['without_people'], 'data quality counters' );
$first = $r['by_person'][0];
check( 1 === $first['id'] && 2 === $first['reports'], 'a person assigned twice in one report counts that report once' );
check( 'Mannschaft' === $first['main_function'] || 'AGT' === $first['main_function'], 'main function is one of the person\'s functions' );
check( 1 === $r['by_organization']['RTW'], 'organizations counted' );
check( 1 === $r['by_weekday'][1] && 1 === $r['by_weekday'][2] && 1 === $r['by_weekday'][7], 'weekdays (Mon 5.1., Tue 20.1., Sun 1.3.)' );

$filtered = Statistics_Service::aggregate( $reports, '2026-01-01', '2026-12-31', array( 'category' => 4 ) );
check( 1 === $filtered['reports'], 'category filter' );
$filtered = Statistics_Service::aggregate( $reports, '2026-01-01', '2026-12-31', array( 'person' => 2 ) );
check( 1 === $filtered['reports'], 'person filter' );

// A participant erased on request keeps counting, without a name.
$erased  = array( 'id' => 5, 'name' => '', 'function' => 'AGT', 'erased' => true );
$with_er = Statistics_Service::aggregate( array( $report( 20, '2026-04-01', array( 'people' => array( $erased, $bernd ) ) ), $report( 21, '2026-04-02', array( 'people' => array( $erased ) ) ) ), '2026-01-01', '2026-12-31' );
$er_row  = array_values( array_filter( $with_er['by_person'], static fn( $p ) => 5 === $p['id'] ) )[0] ?? array();
check( 2 === ( $er_row['reports'] ?? 0 ) && 'Gelöschter Teilnehmer #5' === ( $er_row['name'] ?? '' ) && ! empty( $er_row['erased'] ), 'erased participant counted under a neutral label' );
check( 2 === $with_er['people'] && 3 === $with_er['assignments'], 'erased participant still counts in people and participations' );
$with_er = Statistics_Service::aggregate( array( $report( 20, '2026-04-01', array( 'people' => array( array( 'id' => 5, 'name' => 'Alter Name', 'function' => 'AGT', 'erased' => true ) ) ) ) ), '2026-01-01', '2026-12-31' );
check( 'Gelöschter Teilnehmer #5' === $with_er['by_person'][0]['name'], 'an erased participant is never named, even if a name copy is left' );

$empty = Statistics_Service::aggregate( array(), '2026-01-01', '2026-06-30' );
check( 0 === $empty['reports'] && null === $empty['avg_crew'] && 6 === count( $empty['by_month'] ), 'empty period' );

$multi = Statistics_Service::aggregate( $reports, '2022-01-01', '2026-12-31' );
check( 5 === count( $multi['by_year'] ) && 1 === $multi['by_year'][2025] && 3 === $multi['by_year'][2026], 'years of a long period' );

check( array( '2025-01-01', '2025-12-11' ) === Statistics_Service::previous_year( '2026-01-01', '2026-12-11' ), 'previous year span' );
check( '2023-02-28' === Statistics_Service::shift_year( '2024-02-29', -1 ), '29 February shifts to 28 February' );
check( ! Statistics_Service::valid_date( '2026-02-30' ) && Statistics_Service::valid_date( '2026-02-28' ), 'date validation' );

echo $failures ? "\n{$failures} check(s) failed\n" : "\nAll statistics checks passed\n";
exit( $failures ? 1 : 0 );
