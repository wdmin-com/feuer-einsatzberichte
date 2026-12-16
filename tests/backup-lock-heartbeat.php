<?php
/**
 * The backup/restore lock is extended while a long operation works, and only by its holder.
 *
 * Run: php tests/backup-lock-heartbeat.php
 */
namespace FeuerEinsatz\Backup {
	function time(): int { return $GLOBALS['now']; }
}
namespace FeuerEinsatz\Media {
	final class Path_Policy { public static function private_root() { return sys_get_temp_dir(); } }
}
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain = '' ): string { return $text; }
	function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
	function wp_generate_uuid4(): string { return bin2hex( random_bytes( 8 ) ); }
	function wp_cache_delete( $k, $g ) { return true; }
	function get_option( string $n, $d = false ) { return $GLOBALS['options'][ $n ] ?? $d; }
	function add_option( string $n, $v, $x = '', $a = null ): bool { if ( isset( $GLOBALS['options'][ $n ] ) ) return false; $GLOBALS['options'][ $n ] = $v; return true; }
	function update_option( string $n, $v, $a = null ): bool { $GLOBALS['options'][ $n ] = $v; return true; }
	function delete_option( string $n ): bool { unset( $GLOBALS['options'][ $n ] ); return true; }
	require dirname( __DIR__ ) . '/src/backup/class-backup-store.php';
	use FeuerEinsatz\Backup\Backup_Store;

	$GLOBALS['options'] = array();
	$GLOBALS['now']     = 1000;
	$token = Backup_Store::lock( 'Sicherung' );
	if ( is_wp_error( $token ) || ! Backup_Store::holds_lock() ) throw new RuntimeException( 'Lock not taken.' );
	$first = $GLOBALS['options'][ Backup_Store::LOCK_OPTION ]['expires'];
	$GLOBALS['now'] = 1030;
	Backup_Store::heartbeat();
	if ( $first !== $GLOBALS['options'][ Backup_Store::LOCK_OPTION ]['expires'] ) throw new RuntimeException( 'Heartbeat wrote more than once a minute.' );
	// Long run: without heartbeats the lock would expire after LOCK_TTL.
	for ( $GLOBALS['now'] = 1000; $GLOBALS['now'] < 1000 + 3 * Backup_Store::LOCK_TTL; $GLOBALS['now'] += 120 ) {
		Backup_Store::heartbeat();
	}
	if ( ! is_wp_error( Backup_Store::lock( 'Wiederherstellung' ) ) ) throw new RuntimeException( 'A second operation took the lock of a running one.' );
	Backup_Store::unlock( $token );
	if ( isset( $GLOBALS['options'][ Backup_Store::LOCK_OPTION ] ) || Backup_Store::holds_lock() ) throw new RuntimeException( 'Lock not released.' );
	// A request that does not hold the lock never extends someone else's.
	$GLOBALS['options'][ Backup_Store::LOCK_OPTION ] = array( 'token' => 'other', 'purpose' => 'x', 'expires' => 5 );
	$GLOBALS['now'] += 1000;
	Backup_Store::heartbeat();
	if ( 5 !== $GLOBALS['options'][ Backup_Store::LOCK_OPTION ]['expires'] ) throw new RuntimeException( 'Foreign lock extended.' );
	// An expired foreign lock can be taken over.
	if ( is_wp_error( Backup_Store::lock( 'Sicherung' ) ) ) throw new RuntimeException( 'Expired lock not taken over.' );
	echo "Backup lock heartbeat OK\n";
}
