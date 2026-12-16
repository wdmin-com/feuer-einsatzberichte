<?php
/** CLI commands share services, enforce permissions and preserve error details. */
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public function get_error_code(): string { return 'db_failure'; }
		public function get_error_messages(): array { return array( 'Database unavailable.', 'Check the connection.' ); }
	}
	class WP_CLI {
		public static function error( string $message ): void { throw new \RuntimeException( $message ); }
		public static function success( string $message ): void { $GLOBALS['success'] = $message; }
	}
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace WP_CLI\Utils {
	function format_items( string $format, array $rows, array $fields ): void { $GLOBALS['rows'] = $rows; }
}
namespace FeuerEinsatz\Archives {
	class Archive_Export_Runner { public static function queue(): string { $GLOBALS['queued'] = true; return 'export-id'; } }
	class Archive_Catalog {
		public function discover() { $GLOBALS['discovered'] = true; return ! empty( $GLOBALS['failure'] ) ? new \WP_Error() : 1; }
		public function recent(): array { return array( array( 'uuid' => 'archive' ) ); }
		public function verify( string $uuid ) { return 'archive' === $uuid ? array( 'format_version' => 3 ) : new \WP_Error(); }
	}
}
namespace FeuerEinsatz\Jobs {
	class Job_Repository { public function recent(): array { return array( array( 'uuid' => 'job' ) ); } public function status( string $uuid ): ?array { return 'job' === $uuid ? array( 'uuid' => $uuid, 'error_message' => 'Full error.' ) : null; } }
	class Job_Runner { public static function run_next(): bool { $GLOBALS['ran'] = true; return true; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/jobs/class-cli-command.php';
	$cli = new \FeuerEinsatz\Jobs\Cli_Command();
	$GLOBALS['allowed'] = false;
	try { $cli->archives( array(), array() ); throw new \LogicException( 'Access was allowed.' ); } catch ( \RuntimeException $error ) { if ( ! str_contains( $error->getMessage(), 'Administratorrechte' ) ) throw $error; }
	if ( ! empty( $GLOBALS['discovered'] ) ) throw new \RuntimeException( 'Unauthorized catalog access.' );
	$GLOBALS['allowed'] = true;
	$GLOBALS['failure'] = true;
	try { $cli->archives( array(), array() ); throw new \LogicException( 'Failure was hidden.' ); } catch ( \RuntimeException $error ) { if ( ! str_contains( $error->getMessage(), 'Database unavailable. Check the connection.' ) ) throw $error; }
	$GLOBALS['failure'] = false;
	$cli->archives( array(), array() );
	if ( 'archive' !== $GLOBALS['rows'][0]['uuid'] ) throw new \RuntimeException( 'Archive list missing.' );
	$cli->jobs( array(), array() );
	if ( 'job' !== $GLOBALS['rows'][0]['uuid'] ) throw new \RuntimeException( 'Job list missing.' );
	$cli->status( array( 'job' ), array() );
	if ( 'Full error.' !== $GLOBALS['rows'][0]['error_message'] ) throw new \RuntimeException( 'Job status error missing.' );
	try { $cli->status( array( 'missing' ), array() ); throw new \LogicException( 'Missing job was accepted.' ); } catch ( \RuntimeException $error ) { if ( ! str_contains( $error->getMessage(), 'nicht gefunden' ) ) throw $error; }
	$cli->run( array(), array() );
	if ( empty( $GLOBALS['ran'] ) || empty( $GLOBALS['success'] ) ) throw new \RuntimeException( 'Job runner was not called.' );
	$cli->export( array(), array() );
	if ( empty( $GLOBALS['queued'] ) || ! str_contains( $GLOBALS['success'], 'export-id' ) ) throw new \RuntimeException( 'Export was not queued or its ID was omitted.' );
	$cli->verify( array( 'archive' ), array() );
	if ( ! str_contains( $GLOBALS['success'], '3' ) ) throw new \RuntimeException( 'Archive verification result missing.' );
	try { $cli->verify( array( 'missing' ), array() ); throw new \LogicException( 'Archive verification failure was hidden.' ); } catch ( \RuntimeException $error ) { if ( ! str_contains( $error->getMessage(), 'Database unavailable.' ) ) throw $error; }
	echo "CLI permissions and errors OK\n";
}
