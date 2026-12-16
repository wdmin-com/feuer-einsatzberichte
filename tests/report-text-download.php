<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function get_error_messages(): array { return array( 'Ausführlicher Testfehler 1', 'Ausführlicher Testfehler 2' ); } }
	class Download_Die extends \Exception { public function __construct( public string $body, public array $options ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function esc_html__( string $text, string $domain ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
	function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function wp_unslash( $value ) { return $value; }
	function check_admin_referer( string $action ): void { $GLOBALS['nonce_action'] = $action; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_die( string $message, string $title = '', array $options = array() ): never { throw new Download_Die( $message, $options ); }
	function nocache_headers(): void { $GLOBALS['nocache'] = true; }
}
namespace FeuerEinsatz\Sync {
	class Report_Text_Export { public function prepare( int $id ) { return $GLOBALS['result']; } }
	function header( string $value ): void { $GLOBALS['headers'][] = $value; }
}
namespace {
	require dirname( __DIR__ ) . '/src/sync/class-report-text-download.php';
	$_POST = array( 'report_id' => '42' ); $GLOBALS['allowed'] = false;
	try { \FeuerEinsatz\Sync\Report_Text_Download::handle(); } catch ( Download_Die $error ) { if ( 403 !== $error->options['response'] ) throw $error; }
	$GLOBALS['allowed'] = true; $_POST['report_id'] = '../42';
	try { \FeuerEinsatz\Sync\Report_Text_Download::handle(); } catch ( Download_Die $error ) { if ( 400 !== $error->options['response'] ) throw $error; }
	$_POST['report_id'] = '42'; $GLOBALS['result'] = new WP_Error();
	try { \FeuerEinsatz\Sync\Report_Text_Download::handle(); } catch ( Download_Die $error ) { if ( ! str_contains( $error->body, 'Ausführlicher Testfehler 1' ) || ! str_contains( $error->body, 'Ausführlicher Testfehler 2' ) ) throw $error; }
	$GLOBALS['result'] = array( 'filename' => '../42.txt', 'content' => 'private text' );
	try { \FeuerEinsatz\Sync\Report_Text_Download::handle(); } catch ( Download_Die $error ) { if ( 500 !== $error->options['response'] ) throw $error; }
	$GLOBALS['result'] = array( 'filename' => '42-11-2025.txt', 'content' => 'private text' );
	ob_start();
	register_shutdown_function( static function (): void {
		$content = ob_get_clean();
		if ( 'private text' !== $content || empty( $GLOBALS['nocache'] ) || 'feuer_einsatz_download_report_text_42' !== $GLOBALS['nonce_action'] || ! in_array( 'Content-Disposition: attachment; filename="42-11-2025.txt"', $GLOBALS['headers'], true ) ) { fwrite( STDERR, 'Download headers or body invalid.' ); exit( 1 ); }
		echo "Authenticated report text download OK\n";
	} );
	\FeuerEinsatz\Sync\Report_Text_Download::handle();
}
