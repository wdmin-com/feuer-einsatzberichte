<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
function wp_strip_all_tags( string $value ): string { return strip_tags( $value ); }
function wp_safe_remote_request( string $url, array $args ) { $GLOBALS['requests'][] = array( $url, $args ); return $GLOBALS['response']; }
function wp_remote_retrieve_response_code( array $response ): int { return $response['status']; }
function wp_remote_retrieve_body( array $response ): string { return $response['body'] ?? ''; }
function wp_remote_retrieve_header( array $response, string $key ) { return $response['headers'][$key] ?? ''; }
require dirname( __DIR__ ) . '/src/sync/class-google-drive-resumable.php';
require dirname( __DIR__ ) . '/src/sync/class-google-drive-files.php';
$client = new \FeuerEinsatz\Sync\Google_Drive_Resumable();
$session = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=abc_123';
$GLOBALS['requests'] = array();
$GLOBALS['response'] = array( 'status' => 200, 'headers' => array( 'location' => $session ) );
if ( $session !== $client->begin( 'test-token', 'file_id', 'folder_id', '42-11-2025.txt', 262145 ) ) throw new RuntimeException( 'Cannot initiate resumable upload.' );
if ( 0 !== $GLOBALS['requests'][0][1]['redirection'] || 'Bearer test-token' !== $GLOBALS['requests'][0][1]['headers']['Authorization'] ) throw new RuntimeException( 'Upload request transport is unsafe.' );
$count = count( $GLOBALS['requests'] );
foreach ( array( 'https://evil.example/upload/drive/v3/files?upload_id=a', 'https://user@www.googleapis.com/upload/drive/v3/files?upload_id=a', 'https://www.googleapis.com:444/upload/drive/v3/files?upload_id=a', 'https://www.googleapis.com/upload/drive/v3/files?upload_id=a#fragment' ) as $bad ) if ( ! is_wp_error( $client->status( 'test-token', $bad, 10 ) ) ) throw new RuntimeException( 'Unsafe session URL accepted.' );
if ( count( $GLOBALS['requests'] ) !== $count ) throw new RuntimeException( 'Unsafe session caused a network request.' );
$GLOBALS['response'] = array( 'status' => 308, 'headers' => array( 'range' => 'bytes=0-262143' ) );
$result = $client->send( 'test-token', $session, 262145, 0, str_repeat( 'x', 262144 ) );
if ( 'uploading' !== $result['state'] || 262144 !== $result['offset'] || 'bytes 0-262143/262145' !== $GLOBALS['requests'][1][1]['headers']['Content-Range'] ) throw new RuntimeException( 'Chunk upload progress was incorrect.' );
if ( ! is_wp_error( $client->send( 'test-token', $session, 262145, 0, 'short' ) ) ) throw new RuntimeException( 'Invalid non-final chunk accepted.' );
$result = $client->status( 'test-token', $session, 262145 );
if ( 262144 !== $result['offset'] || 'bytes */262145' !== $GLOBALS['requests'][2][1]['headers']['Content-Range'] ) throw new RuntimeException( 'Resume status was incorrect.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'id' => 'file_id', 'name' => '42-11-2025.txt', 'size' => '262145', 'sha256Checksum' => str_repeat( 'a', 64 ) ) ) );
$result = $client->send( 'test-token', $session, 262145, 262144, 'x' );
if ( 'complete' !== $result['state'] || 'file_id' !== $result['file']['id'] ) throw new RuntimeException( 'Final upload was not confirmed.' );
if ( true !== $client->verify_complete( $result, 'file_id', 262145, str_repeat( 'a', 64 ) ) || ! is_wp_error( $client->verify_complete( $result, 'file_id', 262145, str_repeat( 'b', 64 ) ) ) || ! is_wp_error( $client->verify_complete( $result, 'other_id', 262145, str_repeat( 'a', 64 ) ) ) ) throw new RuntimeException( 'Upload identity or digest was not verified.' );
$GLOBALS['response'] = array( 'status' => 503, 'body' => '{"error":{"message":"Service unavailable"}}' );
$error = $client->status( 'test-token', $session, 262145 );
if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'Service unavailable' ) ) throw new RuntimeException( 'Full provider error was omitted.' );
$GLOBALS['response'] = array( 'status' => 503, 'body' => json_encode( array( 'error' => array( 'message' => 'Service unavailable: test-token ' . $session ) ) ) );
$error = $client->status( 'test-token', $session, 262145 );
if ( str_contains( $error->message, 'test-token' ) || str_contains( $error->message, $session ) || ! str_contains( $error->message, 'Service unavailable' ) ) throw new RuntimeException( 'HTTP error exposed protected upload credentials.' );
$GLOBALS['response'] = array( 'status' => 503, 'body' => '{"error":{"message":"Service unavailable for upload abc_123"}}' );
$error = $client->status( 'test-token', $session, 262145 );
if ( str_contains( $error->message, 'abc_123' ) || ! str_contains( $error->message, 'Service unavailable' ) ) throw new RuntimeException( 'HTTP error exposed upload session identifier.' );
$GLOBALS['response'] = array( 'status' => 404 );
$error = $client->status( 'test-token', $session, 262145 );
if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'Datei-ID' ) ) throw new RuntimeException( 'Expired session did not require checking file identity.' );
$GLOBALS['response'] = new WP_Error( 'http', 'Socket timeout for ' . $session . ' with test-token' );
$error = $client->status( 'test-token', $session, 262145 );
if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'Socket timeout' ) || str_contains( $error->message, $session ) || str_contains( $error->message, 'test-token' ) ) throw new RuntimeException( 'Connection error details or secret redaction are incorrect.' );
$files = new \FeuerEinsatz\Sync\Google_Drive_Files();
$GLOBALS['response'] = array( 'status' => 503, 'body' => '{"error":{"message":"Service unavailable test-token"}}' );
$error = $files->generate_id( 'test-token' );
if ( ! is_wp_error( $error ) || str_contains( $error->message, 'test-token' ) || ! str_contains( $error->message, 'Service unavailable' ) ) throw new RuntimeException( 'Drive files HTTP error leaked token or omitted the cause.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => '{"ids":["new_file_id"]}' );
if ( 'new_file_id' !== $files->generate_id( 'test-token' ) ) throw new RuntimeException( 'Drive file ID generation failed.' );
$GLOBALS['response'] = array( 'status' => 404 );
if ( 'not_found_or_inaccessible' !== $files->inspect( 'test-token', 'file_id' )['state'] ) throw new RuntimeException( 'A missing or inaccessible file was treated as confirmed missing.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'id' => 'file_id', 'name' => 'test.txt', 'size' => '3', 'sha256Checksum' => hash( 'sha256', 'abc' ), 'trashed' => false ) ) );
$found = $files->inspect( 'test-token', 'file_id' );
if ( 'found' !== $found['state'] || $found['file']['sha256Checksum'] !== hash( 'sha256', 'abc' ) || ! is_wp_error( $files->inspect( 'test-token', '../other' ) ) ) throw new RuntimeException( 'Drive file inspection failed.' );
echo "Google Drive resumable protocol OK\n";
