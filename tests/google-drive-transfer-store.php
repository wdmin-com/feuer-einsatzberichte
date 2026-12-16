<?php
define( 'ABSPATH', __DIR__ );
define( 'FEUER_EINSATZ_CREDENTIAL_KEY', base64_encode( str_repeat( 'k', 32 ) ) );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
function get_current_blog_id(): int { return $GLOBALS['blog']; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_option( string $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['options'][$name] = $value; return true; }
require dirname( __DIR__ ) . '/src/sync/class-google-drive-transfer-store.php';
$GLOBALS['allowed'] = true; $GLOBALS['blog'] = 1; $GLOBALS['options'] = array();
$uuid = '12345678-1234-1234-1234-123456789abc';
$store = new \FeuerEinsatz\Sync\Google_Drive_Transfer_Store();
$content = 'Private synthetic address';
$state = array( 'version' => 1, 'phase' => 'reserved', 'file_id' => 'file_123', 'folder_id' => 'folder_123', 'filename' => '1-12-2026.txt', 'size' => strlen( $content ), 'sha256' => hash( 'sha256', $content ), 'content' => $content, 'session' => null );
if ( null !== $store->load( $uuid ) || true !== $store->save( $uuid, $state ) || $state !== $store->load( $uuid ) ) throw new RuntimeException( 'Transfer state roundtrip failed.' );
$option = 'feuer_einsatz_drive_transfer_' . hash( 'sha256', $uuid );
$first = $GLOBALS['options'][$option];
if ( str_contains( json_encode( $first ), $content ) ) throw new RuntimeException( 'Private content was stored unencrypted.' );
$state['phase'] = 'uploading'; $state['session'] = 'https://www.googleapis.com/upload/drive/v3/files?upload_id=secret';
if ( true !== $store->save( $uuid, $state ) || $state !== $store->load( $uuid ) || $first['nonce'] === $GLOBALS['options'][$option]['nonce'] || str_contains( json_encode( $GLOBALS['options'][$option] ), 'upload_id' ) ) throw new RuntimeException( 'Session encryption failed.' );
$GLOBALS['blog'] = 2;
if ( ! is_wp_error( $store->load( $uuid ) ) ) throw new RuntimeException( 'Cross-site state accepted.' );
$GLOBALS['blog'] = 1;
$record = $GLOBALS['options'][$option]; $bytes = base64_decode( $record['ciphertext'] ); $bytes[0] = chr( ord( $bytes[0] ) ^ 1 ); $GLOBALS['options'][$option]['ciphertext'] = base64_encode( $bytes );
if ( ! is_wp_error( $store->load( $uuid ) ) ) throw new RuntimeException( 'Tampered state accepted.' );
$GLOBALS['options'][$option] = $record;
$state['content'] = 'changed';
if ( ! is_wp_error( $store->save( $uuid, $state ) ) ) throw new RuntimeException( 'Mismatched content accepted.' );
$state['phase'] = 'complete'; $state['content'] = null; $state['session'] = null;
if ( true !== $store->save( $uuid, $state ) || $state !== $store->load( $uuid ) ) throw new RuntimeException( 'Completed state failed.' );
$GLOBALS['allowed'] = false;
if ( ! is_wp_error( $store->load( $uuid ) ) || ! is_wp_error( $store->save( $uuid, $state ) ) ) throw new RuntimeException( 'Unauthorized access accepted.' );
echo "Google Drive transfer state OK\n";
