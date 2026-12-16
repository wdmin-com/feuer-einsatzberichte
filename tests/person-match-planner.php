<?php
namespace {
	define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	class Person_DB {
		public string $last_error = ''; public $uuid_row = null; public $source_row = null;
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_row( string $query, string $mode ) { return str_contains( $query, 'WHERE uuid' ) ? $this->uuid_row : $this->source_row; }
	}
	$wpdb = new Person_DB();
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'people' => 'people' ); } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-person-match-planner.php';
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
	require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
	require dirname( __DIR__ ) . '/src/archives/class-person-plan-batch.php';
	$record = array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'source_plugin' => 'mannschaft', 'source_id' => 7, 'first_name' => 'Max', 'last_name' => 'Muster', 'job_title' => '', 'rank_title' => '', 'function_values' => '[]', 'education_values' => '[]', 'lehrgang_values' => '[]', 'profile_status' => 'active', 'source_hash' => '', 'last_synced_at' => null, 'created_at' => '2025-01-02 03:04:05', 'updated_at' => '2025-01-02 03:04:05' ) );
	$planner = new \FeuerEinsatz\Archives\Person_Match_Planner();
	$incomplete = $record; unset( $incomplete['data']['created_at'] ); $incomplete['data']['new_field'] = 'value';
	$error = $planner->plan_record( $incomplete );
	if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'created_at' ) || ! str_contains( $error->message, 'new_field' ) ) throw new \RuntimeException( 'Incomplete or unknown person fields were silently accepted.' );
	if ( 'create' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'New person was not planned.' );
	$wpdb->source_row = array( 'id' => 5, 'uuid' => '22345678-1234-4234-8234-123456789abc', 'first_name' => 'Andere', 'last_name' => 'Person' );
	if ( 'conflict_source_identity' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'External source collision was silently matched.' );
	$file = tempnam( sys_get_temp_dir(), 'feuer_people_' );
	$line = json_encode( $record ) . "\n";
	$zip = new \ZipArchive();
	$zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
	$zip->addFromString( 'records/people/000001.ndjson', $line );
	$zip->close();
	$zip->open( $file );
	$descriptor = array( 'kind' => 'people', 'path' => 'records/people/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $line ) );
	$batch = ( new \FeuerEinsatz\Archives\Person_Plan_Batch() )->plan( $zip, $descriptor );
	$descriptor['sha256'] = str_repeat( '0', 64 );
	$bad = ( new \FeuerEinsatz\Archives\Person_Plan_Batch() )->plan( $zip, $descriptor );
	$zip->close(); unlink( $file );
	if ( ! is_array( $batch ) || 'conflict_source_identity' !== $batch[0]['action'] || ! is_wp_error( $bad ) ) throw new \RuntimeException( 'Participant archive plan or integrity check failed.' );
	$wpdb->uuid_row = array_merge( array( 'id' => 6 ), $record['data'] );
	if ( 'skip_identical' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'Matching person was not recognized.' );
	$wpdb->uuid_row['last_name'] = 'Geändert';
	if ( 'conflict_local_change' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'Local person change was ignored.' );
	echo "Person match plan OK\n";
}
