<?php
/** A queued export can package a valid archive without a logged-in Cron user. */
define( 'ABSPATH', __DIR__ );
define( 'FEUER_EINSATZ_VERSION', '0.1.0' );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability ): bool { return false; }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function wp_json_encode( $value, int $options = 0 ): string { return json_encode( $value, $options | JSON_THROW_ON_ERROR ); }
require dirname( __DIR__ ) . '/src/archives/class-portable-archive-inspector.php';
class Test_Archive_Path_Policy {
	public static function root(): string { return $GLOBALS['archive_root']; }
}
class_alias( Test_Archive_Path_Policy::class, 'FeuerEinsatz\\Archives\\Archive_Path_Policy' );
require dirname( __DIR__ ) . '/src/archives/class-portable-archive-writer.php';
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_writer_cron_' . getmypid();
$work = $root . DIRECTORY_SEPARATOR . 'work' . DIRECTORY_SEPARATOR . '12345678-1234-4234-8234-123456789abc';
if ( ! mkdir( $work, 0700, true ) ) throw new RuntimeException( 'Cannot create private test workspace.' );
$GLOBALS['archive_root'] = $root;
$record = $work . DIRECTORY_SEPARATOR . 'record.ndjson';
$uuid = '12345678-1234-4234-8234-123456789abc';
file_put_contents( $record, json_encode( array( 'source_id' => 1, 'uuid' => $uuid, 'data' => array( 'title' => 'Einsatz' ) ) ) . "\n" );
$counts = array( 'reports' => 1, 'categories' => 0, 'people' => 0, 'assignments' => 0, 'organizations' => 0, 'media_records' => 0, 'settings' => 0, 'number_reservations' => 0, 'media_files' => 0 );
$part = array( 'kind' => 'reports', 'path' => 'records/reports/000001.ndjson', 'source' => $record, 'count' => 1 );
$writer = new \FeuerEinsatz\Archives\Portable_Archive_Writer();
$denied = $writer->package( $work, 'denied.zip', array( $part ), $counts );
$lost = $writer->package_for_job( $work, 'lost.zip', array( $part ), $counts, static fn(): bool => false );
$result = $writer->package_for_job( $work, 'export.zip', array( $part ), $counts, static fn(): bool => true );
if ( ! $denied instanceof WP_Error || ! str_contains( $denied->code, 'forbidden' ) || ! $lost instanceof WP_Error || is_file( $root . DIRECTORY_SEPARATOR . 'lost.zip' ) || ! is_array( $result ) || 1 !== $result['inspection']['counts']['reports'] ) {
	throw new RuntimeException( 'Cron export was denied or direct packaging bypassed its permission check.' );
}
unlink( $result['file'] );
unlink( $record );
rmdir( $work );
rmdir( dirname( $work ) );
rmdir( $root );
echo "Archive writer Cron access OK\n";
