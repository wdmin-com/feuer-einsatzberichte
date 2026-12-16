<?php
/**
 * Automatic backup calendar: "alle N Tage / Wochen / Monate", catch-up of overdue runs,
 * staggered retention, and settings saved by older versions.
 *
 * Run: php tests/backup-schedule.php
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	function __( string $t, string $d = '' ): string { return $t; }
	function sanitize_email( string $e ): string { return trim( $e ); }
	function is_email( string $e ): bool { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
	function get_option( string $n, $d = false ) { return $GLOBALS['options'][ $n ] ?? $d; }
	require dirname( __DIR__ ) . '/src/backup/class-backup-schedule.php';
	require dirname( __DIR__ ) . '/src/backup/class-backup-settings.php';
	use FeuerEinsatz\Backup\Backup_Schedule as S;
	use FeuerEinsatz\Backup\Backup_Settings;

	$tz  = new DateTimeZone( 'Europe/Berlin' );
	$at  = static fn( string $local ): int => ( new DateTimeImmutable( $local, $tz ) )->getTimestamp();
	$fmt = static fn( ?int $ts ): string => null === $ts ? 'null' : ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d H:i D' );
	$fail = 0;
	$eq = static function ( string $what, $expected, $actual ) use ( &$fail ): void {
		if ( $expected !== $actual ) { $fail++; echo "FAIL {$what}: expected {$expected}, got {$actual}\n"; }
	};
	$base = Backup_Settings::sanitize( array() );

	// Off.
	$eq( 'off', 'null', $fmt( S::next_run( array( 'schedule' => 'off' ) + $base, $at( '2026-12-12 10:00' ), null, $tz ) ) );

	// Daily, first run: today 03:00 has passed, so tomorrow.
	$eq( 'daily first', '2026-12-13 03:00 Sun', $fmt( S::next_run( $base, $at( '2026-12-12 10:00' ), null, $tz ) ) );
	$eq( 'daily first before time', '2026-12-12 03:00 Sat', $fmt( S::next_run( $base, $at( '2026-12-12 01:00' ), null, $tz ) ) );
	// Every 3 days after the last run.
	$s = array( 'unit' => 'day', 'every' => 3, 'time' => '02:30' ) + $base;
	$eq( 'every 3 days', '2026-12-15 02:30 Tue', $fmt( S::next_run( $s, $at( '2026-12-12 10:00' ), $at( '2026-12-12 02:31' ), $tz ) ) );
	// Overdue (cron did not run for a week): due time lies in the past, caller runs it at once.
	$due = S::next_run( $s, $at( '2026-12-20 10:00' ), $at( '2026-12-12 02:31' ), $tz );
	$eq( 'overdue stays in past', true, $due < $at( '2026-12-20 10:00' ) );

	// Every 2 weeks on Sunday 03:00.
	$s = array( 'unit' => 'week', 'every' => 2, 'weekday' => 7 ) + $base;
	$eq( 'weekly first', '2026-12-13 03:00 Sun', $fmt( S::next_run( $s, $at( '2026-12-12 10:00' ), null, $tz ) ) );
	$eq( 'weekly first on the day after time', '2026-12-20 03:00 Sun', $fmt( S::next_run( $s, $at( '2026-12-13 04:00' ), null, $tz ) ) );
	$eq( 'every 2 weeks', '2026-12-27 03:00 Sun', $fmt( S::next_run( $s, $at( '2026-12-14 10:00' ), $at( '2026-12-13 03:01' ), $tz ) ) );

	// Monthly on the 1st, across a year end and a DST change.
	$s = array( 'unit' => 'month', 'every' => 1, 'monthday' => 1, 'time' => '02:00' ) + $base;
	$eq( 'monthly first', '2027-01-01 02:00 Fri', $fmt( S::next_run( $s, $at( '2026-12-12 10:00' ), null, $tz ) ) );
	$s['every'] = 3;
	$eq( 'every 3 months', '2027-04-01 02:00 Thu', $fmt( S::next_run( $s, $at( '2027-01-02 10:00' ), $at( '2027-01-01 02:05' ), $tz ) ) );
	// Last run on the 31st: next month still on the chosen day.
	$s = array( 'unit' => 'month', 'every' => 1, 'monthday' => 28 ) + $base;
	$eq( 'month from 31st', '2027-02-28 03:00 Sun', $fmt( S::next_run( $s, $at( '2027-01-31 10:00' ), $at( '2027-01-31 03:00' ), $tz ) ) );

	// Allowed age of the newest backup.
	$eq( 'max age daily', 2 * 86400, S::max_age( $base ) );
	$eq( 'max age 2 weeks', 15 * 86400, S::max_age( array( 'unit' => 'week', 'every' => 2 ) ) );
	$eq( 'max age monthly', 32 * 86400, S::max_age( array( 'unit' => 'month', 'every' => 1 ) ) );

	// Staggered retention: 60 daily backups, keep 7 days + 4 weeks + 12 months.
	$items = array();
	for ( $i = 0; $i < 60; $i++ ) {
		$ts = $at( '2026-12-12 03:00' ) - $i * 86400;
		$items[] = array( 'file' => 'b' . $i, 'created_at' => gmdate( 'Y-m-d H:i:s', $ts ) );
	}
	$keep = S::gfs_keep( $items, array( 'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12 ), $tz );
	$eq( 'gfs keeps newest', true, in_array( 'b0', $keep, true ) );
	$eq( 'gfs keeps 7 daily', true, 7 === count( array_intersect( array( 'b0', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6' ), $keep ) ) );
	$eq( 'gfs drops day 10', false, in_array( 'b10', $keep, true ) );
	$eq( 'gfs keeps newest of October', true, in_array( 'b42', $keep, true ) ); // 2026-10-31.
	$eq( 'gfs drops older October', false, in_array( 'b59', $keep, true ) ); // 2026-10-14.
	$eq( 'gfs total', true, count( $keep ) <= 7 + 4 + 12 && count( $keep ) >= 7 );

	// Settings of 3.5.0-rc.2: "weekly" becomes every 1 week, "daily" every 1 day, "off" stays off.
	$old = Backup_Settings::sanitize( array( 'schedule' => 'weekly', 'keep_backups' => 5 ) );
	$eq( 'compat weekly unit', 'week', $old['unit'] );
	$eq( 'compat weekly on', 'on', $old['schedule'] );
	$eq( 'compat keep', 5, $old['keep_backups'] );
	$eq( 'compat off', 'off', Backup_Settings::sanitize( array( 'schedule' => 'off' ) )['schedule'] );
	// Bounds and bad input.
	$bad = Backup_Settings::sanitize( array( 'unit' => 'year', 'every' => 99, 'time' => '25:00', 'monthday' => 31, 'weekday' => 0, 'skip_unchanged' => '0', 'retention' => 'x' ) );
	$eq( 'bad unit', 'day', $bad['unit'] );
	$eq( 'every max day', 30, $bad['every'] );
	$eq( 'bad time', '03:00', $bad['time'] );
	$eq( 'monthday max', 28, $bad['monthday'] );
	$eq( 'weekday min', 1, $bad['weekday'] );
	$eq( 'checkbox off', false, $bad['skip_unchanged'] );
	$eq( 'retention', 'count', $bad['retention'] );
	$eq( 'every max week', 12, Backup_Settings::sanitize( array( 'unit' => 'week', 'every' => 99 ) )['every'] );
	$eq( 'describe', 'alle 2 Wochen, Sonntag, 03:00 Uhr', Backup_Settings::describe( Backup_Settings::sanitize( array( 'unit' => 'week', 'every' => 2 ) ) ) );
	$eq( 'describe month', 'monatlich, am 1., 03:00 Uhr', Backup_Settings::describe( Backup_Settings::sanitize( array( 'unit' => 'month' ) ) ) );

	if ( $fail ) { exit( 1 ); }
	echo "Backup schedule OK\n";
}
