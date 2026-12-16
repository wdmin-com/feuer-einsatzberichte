<?php
namespace { define( 'ABSPATH', __DIR__ ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function wp_json_encode( $v, int $flags = 0 ) { return json_encode( $v, $flags ); } function add_option( $key, $value, $deprecated = '', $autoload = false ) { if ( ! isset( $GLOBALS['options'][$key] ) ) $GLOBALS['options'][$key] = $value; } function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; } }
namespace FeuerEinsatz\Jobs { class Job_Repository { public array $state; public bool $finished = false; public function owned_checkpoint( $uuid, $token ) { return $this->state; } public function checkpoint( $uuid, $token, $stage, $done, $total, $state ) { $this->state = $state; return true; } public function yield_batch( $uuid, $token ) { return true; } public function finish( $uuid, $token, $success, $stage ) { $this->finished = $success && 'media_collection_ready' === $stage; return $this->finished; } } }
namespace FeuerEinsatz\Archives {
	class Archive_Path_Policy { public static function existing_zip( $name ) { return $GLOBALS['archive']; } }
	class Archive_Report_Media_Collector { public function start( $job, $path, $report ) { return array( 'archive_sha256' => hash_file( 'sha256', $path ), 'report_uuid' => $report, 'done' => false ); } public function next( $job, $path, $state ) { $state['done'] = true; $state['records'] = array( array( 'uuid' => 'photo' ) ); return $state; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-report-media-job.php';
	$GLOBALS['archive'] = tempnam( sys_get_temp_dir(), 'feuer_job_' ); file_put_contents( $GLOBALS['archive'], 'archive' );
	$report = '12345678-1234-4234-8234-123456789abc'; $repo = new \FeuerEinsatz\Jobs\Job_Repository(); $repo->state = array( 'archive_file' => 'test.zip', 'expected_sha256' => hash_file( 'sha256', $GLOBALS['archive'] ), 'report_uuid' => $report, 'pages' => 0 );
	for ( $i = 0; $i < 3; ++$i ) if ( is_wp_error( \FeuerEinsatz\Archives\Archive_Report_Media_Job::run_batch( $repo, 'job', 'token' ) ) ) throw new RuntimeException( 'Collection job failed.' );
	if ( ! $repo->finished || ! $repo->state['collection']['done'] || 1 !== count( $repo->state['collection']['records'] ) ) throw new RuntimeException( 'Collection job did not retain completed checkpoint.' );
	$repo->finished = false; file_put_contents( $GLOBALS['archive'], 'changed' ); if ( ! is_wp_error( \FeuerEinsatz\Archives\Archive_Report_Media_Job::run_batch( $repo, 'job', 'token' ) ) || $repo->finished ) throw new RuntimeException( 'Changed archive was accepted at completion.' );
	unlink( $GLOBALS['archive'] ); echo "Archive media collection job OK\n";
}
