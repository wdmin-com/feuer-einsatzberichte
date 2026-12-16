<?php
/**
 * Automation on a real WordPress: backup schedule, "nur bei Änderungen", staggered retention,
 * Jahresabschluss, Probe-Wiederherstellung, cron heartbeat, Hinweise and the Einrichtung steps.
 * CHANGES DATA – test site only.
 *
 * Run: wp eval-file tests/integration/automation.php --user=1
 */
use FeuerEinsatz\Backup\Backup_Scheduler;
use FeuerEinsatz\Backup\Backup_Settings;
use FeuerEinsatz\Backup\Backup_Store;
use FeuerEinsatz\Backup\Snapshot_Writer;
use FeuerEinsatz\Core\Advisor;
use FeuerEinsatz\Core\Cron_Heartbeat;
use FeuerEinsatz\Admin\Setup_Wizard;

$fail = 0;
$ok   = static function ( string $what, bool $cond, string $extra = '' ) use ( &$fail ): void {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . ( '' !== $extra ? " ({$extra})" : '' ) . "\n";
	$fail += $cond ? 0 : 1;
};
$clean = static function (): void {
	$items = Backup_Store::all();
	foreach ( is_wp_error( $items ) ? array() : $items as $item ) {
		$path = Backup_Store::snapshot_path( $item['file'] );
		if ( ! is_wp_error( $path ) ) { @unlink( $path ); @unlink( substr( $path, 0, -4 ) . '.json' ); }
	}
	foreach ( array( Backup_Scheduler::LAST_RUN, Backup_Scheduler::FINGERPRINT, Backup_Scheduler::PROBE, Advisor::STATE, Advisor::CACHE ) as $o ) delete_option( $o );
};
$clean();
// Start the Einrichtung part from scratch, so the script can run repeatedly.
foreach ( array( 'Unwetter', 'Gefahrgut' ) as $name ) {
	$term = term_exists( $name, 'feuer_einsatz_category' );
	if ( $term ) wp_delete_term( (int) $term['term_id'], 'feuer_einsatz_category' );
}
foreach ( array( Setup_Wizard::STATE, Setup_Wizard::MAIL, 'feuer_einsatz_public_station', \FeuerEinsatz\Settings\Settings::GENERAL ) as $o ) delete_option( $o );

// --- Settings of older versions and scheduling ------------------------------------------
update_option( Backup_Settings::OPTION, array( 'schedule' => 'weekly', 'keep_backups' => 10, 'notify_email' => '', 'notify_success' => false ) );
$s = Backup_Settings::all();
$ok( 'old "weekly" setting read as every 1 week', 'week' === $s['unit'] && 1 === $s['every'] && 'on' === $s['schedule'] );
update_option( Backup_Settings::OPTION, Backup_Settings::sanitize( array( 'schedule' => 'on', 'unit' => 'month', 'every' => 1, 'monthday' => 1, 'time' => '02:00', 'skip_unchanged' => 1, 'probe' => 1 ) ) );
$next = wp_next_scheduled( Backup_Scheduler::HOOK );
$expected = ( new DateTimeImmutable( 'first day of next month 02:00', wp_timezone() ) )->getTimestamp();
$ok( 'saving the settings reschedules: monthly on the 1st, 02:00', $next === $expected, wp_date( 'd.m.Y H:i', (int) $next ) );
$crons = _get_cron_array();
$count = 0;
foreach ( $crons as $hooks ) { $count += isset( $hooks[ Backup_Scheduler::HOOK ] ) ? count( $hooks[ Backup_Scheduler::HOOK ] ) : 0; }
$ok( 'exactly one backup event', 1 === $count, (string) $count );
Backup_Scheduler::ensure_scheduled();
$ok( 'ensure_scheduled() does not move a correct event', $next === wp_next_scheduled( Backup_Scheduler::HOOK ) );
// Overdue: the last run was 40 days ago, so the event moves to "now".
update_option( Backup_Scheduler::LAST_RUN, array( 'at' => time() - 40 * DAY_IN_SECONDS, 'result' => 'created' ) );
Backup_Scheduler::ensure_scheduled();
$due = wp_next_scheduled( Backup_Scheduler::HOOK );
$ok( 'overdue backup is scheduled within minutes ("nachholen")', $due <= time() + 120, wp_date( 'd.m.Y H:i', (int) $due ) );
delete_option( Backup_Scheduler::LAST_RUN );

// --- "Nur bei Änderungen" ------------------------------------------------------------------
Backup_Scheduler::run();
$run1 = Backup_Scheduler::last_run();
$ok( 'first automatic run creates a backup', 'created' === ( $run1['result'] ?? '' ), (string) ( $run1['message'] ?? '' ) );
Backup_Scheduler::run();
$run2 = Backup_Scheduler::last_run();
$ok( 'second run without changes saves nothing', 'unchanged' === ( $run2['result'] ?? '' ) );
$items = Backup_Store::all();
$ok( 'still one backup file', 1 === count( $items ) );
$ok( 'next event exists after the run', (bool) wp_next_scheduled( Backup_Scheduler::HOOK ) );
// Writing the plugin's own operational options must not count as a data change.
Cron_Heartbeat::beat();
update_option( Advisor::CACHE, array( 'at' => time(), 'hints' => array() ), false );
Backup_Scheduler::run();
$ok( 'heartbeat, hint cache and run log are not "changes"', 'unchanged' === ( Backup_Scheduler::last_run()['result'] ?? '' ) );
$report = wp_insert_post( array( 'post_type' => 'feuer_einsatz', 'post_title' => 'Automatik-Test', 'post_status' => 'publish' ) );
Backup_Scheduler::run();
$ok( 'a new report leads to a new backup', 'created' === ( Backup_Scheduler::last_run()['result'] ?? '' ) );

// --- Staggered retention (one per day) and Jahresabschluss --------------------------------
update_option( Backup_Settings::OPTION, array_merge( Backup_Settings::all(), array( 'retention' => 'gfs', 'keep_daily' => 1, 'keep_weekly' => 0, 'keep_monthly' => 0 ) ) );
wp_update_post( array( 'ID' => $report, 'post_title' => 'Automatik-Test 2' ) );
Backup_Scheduler::run();
$scheduled = array_filter( Backup_Store::all(), static fn( $i ) => 'scheduled' === $i['reason'] );
$ok( 'gestaffelt: only the newest of today is kept', 1 === count( $scheduled ), (string) count( $scheduled ) );
update_option( Backup_Settings::OPTION, array_merge( Backup_Settings::all(), array( 'retention' => 'count', 'keep_backups' => 3 ) ) );
for ( $i = 0; $i < 4; $i++ ) {
	( new Snapshot_Writer() )->create( 'year-end', 'Jahresabschluss Test ' . $i );
}
$year_end = array_filter( Backup_Store::all(), static fn( $i ) => 'year-end' === $i['reason'] );
$ok( 'Jahresabschluss backups are never pruned (4 with keep 3)', 4 === count( $year_end ) );
for ( $i = 0; $i < 4; $i++ ) {
	( new Snapshot_Writer() )->create( 'manual' );
}
$manual = array_filter( Backup_Store::all(), static fn( $i ) => 'manual' === $i['reason'] );
$ok( 'manual backups still follow the count (3)', 3 === count( $manual ), (string) count( $manual ) );

// --- Probe-Wiederherstellung ----------------------------------------------------------------
$probe = Backup_Scheduler::run_probe();
$ok( 'Probe-Wiederherstellung passes on a fresh backup', ! empty( $probe['ok'] ), (string) $probe['message'] );
$ok( 'probe not due right after a pass', ! Backup_Scheduler::probe_due() );

// --- Cron heartbeat ----------------------------------------------------------------------------
delete_option( Cron_Heartbeat::OPTION );
do_action( \FeuerEinsatz\Jobs\Job_Runner::HOOK );
$ok( 'a cron start of the job queue leaves a heartbeat', 'ok' === Cron_Heartbeat::status()['state'] );
update_option( Cron_Heartbeat::OPTION, time() - 2 * HOUR_IN_SECONDS );
$check = \FeuerEinsatz\Admin\System_Checks::all()['cron'];
$ok( 'stopped cron is reported as error', 'error' === $check['state'], $check['text'] );
Cron_Heartbeat::beat();

// --- Hinweise -----------------------------------------------------------------------------------
$a = wp_insert_post( array( 'post_type' => 'feuer_einsatz', 'post_title' => 'Brand Lüttkamp', 'post_status' => 'publish' ) );
$b = wp_insert_post( array( 'post_type' => 'feuer_einsatz', 'post_title' => 'Feuer Lüttkamp', 'post_status' => 'draft' ) );
foreach ( array( $a => '14:10', $b => '14:35' ) as $id => $time ) {
	update_post_meta( $id, '_feuer_einsatz_private_place', array( 'street' => 'Lüttkamp', 'event_date' => '2026-12-03', 'event_time' => $time ) );
	update_post_meta( $id, '_feuer_einsatz_event_date', '2026-12-03' );
}
global $wpdb;
$wpdb->update( $wpdb->posts, array( 'post_modified' => '2026-11-01 10:00:00', 'post_modified_gmt' => '2026-11-01 09:00:00' ), array( 'ID' => $b ) );
clean_post_cache( $b );
$hints = array_column( Advisor::refresh(), null, 'id' );
$ok( 'duplicate hint', isset( $hints['duplicates'] ) );
$ok( 'stale draft hint', isset( $hints['stale'] ) && str_contains( (string) wp_json_encode( $hints['stale']['details'] ), 'Feuer L' ) );
$ok( 'incomplete published report hint', isset( $hints['incomplete'] ) );
$ok( 'setup hint while the setup is open', isset( $hints['setup'] ) );
// Dismiss, then the hint comes back when its content changes.
update_option( Advisor::STATE, array( 'duplicates' => array( 'sig' => $hints['duplicates']['sig'], 'until' => 0 ) ) );
$visible = array_column( Advisor::visible( Advisor::refresh() ), null, 'id' );
$ok( 'dismissed hint is hidden', ! isset( $visible['duplicates'] ) );
$c = wp_insert_post( array( 'post_type' => 'feuer_einsatz', 'post_title' => 'Noch einmal Lüttkamp', 'post_status' => 'publish' ) );
update_post_meta( $c, '_feuer_einsatz_private_place', array( 'street' => 'Lüttkamp', 'event_date' => '2026-12-03', 'event_time' => '14:20' ) );
update_post_meta( $c, '_feuer_einsatz_event_date', '2026-12-03' );
$visible = array_column( Advisor::visible( Advisor::refresh() ), null, 'id' );
$ok( 'dismissed hint returns when a new duplicate appears', isset( $visible['duplicates'] ) );
$digest = Advisor::digest();
$ok( 'weekly summary lists the hints', $digest && str_contains( $digest['body'], 'doppelte' ), $digest ? $digest['subject'] : '' );

// --- Einrichtung ---------------------------------------------------------------------------------
$before = Setup_Wizard::summary();
$r1 = Setup_Wizard::apply( 'feuerwehr', 'save', array( 'general' => array( 'default_city' => 'Hamburg-Lurup', 'number_prefix' => 'FFL' ), 'station' => array( 'show' => '1', 'label' => 'FF Lurup', 'lat' => '53.5866', 'lng' => '9.8835' ) ) );
$ok( 'Feuerwehr step saves city, prefix and station', 'saved' === $r1 && 'FFL' === \FeuerEinsatz\Settings\Settings::get( \FeuerEinsatz\Settings\Settings::GENERAL, 'number_prefix' ) && 'ok' === Setup_Wizard::summary()['states']['feuerwehr'] );
$bad = Setup_Wizard::apply( 'feuerwehr', 'save', array( 'station' => array( 'show' => '1', 'label' => 'X', 'lat' => '200', 'lng' => '9' ) ) );
$ok( 'invalid coordinates are refused with a message', is_wp_error( $bad ) );
$r2 = Setup_Wizard::apply( 'kategorien', 'save', array( 'categories' => array( 'Unwetter', 'Gefahrgut', 'Erfunden' ) ) );
$ok( 'suggested categories are created, unknown names ignored', 'categories_created' === $r2 && term_exists( 'Unwetter', 'feuer_einsatz_category' ) && ! term_exists( 'Erfunden', 'feuer_einsatz_category' ) );
$r3 = Setup_Wizard::apply( 'sicherung', 'save', array( Backup_Settings::OPTION => array( 'schedule' => 'on', 'unit' => 'week', 'every' => '2', 'weekday' => '7', 'time' => '04:00' ) ) );
$ok( 'Sicherung step saves the schedule', 'saved' === $r3 && 'alle 2 Wochen, Sonntag, 04:00 Uhr' === Backup_Settings::describe() );
$r4 = Setup_Wizard::apply( 'karten', 'skip', array() );
$ok( 'skipping a step counts it as done', 'skipped' === $r4 );
$mail = Setup_Wizard::apply( 'system', 'mail', array() );
$test = get_option( Setup_Wizard::MAIL );
$ok( 'test mail result is recorded (sent or with reason)', is_array( $test ) && ( $test['ok'] || '' !== $test['message'] ), is_wp_error( $mail ) ? $mail->get_error_message() : (string) $mail );
$after = Setup_Wizard::summary();
$ok( 'more steps done than before', $after['done'] > $before['done'], $before['done'] . ' -> ' . $after['done'] );
Setup_Wizard::apply( 'abschluss', 'finish', array() );
Setup_Wizard::on_activation();
$ok( 'no redirect after the setup was finished', ! get_option( Setup_Wizard::REDIRECT ) );

// Clean up the test reports.
foreach ( array( $report, $a, $b, $c ) as $id ) wp_delete_post( $id, true );
$clean();
echo $fail ? "\n{$fail} FAILED\n" : "\nAutomation OK\n";
