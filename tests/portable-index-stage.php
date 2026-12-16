<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace FeuerEinsatz\Archives {
	class Archive_Part_Store { public function work_directory( string $uuid ) { return $GLOBALS['work']; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-portable-index-stage.php';
	$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_index_' . bin2hex( random_bytes( 8 ) );
	mkdir( $work );
	$file = $work . DIRECTORY_SEPARATOR . 'archive.zip';
	$index = "{\"kind\":\"reports\"}\n";
	$make_zip = static function ( string $content, string $expected ) use ( $file ): void {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) throw new \RuntimeException( 'Cannot create archive.' );
		$zip->addFromString( 'manifest.json', json_encode( array( 'index' => array( 'path' => 'index.ndjson', 'sha256' => $expected ) ) ) );
		$zip->addFromString( 'index.ndjson', $content );
		$zip->close();
	};
	$make_zip( $index, hash( 'sha256', $index ) );
	$stage = new \FeuerEinsatz\Archives\Portable_Index_Stage();
	$sha = hash_file( 'sha256', $file );
	$result = $stage->stage( 'ignored', $file, $sha );
	if ( ! is_array( $result ) || file_get_contents( $result['path'] ) !== $index ) throw new \RuntimeException( 'Index not staged.' );
	if ( ! is_array( $stage->stage( 'ignored', $file, $sha ) ) ) throw new \RuntimeException( 'Retry failed.' );
	if ( ! is_wp_error( $stage->stage( 'ignored', $file, str_repeat( '0', 64 ) ) ) ) throw new \RuntimeException( 'Wrong archive digest accepted.' );
	file_put_contents( $result['path'], 'changed' );
	if ( ! is_wp_error( $stage->stage( 'ignored', $file, $sha ) ) ) throw new \RuntimeException( 'Changed index accepted.' );
	unlink( $result['path'] );
	$make_zip( $index, str_repeat( '0', 64 ) );
	if ( ! is_wp_error( $stage->stage( 'ignored', $file, hash_file( 'sha256', $file ) ) ) ) throw new \RuntimeException( 'Bad manifest index digest accepted.' );
	unlink( $file ); rmdir( $work );
	echo "Portable index staging OK\n";
}
