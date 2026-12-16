<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $cap ): bool { return $GLOBALS['allowed']; }
	class Plan_DB {
		public string $last_error = ''; public $value = null;
		public function prepare( string $sql, ...$args ): string { $GLOBALS['query_args'] = $args; return $sql; }
		public function get_var( string $sql ) { return $this->value; }
	}
	$wpdb = new Plan_DB(); $allowed = true;
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'jobs' => 'jobs' ); } } }
namespace {
	require dirname( __DIR__ ) . '/src/jobs/class-job-repository.php';
	$id = '12345678-1234-4234-8234-123456789abc';
	$wpdb->value = json_encode( array( 'plan' => array( 'archive_sha256' => str_repeat( 'a', 64 ), 'offset' => 100 ) ) );
	$repository = new \FeuerEinsatz\Jobs\Job_Repository();
	$plan = $repository->completed_archive_plan( $id );
	if ( ! is_array( $plan ) || 100 !== $plan['offset'] || array( $id, 'archive_plan', 'completed', 'plan_ready' ) !== $query_args ) throw new \RuntimeException( 'Completed plan not restricted correctly.' );
	$allowed = false;
	if ( ! is_wp_error( $repository->completed_archive_plan( $id ) ) ) throw new \RuntimeException( 'Unprivileged plan access allowed.' );
	$allowed = true; $wpdb->value = '{bad';
	if ( ! is_wp_error( $repository->completed_archive_plan( $id ) ) ) throw new \RuntimeException( 'Invalid checkpoint accepted.' );
	echo "Archive plan access OK\n";
}
