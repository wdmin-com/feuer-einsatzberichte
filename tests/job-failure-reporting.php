<?php
/** Checks that failures are preserved and a lost lease never changes job state. */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error {
		private array $messages;
		public function __construct( private string $code, string $message ) { $this->messages = array( $message ); }
		public function get_error_code(): string { return $this->code; }
		public function get_error_messages(): array { return $this->messages; }
		public function add( string $code, string $message ): void { $this->messages[] = $message; }
	}
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	class Test_Job_DB {
		public string $last_error = '';
		public function prepare( string $sql, ...$args ): string { return $sql; }
		public function get_row( string $sql, string $format ): array { return array( 'uuid' => 'job', 'job_type' => 'archive_export' ); }
	}
	$wpdb = new Test_Job_DB();
}
namespace FeuerEinsatz\Infrastructure {
	class Schema { public static function table_names(): array { return array( 'jobs' => 'jobs' ); } }
}
namespace FeuerEinsatz\Jobs {
	class Job_Repository {
		public function mark_expired_interrupted(): bool { return true; }
		public function claim( string $uuid ): string { return 'token'; }
		public function finish( string $uuid, string $token, bool $success, string $stage, string $message ) {
			$GLOBALS['finished'] = array( $success, $stage, $message );
			return ! empty( $GLOBALS['finish_fails'] ) ? new \WP_Error( 'db_failed', 'Database write failed.' ) : true;
		}
	}
}
namespace FeuerEinsatz\Archives {
	class Archive_Export_Runner {
		public static function run_batch( $repository, string $uuid, string $token ) {
			if ( 'exception' === $GLOBALS['case'] ) throw new \RuntimeException( 'Storage unavailable.' );
			return new \WP_Error( $GLOBALS['case'], 'Original failure.' );
		}
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/jobs/class-job-runner.php';
	$GLOBALS['case'] = str_repeat( 'long_error_', 8 );
	$result = \FeuerEinsatz\Jobs\Job_Runner::run_next();
	if ( ! is_wp_error( $result ) || 'job_failed' !== $GLOBALS['finished'][1] || ! str_contains( $GLOBALS['finished'][2], $GLOBALS['case'] ) ) throw new \RuntimeException( 'Long error code was lost.' );
	$GLOBALS['case'] = 'feuer_einsatz_job_lease_lost';
	unset( $GLOBALS['finished'] );
	\FeuerEinsatz\Jobs\Job_Runner::run_next();
	if ( isset( $GLOBALS['finished'] ) ) throw new \RuntimeException( 'Lost lease changed job state.' );
	$GLOBALS['case'] = 'exception';
	$GLOBALS['finish_fails'] = true;
	$result = \FeuerEinsatz\Jobs\Job_Runner::run_next();
	if ( ! str_contains( implode( ' ', $result->get_error_messages() ), 'Storage unavailable.' ) || ! str_contains( implode( ' ', $result->get_error_messages() ), 'Database write failed.' ) ) throw new \RuntimeException( 'Failure details were lost.' );
	echo "Job failure reporting OK\n";
}
