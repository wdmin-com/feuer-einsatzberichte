<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	function wp_http_validate_url( string $url ) { return str_starts_with( $url, 'https://' ) ? $url : false; }
	function wp_parse_url( string $url ) { return parse_url( $url ); }
	function get_option( string $key, $default = null ) { return $GLOBALS['options'][ $key ] ?? $default; }
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
	require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
	require dirname( __DIR__ ) . '/src/archives/class-settings-plan-batch.php';
	require dirname( __DIR__ ) . '/src/ai/class-provider-request.php';
	$record = array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'public_station' => array(), 'include_pedestrian' => 1, 'organizations_enabled' => 1, 'nominatim_endpoint' => 'https://nominatim.openstreetmap.org/search', 'overpass_endpoint' => 'https://overpass-api.de/api/interpreter', 'map_provider' => 'osm', 'ai_settings' => array( 'enabled' => false, 'provider' => 'ollama', 'model' => '', 'ollama_base' => 'http://127.0.0.1:11434' ) ) );
	$line = json_encode( $record ) . "\n"; $file = tempnam( sys_get_temp_dir(), 'feuer_settings_' );
	$zip = new \ZipArchive(); $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/settings/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor = array( 'kind' => 'settings', 'path' => 'records/settings/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $line ) );
	$planner = new \FeuerEinsatz\Archives\Settings_Plan_Batch();
	$incomplete = $record; unset( $incomplete['data']['overpass_endpoint'] ); $incomplete['data']['unexpected_field'] = 'value';
	$error = $planner->plan_record( $incomplete );
	if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'overpass_endpoint' ) || ! str_contains( $error->message, 'unexpected_field' ) ) throw new \RuntimeException( 'Missing or unknown settings were silently accepted.' );
	if ( 'skip_identical' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Identical settings were not recognized.' );
	$GLOBALS['options']['feuer_einsatz_map_include_pedestrian'] = 0;
	$plan = $planner->plan( $zip, $descriptor );
	if ( 'conflict_settings' !== $plan[0]['action'] || 0 !== $plan[0]['changes']['include_pedestrian']['local'] ) throw new \RuntimeException( 'Settings change was not reported.' );
	$invalid = $record; $invalid['data']['ai_settings']['enabled'] = true;
	if ( ! is_wp_error( $planner->plan_record( $invalid ) ) ) throw new \RuntimeException( 'Enabled AI without a model was accepted.' );
	$invalid = $record; $invalid['data']['ai_settings']['model'] = str_repeat( 'x', 201 );
	if ( ! is_wp_error( $planner->plan_record( $invalid ) ) ) throw new \RuntimeException( 'Oversized AI model was accepted.' );
	$zip->close(); unlink( $file );
	echo "Settings archive plan OK\n";
}
