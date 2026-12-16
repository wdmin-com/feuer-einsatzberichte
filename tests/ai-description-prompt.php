<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $text, string $domain ): string { return $text; }
function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
function wp_strip_all_tags( string $value ): string { return strip_tags( $value ); }
function wp_json_encode( $value, int $options = 0 ) { return json_encode( $value, $options ); }
require dirname( __DIR__ ) . '/src/ai/class-description-prompt.php';
$builder = new \FeuerEinsatz\Ai\Description_Prompt();
$prompt = $builder->build( array( 'category' => 'Brand', 'street' => 'Musterstraße', 'date' => '2026-12-04', 'time' => '12:30', 'keywords' => array( 'Rauch', 'Rauch' ), 'house_number' => '99', 'latitude' => '53.123' ) );
if ( ! is_array( $prompt ) || str_contains( $prompt['user'], '53.123' ) || str_contains( $prompt['user'], '99' ) || 1 !== substr_count( $prompt['user'], 'Rauch' ) ) throw new RuntimeException( 'Prompt leaked unrelated private fields or duplicated keywords.' );
if ( ! $builder->build( array() ) instanceof WP_Error || ! $builder->validate_response( 'Kurz' ) instanceof WP_Error ) throw new RuntimeException( 'Incomplete prompt or short response was accepted.' );
$text = str_repeat( 'ä', 200 );
if ( $text !== $builder->validate_response( $text ) ) throw new RuntimeException( 'Valid Unicode response was rejected.' );
echo "AI description prompt OK\n";
