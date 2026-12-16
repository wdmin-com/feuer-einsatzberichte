<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); }
	function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
}
namespace FeuerEinsatz\Archives {
	class Archive_Part_Store { public const KINDS = array( 'reports', 'categories', 'organizations', 'people', 'assignments', 'media_records', 'settings', 'number_reservations' ); public function work_directory( string $uuid ) { return $GLOBALS['work']; } }
	class Portable_Record_Reader { public function read_part( \ZipArchive $zip, array $descriptor ) { return $GLOBALS['records']; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-plan-identities.php';
	require dirname( __DIR__ ) . '/src/archives/class-archive-reference-page.php';
	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_ids_' . bin2hex( random_bytes( 8 ) ); mkdir( $work );
	$id = '12345678-1234-4234-8234-123456789abc'; $sha = str_repeat( 'a', 64 );
	$page = array( 'kind' => 'reports', 'decisions' => array( array( 'uuid' => $id ) ) );
	$store = new \FeuerEinsatz\Archives\Archive_Plan_Identities();
	if ( true !== $store->record( 'job', $sha, 0, $page ) || true !== $store->record( 'job', $sha, 0, $page ) ) throw new \RuntimeException( 'Initial reservation or retry failed.' );
	if ( ! is_wp_error( $store->record( 'job', $sha, 50, $page ) ) ) throw new \RuntimeException( 'Cross-page duplicate accepted.' );
	$settings = array( 'kind' => 'settings', 'decisions' => array( array( 'uuid' => $id ) ) );
	if ( true !== $store->record( 'job', $sha, 70, $settings ) ) throw new \RuntimeException( 'Separate kind rejected.' );
	$settings['decisions'][0]['uuid'] = '22345678-1234-4234-8234-123456789abc';
	if ( ! is_wp_error( $store->record( 'job', $sha, 90, $settings ) ) ) throw new \RuntimeException( 'Multiple settings records accepted.' );
	if ( true !== $store->contains( 'job', $sha, 'reports', $id ) || false !== $store->contains( 'job', $sha, 'people', $id ) ) throw new \RuntimeException( 'Identity lookup failed.' );
	$records = array( array( 'uuid' => '32345678-1234-4234-8234-123456789abc', 'data' => array( 'report_uuid' => $id, 'person_uuid' => $id ) ) );
	$checker = new \FeuerEinsatz\Archives\Archive_Reference_Page(); $zip = new \ZipArchive();
	$missing = $checker->check( $zip, array( 'kind' => 'assignments' ), 'job', $sha );
	if ( ! is_wp_error( $missing ) || 'feuer_einsatz_archive_reference_missing' !== $missing->code ) throw new \RuntimeException( 'Missing participant accepted.' );
	if ( true !== $store->record( 'job', $sha, 100, array( 'kind' => 'people', 'decisions' => array( array( 'uuid' => $id ) ) ) ) ) throw new \RuntimeException( 'Participant reservation failed.' );
	if ( true !== $checker->check( $zip, array( 'kind' => 'assignments' ), 'job', $sha ) ) throw new \RuntimeException( 'Valid references rejected.' );
	$assignment = array( 'kind' => 'assignments', 'decisions' => array( array( 'uuid' => $id, 'source' => array( 'report_uuid' => $id, 'person_uuid' => $id ) ) ) );
	if ( true !== $store->record( 'job', $sha, 120, $assignment ) || true !== $store->record( 'job', $sha, 120, $assignment ) ) throw new \RuntimeException( 'Assignment reservation or retry failed.' );
	$assignment['decisions'][0]['uuid'] = '42345678-1234-4234-8234-123456789abc';
	$duplicate = $store->record( 'job', $sha, 150, $assignment );
	if ( ! is_wp_error( $duplicate ) || 'feuer_einsatz_archive_plan_duplicate_assignment' !== $duplicate->code || ! str_contains( $duplicate->message, $id ) ) throw new \RuntimeException( 'Cross-page duplicate assignment accepted.' );
	$records = array( array( 'uuid' => $id, 'data' => array( 'category_uuids' => array( $id, strtoupper( $id ) ), 'organization_uuids' => array() ) ) );
	$duplicate = $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha );
	if ( ! is_wp_error( $duplicate ) || 'feuer_einsatz_archive_reference_duplicate' !== $duplicate->code ) throw new \RuntimeException( 'Duplicate report category accepted.' );
	$original = 'media/' . $id . '/original.png'; $public = 'media/' . $id . '/public.jpg';
	$photo = array( 'kind' => 'media_records', 'decisions' => array( array( 'uuid' => $id, 'source' => array( 'original_file' => $original, 'public_file' => $public ) ) ) );
	if ( true !== $store->record( 'job', $sha, 200, $photo ) ) throw new \RuntimeException( 'Photo references not indexed.' );
	if ( true !== $checker->check( $zip, array( 'kind' => 'media', 'path' => $original ), 'job', $sha ) || true !== $checker->check( $zip, array( 'kind' => 'media', 'path' => $public ), 'job', $sha ) ) throw new \RuntimeException( 'Referenced photo rejected.' );
	$orphan = $checker->check( $zip, array( 'kind' => 'media', 'path' => 'media/' . $id . '/original.jpg' ), 'job', $sha );
	if ( ! is_wp_error( $orphan ) || 'feuer_einsatz_archive_reference_media_orphan' !== $orphan->code ) throw new \RuntimeException( 'Unreferenced photo accepted.' );
	$second = '52345678-1234-4234-8234-123456789abc'; $root = '62345678-1234-4234-8234-123456789abc';
	$categories = array( 'kind' => 'categories', 'decisions' => array( array( 'uuid' => $id, 'source_parent_uuid' => $second ), array( 'uuid' => $second, 'source_parent_uuid' => $id ), array( 'uuid' => $root, 'source_parent_uuid' => '' ) ) );
	if ( true !== $store->record( 'job', $sha, 300, $categories ) || '' !== $store->category_parent( 'job', $sha, $root ) ) throw new \RuntimeException( 'Category hierarchy not indexed.' );
	$records = array( array( 'uuid' => $id, 'data' => array( 'parent_uuid' => $second ) ) );
	$cycle = $checker->check( $zip, array( 'kind' => 'categories' ), 'job', $sha );
	if ( ! is_wp_error( $cycle ) || 'feuer_einsatz_archive_reference_category_cycle' !== $cycle->code ) throw new \RuntimeException( 'Category cycle accepted.' );
	$records = array( array( 'uuid' => $root, 'data' => array( 'parent_uuid' => '' ) ) );
	if ( true !== $checker->check( $zip, array( 'kind' => 'categories' ), 'job', $sha ) ) throw new \RuntimeException( 'Root category rejected.' );
	$date = '2025-11-03 12:34:56'; $number = '42';
	$reservation = array( 'kind' => 'number_reservations', 'decisions' => array( array( 'uuid' => $id, 'number' => $number, 'source' => array( 'created_at' => $date, 'status' => 'active', 'source_post_id' => '123' ) ) ) );
	if ( true !== $store->record( 'job', $sha, 400, $reservation ) ) throw new \RuntimeException( 'Number reservation not indexed.' );
	$records = array( array( 'source_id' => 123, 'uuid' => $id, 'data' => array( 'wordpress_meta' => array(), 'category_uuids' => array(), 'organization_uuids' => array(), 'report_number' => array( 'number' => $number, 'report_uuid' => $id, 'created_at' => $date ) ) ) );
	if ( true !== $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) throw new \RuntimeException( 'Matching report number rejected.' );
	$records[0]['data']['wordpress_meta'] = array( array( 'meta_key' => '_thumbnail_id', 'meta_value' => '9' ) );
	if ( ! is_wp_error( $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) ) throw new \RuntimeException( 'Missing archived attachment accepted.' );
	$photo2 = array( 'kind' => 'media_records', 'decisions' => array( array( 'uuid' => $second, 'source' => array( 'report_uuid' => $id, 'attachment' => array( 'source_id' => 9 ), 'original_file' => 'media/' . $second . '/original.jpg', 'public_file' => 'media/' . $second . '/public.jpg' ) ) ) );
	if ( true !== $store->record( 'job', $sha, 410, $photo2 ) || true !== $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) throw new \RuntimeException( 'Matching archived attachment rejected.' );
	$records[0]['data']['wordpress_meta'][0] = array( 'meta_key' => '_feu_einsatz_gallery', 'meta_value' => serialize( array( 9, 10 ) ) );
	if ( ! is_wp_error( $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) ) throw new \RuntimeException( 'Gallery with a missing attachment accepted.' );
	$records[0]['data']['wordpress_meta'][0]['meta_value'] = serialize( array( 9 ) );
	if ( true !== $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) throw new \RuntimeException( 'Valid archived gallery rejected.' );
	$records[0]['data']['wordpress_meta'] = array();
	$records[0]['data']['report_number']['number'] = '43'; if ( ! is_wp_error( $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) ) throw new \RuntimeException( 'Mismatched report number accepted.' );
	$records[0]['data']['report_number']['number'] = $number; $records[0]['source_id'] = 124; if ( ! is_wp_error( $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) ) throw new \RuntimeException( 'Mismatched source post ID accepted.' );
	$records[0]['data']['report_number'] = null; if ( ! is_wp_error( $checker->check( $zip, array( 'kind' => 'reports' ), 'job', $sha, true ) ) ) throw new \RuntimeException( 'Orphan reservation accepted.' );
	$reservation['decisions'][0]['uuid'] = $second; if ( ! is_wp_error( $store->record( 'job', $sha, 500, $reservation ) ) ) throw new \RuntimeException( 'Duplicate number across parts accepted.' );
	foreach ( array( $id, 'number-' . hash( 'sha256', $number ), 'match-' . hash( 'sha256', $id . ':' . $number . ':' . $date . ':123' ) ) as $key ) unlink( $work . '/identities/number_reservations/' . $key );
	if ( is_file( $work . '/identities/number_reservations/' . $second ) ) unlink( $work . '/identities/number_reservations/' . $second );
	rmdir( $work . '/identities/number_reservations' );
	foreach ( array( $second, 'file-' . hash( 'sha256', 'media/' . $second . '/original.jpg' ), 'file-' . hash( 'sha256', 'media/' . $second . '/public.jpg' ), 'attachment-' . hash( 'sha256', '9' ), 'attachment-report-' . hash( 'sha256', $id . ':9' ) ) as $key ) unlink( $work . '/identities/media_records/' . $key );
	foreach ( array( 'reports/' . $id, 'people/' . $id, 'settings/' . $id, 'settings/22345678-1234-4234-8234-123456789abc', 'settings/singleton', 'assignments/' . $id, 'assignments/42345678-1234-4234-8234-123456789abc', 'assignments/pair-' . $id . '-' . $id, 'media_records/' . $id, 'media_records/file-' . hash( 'sha256', $original ), 'media_records/file-' . hash( 'sha256', $public ), 'categories/' . $id, 'categories/parent-' . $id, 'categories/' . $second, 'categories/parent-' . $second, 'categories/' . $root, 'categories/parent-' . $root ) as $path ) unlink( $work . DIRECTORY_SEPARATOR . 'identities' . DIRECTORY_SEPARATOR . $path );
	rmdir( $work . '/identities/reports' ); rmdir( $work . '/identities/people' ); rmdir( $work . '/identities/settings' ); rmdir( $work . '/identities/assignments' ); rmdir( $work . '/identities/media_records' ); rmdir( $work . '/identities/categories' ); rmdir( $work . '/identities' ); rmdir( $work );
	echo "Archive plan identities OK\n";
}
