<?php
/**
 * Files of a report are removed from external targets once it is no longer published or deleted.
 *
 * Run: php tests/remote-report-removal.php
 */
namespace FeuerEinsatz\Remote {
	interface Remote_Target { public function id(): string; public function label(): string; public function ready(): bool; public function put( string $l, string $r ); public function list( string $d ); public function delete( string $r ); public function test(); }
	abstract class Fake_Target implements Remote_Target {
		public function label(): string { return $this->id(); }
		public function ready(): bool { return in_array( $this->id(), $GLOBALS['ready'], true ); }
		public function put( string $l, string $r ) { $GLOBALS['files'][ $this->id() ][ $r ] = true; return array( 'size' => 1 ); }
		public function list( string $d ) { return array(); }
		public function delete( string $r ) {
			if ( in_array( $this->id(), $GLOBALS['broken'], true ) ) return new \WP_Error( 'down', 'Server nicht erreichbar' );
			unset( $GLOBALS['files'][ $this->id() ][ $r ] );
			return true;
		}
		public function test() { return true; }
	}
	final class Ftp_Target extends Fake_Target { public function id(): string { return 'ftp'; } }
	final class OneDrive_Target extends Fake_Target { public function id(): string { return 'onedrive'; } }
	final class Google_Drive_Target extends Fake_Target { public function id(): string { return 'gdrive'; } }
	final class Remote_Settings { public static function all(): array { return $GLOBALS['settings']; } }
}
namespace FeuerEinsatz\Reports { final class Report_Type { public const NAME = 'feuer_einsatz'; } }
namespace FeuerEinsatz\Maps { final class Static_Map { public static function directory( int $id ) { return '/nonexistent/' . $id; } } }
namespace FeuerEinsatz\Backup { final class Backup_Store {} }
namespace FeuerEinsatz\Sync { final class Report_Text_Export { public function prepare( int $id ) { return array( 'filename' => '7-12-2026.txt', 'content' => 'Adresse, Koordinaten, Personen' ); } } }
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } public function get_error_message(): string { return $this->message; } }
	function __( string $t, string $d = '' ): string { return $t; }
	function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
	function current_user_can( $c ): bool { return true; }
	function get_option( $n, $d = false ) { return $GLOBALS['options'][ $n ] ?? $d; }
	function update_option( $n, $v, $a = null ) { $GLOBALS['options'][ $n ] = $v; return true; }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function get_post_type( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ]->post_type : false; }
	function get_post_meta( $id, $k, $s ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
	function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
	function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
	function wp_is_post_revision( $id ) { return false; }
	function wp_is_post_autosave( $id ) { return false; }
	function wp_next_scheduled( $h, $a ) { return false; }
	function wp_schedule_single_event( $t, $h, $a ) { $GLOBALS['events'][] = array( $h, $a ); return true; }
	function wp_tempnam( $n ) { return tempnam( sys_get_temp_dir(), 'fe' ); }
	function add_action() {}
	require dirname( __DIR__ ) . '/src/remote/class-remote-sync.php';
	use FeuerEinsatz\Remote\Remote_Sync;

	foreach ( array( 'options', 'meta', 'events', 'files', 'broken' ) as $k ) $GLOBALS[ $k ] = array();
	$GLOBALS['ready']    = array( 'ftp', 'gdrive' );
	$GLOBALS['settings'] = array( 'send_reports' => true, 'run_as' => 0 );
	$GLOBALS['posts'][7] = (object) array( 'ID' => 7, 'post_type' => 'feuer_einsatz', 'post_status' => 'publish' );

	Remote_Sync::run_report( 7 );
	if ( empty( $GLOBALS['files']['ftp']['einsaetze/7-12-2026.txt'] ) || empty( $GLOBALS['files']['gdrive']['einsaetze/7-12-2026.txt'] ) ) throw new RuntimeException( 'Report not uploaded.' );

	// Unpublished while sending is switched off: the change must still schedule the removal.
	$GLOBALS['posts'][7]->post_status = 'draft';
	$GLOBALS['settings']['send_reports'] = false;
	Remote_Sync::on_report_change( 7 );
	if ( Remote_Sync::HOOK_REPORT !== ( $GLOBALS['events'][0][0] ?? '' ) ) throw new RuntimeException( 'Unpublishing did not schedule removal.' );
	$GLOBALS['broken'] = array( 'gdrive' );
	$result = Remote_Sync::run_report( 7 );
	if ( isset( $GLOBALS['files']['ftp']['einsaetze/7-12-2026.txt'] ) ) throw new RuntimeException( 'FTP file left after unpublishing.' );
	$left = $GLOBALS['meta'][7][ Remote_Sync::FILES_META ] ?? array();
	if ( array_keys( $left ) !== array( 'gdrive' ) || ! isset( $result['removed']['ftp'] ) ) throw new RuntimeException( 'Failed target not kept for retry.' );
	$retry = end( $GLOBALS['events'] );
	if ( Remote_Sync::HOOK_REMOVE !== $retry[0] || array_keys( $retry[1][1] ) !== array( 'gdrive' ) ) throw new RuntimeException( 'Failed removal not retried.' );

	// Retry succeeds; then permanent deletion of another report removes its files too.
	$GLOBALS['broken'] = array();
	Remote_Sync::run_report( 7 );
	if ( isset( $GLOBALS['files']['gdrive']['einsaetze/7-12-2026.txt'] ) || isset( $GLOBALS['meta'][7][ Remote_Sync::FILES_META ] ) ) throw new RuntimeException( 'Retry did not remove the Drive file.' );

	$GLOBALS['posts'][8] = (object) array( 'ID' => 8, 'post_type' => 'feuer_einsatz', 'post_status' => 'publish' );
	$GLOBALS['settings']['send_reports'] = true;
	Remote_Sync::run_report( 8 );
	$GLOBALS['events'] = array();
	Remote_Sync::on_report_delete( 8 );
	[ $hook, $args ] = $GLOBALS['events'][0];
	if ( Remote_Sync::HOOK_REMOVE !== $hook ) throw new RuntimeException( 'Deletion did not schedule removal.' );
	unset( $GLOBALS['posts'][8], $GLOBALS['meta'][8] );
	Remote_Sync::run_remove( ...$args );
	if ( ! empty( $GLOBALS['files']['ftp'] ) || ! empty( $GLOBALS['files']['gdrive'] ) ) throw new RuntimeException( 'Files of a deleted report remained.' );

	// A published report with sending switched off is not uploaded.
	$GLOBALS['settings']['send_reports'] = false;
	$GLOBALS['posts'][7]->post_status = 'publish';
	$r = Remote_Sync::run_report( 7 );
	if ( ( $r['skipped'] ?? '' ) !== 'disabled' ) throw new RuntimeException( 'Upload ran although sending is off.' );
	echo "Remote report removal OK\n";
}
