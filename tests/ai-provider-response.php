<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function wp_strip_all_tags( string $value ): string { return strip_tags( $value ); }
require dirname( __DIR__ ) . '/src/ai/class-description-prompt.php';
require dirname( __DIR__ ) . '/src/ai/class-provider-response.php';
$parser = new \FeuerEinsatz\Ai\Provider_Response();
$text = str_repeat( 'Einsatz ', 30 );
$openai = json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => $text ) ) ) ) );
$claude = json_encode( array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => $text ) ) ) );
$ollama = json_encode( array( 'done' => true, 'done_reason' => 'stop', 'message' => array( 'content' => $text ) ) );
foreach ( array( 'openai' => $openai, 'deepseek' => $openai, 'claude' => $claude, 'ollama' => $ollama ) as $provider => $body ) if ( trim( $text ) !== $parser->description( $provider, 200, $body ) ) throw new RuntimeException( 'Provider response was not parsed: ' . $provider );
$failure = $parser->description( 'openai', 429, json_encode( array( 'error' => array( 'message' => 'Rate limit reached' ) ) ) );
if ( ! $failure instanceof WP_Error || ! str_contains( $failure->message, 'Rate limit reached' ) ) throw new RuntimeException( 'Provider error was hidden.' );
$html_failure = $parser->description( 'openai', 502, '<p>Gateway unavailable</p>' );
if ( ! $html_failure instanceof WP_Error || ! str_contains( $html_failure->message, '502' ) || ! str_contains( $html_failure->message, 'Gateway unavailable' ) ) throw new RuntimeException( 'Non-JSON provider error was hidden.' );
$partial = json_encode( array( 'choices' => array( array( 'finish_reason' => 'length', 'message' => array( 'content' => $text ) ) ) ) );
if ( ! $parser->description( 'openai', 200, $partial ) instanceof WP_Error ) throw new RuntimeException( 'Incomplete response was accepted.' );
$models = $parser->ollama_models( 200, json_encode( array( 'models' => array( array( 'name' => 'model:latest' ), array( 'name' => 'model:latest' ) ) ) ) );
if ( array( 'model:latest' ) !== $models || ! $parser->ollama_models( 200, '{}' ) instanceof WP_Error ) throw new RuntimeException( 'Ollama model listing was not validated.' );
$model_error = $parser->ollama_models( 503, json_encode( array( 'error' => 'Model server unavailable' ) ) );
if ( ! $model_error instanceof WP_Error || ! str_contains( $model_error->message, 'Model server unavailable' ) ) throw new RuntimeException( 'Ollama model error detail was hidden.' );
echo "AI provider response parsing OK\n";
