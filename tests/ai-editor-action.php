<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } }
	class WP_Post { public string $post_type = 'feuer_einsatz'; public string $post_status = 'draft'; }
	class WP_Term { public string $name = 'Brand'; }
	class Json_Result extends \Exception { public function __construct( public bool $success, public array $data, public int $status ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function current_user_can( string $capability, ...$args ): bool { return $GLOBALS['allowed']; }
	function wp_unslash( $value ) { return $value; }
	function absint( $value ): int { return abs( (int) $value ); }
	function check_ajax_referer( string $action, string $field, bool $die ): bool { return $GLOBALS['nonce']; }
	function get_post( int $id ): ?WP_Post { return 7 === $id ? new WP_Post() : null; }
	function get_term( int $id, string $taxonomy ): ?WP_Term { return 2 === $id ? new WP_Term() : null; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_send_json_error( array $data, int $status ): never { throw new Json_Result( false, $data, $status ); }
	function wp_send_json_success( array $data ): never { throw new Json_Result( true, $data, 200 ); }
}
namespace FeuerEinsatz\Reports { class Report_Type { public const NAME = 'feuer_einsatz'; } class Category_Taxonomy { public const NAME = 'feuer_einsatz_category'; } }
namespace FeuerEinsatz\Ai {
	class Provider_Settings { public function get_for_report( int $id ): array { return array( 'enabled' => true, 'provider' => 'ollama', 'model' => 'test', 'ollama_base' => 'http://127.0.0.1:11434' ); } public function key_for_report( int $id, string $provider ): string { return ''; } }
	class Provider_Client { public function generate_for_report( int $id, string $provider, string $model, string $key, array $input, string $base ): string { $GLOBALS['input'] = $input; return str_repeat( 'Einsatz ', 30 ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/ai/class-ai-admin.php';
	require dirname( __DIR__ ) . '/src/ai/class-report-access.php';
	$_POST = array( 'report_id' => '7', 'category_ids' => array( '2' ), 'keywords' => array( 'Rauch' ), 'street' => 'Musterstraße', 'house_number' => '42' );
	$GLOBALS['allowed'] = false; $GLOBALS['nonce'] = true;
	try { \FeuerEinsatz\Ai\Ai_Admin::generate(); } catch ( Json_Result $result ) { if ( $result->success || 403 !== $result->status ) throw new \RuntimeException( 'Unauthorized request succeeded.' ); }
	$GLOBALS['allowed'] = true; $GLOBALS['nonce'] = false;
	try { \FeuerEinsatz\Ai\Ai_Admin::generate(); } catch ( Json_Result $result ) { if ( $result->success || 403 !== $result->status ) throw new \RuntimeException( 'Invalid nonce succeeded.' ); }
	$GLOBALS['nonce'] = true;
	try { \FeuerEinsatz\Ai\Ai_Admin::generate(); } catch ( Json_Result $result ) { if ( ! $result->success || ! isset( $result->data['text'] ) ) throw new \RuntimeException( 'Valid draft request failed.' ); }
	if ( 'Brand' !== $GLOBALS['input']['category'] || 'Musterstraße' !== $GLOBALS['input']['street'] || isset( $GLOBALS['input']['house_number'] ) ) throw new \RuntimeException( 'Draft input contained wrong or private fields.' );
	echo "AI editor request authorization OK\n";
}
