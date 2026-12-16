<?php
/** Archive jobs retain their source inventory before the first worker claim. */
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
class Job_Create_DB {
	public string $prefix = 'wp_';
	public array $inserted = array();
	public int $result = 1;
	public function insert( string $table, array $row ): int { $this->inserted = $row; return $this->result; }
}
$wpdb = new Job_Create_DB();
function __( string $text, string $domain ): string { return $text; }
function wp_generate_uuid4(): string { return '12345678-1234-4234-8234-123456789abc'; }
function current_time( string $format, bool $gmt ): string { return '2026-12-03 10:00:00'; }
function wp_json_encode( $value ): string { return json_encode( $value ); }
require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';
require dirname( __DIR__ ) . '/src/jobs/class-job-repository.php';
$repo = new \FeuerEinsatz\Jobs\Job_Repository();
$uuid = $repo->create( 'archive_export', 9, array( 'expected' => array( 'reports' => 1 ), 'done' => 0 ) );
if ( '12345678-1234-4234-8234-123456789abc' !== $uuid || 'archive_export' !== $wpdb->inserted['job_type'] || 9 !== $wpdb->inserted['progress_total'] || array( 'expected' => array( 'reports' => 1 ), 'done' => 0 ) !== json_decode( $wpdb->inserted['checkpoint'], true ) ) throw new RuntimeException( 'Export inventory checkpoint was not saved.' );
$wpdb->result = 0;
if ( ! $repo->create( 'archive_export', 0 ) instanceof WP_Error ) throw new RuntimeException( 'An uninserted job was reported as created.' );
echo "Job initial checkpoint OK\n";
