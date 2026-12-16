<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function esc_url_raw( string $url, array $protocols ): string { return preg_match( '#^https?://#', $url ) ? $url : ''; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	class Org_DB {
		public string $last_error = '';
		public $row = null;
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_row( string $query, string $mode ) { return $this->row; }
	}
	$wpdb = new Org_DB();
}
namespace FeuerEinsatz\Infrastructure {
	class Schema { public static function table_names(): array { return array( 'organizations' => 'organizations' ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-organization-match-planner.php';
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
	require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
	require dirname( __DIR__ ) . '/src/archives/class-organization-plan-batch.php';
	$uuid = '12345678-1234-4234-8234-123456789abc';
	$data = array( 'name' => 'Polizei', 'color' => '#123456', 'post_link' => '', 'is_archived' => 0, 'sort_order' => 2, 'created_at' => '2025-01-02 03:04:05', 'updated_at' => '2025-02-03 04:05:06' );
	$record = array( 'uuid' => $uuid, 'data' => $data );
	$planner = new \FeuerEinsatz\Archives\Organization_Match_Planner();
	$incomplete = $record; unset( $incomplete['data']['created_at'] ); $incomplete['data']['new_field'] = 'value';
	$error = $planner->plan_record( $incomplete );
	if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'created_at' ) || ! str_contains( $error->message, 'new_field' ) ) throw new \RuntimeException( 'Incomplete or unknown organization fields were silently accepted.' );
	if ( 'create' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'New organization was not planned for creation.' );
	$wpdb->row = array_merge( array( 'id' => 4, 'uuid' => $uuid ), $data );
	if ( 'skip_identical' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'Identical organization was not detected.' );
	$record['data']['created_at'] = '2025-01-02 03:04:05';
	$record['data']['updated_at'] = '2025-02-03 04:05:06';
	$wpdb->row['created_at'] = '2025-01-02 03:04:05'; $wpdb->row['updated_at'] = '2025-02-04 04:05:06';
	if ( 'conflict_local_change' !== $planner->plan_record( $record )['action'] ) throw new \RuntimeException( 'Timestamp change was ignored.' );
	$wpdb->row['updated_at'] = $record['data']['updated_at'];
	$wpdb->row['name'] = 'Lokal geändert';
	$conflict = $planner->plan_record( $record );
	if ( 'conflict_local_change' !== $conflict['action'] || 'Lokal geändert' !== $conflict['local']['name'] ) throw new \RuntimeException( 'Local organization change was not reported.' );
	$file = tempnam( sys_get_temp_dir(), 'feuer_org_' );
	$line = json_encode( $record ) . "\n";
	$zip = new \ZipArchive();
	$zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
	$zip->addFromString( 'records/organizations/000001.ndjson', $line );
	$zip->close();
	$zip->open( $file );
	$descriptor = array( 'kind' => 'organizations', 'path' => 'records/organizations/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $line ) );
	$batch = ( new \FeuerEinsatz\Archives\Organization_Plan_Batch() )->plan( $zip, $descriptor );
	$descriptor['sha256'] = str_repeat( '0', 64 );
	$bad = ( new \FeuerEinsatz\Archives\Organization_Plan_Batch() )->plan( $zip, $descriptor );
	$zip->close();
	unlink( $file );
	if ( ! is_array( $batch ) || 'conflict_local_change' !== $batch[0]['action'] || 'Polizei' !== $batch[0]['source']['name'] || ! is_wp_error( $bad ) ) throw new \RuntimeException( 'Organization ZIP plan or integrity check failed.' );
	$record['data']['color'] = 'wrong';
	if ( ! $planner->plan_record( $record ) instanceof \WP_Error ) throw new \RuntimeException( 'Invalid organization was accepted.' );
	$record['data'] = $data;
	$record['data']['post_link'] = 'javascript:alert(1)';
	if ( ! $planner->plan_record( $record ) instanceof \WP_Error ) throw new \RuntimeException( 'Invalid organization link was accepted.' );
	$record['data'] = $data;
	$record['data']['post_link'] = 'https://example.org/' . str_repeat( 'a', 256 );
	if ( ! $planner->plan_record( $record ) instanceof \WP_Error ) throw new \RuntimeException( 'Oversized organization link accepted.' );
	$record['data'] = $data;
	$record['data']['sort_order'] = 100001;
	if ( ! $planner->plan_record( $record ) instanceof \WP_Error ) throw new \RuntimeException( 'Invalid organization ordering was accepted.' );
	echo "Organization match plan OK\n";
}
