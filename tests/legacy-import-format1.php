<?php
/**
 * Format 1 archive with plugin tables under "tables": participants, participations and forces
 * are imported, deleted people and generated map images are left out, numbers follow the date.
 *
 * Runs against an in-memory fake WordPress. Run: php tests/legacy-import-format1.php
 *
 * @package FeuerEinsatz
 */
namespace {
define( 'ABSPATH', '/x/' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error { public $code; public $message; function __construct( $c = '', $m = '' ) { $this->code = $c; $this->message = $m; } function get_error_message() { return $this->message; } function add( $c, $m ) {} }
class WP_Post { public $ID; public $post_type; public $post_title; function __construct( $a ) { foreach ( $a as $k => $v ) $this->$k = $v; } }
$GLOBALS['F'] = array( 'posts' => array(), 'meta' => array(), 'options' => array(), 'terms' => array(), 'obj_terms' => array(), 'tables' => array(), 'photos' => array(), 'users' => array( 'wdmin' => 1 ) );
function __( $m, $d = '' ) { return $m; } function _n( $s, $p, $n, $d = '' ) { return 1 === $n ? $s : $p; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); } function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
function current_user_can( ...$a ) { return true; } function get_current_user_id() { return 1; }
function wp_raise_memory_limit( $c ) {} function wp_cache_flush() {}
function get_option( $k, $d = false ) { return $GLOBALS['F']['options'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['F']['options'][ $k ] = $v; return true; }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9-]+/', '-', strtolower( remove_accents( (string) $s ) ) ), '-' ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', $s ); }
function sanitize_hex_color( $c ) { return preg_match( '/^#[0-9a-fA-F]{3,6}$/', $c ) ? $c : null; }
function remove_accents( $s ) { return strtr( $s, array( 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue' ) ); }
function esc_url_raw( $u ) { return (string) $u; }
function wp_generate_uuid4() { return sprintf( '%04x%04x-%04x-4%03x-a%03x-%012x', mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 4095 ), mt_rand( 0, 4095 ), mt_rand( 0, 0xffffffffffff ) ); }
function wp_generate_password( $n ) { return substr( md5( (string) mt_rand() ), 0, $n ); }
function current_time( $t, $g = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_slash( $v ) { return $v; }
function get_user_by( $f, $v ) { return isset( $GLOBALS['F']['users'][ $v ] ) ? (object) array( 'ID' => $GLOBALS['F']['users'][ $v ] ) : false; }
function wp_insert_post( $a, $e = false ) { $id = 1000 + count( $GLOBALS['F']['posts'] ); $a['ID'] = $id; $GLOBALS['F']['posts'][ $id ] = $a; return $id; }
function get_post( $id ) { $p = $GLOBALS['F']['posts'][ $id ] ?? null; return $p ? new WP_Post( $p ) : null; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['F']['meta'][ $id ][ $k ] = $v; return true; }
function get_post_meta( $id, $k, $s = false ) { return $GLOBALS['F']['meta'][ $id ][ $k ] ?? ''; }
function wp_set_object_terms( $id, $t, $tax ) { $GLOBALS['F']['obj_terms'][ $id ] = $t; }
function get_term_by( $f, $v, $tax ) { foreach ( $GLOBALS['F']['terms'] as $t ) if ( $t->$f === $v ) return $t; return false; }
function wp_insert_term( $name, $tax, $a ) { $id = count( $GLOBALS['F']['terms'] ) + 1; $GLOBALS['F']['terms'][ $id ] = (object) array( 'term_id' => $id, 'name' => $name, 'slug' => $a['slug'], 'parent' => 0 ); return array( 'term_id' => $id ); }
function get_term( $id, $tax ) { return $GLOBALS['F']['terms'][ $id ] ?? null; }
function wp_update_term( $id, $tax, $a ) { $GLOBALS['F']['terms'][ $id ]->parent = $a['parent']; }
function get_temp_dir() { return sys_get_temp_dir() . '/'; } function wp_mkdir_p( $d ) { return @mkdir( $d, 0700, true ) || is_dir( $d ); }
function wp_insert_comment( $d ) { return 0; } function add_comment_meta( ...$a ) {}
function wp_get_image_editor( $path ) { return new Fake_Editor( $path ); }
class Fake_Editor { private $img; function __construct( $p ) { $this->img = imagecreatefromstring( file_get_contents( $p ) ); }
	function resize( $w, $h, $c ) { $sw = imagesx( $this->img ); $sh = imagesy( $this->img ); $r = min( 1, $w / $sw, $h / $sh ); $this->img = imagescale( $this->img, (int) ( $sw * $r ), (int) ( $sh * $r ) ); }
	function set_quality( $q ) {} function save( $f, $m ) { imagejpeg( $this->img, $f, 85 ); return array( 'path' => $f ); } }
class Fake_Db {
	public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $commentmeta = 'wp_commentmeta'; public $insert_id = 0; public $last_error = '';
	function prepare( $q, ...$a ) { return array( $q, $a ); }
	function insert( $table, $row ) { $GLOBALS['F']['tables'][ $table ][] = $row; $this->insert_id = count( $GLOBALS['F']['tables'][ $table ] ); return 1; }
	function get_var( $p ) {
		[ $q, $a ] = $p;
		$rows = fn( $t ) => $GLOBALS['F']['tables'][ $t ] ?? array();
		if ( str_contains( $q, 'fe_people' ) ) {
			foreach ( $rows( 'fe_people' ) as $i => $r ) {
				if ( str_contains( $q, 'source_plugin = %s AND source_id' ) && $r['source_plugin'] === $a[0] && (int) $r['source_id'] === (int) $a[1] ) return $i + 1;
				if ( str_contains( $q, 'first_name = %s' ) && $r['first_name'] === $a[0] && $r['last_name'] === $a[1] && $r['source_plugin'] !== $a[2] ) return $i + 1;
			}
			return null;
		}
		if ( str_contains( $q, 'fe_organizations' ) ) { foreach ( $rows( 'fe_organizations' ) as $i => $r ) if ( strtolower( $r['name'] ) === strtolower( $a[0] ) ) return $i + 1; return null; }
		if ( str_contains( $q, 'fe_assignments' ) ) { foreach ( $rows( 'fe_assignments' ) as $i => $r ) if ( $r['report_id'] === $a[0] && $r['person_id'] === $a[1] ) return $i + 1; return null; }
		if ( str_contains( $q, 'wp_postmeta' ) ) { foreach ( $GLOBALS['F']['meta'] as $id => $m ) if ( ( $m[ $a[0] ] ?? null ) === $a[1] ) return $id; return null; }
		return null;
	}
}
$GLOBALS['wpdb'] = new Fake_Db();
}
namespace FeuerEinsatz\Backup { class Backup_Store { static function heartbeat() {} static function lock( $l ) { return 'lock'; } static function unlock( $l ) {} } class Snapshot_Writer {} }
namespace FeuerEinsatz\Reports {
	class Report_Type { const NAME = 'feu_einsatz'; } class Category_Taxonomy { const NAME = 'feu_kategorie'; }
	class Report_Number { function ensure( $id ) { $GLOBALS['F']['numbers'][] = $id; return (string) count( $GLOBALS['F']['numbers'] ); } }
}
namespace FeuerEinsatz\Infrastructure { class Schema { static function table_names() { return array( 'people' => 'fe_people', 'organizations' => 'fe_organizations', 'assignments' => 'fe_assignments' ); } } }
namespace FeuerEinsatz\Media { class Photo_Service { function import_file( $report_id, $path ) {
	$size = filesize( $path ); $info = @getimagesize( $path ); $mime = $info['mime'] ?? '';
	if ( $size < 1 || $size > 8388608 ) return new \WP_Error( 'size', 'Das Foto muss höchstens 8 MiB groß sein.' );
	if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) return new \WP_Error( 'mime', 'Format' );
	$GLOBALS['F']['photos'][] = array( $report_id, basename( $path ), $size ); return count( $GLOBALS['F']['photos'] ); } } }
namespace {
$src = dirname( __DIR__ ) . '/src/';
foreach ( array( 'settings/class-settings.php', 'maps/class-highlight-service.php', 'maps/class-geometry-repository.php', 'places/class-place-service.php', 'archives/class-legacy-archive-inspector.php', 'reports/class-legacy-routes.php', 'reports/class-legacy-address.php', 'archives/class-legacy-importer.php' ) as $f ) require $src . $f;
function check( bool $ok, string $what ): void { if ( ! $ok ) { fwrite( STDERR, "FAIL: $what\n" ); exit( 1 ); } }
$png = function (): string { $i = imagecreatetruecolor( 4, 4 ); ob_start(); imagepng( $i ); return (string) ob_get_clean(); };
$jpg = function (): string { $i = imagecreatetruecolor( 4, 4 ); ob_start(); imagejpeg( $i ); return (string) ob_get_clean(); };
$report = fn( int $id, string $date, array $extra ) => array( 'id' => $id, 'post' => array( 'post_title' => "Einsatz $id", 'post_status' => 'publish', 'post_date' => "$date 10:00:00", 'post_name' => "einsatz-$id", 'author_login' => 'wdmin' ), 'categories' => array(), 'stichworte' => array( 7 ), 'meta' => array_merge( array(
	array( 'key' => '_feu_einsatz_strasse', 'value' => 'Stückweg' ), array( 'key' => '_feu_einsatz_stadt', 'value' => 'Hamburg' ),
	array( 'key' => '_feu_einsatz_datum', 'value' => $date ), array( 'key' => '_feu_einsatz_uhrzeit', 'value' => '10:00' ),
	array( 'key' => '_feu_einsatz_latitude', 'value' => '53.59' ), array( 'key' => '_feu_einsatz_longitude', 'value' => '9.85' ),
	array( 'key' => '_feu_einsatz_organisationen', 'value' => array( 1 ) ),
	array( 'key' => '_feu_einsatz_street_geometry_final', 'value' => array( array( 'points' => array( array( 53.59, 9.85 ), array( 53.591, 9.851 ) ) ) ) ),
), $extra ) );
$manifest = array(
	'manifest_version' => 1, 'site' => array( 'home_url' => 'https://example.org/' ), 'plugin' => array( 'version' => '3.3.38' ),
	'options' => array( 'feu_einsatz_area_station_city' => 'Hamburg' ),
	'reports' => array(
		$report( 20, '2026-05-01', array( array( 'key' => '_thumbnail_id', 'value' => '5' ), array( 'key' => '_feu_einsatz_generated_map_thumbnail_id', 'value' => '5' ), array( 'key' => '_feu_einsatz_gallery', 'value' => array( 6 ) ), array( 'key' => '_feu_einsatz_url_scheme', 'value' => 'keyword' ), array( 'key' => '_feu_einsatz_primary_stichwort_id', 'value' => '7' ) ) ),
		$report( 10, '2026-04-01', array( array( 'key' => '_feu_einsatz_url_scheme', 'value' => 'legacy' ), array( 'key' => '_feu_einsatz_legacy_path', 'value' => 'einsaetze/einsatz-10/' ) ) ),
	),
	'terms' => array(), 'keyword_terms' => array( array( 'term_id' => 7, 'name' => 'FEUK', 'slug' => 'feuk', 'parent' => 0 ) ), 'comments' => array(),
	'attachments' => array(
		array( 'id' => 5, 'attached_file' => 'feuer-einsatzberichte/2026/05/feuer-einsatzberichte-map-20-1.png' ),
		array( 'id' => 6, 'attached_file' => '2026/05/foto.jpg' ),
	),
	'tables' => array(
		'participants' => array(
			array( 'id' => '1', 'vorname' => 'Anna', 'nachname' => 'Muster', 'rank_title' => 'OFM', 'default_functions' => '["Maschinist"]', 'is_archived' => '0', 'is_deleted' => '0' ),
			array( 'id' => '2', 'vorname' => 'Anna', 'nachname' => 'Muster', 'default_functions' => '[]', 'is_archived' => '1', 'is_deleted' => '0' ),
			array( 'id' => '3', 'vorname' => 'Gelöscht', 'nachname' => 'Person', 'default_functions' => '[]', 'is_archived' => '1', 'is_deleted' => '1' ),
		),
		'stats' => array(
			array( 'post_id' => '10', 'teilnehmer_id' => '1', 'funktion' => 'Maschinist' ),
			array( 'post_id' => '20', 'teilnehmer_id' => '2', 'funktion' => 'Mannschaft' ),
			array( 'post_id' => '20', 'teilnehmer_id' => '3', 'funktion' => 'Mannschaft' ),
		),
		'organizations' => array( array( 'id' => '1', 'name' => 'Polizei', 'color' => '#0032ff' ) ),
	),
);
$path = tempnam( sys_get_temp_dir(), 'feu-legacy-' );
try {
	$zip = new ZipArchive();
	$zip->open( $path, ZipArchive::OVERWRITE );
	$zip->addFromString( 'manifest.json', json_encode( $manifest ) );
	$zip->addFromString( 'uploads/feuer-einsatzberichte/2026/05/feuer-einsatzberichte-map-20-1.png', $png() );
	$zip->addFromString( 'uploads/2026/05/foto.jpg', $jpg() );
	$zip->close();

	$summary = ( new \FeuerEinsatz\Archives\Legacy_Importer() )->analyze( $path );
	check( ! is_wp_error( $summary ), 'analyze failed' );
	check( 3 === $summary['counts']['participants'] && 3 === $summary['counts']['stats'] && 1 === $summary['counts']['organizations'], 'tables section not read' );
	check( 'example.org' === $summary['source_site'], 'site.home_url not read' );
	check( 1 === $summary['photos'] && 1 === $summary['map_images_skipped'] && 1 === $summary['people_deleted'], 'photo or people counts wrong' );

	$r = ( new \FeuerEinsatz\Archives\Legacy_Importer() )->import( $path, array( 'snapshot' => false, 'public_place' => 'street' ) );
	check( ! is_wp_error( $r ) && empty( $r['interrupted'] ), 'import failed' );
	$c = $r['created'];
	check( 2 === $c['reports'] && 2 === $c['people'] && 2 === $c['assignments'] && 1 === $c['organizations'] && 1 === $c['photos'] && 2 === $c['geometries'], 'created counts wrong: ' . json_encode( $c ) );
	check( 1 === $r['skipped']['people_deleted'] && 1 === $r['skipped']['map_images'] && 1 === $r['skipped']['assignments'], 'skipped counts wrong: ' . json_encode( $r['skipped'] ) );
	$F = $GLOBALS['F'];
	check( 'Einsatz 10' === $F['posts'][ $F['numbers'][0] ]['post_title'], 'numbers do not follow the date' );
	$people = $F['tables']['fe_people'];
	check( '["Maschinist"]' === $people[0]['function_values'] && 'OFM' === $people[0]['rank_title'] && 'archived' === $people[1]['profile_status'], 'person fields wrong' );
	foreach ( $F['meta'] as $meta ) check( 'street' === $meta['_feuer_einsatz_public_place_mode'] && array( 1 ) === $meta['_feuer_einsatz_organization_ids'], 'place mode or forces wrong' );

	// Old addresses: old ID kept where free, /einsaetze/feuk/einsatz-20/ for the newer scheme, /einsaetze/einsatz-10/ for legacy.
	$by_old = array();
	foreach ( $F['posts'] as $new => $post ) $by_old[ $F['meta'][ $new ]['_feuer_einsatz_legacy_id'] ?? '' ] = $new;
	check( isset( $by_old['20'], $by_old['10'] ), 'old IDs not remembered' );
	check( 20 === $F['posts'][ $by_old['20'] ]['import_id'] && 10 === $F['posts'][ $by_old['10'] ]['import_id'], 'old IDs not requested for the new posts' );
	check( 'feuk' === ( $F['meta'][ $by_old['20'] ]['_feuer_einsatz_url_prefix'] ?? '' ), 'keyword address prefix missing' );
	check( ! isset( $F['meta'][ $by_old['10'] ]['_feuer_einsatz_url_prefix'] ), 'legacy address got a prefix' );
	check( 1 === (int) ( $F['meta'][ $by_old['20'] ]['_feuer_einsatz_primary_category'] ?? 0 ), 'main keyword not kept' );

	$again = ( new \FeuerEinsatz\Archives\Legacy_Importer() )->import( $path, array( 'snapshot' => false ) );
	check( 0 === array_sum( $again['created'] ), 'second run created duplicates' );
	echo "Legacy format 1 import checks passed.\n";
} finally {
	unlink( $path );
}
}
