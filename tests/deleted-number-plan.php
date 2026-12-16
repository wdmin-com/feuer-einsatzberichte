<?php
namespace { define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function current_user_can( string $cap ): bool { return $GLOBALS['allowed']; }
	class Fake_DB { public $posts = 'wp_posts'; public $last_error = ''; public function prepare( $query, ...$args ) { return $query; } public function get_var( $query ) { return $GLOBALS['live']; } public function get_results( $query, $format ) { return $GLOBALS['rows']; } }
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'report_numbers' => 'wp_numbers', 'reports' => 'wp_reports' ); } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-deleted-number-plan.php';
	$GLOBALS['wpdb'] = new Fake_DB(); $GLOBALS['allowed'] = true; $GLOBALS['live'] = null; $GLOBALS['rows'] = array();
	$uuid = '12345678-1234-4234-8234-123456789abc'; $record = array( 'number' => '42', 'report_uuid' => $uuid, 'created_at' => '2025-11-03 12:34:56', 'status' => 'deleted' );
	$plan = new \FeuerEinsatz\Archives\Deleted_Number_Plan();
	if ( 'create' !== $plan->inspect( $record )['action'] ) throw new RuntimeException( 'Free number was not identified.' );
	$GLOBALS['rows'] = array( array( 'number' => '42', 'post_id' => null, 'report_uuid' => $uuid, 'created_at' => '2025-11-03 12:34:56' ) );
	if ( 'unchanged' !== $plan->inspect( $record )['action'] ) throw new RuntimeException( 'Existing reservation was not identified.' );
	$GLOBALS['rows'][0]['report_uuid'] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
	if ( 'conflict' !== $plan->inspect( $record )['action'] ) throw new RuntimeException( 'Number conflict was not identified.' );
	$GLOBALS['rows'] = array(); $GLOBALS['live'] = '123';
	if ( 'conflict' !== $plan->inspect( $record )['action'] ) throw new RuntimeException( 'Existing live UUID was not identified.' );
	$record['created_at'] = '2025-02-31 12:34:56'; if ( ! is_wp_error( $plan->inspect( $record ) ) ) throw new RuntimeException( 'Invalid date accepted.' );
	$GLOBALS['allowed'] = false; if ( ! is_wp_error( $plan->inspect( $record ) ) ) throw new RuntimeException( 'Unauthorized planning allowed.' );
	echo "Deleted number restore plan OK\n";
}
