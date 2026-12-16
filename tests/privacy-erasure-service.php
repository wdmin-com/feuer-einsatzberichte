<?php
/**
 * Erasure service against a real SQL database (SQLite in memory) with a small
 * $wpdb stand-in: plan, erase, text replacement, rollback, Mannschaft block.
 *
 * Run: php tests/privacy-erasure-service.php
 * On a real WordPress with MySQL the same service runs inside an InnoDB transaction.
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}

/** Just enough of wpdb for the erasure service, on PDO SQLite. */
final class Fake_Wpdb {
	public string $prefix = 'wp_';
	public string $posts = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $last_error = '';
	public int $insert_id = 0;
	public ?string $fail_update_on = null;
	public PDO $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT );
	}
	public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback( '/%[dsF]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%F' === $m[0] ? (string) (float) $v : $this->pdo->quote( (string) $v ) );
		}, $query );
	}
	private function run( string $sql ) {
		$sql = preg_replace( '/^\s*START TRANSACTION\s*$/i', 'BEGIN', $sql );
		$sql = preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
		$st  = $this->pdo->query( $sql );
		$this->last_error = false === $st ? (string) $this->pdo->errorInfo()[2] : '';
		return $st;
	}
	public function get_results( $sql, $output = null ) { $st = $this->run( $sql ); return $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : null; }
	public function get_row( $sql, $output = null ) { $rows = $this->get_results( $sql ); return $rows ? $rows[0] : null; }
	public function get_col( $sql ) { $rows = $this->get_results( $sql ); return $rows ? array_map( 'reset', $rows ) : array(); }
	public function query( $sql ) { $st = $this->run( $sql ); return $st ? $st->rowCount() : false; }
	public function update( $table, $data, $where ) {
		if ( $table === $this->fail_update_on ) {
			$this->last_error = 'simulated failure';
			return false;
		}
		$set = implode( ', ', array_map( fn( $k, $v ) => "$k = " . ( null === $v ? 'NULL' : $this->pdo->quote( (string) $v ) ), array_keys( $data ), $data ) );
		$whr = implode( ' AND ', array_map( fn( $k, $v ) => "$k = " . $this->pdo->quote( (string) $v ), array_keys( $where ), $where ) );
		return $this->query( "UPDATE $table SET $set WHERE $whr" );
	}
	public function insert( $table, $data ) {
		$cols = implode( ', ', array_keys( $data ) );
		$vals = implode( ', ', array_map( fn( $v ) => null === $v ? 'NULL' : $this->pdo->quote( (string) $v ), $data ) );
		$ok   = $this->query( "INSERT INTO $table ($cols) VALUES ($vals)" );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $ok;
	}
}

$GLOBALS['wpdb']    = new Fake_Wpdb();
$GLOBALS['options'] = array();
function __( $t ) { return $t; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function current_time( $type, $gmt = false ) { return 'Y-m-d' === $type ? '2026-12-11' : '2026-12-11 22:00:00'; }
function wp_generate_uuid4() { return '11111111-2222-4333-8444-' . str_pad( (string) random_int( 0, 999999999999 ), 12, '0', STR_PAD_LEFT ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function get_current_user_id() { return 1; }
function clean_post_cache( $id ) {}
function wp_cache_delete( $id, $group = '' ) {}
function get_post( $id ) { global $wpdb; $row = $wpdb->get_row( 'SELECT * FROM wp_posts WHERE ID = ' . (int) $id ); return $row ? (object) $row : null; }
function get_post_meta( $id, $key, $single = false ) { global $wpdb; $row = $wpdb->get_row( $wpdb->prepare( 'SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key ) ); return $row ? $row['meta_value'] : ''; }
function get_permalink( $post ) { return 'https://ff.example/einsaetze/' . $post->ID . '/'; }

$root = dirname( __DIR__ ) . '/src/';
foreach ( array( 'infrastructure/class-schema.php', 'people/class-people-repository.php', 'people/class-mannschaft-sync.php', 'reports/class-report-type.php', 'statistics/class-statistics-service.php', 'privacy/class-erasure-plan.php', 'privacy/class-erasure-log.php', 'privacy/class-privacy-settings.php', 'privacy/class-erasure-service.php' ) as $file ) {
	require $root . $file;
}

use FeuerEinsatz\Privacy\Erasure_Log;
use FeuerEinsatz\Privacy\Erasure_Service;

$failures = 0;
function check( bool $ok, string $label ): void {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) ++$failures;
}

function seed(): void {
	global $wpdb;
	$wpdb->pdo->exec( 'DROP TABLE IF EXISTS wp_posts; DROP TABLE IF EXISTS wp_postmeta; DROP TABLE IF EXISTS wp_feuer_einsatz_people; DROP TABLE IF EXISTS wp_feuer_einsatz_assignments;' );
	$wpdb->pdo->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_parent INTEGER DEFAULT 0, post_title TEXT DEFAULT '', post_content TEXT DEFAULT '', post_excerpt TEXT DEFAULT '', post_date TEXT DEFAULT '2026-01-01 10:00:00');
		CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT);
		CREATE TABLE wp_feuer_einsatz_people (id INTEGER PRIMARY KEY, uuid TEXT, source_plugin TEXT, source_id INTEGER, first_name TEXT, last_name TEXT, job_title TEXT, rank_title TEXT, function_values TEXT, education_values TEXT, lehrgang_values TEXT, profile_status TEXT, source_hash TEXT, last_synced_at TEXT, created_at TEXT, updated_at TEXT, UNIQUE (source_plugin, source_id));
		CREATE TABLE wp_feuer_einsatz_assignments (id INTEGER PRIMARY KEY, uuid TEXT, report_id INTEGER, person_id INTEGER, function_label TEXT, person_name_snapshot TEXT, created_at TEXT);" );
	$hash = str_repeat( 'a', 64 );
	$wpdb->pdo->exec( "INSERT INTO wp_feuer_einsatz_people VALUES
		(1, 'u1', 'mannschaft', 15, 'Anna', 'Muster', 'Atemschutz', 'OFM', '[\"AGT\"]', '[\"Sprechfunker\"]', '[]', 'active', '$hash', '2026-01-01', '2026-01-01', '2026-01-01'),
		(2, 'u2', 'local', NULL, 'Bernd', 'Beispiel', '', '', '[]', '[]', '[]', 'active', '', NULL, '2026-01-01', '2026-01-01');
		INSERT INTO wp_posts (ID, post_type, post_status, post_parent, post_title, post_content, post_excerpt) VALUES
		(10, 'feuer_einsatz', 'publish', 0, 'Brand Gartenstraße', '<p>Anna Muster leitete den Angriff, Bernd Beispiel die Wasserversorgung.</p>', ''),
		(11, 'feuer_einsatz', 'publish', 0, 'Übung mit Muster, Anna', 'Annamaria Muster war auch da.', ''),
		(12, 'feuer_einsatz', 'draft', 0, 'Entwurf', '', ''),
		(13, 'revision', 'inherit', 10, 'Brand Gartenstraße', 'Alte Fassung: anna muster', ''),
		(14, 'attachment', 'inherit', 10, 'Foto', '', 'Foto: Anna Muster am Verteiler'),
		(15, 'post', 'publish', 0, 'Blog', 'Anna Muster im Blog', ''),
		(16, 'attachment', 'inherit', 15, 'Blogfoto', 'Anna Muster', '');
		INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
		(10, '_feuer_einsatz_event_date', '2026-03-05'), (11, '_feuer_einsatz_event_date', '2025-06-01'),
		(14, '_wp_attachment_image_alt', 'Anna Muster am Schlauch'), (16, '_wp_attachment_image_alt', 'Anna Muster');
		INSERT INTO wp_feuer_einsatz_assignments (id, uuid, report_id, person_id, function_label, person_name_snapshot, created_at) VALUES
		(1, 'a1', 10, 1, 'AGT', 'Anna Muster', '2026-03-05'), (2, 'a2', 12, 1, 'Maschinist', 'Anna Muster', '2026-03-05'), (3, 'a3', 10, 2, 'Gruppenführer', 'Bernd Beispiel', '2026-03-05');" );
	$GLOBALS['options'] = array();
}

$service = new Erasure_Service();
seed();

// Plan: nothing changes yet.
$plan = $service->plan( 1 );
check( is_array( $plan ), 'plan is created' );
$posts = array_column( $plan['mentions'], 'post_id' );
sort( $posts );
check( array( 10, 11, 13, 14 ) === $posts, 'mentions found in report, title, revision and photo; not in blog posts' );
check( 5 === $plan['mention_count'], 'five mentions (content, title, revision, photo caption, photo alt)' );
check( 1 === $plan['statistics']['reports'] && array( 2026 => 1 ) === $plan['statistics']['by_year'], 'statistics: one published report, the draft is not counted' );
check( 2 === $plan['named'] && 3 === count( $plan['reports'] ), 'two named assignments, three reports affected' );
check( 'Anna' === $wpdb->get_row( 'SELECT first_name FROM wp_feuer_einsatz_people WHERE id = 1' )['first_name'], 'plan changes nothing' );

// Invalid request date.
$bad = $service->erase( 1, array( 'request_date' => '2026-02-30' ) );
check( is_wp_error( $bad ) && 'feuer_einsatz_erasure_request_date' === $bad->get_error_code(), 'invalid request date is refused' );

// Failure in the middle: everything is rolled back.
$wpdb->fail_update_on = 'wp_posts';
$failed = $service->erase( 1, array( 'request_date' => '2026-12-01', 'replace_mentions' => true ) );
$wpdb->fail_update_on = null;
check( is_wp_error( $failed ) && 'feuer_einsatz_erasure_write' === $failed->get_error_code(), 'write failure reports an error' );
$person = $wpdb->get_row( 'SELECT * FROM wp_feuer_einsatz_people WHERE id = 1' );
check( 'Anna' === $person['first_name'] && 'active' === $person['profile_status'], 'rollback: participant unchanged' );
check( 'Anna Muster' === $wpdb->get_row( 'SELECT person_name_snapshot FROM wp_feuer_einsatz_assignments WHERE id = 1' )['person_name_snapshot'], 'rollback: assignment name unchanged' );
check( array() === Erasure_Log::all(), 'rollback: nothing logged' );

// Erase.
$record = $service->erase( 1, array( 'request_date' => '2026-12-01', 'reference' => 'DS-1', 'manual_note' => 'Foto entfernt', 'replace_mentions' => true ) );
check( is_array( $record ), 'erasure succeeds' );
$person = $wpdb->get_row( 'SELECT * FROM wp_feuer_einsatz_people WHERE id = 1' );
check( '' === $person['first_name'] . $person['last_name'] . $person['job_title'] . $person['rank_title'] && '[]' === $person['function_values'] && '[]' === $person['education_values'], 'participant data removed' );
check( 'erased' === $person['profile_status'] && 'erased' === $person['source_plugin'] && null === $person['source_id'], 'participant marked erased, Mannschaft link removed' );
$assign = $wpdb->get_results( 'SELECT id, person_id, function_label, person_name_snapshot FROM wp_feuer_einsatz_assignments ORDER BY id' );
check( '' === $assign[0]['person_name_snapshot'] && '' === $assign[1]['person_name_snapshot'] && 'AGT' === $assign[0]['function_label'] && '1' === (string) $assign[0]['person_id'], 'assignments kept for statistics, name copy removed' );
check( 'Bernd Beispiel' === $assign[2]['person_name_snapshot'], 'other participants untouched' );
$text = static fn( int $id, string $f ) => $wpdb->get_row( "SELECT $f FROM wp_posts WHERE ID = $id" )[ $f ];
check( '<p>[Name entfernt] leitete den Angriff, Bernd Beispiel die Wasserversorgung.</p>' === $text( 10, 'post_content' ), 'name replaced in report text' );
check( 'Übung mit [Name entfernt]' === $text( 11, 'post_title' ) && 'Annamaria Muster war auch da.' === $text( 11, 'post_content' ), 'name replaced in title, similar name kept' );
check( 'Alte Fassung: [Name entfernt]' === $text( 13, 'post_content' ), 'name replaced in older revision' );
check( 'Foto: [Name entfernt] am Verteiler' === $text( 14, 'post_excerpt' ) && '[Name entfernt] am Schlauch' === get_post_meta( 14, '_wp_attachment_image_alt', true ), 'name replaced in photo caption and alt text' );
check( 'Anna Muster im Blog' === $text( 15, 'post_content' ) && 'Anna Muster' === get_post_meta( 16, '_wp_attachment_image_alt', true ), 'posts outside the reports untouched' );

check( 1 === count( Erasure_Log::all() ) && $record['id'] === Erasure_Log::find( $record['id'] )['id'], 'erasure logged' );
$json = json_encode( Erasure_Log::all(), JSON_UNESCAPED_UNICODE );
check( ! str_contains( $json, 'Anna' ) && ! str_contains( $json, 'Muster' ), 'log contains no name' );
check( 'DS-1' === $record['reference'] && 'Foto entfernt' === $record['manual_note'] && 0 === $record['mentions_left'], 'reference and manual note kept' );
check( in_array( '5 Nennungen des vollständigen Namens in Einsatzberichten oder Fototexten', $record['erased'], true ), 'record lists replaced mentions' );
$by_id = array_column( $record['reports'], null, 'report_id' );
check( 'Übung mit [Name entfernt]' === $by_id[11]['title'] && $by_id[11]['mentioned'] && ! $by_id[11]['assigned'], 'record keeps report titles after replacement' );
check( 1 === $record['statistics']['reports'], 'record keeps the statistics' );

// Mannschaft sync does not bring the profile back.
check( Erasure_Log::is_blocked( 'mannschaft', 15 ) && ! Erasure_Log::is_blocked( 'mannschaft', 16 ), 'Mannschaft profile blocked' );
check( 0 === \FeuerEinsatz\People\Mannschaft_Sync::sync_one( 15 ), 'sync skips the erased profile' );

// Second request for the same participant.
$again = $service->erase( 1, array( 'request_date' => '2026-12-01' ) );
check( is_wp_error( $again ) && 'feuer_einsatz_erasure_already' === $again->get_error_code(), 'already erased participant is refused' );
$found = $service->search( 'Muster' );
check( array() === $found, 'erased participant no longer listed' );
check( 1 === count( $service->search( '' ) ), 'search lists remaining participants' );

// Without replacing: mentions stay and are reported as left.
seed();
$keep = $service->erase( 1, array( 'request_date' => '2026-12-01', 'replace_mentions' => false ) );
check( is_array( $keep ) && 5 === $keep['mentions_left'] && str_contains( $text( 10, 'post_content' ), 'Anna Muster' ), 'mentions kept when not replacing, counted as left' );
check( ! array_filter( $keep['reports'], static fn( $r ) => $r['mentioned'] ), 'letter does not claim replaced mentions' );

echo $failures ? "\n{$failures} check(s) failed\n" : "\nAll privacy erasure service checks passed\n";
exit( $failures ? 1 : 0 );
