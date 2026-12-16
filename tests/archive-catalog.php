<?php
/** Checks FTP discovery and incomplete-to-discovered status transitions. */
define( 'ABSPATH', __DIR__ . '/fixtures/' );
define( 'ARRAY_A', 'ARRAY_A' );
$private_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_einsatz_archive_test_' . getmypid();
mkdir( $private_root );
define( 'FEUER_EINSATZ_PRIVATE_DIR', $private_root );
unset( $_SERVER['DOCUMENT_ROOT'] );

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
	public function get_error_messages(): array { return array( $this->message ); }
}
class Fake_Archive_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = array();
	public function prepare( string $sql, ...$args ): string { return $sql; }
	public function get_row( string $sql, string $mode ): ?array { return $this->rows ? reset( $this->rows ) : null; }
	public function insert( string $table, array $data ): int { $this->rows[ $data['uuid'] ] = $data; return 1; }
	public function update( string $table, array $data, array $where ): int { $this->rows[ $where['uuid'] ] = array_merge( $this->rows[ $where['uuid'] ], $data ); return 1; }
	public function get_results( string $sql, string $mode ): array { return array_values( $this->rows ); }
}
$wpdb = new Fake_Archive_DB();
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability ): bool { return true; }
function wp_upload_dir( $time = null, bool $create = false ): array { return array( 'basedir' => ABSPATH, 'error' => false ); }
function sanitize_text_field( string $text ): string { return $text; }
function wp_unslash( string $text ): string { return $text; }
function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . DIRECTORY_SEPARATOR; }
function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0700, true ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
function wp_generate_uuid4(): string { return '12345678-1234-4234-8234-123456789abc'; }

require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';
require dirname( __DIR__ ) . '/src/media/class-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-path-policy.php';
require dirname( __DIR__ ) . '/src/archives/class-legacy-archive-inspector.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-archive-inspector.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-inspector.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-catalog.php';

$archive_root = \FeuerEinsatz\Archives\Archive_Path_Policy::root();
if ( $archive_root instanceof WP_Error ) throw new RuntimeException( $archive_root->message );
$file = $archive_root . DIRECTORY_SEPARATOR . 'ftp-test.zip';
file_put_contents( $file, 'partial ZIP for catalog only' );
touch( $file, time() - 120 );
clearstatcache();
$catalog = new \FeuerEinsatz\Archives\Archive_Catalog();
if ( 1 !== $catalog->discover() || 'discovered' !== reset( $wpdb->rows )['status'] ) throw new RuntimeException( 'Stable FTP file was not discovered.' );
touch( $file, time() );
clearstatcache();
if ( 1 !== $catalog->discover() || 'incomplete' !== reset( $wpdb->rows )['status'] ) throw new RuntimeException( 'Recently changed file was not marked incomplete.' );
touch( $file, time() - 120 );
clearstatcache();
if ( 1 !== $catalog->discover() || 'discovered' !== reset( $wpdb->rows )['status'] ) throw new RuntimeException( 'Completed upload remained incomplete.' );
$uuid = array_key_first( $wpdb->rows );
$invalid = $catalog->verify( $uuid );
if ( ! $invalid instanceof WP_Error || 'invalid' !== $wpdb->rows[ $uuid ]['status'] || empty( $wpdb->rows[ $uuid ]['error_message'] ) ) throw new RuntimeException( 'Corrupt ZIP was not diagnosed visibly.' );
$zip = new ZipArchive();
if ( true !== $zip->open( $file, ZipArchive::OVERWRITE | ZipArchive::CREATE ) ) throw new RuntimeException( 'Could not create ZIP fixture.' );
$zip->addFromString( 'manifest.json', json_encode( array( 'manifest_version' => 1, 'reports' => array(), 'options' => array() ) ) );
$zip->close();
touch( $file, time() - 120 );
clearstatcache();
if ( 1 !== $catalog->discover() || 'discovered' !== $wpdb->rows[ $uuid ]['status'] ) throw new RuntimeException( 'Updated ZIP was not rediscovered.' );
$verified = $catalog->verify( $uuid );
if ( $verified instanceof WP_Error || 'verified' !== $wpdb->rows[ $uuid ]['status'] || ! hash_equals( hash_file( 'sha256', $file ), $wpdb->rows[ $uuid ]['sha256'] ) ) throw new RuntimeException( 'Valid ZIP was not verified.' );
unlink( $file );
if ( 0 !== $catalog->discover() || 'missing' !== $wpdb->rows[ $uuid ]['status'] || empty( $wpdb->rows[ $uuid ]['error_message'] ) ) throw new RuntimeException( 'Removed FTP file was not marked missing.' );
file_put_contents( $file, 'partial upload' );
touch( $file, time() - 120 );
clearstatcache();
if ( 1 !== $catalog->discover() || 'discovered' !== $wpdb->rows[ $uuid ]['status'] ) throw new RuntimeException( 'Returned FTP file was not rediscovered.' );
unlink( $file );
rmdir( $archive_root );
rmdir( $private_root );
echo "Archive discovery states OK\n";
