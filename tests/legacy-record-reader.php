<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_convert_hr_to_bytes( string $value ): int { return -1; }
require dirname( __DIR__ ) . '/src/archives/class-legacy-record-reader.php';

$path = tempnam( sys_get_temp_dir(), 'legacy-reader-' );
try {
	$lines = '';
	for ( $i = 0; $i < 53; ++$i ) $lines .= json_encode( array( 'key' => $i, 'value' => array( 'id' => $i + 1 ) ) ) . "\n";
	$zip = new ZipArchive(); $zip->open( $path, ZipArchive::OVERWRITE ); $zip->addFromString( 'records/reports.ndjson', $lines ); $zip->close(); $zip->open( $path );
	$manifest = array( 'manifest_version' => 2, 'records' => array( 'reports' => array( 'path' => 'records/reports.ndjson', 'count' => 53, 'sha256' => hash( 'sha256', $lines ) ) ) );
	$reader = new \FeuerEinsatz\Archives\Legacy_Record_Reader();
	$offset = 0; $ids = array();
	do {
		$page = $reader->read_page( $zip, $manifest, 'reports', $offset );
		if ( is_wp_error( $page ) ) throw new RuntimeException( $page->message );
		foreach ( $page['records'] as $row ) $ids[] = $row['value']['id'];
		$offset = $page['offset'];
	} while ( ! $page['done'] );
	if ( $ids !== range( 1, 53 ) ) throw new RuntimeException( 'Paged records omitted or duplicated.' );
	if ( ! is_wp_error( $reader->read_page( $zip, $manifest, 'reports', 54 ) ) ) throw new RuntimeException( 'Out-of-range offset accepted.' );
	$bad = $manifest; $bad['records']['reports']['sha256'] = str_repeat( '0', 64 );
	if ( ! is_wp_error( $reader->read_page( $zip, $bad, 'reports', 0 ) ) ) throw new RuntimeException( 'Unverified page returned.' );
	$v1 = $reader->read_page( $zip, array( 'tables' => array( 'organizations' => array( 'old-key' => array( 'id' => 12 ) ) ) ), 'organizations', 0 );
	if ( is_wp_error( $v1 ) || 'old-key' !== $v1['records'][0]['key'] || ! $v1['done'] ) throw new RuntimeException( 'Version 1 table record lost its key.' );
	$zip->close();
	echo "Legacy record pages OK\n";
} finally { unlink( $path ); }
