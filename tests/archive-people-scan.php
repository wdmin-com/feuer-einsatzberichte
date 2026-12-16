<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $s, string $domain ): string { return $s; }
function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
function wp_convert_hr_to_bytes( string $value ): int { return -1; }
require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-index-page.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-people-scan.php';
$wanted = '12345678-1234-4234-8234-123456789abc'; $other = '22345678-1234-4234-8234-123456789abc';
$rows = array( array( 'uuid' => $wanted, 'data' => array( 'first_name' => 'Synthetic' ) ), array( 'uuid' => $other, 'data' => array( 'first_name' => 'Other' ) ) );
$part = implode( '', array_map( static fn( $row ) => json_encode( $row ) . "\n", $rows ) );
$descriptor = array( 'kind' => 'people', 'path' => 'records/people/000001.ndjson', 'count' => 2, 'sha256' => hash( 'sha256', $part ) );
$index = fopen( 'php://temp', 'w+b' ); fwrite( $index, json_encode( $descriptor ) . "\n" );
$path = tempnam( sys_get_temp_dir(), 'feuer_people_' ); $zip = new ZipArchive(); $zip->open( $path, ZipArchive::OVERWRITE ); $zip->addFromString( $descriptor['path'], $part ); $zip->close(); $zip->open( $path );
try {
	$scan = new \FeuerEinsatz\Archives\Archive_People_Scan(); $page = $scan->next( $zip, $index, 0, array( strtoupper( $wanted ) ) );
	if ( is_wp_error( $page ) || count( $page['people'] ) !== 1 || $wanted !== $page['people'][0]['uuid'] ) throw new RuntimeException( 'Selected participant was not returned.' );
	$end = $scan->next( $zip, $index, $page['offset'], array( $wanted ) ); if ( is_wp_error( $end ) || ! $end['done'] ) throw new RuntimeException( 'End of index not detected.' );
	if ( ! is_wp_error( $scan->next( $zip, $index, 0, array( $wanted, strtoupper( $wanted ) ) ) ) ) throw new RuntimeException( 'Duplicate requested UUID accepted.' );
	$broken = fopen( 'php://temp', 'w+b' ); $descriptor['sha256'] = str_repeat( '0', 64 ); fwrite( $broken, json_encode( $descriptor ) . "\n" );
	if ( ! is_wp_error( $scan->next( $zip, $broken, 0, array( $wanted ) ) ) ) throw new RuntimeException( 'Mismatched participant checksum accepted.' ); fclose( $broken );
} finally { $zip->close(); fclose( $index ); unlink( $path ); }
echo "Archive participant scan passed.\n";
