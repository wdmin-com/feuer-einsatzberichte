<?php
/** Immutable export batches survive retries without duplicate records. */
define( 'ABSPATH', __DIR__ . '/fixtures/' );
$private_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_part_store_' . getmypid();
mkdir( $private_root );
define( 'FEUER_EINSATZ_PRIVATE_DIR', $private_root );
unset( $_SERVER['DOCUMENT_ROOT'] );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
	public function get_error_message(): string { return $this->message; }
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_upload_dir( $time = null, bool $create = false ): array { return array( 'basedir' => ABSPATH, 'error' => false ); }
function sanitize_text_field( string $text ): string { return $text; }
function wp_unslash( string $text ): string { return $text; }
function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . DIRECTORY_SEPARATOR; }
function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function wp_json_encode( $value, int $options = 0 ): string { return json_encode( $value, $options ); }
function wp_convert_hr_to_bytes( string $value ): int { return -1; }
function add_option( string $name, $value, string $deprecated = '', $autoload = false ): bool { if ( array_key_exists( $name, $GLOBALS['options'] ?? array() ) ) return false; $GLOBALS['options'][$name] = $value; return true; }
function get_option( string $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
require dirname( __DIR__ ) . '/src/media/class-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-export-parts.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-plan-store.php';
$store = new \FeuerEinsatz\Archives\Archive_Part_Store();
$work = $store->work_directory( '12345678-1234-4234-8234-123456789abc' );
if ( is_wp_error( $work ) ) throw new RuntimeException( $work->message );
$plan_store = new \FeuerEinsatz\Archives\Archive_Plan_Store();
$plan_page = array( 'offset' => 100, 'done' => false, 'kind' => 'categories', 'decisions' => array( array( 'action' => 'create' ) ) );
$saved_plan = $plan_store->save( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0, $plan_page );
$retried_plan = $plan_store->save( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0, $plan_page );
if ( is_wp_error( $saved_plan ) || is_wp_error( $retried_plan ) || $saved_plan !== $retried_plan ) throw new RuntimeException( 'Plan page retry was not idempotent.' );
if ( ! is_wp_error( $plan_store->save( '12345678-1234-4234-8234-123456789abc', str_repeat( 'b', 64 ), 0, $plan_page ) ) ) throw new RuntimeException( 'Plan page from another archive was accepted.' );
if ( $plan_page !== $plan_store->read( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0 ) ) throw new RuntimeException( 'Plan page could not be read.' );
$seal_key = array_key_first( $GLOBALS['options'] ); $seal_value = $GLOBALS['options'][$seal_key];
unset( $GLOBALS['options'][$seal_key] );
if ( ! is_wp_error( $plan_store->save( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0, $plan_page, true ) ) || isset( $GLOBALS['options'][$seal_key] ) ) throw new RuntimeException( 'Missing verification seal recreated.' );
$GLOBALS['options'][$seal_key] = $seal_value;
$GLOBALS['options'][$seal_key] = str_repeat( '0', 129 );
if ( ! is_wp_error( $plan_store->save( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0, $plan_page ) ) ) throw new RuntimeException( 'Conflicting database seal accepted on retry.' );
$GLOBALS['options'][$seal_key] = $seal_value;
if ( ! is_wp_error( $plan_store->read( '12345678-1234-4234-8234-123456789abc', str_repeat( 'b', 64 ), 0 ) ) || ! is_wp_error( $plan_store->read( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 3 ) ) ) throw new RuntimeException( 'Incorrect archive or offset accepted.' );
if ( true !== is_wp_error( $plan_store->save( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 3, $plan_page, true ) ) ) throw new RuntimeException( 'Missing verification page recreated.' );
$changed_page = $plan_page; $changed_page['decisions'][0]['action'] = 'overwrite';
file_put_contents( $saved_plan['path'], json_encode( array( 'archive_sha256' => str_repeat( 'a', 64 ), 'start_offset' => 0, 'page' => $changed_page ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
if ( ! is_wp_error( $plan_store->read( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0 ) ) ) throw new RuntimeException( 'Modified valid plan page accepted.' );
file_put_contents( $saved_plan['path'], '{invalid' );
if ( ! is_wp_error( $plan_store->read( '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ), 0 ) ) ) throw new RuntimeException( 'Corrupt plan page accepted.' );
unlink( $saved_plan['path'] ); rmdir( dirname( $saved_plan['path'] ) );
$records = array(
	array( 'source_id' => 1, 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'title' => 'Eins' ) ),
	array( 'source_id' => 2, 'uuid' => '12345678-1234-4234-8234-123456789abd', 'data' => array( 'title' => 'Zwei' ) ),
);
$first = $store->write_records( $work, 'reports', 1, $records );
$retry = $store->write_records( $work, 'reports', 1, $records );
if ( is_wp_error( $first ) || is_wp_error( $retry ) || 2 !== $first['count'] || 2 !== $retry['last_source_id'] || $first['sha256'] !== $retry['sha256'] ) throw new RuntimeException( 'Export batch changed after retry.' );
$changed = $store->write_records( $work, 'reports', 1, array( array( 'source_id' => 3, 'uuid' => '12345678-1234-4234-8234-123456789abe', 'data' => array() ) ) );
if ( ! is_wp_error( $changed ) || ! str_contains( $changed->code, 'retry_source_changed' ) ) throw new RuntimeException( 'Changed source was accepted on retry.' );
$missing = $store->write_records( $work, 'reports', 2, $records, true );
if ( ! is_wp_error( $missing ) || is_file( $work . DIRECTORY_SEPARATOR . 'records' . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . '000002.ndjson' ) ) throw new RuntimeException( 'Missing verification part was recreated.' );
$invalid = $store->write_records( $work, 'reports', 2, array( $records[1], $records[0] ) );
if ( ! is_wp_error( $invalid ) || is_file( $work . DIRECTORY_SEPARATOR . 'records' . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . '000002.ndjson' ) ) throw new RuntimeException( 'Unsorted batch was published.' );
$duplicate = $records;
$duplicate[1]['uuid'] = strtoupper( $duplicate[0]['uuid'] );
if ( ! is_wp_error( $store->write_records( $work, 'reports', 2, $duplicate ) ) ) throw new RuntimeException( 'Duplicate UUID was accepted.' );
$listed = iterator_to_array( ( new \FeuerEinsatz\Archives\Archive_Export_Parts() )->all( $work ) );
if ( 1 !== count( $listed ) || $first['sha256'] !== $listed[0]['sha256'] ) throw new RuntimeException( 'Prepared export part was not enumerated.' );
$corrupt = $records;
$corrupt[1]['uuid'] = $corrupt[0]['uuid'];
file_put_contents( $first['source'], json_encode( $corrupt[0] ) . "\n" . json_encode( $corrupt[1] ) . "\n" );
$corrupt_result = $store->existing_records( $work, 'reports', 1 );
if ( ! is_wp_error( $corrupt_result ) || ! str_contains( $corrupt_result->code, 'duplicate_uuid' ) ) throw new RuntimeException( 'Duplicate UUID in a saved part was accepted or not identified.' );
$record_dir = $work . DIRECTORY_SEPARATOR . 'records' . DIRECTORY_SEPARATOR . 'reports';
unlink( $first['source'] );
rmdir( $record_dir );
rmdir( dirname( $record_dir ) );
rmdir( $work );
rmdir( dirname( $work ) );
rmdir( dirname( dirname( $work ) ) );
rmdir( $private_root );
echo "Immutable archive parts OK\n";
