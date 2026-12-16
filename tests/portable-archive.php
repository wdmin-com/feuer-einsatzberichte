<?php
/** Streaming v3 archive verification checks data, media and unlisted files. */
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_convert_hr_to_bytes( string $value ): int { return -1; }
require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-index-page.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-archive-inspector.php';
require dirname( __DIR__ ) . '/src/archives/class-legacy-archive-inspector.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-inspector.php';

$uuid = '12345678-1234-4234-8234-123456789abc';
$record = json_encode( array( 'uuid' => $uuid, 'data' => array( 'title' => 'Einsatz' ) ) ) . "\n";
$record_path = 'records/reports/000001.ndjson';
$media_path = 'media/' . $uuid . '/photo.jpg';
function fixture( string $file, string $media_content, bool $extra = false ): void {
	global $record, $record_path, $media_path;
	$index = json_encode( array( 'kind' => 'reports', 'path' => $record_path, 'count' => 1, 'sha256' => hash( 'sha256', $record ) ) ) . "\n";
	$index .= json_encode( array( 'kind' => 'media', 'path' => $media_path, 'size' => 5, 'sha256' => hash( 'sha256', 'photo' ) ) ) . "\n";
	$counts = array( 'reports' => 1, 'categories' => 0, 'people' => 0, 'assignments' => 0, 'organizations' => 0, 'media_records' => 0, 'settings' => 0, 'media_files' => 1 );
	$manifest = json_encode( array( 'format' => 'feuer-einsatz', 'format_version' => 3, 'plugin_version' => '3.5.0', 'counts' => $counts, 'index' => array( 'path' => 'index.ndjson', 'count' => 2, 'sha256' => hash( 'sha256', $index ) ) ) );
	$zip = new ZipArchive();
	if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) throw new RuntimeException( 'Cannot create v3 ZIP fixture.' );
	$zip->addFromString( 'manifest.json', $manifest );
	$zip->addFromString( 'index.ndjson', $index );
	$zip->addFromString( $record_path, $record );
	$zip->addFromString( $media_path, $media_content );
	if ( $extra ) $zip->addFromString( 'hidden.txt', 'unlisted' );
	$zip->close();
}
$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_portable_' . getmypid();
$valid_file = $base . '_valid.zip';
$bad_file = $base . '_bad.zip';
$extra_file = $base . '_extra.zip';
fixture( $valid_file, 'photo' );
fixture( $bad_file, 'wrong' );
fixture( $extra_file, 'photo', true );
$valid = \FeuerEinsatz\Archives\Archive_Inspector::inspect( $valid_file );
$bad = \FeuerEinsatz\Archives\Portable_Archive_Inspector::inspect( $bad_file );
$extra = \FeuerEinsatz\Archives\Portable_Archive_Inspector::inspect( $extra_file );
$collision_file = $base . '_collision.zip';
fixture( $collision_file, 'photo' );
$collision_zip = new ZipArchive();
$collision_zip->open( $collision_file );
$collision_zip->addEmptyDir( $record_path );
$collision_zip->close();
$collision = \FeuerEinsatz\Archives\Portable_Archive_Inspector::inspect( $collision_file );
unlink( $collision_file );
if ( ! is_wp_error( $collision ) || ! str_contains( $collision->code, 'entry_path' ) ) throw new RuntimeException( 'File and directory with the same path were accepted.' );
$zip = new ZipArchive();
if ( true !== $zip->open( $valid_file ) ) throw new RuntimeException( 'Cannot open reader fixture.' );
$index_reader = new \FeuerEinsatz\Archives\Portable_Index_Page();
$index_stream = tmpfile();
fwrite( $index_stream, $zip->getFromName( 'index.ndjson' ) );
$page1 = $index_reader->read( $index_stream, 0, 1 );
if ( is_wp_error( $page1 ) ) throw new RuntimeException( $page1->message );
$page2 = $index_reader->read( $index_stream, $page1['offset'], 1 );
$end = is_array( $page2 ) ? $index_reader->read( $index_stream, $page2['offset'], 1 ) : $page2;
if ( ! is_array( $page2 ) || 'media' !== $page2['descriptors'][0]['kind'] || ! is_array( $end ) || ! $end['done'] || ! is_wp_error( $index_reader->read( $index_stream, 3, 1 ) ) ) throw new RuntimeException( 'Index paging or cursor validation failed.' );
fclose( $index_stream );
$descriptor = array( 'kind' => 'reports', 'path' => $record_path, 'count' => 1, 'sha256' => hash( 'sha256', $record ) );
$reader = new \FeuerEinsatz\Archives\Portable_Record_Reader();
$rows = $reader->read_part( $zip, $descriptor );
$descriptor['sha256'] = str_repeat( '0', 64 );
$bad_part = $reader->read_part( $zip, $descriptor );
$zip->close();
if ( ! is_array( $rows ) || $rows[0]['uuid'] !== $uuid || ! is_wp_error( $bad_part ) ) throw new RuntimeException( 'Record part reader accepted invalid integrity data.' );
$large_part = str_repeat( $record, 26 );
$reader_file = $base . '_reader.zip';
$zip = new ZipArchive();
$zip->open( $reader_file, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( $record_path, $large_part );
$zip->close();
$zip->open( $reader_file );
$many = $reader->read_part( $zip, array( 'kind' => 'reports', 'path' => $record_path, 'count' => 26, 'sha256' => hash( 'sha256', $large_part ) ) );
$zip->close();
unlink( $reader_file );
if ( ! is_array( $many ) || 26 !== count( $many ) ) throw new RuntimeException( 'Reader rejected a valid larger part.' );
foreach ( array( $valid_file, $bad_file, $extra_file ) as $file ) unlink( $file );
if ( ! is_array( $valid ) || 1 !== $valid['counts']['reports'] || 1 !== $valid['counts']['media_files'] ) throw new RuntimeException( 'Valid portable archive was not accepted.' );
if ( ! $bad instanceof WP_Error || ! str_contains( $bad->code, 'media_checksum' ) || ! str_contains( $bad->message, $media_path ) ) throw new RuntimeException( 'Corrupt media was accepted or its path was omitted.' );
if ( ! $extra instanceof WP_Error || ! str_contains( $extra->code, 'unlisted_file' ) ) throw new RuntimeException( 'Unlisted file was accepted.' );
echo "Portable archive integrity OK\n";
