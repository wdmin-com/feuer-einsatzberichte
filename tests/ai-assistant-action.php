<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } }
	class Json_Result extends \Exception { public function __construct( public bool $success, public array $data, public int $status ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function check_ajax_referer( string $action, string $field, bool $die ): bool { return $GLOBALS['nonce']; }
	function wp_unslash( $value ) { return $value; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_send_json_error( array $data, int $status ): never { throw new Json_Result( false, $data, $status ); }
	function wp_send_json_success( array $data ): never { throw new Json_Result( true, $data, 200 ); }
}
namespace FeuerEinsatz\Ai {
	class Provider_Settings { public function get(): array { return array( 'enabled' => $GLOBALS['enabled'], 'provider' => 'ollama', 'model' => 'test', 'ollama_base' => 'http://127.0.0.1:11434' ); } public function key( string $provider ): string { return ''; } }
	class Provider_Client { public function answer_question( string $provider, string $model, string $key, $question, string $base ): string { $GLOBALS['question'] = $question; return 'Antwort'; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/ai/class-ai-admin.php';
	$_POST = array( 'question' => 'Wie erstelle ich einen Bericht?' );
	$GLOBALS['allowed'] = false; $GLOBALS['nonce'] = true; $GLOBALS['enabled'] = true;
	try { \FeuerEinsatz\Ai\Ai_Admin::question(); } catch ( Json_Result $result ) { if ( $result->success || 403 !== $result->status ) throw new \RuntimeException( 'Unauthorized assistant request succeeded.' ); }
	$GLOBALS['allowed'] = true; $GLOBALS['nonce'] = false;
	try { \FeuerEinsatz\Ai\Ai_Admin::question(); } catch ( Json_Result $result ) { if ( $result->success || 403 !== $result->status ) throw new \RuntimeException( 'Invalid nonce accepted.' ); }
	$GLOBALS['nonce'] = true; $GLOBALS['enabled'] = false;
	try { \FeuerEinsatz\Ai\Ai_Admin::question(); } catch ( Json_Result $result ) { if ( $result->success || 400 !== $result->status ) throw new \RuntimeException( 'Disabled assistant request succeeded.' ); }
	$GLOBALS['enabled'] = true;
	try { \FeuerEinsatz\Ai\Ai_Admin::question(); } catch ( Json_Result $result ) { if ( ! $result->success || 'Antwort' !== $result->data['text'] ) throw new \RuntimeException( 'Authorized request failed.' ); }
	if ( $_POST['question'] !== $GLOBALS['question'] ) throw new \RuntimeException( 'Question was not passed to the connector.' );
	echo "AI assistant action authorization OK\n";
}
