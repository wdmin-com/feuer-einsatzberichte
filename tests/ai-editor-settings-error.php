<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function get_error_messages(): array { return array( 'Fehler eins <code>', 'Fehler zwei & mehr' ); } }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function esc_html__( string $text, string $domain ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
}
namespace FeuerEinsatz\Ai { class Report_Access { public static function allowed( int $id ): bool { return $GLOBALS['allowed']; } } class Provider_Settings { public function get_for_report( int $id ) { return new \WP_Error(); } } }
namespace {
	require dirname( __DIR__ ) . '/src/ai/class-ai-admin.php';
	$allowed = true;
	ob_start(); \FeuerEinsatz\Ai\Ai_Admin::render_editor( 42 ); $html = ob_get_clean();
	if ( ! str_contains( $html, 'Fehler eins &lt;code&gt;' ) || ! str_contains( $html, 'Fehler zwei &amp; mehr' ) ) throw new \RuntimeException( 'Editor concealed or failed to escape complete settings errors.' );
	$allowed = false;
	ob_start(); \FeuerEinsatz\Ai\Ai_Admin::render_editor( 42 ); $html = ob_get_clean();
	if ( '' !== $html ) throw new \RuntimeException( 'Settings error shown without report edit permission.' );
	echo "AI editor settings errors visible\n";
}
