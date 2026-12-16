<?php
namespace { define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function current_user_can( string $cap ): bool { return $GLOBALS['allowed']; }
	class Fake_DB { public $posts = 'wp_posts'; public $last_error = ''; public function prepare( $query, ...$args ) { return $query; } public function get_results( $query, $format ) { return $GLOBALS['rows']; } public function get_var( $query ) { return (string) count( $GLOBALS['rows'] ); } }
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'report_numbers' => 'wp_numbers', 'reports' => 'wp_reports' ); } } }
namespace FeuerEinsatz\Reports { class Report_Type { const NAME = 'feuer_einsatz'; } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-report-number-reservations-source.php';
	$GLOBALS['wpdb'] = new Fake_DB(); $GLOBALS['allowed'] = true;
	$uuid = '12345678-1234-4234-8234-123456789abc';
	$active = array( 'number' => '42', 'post_id' => '24', 'report_uuid' => $uuid, 'created_at' => '2025-11-03 12:34:56', 'live_post_id' => '24', 'post_type' => 'feuer_einsatz', 'live_uuid' => $uuid );
	$deleted = array( 'number' => '43', 'post_id' => '25', 'report_uuid' => $uuid, 'created_at' => '2025-11-03 12:34:56', 'live_post_id' => null, 'post_type' => null, 'live_uuid' => $uuid );
	$GLOBALS['rows'] = array( $active, $deleted ); $source = new \FeuerEinsatz\Archives\Report_Number_Reservations_Source(); $result = $source->batch( '0' );
	if ( 2 !== $source->count() || is_wp_error( $result ) || 'active' !== $result[0]['status'] || 'deleted' !== $result[1]['status'] ) throw new RuntimeException( 'Active/deleted number count or classification failed.' );
	$GLOBALS['rows'][1]['live_uuid'] = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
	if ( ! is_wp_error( $source->batch( '0' ) ) ) throw new RuntimeException( 'Mismatched orphan identity accepted.' );
	$GLOBALS['rows'] = array( $active ); $GLOBALS['rows'][0]['post_type'] = 'post';
	if ( ! is_wp_error( $source->batch( '0' ) ) || ! is_wp_error( $source->batch( '18446744073709551616' ) ) ) throw new RuntimeException( 'Conflict or out-of-range cursor accepted.' );
	$GLOBALS['allowed'] = false; if ( ! is_wp_error( $source->batch( '0' ) ) ) throw new RuntimeException( 'Unauthorized access accepted.' );
	echo "Report number reservations source OK\n";
}
