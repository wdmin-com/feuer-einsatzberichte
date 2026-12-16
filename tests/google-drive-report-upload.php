<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'FEUER_EINSATZ_CREDENTIAL_KEY', base64_encode( str_repeat( 'k', 32 ) ) );
	class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_code(): string { return $this->code; } }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function get_current_blog_id(): int { return 1; }
	function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
	function get_option( string $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
	function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['options'][$name] = $value; return true; }
	class Test_DB { public $prefix = 'wp_'; public $last_error = ''; public function prepare( $query, $name ) { return $query; } public function get_var( $query ) { return '1'; } }
}
namespace FeuerEinsatz\Sync {
	class Report_Text_Export { public function prepare( int $id ) { return array( 'report_uuid' => '12345678-1234-1234-1234-123456789abc', 'filename' => '1-12-2026.txt', 'content' => $GLOBALS['content'] ); } }
	class Google_Drive_Folder_Manager { public function ensure() { return array( 'id' => 'folder1' ); } }
	class Google_Drive_Connection { public function access_token() { return 'token'; } }
	class Google_Drive_Files { public function generate_id( $token ) { ++$GLOBALS['generated']; return 'file1'; } public function inspect( $token, $id ) { return $GLOBALS['remote']; } }
	class Google_Drive_Resumable {
		public function begin( $token, $id, $folder, $filename, $size ) { ++$GLOBALS['begins']; return 'https://www.googleapis.com/upload/drive/v3/files?upload_id=test'; }
		public function status( $token, $session, $size ) { ++$GLOBALS['statuses']; return $GLOBALS['status']; }
		public function send( $token, $session, $size, $offset, $chunk ) { ++$GLOBALS['sends']; return $GLOBALS['send']; }
		public function verify_complete( $result, $id, $size, $hash ) { $file = $result['file'] ?? array(); return ( 'complete' === ( $result['state'] ?? null ) && $id === ( $file['id'] ?? null ) && (string) $size === ( $file['size'] ?? null ) && $hash === ( $file['sha256Checksum'] ?? null ) ) ? true : new \WP_Error( 'invalid', 'Invalid remote file' ); }
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/sync/class-google-drive-transfer-store.php';
	require dirname( __DIR__ ) . '/src/sync/class-google-drive-report-upload.php';
	$GLOBALS['wpdb'] = new Test_DB(); $GLOBALS['options'] = array(); $GLOBALS['allowed'] = true;
	$GLOBALS['generated'] = 0; $GLOBALS['begins'] = 0; $GLOBALS['statuses'] = 0; $GLOBALS['sends'] = 0; $GLOBALS['content'] = 'synthetic private report';
	$GLOBALS['send'] = new WP_Error( 'timeout', 'Timeout' );
	$manager = new \FeuerEinsatz\Sync\Google_Drive_Report_Upload();
	if ( ! is_wp_error( $manager->upload( 1 ) ) || 1 !== $GLOBALS['generated'] || 1 !== $GLOBALS['begins'] || 1 !== $GLOBALS['sends'] ) throw new RuntimeException( 'Initial interrupted upload failed.' );
	$file = array( 'id' => 'file1', 'name' => '1-12-2026.txt', 'size' => (string) strlen( $GLOBALS['content'] ), 'sha256Checksum' => hash( 'sha256', $GLOBALS['content'] ) );
	$GLOBALS['status'] = array( 'state' => 'complete', 'file' => $file ); $GLOBALS['remote'] = array( 'state' => 'found', 'file' => $file );
	$result = $manager->upload( 1 );
	if ( is_wp_error( $result ) || 'file1' !== $result['file_id'] || 1 !== $GLOBALS['generated'] || 1 !== $GLOBALS['begins'] || 1 !== $GLOBALS['statuses'] || 1 !== $GLOBALS['sends'] ) throw new RuntimeException( 'Resume duplicated or resent completed upload.' );
	if ( is_wp_error( $manager->upload( 1 ) ) || 1 !== $GLOBALS['generated'] ) throw new RuntimeException( 'Completed upload did not verify.' );
	$GLOBALS['content'] = 'changed report';
	if ( ! is_wp_error( $manager->upload( 1 ) ) || 1 !== $GLOBALS['generated'] ) throw new RuntimeException( 'Changed report overwritten.' );
	$GLOBALS['content'] = 'synthetic private report'; $GLOBALS['remote']['file']['sha256Checksum'] = str_repeat( '0', 64 );
	if ( ! is_wp_error( $manager->upload( 1 ) ) ) throw new RuntimeException( 'Remote corruption accepted.' );
	$GLOBALS['options'] = array(); $GLOBALS['send'] = new WP_Error( 'timeout', 'Timeout' );
	if ( ! is_wp_error( $manager->upload( 1 ) ) ) throw new RuntimeException( 'Expected a second interrupted upload.' );
	$GLOBALS['status'] = new WP_Error( 'feuer_einsatz_drive_session_expired', 'Expired' );
	$GLOBALS['remote'] = array( 'state' => 'not_found_or_inaccessible' ); $generated = $GLOBALS['generated'];
	if ( ! is_wp_error( $manager->upload( 1 ) ) || $generated !== $GLOBALS['generated'] ) throw new RuntimeException( 'Inaccessible expired transfer was restarted.' );
	$GLOBALS['remote'] = array( 'state' => 'found', 'file' => $file );
	if ( is_wp_error( $manager->upload( 1 ) ) || $generated !== $GLOBALS['generated'] ) throw new RuntimeException( 'Expired completed transfer was not recovered.' );
	$GLOBALS['allowed'] = false;
	if ( ! is_wp_error( $manager->upload( 1 ) ) ) throw new RuntimeException( 'Unauthorized upload accepted.' );
	echo "Google Drive report upload recovery OK\n";
}
