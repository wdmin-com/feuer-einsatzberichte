<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); }
	function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
	function wp_json_encode( $data, int $flags = 0 ) { return json_encode( $data, $flags ); }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	function add_option( string $name, $value, string $deprecated = '', $autoload = false ): bool { if ( array_key_exists( $name, $GLOBALS['options'] ?? array() ) ) return false; $GLOBALS['options'][$name] = $value; return true; }
	function get_option( string $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
}
namespace FeuerEinsatz\Archives {
	class Archive_Part_Store { public const KINDS = array( 'reports', 'categories', 'people', 'assignments', 'organizations', 'media_records', 'settings' ); public function work_directory( string $uuid ) { return $GLOBALS['work']; } }
}
namespace {
	$root = dirname( __DIR__ ) . '/src/archives/';
	foreach ( array( 'portable-archive-inspector', 'legacy-archive-inspector', 'archive-inspector', 'portable-index-stage', 'portable-index-page', 'archive-plan-page', 'archive-plan-store', 'archive-plan-identities', 'archive-reference-page', 'archive-plan-coordinator' ) as $class ) require $root . 'class-' . $class . '.php';
	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_plan_' . bin2hex( random_bytes( 8 ) ); mkdir( $work );
	$file = $work . DIRECTORY_SEPARATOR . 'archive.zip';
	$media_path = 'media/12345678-1234-4234-8234-123456789abc/photo.jpg';
	$index = json_encode( array( 'kind' => 'media', 'path' => $media_path, 'size' => 5, 'sha256' => hash( 'sha256', 'photo' ) ) ) . "\n";
	$counts = array( 'reports' => 0, 'categories' => 0, 'people' => 0, 'assignments' => 0, 'organizations' => 0, 'media_records' => 0, 'settings' => 0, 'media_files' => 1 );
	$manifest = array( 'format' => 'feuer-einsatz', 'format_version' => 3, 'counts' => $counts, 'index' => array( 'path' => 'index.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $index ) ) );
	$zip = new \ZipArchive(); $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
	$zip->addFromString( 'manifest.json', json_encode( $manifest ) ); $zip->addFromString( 'index.ndjson', $index ); $zip->addFromString( $media_path, 'photo' ); $zip->close();
	$coordinator = new \FeuerEinsatz\Archives\Archive_Plan_Coordinator();
	$start = $coordinator->prepare( 'job', $file );
	if ( is_wp_error( $start ) ) throw new \RuntimeException( $start->message );
	$first = $coordinator->next( 'job', $file, $start );
	if ( is_wp_error( $first ) || $first['done'] || $first['offset'] !== strlen( $index ) ) throw new \RuntimeException( 'First plan page failed.' );
	$retry = $coordinator->next( 'job', $file, $start );
	if ( $retry !== $first ) throw new \RuntimeException( 'Plan retry failed.' );
	$end = $coordinator->next( 'job', $file, $first );
	if ( is_wp_error( $end ) || ! $end['done'] ) throw new \RuntimeException( 'Plan did not finish.' );
	$refs = $coordinator->check_references( 'job', $file, $first, 0 );
	if ( ! is_wp_error( $refs ) ) throw new \RuntimeException( 'Unowned media file accepted.' );
	$refs_end = $coordinator->check_references( 'job', $file, $first, strlen( $index ) );
	if ( is_wp_error( $refs_end ) || ! $refs_end['done'] ) throw new \RuntimeException( 'Reference pass did not finish.' );
	file_put_contents( $work . DIRECTORY_SEPARATOR . 'verified-index.ndjson', 'changed' );
	if ( ! is_wp_error( $coordinator->next( 'job', $file, $first ) ) ) throw new \RuntimeException( 'Changed staged index was accepted.' );
	unlink( $work . DIRECTORY_SEPARATOR . 'verified-index.ndjson' );
	unlink( $work . DIRECTORY_SEPARATOR . 'plan' . DIRECTORY_SEPARATOR . sprintf( '%020d.json', 0 ) );
	rmdir( $work . DIRECTORY_SEPARATOR . 'plan' ); unlink( $file ); rmdir( $work );
	echo "Archive plan coordinator OK\n";
}
