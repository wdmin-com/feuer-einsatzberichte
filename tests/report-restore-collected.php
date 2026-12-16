<?php
namespace { define( 'ABSPATH', __DIR__ ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function current_user_can( string $cap ): bool { return $GLOBALS['allowed']; } }
namespace FeuerEinsatz\Archives {
	class Archive_Report_Media_Job { public static function completed( $uuid ) { return $GLOBALS['collection']; } }
	class Report_Restore_Validator { public function validate( array $record ) { return true; } }
	class Archive_Path_Policy { public static function existing_zip( $file ) { return $GLOBALS['archive']; } }
	class Report_Restore_With_Media { public function prepare( \ZipArchive $zip, $job, $record, $author, $photos ) { ++$GLOBALS['calls']; return array( 'report' => array( 'id' => 42 ), 'photos' => $photos ); } }
	class Assignment_Restore_Service { public function preview( $record, $uuid, $mapped = false ) { return true; } public function create( $record, $mapped = false ) { $GLOBALS['last_assignment'] = array( $record, $mapped ); return array( 'id' => 9, 'action' => 'created' ); } }
	class Person_Restore_Service { public function preview( $record ) { return array( 'action' => 'create' ); } public function create( $record ) { return array( 'id' => 8, 'action' => 'created' ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-report-restore-collected.php';
	$GLOBALS['allowed'] = true; $GLOBALS['calls'] = 0; $GLOBALS['archive'] = tempnam( sys_get_temp_dir(), 'feuer_collected_' );
	$zip = new ZipArchive(); $zip->open( $GLOBALS['archive'], ZipArchive::OVERWRITE ); $zip->addFromString( 'test.txt', 'synthetic' ); $zip->close();
	$GLOBALS['collection'] = array( 'archive_file' => 'test.zip', 'archive_sha256' => hash_file( 'sha256', $GLOBALS['archive'] ), 'report' => array( 'uuid' => '12345678-1234-4234-8234-123456789abc' ), 'records' => array(), 'assignments' => array( array( 'data' => array( 'person_uuid' => '12345678-1234-4234-8234-123456789abc' ) ) ), 'people' => array( array( 'uuid' => '12345678-1234-4234-8234-123456789abc' ) ) );
	$restore = new \FeuerEinsatz\Archives\Report_Restore_Collected(); $result = $restore->prepare( 'job', 1 );
	if ( is_wp_error( $result ) || 42 !== $result['report']['id'] || 9 !== $result['assignments'][0]['id'] || 1 !== $GLOBALS['calls'] ) throw new RuntimeException( 'Completed collection was not restored.' );
	$source = '12345678-1234-4234-8234-123456789abc'; $target = '22345678-1234-4234-8234-123456789abc'; $GLOBALS['collection']['people'][0]['data']['source_plugin'] = 'mannschaft';
	if ( ! is_wp_error( $restore->prepare( 'job', 1 ) ) || 1 !== $GLOBALS['calls'] ) throw new RuntimeException( 'External participant was accepted without mapping.' );
	$mapped = $restore->prepare( 'job', 1, array( $source => $target ) );
	if ( is_wp_error( $mapped ) || $GLOBALS['last_assignment'][0]['data']['person_uuid'] !== $target || true !== $GLOBALS['last_assignment'][1] ) throw new RuntimeException( 'Explicit external participant mapping was not passed through.' );
	$GLOBALS['collection']['people'][] = array( 'uuid' => $target, 'data' => array( 'source_plugin' => 'local' ) );
	if ( ! is_wp_error( $restore->prepare( 'job', 1, array( $source => $target ) ) ) || 2 !== $GLOBALS['calls'] ) throw new RuntimeException( 'Mapping to another archived participant was accepted.' );
	$GLOBALS['collection']['archive_sha256'] = str_repeat( '0', 64 ); if ( ! is_wp_error( $restore->prepare( 'job', 1 ) ) || 2 !== $GLOBALS['calls'] ) throw new RuntimeException( 'Changed archive was accepted.' );
	$GLOBALS['allowed'] = false; if ( ! is_wp_error( $restore->prepare( 'job', 1 ) ) ) throw new RuntimeException( 'Unauthorized restore accepted.' );
	unlink( $GLOBALS['archive'] ); echo "Collected report preparation OK\n";
}
