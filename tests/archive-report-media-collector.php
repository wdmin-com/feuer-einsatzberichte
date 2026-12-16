<?php
namespace { define( 'ABSPATH', __DIR__ ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function wp_convert_hr_to_bytes( string $value ): int { return -1; } function wp_json_encode( $v, int $flags = 0 ) { return json_encode( $v, $flags ); } }
namespace FeuerEinsatz\Archives {
	class Archive_Inspector { public static function inspect( string $path ) { return array( 'format_version' => 4 ); } }
	class Portable_Index_Stage { public function stage( string $job, string $path, string $hash ) { if ( hash_file( 'sha256', $path ) !== $hash ) return new \WP_Error( 'changed', 'Archive changed' ); return array( 'path' => $GLOBALS['index'], 'sha256' => hash_file( 'sha256', $GLOBALS['index'] ) ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php'; require dirname( __DIR__ ) . '/src/archives/class-portable-index-page.php'; require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php'; require dirname( __DIR__ ) . '/src/archives/class-archive-report-media-scan.php'; require dirname( __DIR__ ) . '/src/archives/class-archive-report-media-collector.php';
	$report = '12345678-1234-4234-8234-123456789abc'; $row = array( 'uuid' => '22345678-1234-4234-8234-123456789abc', 'data' => array( 'report_uuid' => $report ) ); $part = json_encode( $row ) . "\n";
	$descriptor = array( 'kind' => 'media_records', 'path' => 'records/media_records/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $part ) );
	$report_part = json_encode( array( 'uuid' => $report, 'data' => array( 'title' => 'Synthetic' ) ) ) . "\n"; $report_descriptor = array( 'kind' => 'reports', 'path' => 'records/reports/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $report_part ) );
	$index_content = json_encode( $descriptor ) . "\n" . json_encode( $report_descriptor ) . "\n";
	$archive = tempnam( sys_get_temp_dir(), 'feuer_collector_zip_' ); $GLOBALS['index'] = tempnam( sys_get_temp_dir(), 'feuer_collector_idx_' ); file_put_contents( $GLOBALS['index'], $index_content );
	$zip = new ZipArchive(); $zip->open( $archive, ZipArchive::OVERWRITE ); $zip->addFromString( $descriptor['path'], $part ); $zip->addFromString( $report_descriptor['path'], $report_part ); $zip->close();
	$collector = new \FeuerEinsatz\Archives\Archive_Report_Media_Collector(); $state = $collector->start( 'job', $archive, $report ); if ( is_wp_error( $state ) ) throw new RuntimeException( 'Cannot start collector.' );
	$state = $collector->next( 'job', $archive, $state ); if ( is_wp_error( $state ) || $state['done'] || count( $state['records'] ) !== 1 ) throw new RuntimeException( 'Collector did not retain photo.' );
	$changed = $state; file_put_contents( $GLOBALS['index'], "changed\n" ); if ( ! is_wp_error( $collector->next( 'job', $archive, $changed ) ) ) throw new RuntimeException( 'Changed index accepted.' );
	file_put_contents( $GLOBALS['index'], $index_content ); $state = $collector->next( 'job', $archive, $state );
	if ( is_wp_error( $state ) || $state['done'] || ( $state['report']['uuid'] ?? null ) !== $report ) throw new RuntimeException( 'Collector did not retain report.' );
	$state = $collector->next( 'job', $archive, $state );
	if ( is_wp_error( $state ) || ! $state['done'] || count( $state['records'] ) !== 1 || ! is_wp_error( $collector->next( 'job', $archive, $state ) ) ) throw new RuntimeException( 'Collector completion failed.' );
	$missing = $collector->start( 'job', $archive, '32345678-1234-4234-8234-123456789abc' );
	$missing = $collector->next( 'job', $archive, $missing ); $missing = $collector->next( 'job', $archive, $missing );
	if ( ! is_wp_error( $collector->next( 'job', $archive, $missing ) ) ) throw new RuntimeException( 'Missing report was accepted.' );
	unlink( $archive ); unlink( $GLOBALS['index'] ); echo "Archive report media collection OK\n";
}
