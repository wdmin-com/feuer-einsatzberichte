<?php
/** The writer publishes only an inspected, intact ZIP. */
define( 'ABSPATH', __DIR__ . '/fixtures/' );
define( 'FEUER_EINSATZ_VERSION', '3.5.0' );
$private_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_portable_writer_' . getmypid();
mkdir( $private_root );
define( 'FEUER_EINSATZ_PRIVATE_DIR', $private_root );
unset( $_SERVER['DOCUMENT_ROOT'] );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability ): bool { return true; }
function wp_upload_dir( $time = null, bool $create = false ): array { return array( 'basedir' => ABSPATH, 'error' => false ); }
function sanitize_text_field( string $text ): string { return $text; }
function wp_unslash( string $text ): string { return $text; }
function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . DIRECTORY_SEPARATOR; }
function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function wp_json_encode( $value, int $options = 0 ): string { return json_encode( $value, $options ); }
require dirname( __DIR__ ) . '/src/media/class-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-archive-inspector.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-archive-writer.php';
$archive_root = \FeuerEinsatz\Archives\Archive_Path_Policy::root();
if ( is_wp_error( $archive_root ) ) throw new RuntimeException( $archive_root->message );
$work = $archive_root . DIRECTORY_SEPARATOR . 'work';
mkdir( $work );
$record = $work . DIRECTORY_SEPARATOR . 'report.ndjson';
$media = $work . DIRECTORY_SEPARATOR . 'photo.jpg';
$reservation = $work . DIRECTORY_SEPARATOR . 'reservation.ndjson';
file_put_contents( $record, json_encode( array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'title' => 'Einsatz' ) ) ) . "\n" );
file_put_contents( $media, 'photo' );
file_put_contents( $reservation, json_encode( array( 'source_id' => 42, 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'number' => '42', 'source_post_id' => null, 'report_uuid' => '12345678-1234-4234-8234-123456789abc', 'created_at' => '2025-11-03 12:34:56', 'status' => 'deleted' ) ) ) . "\n" );
$parts = array(
	array( 'kind' => 'reports', 'path' => 'records/reports/000001.ndjson', 'source' => $record, 'count' => 1 ),
	array( 'kind' => 'media', 'path' => 'media/12345678-1234-4234-8234-123456789abc/photo.jpg', 'source' => $media ),
	array( 'kind' => 'number_reservations', 'path' => 'records/number_reservations/000001.ndjson', 'source' => $reservation, 'count' => 1 ),
);
$counts = array( 'reports' => 1, 'categories' => 0, 'people' => 0, 'assignments' => 0, 'organizations' => 0, 'media_records' => 0, 'settings' => 0, 'number_reservations' => 1, 'media_files' => 1 );
$result = ( new \FeuerEinsatz\Archives\Portable_Archive_Writer() )->package( $work, 'portable-test.zip', $parts, $counts );
if ( is_wp_error( $result ) ) throw new RuntimeException( $result->message );
if ( ! is_array( $result ) || 3 !== $result['parts'] || ! is_file( $result['file'] ) || ! hash_equals( hash_file( 'sha256', $result['file'] ), $result['sha256'] ) ) throw new RuntimeException( 'Portable package did not publish correctly.' );
$inspection = \FeuerEinsatz\Archives\Portable_Archive_Inspector::inspect( $result['file'] );
if ( is_wp_error( $inspection ) || 4 !== $inspection['format_version'] || 1 !== $inspection['counts']['number_reservations'] ) throw new RuntimeException( 'Version 4 reservation section was not checked.' );
$repeat = ( new \FeuerEinsatz\Archives\Portable_Archive_Writer() )->package( $work, 'portable-test.zip', $parts, $counts );
if ( ! is_wp_error( $repeat ) || ! str_contains( $repeat->code, 'exists' ) ) throw new RuntimeException( 'Existing portable archive was overwritten.' );
unlink( $result['file'] );
unlink( $record );
unlink( $media );
unlink( $reservation );
rmdir( $work );
rmdir( $archive_root );
rmdir( $private_root );
echo "Portable writer atomic ZIP OK\n";
