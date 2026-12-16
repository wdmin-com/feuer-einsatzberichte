<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace FeuerEinsatz\Archives {
	class Legacy_Archive_Plan_Runner { public static function reservation_uuid( string $id, string $section ): string { return $section . ':' . $id; } }
	class Archive_Plan_Identities {
		public function contains( string $job, string $hash, string $kind, string $uuid ) { return in_array( $uuid, array( 'keyword_terms:1', 'keyword_terms:2', 'terms:1', 'attachments:1', 'organizations:1' ), true ); }
		public function category_parent( string $job, string $hash, string $uuid ) { return $GLOBALS['parents'][$uuid] ?? ''; }
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-legacy-reference-check.php';
	$checker = new \FeuerEinsatz\Archives\Legacy_Reference_Check();
	$report = array( 'value' => array( 'id' => 42, 'stichworte' => array( 1, '2' ) ) );
	if ( true !== $checker->check( 'job', 'hash', 'reports', array( $report ) ) ) throw new \RuntimeException( 'Valid references rejected.' );
	$report['value']['stichworte'][] = 99;
	$missing = $checker->check( 'job', 'hash', 'reports', array( $report ) );
	if ( ! is_wp_error( $missing ) || ! str_contains( $missing->message, '42' ) || ! str_contains( $missing->message, '99' ) ) throw new \RuntimeException( 'Missing category was not fully reported.' );
	$term = array( 'value' => array( 'term_id' => 7, 'parent' => 99 ) );
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'keyword_terms', array( $term ) ) ) ) throw new \RuntimeException( 'Missing parent accepted.' );
	$term['value']['parent'] = 0;
	if ( true !== $checker->check( 'job', 'hash', 'keyword_terms', array( $term ) ) ) throw new \RuntimeException( 'Root category rejected.' );
	$term['value'] = array( 'term_id' => 1, 'parent' => 2 ); $GLOBALS['parents'] = array( 'keyword_terms:1' => 'keyword_terms:2', 'keyword_terms:2' => '' );
	if ( true !== $checker->check( 'job', 'hash', 'keyword_terms', array( $term ), true ) ) throw new \RuntimeException( 'Valid category tree rejected.' );
	$GLOBALS['parents']['keyword_terms:2'] = 'keyword_terms:1';
	$cycle = $checker->check( 'job', 'hash', 'keyword_terms', array( $term ), true );
	if ( ! is_wp_error( $cycle ) || 'feuer_einsatz_legacy_reference_cycle' !== $cycle->code ) throw new \RuntimeException( 'Category cycle accepted.' );
	$report['value']['stichworte'] = array( array( 1 ) );
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'reports', array( $report ) ) ) ) throw new \RuntimeException( 'Invalid reference accepted.' );
	$report['value']['stichworte'] = array( 1 ); $report['value']['categories'] = array( 2 );
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'reports', array( $report ), false, true ) ) ) throw new \RuntimeException( 'Missing standard category accepted or mistaken for incident category.' );
	$report['value']['categories'] = array( 1 );
	if ( true !== $checker->check( 'job', 'hash', 'reports', array( $report ), false, true ) ) throw new \RuntimeException( 'Valid standard category rejected.' );
	$report['value']['meta'] = array( array( 'key' => '_thumbnail_id', 'value' => '1' ), array( 'key' => '_feu_einsatz_gallery', 'value' => array( 1 ) ) );
	if ( true !== $checker->check( 'job', 'hash', 'reports', array( $report ), false, true, true ) ) throw new \RuntimeException( 'Valid attachment rejected.' );
	$report['value']['meta'][0]['value'] = '99';
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'reports', array( $report ), false, true, true ) ) ) throw new \RuntimeException( 'Missing attachment accepted.' );
	$person = array( 'value' => array( 'id' => 8, 'category_ids' => '[1]', 'gallery_ids' => '[1]', 'primary_image_id' => '1' ) );
	if ( true !== $checker->check( 'job', 'hash', 'participants', array( $person ), false, true, true, true ) ) throw new \RuntimeException( 'Valid participant references rejected.' );
	$person['value']['gallery_ids'] = '[99]';
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'participants', array( $person ), false, true, true, true ) ) ) throw new \RuntimeException( 'Missing participant image accepted.' );
	$person['value']['gallery_ids'] = 'not-json';
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'participants', array( $person ), false, true, true, true ) ) ) throw new \RuntimeException( 'Invalid participant gallery accepted.' );
	$report['value']['meta'] = array( array( 'key' => '_feu_einsatz_organisationen', 'value' => array( 1 ) ) );
	if ( true !== $checker->check( 'job', 'hash', 'reports', array( $report ), false, true, true, true, true ) ) throw new \RuntimeException( 'Valid organization reference rejected.' );
	$report['value']['meta'][0]['value'] = array( 99 );
	if ( ! is_wp_error( $checker->check( 'job', 'hash', 'reports', array( $report ), false, true, true, true, true ) ) ) throw new \RuntimeException( 'Missing organization accepted.' );
	echo "Legacy archive category references OK\n";
}
