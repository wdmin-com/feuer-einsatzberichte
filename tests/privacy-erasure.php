<?php
/**
 * Erasure rules, letter settings and the PDF confirmation, without WordPress.
 *
 * Run: php tests/privacy-erasure.php
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
function __( $text ) { return $text; }
require dirname( __DIR__ ) . '/src/statistics/class-statistics-service.php';
require dirname( __DIR__ ) . '/src/privacy/class-erasure-plan.php';
require dirname( __DIR__ ) . '/src/privacy/class-privacy-settings.php';
require dirname( __DIR__ ) . '/src/privacy/class-pdf-writer.php';
require dirname( __DIR__ ) . '/src/privacy/class-erasure-letter.php';

use FeuerEinsatz\Privacy\Erasure_Letter;
use FeuerEinsatz\Privacy\Erasure_Plan;
use FeuerEinsatz\Privacy\Pdf_Writer;
use FeuerEinsatz\Privacy\Privacy_Settings;

$failures = 0;
function check( bool $ok, string $label ): void {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) ++$failures;
}

// Name mentions.
$variants = Erasure_Plan::name_variants( 'Jörg', 'Müller-Lüdenscheidt' );
check( array( 'Jörg Müller-Lüdenscheidt', 'Müller-Lüdenscheidt, Jörg', 'Müller-Lüdenscheidt Jörg' ) === $variants, 'full-name variants' );
check( array() === Erasure_Plan::name_variants( 'Jörg', '' ), 'no variants without last name: a first name alone is not replaced' );
$pattern = Erasure_Plan::pattern( $variants );
[ $text, $n ] = Erasure_Plan::replace( '<p>Einsatzleiter JÖRG  Müller-Lüdenscheidt war vor Ort. Später: Müller-Lüdenscheidt, Jörg.</p>', $pattern );
check( 2 === $n && '<p>Einsatzleiter [Name entfernt] war vor Ort. Später: [Name entfernt].</p>' === $text, 'replaces case-insensitive, with extra spaces, keeps HTML' );
[ $text, $n ] = Erasure_Plan::replace( 'Jörg Müller-Lüdenscheidtstraße 4', $pattern );
check( 0 === $n, 'no replacement inside a longer word (street name)' );
[ $text, $n ] = Erasure_Plan::replace( 'Anna Jörg Müller', Erasure_Plan::pattern( Erasure_Plan::name_variants( 'Jörg', 'Müller' ) ) );
check( 1 === $n && 'Anna [Name entfernt]' === $text, 'whole-word match after another word' );
[ , $n ] = Erasure_Plan::replace( 'Ben Kurz', Erasure_Plan::pattern( Erasure_Plan::name_variants( 'Al', 'Bo' ) ) );
check( 0 === $n, 'unrelated text unchanged' );
check( null === Erasure_Plan::pattern( array() ), 'no pattern without variants' );
[ , $n ] = Erasure_Plan::replace( 'a (b) c', Erasure_Plan::pattern( Erasure_Plan::name_variants( 'J.', '(Test)' ) ) );
check( 0 === $n, 'regex characters in names are quoted' );

// Erased row and listed items.
$row = Erasure_Plan::erased_row( '2026-12-11 20:00:00' );
foreach ( array_keys( Erasure_Plan::PERSON_FIELDS ) as $field ) {
	check( in_array( $row[ $field ], array( '', '[]' ), true ), "erased row clears {$field}" );
}
check( 'erased' === $row['profile_status'] && null === $row['source_id'] && '' === $row['source_hash'], 'erased row: status erased, Mannschaft link removed' );
$person = array( 'first_name' => 'Anna', 'last_name' => 'Muster', 'job_title' => '', 'rank_title' => 'OFM', 'function_values' => array( 'AGT' ), 'education_values' => array(), 'lehrgang_values' => array(), 'source_plugin' => 'mannschaft' );
$items  = Erasure_Plan::erased_items( $person, 3, 1 );
check( array( 'Vor- und Nachname im Teilnehmerverzeichnis', 'Dienstgrad', 'Funktionen', 'Verknüpfung mit dem Mannschaftsprofil', 'Name bei 3 Einsatzzuordnungen', '1 Nennung des vollständigen Namens in Einsatzberichten oder Fototexten' ) === $items, 'only data that exists is listed' );

// Statistics per participant, same rules as the statistics page.
$stats = Erasure_Plan::statistics( 7, array(
	array( 'report_id' => 1, 'date' => '2025-03-01', 'function' => 'AGT', 'published' => true ),
	array( 'report_id' => 2, 'date' => '2026-01-10', 'function' => 'Maschinist', 'published' => true ),
	array( 'report_id' => 3, 'date' => '2026-02-10', 'function' => '', 'published' => true ),
	array( 'report_id' => 4, 'date' => '2026-05-10', 'function' => 'AGT', 'published' => false ), // Draft: not in statistics.
) );
check( 3 === $stats['reports'] && 3 === $stats['assignments'], 'counts published reports only' );
check( '2025-03-01' === $stats['first'] && '2026-02-10' === $stats['last'], 'period of the participant' );
check( array( 2025 => 1, 2026 => 2 ) === $stats['by_year'], 'reports per year' );
check( array( 'AGT' => 1, 'Maschinist' => 1, 'Ohne Funktion' => 1 ) === $stats['by_function'], 'functions, empty becomes "Ohne Funktion"' );
check( 0 === Erasure_Plan::statistics( 7, array() )['reports'], 'no assignments, no statistics' );
check( 64 === strlen( Erasure_Plan::source_key( 'mannschaft', 15 ) ) && Erasure_Plan::source_key( 'mannschaft', 15 ) !== Erasure_Plan::source_key( 'mannschaft', 16 ), 'blocked source key is a hash' );

// Settings: nothing invented.
$settings = Privacy_Settings::sanitize( array(), false );
check( array( 'site_name', 'section_name', 'section_url', 'sender' ) === array_keys( Privacy_Settings::missing( $settings ) ), 'empty site, section, link and sender are reported as missing' );
check( false === $settings['texts_reviewed'] && true === $settings['replace_mentions'], 'defaults: texts not reviewed, mentions replaced' );
$form = Privacy_Settings::sanitize( array( 'site_name' => ' FF <b>Musterstadt</b> ', 'section_url' => 'javascript:alert(1)', 'sender' => "FF Musterstadt\r\nHauptstr. 1\n\n\n\n12345 Musterstadt" ) );
check( 'FF Musterstadt' === $form['site_name'], 'tags and extra spaces removed' );
check( '' === $form['section_url'], 'only http(s) links accepted' );
check( "FF Musterstadt\nHauptstr. 1\n\n12345 Musterstadt" === $form['sender'], 'multi-line sender kept, blank lines limited' );
check( false === $form['texts_reviewed'] && false === $form['replace_mentions'], 'unchecked form boxes are false' );

// Letter.
$settings = array_merge( Privacy_Settings::defaults(), array( 'site_name' => 'Freiwillige Feuerwehr Musterstadt', 'section_name' => 'Einsatzberichte', 'section_url' => 'https://ff-musterstadt.example/einsaetze/', 'sender' => "FF Musterstadt\nHauptstraße 1", 'signature' => 'Wehrführung' ) );
$record   = array(
	'id' => '0b5d3d1e-1111-4222-8333-944455556666', 'erased_at' => '2026-12-11 21:00:00', 'request_date' => '2026-12-01', 'reference' => 'DS-2026-03', 'person_id' => 7,
	'erased' => $items, 'manual_note' => 'Gruppenfoto vom 3. Mai entfernt.',
	'reports' => array(
		array( 'report_id' => 1, 'title' => 'Brand in der Gartenstraße', 'date' => '2025-03-01', 'url' => 'https://ff-musterstadt.example/einsaetze/brand/', 'published' => true, 'assigned' => true, 'mentioned' => true ),
		array( 'report_id' => 4, 'title' => 'Entwurf', 'date' => '2026-05-10', 'url' => '', 'published' => false, 'assigned' => true, 'mentioned' => true ),
	),
	'statistics' => $stats,
	'site' => array( 'name' => $settings['site_name'], 'section' => $settings['section_name'], 'url' => $settings['section_url'] ),
);
check( 'Sie haben uns am 01.12.2026 gebeten' === substr( Erasure_Letter::fill( $settings['intro'], $record ), 0, 35 ), 'placeholders filled with German dates' );
$pdf = Erasure_Letter::pdf( $record, $settings, array( 'name' => 'Anna Muster', 'address' => "Weg 2\n12345 Musterstadt", 'letter_date' => '2026-12-12' ), 'Vorgangsnummer ' . $record['id'] );
check( str_starts_with( $pdf, '%PDF-1.4' ) && str_ends_with( $pdf, "%%EOF\n" ), 'PDF header and trailer' );
preg_match( '/startxref\n(\d+)\n/', $pdf, $m );
check( isset( $m[1] ) && 'xref' === substr( $pdf, (int) $m[1], 4 ), 'xref offset points to the table' );
$ok = true;
preg_match_all( '/^(\d+) 0 obj$/m', $pdf, $objs, PREG_OFFSET_CAPTURE );
preg_match( '/xref\n0 (\d+)\n0000000000 65535 f \n((?:\d{10} 00000 n \n)+)/', $pdf, $x );
$offsets = isset( $x[2] ) ? array_map( static fn( $l ) => (int) substr( $l, 0, 10 ), array_filter( explode( "\n", $x[2] ) ) ) : array();
foreach ( $objs[1] as $i => $obj ) {
	$ok = $ok && ( $offsets[ (int) $obj[0] - 1 ] ?? -1 ) === $obj[1];
}
check( $ok && count( $offsets ) === count( $objs[1] ), 'every object offset in xref is exact' );
check( str_contains( $pdf, '/Encoding /WinAnsiEncoding' ) && str_contains( $pdf, "Gel\xF6schte Daten" ), 'umlauts written in WinAnsi encoding' );
check( str_contains( $pdf, 'ENTWURF' ), 'unreviewed texts are marked as draft' );
$final = Erasure_Letter::pdf( $record, array_merge( $settings, array( 'texts_reviewed' => true ) ), array(), '' );
check( ! str_contains( $final, 'ENTWURF' ), 'reviewed texts: no draft mark' );
check( ! str_contains( $final, 'Anna Muster' ), 'without recipient the name is nowhere in the PDF' );

$pdftotext = trim( (string) shell_exec( 'command -v pdftotext 2>/dev/null' ) );
if ( '' !== $pdftotext ) {
	$file = tempnam( sys_get_temp_dir(), 'fe-pdf' );
	file_put_contents( $file, $pdf );
	$plain = (string) shell_exec( escapeshellarg( $pdftotext ) . ' -layout ' . escapeshellarg( $file ) . ' - 2>&1' );
	unlink( $file );
	check( str_contains( $plain, 'Bestätigung der Datenlöschung' ) && str_contains( $plain, 'Gelöschte Daten' ), 'pdftotext reads the German headings' );
	check( str_contains( $plain, 'Freiwillige Feuerwehr Musterstadt' ) && str_contains( $plain, 'https://ff-musterstadt.example/einsaetze/' ), 'site and link of the section appear' );
	check( str_contains( $plain, 'Brand in der Gartenstraße' ) && ! str_contains( $plain, 'Entwurf ·' ), 'published reports listed, drafts not' );
	check( str_contains( $plain, '2025: 1, 2026: 2' ) && str_contains( $plain, 'Gruppenfoto vom 3. Mai entfernt.' ), 'statistics and manual note appear' );
	check( str_contains( $plain, 'Seite 1 von' ), 'page numbers' );
} else {
	echo "skip pdftotext not installed\n";
}

// Wrapping and paging.
$long = new Pdf_Writer( 'T' );
for ( $i = 0; $i < 120; $i++ ) {
	$long->bullet( 'Zeile ' . $i . ' mit einem sehr langen Link https://example.org/' . str_repeat( 'abc', 60 ) );
}
$out = $long->output();
check( preg_match( '/\/Count (\d+)/', $out, $c ) && (int) $c[1] > 3, 'long content flows onto several pages' );
$lines = Pdf_Writer::wrap( str_repeat( 'x', 500 ), 'F1', 10, 100 );
check( count( $lines ) > 5 && max( array_map( static fn( $l ) => Pdf_Writer::width( $l, 'F1', 10 ), $lines ) ) <= 100, 'over-long words are cut to the line width' );
check( 'a?b' === Pdf_Writer::encode( "a\u{1F692}b" ) && "\xE4\xF6\xFC\xDF\x80" === Pdf_Writer::encode( 'äöüß€' ), 'encoding: WinAnsi, unknown characters become ?' );

echo $failures ? "\n{$failures} check(s) failed\n" : "\nAll privacy erasure checks passed\n";
exit( $failures ? 1 : 0 );
