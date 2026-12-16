<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } }
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function __( string $text, string $domain ): string { return $text; }
	function esc_html__( string $text, string $domain ): string { return esc_html( $text ); }
	function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( string $url ): string { return esc_html( $url ); }
	function admin_url( string $path ): string { return 'https://example.test/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
}
namespace FeuerEinsatz\Jobs {
	class Job_Repository { public function failures() { return $GLOBALS['failures']; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/jobs/class-jobs-admin.php';
	$GLOBALS['allowed'] = true;
	$GLOBALS['failures'] = array( 'count' => 6, 'items' => array( array( 'uuid' => 'example', 'job_type' => 'archive_export', 'error_message' => "Erste Zeile <tag>\nZweite Zeile & mehr" ) ) );
	ob_start(); \FeuerEinsatz\Jobs\Jobs_Admin::failure_notice(); $output = ob_get_clean();
	if ( ! str_contains( $output, '6 Hintergrundaufgaben' ) || ! str_contains( $output, 'Erste Zeile &lt;tag&gt;' ) || ! str_contains( $output, 'Zweite Zeile &amp; mehr' ) || ! str_contains( $output, 'Alle Aufgaben' ) ) throw new \RuntimeException( 'Failure notice lost details or did not escape them.' );
	$GLOBALS['allowed'] = false;
	ob_start(); \FeuerEinsatz\Jobs\Jobs_Admin::failure_notice(); $output = ob_get_clean();
	if ( '' !== $output ) throw new \RuntimeException( 'Failure details shown to unauthorized user.' );
	$GLOBALS['allowed'] = true;
	$GLOBALS['failures'] = array( 'count' => 0, 'items' => array() );
	ob_start(); \FeuerEinsatz\Jobs\Jobs_Admin::failure_notice(); $output = ob_get_clean();
	if ( '' !== $output ) throw new \RuntimeException( 'Empty failure notice shown.' );
	echo "Job failure notices OK\n";
}
