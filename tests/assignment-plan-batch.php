<?php
namespace {
	define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	class Assignment_Plan_DB {
		public string $last_error = ''; public $existing = null; public $pair = null; public $report = null; public $person = null;
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_row( string $query, string $mode ) { return str_contains( $query, 'WHERE uuid' ) ? $this->existing : $this->pair; }
		public function get_var( string $query ) { return str_contains( $query, 'FROM reports' ) ? $this->report : $this->person; }
	}
	$wpdb = new Assignment_Plan_DB();
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'reports' => 'reports', 'people' => 'people', 'assignments' => 'assignments' ); } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
	require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
	require dirname( __DIR__ ) . '/src/archives/class-assignment-plan-batch.php';
	$record = array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'report_uuid' => '22345678-1234-4234-8234-123456789abc', 'person_uuid' => '32345678-1234-4234-8234-123456789abc', 'function_label' => 'Mannschaft', 'person_name_snapshot' => 'Max', 'created_at' => '2026-01-01 12:00:00' ) );
	$line = json_encode( $record ) . "\n"; $file = tempnam( sys_get_temp_dir(), 'feuer_assign_' );
	$zip = new \ZipArchive(); $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/assignments/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor = array( 'kind' => 'assignments', 'path' => 'records/assignments/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $line ) );
	$planner = new \FeuerEinsatz\Archives\Assignment_Plan_Batch();
	if ( 'needs_mapping' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Missing references were not deferred.' );
	$wpdb->report = 7; $wpdb->person = 8;
	if ( 'create' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'New assignment was not planned.' );
	$wpdb->pair = array( 'id' => 9, 'uuid' => null, 'report_id' => 7, 'person_id' => 8, 'function_label' => 'Mannschaft', 'person_name_snapshot' => 'Max', 'created_at' => '2026-01-01 12:00:00' );
	if ( 'conflict_pair' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Existing assignment pair was ignored.' );
	$wpdb->existing = $wpdb->pair;
	if ( 'skip_identical' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Identical assignment was not recognized.' );
	$wpdb->existing['person_id'] = 10;
	if ( 'conflict_existing' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Changed assignment was silently matched.' );
	$zip->close();
	$record['data']['new_field'] = 'must be retained';
	$line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/assignments/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	$error = $planner->plan( $zip, $descriptor );
	if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'new_field' ) ) throw new \RuntimeException( 'Unknown assignment field was silently accepted.' );
	$zip->close(); unlink( $file );
	echo "Assignment archive plan OK\n";
}
