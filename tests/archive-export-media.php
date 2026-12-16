<?php
/** Media export copies both variants after checking stored SHA-256. */
define( 'ABSPATH', __DIR__ . '/fixtures/' );
define( 'ARRAY_A', 'ARRAY_A' );
$private_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_media_export_private_' . getmypid();
$uploads_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_media_export_uploads_' . getmypid();
mkdir( $private_root );
mkdir( $uploads_root );
define( 'FEUER_EINSATZ_PRIVATE_DIR', $private_root );
unset( $_SERVER['DOCUMENT_ROOT'] );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
class Media_Export_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $row;
	public function prepare( string $query, int $after ): string { return str_replace( '%d', (string) $after, $query ); }
	public function get_row( string $query, string $mode ): ?array {
		preg_match( '/id > (\d+)/', $query, $match );
		return (int) ( $match[1] ?? 0 ) < (int) $this->row['id'] ? $this->row : null;
	}
}
$wpdb = new Media_Export_DB();
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_upload_dir( $time = null, bool $create = false ): array { return array( 'basedir' => $GLOBALS['uploads_root'], 'error' => false ); }
function sanitize_text_field( string $text ): string { return $text; }
function wp_unslash( string $text ): string { return $text; }
function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . DIRECTORY_SEPARATOR; }
function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
$GLOBALS['uploads_root'] = $uploads_root;
require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';
require dirname( __DIR__ ) . '/src/media/class-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-export-media.php';
$uuid = '12345678-1234-4234-8234-123456789abc';
$original_relative = 'photos/7/' . $uuid . '.jpg';
$public_relative = 'public/photos/7/' . $uuid . '.jpg';
$original = $private_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $original_relative );
$public_root = $uploads_root . DIRECTORY_SEPARATOR . 'feuer-einsatzberichte-file';
$public = $public_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $public_relative );
mkdir( dirname( $original ), 0700, true );
mkdir( dirname( $public ), 0700, true );
file_put_contents( $original, 'original' );
file_put_contents( $public, 'public' );
$wpdb->row = array( 'id' => 4, 'uuid' => $uuid, 'status' => 'ready', 'original_path' => $original_relative, 'public_path' => $public_relative, 'original_sha256' => hash( 'sha256', 'original' ), 'public_sha256' => hash( 'sha256', 'public' ), 'original_size' => 8, 'public_size' => 6 );
$export = new \FeuerEinsatz\Archives\Archive_Export_Media();
$first = $export->next( $uuid, 0 );
$again = $export->next( $uuid, 0 );
if ( is_wp_error( $first ) || is_wp_error( $again ) || 4 !== $first['last_source_id'] || 2 !== count( $first['files'] ) || $first['files'] !== $again['files'] ) throw new RuntimeException( 'Media pair was not copied idempotently.' );
if ( null !== $export->next( $uuid, 4 ) ) throw new RuntimeException( 'Media cursor did not stop.' );
$wpdb->row['public_sha256'] = hash( 'sha256', 'different' );
if ( ! is_wp_error( $export->next( $uuid, 0 ) ) ) throw new RuntimeException( 'Changed media checksum was not detected.' );
foreach ( $first['files'] as $file ) unlink( $file['source'] );
$media_directory = dirname( $first['files'][0]['source'] );
$media_root = dirname( $media_directory );
$work = dirname( $media_root );
rmdir( $media_directory );
rmdir( $media_root );
rmdir( $work );
rmdir( dirname( $work ) );
rmdir( dirname( dirname( $work ) ) );
unlink( $original );
unlink( $public );
rmdir( dirname( $original ) );
rmdir( dirname( dirname( $original ) ) );
rmdir( dirname( $public ) );
rmdir( dirname( dirname( $public ) ) );
rmdir( dirname( dirname( dirname( $public ) ) ) );
rmdir( $public_root );
rmdir( $private_root );
rmdir( $uploads_root );
echo "Archive media pair copy OK\n";
