<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_parse_url( string $url ) { return parse_url( $url ); }
require dirname( __DIR__ ) . '/src/ai/class-provider-request.php';
$builder = new \FeuerEinsatz\Ai\Provider_Request();
$prompt = array( 'system' => 'System', 'user' => 'Test' );
$openai = $builder->build( 'openai', 'example-model', 'secret', $prompt );
$claude = $builder->build( 'claude', 'example-model', 'secret', $prompt );
$deepseek = $builder->build( 'deepseek', 'example-model', 'secret', $prompt );
$local = $builder->build( 'ollama', 'example-model', '', $prompt, 'http://127.0.0.1:11434' );
$remote = $builder->build( 'ollama', 'example-model', '', $prompt, 'https://ollama.example.test' );
if ( $openai['url'] !== 'https://api.openai.com/v1/chat/completions' || $claude['headers']['x-api-key'] !== 'secret' || $deepseek['url'] !== 'https://api.deepseek.com/chat/completions' || $local['url'] !== 'http://127.0.0.1:11434/api/chat' || $remote['body']['stream'] !== false ) throw new RuntimeException( 'Provider request format is invalid.' );
foreach ( array( 'http://public.example.test', 'http://user:pass@localhost:11434', 'https://example.test/?token=secret' ) as $url ) if ( ! $builder->build( 'ollama', 'model', '', $prompt, $url ) instanceof WP_Error ) throw new RuntimeException( 'Unsafe Ollama URL was accepted.' );
if ( ! $builder->build( 'openai', 'model', '', $prompt ) instanceof WP_Error ) throw new RuntimeException( 'Missing API key was accepted.' );
$models = $builder->ollama_models( 'http://127.0.0.1:11434/' );
if ( ! is_array( $models ) || 'http://127.0.0.1:11434/api/tags' !== $models['url'] || ! $builder->ollama_models( 'http://public.example.test' ) instanceof WP_Error ) throw new RuntimeException( 'Ollama model-list request validation failed.' );
$authenticated = $builder->ollama_models( 'https://ollama.example.test', 'token' );
if ( ! is_array( $authenticated ) || 'Bearer token' !== $authenticated['headers']['Authorization'] || ! $builder->ollama_models( 'http://127.0.0.1:11434', 'token' ) instanceof WP_Error ) throw new RuntimeException( 'Ollama token protection failed.' );
echo "AI provider request formats OK\n";
