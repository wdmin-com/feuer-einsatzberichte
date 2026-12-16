<?php
/**
 * Titles and descriptions for search engines. Run: php tests/seo-text.php
 *
 * @package FeuerEinsatz
 */
define( 'ABSPATH', '/x/' );
require dirname( __DIR__ ) . '/src/reports/class-seo-text.php';
use FeuerEinsatz\Reports\Seo_Text;
$fail  = 0;
$check = function ( $ok, $msg ) use ( &$fail ) { if ( ! $ok ) { echo "FAIL: $msg\n"; ++$fail; } };

$check( 'FEU – Niekampsweg' === Seo_Text::clean( 'FEU &#8211; Niekampsweg' ), 'entities are decoded' );
$check( 'Erster Absatz Zweiter' === Seo_Text::clean( "<p>Erster Absatz</p><p>Zweiter</p>\n" ), 'blocks do not run together' );
$check( 'Text' === Seo_Text::clean( '<script>alert(1)</script>Text<style>p{}</style>' ), 'scripts and styles are dropped' );

$long = str_repeat( 'Wort ', 60 );
$short = Seo_Text::shorten( $long, 155 );
$check( mb_strlen( $short ) <= 155 && str_ends_with( $short, 'Wort…' ), 'shortened at a word with ellipsis' );
$check( 'kurz' === Seo_Text::shorten( 'kurz', 155 ), 'short text unchanged' );

$d = Seo_Text::report_description( '13.11.2026', '17:57', 'FEU', 'Niekampsweg, Hamburg', '<p>Auf der Anfahrt kam es zum Abbruch.</p>', 'FEU – Niekampsweg' );
$check( 'Einsatz vom 13.11.2026 um 17:57 Uhr (FEU) in Niekampsweg, Hamburg. Auf der Anfahrt kam es zum Abbruch.' === $d, "report description: $d" );
$d = Seo_Text::report_description( '13.11.2026', '', '', '', '', 'FEU – Niekampsweg' );
$check( 'Einsatz vom 13.11.2026. FEU – Niekampsweg' === $d, "fallback to title: $d" );
$d = Seo_Text::report_description( '01.01.2026', '10:00', 'FEU', '', str_repeat( 'Sehr langer Einsatztext ', 20 ), 'x' );
$check( mb_strlen( $d ) <= Seo_Text::DESCRIPTION_MAX, 'description stays within the limit' );

$check( Seo_Text::site_fits( 'FEU – Elbgaustraße (15.10.2026)', 'Freiwillige Feuerwehr Lurup' ), 'normal title keeps site name' );
$check( ! Seo_Text::site_fits( 'FEUBMA – Elly-See-Straße / Luruper Hauptstraße (22.09.2025)', 'Freiwillige Feuerwehr Lurup' ), 'long title drops site name' );
if ( $fail ) exit( 1 );
echo "SEO text checks passed.\n";
