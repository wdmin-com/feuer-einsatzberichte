<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $s, string $domain ): string { return $s; }
function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
function wp_convert_hr_to_bytes( string $value ): int { return -1; }
require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-index-page.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-report-media-scan.php';
$report = '12345678-1234-4234-8234-123456789abc'; $other = '22345678-1234-4234-8234-123456789abc';
$rows = array( array( 'uuid' => '32345678-1234-4234-8234-123456789abc', 'data' => array( 'report_uuid' => $report ) ), array( 'uuid' => '42345678-1234-4234-8234-123456789abc', 'data' => array( 'report_uuid' => $other ) ) );
$part = implode( '', array_map( static fn( $row ) => json_encode( $row ) . "\n", $rows ) );
$descriptor = array( 'kind' => 'media_records', 'path' => 'records/media_records/000001.ndjson', 'count' => 2, 'sha256' => hash( 'sha256', $part ) );
$other_descriptor = array( 'kind' => 'categories', 'path' => 'records/categories/000001.ndjson', 'count' => 0, 'sha256' => str_repeat( 'a', 64 ) );
$index = fopen( 'php://temp', 'w+b' ); fwrite( $index, json_encode( $other_descriptor ) . "\n" . json_encode( $descriptor ) . "\n" );
$path = tempnam( sys_get_temp_dir(), 'feuer_scan_' ); $zip = new ZipArchive(); $zip->open( $path, ZipArchive::OVERWRITE ); $zip->addFromString( $descriptor['path'], $part ); $zip->close(); $zip->open( $path );
$scan = new \FeuerEinsatz\Archives\Archive_Report_Media_Scan(); $first = $scan->next( $zip, $index, 0, $report );
if ( is_wp_error( $first ) || $first['done'] || $first['records'] ) throw new RuntimeException( 'Non-media index page was not skipped.' );
$second = $scan->next( $zip, $index, $first['offset'], $report );
if ( is_wp_error( $second ) || count( $second['records'] ) !== 1 || $second['records'][0]['uuid'] !== $rows[0]['uuid'] ) throw new RuntimeException( 'Report photo was not collected.' );
$last = $scan->next( $zip, $index, $second['offset'], $report ); if ( is_wp_error( $last ) || ! $last['done'] ) throw new RuntimeException( 'End of index not detected.' );
$broken = fopen( 'php://temp', 'w+b' ); $descriptor['sha256'] = str_repeat( '0', 64 ); fwrite( $broken, json_encode( $descriptor ) . "\n" );
if ( ! is_wp_error( $scan->next( $zip, $broken, 0, $report ) ) ) throw new RuntimeException( 'Mismatched media part checksum accepted.' ); fclose( $broken );
$zip->close(); fclose( $index ); unlink( $path );
echo "Archive report media scan OK\n";
