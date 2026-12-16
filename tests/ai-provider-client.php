<?php
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
	public function get_error_messages(): array { return array( $this->message ); }
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability, ...$args ): bool { return 'edit_post' === $capability ? ( $GLOBALS['can_edit'] ?? false ) : $GLOBALS['allowed']; }
class WP_Post { public string $post_type = 'feuer_einsatz'; public string $post_status = 'draft'; }
function get_post( int $id ) { return 7 === $id ? $GLOBALS['report'] : null; }
function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
function wp_strip_all_tags( string $value ): string { return strip_tags( $value ); }
function wp_parse_url( string $url ) { return parse_url( $url ); }
function wp_json_encode( $value, int $options = 0 ) { return json_encode( $value, $options ); }
function wp_remote_retrieve_response_code( array $response ): int { return $response['status']; }
function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
function wp_safe_remote_request( string $url, array $args ) { $GLOBALS['request'] = array( 'safe', $url, $args ); return $GLOBALS['response']; }
function wp_remote_request( string $url, array $args ) { $GLOBALS['request'] = array( 'local', $url, $args ); return $GLOBALS['response']; }
require dirname( __DIR__ ) . '/src/ai/class-description-prompt.php';
require dirname( __DIR__ ) . '/src/ai/class-assistant-prompt.php';
require dirname( __DIR__ ) . '/src/ai/class-provider-request.php';
require dirname( __DIR__ ) . '/src/ai/class-provider-response.php';
require dirname( __DIR__ ) . '/src/reports/class-report-type.php';
require dirname( __DIR__ ) . '/src/ai/class-report-access.php';
require dirname( __DIR__ ) . '/src/ai/class-provider-client.php';
$client = new \FeuerEinsatz\Ai\Provider_Client();
$GLOBALS['allowed'] = false;
if ( ! $client->ollama_models( 'http://127.0.0.1:11434' ) instanceof WP_Error || isset( $GLOBALS['request'] ) ) throw new RuntimeException( 'Unauthorized network request was allowed.' );
$GLOBALS['allowed'] = true;
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'models' => array( array( 'name' => 'example' ) ) ) ) );
if ( array( 'example' ) !== $client->ollama_models( 'http://127.0.0.1:11434' ) || 'local' !== $GLOBALS['request'][0] || 0 !== $GLOBALS['request'][2]['redirection'] ) throw new RuntimeException( 'Local Ollama request failed.' );
$text = str_repeat( 'Einsatz ', 30 );
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => $text ) ) ) ) ) );
if ( trim( $text ) !== $client->generate( 'openai', 'model', 'secret', array( 'category' => 'Brand' ) ) || 'safe' !== $GLOBALS['request'][0] || 0 !== $GLOBALS['request'][2]['redirection'] ) throw new RuntimeException( 'Cloud generation request failed.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => 'Noch nicht verfügbar.' ) ) ) ) ) );
if ( 'Noch nicht verfügbar.' !== $client->answer_question( 'openai', 'model', 'secret', 'Wie funktioniert die Sicherung?' ) ) throw new RuntimeException( 'A short assistant answer was rejected.' );
$request_body = json_decode( $GLOBALS['request'][2]['body'], true );
if ( ! str_contains( $request_body['messages'][0]['content'], 'noch nicht fertig' ) || 'Wie funktioniert die Sicherung?' !== $request_body['messages'][1]['content'] ) throw new RuntimeException( 'The assistant did not receive grounded context and the requested question.' );
$GLOBALS['response'] = array( 'status' => 200, 'body' => json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => $text ) ) ) ) ) );
$GLOBALS['allowed'] = false; $GLOBALS['can_edit'] = true; $GLOBALS['report'] = new WP_Post();
if ( trim( $text ) !== $client->generate_for_report( 7, 'openai', 'model', 'secret', array( 'category' => 'Brand' ) ) ) throw new RuntimeException( 'Authorized editor could not request draft.' );
unset( $GLOBALS['request'] ); $GLOBALS['report']->post_status = 'publish';
if ( ! $client->generate_for_report( 7, 'openai', 'model', 'secret', array( 'category' => 'Brand' ) ) instanceof WP_Error || isset( $GLOBALS['request'] ) ) throw new RuntimeException( 'Published report allowed AI request.' );
$GLOBALS['report']->post_status = 'draft'; $GLOBALS['can_edit'] = false;
if ( ! $client->generate_for_report( 7, 'openai', 'model', 'secret', array( 'category' => 'Brand' ) ) instanceof WP_Error || isset( $GLOBALS['request'] ) ) throw new RuntimeException( 'Unauthorized editor could request AI draft.' );
$GLOBALS['allowed'] = true;
$GLOBALS['response'] = new WP_Error( 'http', 'Connection refused' );
$failed = $client->ollama_models( 'http://127.0.0.1:11434' );
if ( ! $failed instanceof WP_Error || ! str_contains( $failed->message, 'Connection refused' ) ) throw new RuntimeException( 'Connection error was not preserved.' );
echo "AI provider client OK\n";
