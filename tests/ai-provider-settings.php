<?php
define( 'ABSPATH', __DIR__ );
define( 'FEUER_EINSATZ_OPENAI_API_KEY', 'private-key' );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
function wp_parse_url( string $url ) { return parse_url( $url ); }
function get_option( string $name, $default = null ) { return $GLOBALS['options'][ $name ] ?? $default; }
function update_option( string $name, $value, bool $autoload ): bool { $GLOBALS['options'][ $name ] = $value; return true; }
require dirname( __DIR__ ) . '/src/ai/class-provider-request.php';
require dirname( __DIR__ ) . '/src/ai/class-provider-settings.php';
$settings = new \FeuerEinsatz\Ai\Provider_Settings();
$GLOBALS['allowed'] = false;
if ( ! $settings->get() instanceof WP_Error || ! $settings->key( 'openai' ) instanceof WP_Error ) throw new RuntimeException( 'Unauthorized settings access was allowed.' );
$GLOBALS['allowed'] = true;
$input = array( 'enabled' => true, 'provider' => 'openai', 'model' => 'example', 'ollama_base' => 'http://127.0.0.1:11434/' );
if ( true !== $settings->save( $input ) || 'private-key' !== $settings->key( 'openai' ) || str_contains( json_encode( $settings->get() ), 'private-key' ) ) throw new RuntimeException( 'Settings or secret handling failed.' );
$input['provider'] = 'ollama'; $input['ollama_base'] = 'http://public.example.test';
if ( ! $settings->save( $input ) instanceof WP_Error ) throw new RuntimeException( 'Unsafe Ollama setting was accepted.' );
echo "AI provider settings OK\n";
