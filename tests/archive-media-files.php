<?php
namespace { define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' ); class WP_Error { public function __construct( public string $code, public string $message ) {} public function add( string $code, string $message ): void {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); } function wp_upload_dir( $time = null, $create = false ): array { return array( 'basedir' => $GLOBALS['uploads'] ); }
	class Fake_DB { public $posts = 'wp_posts'; public $last_error = ''; public function prepare( $query, ...$args ) { return $query; } public function get_row( $query, $format ) { return $GLOBALS['target']; } }
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'reports' => 'wp_reports' ); } } }
namespace FeuerEinsatz\Reports { class Report_Type { const NAME = 'feuer_einsatz'; } }
namespace FeuerEinsatz\Media { class Path_Policy { public static function private_root() { return $GLOBALS['private']; } public static function public_root() { return $GLOBALS['uploads'] . DIRECTORY_SEPARATOR . 'feuer-einsatzberichte-file'; } } }
namespace FeuerEinsatz\Archives { class Archive_Media_Stage { public function stage( \ZipArchive $zip, string $job, array $record ) { return $GLOBALS['staged']; } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-public-jpeg-check.php'; require dirname( __DIR__ ) . '/src/archives/class-archive-media-file-copy.php'; require dirname( __DIR__ ) . '/src/archives/class-archive-media-files.php';
	$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_media_files_' . bin2hex( random_bytes( 8 ) ); mkdir( $root ); $GLOBALS['private'] = $root . '/private'; $GLOBALS['uploads'] = $root . '/uploads'; mkdir( $GLOBALS['private'] ); mkdir( $GLOBALS['uploads'] );
	$png = $root . '/original.png'; $jpg = $root . '/public.jpg'; $image = imagecreatetruecolor( 2, 2 ); imagepng( $image, $png ); imagejpeg( $image, $jpg ); imagedestroy( $image );
	$GLOBALS['staged'] = array( 'original' => $png, 'public' => $jpg ); $GLOBALS['wpdb'] = new Fake_DB(); $GLOBALS['target'] = array( 'origin' => 'archive-stage', 'post_type' => 'feuer_einsatz', 'post_status' => 'draft' );
	$uuid = '12345678-1234-4234-8234-123456789abc'; $record = array( 'uuid' => $uuid, 'data' => array( 'report_uuid' => '22345678-1234-4234-8234-123456789abc', 'original_file' => 'media/' . $uuid . '/original.png', 'original_size' => filesize( $png ), 'public_size' => filesize( $jpg ), 'original_sha256' => hash_file( 'sha256', $png ), 'public_sha256' => hash_file( 'sha256', $jpg ) ) );
	$service = new \FeuerEinsatz\Archives\Archive_Media_Files(); $zip = new ZipArchive();
	$result = $service->restore_for_job( $zip, 'job', $record, 42 );
	if ( is_wp_error( $result ) || ! is_file( $GLOBALS['private'] . '/' . $result['original_path'] ) || ! is_file( $GLOBALS['uploads'] . '/feuer-einsatzberichte-file/' . $result['public_path'] ) ) throw new RuntimeException( 'Photo files were not installed.' );
	if ( is_wp_error( $service->restore_for_job( $zip, 'job', $record, 42 ) ) ) throw new RuntimeException( 'Photo installation retry failed.' );
	$GLOBALS['target']['post_status'] = 'publish'; if ( ! is_wp_error( $service->restore_for_job( $zip, 'job', $record, 42 ) ) ) throw new RuntimeException( 'Published target accepted.' );
	unlink( $GLOBALS['private'] . '/' . $result['original_path'] ); unlink( $GLOBALS['uploads'] . '/feuer-einsatzberichte-file/' . $result['public_path'] ); rmdir( $GLOBALS['private'] . '/photos/42' ); rmdir( $GLOBALS['private'] . '/photos' ); rmdir( $GLOBALS['uploads'] . '/feuer-einsatzberichte-file/public/photos/42' ); rmdir( $GLOBALS['uploads'] . '/feuer-einsatzberichte-file/public/photos' ); rmdir( $GLOBALS['uploads'] . '/feuer-einsatzberichte-file/public' ); rmdir( $GLOBALS['uploads'] . '/feuer-einsatzberichte-file' ); unlink( $png ); unlink( $jpg ); rmdir( $GLOBALS['private'] ); rmdir( $GLOBALS['uploads'] ); rmdir( $root );
	echo "Archive media file placement OK\n";
}
