<?php
namespace {
	define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $cap ): bool { return $GLOBALS['allowed']; }
	class Test_DB {
		public string $last_error = '';
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_row( string $query, string $format ): array { return $GLOBALS['catalog_row']; }
	}
	$wpdb = new Test_DB(); $allowed = true;
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'archives' => 'archives' ); } } }
namespace FeuerEinsatz\Jobs {
	class Job_Repository {
		public array $state = array(); public bool $lease = true; public string $finish_stage = '';
		public function create( string $type, int $total, array $state ) { $GLOBALS['queued'] = array( $type, $state ); return 'job'; }
		public function owned_checkpoint( string $uuid, string $token ) { return $this->lease ? $this->state : new \WP_Error( 'feuer_einsatz_job_lease_lost', 'Lease lost.' ); }
		public function checkpoint( string $uuid, string $token, string $stage, int $done, int $total, array $state ) { if ( ! $this->lease ) return new \WP_Error( 'feuer_einsatz_job_lease_lost', 'Lease lost.' ); $this->state = $state; return true; }
		public function yield_batch( string $uuid, string $token ) { return true; }
		public function finish( string $uuid, string $token, bool $success, string $stage ) { $this->finish_stage = $stage; return true; }
	}
}
namespace FeuerEinsatz\Archives {
	class Archive_Path_Policy { public static function existing_zip( string $file ) { return $file; } }
	class Archive_Plan_Coordinator {
		public function prepare( string $uuid, string $path ) { return array( 'archive_sha256' => $GLOBALS['hash'], 'index_sha256' => str_repeat( 'b', 64 ), 'offset' => 0 ); }
		public function next( string $uuid, string $path, array $plan, bool $verify_only = false ) { if ( $verify_only && ! empty( $GLOBALS['changed'] ) ) return new \WP_Error( 'plan_changed', 'Plan changed.' ); $plan['offset']++; $plan['done'] = $plan['offset'] > 1; return $plan; }
		public function check_references( string $uuid, string $path, array $plan, int $offset ) { return array( 'offset' => $offset + 1, 'done' => $offset > 0 ); }
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-plan-runner.php';
	$hash = str_repeat( 'a', 64 );
	$catalog_row = array( 'file_path' => 'archive.zip', 'status' => 'verified', 'format_version' => '3', 'sha256' => $hash );
	$id = '12345678-1234-4234-8234-123456789abc';
	if ( 'job' !== \FeuerEinsatz\Archives\Archive_Plan_Runner::queue( $id ) || 'archive_plan' !== $queued[0] ) throw new \RuntimeException( 'Plan not queued.' );
	$repo = new \FeuerEinsatz\Jobs\Job_Repository(); $repo->state = $queued[1];
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 0 !== $repo->state['plan']['offset'] ) throw new \RuntimeException( 'Plan not prepared.' );
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 1 !== $repo->state['pages'] ) throw new \RuntimeException( 'Plan page not checkpointed.' );
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 0 !== $repo->state['reference_offset'] || '' !== $repo->finish_stage ) throw new \RuntimeException( 'Reference pass not started.' );
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 1 !== $repo->state['reference_offset'] ) throw new \RuntimeException( 'Reference checkpoint missing.' );
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 0 !== $repo->state['verification_offset'] ) throw new \RuntimeException( 'Verification pass not started.' );
	$changed = true;
	if ( ! is_wp_error( \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) ) || 0 !== $repo->state['verification_offset'] ) throw new \RuntimeException( 'Changed plan was accepted or checkpoint advanced.' );
	$changed = false;
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 1 !== $repo->state['verification_offset'] ) throw new \RuntimeException( 'Verification checkpoint missing.' );
	if ( true !== \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) || 'plan_ready' !== $repo->finish_stage ) throw new \RuntimeException( 'Plan not finished.' );
	$repo->lease = false;
	if ( ! is_wp_error( \FeuerEinsatz\Archives\Archive_Plan_Runner::run_batch( $repo, 'job', 'token' ) ) ) throw new \RuntimeException( 'Lost lease accepted.' );
	$allowed = false;
	if ( ! is_wp_error( \FeuerEinsatz\Archives\Archive_Plan_Runner::queue( $id ) ) ) throw new \RuntimeException( 'Unprivileged queue accepted.' );
	echo "Archive plan job OK\n";
}
