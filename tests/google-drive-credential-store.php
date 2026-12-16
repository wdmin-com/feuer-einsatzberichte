<?php
define( 'ABSPATH', __DIR__ );
define( 'FEUER_EINSATZ_CREDENTIAL_KEY', base64_encode( str_repeat( 'k', 32 ) ) );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
function get_current_blog_id(): int { return $GLOBALS['blog']; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_option( string $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['options'][$name] = $value; return true; }
function delete_option( string $name ): bool { unset( $GLOBALS['options'][$name] ); return true; }
require dirname( __DIR__ ) . '/src/sync/class-google-drive-credential-store.php';
$GLOBALS['allowed'] = true; $GLOBALS['blog'] = 1; $GLOBALS['options'] = array();
$store = new \FeuerEinsatz\Sync\Google_Drive_Credential_Store();
if ( null !== $store->get() || true !== $store->save( 'synthetic-refresh-token' ) ) throw new RuntimeException( 'Credential save failed.' );
$first = $GLOBALS['options']['feuer_einsatz_google_drive_credentials'];
if ( str_contains( json_encode( $first ), 'synthetic-refresh-token' ) || 'synthetic-refresh-token' !== $store->get() ) throw new RuntimeException( 'Credential was not encrypted and recovered.' );
if ( true !== $store->save( 'synthetic-refresh-token' ) || $first['nonce'] === $GLOBALS['options']['feuer_einsatz_google_drive_credentials']['nonce'] ) throw new RuntimeException( 'A fresh encryption nonce was not used.' );
$GLOBALS['blog'] = 2;
if ( ! is_wp_error( $store->get() ) ) throw new RuntimeException( 'Credential copied to another site was accepted.' );
$GLOBALS['blog'] = 1;
$record = $GLOBALS['options']['feuer_einsatz_google_drive_credentials'];
$bytes = base64_decode( $record['ciphertext'] ); $bytes[0] = chr( ord( $bytes[0] ) ^ 1 );
$GLOBALS['options']['feuer_einsatz_google_drive_credentials']['ciphertext'] = base64_encode( $bytes );
if ( ! is_wp_error( $store->get() ) ) throw new RuntimeException( 'Tampered credential was accepted.' );
$GLOBALS['options']['feuer_einsatz_google_drive_credentials'] = $record;
$GLOBALS['allowed'] = false;
if ( ! is_wp_error( $store->get() ) || ! is_wp_error( $store->save( 'new-token' ) ) || ! is_wp_error( $store->remove() ) ) throw new RuntimeException( 'Unauthorized credential access succeeded.' );
$GLOBALS['allowed'] = true;
if ( true !== $store->remove() || null !== $store->get() ) throw new RuntimeException( 'Credential removal failed.' );
echo "Google Drive credential encryption OK\n";
