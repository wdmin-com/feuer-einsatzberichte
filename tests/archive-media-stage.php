<?php
namespace { define( 'ABSPATH', __DIR__ ); class WP_Error { public function __construct( public string $code, public string $message ) {} } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); } function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); } }
namespace FeuerEinsatz\Archives { class Archive_Part_Store { public function work_directory( string $uuid ) { return $GLOBALS['work']; } } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-media-stage.php';
	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_stage_' . bin2hex( random_bytes( 8 ) ); mkdir( $work ); $GLOBALS['work'] = $work;
	$uuid = '12345678-1234-4234-8234-123456789abc'; $path = $work . DIRECTORY_SEPARATOR . 'source.zip';
	$original = 'synthetic original'; $public = 'synthetic public';
	$record = array( 'uuid' => $uuid, 'data' => array( 'role' => 'photo', 'original_file' => 'media/' . $uuid . '/original.jpg', 'public_file' => 'media/' . $uuid . '/public.jpg', 'original_size' => strlen( $original ), 'public_size' => strlen( $public ), 'original_sha256' => hash( 'sha256', $original ), 'public_sha256' => hash( 'sha256', $public ) ) );
	$zip = new ZipArchive(); $zip->open( $path, ZipArchive::CREATE ); $zip->addFromString( $record['data']['original_file'], $original ); $zip->addFromString( $record['data']['public_file'], $public ); $zip->close(); $zip->open( $path );
	$stage = new \FeuerEinsatz\Archives\Archive_Media_Stage();
	$bad = $record; $bad['data']['public_sha256'] = str_repeat( '0', 64 );
	if ( ! is_wp_error( $stage->stage( $zip, 'job', $bad ) ) ) throw new RuntimeException( 'Wrong archive checksum accepted.' );
	$result = $stage->stage( $zip, 'job', $record );
	if ( is_wp_error( $result ) || file_get_contents( $result['original'] ) !== $original || file_get_contents( $result['public'] ) !== $public ) throw new RuntimeException( 'Photo staging failed.' );
	if ( is_wp_error( $stage->stage( $zip, 'job', $record ) ) ) throw new RuntimeException( 'Photo staging retry failed.' );
	file_put_contents( $result['public'], 'changed' );
	if ( ! is_wp_error( $stage->stage( $zip, 'job', $record ) ) || 'changed' !== file_get_contents( $result['public'] ) ) throw new RuntimeException( 'Conflicting file was overwritten.' );
	$zip->close(); unlink( $result['original'] ); unlink( $result['public'] ); rmdir( dirname( $result['public'] ) ); rmdir( $work . DIRECTORY_SEPARATOR . 'staged-media' ); unlink( $path ); rmdir( $work );
	echo "Archive media staging OK\n";
}
