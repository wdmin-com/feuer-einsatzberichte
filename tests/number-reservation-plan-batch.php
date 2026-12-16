<?php
namespace { define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
	class Fake_DB { public $posts = 'wp_posts'; public $last_error = ''; public function prepare( $query, ...$args ) { return $query; } public function get_var( $query ) { return $GLOBALS['live']; } public function get_results( $query, $format ) { return $GLOBALS['rows']; } }
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'report_numbers' => 'wp_numbers', 'reports' => 'wp_reports' ); } } }
namespace FeuerEinsatz\Archives { class Portable_Record_Reader { public function read_part( \ZipArchive $zip, array $descriptor ) { return $GLOBALS['records']; } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-deleted-number-plan.php';
	require dirname( __DIR__ ) . '/src/archives/class-number-reservation-plan-batch.php';
	$GLOBALS['wpdb'] = new Fake_DB(); $GLOBALS['live'] = null; $GLOBALS['rows'] = array();
	$uuid = '12345678-1234-4234-8234-123456789abc'; $data = array( 'number' => '42', 'source_post_id' => null, 'report_uuid' => $uuid, 'created_at' => '2025-11-03 12:34:56', 'status' => 'deleted' );
	$GLOBALS['records'] = array( array( 'source_id' => 42, 'uuid' => $uuid, 'data' => $data ) ); $zip = new ZipArchive(); $descriptor = array( 'kind' => 'number_reservations' ); $plan = new \FeuerEinsatz\Archives\Number_Reservation_Plan_Batch();
	$result = $plan->plan( $zip, $descriptor ); if ( is_wp_error( $result ) || 'create' !== $result[0]['action'] ) throw new RuntimeException( 'Deleted number planning failed.' );
	$GLOBALS['records'][0]['data']['status'] = 'active'; $GLOBALS['records'][0]['data']['source_post_id'] = '123';
	$result = $plan->plan( $zip, $descriptor ); if ( is_wp_error( $result ) || 'requires_report_mapping' !== $result[0]['action'] ) throw new RuntimeException( 'Active number planning failed.' );
	$GLOBALS['rows'] = array( array( 'number' => '42', 'report_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'post_id' => '8', 'created_at' => '2025-11-03 12:34:56' ) );
	$result = $plan->plan( $zip, $descriptor ); if ( is_wp_error( $result ) || 'conflict' !== $result[0]['action'] ) throw new RuntimeException( 'Conflicting number was accepted.' );
	$GLOBALS['records'][] = $GLOBALS['records'][0]; if ( ! is_wp_error( $plan->plan( $zip, $descriptor ) ) ) throw new RuntimeException( 'Duplicate number was accepted.' );
	echo "Reservation archive planning OK\n";
}
