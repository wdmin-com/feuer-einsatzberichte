<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $s, string $domain ): string { return $s; }
function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
require dirname( __DIR__ ) . '/src/archives/class-archive-media-file-copy.php';
$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_copy_' . bin2hex( random_bytes( 8 ) ); mkdir( $dir );
$src = $dir . DIRECTORY_SEPARATOR . 'source'; $dst = $dir . DIRECTORY_SEPARATOR . 'dest'; $contents = 'synthetic image data'; file_put_contents( $src, $contents );
$copy = new \FeuerEinsatz\Archives\Archive_Media_File_Copy();
if ( ! is_wp_error( $copy->copy( $src, $dst, strlen( $contents ), str_repeat( '0', 64 ) ) ) || file_exists( $dst ) ) throw new RuntimeException( 'Invalid digest was published.' );
if ( true !== $copy->copy( $src, $dst, strlen( $contents ), hash( 'sha256', $contents ) ) || file_get_contents( $dst ) !== $contents || true !== $copy->copy( $src, $dst, strlen( $contents ), hash( 'sha256', $contents ) ) ) throw new RuntimeException( 'Copy or retry failed.' );
file_put_contents( $dst, 'different' );
if ( ! is_wp_error( $copy->copy( $src, $dst, strlen( $contents ), hash( 'sha256', $contents ) ) ) || 'different' !== file_get_contents( $dst ) ) throw new RuntimeException( 'Existing destination was overwritten.' );
unlink( $src ); unlink( $dst ); rmdir( $dir );
echo "Archive media file copy OK\n";
