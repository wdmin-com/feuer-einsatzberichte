<?php
/**
 * Switching back to a saved plugin version never leaves old data with new code:
 * code is prepared before data changes, and a failed code swap undoes the data step.
 *
 * Run: php tests/version-rollback-order.php
 */
namespace FeuerEinsatz\Backup {
	final class Backup_Store {
		public static function directory( string $n ) { $d = $GLOBALS['root'] . '/private/' . $n; @mkdir( $d, 0777, true ); return $d; }
		public static function remove_tree( string $d ): void { if ( is_dir( $d ) ) { exec( 'rm -rf ' . escapeshellarg( $d ) ); } }
	}
	final class Snapshot_Writer { public static function protect_directory( string $d ): void {} }
	final class Snapshot_Scope { public static function safe_relative( string $r ): bool { return ! str_contains( $r, '..' ); } }
	final class Restore_Engine {
		public const HISTORY_OPTION = 'feuer_einsatz_restore_history';
		public function plan( string $f ) { $GLOBALS['calls'][] = 'plan'; return array( 'id' => 'p1', 'conflicts' => array() ); }
		public function apply( string $id, bool $schema ) {
			$GLOBALS['calls'][] = 'apply';
			$GLOBALS['code_at_apply'] = is_dir( $GLOBALS['staging_glob'] ) ? glob( $GLOBALS['staging_glob'] ) : array();
			$GLOBALS['options']['feuer_einsatz_schema_version'] = '1.0';
			return array( 'id' => 'r1' );
		}
		public function rollback( string $id, bool $force ) { $GLOBALS['calls'][] = 'rollback:' . $id . ':' . ( $force ? 'force' : '' ); return array( 'id' => 'rollback-' . $id ); }
	}
}
namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['root'] = sys_get_temp_dir() . '/fe-version-' . bin2hex( random_bytes( 4 ) );
	mkdir( $GLOBALS['root'] . '/wp-content/plugins/feuer-einsatzberichte', 0777, true );
	define( 'WP_CONTENT_DIR', $GLOBALS['root'] . '/wp-content' );
	define( 'FEUER_EINSATZ_DIR', $GLOBALS['root'] . '/wp-content/plugins/feuer-einsatzberichte/' );
	define( 'FEUER_EINSATZ_FILE', $GLOBALS['root'] . '/wp-content/plugins/feuer-einsatzberichte/feuer-einsatzberichte.php' );
	define( 'FEUER_EINSATZ_VERSION', '3.5.0-rc.2' );
	class WP_Error {
		private array $errors = array();
		public function __construct( string $code = '', string $message = '' ) { if ( '' !== $code ) $this->errors[ $code ][] = $message; }
		public function add( string $code, string $message ): void { $this->errors[ $code ][] = $message; }
		public function get_error_code(): string { return (string) array_key_first( $this->errors ); }
		public function get_error_codes(): array { return array_keys( $this->errors ); }
		public function get_error_message(): string { return (string) ( reset( $this->errors )[0] ?? '' ); }
	}
	function __( string $t, string $d = '' ): string { return $t; }
	function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function wp_mkdir_p( string $d ): bool { return is_dir( $d ) || mkdir( $d, 0777, true ); }
	function get_option( $n, $d = false ) { return $GLOBALS['options'][ $n ] ?? $d; }
	function update_option( $n, $v, $a = null ) { $GLOBALS['options'][ $n ] = $v; return true; }
	function delete_option( $n ) { unset( $GLOBALS['options'][ $n ] ); return true; }
	require dirname( __DIR__ ) . '/src/backup/class-version-store.php';
	use FeuerEinsatz\Backup\Version_Store;

	$plugin = rtrim( FEUER_EINSATZ_DIR, '/' );
	file_put_contents( $plugin . '/feuer-einsatzberichte.php', "<?php // old 3.4\n" );
	file_put_contents( $plugin . '/index.php', "<?php\n" );
	$GLOBALS['options']      = array( 'feuer_einsatz_schema_version' => '2.0' );
	$GLOBALS['staging_glob'] = WP_CONTENT_DIR . '/upgrade';
	$store = new Version_Store();
	$old   = $store->save_current( 'feuer-einsatz-backup-20261211-100000-pre-update-abcdef12.zip' );
	if ( is_wp_error( $old ) ) throw new RuntimeException( 'Version copy failed.' );
	file_put_contents( $plugin . '/feuer-einsatzberichte.php', "<?php // new 3.5\n" );

	// 1. Successful switch: the code was already unpacked when the data changed, and the old code is in place afterwards.
	$GLOBALS['calls'] = array();
	$result = $store->rollback( $old['file'] );
	if ( is_wp_error( $result ) ) throw new RuntimeException( 'Rollback failed: ' . $result->get_error_message() );
	if ( array( 'plan', 'apply' ) !== $GLOBALS['calls'] || ! $GLOBALS['code_at_apply'] ) throw new RuntimeException( 'Data changed before the code was prepared.' );
	if ( "<?php // old 3.4\n" !== file_get_contents( $plugin . '/feuer-einsatzberichte.php' ) ) throw new RuntimeException( 'Old code not in place.' );

	// 2. The swap fails (plugin folder cannot be moved): the data step is undone and the schema number restored.
	file_put_contents( $plugin . '/feuer-einsatzberichte.php', "<?php // new 3.5\n" );
	$GLOBALS['options']['feuer_einsatz_schema_version'] = '2.0';
	$GLOBALS['calls'] = array();
	// Occupy the names the switch would move the current folder to, so that the move fails.
	for ( $t = time() - 1; $t < time() + 30; $t++ ) {
		$blocker = WP_CONTENT_DIR . '/upgrade/feuer-einsatz-replaced-' . gmdate( 'YmdHis', $t );
		@mkdir( $blocker, 0777, true );
		file_put_contents( $blocker . '/keep', 'x' );
	}
	$failed = $store->rollback( $old['file'] );
	if ( ! is_wp_error( $failed ) || 'feuer_einsatz_version_swap_failed' !== $failed->get_error_code() ) throw new RuntimeException( 'Swap failure not reported.' );
	if ( ! in_array( 'rollback:r1:force', $GLOBALS['calls'], true ) || ! in_array( 'feuer_einsatz_version_data_undone', $failed->get_error_codes(), true ) ) throw new RuntimeException( 'Data not returned after failed code swap.' );
	if ( '2.0' !== $GLOBALS['options']['feuer_einsatz_schema_version'] ) throw new RuntimeException( 'Schema number of the running code not restored.' );
	if ( "<?php // new 3.5\n" !== file_get_contents( $plugin . '/feuer-einsatzberichte.php' ) ) throw new RuntimeException( 'Current code lost.' );

	// 3. The target version survives the pruning of old copies made during the switch.
	for ( $i = 0; $i < 6; $i++ ) { // Copies made in the same second must not overwrite each other.
		$copy = $store->save_current( '', $old['file'] );
		if ( is_wp_error( $copy ) ) throw new RuntimeException( 'Copy failed.' );
	}
	if ( ! in_array( $old['file'], array_column( $store->all(), 'file' ), true ) ) throw new RuntimeException( 'Target version pruned.' );
	exec( 'rm -rf ' . escapeshellarg( $GLOBALS['root'] ) );
	echo "Version rollback order OK\n";
}
