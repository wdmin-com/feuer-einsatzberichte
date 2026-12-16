<?php
/**
 * Hinweise: duplicate detection, hiding until the content changes, cron heartbeat states.
 *
 * Run: php tests/advisor-rules.php
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	function __( string $t, string $d = '' ): string { return $t; }
	function get_option( string $n, $d = false ) { return $GLOBALS['options'][ $n ] ?? $d; }
	function add_option( string $n, $v, $x = '', $a = null ): bool { $GLOBALS['options'][ $n ] = $v; return true; }
	function update_option( string $n, $v, $a = null ): bool { $GLOBALS['options'][ $n ] = $v; return true; }
	require dirname( __DIR__ ) . '/src/core/class-advisor.php';
	require dirname( __DIR__ ) . '/src/core/class-cron-heartbeat.php';
	use FeuerEinsatz\Core\Advisor;
	use FeuerEinsatz\Core\Cron_Heartbeat;

	$fail = 0;
	$eq = static function ( string $what, $expected, $actual ) use ( &$fail ): void {
		if ( $expected !== $actual ) { $fail++; echo "FAIL {$what}: expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n"; }
	};

	$rows = array(
		array( 'id' => 10, 'date' => '2026-12-03', 'time' => '14:10', 'street' => 'Lüttkamp' ),
		array( 'id' => 11, 'date' => '2026-12-03', 'time' => '14:40', 'street' => 'lüttkamp ' ),
		array( 'id' => 12, 'date' => '2026-12-03', 'time' => '20:00', 'street' => 'Lüttkamp' ),      // Same street, 6 hours later: a new call.
		array( 'id' => 13, 'date' => '2026-12-04', 'time' => '14:10', 'street' => 'Lüttkamp' ),      // Next day.
		array( 'id' => 14, 'date' => '2026-12-05', 'time' => '', 'street' => 'Elbgaustraße' ),
		array( 'id' => 15, 'date' => '2026-12-05', 'time' => '09:00', 'street' => 'Elbgaustr.' ),    // Spelling variant, one time unknown.
		array( 'id' => 16, 'date' => '', 'time' => '', 'street' => 'Lüttkamp' ),                      // No date: never compared.
		array( 'id' => 17, 'date' => '2026-12-03', 'time' => '14:15', 'street' => '' ),              // No street: never compared.
	);
	$eq( 'duplicates', array( array( 10, 11 ), array( 14, 15 ) ), Advisor::find_duplicates( $rows ) );
	$eq( 'no duplicates', array(), Advisor::find_duplicates( array( $rows[0], $rows[3] ) ) );

	// Hidden until snooze ends; a dismissed hint returns when its signature changes.
	$hint  = array( 'id' => 'stale', 'sig' => 'a' );
	$eq( 'not hidden', false, Advisor::is_hidden( $hint, array() ) );
	$eq( 'dismissed', true, Advisor::is_hidden( $hint, array( 'stale' => array( 'sig' => 'a', 'until' => 0 ) ) ) );
	$eq( 'dismissed but changed', false, Advisor::is_hidden( array( 'id' => 'stale', 'sig' => 'b' ), array( 'stale' => array( 'sig' => 'a', 'until' => 0 ) ) ) );
	$eq( 'snoozed', true, Advisor::is_hidden( $hint, array( 'stale' => array( 'sig' => 'a', 'until' => time() + 60 ) ) ) );
	$eq( 'snooze over', false, Advisor::is_hidden( $hint, array( 'stale' => array( 'sig' => 'a', 'until' => time() - 60 ) ) ) );

	// Settings bounds.
	$s = Advisor::sanitize( array( 'stale_days' => 0, 'digest' => 'off', 'digest_weekday' => 9 ) );
	$eq( 'stale min', 1, $s['stale_days'] );
	$eq( 'digest off', 'off', $s['digest'] );
	$eq( 'weekday max', 7, $s['digest_weekday'] );
	$eq( 'digest default', 'weekly', Advisor::sanitize( array() )['digest'] );

	// Heartbeat: waiting right after installation, stale after 45 minutes without a beat.
	$now = 1_800_000_000;
	$GLOBALS['options'] = array( Cron_Heartbeat::FIRST_SEEN => $now - 600 );
	$eq( 'waiting', 'waiting', Cron_Heartbeat::status( $now )['state'] );
	$GLOBALS['options'] = array( Cron_Heartbeat::FIRST_SEEN => $now - 7200 );
	$eq( 'never', 'never', Cron_Heartbeat::status( $now )['state'] );
	$GLOBALS['options'][ Cron_Heartbeat::OPTION ] = $now - 300;
	$eq( 'ok', 'ok', Cron_Heartbeat::status( $now )['state'] );
	$GLOBALS['options'][ Cron_Heartbeat::OPTION ] = $now - 3600;
	$eq( 'stale', 'stale', Cron_Heartbeat::status( $now )['state'] );

	if ( $fail ) { exit( 1 ); }
	echo "Advisor rules OK\n";
}
