<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_parse_url( string $url ) { return parse_url( $url ); }
function wp_strip_all_tags( string $value ): string { return strip_tags( $value ); }
function wp_safe_remote_request( string $url, array $args ) { $GLOBALS['request'] = array( $url, $args ); return $GLOBALS['response']; }
function wp_remote_retrieve_response_code( array $response ): int { return $response['status']; }
function wp_remote_retrieve_body( array $response ): string { return $response['body'] ?? ''; }
require dirname( __DIR__ ) . '/src/sync/class-google-drive-oauth.php';
$client = new \FeuerEinsatz\Sync\Google_Drive_OAuth();
$client_id = '123-example.apps.googleusercontent.com'; $redirect = 'https://example.test/wp-admin/admin-post.php?action=callback'; $state = str_repeat( 'a', 64 ); $verifier = str_repeat( 'b', 64 );
$url = $client->authorization_url( $client_id, $redirect, $state, $verifier );
if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://accounts.google.com/o/oauth2/v2/auth?' ) ) throw new RuntimeException( 'Authorization URL is invalid.' );
parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
if ( 'offline' !== $query['access_type'] || $state !== $query['state'] || 'S256' !== $query['code_challenge_method'] || $query['code_challenge'] !== rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ) ) throw new RuntimeException( 'Authorization state or PKCE is incorrect.' );
if ( ! is_wp_error( $client->authorization_url( $client_id, 'http://example.test/callback', $state, $verifier ) ) ) throw new RuntimeException( 'Insecure redirect accepted.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'access_token' => 'access-token', 'refresh_token' => 'refresh-token', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/drive.file' ) ) );
$tokens = $client->exchange( $client_id, 'secret-value', $redirect, 'code-value', $verifier );
if ( is_wp_error( $tokens ) || 'refresh-token' !== $tokens['refresh_token'] || 0 !== $GLOBALS['request'][1]['redirection'] ) throw new RuntimeException( 'Code exchange failed.' );
parse_str( $GLOBALS['request'][1]['body'], $body );
if ( 'authorization_code' !== $body['grant_type'] || $verifier !== $body['code_verifier'] ) throw new RuntimeException( 'Exchange request is malformed.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => '{"access_token":"access-token","token_type":"Bearer","expires_in":3600}' );
if ( ! is_wp_error( $client->exchange( $client_id, 'secret-value', $redirect, 'code-value', $verifier ) ) ) throw new RuntimeException( 'Missing offline token was accepted.' );
$refreshed = $client->refresh( $client_id, 'secret-value', 'refresh-token' );
if ( is_wp_error( $refreshed ) || 'access-token' !== $refreshed['access_token'] ) throw new RuntimeException( 'Token refresh failed.' );
$GLOBALS['response'] = array( 'status' => 400, 'body' => '{"error":"invalid_grant","error_description":"secret-value code-value expired"}' );
$error = $client->exchange( $client_id, 'secret-value', $redirect, 'code-value', $verifier );
if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'invalid_grant' ) || ! str_contains( $error->message, 'expired' ) || str_contains( $error->message, 'secret-value' ) || str_contains( $error->message, 'code-value' ) ) throw new RuntimeException( 'OAuth error details or secret redaction failed.' );
echo "Google Drive OAuth protocol OK\n";
