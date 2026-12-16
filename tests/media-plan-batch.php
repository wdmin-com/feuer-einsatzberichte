<?php
namespace {
	define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	class Media_Plan_DB {
		public string $last_error = ''; public $media = null; public $report = null;
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_row( string $query, string $mode ) { return $this->media; }
		public function get_var( string $query ) { return $this->report; }
	}
	$wpdb = new Media_Plan_DB();
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'media' => 'media', 'reports' => 'reports' ); } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
	require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
	require dirname( __DIR__ ) . '/src/archives/class-media-plan-batch.php';
	$uuid = '12345678-1234-4234-8234-123456789abc';
	$record = array( 'uuid' => $uuid, 'data' => array( 'report_uuid' => '22345678-1234-4234-8234-123456789abc', 'role' => 'photo', 'original_file' => 'media/' . $uuid . '/original.jpg', 'public_file' => 'media/' . $uuid . '/public.jpg', 'original_sha256' => hash( 'sha256', 'orig' ), 'public_sha256' => hash( 'sha256', 'pub' ), 'original_size' => 4, 'public_size' => 3 ) );
	$line = json_encode( $record ) . "\n"; $file = tempnam( sys_get_temp_dir(), 'feuer_media_plan_' );
	$zip = new \ZipArchive(); $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/media_records/000001.ndjson', $line ); $zip->addFromString( $record['data']['original_file'], 'orig' ); $zip->addFromString( $record['data']['public_file'], 'pub' ); $zip->close(); $zip->open( $file );
	$descriptor = array( 'kind' => 'media_records', 'path' => 'records/media_records/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $line ) );
	$planner = new \FeuerEinsatz\Archives\Media_Plan_Batch();
	if ( 'needs_mapping' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Missing report mapping was ignored.' );
	$wpdb->report = 7;
	if ( 'create' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'New media was not planned.' );
	$wpdb->media = array( 'id' => 8, 'uuid' => $uuid, 'report_id' => 7 );
	if ( 'conflict_existing' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Existing media was silently overwritten.' );
	$zip->close();
	$record['data']['original_sha256'] = str_repeat( '0', 64 );
	$line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/media_records/000001.ndjson', $line ); $zip->addFromString( $record['data']['original_file'], 'orig' ); $zip->addFromString( $record['data']['public_file'], 'pub' ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	if ( ! is_wp_error( $planner->plan( $zip, $descriptor ) ) ) throw new \RuntimeException( 'Media record checksum mismatch was accepted.' );
	$zip->close();
	$record['data']['original_sha256'] = hash( 'sha256', 'orig' );
	$record['data']['attachment'] = array( 'source_id' => 9, 'title' => 'Photo', 'caption' => '', 'description' => '', 'alt_text' => '' );
	$line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/media_records/000001.ndjson', $line ); $zip->addFromString( $record['data']['original_file'], 'orig' ); $zip->addFromString( $record['data']['public_file'], 'pub' ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	if ( is_wp_error( $planner->plan( $zip, $descriptor ) ) ) throw new \RuntimeException( 'Valid attachment metadata was rejected.' );
	$zip->close(); $record['data']['attachment']['source_id'] = '9'; $line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/media_records/000001.ndjson', $line ); $zip->addFromString( $record['data']['original_file'], 'orig' ); $zip->addFromString( $record['data']['public_file'], 'pub' ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	if ( ! is_wp_error( $planner->plan( $zip, $descriptor ) ) ) throw new \RuntimeException( 'Invalid attachment identity was accepted.' );
	$zip->close(); unlink( $file );
	echo "Media archive plan OK\n";
}
